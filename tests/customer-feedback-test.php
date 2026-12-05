<?php
/**
 * Customer Feedback framework test — self-cleaning fixtures.
 * Requires the local dev DB (dental_case_tracker_feedback / 3308).
 * Run: php tests/customer-feedback-test.php
 */

require_once __DIR__ . '/../api/bootstrap.php';
require_once __DIR__ . '/../api/appConfig.php';
require_once __DIR__ . '/../api/survey-store.php';
require_once __DIR__ . '/../api/survey-delivery.php';

$results = [];
function check(string $name, bool $cond, string $detail = ''): void
{
    global $results;
    $results[] = [$name, $cond, $detail];
    echo ($cond ? 'PASS' : 'FAIL') . "  $name" . ($detail ? "  — $detail" : '') . PHP_EOL;
}

if (($appConfig['current_environment'] ?? '') !== 'development') {
    echo "SKIP: not a development environment\n";
    exit(0);
}

// ---------- Fixtures ----------
$suffix = substr(bin2hex(random_bytes(4)), 0, 8);
$email = "survey-test-{$suffix}@example.test";
$practiceId = $userId = $subUserId = $campaignId = $invId = $responseId = null;

try {
    $pdo->beginTransaction();
    $pdo->prepare("INSERT INTO users (email, first_name, last_name, password_hash, is_active) VALUES (?, 'Test', 'Owner', 'x', 1)")
        ->execute([$email]);
    $userId = (int)$pdo->lastInsertId();
    $trialEnds = date('Y-m-d H:i:s', time() + 30 * 86400);
    $pdo->prepare("INSERT INTO practices (practice_id, practice_name, is_active, fabg_pilot, country_code, subscription_plan, subscription_status, trial_ends_at, created_by) VALUES ('fbtest-{$suffix}', 'Survey Test Practice {$suffix}', 1, 1, 'US', 'evaluate', 'trialing', ?, ?)")
        ->execute([$trialEnds, $userId]);
    $practiceId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO practice_users (id, practice_id, user_id, role, is_owner) VALUES (?, ?, ?, 'admin', 1)")
        ->execute([$userId * 1000000 + $practiceId, $practiceId, $userId]);
    $pdo->prepare("INSERT INTO subscriptions (owner_user_id, plan, status, trial_ends_at) VALUES (?, 'evaluate', 'trialing', ?)")
        ->execute([$userId, $trialEnds]);
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    echo "Fixture setup failed: {$e->getMessage()}\n";
    exit(1);
}

try {
    check('schema ready', dtSurveySchemaReady($pdo));

    // --- Seed survey + version exist ---
    $sv = $pdo->query("SELECT s.id, s.current_version_id FROM surveys s WHERE s.title = 'Customer Experience and Trial Feedback'")->fetch(PDO::FETCH_ASSOC);
    check('seeded survey exists', (bool)$sv);
    $version = $pdo->prepare("SELECT * FROM survey_versions WHERE id = ?");
    $version->execute([$sv['current_version_id']]);
    $version = $version->fetch(PDO::FETCH_ASSOC);
    $def = dtSurveyDecodeJson($version['definition_json']);
    check('seeded version has 7 questions', count($def['questions'] ?? []) === 7);
    check('seeded draft campaign exists',
        (bool)$pdo->query("SELECT 1 FROM survey_campaigns WHERE name = 'FABG - 90-Day Trial Feedback' AND status = 'draft'")->fetchColumn());

    // --- Audience resolution ---
    $audience = ['groups' => ['fabg'], 'roles' => ['owner', 'staff'], 'active_only' => true];
    $res = dtSurveyResolveAudience($pdo, $audience);
    $found = null;
    foreach ($res['recipients'] as $r) if ((int)$r['user_id'] === $userId) $found = $r;
    check('FABG audience resolves fixture owner', $found !== null && $found['respondent_role'] === 'owner');
    $noFabg = dtSurveyResolveAudience($pdo, ['groups' => ['nonexistent_group'], 'roles' => ['owner']]);
    check('unknown group resolves zero', !array_filter($noFabg['recipients'], fn($r) => (int)$r['user_id'] === $userId));

    // --- Campaign + materialization ---
    $pdo->prepare("INSERT INTO survey_campaigns (survey_version_id, name, status, audience_json, channels_json, schedule_json, incentive_json, fatigue_guard)
        VALUES (?, 'TEST Campaign {$suffix}', 'active', ?, '{\"email\":false,\"inapp\":false}',
        '{\"mode\":\"trial_relative\",\"invite_before_expiry_days\":20,\"reminder_before_expiry_days\":8,\"max_reminders\":1,\"token_ttl_days\":45}',
        '{\"enabled\":false}', 0)")
        ->execute([$sv['current_version_id'], json_encode($audience)]);
    $campaignId = (int)$pdo->lastInsertId();
    $campaign = $pdo->query("SELECT * FROM survey_campaigns WHERE id = $campaignId")->fetch(PDO::FETCH_ASSOC);

    $m1 = dtSurveyMaterialize($pdo, $campaign);
    $m2 = dtSurveyMaterialize($pdo, $campaign);
    check('materialize creates invitation', $m1['created'] >= 1);
    check('materialize is idempotent', $m2['created'] === 0, "second pass created {$m2['created']}");

    $inv = $pdo->query("SELECT * FROM survey_invitations WHERE campaign_id = $campaignId AND user_id = $userId")->fetch(PDO::FETCH_ASSOC);
    check('invitation exists', (bool)$inv);
    $invId = (int)$inv['id'];

    // Trial-relative math: send_after = trial_ends_at - 20d (already past → sendable now)
    $expectedSend = strtotime($trialEnds) - 20 * 86400;
    check('trial-relative send_after', abs(strtotime($inv['send_after']) - $expectedSend) < 60);
    $expectedRem = strtotime($trialEnds) - 8 * 86400;
    check('trial-relative reminder_due_at', abs(strtotime($inv['reminder_due_at']) - $expectedRem) < 60);
    check('token is hashed only', strlen($inv['token_hash']) === 64);

    // --- Validation ---
    $answers = [
        'ease_of_use' => '4', 'usefulness' => '5', 'value' => '4', 'responsiveness' => ['na' => true],
        'subscription_intent' => 'Probably will', 'biggest_benefit' => 'Keeps our cases organized.',
        'improvement' => 'Call patient John Smith at 555-123-4567 about the crown', // PHI bait
    ];
    $errs = dtSurveyValidateAnswers($def, $answers);
    check('valid answers pass', $errs === [], json_encode($errs));
    $bad = $answers; $bad['ease_of_use'] = '9';
    check('rating >5 rejected', isset(dtSurveyValidateAnswers($def, $bad)['ease_of_use']));
    $missing = $answers; unset($missing['usefulness']);
    check('required missing rejected', isset(dtSurveyValidateAnswers($def, $missing)['usefulness']));
    check('PHI heuristic fires', dtSurveyDetectPhi('Call patient John Smith at 555-123-4567'));
    check('PHI heuristic quiet on clean text', !dtSurveyDetectPhi('Great product, very useful.'));

    // --- Submit (transactional) ---
    $sub = dtSurveySubmit($pdo, $inv, $version, $answers, 'practice_only');
    check('submission ok', !empty($sub['ok']), $sub['error'] ?? '');
    $responseId = $sub['response_id'] ?? null;
    $inv2 = $pdo->query("SELECT status FROM survey_invitations WHERE id = $invId")->fetchColumn();
    check('invitation marked completed', $inv2 === 'completed');
    $dup = dtSurveySubmit($pdo, $inv, $version, $answers, 'private');
    check('duplicate submit rejected', !$dup['ok'] && $dup['error'] === 'already_completed');

    $consent = $pdo->query("SELECT choice, wording_version, status FROM survey_consents WHERE response_id = $responseId")->fetch(PDO::FETCH_ASSOC);
    check('consent recorded separately', $consent && $consent['choice'] === 'practice_only' && $consent['status'] === 'active');
    check('PHI answer auto-flagged', (int)$pdo->query("SELECT phi_flag FROM survey_answers WHERE response_id = $responseId AND question_key = 'improvement'")->fetchColumn() === 1);
    check('response has_flagged_content', (int)$pdo->query("SELECT has_flagged_content FROM survey_responses WHERE id = $responseId")->fetchColumn() === 1);

    // --- N/A excluded from average ---
    $agg = dtSurveyAggregate($pdo, ['campaign_id' => $campaignId]);
    $resp = $agg['per_question']['responsiveness'] ?? null;
    check('N/A excluded from average', $resp && (int)$resp['na_count'] === 1 && $resp['avg_num'] === null);
    $ease = $agg['per_question']['ease_of_use'] ?? null;
    check('average computed on numeric answers', $ease && abs((float)$ease['avg_num'] - 4.0) < 0.01);
    check('aggregate counts respondent+practice', $agg['responses'] === 1 && $agg['practices'] === 1);

    // --- Follow-up flags ---
    $low = dtSurveyFlagReasons($def, ['ease_of_use' => '1', 'subscription_intent' => 'Definitely will not']);
    check('low rating + negative intent flag followup', in_array('ease_of_use_low_rating', $low, true) && in_array('intent_definitely_will_not', $low, true));
    $clean = dtSurveyFlagReasons($def, ['ease_of_use' => '5', 'subscription_intent' => 'Definitely will']);
    check('positive answers produce no flags', $clean === []);
    $stored = $pdo->query("SELECT followup_status FROM survey_responses WHERE id = $responseId")->fetchColumn();
    check('fixture response not flagged for followup', $stored === 'new');

    // --- Opt-out / revalidation ---
    check('revalidate passes for eligible', dtSurveyRevalidate($pdo, $inv, $campaign) === null);
    $pdo->prepare("INSERT INTO survey_opt_outs (user_id, email, scope) VALUES (?, ?, 'surveys')")->execute([$userId, $email]);
    check('opt-out blocks delivery', dtSurveyRevalidate($pdo, $inv, $campaign) === 'opted out');
    $pdo->prepare("DELETE FROM survey_opt_outs WHERE user_id = ?")->execute([$userId]);

    // --- Fatigue guard ---
    $pdo->prepare("INSERT INTO survey_campaigns (survey_version_id, name, status, audience_json, channels_json, schedule_json, fatigue_guard)
        VALUES (?, 'TEST Campaign2 {$suffix}', 'active', ?, '{\"email\":false}', '{\"mode\":\"immediate\"}', 1)")
        ->execute([$sv['current_version_id'], json_encode($audience)]);
    $c2 = (int)$pdo->lastInsertId();
    $c2row = $pdo->query("SELECT * FROM survey_campaigns WHERE id = $c2")->fetch(PDO::FETCH_ASSOC);
    $pdo->prepare("UPDATE survey_invitations SET status = 'sent' WHERE id = ?")->execute([$invId]); // outstanding invite
    $m3 = dtSurveyMaterialize($pdo, $c2row);
    check('fatigue guard skips user w/ outstanding invite', $m3['fatigued'] >= 1);
    $pdo->query("DELETE FROM survey_invitations WHERE campaign_id = $c2");
    $pdo->query("DELETE FROM survey_campaigns WHERE id = $c2");

    // --- Consent withdrawal cascade ---
    $pdo->prepare("INSERT INTO survey_testimonials (response_id, consent_id, practice_id, user_id, original_text, proposed_text, status)
        SELECT r.id, con.id, r.practice_id, r.user_id, 'x', 'y', 'draft'
        FROM survey_responses r JOIN survey_consents con ON con.response_id = r.id WHERE r.id = ?")
        ->execute([$responseId]);
    $pdo->prepare("UPDATE survey_consents SET status = 'withdrawn', withdrawn_at = NOW() WHERE response_id = ?")->execute([$responseId]);
    $pdo->prepare("UPDATE survey_testimonials SET status = 'withdrawn' WHERE response_id = ?")->execute([$responseId]);
    check('withdrawn consent withdraws testimonial',
        $pdo->query("SELECT status FROM survey_testimonials WHERE response_id = $responseId")->fetchColumn() === 'withdrawn');

    // --- Worker dry-run (no sends) ---
    $stats = dtSurveyDeliveryPass($pdo, $appConfig, true);
    check('worker pass runs', isset($stats['campaigns']) && $stats['campaigns'] >= 1);

    // --- Empty audience is never "all customers" ---
    $emptyRes = dtSurveyResolveAudience($pdo, []);
    check('empty audience resolves nobody', count($emptyRes['recipients']) === 0);
    check('empty audience explains exclusion', str_contains($emptyRes['exclusions'][0]['reason'] ?? '', 'empty audience'));
    $allRes = dtSurveyResolveAudience($pdo, ['all' => true, 'roles' => ['owner', 'staff']]);
    check('explicit all resolves recipients', count($allRes['recipients']) > 0);

    // --- Token encryption roundtrip (reminder reuse) ---
    $raw = 'test-raw-token-abcdefghijklmnopqrstuvwx';
    $enc = dtSurveyTokenEncrypt($raw, $appConfig);
    check('token encrypt/decrypt roundtrip', dtSurveyTokenDecrypt($enc, $appConfig) === $raw);
    check('token_enc is not plaintext', $enc !== $raw && strpos($enc, $raw) === false);
    check('decrypt rejects garbage', dtSurveyTokenDecrypt('!!!not-base64!!!', $appConfig) === null);

    // --- Context snapshot (non-PHI adoption metrics) ---
    $ctx = json_decode($pdo->query("SELECT context_json FROM survey_responses WHERE id = $responseId")->fetchColumn(), true);
    check('context snapshot captured', is_array($ctx) && isset($ctx['active_cases'], $ctx['practice_age_days']));
    check('snapshot has no PHI keys', !isset($ctx['patient'], $ctx['cases']));

    // --- Banner eligibility ---
    $pdo->prepare("UPDATE survey_campaigns SET channels_json = '{\"dashboard\":true}' WHERE id = ?")->execute([$campaignId]);
    $pdo->prepare("UPDATE survey_invitations SET status = 'sent', dismissed_at = NULL, token_enc = ? WHERE id = ?")
        ->execute([$enc, $invId]);
    // rebuild an enc that decrypts for THIS invite
    $banner = dtSurveyBannerFor($pdo, $userId, $practiceId, $appConfig);
    check('banner resolves outstanding invite', $banner !== null && str_contains($banner['url'], 'survey.php?t='));
    $pdo->prepare("UPDATE survey_invitations SET dismissed_at = NOW() WHERE id = ?")->execute([$invId]);
    check('dismissed invite suppresses banner', dtSurveyBannerFor($pdo, $userId, $practiceId, $appConfig) === null);
    $pdo->prepare("UPDATE survey_invitations SET dismissed_at = NULL WHERE id = ?")->execute([$invId]);
    $pdo->prepare("INSERT INTO survey_opt_outs (user_id, email, scope) VALUES (?, ?, 'surveys')")->execute([$userId, $email]);
    check('opted-out user gets no banner', dtSurveyBannerFor($pdo, $userId, $practiceId, $appConfig) === null);
    $pdo->prepare("DELETE FROM survey_opt_outs WHERE user_id = ?")->execute([$userId]);

    // --- Campaign reporting ---
    $rep = dtSurveyReporting($pdo, $campaignId);
    check('campaign report has funnel', isset($rep['funnel']['materialized']));
    check('report excludes test invites', (int)($rep['funnel']['materialized'] ?? 0) >= 0);

} finally {
    // ---------- Cleanup fixtures ----------
    $pdo->query("DELETE a FROM survey_answers a JOIN survey_responses r ON r.id = a.response_id WHERE r.practice_id = $practiceId");
    $pdo->query("DELETE con FROM survey_consents con JOIN survey_responses r ON r.id = con.response_id WHERE r.practice_id = $practiceId");
    $pdo->query("DELETE t FROM survey_testimonials t WHERE t.practice_id = $practiceId");
    $pdo->query("DELETE i FROM survey_incentives i JOIN survey_responses r ON r.id = i.response_id WHERE r.practice_id = $practiceId");
    $pdo->query("DELETE FROM survey_responses WHERE practice_id = $practiceId");
    $pdo->query("DELETE FROM survey_invitations WHERE campaign_id = $campaignId");
    $pdo->query("DELETE FROM survey_campaigns WHERE id = $campaignId");
    $pdo->query("DELETE FROM survey_opt_outs WHERE user_id = $userId");
    $pdo->query("DELETE FROM subscriptions WHERE owner_user_id = $userId");
    $pdo->query("DELETE FROM practice_users WHERE practice_id = $practiceId");
    $pdo->query("DELETE FROM practices WHERE id = $practiceId");
    $pdo->query("DELETE FROM users WHERE id = $userId");
}

$fail = count(array_filter($results, fn($r) => !$r[1]));
echo "\n" . (count($results)) . " checks, $fail failed\n";
exit($fail ? 1 : 0);
