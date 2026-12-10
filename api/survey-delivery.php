<?php
/**
 * Survey delivery logic — materialize, send, remind. Callable from the
 * worker endpoint, admin actions and tests. No request/output handling.
 */

require_once __DIR__ . '/survey-store.php';
require_once __DIR__ . '/survey-email.php';
require_once __DIR__ . '/notification-preferences.php';
require_once __DIR__ . '/feature-flags.php';

function dtSurveyOptOutUrl(array $appConfig, int $userId, string $email): string
{
    $base = rtrim($appConfig['app_base_url'] ?? '', '/');
    return $base . '/survey.php?optout=' . rawurlencode(base64_encode($userId . '|' . hash_hmac('sha256', $email, 'dt-survey-optout')));
}

function dtSurveyNotifyUser(PDO $pdo, array $appConfig, array $inv, array $campaign, string $url): ?int
{
    $channels = dtSurveyDecodeJson($campaign['channels_json'] ?? null);
    if (empty($channels['inapp'])) return null;
    try {
        $preview = 'We\'d love your feedback — take our 1-minute survey.';
        $pdo->prepare("INSERT INTO user_notifications
            (user_id, practice_id, notification_type, from_user_id, from_user_name, preview_text, metadata_json, expires_at)
            VALUES (?, ?, 'survey_invite', ?, 'DentaTrak', ?, ?, ?)")
            ->execute([
                $inv['user_id'], $inv['practice_id'],
                $campaign['created_by'] ?: 1,
                $preview,
                json_encode(['survey_url' => $url, 'campaign_id' => $campaign['id']]),
                $inv['expires_at'],
            ]);
        return (int)$pdo->lastInsertId();
    } catch (Throwable $e) {
        error_log('survey notification insert failed: ' . $e->getMessage());
        return null;
    }
}

function dtSurveyDeliveryPass(PDO $pdo, array $appConfig, bool $dryRun = false): array
{
    $stats = ['campaigns' => 0, 'materialized' => 0, 'sent' => 0, 'reminded' => 0, 'skipped' => [], 'errors' => []];
    if (!dtSurveySchemaReady($pdo)) return $stats;
    // Production fails safe without a dedicated SURVEY_TOKEN_KEY — no
    // deliveries are attempted rather than minting undecryptable tokens.
    if (dtSurveyTokenKey($appConfig) === null) {
        $stats['errors'][] = 'SURVEY_TOKEN_KEY missing — delivery aborted';
        return $stats;
    }

    $campaigns = $pdo->query("SELECT * FROM survey_campaigns WHERE status = 'active'")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($campaigns as $campaign) {
        $stats['campaigns']++;
        $m = dtSurveyMaterialize($pdo, $campaign, $appConfig);
        $resolved = dtSurveyResolveAudience($pdo, dtSurveyDecodeJson($campaign["audience_json"] ?? null));
        $eligibleUsers = [];
        foreach ($resolved["recipients"] as $r) $eligibleUsers[(int)$r["user_id"]] = true;
        $stats['materialized'] += $m['created'];

        $due = $pdo->prepare("SELECT * FROM survey_invitations
            WHERE campaign_id = ? AND status = 'pending' AND send_after IS NOT NULL AND send_after <= NOW()
            LIMIT 200");
        $due->execute([$campaign['id']]);
        foreach ($due->fetchAll(PDO::FETCH_ASSOC) as $inv) {
            $skip = dtSurveyRevalidate($pdo, $inv, $campaign, $eligibleUsers);
            if ($skip) {
                $pdo->prepare("UPDATE survey_invitations SET status = 'cancelled' WHERE id = ? AND status = 'pending'")
                    ->execute([$inv['id']]);
                $stats['skipped'][] = ['invitation' => $inv['id'], 'reason' => $skip];
                continue;
            }
            // Atomic claim: only the pass that flips pending->sent proceeds.
            $claim = $pdo->prepare("UPDATE survey_invitations SET status = 'sent', sent_at = NOW() WHERE id = ? AND status = 'pending'");
            $claim->execute([$inv['id']]);
            if ($claim->rowCount() === 0) continue;

            $uq = $pdo->prepare("SELECT email, first_name, locale FROM users WHERE id = ?");
            $uq->execute([$inv['user_id']]);
            $u = $uq->fetch(PDO::FETCH_ASSOC);
            if (!$u) continue;
            $uLocale = $u['locale'] ?: 'en-US';

            $channels = dtSurveyDecodeJson($campaign['channels_json'] ?? null);
            $notificationId = null;
            $emailOk = true;
            $url = '';
            $res = null;

            // Reuse the materialized token so previously delivered links stay
            // valid; only mint a new one when token_enc is absent (legacy rows).
            $rawToken = dtSurveyTokenDecrypt($inv['token_enc'] ?? null, $appConfig);
            if (!$rawToken) {
                $t = dtSurveyTokenNew();
                $rawToken = $t['token'];
                $pdo->prepare("UPDATE survey_invitations SET token_hash = ?, token_enc = ? WHERE id = ?")
                    ->execute([$t['hash'], dtSurveyTokenEncrypt($t['token'], $appConfig), $inv['id']]);
            }
            $url = dtSurveyInviteUrl($appConfig, $rawToken);

            if (!empty($channels['email'])) {
                if (!userWantsEmailNotification($pdo, (int)$inv['user_id'], (int)$inv['practice_id'], ['survey'])) {
                    $emailOk = false;
                } elseif (!$dryRun) {
                    $optOut = dtSurveyOptOutUrl($appConfig, (int)$inv['user_id'], $u['email']);
                    $res = dtSurveySendInvite($appConfig, $u['email'], $u['first_name'] ?? '', $url, $optOut, $uLocale);
                    $emailOk = !empty($res['success']);
                }
            }

            if (!empty($channels['inapp']) && !$dryRun) {
                $notificationId = dtSurveyNotifyUser($pdo, $appConfig, $inv, $campaign, $url);
            }

            if (!$emailOk && empty($channels['inapp'])) {
                $pdo->prepare("UPDATE survey_invitations SET status = 'pending' WHERE id = ?")->execute([$inv['id']]);
                $stats['skipped'][] = ['invitation' => $inv['id'], 'reason' => 'no deliverable channel'];
                continue;
            }
            if ($res !== null && empty($res['success'])) {
                $pdo->prepare("UPDATE survey_invitations SET status = 'bounced' WHERE id = ?")->execute([$inv['id']]);
                $stats['skipped'][] = ['invitation' => $inv['id'], 'reason' => 'email failed'];
                continue;
            }
            $pdo->prepare("UPDATE survey_invitations SET channel_sent_json = ?, notification_id = ? WHERE id = ?")
                ->execute([json_encode(['email' => $emailOk, 'inapp' => $notificationId !== null]), $notificationId, $inv['id']]);
            $stats['sent']++;
        }

        // Reminders — nonrespondents only, capped by max_reminders.
        $maxR = (int)(dtSurveyDecodeJson($campaign['schedule_json'] ?? null)['max_reminders'] ?? 0);
        if ($maxR > 0) {
            $rems = $pdo->prepare("SELECT * FROM survey_invitations
                WHERE campaign_id = ? AND status IN ('sent','opened')
                  AND reminder_due_at IS NOT NULL AND reminder_due_at <= NOW()
                  AND reminder_count < ?
                LIMIT 200");
            $rems->execute([$campaign['id'], $maxR]);
            foreach ($rems->fetchAll(PDO::FETCH_ASSOC) as $inv) {
                $claim = $pdo->prepare("UPDATE survey_invitations
                    SET reminder_count = reminder_count + 1, last_reminder_at = NOW()
                    WHERE id = ? AND status IN ('sent','opened') AND reminder_count < ?");
                $claim->execute([$inv['id'], $maxR]);
                if ($claim->rowCount() === 0) continue;
                $skip = dtSurveyRevalidate($pdo, $inv, $campaign, $eligibleUsers);
                if ($skip) { $stats['skipped'][] = ['invitation' => $inv['id'], 'reason' => $skip]; continue; }

                $uq = $pdo->prepare("SELECT email, first_name, locale FROM users WHERE id = ?");
                $uq->execute([$inv['user_id']]);
                $u = $uq->fetch(PDO::FETCH_ASSOC);
                if (!$u) continue;
                $uLocale = $u['locale'] ?: 'en-US';
                if (!userWantsEmailNotification($pdo, (int)$inv['user_id'], (int)$inv['practice_id'], ['survey'])) continue;
                $channels = dtSurveyDecodeJson($campaign['channels_json'] ?? null);
                if (empty($channels['email'])) continue;

                // Same token as the original invite — the reminder link must
                // not invalidate the previously delivered invitation link.
                $rawToken = dtSurveyTokenDecrypt($inv['token_enc'] ?? null, $appConfig);
                if (!$rawToken) {
                    $t = dtSurveyTokenNew();
                    $rawToken = $t['token'];
                    $pdo->prepare("UPDATE survey_invitations SET token_hash = ?, token_enc = ? WHERE id = ?")
                        ->execute([$t['hash'], dtSurveyTokenEncrypt($t['token'], $appConfig), $inv['id']]);
                }
                $url = dtSurveyInviteUrl($appConfig, $rawToken);
                if (!$dryRun) {
                    $optOut = dtSurveyOptOutUrl($appConfig, (int)$inv['user_id'], $u['email']);
                    $res = dtSurveySendReminder($appConfig, $u['email'], $u['first_name'] ?? '', $url, $optOut, $uLocale);
                    if (empty($res['success'])) $stats['skipped'][] = ['invitation' => $inv['id'], 'reason' => 'reminder email failed'];
                }
                $stats['reminded']++;
            }
        }
    }
    return $stats;
}
