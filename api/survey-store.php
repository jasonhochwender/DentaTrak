<?php
/**
 * Customer Feedback core store — pure persistence + business logic.
 *
 * Owns: schema-ready check, audience resolution, invitation materialization,
 * delivery scheduling math, response submission, consent, follow-up flags,
 * PHI flag heuristics, aggregation, testimonial helpers, opt-outs.
 *
 * No session/output code — callable from admin API, public endpoint, worker, tests.
 */

function dtSurveySchemaReady(PDO $pdo): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $q = $pdo->query("SHOW TABLES LIKE 'surveys'");
        $ready = (bool)$q->fetchColumn();
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

function dtSurveyAudit(PDO $pdo, ?int $actorId, string $action, string $type, ?int $id, array $detail = []): void
{
    try {
        $pdo->prepare("INSERT INTO survey_audit_log (actor_user_id, action, entity_type, entity_id, detail_json)
            VALUES (?, ?, ?, ?, ?)")
            ->execute([$actorId, $action, $type, $id, $detail ? json_encode($detail) : null]);
    } catch (Throwable $e) { /* audit must never break the flow */ }
}

function dtSurveyTokenNew(): array
{
    $raw = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
    return ['token' => $raw, 'hash' => hash('sha256', $raw)];
}

function dtSurveyInviteUrl(array $appConfig, string $token): string
{
    $base = rtrim($appConfig['app_base_url'] ?? '', '/');
    return $base . '/survey.php?t=' . rawurlencode($token);
}

function dtSurveyDecodeJson(?string $json): array
{
    $d = $json ? json_decode($json, true) : null;
    return is_array($d) ? $d : [];
}

/**
 * Resolve campaign audience criteria into eligible recipients + exclusions.
 * Criteria keys: practice_ids, exclude_practice_ids, user_ids, groups ('fabg'),
 * plans (effective subscription_plan slugs), trial_status ('trialing','active','expired','any'),
 * trial_expires_in_days {min,max}, paid (bool), roles ('owner','staff'), countries, active_only.
 */
function dtSurveyResolveAudience(PDO $pdo, array $criteria): array
{
    $recipients = [];
    $exclusions = [];

    $sql = "SELECT pu.user_id, pu.practice_id, pu.is_owner, pu.role AS pu_role,
                   u.email, u.first_name, u.last_name, u.is_active AS user_active,
                   p.practice_name, p.is_active AS practice_active, p.country_code,
                   p.fabg_pilot, p.created_at AS practice_created_at,
                   p.subscription_plan, p.subscription_status AS sub_status, p.trial_ends_at,
                   s.created_at AS sub_created_at
            FROM practice_users pu
            JOIN users u ON u.id = pu.user_id
            JOIN practices p ON p.id = pu.practice_id
            LEFT JOIN practice_users owner_pu ON owner_pu.practice_id = pu.practice_id AND owner_pu.is_owner = 1
            LEFT JOIN subscriptions s ON s.owner_user_id = owner_pu.user_id";
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

    $practiceIds = array_map('intval', $criteria['practice_ids'] ?? []);
    $userIds = array_map('intval', $criteria['user_ids'] ?? []);
    $groups = $criteria['groups'] ?? [];
    $plans = $criteria['plans'] ?? [];
    $trialStatus = $criteria['trial_status'] ?? 'any';
    $expiresIn = $criteria['trial_expires_in_days'] ?? null;
    $paid = $criteria['paid'] ?? null;
    $roles = $criteria['roles'] ?? ['owner', 'staff'];
    $countries = $criteria['countries'] ?? [];
    $excludePractices = array_map('intval', $criteria['exclude_practice_ids'] ?? []);
    $activeOnly = ($criteria['active_only'] ?? true) !== false;
    $all = !empty($criteria['all']); // explicit "All Customers" opt-in — never implied by empty config
    $hasAnyCriteria = $practiceIds || $userIds || $groups || $plans || $countries
        || $paid !== null || $trialStatus !== 'any' || $expiresIn || $excludePractices;
    $now = time();

    foreach ($rows as $r) {
        $uid = (int)$r['user_id'];
        $pid = (int)$r['practice_id'];
        $key = $pid . ':' . $uid;
        $why = null;

        if ($activeOnly && (!$r['user_active'] || !$r['practice_active'])) {
            $why = 'inactive account or practice';
        } elseif (in_array($pid, $excludePractices, true)) {
            $why = 'excluded practice';
        } elseif (!$all && !$hasAnyCriteria) {
            $why = 'empty audience configuration (All Customers must be selected explicitly)';
        } else {
            $explicit = ($practiceIds && in_array($pid, $practiceIds, true))
                || ($userIds && in_array($uid, $userIds, true));
            $matchesGroup = !$groups || (in_array('fabg', $groups, true) && (int)$r['fabg_pilot'] === 1);
            $matchesPlan = !$plans || in_array($r['subscription_plan'] ?? '', $plans, true);
            $matchesCountry = !$countries || in_array($r['country_code'] ?? '', $countries, true);

            $isPaid = ($r['sub_status'] ?? '') === 'active' && empty($r['trial_ends_at']);
            $matchesPaid = $paid === null || ((bool)$paid === $isPaid);

            $isTrialing = !empty($r['trial_ends_at']) && strtotime($r['trial_ends_at']) > $now;
            $expired = !empty($r['trial_ends_at']) && strtotime($r['trial_ends_at']) <= $now;
            $matchesTrial = $trialStatus === 'any'
                || ($trialStatus === 'trialing' && $isTrialing)
                || ($trialStatus === 'expired' && $expired)
                || ($trialStatus === 'active' && !$isTrialing && ($r['sub_status'] ?? '') === 'active');

            $matchesWindow = true;
            if ($expiresIn && !empty($r['trial_ends_at'])) {
                $days = (int)floor((strtotime($r['trial_ends_at']) - $now) / 86400);
                $min = $expiresIn['min'] ?? null;
                $max = $expiresIn['max'] ?? null;
                $matchesWindow = ($min === null || $days >= $min) && ($max === null || $days <= $max);
            } elseif ($expiresIn && empty($r['trial_ends_at'])) {
                $matchesWindow = false;
            }

            $rRole = (int)$r['is_owner'] === 1 ? 'owner' : 'staff';
            $matchesRole = in_array($rRole, $roles, true)
                || ($rRole === 'staff' && in_array('staff', $roles, true) && in_array($r['pu_role'], ['admin', 'user'], true));

            if (!($explicit || $all || ($matchesGroup && $matchesPlan && $matchesCountry && $matchesPaid && $matchesTrial && $matchesWindow && $matchesRole))) {
                $why = 'does not match targeting criteria';
            }
        }

        if ($why) {
            $exclusions[] = ['practice_id' => $pid, 'practice_name' => $r['practice_name'], 'user_id' => $uid, 'email' => $r['email'], 'reason' => $why];
        } else {
            $recipients[$key] = [
                'practice_id' => $pid,
                'practice_name' => $r['practice_name'],
                'user_id' => $uid,
                'email' => $r['email'],
                'first_name' => $r['first_name'],
                'respondent_role' => (int)$r['is_owner'] === 1 ? 'owner' : 'staff',
                'trial_ends_at' => $r['trial_ends_at'],
                'practice_created_at' => $r['practice_created_at'],
                'sub_created_at' => $r['sub_created_at'],
                'sub_status' => $r['sub_status'],
            ];
        }
    }

    return ['recipients' => array_values($recipients), 'exclusions' => $exclusions];
}

function dtSurveyUserOptedOut(PDO $pdo, int $userId, ?string $email): bool
{
    $q = $pdo->prepare("SELECT 1 FROM survey_opt_outs WHERE (user_id = ? OR (email IS NOT NULL AND email = ?)) LIMIT 1");
    $q->execute([$userId, $email]);
    return (bool)$q->fetchColumn();
}

/** Fatigue guard: another campaign already has an outstanding invite for this user. */
function dtSurveyHasOutstandingInvite(PDO $pdo, int $userId, int $excludeCampaignId): bool
{
    $q = $pdo->prepare("SELECT 1 FROM survey_invitations i
        JOIN survey_campaigns c ON c.id = i.campaign_id
        WHERE i.user_id = ? AND i.campaign_id != ? AND c.status IN ('active','paused')
          AND i.status IN ('pending','sent','opened')
          AND (i.expires_at IS NULL OR i.expires_at > NOW())
        LIMIT 1");
    $q->execute([$userId, $excludeCampaignId]);
    return (bool)$q->fetchColumn();
}

function dtSurveyComputeSendAfter(array $schedule, array $recipient, int $now): ?int
{
    $mode = $schedule['mode'] ?? 'immediate';
    switch ($mode) {
        case 'immediate':
            return $now;
        case 'fixed_date':
            return !empty($schedule['send_at']) ? strtotime($schedule['send_at']) : null;
        case 'trial_relative':
            $days = (int)($schedule['invite_before_expiry_days'] ?? 20);
            $te = $recipient['trial_ends_at'] ?? null;
            return $te ? strtotime($te) - $days * 86400 : null;
        case 'after_registration':
            $days = (int)($schedule['days_after_registration'] ?? 0);
            $base = $recipient['practice_created_at'] ?? null;
            return $base ? strtotime($base) + $days * 86400 : null;
        case 'after_subscription':
            $days = (int)($schedule['days_after_subscription'] ?? 0);
            $base = $recipient['sub_created_at'] ?? null;
            return $base ? strtotime($base) + $days * 86400 : null;
        case 'manual':
        default:
            return null;
    }
}

function dtSurveyComputeReminderDue(array $schedule, array $recipient, int $sentAt): ?int
{
    if ((int)($schedule['max_reminders'] ?? 0) <= 0) return null;
    if (($schedule['mode'] ?? '') === 'trial_relative' && !empty($recipient['trial_ends_at'])) {
        $days = (int)($schedule['reminder_before_expiry_days'] ?? 8);
        return strtotime($recipient['trial_ends_at']) - $days * 86400;
    }
    $days = (int)($schedule['reminder_after_days'] ?? 0);
    return $days > 0 ? $sentAt + $days * 86400 : null;
}

/**
 * Materialize pending invitations for a campaign (idempotent via unique key).
 * Returns [created, skipped_fatigue].
 */
function dtSurveyMaterialize(PDO $pdo, array $campaign, array $appConfig = []): array
{
    $audience = dtSurveyDecodeJson($campaign['audience_json'] ?? null);
    $schedule = dtSurveyDecodeJson($campaign['schedule_json'] ?? null);
    $resolved = dtSurveyResolveAudience($pdo, $audience);
    $now = time();
    $ttlDays = (int)($schedule['token_ttl_days'] ?? 45);
    $created = 0;
    $fatigued = 0;
    $ins = $pdo->prepare("INSERT IGNORE INTO survey_invitations
        (campaign_id, practice_id, user_id, respondent_role, token_hash, token_enc, status, send_after, reminder_due_at, expires_at)
        VALUES (?, ?, ?, ?, ?, ?, 'pending', ?, ?, ?)");
    foreach ($resolved['recipients'] as $r) {
        if (!empty($campaign['fatigue_guard']) && dtSurveyHasOutstandingInvite($pdo, (int)$r['user_id'], (int)$campaign['id'])) {
            $fatigued++;
            continue;
        }
        $sendAfter = dtSurveyComputeSendAfter($schedule, $r, $now);
        $reminderDue = dtSurveyComputeReminderDue($schedule, $r, $now);
        $expiresAt = $sendAfter ? date('Y-m-d H:i:s', $sendAfter + $ttlDays * 86400)
            : date('Y-m-d H:i:s', $now + $ttlDays * 86400);
        $t = dtSurveyTokenNew();
        $enc = $appConfig ? dtSurveyTokenEncrypt($t['token'], $appConfig) : null;
        $ins->execute([
            $campaign['id'], $r['practice_id'], $r['user_id'], $r['respondent_role'], $t['hash'], $enc,
            $sendAfter ? date('Y-m-d H:i:s', $sendAfter) : null,
            $reminderDue ? date('Y-m-d H:i:s', $reminderDue) : null,
            $expiresAt,
        ]);
        if ($ins->rowCount() > 0) $created++;
    }
    return ['created' => $created, 'fatigued' => $fatigued, 'resolved' => count($resolved['recipients'])];
}

/** Revalidate a pending invitation right before delivery. Returns reason string or null. */
function dtSurveyRevalidate(PDO $pdo, array $inv, array $campaign, ?array $eligibleUsers = null): ?string
{
    $q = $pdo->prepare("SELECT u.is_active AS ua, p.is_active AS pa, u.email
        FROM users u JOIN practices p ON p.id = ? WHERE u.id = ?");
    $q->execute([$inv['practice_id'], $inv['user_id']]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if (!$r || !$r['ua'] || !$r['pa']) return 'inactive user or practice';
    // Send-time re-check against the campaign audience as resolved now.
    if ($eligibleUsers !== null && !isset($eligibleUsers[(int)$inv['user_id']])) return 'no longer matches audience';
    if (dtSurveyUserOptedOut($pdo, (int)$inv['user_id'], $r['email'])) return 'opted out';
    if (!empty($campaign['fatigue_guard']) && dtSurveyHasOutstandingInvite($pdo, (int)$inv['user_id'], (int)$campaign['id'])) return 'outstanding invite in another campaign';
    return null;
}

function dtSurveyDetectPhi(string $text): bool
{
    $t = trim($text);
    if ($t === '') return false;
    $patterns = [
        '/\b\d{3}[-.\s]\d{3}[-.\s]\d{4}\b/',                    // phone
        '/\b\d{3}[-\s]\d{2}[-\s]\d{4}\b/',                      // ssn-like
        '/\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\b/i',         // email
        '/\b(dob|date of birth)\b/i',
        '/\bpatient[:#]?\s+[A-Z][a-z]+\s+[A-Z][a-z]+\b/',       // "patient John Smith"
        '/\b(mrn|medical record)\s*#?\s*\d+/i',
    ];
    foreach ($patterns as $p) if (preg_match($p, $t)) return true;
    return false;
}

function dtSurveyValidateAnswers(array $def, array $answers): array
{
    $errors = [];
    foreach (($def['questions'] ?? []) as $q) {
        $key = $q['key'];
        $v = $answers[$key] ?? null;
        $isNa = is_array($v) && !empty($v['na']);
        $val = is_array($v) ? ($v['value'] ?? null) : $v;
        $empty = $val === null || $val === '' || (is_array($val) && !$val);
        if (!empty($q['required']) && $empty && !$isNa) {
            $errors[$key] = 'required';
            continue;
        }
        if ($empty) continue;
        switch ($q['type']) {
            case 'rating5':
                if (!$isNa && (!is_numeric($val) || (int)$val < 1 || (int)$val > 5)) $errors[$key] = 'invalid rating';
                break;
            case 'single':
                if (!in_array($val, $q['options'] ?? [], true)) $errors[$key] = 'invalid option';
                break;
            case 'multi':
                if (!is_array($val) || array_diff($val, $q['options'] ?? [])) $errors[$key] = 'invalid option';
                break;
            case 'yesno':
                if (!in_array($val, ['yes', 'no'], true)) $errors[$key] = 'invalid';
                break;
            case 'text':
                if (!is_string($val) || mb_strlen($val) > 5000) $errors[$key] = 'invalid text';
                break;
        }
        if ($isNa && empty($q['na_allowed'])) $errors[$key] = 'n/a not allowed';
    }
    return $errors;
}

function dtSurveyFlagReasons(array $def, array $answers): array
{
    $reasons = [];
    foreach (($def['questions'] ?? []) as $q) {
        $v = $answers[$q['key']] ?? null;
        $val = is_array($v) ? ($v['value'] ?? null) : $v;
        $na = is_array($v) && !empty($v['na']);
        if ($na || $val === null) continue;
        if ($q['type'] === 'rating5' && in_array($q['key'], ['ease_of_use', 'usefulness', 'value', 'responsiveness'], true)
            && (int)$val <= 2) {
            $reasons[] = $q['key'] . '_low_rating';
        }
        if ($q['key'] === 'subscription_intent' && in_array($val, ['Undecided', 'Probably will not', 'Definitely will not'], true)) {
            $reasons[] = 'intent_' . strtolower(str_replace(' ', '_', $val));
        }
    }
    return $reasons;
}

/**
 * Submit a response transactionally. Returns ['ok'=>true,'response_id'=>N] or ['ok'=>false,'error'=>...].
 * Safe against concurrent submits: invitation row is locked FOR UPDATE and
 * responses.invitation_id is unique.
 */
function dtSurveySubmit(PDO $pdo, array $inv, array $version, array $answers, ?string $consentChoice): array
{
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare("SELECT status FROM survey_invitations WHERE id = ? FOR UPDATE");
        $lock->execute([$inv['id']]);
        $status = $lock->fetchColumn();
        if ($status === 'completed') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'already_completed'];
        }
        if ($status !== 'sent' && $status !== 'opened' && $status !== 'pending') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'invitation_' . $status];
        }

        $def = dtSurveyDecodeJson($version['definition_json']);
        $errors = dtSurveyValidateAnswers($def, $answers);
        if ($errors) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'validation', 'fields' => $errors];
        }

        $pdo->prepare("INSERT INTO survey_responses
            (invitation_id, campaign_id, survey_version_id, practice_id, user_id, respondent_role)
            VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([$inv['id'], $inv['campaign_id'], $version['id'], $inv['practice_id'], $inv['user_id'], $inv['respondent_role']]);
        $responseId = (int)$pdo->lastInsertId();

        $insA = $pdo->prepare("INSERT INTO survey_answers
            (response_id, question_key, value_text, value_num, na_flag, phi_flag)
            VALUES (?, ?, ?, ?, ?, ?)");
        $hasFlagged = false;
        foreach (($def['questions'] ?? []) as $q) {
            $key = $q['key'];
            $v = $answers[$key] ?? null;
            if ($v === null) continue;
            $na = is_array($v) && !empty($v['na']) ? 1 : 0;
            $val = is_array($v) ? ($v['value'] ?? null) : $v;
            if ($na) { $val = null; }
            $phi = 0;
            $text = null; $num = null;
            if ($q['type'] === 'rating5' || $q['type'] === 'yesno') {
                $num = is_numeric($val) ? (int)$val : null;
                $text = is_string($val) ? $val : null;
            } elseif ($q['type'] === 'single') {
                $text = is_string($val) ? $val : null;
            } elseif ($q['type'] === 'multi') {
                $text = is_array($val) ? json_encode(array_values($val)) : null;
            } else {
                $text = is_string($val) ? $val : null;
                if ($text && dtSurveyDetectPhi($text)) { $phi = 1; $hasFlagged = true; }
            }
            $insA->execute([$responseId, $key, $text, $num, $na, $phi]);
        }

        $reasons = dtSurveyFlagReasons($def, $answers);
        $followup = $reasons ? 'required' : 'new';
        $ctx = dtSurveyContextSnapshot($pdo, (int)$inv['practice_id']);
        $pdo->prepare("UPDATE survey_responses SET flag_reasons_json = ?, followup_status = ?, has_flagged_content = ?, context_json = ? WHERE id = ?")
            ->execute([$reasons ? json_encode($reasons) : null, $followup, $hasFlagged ? 1 : 0, json_encode($ctx), $responseId]);

        $choice = in_array($consentChoice, ['name_practice', 'practice_only', 'anonymous', 'private'], true)
            ? $consentChoice : 'private';
        $wording = $def['consent']['wording_version'] ?? 'v1';
        $pdo->prepare("INSERT INTO survey_consents
            (response_id, user_id, practice_id, survey_version_id, choice, wording_version)
            VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([$responseId, $inv['user_id'], $inv['practice_id'], $version['id'], $choice, $wording]);

        $pdo->prepare("UPDATE survey_invitations SET status = 'completed', completed_at = NOW() WHERE id = ?")
            ->execute([$inv['id']]);

        // Close the in-app invite notification so no stale prompt remains.
        if (!empty($inv['notification_id'])) {
            $pdo->prepare("UPDATE user_notifications SET is_read = 1, read_at = NOW(), dismissed_at = NOW() WHERE id = ?")
                ->execute([$inv['notification_id']]);
        }

        // Incentive eligibility (schema-level; disabled unless campaign enables it).
        $camp = $pdo->prepare("SELECT incentive_json FROM survey_campaigns WHERE id = ?");
        $camp->execute([$inv['campaign_id']]);
        $inc = dtSurveyDecodeJson($camp->fetchColumn() ?: null);
        if (!empty($inc['enabled'])) {
            $pdo->prepare("INSERT IGNORE INTO survey_incentives (campaign_id, response_id, type, reward_value, disclosure_required)
                VALUES (?, ?, ?, ?, 1)")
                ->execute([$inv['campaign_id'], $responseId, $inc['type'] ?? null, $inc['value'] ?? null]);
        }

        $pdo->commit();
        return ['ok' => true, 'response_id' => $responseId];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (strpos($e->getMessage(), 'uq_invitation') !== false || strpos($e->getMessage(), 'Duplicate') !== false) {
            return ['ok' => false, 'error' => 'already_completed'];
        }
        error_log('dtSurveySubmit failed: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'server_error'];
    }
}

/**
 * Aggregated reporting. Excludes test invites and N/A from rating math.
 * Filters: campaign_id, survey_id, practice_id, group ('fabg'), from, to, sub_status, role.
 */
function dtSurveyAggregate(PDO $pdo, array $f): array
{
    $w = ['i.is_test = 0'];
    $params = [];
    if (!empty($f['campaign_id'])) { $w[] = 'r.campaign_id = ?'; $params[] = $f['campaign_id']; }
    if (!empty($f['survey_id'])) { $w[] = 'sv.survey_id = ?'; $params[] = $f['survey_id']; }
    if (!empty($f['practice_id'])) { $w[] = 'r.practice_id = ?'; $params[] = $f['practice_id']; }
    if (!empty($f['group']) && $f['group'] === 'fabg') { $w[] = 'p.fabg_pilot = 1'; }
    if (!empty($f['from'])) { $w[] = 'r.submitted_at >= ?'; $params[] = $f['from'] . ' 00:00:00'; }
    if (!empty($f['to'])) { $w[] = 'r.submitted_at <= ?'; $params[] = $f['to'] . ' 23:59:59'; }
    if (!empty($f['role'])) { $w[] = 'r.respondent_role = ?'; $params[] = $f['role']; }
    $where = implode(' AND ', $w);

    $sql = "FROM survey_responses r
        JOIN survey_versions sv ON sv.id = r.survey_version_id
        JOIN practices p ON p.id = r.practice_id
        LEFT JOIN survey_invitations i ON i.id = r.invitation_id
        WHERE $where";

    $qc = $pdo->prepare("SELECT COUNT(*) $sql");
    $qc->execute($params);
    $total = (int)$qc->fetchColumn();

    $practices = $pdo->prepare("SELECT COUNT(DISTINCT r.practice_id) $sql");
    $practices->execute($params);
    $practiceCount = (int)$practices->fetchColumn();

    $perQ = [];
    $qa = $pdo->prepare("SELECT a.question_key,
            COUNT(*) AS answers,
            SUM(a.na_flag) AS na_count,
            AVG(CASE WHEN a.na_flag = 0 AND a.value_num IS NOT NULL THEN a.value_num END) AS avg_num
        FROM survey_answers a JOIN survey_responses r ON r.id = a.response_id
        JOIN survey_versions sv ON sv.id = r.survey_version_id
        JOIN practices p ON p.id = r.practice_id
        LEFT JOIN survey_invitations i ON i.id = r.invitation_id
        WHERE $where
        GROUP BY a.question_key");
    $qa->execute($params);
    foreach ($qa->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $perQ[$row['question_key']] = $row;
    }

    // Response-rate funnel for the filtered campaign(s).
    $funnel = [];
    if (!empty($f['campaign_id'])) {
        $qf = $pdo->prepare("SELECT
            COUNT(*) AS invited,
            SUM(status IN ('sent','opened','completed')) AS sent,
            SUM(status = 'completed') AS completed
            FROM survey_invitations WHERE campaign_id = ? AND is_test = 0");
        $qf->execute([$f['campaign_id']]);
        $funnel = $qf->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    return [
        'responses' => $total,
        'practices' => $practiceCount,
        'per_question' => $perQ,
        'funnel' => $funnel,
    ];
}

// ---------------- Phase 2 additions ----------------

/** Encrypt/decrypt a raw invitation token so reminder emails can reuse the same link. */
function dtSurveyTokenKey(array $appConfig): string
{
    $k = getenv('SURVEY_TOKEN_KEY') ?: ($_ENV['SURVEY_TOKEN_KEY'] ?? '');
    if ($k === '') {
        // Production REQUIRES a dedicated SURVEY_TOKEN_KEY — never derive
        // from another secret. The dev-only derivation below exists solely
        // so local fixtures work without provisioning a key.
        if (($appConfig['current_environment'] ?? '') !== 'development') return null;
        $k = hash('sha256', ($appConfig['resend_api_key'] ?? 'dt-local') . '|survey-token-v1');
    }
    return substr(hash('sha256', $k, true), 0, 32);
}

function dtSurveyTokenEncrypt(string $raw, array $appConfig): ?string
{
    $key = dtSurveyTokenKey($appConfig);
    if ($key === null) return null;
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt($raw, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($ct === false) return null;
    return base64_encode($iv . $tag . $ct);
}

function dtSurveyTokenDecrypt(?string $enc, array $appConfig): ?string
{
    if (!$enc) return null;
    $bin = base64_decode($enc, true);
    if ($bin === false || strlen($bin) < 29) return null;
    $iv = substr($bin, 0, 12);
    $tag = substr($bin, 12, 16);
    $ct = substr($bin, 28);
    $key = dtSurveyTokenKey($appConfig);
    if ($key === null) return null;
    $pt = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return $pt === false ? null : $pt;
}

/** Non-PHI adoption context snapshot stored with the response at submission time. */
function dtSurveyContextSnapshot(PDO $pdo, int $practiceId): array
{
    $ctx = [];
    $p = $pdo->prepare("SELECT created_at, trial_ends_at, subscription_status, subscription_plan, last_activity_at FROM practices WHERE id = ?");
    $p->execute([$practiceId]);
    $pr = $p->fetch(PDO::FETCH_ASSOC) ?: [];
    $now = time();
    if (!empty($pr['created_at'])) $ctx['practice_age_days'] = (int)floor(($now - strtotime($pr['created_at'])) / 86400);
    if (!empty($pr['trial_ends_at'])) $ctx['trial_days_remaining'] = (int)floor((strtotime($pr['trial_ends_at']) - $now) / 86400);
    $ctx['subscription_status'] = $pr['subscription_status'] ?? null;
    $ctx['last_activity_at'] = $pr['last_activity_at'] ?? null;

    $c = $pdo->prepare("SELECT COUNT(*) FROM cases_cache WHERE practice_id = ? AND archived = 0");
    $c->execute([$practiceId]);
    $ctx['active_cases'] = (int)$c->fetchColumn();
    $c = $pdo->prepare("SELECT COUNT(*) FROM cases_cache WHERE practice_id = ? AND creation_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)");
    $c->execute([$practiceId]);
    $ctx['cases_last_30d'] = (int)$c->fetchColumn();

    $u = $pdo->prepare("SELECT COUNT(*) FROM practice_users pu JOIN users u ON u.id = pu.user_id WHERE pu.practice_id = ? AND u.is_active = 1");
    $u->execute([$practiceId]);
    $ctx['active_users'] = (int)$u->fetchColumn();

    $l = $pdo->prepare("SELECT COUNT(DISTINCT case_id) FROM case_lab_assignment_periods WHERE practice_id = ? AND is_lab_snapshot = 1");
    $l->execute([$practiceId]);
    $ctx['lab_collaborated_cases'] = (int)$l->fetchColumn();

    try {
        $i = $pdo->prepare("SELECT provider, status FROM integration_connections WHERE practice_id = ?");
        $i->execute([$practiceId]);
        $ctx['integrations'] = [];
        foreach ($i->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ctx['integrations'][$r['provider']] = $r['status'];
        }
        $ctx['scanner_connected'] = !empty(array_intersect(['ds_core', 'medit'], array_keys(array_filter($ctx['integrations'], fn($s) => $s === 'active'))));
    } catch (Throwable $e) {
        $ctx['integrations'] = [];
        $ctx['scanner_connected'] = false;
    }
    $ctx['captured_at'] = date('c');
    return $ctx;
}

/** Outstanding, dashboard-eligible invitation for a user (banner source). */
function dtSurveyBannerFor(PDO $pdo, int $userId, ?int $practiceId, array $appConfig): ?array
{
    if (!dtSurveySchemaReady($pdo)) return null;
    $q = $pdo->prepare("SELECT i.*, c.name AS campaign_name, c.channels_json
        FROM survey_invitations i JOIN survey_campaigns c ON c.id = i.campaign_id
        WHERE i.user_id = ? AND c.status = 'active'
          AND i.status IN ('sent','opened','pending')
          AND i.dismissed_at IS NULL
          AND (i.expires_at IS NULL OR i.expires_at > NOW())
          AND JSON_UNQUOTE(JSON_EXTRACT(c.channels_json, '$.dashboard')) IN ('true', '1', '1.0')
        ORDER BY i.created_at DESC LIMIT 1");
    $q->execute([$userId]);
    $inv = $q->fetch(PDO::FETCH_ASSOC);
    if (!$inv) return null;
    if ($practiceId !== null && (int)$inv['practice_id'] !== $practiceId) return null;
    if (dtSurveyUserOptedOut($pdo, $userId, null)) return null;
    $raw = dtSurveyTokenDecrypt($inv['token_enc'] ?? null, $appConfig);
    if (!$raw) return null; // cannot build link without raw token
    return [
        'invitation_id' => (int)$inv['id'],
        'campaign_name' => $inv['campaign_name'],
        'url' => dtSurveyInviteUrl($appConfig, $raw),
    ];
}

/**
 * Reporting aggregation (Phase 2): funnel, distributions, owner/staff, trial/paid, trends.
 * All figures exclude test invitations.
 */
function dtSurveyReporting(PDO $pdo, int $campaignId): array
{
    $out = ['campaign_id' => $campaignId];
    $f = $pdo->prepare("SELECT
        COUNT(*) AS materialized,
        SUM(status IN ('sent','opened','completed','expired','bounced')) AS sent,
        SUM(status = 'completed') AS completed,
        COUNT(DISTINCT practice_id) AS practices
        FROM survey_invitations WHERE campaign_id = ? AND is_test = 0");
    $f->execute([$campaignId]);
    $out['funnel'] = $f->fetch(PDO::FETCH_ASSOC) ?: [];

    $dist = $pdo->prepare("SELECT a.question_key, a.value_num AS v, COUNT(*) AS n
        FROM survey_answers a
        JOIN survey_responses r ON r.id = a.response_id
        LEFT JOIN survey_invitations i ON i.id = r.invitation_id
        WHERE r.campaign_id = ? AND COALESCE(i.is_test, 0) = 0 AND a.na_flag = 0 AND a.value_num IS NOT NULL
        GROUP BY a.question_key, a.value_num");
    $dist->execute([$campaignId]);
    $out['distributions'] = $dist->fetchAll(PDO::FETCH_ASSOC);

    $split = $pdo->prepare("SELECT r.respondent_role, COUNT(*) AS n,
            AVG(CASE WHEN a.question_key = 'ease_of_use' AND a.na_flag = 0 THEN a.value_num END) AS avg_ease,
            AVG(CASE WHEN a.question_key = 'responsiveness' AND a.na_flag = 0 THEN a.value_num END) AS avg_resp
        FROM survey_responses r
        JOIN survey_answers a ON a.response_id = r.id
        LEFT JOIN survey_invitations i ON i.id = r.invitation_id
        WHERE r.campaign_id = ? AND COALESCE(i.is_test, 0) = 0
        GROUP BY r.respondent_role");
    $split->execute([$campaignId]);
    $out['by_role'] = $split->fetchAll(PDO::FETCH_ASSOC);

    $tp = $pdo->prepare("SELECT CASE WHEN COALESCE(JSON_UNQUOTE(JSON_EXTRACT(r.context_json,'$.trial_days_remaining')), '') != ''
            THEN 'trial_or_unpaid' ELSE COALESCE(JSON_UNQUOTE(JSON_EXTRACT(r.context_json,'$.subscription_status')),'unknown') END AS seg,
            COUNT(DISTINCT r.id) AS n
        FROM survey_responses r
        LEFT JOIN survey_invitations i ON i.id = r.invitation_id
        WHERE r.campaign_id = ? AND COALESCE(i.is_test, 0) = 0
        GROUP BY seg");
    $tp->execute([$campaignId]);
    $out['by_subscription'] = $tp->fetchAll(PDO::FETCH_ASSOC);

    $trend = $pdo->prepare("SELECT DATE(r.submitted_at) AS d, COUNT(*) AS n
        FROM survey_responses r
        LEFT JOIN survey_invitations i ON i.id = r.invitation_id
        WHERE r.campaign_id = ? AND COALESCE(i.is_test, 0) = 0
        GROUP BY d ORDER BY d");
    $trend->execute([$campaignId]);
    $out['trend'] = $trend->fetchAll(PDO::FETCH_ASSOC);

    $fu = $pdo->prepare("SELECT followup_status, COUNT(*) AS n FROM survey_responses r
        LEFT JOIN survey_invitations i ON i.id = r.invitation_id
        WHERE r.campaign_id = ? AND COALESCE(i.is_test, 0) = 0 GROUP BY followup_status");
    $fu->execute([$campaignId]);
    $out['followups'] = $fu->fetchAll(PDO::FETCH_ASSOC);

    return $out;
}

// ============================================================
// Phase 3 — localized strings, token cookie exchange, trends,
// testimonial lifecycle helpers, published-testimonial query.
// ============================================================

/** Localized survey string for an arbitrary locale (emails/pages where the
 *  request locale differs from the session locale). Falls back to en-US. */
function dtSurveyT(string $locale, string $key, array $params = []): string
{
    $val = getNestedTranslation(loadLocale($locale), $key);
    if ($val === null) $val = getNestedTranslation(loadLocale('en-US'), $key);
    if ($val === null) return $key;
    foreach ($params as $k => $v) $val = str_replace('{' . $k . '}', (string)$v, $val);
    return $val;
}

/**
 * Token exchange: after a valid GET ?t= hit, the raw token is moved into an
 * encrypted, HttpOnly cookie and the browser is redirected to the clean URL.
 * This keeps the token out of repeat request lines (access logs), referers,
 * and makes refreshes/navigation token-free.
 */
function dtSurveyTokenCookieSet(array $appConfig, string $rawToken): bool
{
    $enc = dtSurveyTokenEncrypt($rawToken, $appConfig);
    if (!$enc) return false;
    $path = parse_url($appConfig['app_base_url'] ?? '/', PHP_URL_PATH) ?: '/';
    setcookie('dt_svy', $enc, [
        'expires'  => 0,
        'path'     => $path,
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    return true;
}

/** Resolve a token from the exchange cookie when ?t= is absent. */
function dtSurveyTokenFromCookie(array $appConfig): string
{
    return dtSurveyTokenDecrypt($_COOKIE['dt_svy'] ?? null, $appConfig) ?? '';
}

function dtSurveyTokenCookieClear(array $appConfig): void
{
    $path = parse_url($appConfig['app_base_url'] ?? '/', PHP_URL_PATH) ?: '/';
    setcookie('dt_svy', '', ['expires' => time() - 3600, 'path' => $path]);
}

/** Attribution options permitted by a marketing-consent choice. */
function dtSurveyAttributionAllowed(string $consentChoice): array
{
    switch ($consentChoice) {
        case 'name_practice': return ['name_practice', 'practice_only', 'anonymous'];
        case 'practice_only': return ['practice_only', 'anonymous'];
        default:              return ['anonymous'];
    }
}

/** Human-readable attribution label snapshotted at approval/publish time so
 *  nothing downstream can render more identifying info than consented. */
function dtSurveyAttributionLabel(array $testimonial, PDO $pdo): string
{
    $attr = $testimonial['approved_attribution'] ?? $testimonial['attribution_pref'] ?? 'anonymous';
    if ($attr === 'name_practice') {
        $u = $pdo->prepare("SELECT first_name, last_name FROM users WHERE id = ?");
        $u->execute([(int)$testimonial['user_id']]);
        $ur = $u->fetch(PDO::FETCH_ASSOC) ?: [];
        $name = trim(($ur['first_name'] ?? '') . ' ' . ($ur['last_name'] ?? ''));
        return trim(($name ?: 'DentaTrak user') . ', ' . ($testimonial['practice_name'] ?? 'dental practice'));
    }
    if ($attr === 'practice_only') return (string)($testimonial['practice_name'] ?? 'Dental practice');
    return 'DentaTrak customer';
}

/** Published testimonials for public rendering — consent-gated, localized,
 *  attribution snapshotted. Returns [] when nothing qualifies. */
function dtSurveyPublishedTestimonials(PDO $pdo, ?string $locale = null, int $limit = 6): array
{
    $lang = $locale ? strtolower(strtok(str_replace('_', '-', $locale), '-')) : null;
    $rows = $pdo->query("SELECT t.id, t.approved_text, t.approved_attribution, t.customer_attribution,
            t.language, t.country_code, t.published_at, t.user_id, p.practice_name
        FROM survey_testimonials t
        JOIN survey_consents con ON con.id = t.consent_id AND con.status = 'active'
        JOIN practices p ON p.id = t.practice_id
        JOIN survey_responses r ON r.id = t.response_id AND r.has_flagged_content = 0
        WHERE t.status = 'published' AND t.unpublished_at IS NULL
        ORDER BY t.published_at DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $t) {
        if ($lang && $t['language'] && strtolower(strtok(str_replace('_', '-', $t['language']), '-')) !== $lang) continue;
        $attr = $t['customer_attribution'] ?: ($t['approved_attribution'] ?: 'anonymous');
        $label = dtSurveyAttributionLabel($t + ['approved_attribution' => $attr], $pdo);
        $out[] = ['text' => $t['approved_text'] ?? '', 'attribution' => $label,
            'attribution_type' => $attr, 'country_code' => $t['country_code']];
        if (count($out) >= $limit) break;
    }
    return $out;
}

/** Global trends for the Overview tab (test responses excluded throughout). */
function dtSurveyTrends(PDO $pdo): array
{
    $out = [];
    $out['satisfaction_series'] = $pdo->query(
        "SELECT DATE_FORMAT(r.submitted_at, '%Y-%m') AS m,
                COUNT(DISTINCT r.id) AS responses,
                ROUND(AVG(a.value_num), 2) AS avg_rating, COUNT(a.id) AS rated
        FROM survey_responses r
        JOIN survey_answers a ON a.response_id = r.id AND a.value_num IS NOT NULL AND a.na_flag = 0
        LEFT JOIN survey_invitations i ON i.id = r.invitation_id
        WHERE COALESCE(i.is_test, 0) = 0
        GROUP BY m ORDER BY m")->fetchAll(PDO::FETCH_ASSOC);

    $out['per_campaign'] = $pdo->query(
        "SELECT c.id, c.name, c.status,
            (SELECT COUNT(*) FROM survey_invitations i WHERE i.campaign_id = c.id AND COALESCE(i.is_test,0)=0 AND i.status != 'pending') AS sent,
            (SELECT COUNT(*) FROM survey_invitations i WHERE i.campaign_id = c.id AND COALESCE(i.is_test,0)=0 AND i.status = 'completed') AS completed,
            (SELECT COUNT(DISTINCT r.practice_id) FROM survey_responses r WHERE r.campaign_id = c.id) AS practices
        FROM survey_campaigns c ORDER BY c.created_at DESC")->fetchAll(PDO::FETCH_ASSOC);

    $out['by_role'] = $pdo->query(
        "SELECT r.respondent_role AS seg, COUNT(*) AS n
        FROM survey_responses r
        LEFT JOIN survey_invitations i ON i.id = r.invitation_id
        WHERE COALESCE(i.is_test, 0) = 0 GROUP BY r.respondent_role")->fetchAll(PDO::FETCH_ASSOC);

    $out['by_subscription'] = $pdo->query(
        "SELECT CASE WHEN r.context_json IS NULL THEN 'unknown'
                WHEN JSON_UNQUOTE(JSON_EXTRACT(r.context_json,'$.subscription_status')) = 'active' THEN 'paid'
                ELSE 'trial_or_unpaid' END AS seg, COUNT(*) AS n
        FROM survey_responses r
        LEFT JOIN survey_invitations i ON i.id = r.invitation_id
        WHERE COALESCE(i.is_test, 0) = 0 GROUP BY seg")->fetchAll(PDO::FETCH_ASSOC);

    $out['question_dist'] = $pdo->query(
        "SELECT a.question_key, a.value_text AS val, COUNT(*) AS n
        FROM survey_answers a
        JOIN survey_responses r ON r.id = a.response_id
        LEFT JOIN survey_invitations i ON i.id = r.invitation_id
        WHERE a.value_text IS NOT NULL AND a.value_text != '' AND a.phi_flag = 0
          AND COALESCE(i.is_test, 0) = 0
        GROUP BY a.question_key, a.value_text ORDER BY a.question_key, n DESC")->fetchAll(PDO::FETCH_ASSOC);

    $out['followups'] = $pdo->query(
        "SELECT followup_status AS st, COUNT(*) AS n,
            SUM(followup_due IS NOT NULL AND followup_due < CURDATE()
                AND followup_status IN ('new','required','in_progress')) AS overdue
        FROM survey_responses r
        LEFT JOIN survey_invitations i ON i.id = r.invitation_id
        WHERE COALESCE(i.is_test, 0) = 0 GROUP BY followup_status")->fetchAll(PDO::FETCH_ASSOC);

    $out['practice_participation'] = (int)$pdo->query(
        "SELECT COUNT(DISTINCT r.practice_id) FROM survey_responses r
        LEFT JOIN survey_invitations i ON i.id = r.invitation_id WHERE COALESCE(i.is_test,0)=0")->fetchColumn();

    $out['adoption'] = $pdo->query(
        "SELECT JSON_UNQUOTE(JSON_EXTRACT(r.context_json,'$.subscription_status')) AS seg, COUNT(*) AS n
        FROM survey_responses r LEFT JOIN survey_invitations i ON i.id = r.invitation_id
        WHERE COALESCE(i.is_test,0)=0 AND r.context_json IS NOT NULL GROUP BY seg")->fetchAll(PDO::FETCH_ASSOC);

    return $out;
}

/** Full-provenance marketing stat computation for a campaign + metric key.
 *  Test responses and flagged content excluded; counts kept distinct. */
function dtSurveyComputeStat(PDO $pdo, int $campaignId, string $metricKey): array
{
    $agg = dtSurveyAggregate($pdo, ['campaign_id' => $campaignId]);
    $respondents = (int)$pdo->query("SELECT COUNT(*) FROM survey_responses r
        LEFT JOIN survey_invitations i ON i.id = r.invitation_id
        WHERE r.campaign_id = " . (int)$campaignId . " AND COALESCE(i.is_test,0)=0")->fetchColumn();
    $practices = (int)$pdo->query("SELECT COUNT(DISTINCT r.practice_id) FROM survey_responses r
        LEFT JOIN survey_invitations i ON i.id = r.invitation_id
        WHERE r.campaign_id = " . (int)$campaignId . " AND COALESCE(i.is_test,0)=0")->fetchColumn();
    $eligible = (int)$pdo->query("SELECT COUNT(*) FROM survey_answers a
        JOIN survey_responses r ON r.id = a.response_id
        LEFT JOIN survey_invitations i ON i.id = r.invitation_id
        WHERE r.campaign_id = " . (int)$campaignId . " AND a.question_key = " . $pdo->quote($metricKey) . "
          AND a.na_flag = 0 AND a.phi_flag = 0 AND a.redacted_at IS NULL AND COALESCE(i.is_test,0)=0")->fetchColumn();
    $value = null;
    if (isset($agg['per_question'][$metricKey])) $value = $agg['per_question'][$metricKey]['avg_num'];
    return [
        'metric_key' => $metricKey, 'metric_value' => $value,
        'respondent_count' => $respondents, 'practice_count' => $practices,
        'eligible_count' => $eligible,
        'methodology' => 'avg of non-N/A, unflagged numeric answers; test invites and PHI-flagged answers excluded',
    ];
}
