<?php
/**
 * Customer Feedback admin API — serves admin-feedback.php.
 * Super-user (or local dev) only. POST mutations require CSRF.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/appConfig.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/dev-tools-access.php';
require_once __DIR__ . '/survey-store.php';
require_once __DIR__ . '/i18n.php';

header('Content-Type: application/json');

$userEmail = $_SESSION['user_email'] ?? '';
if (empty($_SESSION['db_user_id']) || !isSuperUser($appConfig, $userEmail)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'forbidden']);
    exit;
}
if (!dtSurveySchemaReady($pdo)) {
    echo json_encode(['ok' => false, 'error' => 'schema_not_installed']);
    exit;
}
$actorId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$action = $_GET['action'] ?? $_POST['action'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfToken();
}

$body = json_decode(file_get_contents('php://input'), true) ?: $_POST;

function dtAOk(array $data = []) { echo json_encode(['ok' => true] + $data); exit; }
function dtAErr(string $err, int $code = 400) { http_response_code($code); echo json_encode(['ok' => false, 'error' => $err]); exit; }

switch ($action) {

    // ---------- Surveys ----------
    case 'list_surveys': {
        $rows = $pdo->query("SELECT s.*, v.version_no AS current_version,
            (SELECT COUNT(*) FROM survey_campaigns c JOIN survey_versions cv ON cv.id = c.survey_version_id WHERE cv.survey_id = s.id) AS campaigns
            FROM surveys s LEFT JOIN survey_versions v ON v.id = s.current_version_id
            ORDER BY s.updated_at DESC")->fetchAll(PDO::FETCH_ASSOC);
        dtAOk(['surveys' => $rows]);
    }
    case 'get_survey': {
        $id = (int)($body['id'] ?? $_GET['id'] ?? 0);
        $s = $pdo->prepare("SELECT * FROM surveys WHERE id = ?");
        $s->execute([$id]);
        $survey = $s->fetch(PDO::FETCH_ASSOC) ?: dtAErr('not_found', 404);
        $v = $pdo->prepare("SELECT * FROM survey_versions WHERE survey_id = ? ORDER BY version_no DESC");
        $v->execute([$id]);
        dtAOk(['survey' => $survey, 'versions' => $v->fetchAll(PDO::FETCH_ASSOC)]);
    }
    case 'save_survey': {
        $id = (int)($body['id'] ?? 0);
        $title = trim((string)($body['title'] ?? ''));
        if ($title === '') dtAErr('title_required');
        if ($id) {
            $pdo->prepare("UPDATE surveys SET title = ?, description = ?, intro_text = ? WHERE id = ?")
                ->execute([$title, $body['description'] ?? null, $body['intro_text'] ?? null, $id]);
        } else {
            $pdo->prepare("INSERT INTO surveys (title, description, intro_text, created_by) VALUES (?, ?, ?, ?)")
                ->execute([$title, $body['description'] ?? null, $body['intro_text'] ?? null, $actorId]);
            $id = (int)$pdo->lastInsertId();
            $pdo->prepare("INSERT INTO survey_versions (survey_id, version_no, definition_json) VALUES (?, 1, ?)")
                ->execute([$id, json_encode($body['definition'] ?? ['questions' => []])]);
        }
        dtSurveyAudit($pdo, $actorId, 'survey_save', 'survey', $id);
        dtAOk(['id' => $id]);
    }
    case 'save_definition': {
        // Edits to a survey that already has responses on its published version
        // create a NEW version; the published snapshot stays immutable.
        $id = (int)($body['id'] ?? 0);
        $def = $body['definition'] ?? null;
        if (!$id || !is_array($def)) dtAErr('invalid');
        $hasResp = $pdo->prepare("SELECT 1 FROM survey_responses r
            JOIN survey_versions v ON v.id = r.survey_version_id WHERE v.survey_id = ? LIMIT 1");
        $hasResp->execute([$id]);
        $cur = $pdo->prepare("SELECT MAX(version_no) FROM survey_versions WHERE survey_id = ?");
        $cur->execute([$id]);
        $nextNo = ((int)$cur->fetchColumn()) + 1;
        if ($hasResp->fetchColumn()) {
            $pdo->prepare("INSERT INTO survey_versions (survey_id, version_no, definition_json) VALUES (?, ?, ?)")
                ->execute([$id, $nextNo, json_encode($def)]);
            $newVerId = (int)$pdo->lastInsertId();
            $pdo->prepare("UPDATE surveys SET current_version_id = ? WHERE id = ?")->execute([$newVerId, $id]);
            dtSurveyAudit($pdo, $actorId, 'survey_new_version', 'survey', $id, ['version' => $nextNo]);
            dtAOk(['version' => $nextNo, 'versioned' => true]);
        } else {
            $latest = $pdo->prepare("SELECT id FROM survey_versions WHERE survey_id = ? ORDER BY version_no DESC LIMIT 1");
            $latest->execute([$id]);
            $pdo->prepare("UPDATE survey_versions SET definition_json = ? WHERE id = ?")
                ->execute([json_encode($def), $latest->fetchColumn()]);
            dtSurveyAudit($pdo, $actorId, 'survey_definition_update', 'survey', $id);
            dtAOk(['versioned' => false]);
        }
    }
    case 'duplicate_survey': {
        $id = (int)($body['id'] ?? 0);
        $s = $pdo->prepare("SELECT * FROM surveys WHERE id = ?"); $s->execute([$id]);
        $src = $s->fetch(PDO::FETCH_ASSOC) ?: dtAErr('not_found', 404);
        $pdo->prepare("INSERT INTO surveys (title, description, intro_text, created_by) VALUES (?, ?, ?, ?)")
            ->execute([$src['title'] . ' (copy)', $src['description'], $src['intro_text'], $actorId]);
        $newId = (int)$pdo->lastInsertId();
        $v = $pdo->prepare("SELECT definition_json FROM survey_versions WHERE id = ?");
        $v->execute([$src['current_version_id']]);
        $pdo->prepare("INSERT INTO survey_versions (survey_id, version_no, definition_json, published_at) VALUES (?, 1, ?, NOW())")
            ->execute([$newId, $v->fetchColumn() ?: '{}']);
        $pdo->prepare("UPDATE surveys SET current_version_id = ? WHERE id = ?")->execute([(int)$pdo->lastInsertId(), $newId]);
        dtSurveyAudit($pdo, $actorId, 'survey_duplicate', 'survey', $newId);
        dtAOk(['id' => $newId]);
    }
    case 'set_survey_status': {
        $id = (int)($body['id'] ?? 0);
        $st = $body['status'] ?? '';
        if (!in_array($st, ['draft', 'active', 'closed', 'archived'], true)) dtAErr('bad_status');
        $pdo->prepare("UPDATE surveys SET status = ? WHERE id = ?")->execute([$st, $id]);
        if ($st === 'active') {
            $pdo->prepare("UPDATE survey_versions SET published_at = COALESCE(published_at, NOW())
                WHERE id = (SELECT current_version_id FROM surveys WHERE id = ?)")->execute([$id]);
        }
        dtSurveyAudit($pdo, $actorId, 'survey_status_' . $st, 'survey', $id);
        dtAOk();
    }

    // ---------- Campaigns ----------
    case 'list_campaigns': {
        $rows = $pdo->query("SELECT c.*, s.title AS survey_title,
            (SELECT COUNT(*) FROM survey_invitations i WHERE i.campaign_id = c.id) AS invitations,
            (SELECT COUNT(*) FROM survey_invitations i WHERE i.campaign_id = c.id AND i.status = 'completed') AS completed
            FROM survey_campaigns c
            JOIN survey_versions v ON v.id = c.survey_version_id
            JOIN surveys s ON s.id = v.survey_id
            ORDER BY c.updated_at DESC")->fetchAll(PDO::FETCH_ASSOC);
        dtAOk(['campaigns' => $rows]);
    }
    case 'save_campaign': {
        $id = (int)($body['id'] ?? 0);
        $name = trim((string)($body['name'] ?? ''));
        if ($name === '') dtAErr('name_required');
        $fields = [
            'survey_version_id' => (int)($body['survey_version_id'] ?? 0),
            'audience_json' => json_encode($body['audience'] ?? []),
            'channels_json' => json_encode($body['channels'] ?? ['email' => true]),
            'schedule_json' => json_encode($body['schedule'] ?? ['mode' => 'manual']),
            'incentive_json' => json_encode($body['incentive'] ?? ['enabled' => false]),
            'fatigue_guard' => !empty($body['fatigue_guard']) ? 1 : 0,
        ];
        if ($id) {
            $st = $pdo->prepare("SELECT status FROM survey_campaigns WHERE id = ?");
            $st->execute([$id]);
            $status = $st->fetchColumn();
            if ($status === 'active') {
                // Immutable targeting while live: only schedule/reminder fields may change.
                $pdo->prepare("UPDATE survey_campaigns SET name = ?, schedule_json = ? WHERE id = ?")
                    ->execute([$name, $fields['schedule_json'], $id]);
            } else {
                $pdo->prepare("UPDATE survey_campaigns SET name = ?, survey_version_id = ?, audience_json = ?, channels_json = ?, schedule_json = ?, incentive_json = ?, fatigue_guard = ? WHERE id = ?")
                    ->execute([$name, $fields['survey_version_id'], $fields['audience_json'], $fields['channels_json'], $fields['schedule_json'], $fields['incentive_json'], $fields['fatigue_guard'], $id]);
            }
        } else {
            $pdo->prepare("INSERT INTO survey_campaigns (survey_version_id, name, audience_json, channels_json, schedule_json, incentive_json, fatigue_guard, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$fields['survey_version_id'], $name, $fields['audience_json'], $fields['channels_json'], $fields['schedule_json'], $fields['incentive_json'], $fields['fatigue_guard'], $actorId]);
            $id = (int)$pdo->lastInsertId();
        }
        dtSurveyAudit($pdo, $actorId, 'campaign_save', 'campaign', $id);
        dtAOk(['id' => $id]);
    }
    case 'set_campaign_status': {
        $id = (int)($body['id'] ?? 0);
        $st = $body['status'] ?? '';
        if (!in_array($st, ['active', 'paused', 'completed', 'cancelled', 'archived'], true)) dtAErr('bad_status');
        $cur = $pdo->prepare("SELECT status FROM survey_campaigns WHERE id = ?");
        $cur->execute([$id]);
        $from = $cur->fetchColumn() ?: dtAErr('not_found', 404);
        $allowed = [
            'draft' => ['active', 'cancelled'],
            'active' => ['paused', 'completed', 'cancelled'],
            'paused' => ['active', 'cancelled'],
            'completed' => ['archived'],
            'cancelled' => ['archived'],
            'archived' => [],
        ];
        if (!in_array($st, $allowed[$from] ?? [], true)) dtAErr('transition_not_allowed');
        if ($st === 'active') {
            $cRow = $pdo->prepare("SELECT audience_json FROM survey_campaigns WHERE id = ?");
            $cRow->execute([$id]);
            $aud = dtSurveyDecodeJson($cRow->fetchColumn() ?: null);
            $resolved = dtSurveyResolveAudience($pdo, $aud);
            $count = count($resolved['recipients']);
            if ($count === 0) dtAErr('no_eligible_recipients');
            $broad = !empty($aud['all']) || $count > 50;
            if ($broad && empty($body['broad_confirm'])) {
                echo json_encode(['ok' => false, 'error' => 'broad_audience_confirm_required',
                    'recipients' => $count, 'exclusions' => count($resolved['exclusions'])]);
                exit;
            }
        }
        $pdo->prepare("UPDATE survey_campaigns SET status = ?, activated_at = IF(? = 'active' AND activated_at IS NULL, NOW(), activated_at) WHERE id = ?")
            ->execute([$st, $st, $id]);
        if ($st === 'cancelled' || $st === 'completed') {
            $pdo->prepare("UPDATE survey_invitations SET status = 'cancelled' WHERE campaign_id = ? AND status = 'pending'")->execute([$id]);
        }
        dtSurveyAudit($pdo, $actorId, 'campaign_' . $st, 'campaign', $id);
        dtAOk();
    }
    case 'audience_preview': {
        $audience = $body['audience'] ?? dtSurveyDecodeJson(
            ($pdo->query("SELECT audience_json FROM survey_campaigns WHERE id = " . (int)($body['id'] ?? 0))->fetchColumn()) ?: null
        );
        $r = dtSurveyResolveAudience($pdo, $audience);
        dtAOk(['recipients' => $r['recipients'], 'exclusions' => $r['exclusions'], 'count' => count($r['recipients'])]);
    }
    case 'send_test_invite': {
        $id = (int)($body['campaign_id'] ?? 0);
        $email = trim((string)($body['email'] ?? $userEmail));
        if (!$id || !$email) dtAErr('campaign_and_email_required');
        $campaign = $pdo->prepare("SELECT * FROM survey_campaigns WHERE id = ?");
        $campaign->execute([$id]);
        $c = $campaign->fetch(PDO::FETCH_ASSOC) ?: dtAErr('not_found', 404);
        $u = $pdo->prepare("SELECT id, email, first_name FROM users WHERE email = ?");
        $u->execute([$email]);
        $user = $u->fetch(PDO::FETCH_ASSOC) ?: dtAErr('user_not_found');
        $pu = $pdo->prepare("SELECT practice_id FROM practice_users WHERE user_id = ? LIMIT 1");
        $pu->execute([$user['id']]);
        $pid = (int)$pu->fetchColumn();
        $t = dtSurveyTokenNew();
        $pdo->prepare("INSERT INTO survey_invitations
            (campaign_id, practice_id, user_id, respondent_role, token_hash, status, is_test, send_after, sent_at, expires_at)
            VALUES (?, ?, ?, 'staff', ?, 'sent', 1, NOW(), NOW(), DATE_ADD(NOW(), INTERVAL 45 DAY))")
            ->execute([$id, $pid ?: 1, $user['id'], $t['hash']]);
        $pdo->prepare("UPDATE survey_invitations SET token_enc = ? WHERE id = ?")->execute([dtSurveyTokenEncrypt($t['token'], $appConfig), (int)$pdo->lastInsertId()]);
        $invId = (int)$pdo->lastInsertId();
        $url = dtSurveyInviteUrl($appConfig, $t['token']);
        require_once __DIR__ . '/survey-email.php';
        $optOut = rtrim($appConfig['app_base_url'], '/') . '/survey.php?optout=' . rawurlencode(base64_encode($user['id'] . '|' . hash_hmac('sha256', $email, 'dt-survey-optout')));
        $send = dtSurveySendInvite($appConfig, $email, $user['first_name'] ?? '', $url, $optOut);
        dtSurveyAudit($pdo, $actorId, 'campaign_test_invite', 'campaign', $id, ['to' => $email, 'recorded' => !empty($appConfig['test_record_emails'])]);
        dtAOk(['invitation_id' => $invId, 'email_result' => $send, 'url' => $url, 'recorded_locally' => !empty($appConfig['test_record_emails'])]);
    }

    // ---------- Responses ----------
    case 'list_responses': {
        $f = $body['filters'] ?? [];
        $w = ['1=1']; $params = [];
        foreach (['campaign_id' => 'r.campaign_id', 'practice_id' => 'r.practice_id'] as $k => $col) {
            if (!empty($f[$k])) { $w[] = "$col = ?"; $params[] = (int)$f[$k]; }
        }
        if (!empty($f['role'])) { $w[] = 'r.respondent_role = ?'; $params[] = $f['role']; }
        if (!empty($f['followup'])) { $w[] = 'r.followup_status = ?'; $params[] = $f['followup']; }
        if (!empty($f['group']) && $f['group'] === 'fabg') $w[] = 'p.fabg_pilot = 1';
        $where = implode(' AND ', $w);
        $page = max(1, (int)($body['page'] ?? 1));
        $limit = 50;
        $count = $pdo->prepare("SELECT COUNT(*) FROM survey_responses r JOIN practices p ON p.id = r.practice_id WHERE $where");
        $count->execute($params);
        $rows = $pdo->prepare("SELECT r.*, p.practice_name, u.email, u.first_name, u.last_name, c.name AS campaign_name, s.title AS survey_title,
                con.choice AS consent_choice, con.status AS consent_status
            FROM survey_responses r
            JOIN practices p ON p.id = r.practice_id
            JOIN users u ON u.id = r.user_id
            LEFT JOIN survey_campaigns c ON c.id = r.campaign_id
            JOIN survey_versions v ON v.id = r.survey_version_id
            JOIN surveys s ON s.id = v.survey_id
            LEFT JOIN survey_consents con ON con.response_id = r.id
            WHERE $where ORDER BY r.submitted_at DESC
            LIMIT " . $limit . " OFFSET " . (($page - 1) * $limit));
        $rows->execute($params);
        dtAOk(['responses' => $rows->fetchAll(PDO::FETCH_ASSOC), 'total' => (int)$count->fetchColumn(), 'page' => $page]);
    }
    case 'get_response': {
        $id = (int)($body['id'] ?? $_GET['id'] ?? 0);
        $r = $pdo->prepare("SELECT r.*, p.practice_name, u.email, u.first_name, u.last_name
            FROM survey_responses r JOIN practices p ON p.id = r.practice_id JOIN users u ON u.id = r.user_id WHERE r.id = ?");
        $r->execute([$id]);
        $resp = $r->fetch(PDO::FETCH_ASSOC) ?: dtAErr('not_found', 404);
        $a = $pdo->prepare("SELECT * FROM survey_answers WHERE response_id = ?");
        $a->execute([$id]);
        $reveal = !empty($body['reveal_flagged']);
        if ($reveal) dtSurveyAudit($pdo, $actorId, 'response_reveal_flagged', 'response', $id);
        $answers = array_map(function ($x) use ($reveal) {
            if ($x['phi_flag'] && !$reveal) $x['value_text'] = null;
            if ($x['phi_flag'] && $reveal) $x['revealed'] = true;
            return $x;
        }, $a->fetchAll(PDO::FETCH_ASSOC));
        $v = $pdo->prepare("SELECT definition_json FROM survey_versions WHERE id = ?");
        $v->execute([$resp['survey_version_id']]);
        dtAOk(['response' => $resp, 'answers' => $answers, 'definition' => dtSurveyDecodeJson($v->fetchColumn() ?: null)]);
    }
    case 'set_followup': {
        $id = (int)($body['id'] ?? 0);
        $st = $body['status'] ?? '';
        if (!in_array($st, ['new', 'required', 'in_progress', 'resolved', 'no_action'], true)) dtAErr('bad_status');
        $notes = $body['notes'] ?? null;
        $assignee = $body['assignee'] ?? null;
        $pdo->prepare("UPDATE survey_responses SET followup_status = ?, followup_assignee = ? WHERE id = ?")
            ->execute([$st, $assignee, $id]);
        if ($notes !== null) {
            $cur = $pdo->prepare("SELECT followup_notes_json FROM survey_responses WHERE id = ?");
            $cur->execute([$id]);
            $arr = dtSurveyDecodeJson($cur->fetchColumn() ?: null);
            $arr[] = ['by' => $actorId, 'at' => date('c'), 'note' => mb_substr((string)$notes, 0, 2000)];
            $pdo->prepare("UPDATE survey_responses SET followup_notes_json = ? WHERE id = ?")->execute([json_encode($arr), $id]);
        }
        dtSurveyAudit($pdo, $actorId, 'followup_' . $st, 'response', $id);
        dtAOk();
    }
    case 'flag_answer': {
        $id = (int)($body['answer_id'] ?? 0);
        $flag = !empty($body['flag']);
        $pdo->prepare("UPDATE survey_answers SET phi_flag = ? WHERE id = ?")->execute([$flag ? 1 : 0, $id]);
        $pdo->prepare("UPDATE survey_responses r SET r.has_flagged_content =
            (SELECT COUNT(*) > 0 FROM survey_answers a WHERE a.response_id = r.id AND a.phi_flag = 1)
            WHERE r.id = (SELECT response_id FROM survey_answers WHERE id = ?)")->execute([$id]);
        dtSurveyAudit($pdo, $actorId, $flag ? 'answer_flag' : 'answer_unflag', 'answer', $id);
        dtAOk();
    }
    case 'redact_answer': {
        $id = (int)($body['answer_id'] ?? 0);
        $replacement = isset($body['value']) ? mb_substr((string)$body['value'], 0, 5000) : '[redacted]';
        $pdo->prepare("UPDATE survey_answers SET value_text = ?, redacted_at = NOW(), redacted_by = ?, reviewed_at = NOW() WHERE id = ?")
            ->execute([$replacement, $actorId, $id]);
        dtSurveyAudit($pdo, $actorId, 'answer_redact', 'answer', $id);
        dtAOk();
    }
    case 'mark_reviewed': {
        $id = (int)($body['answer_id'] ?? 0);
        $pdo->prepare("UPDATE survey_answers SET reviewed_at = NOW(), phi_flag = 0 WHERE id = ?")->execute([$id]);
        $pdo->prepare("UPDATE survey_responses r SET r.has_flagged_content =
            (SELECT COUNT(*) > 0 FROM survey_answers a WHERE a.response_id = r.id AND a.phi_flag = 1)
            WHERE r.id = (SELECT response_id FROM survey_answers WHERE id = ?)")->execute([$id]);
        dtSurveyAudit($pdo, $actorId, 'answer_reviewed', 'answer', $id);
        dtAOk();
    }
    case 'export_csv': {
        $f = $body['filters'] ?? [];
        $w = ['a.phi_flag = 0', 'a.redacted_at IS NULL'];
        $params = [];
        if (!empty($f['campaign_id'])) { $w[] = 'r.campaign_id = ?'; $params[] = (int)$f['campaign_id']; }
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="survey-responses.csv"');
        $q = $pdo->prepare("SELECT r.id, p.name AS practice, u.email, r.respondent_role, r.submitted_at,
                a.question_key, a.value_text, a.value_num, a.na_flag, c.choice AS consent
            FROM survey_answers a
            JOIN survey_responses r ON r.id = a.response_id
            JOIN practices p ON p.id = r.practice_id
            JOIN users u ON u.id = r.user_id
            LEFT JOIN survey_consents c ON c.response_id = r.id
            WHERE " . implode(' AND ', $w) . " ORDER BY r.id, a.question_key");
        $q->execute($params);
        $out = fopen('php://output', 'w');
        fputcsv($out, ['response_id', 'practice', 'email', 'role', 'submitted_at', 'question', 'value_text', 'value_num', 'n/a', 'consent']);
        while ($row = $q->fetch(PDO::FETCH_NUM)) fputcsv($out, $row);
        dtSurveyAudit($pdo, $actorId, 'responses_export', 'campaign', $f['campaign_id'] ?? null);
        exit;
    }
    case 'overview': {
        dtAOk(['stats' => dtSurveyAggregate($pdo, $body['filters'] ?? []),
            'pending_testimonials' => (int)$pdo->query("SELECT COUNT(*) FROM survey_testimonials WHERE status IN ('candidate','draft','pending_approval')")->fetchColumn(),
            'approved_testimonials' => (int)$pdo->query("SELECT COUNT(*) FROM survey_testimonials WHERE status = 'approved'")->fetchColumn(),
            'followups_required' => (int)$pdo->query("SELECT COUNT(*) FROM survey_responses WHERE followup_status = 'required'")->fetchColumn(),
        ]);
    }

    // ---------- Testimonials ----------
    case 'list_testimonials': {
        $rows = $pdo->query("SELECT t.*, p.practice_name, u.email, con.choice AS consent_choice, con.status AS consent_status
            FROM survey_testimonials t
            JOIN practices p ON p.id = t.practice_id
            JOIN users u ON u.id = t.user_id
            JOIN survey_consents con ON con.id = t.consent_id
            ORDER BY t.updated_at DESC")->fetchAll(PDO::FETCH_ASSOC);
        dtAOk(['testimonials' => $rows]);
    }
    case 'testimonial_candidates': {
        // Responses with non-private active consent and no flagged content.
        $rows = $pdo->query("SELECT r.id AS response_id, r.practice_id, p.practice_name, r.user_id, u.email,
                con.choice, con.status AS consent_status
            FROM survey_responses r
            JOIN survey_consents con ON con.response_id = r.id
            JOIN practices p ON p.id = r.practice_id
            JOIN users u ON u.id = r.user_id
            WHERE con.choice != 'private' AND con.status = 'active' AND r.has_flagged_content = 0
              AND NOT EXISTS (SELECT 1 FROM survey_testimonials t WHERE t.response_id = r.id)
            ORDER BY r.submitted_at DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
        dtAOk(['candidates' => $rows]);
    }
    case 'create_testimonial': {
        $rid = (int)($body['response_id'] ?? 0);
        $r = $pdo->prepare("SELECT r.*, con.id AS consent_id, con.choice, u.locale AS user_locale, p.country_code AS cc
            FROM survey_responses r
            JOIN survey_consents con ON con.response_id = r.id
            JOIN users u ON u.id = r.user_id
            JOIN practices p ON p.id = r.practice_id
            WHERE r.id = ? AND con.status = 'active' AND con.choice != 'private' AND r.has_flagged_content = 0");
        $r->execute([$rid]);
        $row = $r->fetch(PDO::FETCH_ASSOC) ?: dtAErr('not_eligible');
        $txt = $pdo->prepare("SELECT value_text FROM survey_answers WHERE response_id = ? AND question_key IN ('biggest_benefit','improvement') AND value_text IS NOT NULL AND phi_flag = 0 AND redacted_at IS NULL LIMIT 2");
        $txt->execute([$rid]);
        $original = implode("\n\n", array_filter($txt->fetchAll(PDO::FETCH_COLUMN)));
        $attr = ['name_practice' => 'name_practice', 'practice_only' => 'practice_only', 'anonymous' => 'anonymous'][$row['choice']] ?? 'anonymous';
        $pdo->prepare("INSERT INTO survey_testimonials (response_id, consent_id, practice_id, user_id, original_text, proposed_text, attribution_pref, status, language, country_code)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'draft', ?, ?)")
            ->execute([$rid, $row['consent_id'], $row['practice_id'], $row['user_id'], $original, $original, $attr,
                $row['user_locale'] ?: null, $row['cc'] ?: null]);
        $id = (int)$pdo->lastInsertId();
        dtSurveyAudit($pdo, $actorId, 'testimonial_create', 'testimonial', $id);
        dtAOk(['id' => $id]);
    }
    case 'update_testimonial': {
        $id = (int)($body['id'] ?? 0);
        // Editing approved/published wording or attribution invalidates the
        // customer approval — the testimonial returns to draft and (if it was
        // public) is unpublished until a fresh approval is obtained.
        $cur = $pdo->prepare("SELECT status FROM survey_testimonials WHERE id = ?");
        $cur->execute([$id]);
        $st = $cur->fetchColumn() ?: dtAErr('not_found', 404);
        if ($st === 'withdrawn') dtAErr('bad_state');
        $reapprove = in_array($st, ['approved', 'published'], true);
        $pdo->prepare("UPDATE survey_testimonials SET proposed_text = ?, attribution_pref = ?,
            status = IF(? , 'draft', status),
            approved_at = IF(?, NULL, approved_at),
            approved_text = IF(?, NULL, approved_text),
            approved_attribution = IF(?, NULL, approved_attribution),
            unpublished_at = IF(? AND status = 'published', NOW(), unpublished_at)
            WHERE id = ?")
            ->execute([mb_substr((string)($body['proposed_text'] ?? ''), 0, 5000),
                $body['attribution_pref'] ?? 'anonymous',
                $reapprove, $reapprove, $reapprove, $reapprove, $reapprove, $id]);
        dtSurveyAudit($pdo, $actorId, $reapprove ? 'testimonial_reapproval_required' : 'testimonial_update', 'testimonial', $id);
        dtAOk(['requires_reapproval' => $reapprove]);
    }
    case 'send_testimonial_approval': {
        $id = (int)($body['id'] ?? 0);
        $t = $pdo->prepare("SELECT t.*, u.email, u.first_name, u.locale AS user_locale
            FROM survey_testimonials t JOIN users u ON u.id = t.user_id WHERE t.id = ?");
        $t->execute([$id]);
        $row = $t->fetch(PDO::FETCH_ASSOC) ?: dtAErr('not_found', 404);
        if (in_array($row['status'], ['approved', 'published', 'withdrawn'], true)) dtAErr('bad_state');
        $tok = dtSurveyTokenNew();
        // Snapshot the exact wording + attribution the customer will approve.
        $pdo->prepare("UPDATE survey_testimonials SET customer_token_hash = ?, customer_token_expires = DATE_ADD(NOW(), INTERVAL 30 DAY),
            status = 'pending_approval', review_text = proposed_text, review_attribution = attribution_pref,
            language = COALESCE(language, ?) WHERE id = ?")
            ->execute([$tok['hash'], $row['user_locale'] ?: 'en-US', $id]);
        $url = rtrim($appConfig['app_base_url'], '/') . '/testimonial-review.php?t=' . rawurlencode($tok['token']);
        require_once __DIR__ . '/survey-email.php';
        $lang = $row['user_locale'] ?: 'en-US';
        $attrLabel = dtSurveyT($lang, 'survey.testimonial.attr_' . ($row['attribution_pref'] ?: 'anonymous'));
        $send = dtSurveySendTestimonialApproval($appConfig, $row['email'], $row['first_name'] ?? '', $url,
            $row['proposed_text'] ?? '', $attrLabel, $lang);
        dtSurveyAudit($pdo, $actorId, 'testimonial_send_approval', 'testimonial', $id, ['recorded' => !empty($appConfig['test_record_emails'])]);
        dtAOk(['email_result' => $send, 'url' => $url]);
    }
    case 'set_testimonial_status': {
        $id = (int)($body['id'] ?? 0);
        $st = $body['status'] ?? '';
        if (!in_array($st, ['draft', 'pending_approval', 'approved', 'published', 'rejected', 'withdrawn'], true)) dtAErr('bad_status');
        if ($st === 'published') {
            // Publish requires: customer-approved status, active consent, exact
            // approved wording still in place, and no flagged content on the
            // source response (flagging may have happened after approval).
            $chk = $pdo->prepare("SELECT t.status, t.proposed_text, t.approved_text, con.status AS cs, r.has_flagged_content,
                    (SELECT COUNT(*) FROM survey_answers a WHERE a.response_id = t.response_id AND a.phi_flag = 1 AND a.reviewed_at IS NULL) AS unreviewed_flags
                FROM survey_testimonials t
                JOIN survey_consents con ON con.id = t.consent_id
                JOIN survey_responses r ON r.id = t.response_id
                WHERE t.id = ?");
            $chk->execute([$id]);
            $r = $chk->fetch(PDO::FETCH_ASSOC);
            if (!$r || $r['status'] !== 'approved' || $r['cs'] !== 'active') dtAErr('requires_approved_status_and_active_consent');
            if ((int)$r['has_flagged_content'] === 1 || (int)$r['unreviewed_flags'] > 0) dtAErr('flagged_content');
            if ($r['approved_text'] !== null && $r['proposed_text'] !== $r['approved_text']) dtAErr('wording_changed_requires_reapproval');
        }
        $pdo->prepare("UPDATE survey_testimonials SET status = ?,
            approved_at = IF(? = 'approved', NOW(), approved_at),
            published_at = IF(? = 'published', NOW(), published_at) WHERE id = ?")
            ->execute([$st, $st, $st, $id]);
        dtSurveyAudit($pdo, $actorId, 'testimonial_' . $st, 'testimonial', $id);
        dtAOk();
    }
    case 'unpublish_testimonial': {
        // Unpublish keeps the approval + history; the testimonial drops out of
        // public surfaces immediately (status published -> approved).
        $id = (int)($body['id'] ?? 0);
        $pdo->prepare("UPDATE survey_testimonials SET status = 'approved', unpublished_at = NOW() WHERE id = ? AND status = 'published'")
            ->execute([$id]);
        dtSurveyAudit($pdo, $actorId, 'testimonial_unpublish', 'testimonial', $id);
        dtAOk();
    }
    case 'withdraw_consent': {
        $rid = (int)($body['response_id'] ?? 0);
        $pdo->prepare("UPDATE survey_consents SET status = 'withdrawn', withdrawn_at = NOW() WHERE response_id = ?")->execute([$rid]);
        $pdo->prepare("UPDATE survey_testimonials SET status = 'withdrawn', unpublished_at = COALESCE(unpublished_at, NOW())
            WHERE response_id = ? AND status IN ('candidate','draft','pending_approval','approved','published')")->execute([$rid]);
        dtSurveyAudit($pdo, $actorId, 'consent_withdraw', 'response', $rid);
        dtAOk();
    }

    case 'record_marketing_stat': {
        $cid = (int)($body['campaign_id'] ?? 0);
        $key = preg_replace('/[^a-z0-9_.]/', '', strtolower((string)($body['metric_key'] ?? '')));
        if (!$cid || $key === '') dtAErr('campaign_and_metric_required');
        $camp = $pdo->prepare("SELECT c.*, v.survey_id FROM survey_campaigns c JOIN survey_versions v ON v.id = c.survey_version_id WHERE c.id = ?");
        $camp->execute([$cid]);
        $cr = $camp->fetch(PDO::FETCH_ASSOC) ?: dtAErr('not_found', 404);
        $calc = dtSurveyComputeStat($pdo, $cid, $key);
        $pdo->prepare("INSERT INTO survey_marketing_stats
            (survey_id, survey_version_id, campaign_id, metric_key, metric_value, claim_text,
             sample_size, respondent_count, practice_count, eligible_count,
             methodology, population_notes, supporting_json, period_end, computed_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), ?)")
            ->execute([$cr['survey_id'], $cr['survey_version_id'], $cid, $key,
                $body['metric_value'] ?? $calc['metric_value'],
                mb_substr((string)($body['claim_text'] ?? ''), 0, 500),
                $calc['respondent_count'], $calc['respondent_count'], $calc['practice_count'], $calc['eligible_count'],
                $calc['methodology'],
                mb_substr((string)($body['population_notes'] ?? 'Respondents are self-selected survey completers; results are not a representative sample of all customers.'), 0, 500),
                json_encode(['campaign' => $cr['name'], 'survey_version' => $cr['survey_version_id'],
                    'question' => $key, 'eligible_answers' => $calc['eligible_count']]),
                $actorId]);
        dtSurveyAudit($pdo, $actorId, 'marketing_stat_record', 'campaign', $cid, ['metric' => $key]);
        dtAOk(['stat_id' => (int)$pdo->lastInsertId(), 'calc' => $calc]);
    }
    case 'list_marketing_stats': {
        $rows = $pdo->query("SELECT s.*, c.name AS campaign_name, sv.title AS survey_title, v.version_no
            FROM survey_marketing_stats s
            LEFT JOIN survey_campaigns c ON c.id = s.campaign_id
            LEFT JOIN survey_versions v ON v.id = s.survey_version_id
            LEFT JOIN surveys sv ON sv.id = s.survey_id
            ORDER BY s.computed_at DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
        dtAOk(['stats' => $rows]);
    }
    case 'set_stat_status': {
        $id = (int)($body['id'] ?? 0);
        $st = $body['status'] ?? '';
        if (!in_array($st, ['approved', 'retracted'], true)) dtAErr('bad_status');
        $pdo->prepare("UPDATE survey_marketing_stats SET status = ?, reviewed_by = ?, reviewed_at = NOW(), review_notes = ? WHERE id = ?")
            ->execute([$st, $actorId, mb_substr((string)($body['notes'] ?? ''), 0, 500), $id]);
        dtSurveyAudit($pdo, $actorId, 'marketing_stat_' . $st, 'stat', $id);
        dtAOk();
    }
    case 'trends': {
        dtAOk(['trends' => dtSurveyTrends($pdo)]);
    }
    case 'preview_email': {
        // Renders a localized template with sample personalization — never
        // sends email or touches invitations.
        $type = in_array($body['type'] ?? '', ['invite', 'reminder', 'testimonial'], true) ? $body['type'] : 'invite';
        $lang = preg_match('/^[a-z]{2}-[A-Z]{2}$/', (string)($body['lang'] ?? '')) ? $body['lang'] : 'en-US';
        require_once __DIR__ . '/survey-email.php';
        $m = dtSurveyEmailBuild($type, $lang, [
            'first_name' => (string)($body['first_name'] ?? 'Jordan'),
            'url' => '#survey-link',
            'optout_url' => '#opt-out',
            'proposed_text' => (string)($body['proposed_text'] ?? 'Sample testimonial wording shown for preview.'),
            'attribution_label' => dtSurveyT($lang, 'survey.testimonial.attr_anonymous'),
        ]);
        dtAOk(['subject' => $m['subject'], 'html' => $m['html'], 'lang' => $lang, 'type' => $type]);
    }
    case 'campaign_report': {
        $cid = (int)($body['campaign_id'] ?? $_GET['campaign_id'] ?? 0);
        dtAOk(['report' => dtSurveyReporting($pdo, $cid)]);
    }
    case 'set_followup_meta': {
        $id = (int)($body['id'] ?? 0);
        $prio = in_array($body['priority'] ?? '', ['low','normal','high','urgent'], true) ? $body['priority'] : 'normal';
        $due = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($body['due'] ?? '')) ? $body['due'] : null;
        $pdo->prepare("UPDATE survey_responses SET followup_priority = ?, followup_due = ? WHERE id = ?")
            ->execute([$prio, $due, $id]);
        dtSurveyAudit($pdo, $actorId, 'followup_meta', 'response', $id);
        dtAOk();
    }
    case 'dismiss_invite': {
        // Authenticated user dismisses their own dashboard invite.
        $iid = (int)($body['invitation_id'] ?? 0);
        $uid = (int)($_SESSION['db_user_id'] ?? 0);
        $pdo->prepare("UPDATE survey_invitations SET dismissed_at = NOW() WHERE id = ? AND user_id = ? AND status IN ('pending','sent','opened')")
            ->execute([$iid, $uid]);
        dtAOk();
    }

    // ---------- Settings / opt-outs ----------
    case 'list_optouts': {
        $rows = $pdo->query("SELECT o.*, u.email AS user_email FROM survey_opt_outs o LEFT JOIN users u ON u.id = o.user_id ORDER BY o.created_at DESC")->fetchAll(PDO::FETCH_ASSOC);
        dtAOk(['optouts' => $rows]);
    }
    case 'add_optout': {
        $email = trim((string)($body['email'] ?? ''));
        $uid = null;
        if ($email !== '') {
            $q = $pdo->prepare("SELECT id FROM users WHERE email = ?");
            $q->execute([$email]);
            $uid = $q->fetchColumn() ?: null;
        } else {
            $uid = (int)($body['user_id'] ?? 0) ?: null;
        }
        if (!$uid && !$email) dtAErr('user_or_email_required');
        $pdo->prepare("INSERT INTO survey_opt_outs (user_id, email, scope) VALUES (?, ?, ?)")
            ->execute([$uid, $email ?: null, $body['scope'] ?? 'surveys']);
        dtSurveyAudit($pdo, $actorId, 'optout_add', 'optout', null, ['email' => $email ? '***' : null]);
        dtAOk();
    }
    case 'remove_optout': {
        $pdo->prepare("DELETE FROM survey_opt_outs WHERE id = ?")->execute([(int)($body['id'] ?? 0)]);
        dtSurveyAudit($pdo, $actorId, 'optout_remove', 'optout', (int)($body['id'] ?? 0));
        dtAOk();
    }

    default:
        dtAErr('unknown_action');
}
