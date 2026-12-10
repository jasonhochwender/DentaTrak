<?php
/**
 * Platform Administration - Marketing Outreach API.
 *
 * Session + CSRF + super-user (or local development) gated backend for the
 * Marketing Outreach section. The Google Sheet remains the prospect source
 * of truth; campaigns/messages/results live in the marketing_* tables.
 *
 * Reads (GET ?action=...):
 *   overview | prospects | prospect | followups | campaigns | campaign |
 *   batch_approvals | batch_approval | templates | history | audit
 *
 * Mutations (POST ?action=..., X-CSRF-Token required):
 *   create_campaign | generate | campaign_generate_request |
 *   save_message | approve | send |
 *   approve_batch_send | deny_batch_send |
 *   resolve_threads | reconcile | resolve_uncertain | retry_sheet_sync |
 *   template_save | template_delete | prospect_reactivate
 *
 * Safety properties:
 *  - Feature-flagged: MARKETING_OUTREACH (Marketing Administration) must be
 *    enabled or every action 404s. It grants the interface only.
 *  - Delivery is a separate control: `send` additionally requires
 *    MARKETING_SENDING, and each recipient must pass the
 *    MARKETING_SEND_ALLOWLIST (see MarketingSendingPolicy). Everything
 *    else - review, generate, edit, approve - works with sending off.
 *  - Eligibility is kind-aware (OutreachEligibility): initial campaigns
 *    refuse previously contacted prospects, follow-ups require a valid
 *    prior outreach record; permanent exclusions apply to both.
 *  - reconcile / resolve_uncertain / retry_sheet_sync never send mail.
 *  - Approval binds a SHA-256 content hash; send refuses edited content.
 *  - Per-recipient suppression + sheet pre-check re-run immediately before
 *    each send; sends go through MarketingMailer (ledger-idempotent Gmail).
 *  - Bulk message generation is queued (campaign_generate_request) and
 *    drained by the send worker in bounded batches; it only fills
 *    missing or explicitly unedited drafts and never approves or sends.
 *  - Every mutation writes marketing_audit_log.
 */

require_once __DIR__ . '/session.php';
require_once __DIR__ . '/appConfig.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/security-headers.php';
require_once __DIR__ . '/dev-tools-access.php';
require_once __DIR__ . '/feature-flags.php';
require_once __DIR__ . '/ai-client.php';
require_once __DIR__ . '/marketing/SuppressionService.php';
require_once __DIR__ . '/marketing/ProspectDirectory.php';
require_once __DIR__ . '/marketing/ProspectCrm.php';
require_once __DIR__ . '/marketing/ProspectCrmAdmin.php';
require_once __DIR__ . '/marketing/McpSheetSync.php';
require_once __DIR__ . '/marketing/MarketingMailer.php';
require_once __DIR__ . '/marketing/MarketingSendingPolicy.php';
require_once __DIR__ . '/marketing/OutreachEligibility.php';
require_once __DIR__ . '/marketing/OutreachThreadResolver.php';
require_once __DIR__ . '/marketing/MarketingSignature.php';
require_once __DIR__ . '/marketing/ReplyTracker.php';
require_once __DIR__ . '/marketing/CampaignContentHash.php';
require_once __DIR__ . '/marketing/MessageHtml.php';
require_once __DIR__ . '/marketing/SheetSyncException.php';
require_once __DIR__ . '/marketing/CampaignSendSupport.php';
require_once __DIR__ . '/marketing/CampaignSendRunner.php';
require_once __DIR__ . '/marketing/MarketingUnsubscribe.php';
require_once __DIR__ . '/marketing/CampaignGenerator.php';
require_once __DIR__ . '/marketing/McpSendApproval.php';
setSecurityHeaders();
header('Content-Type: application/json');

// Campaign capacity is separate from send-batch size: a campaign may hold
// hundreds of individually personalized recipients while each send pass -
// synchronous request or background worker tick - processes a bounded
// batch. MARKETING_CAMPAIGN_MAX / MARKETING_SEND_BATCH override the
// defaults without a deploy.
const MO_MAX_RECIPIENTS = 500;
const MO_THREAD_BATCH = 30;
const MO_GEN_BATCH = 25;
const MO_RECIP_PAGE = 25;

function mo_campaign_max(): int {
    $v = (int)(getenv('MARKETING_CAMPAIGN_MAX') ?: 0);
    return $v > 0 ? min(5000, $v) : MO_MAX_RECIPIENTS;
}

function mo_out($data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data);
    exit;
}
function mo_fail(string $msg, int $code = 400): void { mo_out(['success' => false, 'error' => $msg], $code); }

// ---- AuthN / AuthZ / flag ----
if (empty($_SESSION['db_user_id'])) mo_fail('unauthenticated', 401);
$userEmail = (string)($_SESSION['user_email'] ?? '');
$isDev = ($appConfig['current_environment'] ?? '') === 'development';
if (!isSuperUser($appConfig, $userEmail) && !$isDev) mo_fail('forbidden', 403);
if (!isFeatureEnabled('MARKETING_OUTREACH')) mo_fail('not_found', 404);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$in = [];
if ($method === 'POST') {
    $in = json_decode((string)file_get_contents('php://input'), true) ?? $_POST;
    $csrf = (string)($in['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    if (!hash_equals((string)($_SESSION['csrf_token'] ?? ''), $csrf)) {
        mo_fail('csrf', 403);
    }
}

$action = (string)($_GET['action'] ?? $in['action'] ?? '');
global $pdo;
$svc = new SuppressionService($pdo);
try {
    $baseUrl = MarketingUnsubscribe::baseUrlFromConfig($appConfig);
} catch (Throwable $e) {
    error_log('[marketing-admin] invalid marketing base URL: ' . $e->getMessage());
    mo_fail('marketing base url invalid', 500);
}
$sendingPolicy = new MarketingSendingPolicy();

// Both marketing migrations must have run; fail closed with a clear
// message rather than half-working against an old schema.
try {
    $pdo->query('SELECT thread_status, sheet_sync_status, thread_date FROM marketing_campaign_recipients LIMIT 0');
    $pdo->query('SELECT idempotency_key, attempts FROM marketing_sends LIMIT 0');
    $pdo->query('SELECT gen_requested, gen_scope FROM marketing_campaigns LIMIT 0');
    $pdo->query('SELECT gen_attempts, gen_error FROM marketing_campaign_recipients LIMIT 0');
    $pdo->query('SELECT id, status, expires_at FROM marketing_send_approvals LIMIT 0');
} catch (Throwable $e) {
    mo_fail('schema_not_migrated: run migrations/2026_11_03_marketing_admin.php, 2026_11_12_marketing_send_hardening.php, 2026_11_22_marketing_large_campaigns.php, 2026_11_23_marketing_campaign_send_auth.php, 2026_11_24_marketing_campaign_generation.php and 2026_12_01_mcp_send_approvals.php', 503);
}

/**
 * Resolve and persist the original Gmail conversation for one follow-up
 * recipient. When resolved, the subject is set to the reply subject Gmail
 * needs to keep the message in that conversation.
 */
function mo_resolve_thread(PDO $pdo, MarketingMailer $mailer, array $recipient, string $sheetNotes, string $campaignId): array {
    return mo_resolve_thread_row($pdo, $mailer, $recipient, $sheetNotes, $campaignId);
}

function mo_uuid(): string {
    return sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
        mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff),
        mt_rand(0, 0x0fff) | 0x4000, mt_rand(0, 0x3fff) | 0x8000,
        mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff));
}

/** Lazily-built directory; sheet problems are reported, not fatal. */
function mo_directory(PDO $pdo): ProspectDirectory {
    return new ProspectDirectory($pdo);
}

/**
 * CRM (MySQL) prospect source - Phase 2. Enabled only by the
 * MARKETING_CRM_READS env flag. When the flag is on but the CRM tables
 * are missing the request fails closed (503) rather than silently
 * falling back to the sheet, so a partial migration can never produce
 * split-brain reads.
 */
function mo_crm(PDO $pdo): ?ProspectCrm {
    if (!isFeatureEnabled('MARKETING_CRM_READS')) return null;
    $crm = new ProspectCrm($pdo);
    if (!$crm->available()) {
        mo_fail('crm_not_migrated: run migrations/2026_11_13_marketing_crm.php and 2026_11_14_marketing_crm_phase2.php', 503);
    }
    return $crm;
}

/**
 * CRM write layer (Phase 3). Only available when MARKETING_CRM_READS is
 * on AND the Phase 3 migration has run; otherwise 503. Mutations are
 * MySQL-only by design - the Sheet is never written here.
 */
function mo_crm_admin(PDO $pdo, string $actor): ProspectCrmAdmin {
    $crm = mo_crm($pdo); // fails closed when flag on but tables missing
    if ($crm === null) {
        mo_fail('crm_disabled: MARKETING_CRM_READS is not enabled', 403);
    }
    try {
        $pdo->query('SELECT version FROM marketing_contacts LIMIT 0');
        $pdo->query('SELECT contact_id FROM marketing_campaign_recipients LIMIT 0');
    } catch (Throwable $e) {
        mo_fail('schema_not_migrated: run migrations/2026_11_15_marketing_crm_phase3.php', 503);
    }
    return new ProspectCrmAdmin($pdo, $actor);
}

/** Public prospect-list item shape (shared by sheet and CRM reads). */
function mo_prospect_item(array $p): array {
    return [
        'row' => $p['row'],
        // Phase 3: full fields map carries stable ids (contact_id/org_id),
        // version, review flags and editable columns for the CRM UI.
        'fields' => $p['fields'],
        'email' => $p['fields']['email'],
        'org' => $p['fields']['org'],
        'parent_org' => $p['fields']['parent_org'],
        'contact_name' => $p['contact_name'],
        'title' => $p['fields']['title'],
        'practice_type' => $p['fields']['practice_type'],
        'fit' => $p['fields']['fit'],
        'priority' => $p['fields']['priority'],
        'status' => $p['fields']['status'],
        'response' => $p['fields']['response'],
        'last_contact' => $p['fields']['last_contact'],
        'followup_date' => $p['followup_ts'] !== null ? gmdate('Y-m-d', $p['followup_ts']) : '',
        'followup_ts' => $p['followup_ts'],
        'campaign' => $p['fields']['campaign'],
        'bucket' => $p['bucket'],
        'flags' => $p['flags'],
        // '' | contact | organization | both
        'dnc_scope' => $p['dnc_scope'] ?? '',
        'eligible' => $p['eligible'],
        'eligible_initial' => !empty($p['eligibility']['initial']['ok']),
        'initial_flags' => $p['eligibility']['initial']['flags'] ?? [],
        'eligible_followup' => !empty($p['eligibility']['followup']['ok']),
        'followup_flags' => $p['eligibility']['followup']['flags'] ?? [],
    ];
}

/**
 * Follow-up list row shape (shared by the CRM and sheet paths). The
 * outreach block carries cadence data derived from verified ledger sends
 * plus evidenced imported history - `emails_min`/`history_inferred` mark
 * inferred floors; nothing is fabricated beyond evidence.
 */
function mo_followup_item(array $p): array {
    $o = $p['outreach'] ?? [];
    return [
        'row' => $p['row'], 'id' => $p['id'] ?? null,
        'email' => $p['fields']['email'], 'org' => $p['fields']['org'],
        'contact_name' => $p['contact_name'], 'status' => $p['fields']['status'],
        'response' => $p['fields']['response'], 'followup_ts' => $p['followup_ts'],
        'last_contact' => $p['fields']['last_contact'], 'notes' => $p['fields']['notes'],
        'bucket' => $p['bucket'], 'flags' => $p['flags'],
        // Follow-up list: eligibility is the follow-up rule.
        'eligible' => !empty($p['eligibility']['followup']['ok']),
        'followup_flags' => $p['eligibility']['followup']['flags'] ?? [],
        'emails_sent' => (int)($o['emails_sent'] ?? 0),
        'emails_min' => (int)($o['emails_min'] ?? 0),
        'history_inferred' => !empty($o['history_inferred']),
        'last_contact_ts' => $o['last_contact_ts'] ?? null,
        'stage' => (string)($o['stage'] ?? 'initial'),
        'recommended_ts' => $o['recommended_ts'] ?? null,
        'reactivated' => !empty($o['reactivated']),
    ];
}

/** Sort key for the follow-up list (null sorts last either direction). */
function mo_followup_sort_key(array $p, string $sort) {
    $o = $p['outreach'] ?? [];
    switch ($sort) {
        case 'emails':       return (int)($o['emails_min'] ?? 0);
        case 'last_contact': return $o['last_contact_ts'] ?? null;
        default:             return $o['recommended_ts'] ?? $p['followup_ts'] ?? null;
    }
}

/**
 * Load all prospects; returns [records, ?errorCode, directory|null].
 * Never throws - sheet/auth/db failures degrade to an empty list plus a
 * stable error-code string so the UI can distinguish "no prospects" from
 * "the sheet could not be read" and show the right message. Codes are
 * non-sensitive (see SheetSyncException); details go to error_log only.
 */
function mo_load_prospects(PDO $pdo): array {
    try {
        $dir = mo_directory($pdo);
        return [$dir->prospects(), null, $dir];
    } catch (Throwable $e) {
        $code = SheetSyncException::UNKNOWN;
        if ($e instanceof SheetSyncException) $code = $e->errorCode;
        elseif ($e instanceof PDOException) $code = SheetSyncException::DB;
        error_log('[marketing-admin] prospect load [' . $code . ']: ' . $e->getMessage());
        return [[], $code, null];
    }
}

/**
 * Content hash binding approval to exact campaign content. Covers the
 * campaign identity (name/kind - both appear on sent mail and sheet
 * write-backs), every recipient row's membership + rendered content,
 * and resolved thread references. Any add/remove/edit changes it.
 */
function mo_content_hash(PDO $pdo, string $campaignId): string {
    return CampaignContentHash::compute($pdo, $campaignId);
}

/** Strip anything unsafe from generated/edited HTML bodies. */
function mo_sanitize_html(string $html): string {
    return MessageHtml::sanitize($html);
}

// ============================ READ ACTIONS ============================
if ($method === 'GET') {
    switch ($action) {
        case 'overview': {
            $crm = mo_crm($pdo);
            if ($crm !== null) {
                $oc = $crm->overviewCounts();
                $campaigns = $pdo->query("SELECT status, COUNT(*) n FROM marketing_campaigns GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
                $sent30 = (int)$pdo->query("SELECT COUNT(*) FROM marketing_sends WHERE status='sent' AND sent_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY")->fetchColumn();
                $suppressed = (int)$pdo->query("SELECT COUNT(*) FROM marketing_suppressions")->fetchColumn();
                mo_out(['success' => true, 'overview' => [
                    'prospects_total' => $oc['prospects_total'],
                    'prospects_eligible' => $oc['prospects_eligible'],
                    'eligible_initial' => $oc['eligible_initial'],
                    'eligible_followup' => $oc['eligible_followup'],
                    'sending' => $sendingPolicy->summary(),
                    'flags' => $oc['flags'],
                    'followup_buckets' => $oc['followup_buckets'],
                    'campaigns' => $campaigns,
                    'sends_30d' => $sent30,
                    'suppressions' => $suppressed,
                    'sheet_error' => null,
                    'source' => 'crm',
                ]]);
            }
            [$prospects, $sheetErr] = mo_load_prospects($pdo);
            $buckets = ['due_today'=>0,'overdue'=>0,'upcoming'=>0,'awaiting_response'=>0,'not_contacted'=>0,'completed'=>0,'excluded'=>0,'registered'=>0];
            $eligible = 0; $flags = ['missing_contact'=>0,'do_not_contact'=>0,'duplicate_org'=>0];
            $eligInitial = 0; $eligFollowup = 0;
            foreach ($prospects as $p) {
                $buckets[$p['bucket']] = ($buckets[$p['bucket']] ?? 0) + 1;
                if ($p['eligible']) $eligible++;
                if (!empty($p['eligibility']['initial']['ok'])) $eligInitial++;
                if (!empty($p['eligibility']['followup']['ok'])) $eligFollowup++;
                foreach ($p['flags'] as $fl) $flags[$fl] = ($flags[$fl] ?? 0) + 1;
            }
            $campaigns = $pdo->query("SELECT status, COUNT(*) n FROM marketing_campaigns GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
            $sent30 = (int)$pdo->query("SELECT COUNT(*) FROM marketing_sends WHERE status='sent' AND sent_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY")->fetchColumn();
            $suppressed = (int)$pdo->query("SELECT COUNT(*) FROM marketing_suppressions")->fetchColumn();
            mo_out(['success' => true, 'overview' => [
                'prospects_total' => count($prospects),
                'prospects_eligible' => $eligible,
                'eligible_initial' => $eligInitial,
                'eligible_followup' => $eligFollowup,
                'sending' => $sendingPolicy->summary(),
                'flags' => $flags,
                'followup_buckets' => $buckets,
                'campaigns' => $campaigns,
                'sends_30d' => $sent30,
                'suppressions' => $suppressed,
                'sheet_error' => $sheetErr,
            ]]);
        }
        case 'dashboard': {
            // Performance dashboard. Prospect-side aggregates come from
            // ProspectCrm::dashboard (all-time inventory over the filtered
            // set); send/campaign figures come from the send ledger and
            // campaign tables (date-scoped where a range is given).
            $crm = mo_crm($pdo);
            if ($crm === null) mo_fail('crm_unavailable', 503);

            // ---- date range (UTC; sent_at is stored UTC) ----
            $today = gmdate('Y-m-d');
            $preset = (string)($_GET['days'] ?? '30');
            $from = trim((string)($_GET['from'] ?? ''));
            $to   = trim((string)($_GET['to'] ?? ''));
            if ($from === '' || $to === '') {
                $n = in_array($preset, ['7', '30', '90'], true) ? (int)$preset : 30;
                $to = $today;
                $from = gmdate('Y-m-d', strtotime($today . ' -' . ($n - 1) . ' days'));
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)
                || $from > $to || $to > $today) {
                mo_fail('invalid date range');
            }
            // Cap unbounded ranges at ~2 years of daily buckets.
            if (strtotime($to) - strtotime($from) > 730 * 86400) mo_fail('date range too large');
            $fromTs = $from . ' 00:00:00';
            $toTs   = gmdate('Y-m-d H:i:s', strtotime($to . ' +1 day'));
            $days   = (int)round((strtotime($to) - strtotime($from)) / 86400) + 1;
            // Prior equivalent period for delta comparisons.
            $priorFrom = gmdate('Y-m-d', strtotime($from) - $days * 86400) . ' 00:00:00';
            $priorTo   = $fromTs;

            $cid  = trim((string)($_GET['campaign_id'] ?? ''));
            $kind = in_array(($_GET['kind'] ?? ''), ['initial', 'followup'], true) ? (string)$_GET['kind'] : '';
            $campRef = $cid !== '' ? 'mo:' . $cid : null;

            // ---- verified sends from the ledger ----
            $sendArgs = [$fromTs, $toTs];
            $sendWhere = "status='sent' AND sent_at>=? AND sent_at<?";
            if ($campRef !== null) { $sendWhere .= ' AND campaign_ref=?'; $sendArgs[] = $campRef; }
            $st = $pdo->prepare("SELECT COUNT(*) FROM marketing_sends WHERE $sendWhere");
            $st->execute($sendArgs);
            $sendsPeriod = (int)$st->fetchColumn();

            $st = $pdo->prepare("SELECT COUNT(*) FROM marketing_sends WHERE status='sent' AND sent_at>=? AND sent_at<?"
                . ($campRef !== null ? ' AND campaign_ref=?' : ''));
            $st->execute($campRef !== null ? [$priorFrom, $priorTo, $campRef] : [$priorFrom, $priorTo]);
            $sendsPrior = (int)$st->fetchColumn();

            // Daily series: verified sends plus failed/uncertain attempts.
            $serArgs = [$fromTs, $toTs];
            $serWhere = "sent_at>=? AND sent_at<? AND status IN ('sent','failed','uncertain')";
            if ($campRef !== null) { $serWhere .= ' AND campaign_ref=?'; $serArgs[] = $campRef; }
            $st = $pdo->prepare("SELECT DATE(sent_at) d, status, COUNT(*) n FROM marketing_sends
                                 WHERE $serWhere GROUP BY DATE(sent_at), status");
            $st->execute($serArgs);
            $series = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $series[$r['d']][$r['status']] = (int)$r['n'];
            }

            $ledgerAll = (int)$pdo->query("SELECT COUNT(*) FROM marketing_sends WHERE status='sent'")->fetchColumn();
            $ledgerProblems = (int)$pdo->query("SELECT COUNT(*) FROM marketing_sends WHERE status IN ('failed','uncertain')")->fetchColumn();

            // ---- campaign performance ----
            $campSql = "SELECT c.id, c.name, c.kind, c.status, c.created_at, c.recipient_count,
                    (SELECT COUNT(*) FROM marketing_campaign_recipients r WHERE r.campaign_id=c.id) AS recipients,
                    (SELECT COUNT(*) FROM marketing_campaign_recipients r WHERE r.campaign_id=c.id AND r.status='sent') AS sent,
                    (SELECT COUNT(*) FROM marketing_campaign_recipients r WHERE r.campaign_id=c.id AND r.status IN ('failed','uncertain')) AS problems,
                    (SELECT MAX(r.sent_at) FROM marketing_campaign_recipients r WHERE r.campaign_id=c.id) AS last_sent_at,
                    (SELECT MAX(r.updated_at) FROM marketing_campaign_recipients r WHERE r.campaign_id=c.id) AS last_activity_at
                FROM marketing_campaigns c";
            $campArgs = [];
            $campWhere = [];
            if ($cid !== '') { $campWhere[] = 'c.id=?'; $campArgs[] = $cid; }
            if ($kind !== '') { $campWhere[] = 'c.kind=?'; $campArgs[] = $kind; }
            if ($campWhere) $campSql .= ' WHERE ' . implode(' AND ', $campWhere);
            $campSql .= ' ORDER BY c.created_at DESC LIMIT 100';
            $st = $pdo->prepare($campSql);
            $st->execute($campArgs);
            $campaignsPerf = $st->fetchAll(PDO::FETCH_ASSOC);

            // Campaign-side attention counts (respect kind filter).
            $attSql = "SELECT status, COUNT(*) n FROM marketing_campaigns" . ($kind !== '' ? ' WHERE kind=?' : '') . ' GROUP BY status';
            $st = $pdo->prepare($attSql);
            $st->execute($kind !== '' ? [$kind] : []);
            $campaignStatus = $st->fetchAll(PDO::FETCH_KEY_PAIR);

            // ---- detected replies (Gmail reply tracking) ----
            // Numerator/denominator for response rate share the same period:
            // human replies received in range / verified sends in range.
            $replyWhere = 'r.gmail_internal_date>=? AND r.gmail_internal_date<?';
            $replyArgs = [$from . ' 00:00:00', $to . ' 23:59:59'];
            $replyJoin = '';
            if ($cid !== '') { $replyWhere .= ' AND r.campaign_id=?'; $replyArgs[] = $cid; }
            if ($kind !== '') { $replyJoin = ' JOIN marketing_campaigns k ON k.id=r.campaign_id'; $replyWhere .= ' AND k.kind=?'; $replyArgs[] = $kind; }
            $st = $pdo->prepare("SELECT r.classification, COUNT(*) n,
                    SUM(r.review_status='new') new_n, MAX(r.gmail_internal_date) last_at
                 FROM marketing_reply_events r $replyJoin WHERE $replyWhere GROUP BY r.classification");
            $st->execute($replyArgs);
            $replyCounts = ['human' => 0, 'auto_response' => 0, 'delivery_failure' => 0,
                            'unsubscribe_request' => 0, 'uncertain' => 0];
            $replyNew = 0; $lastReplyAt = null;
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $cls = (string)$r['classification'];
                if (isset($replyCounts[$cls])) $replyCounts[$cls] = (int)$r['n'];
                $replyNew += (int)$r['new_n'];
                if ($r['last_at'] && (!$lastReplyAt || $r['last_at'] > $lastReplyAt)) $lastReplyAt = $r['last_at'];
            }
            // Prior-period human replies for delta.
            $st = $pdo->prepare("SELECT COUNT(*) FROM marketing_reply_events r $replyJoin
                 WHERE r.classification='human' AND r.gmail_internal_date>=? AND r.gmail_internal_date<?"
                . ($cid !== '' ? ' AND r.campaign_id=?' : '')
                . ($kind !== '' ? ' AND k.kind=?' : ''));
            $priorArgs = [$priorFrom, $priorTo];
            if ($cid !== '') $priorArgs[] = $cid;
            if ($kind !== '') $priorArgs[] = $kind;
            $st->execute($priorArgs);
            $repliesPrior = (int)$st->fetchColumn();
            // Daily human-reply series for the activity chart.
            $st = $pdo->prepare("SELECT DATE(r.gmail_internal_date) d, COUNT(*) n
                 FROM marketing_reply_events r $replyJoin
                 WHERE r.classification='human' AND r.gmail_internal_date>=? AND r.gmail_internal_date<?"
                . ($cid !== '' ? ' AND r.campaign_id=?' : '')
                . ($kind !== '' ? ' AND k.kind=?' : '')
                . ' GROUP BY DATE(r.gmail_internal_date)');
            $st->execute($priorArgs = array_merge([$from . ' 00:00:00', $to . ' 23:59:59'],
                $cid !== '' ? [$cid] : [], $kind !== '' ? [$kind] : []));
            $replySeries = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $replySeries[$r['d']] = (int)$r['n'];
            // Per-campaign reply rollup for the performance table.
            $st = $pdo->query("SELECT campaign_id, classification, COUNT(*) n
                 FROM marketing_reply_events WHERE campaign_id IS NOT NULL GROUP BY campaign_id, classification");
            $replyPerCampaign = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $replyPerCampaign[$r['campaign_id']][$r['classification']] = (int)$r['n'];
            }
            // Cohort numerator: distinct recipients with >=1 human reply per
            // campaign (period-independent; immune to repeat replies).
            $st = $pdo->query("SELECT campaign_id,
                    COUNT(DISTINCT COALESCE(campaign_recipient_id, contact_id, gmail_message_id)) n
                 FROM marketing_reply_events
                 WHERE campaign_id IS NOT NULL AND classification='human'
                 GROUP BY campaign_id");
            $cohortReplies = $st->fetchAll(PDO::FETCH_KEY_PAIR);
            // Verified sends per campaign from the send ledger (authoritative;
            // imported 'Sent' statuses are not counted).
            $st = $pdo->query("SELECT campaign_ref, COUNT(*) n FROM marketing_sends
                 WHERE status='sent' AND campaign_ref LIKE 'mo:%' GROUP BY campaign_ref");
            $verifiedByCamp = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $verifiedByCamp[substr($r['campaign_ref'], 3)] = (int)$r['n'];
            }
            // Bounce sub-kinds + suppressed-contact count for KPIs.
            $st = $pdo->query("SELECT bounce_kind, COUNT(*) n FROM marketing_reply_events
                 WHERE classification='delivery_failure' GROUP BY bounce_kind");
            $bounceKinds = ['permanent' => 0, 'temporary' => 0, 'ambiguous' => 0];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $k = (string)($r['bounce_kind'] ?? 'ambiguous');
                if (isset($bounceKinds[$k])) $bounceKinds[$k] = (int)$r['n'];
                else $bounceKinds['ambiguous'] += (int)$r['n'];
            }
            $suppressedContacts = (int)$pdo->query(
                "SELECT COUNT(DISTINCT c.id) FROM marketing_reply_events r
                 JOIN marketing_contacts c ON c.id = r.contact_id
                 JOIN marketing_suppressions ms ON ms.email_normalized = c.email_normalized")->fetchColumn();
            $campaignsPerf = array_map(function ($c) use ($replyPerCampaign, $cohortReplies, $verifiedByCamp) {
                $rc = $replyPerCampaign[$c['id']] ?? [];
                $c['replies_human'] = (int)($rc['human'] ?? 0);
                $c['replies_other'] = (int)($rc['auto_response'] ?? 0) + (int)($rc['delivery_failure'] ?? 0)
                    + (int)($rc['unsubscribe_request'] ?? 0) + (int)($rc['uncertain'] ?? 0);
                // Cohort response rate: distinct replying recipients /
                // verified ledger sends for this campaign. Null when there
                // are no verified sends (rate unavailable, not zero).
                $c['verified_sends'] = (int)($verifiedByCamp[$c['id']] ?? 0);
                $c['cohort_replies'] = (int)($cohortReplies[$c['id']] ?? 0);
                $c['cohort_rate'] = $c['verified_sends'] > 0
                    ? round($c['cohort_replies'] / $c['verified_sends'] * 100, 1) : null;
                return $c;
            }, $campaignsPerf);
            // New-review counts + last reply date per campaign.
            $st = $pdo->query("SELECT campaign_id, COUNT(*) n FROM marketing_reply_events
                 WHERE review_status='new' AND campaign_id IS NOT NULL GROUP BY campaign_id");
            $newByCamp = $st->fetchAll(PDO::FETCH_KEY_PAIR);
            $st = $pdo->query("SELECT campaign_id, MAX(gmail_internal_date) d FROM marketing_reply_events
                 WHERE campaign_id IS NOT NULL GROUP BY campaign_id");
            $lastByCamp = $st->fetchAll(PDO::FETCH_KEY_PAIR);
            foreach ($campaignsPerf as &$cp) {
                $cp['replies_new'] = (int)($newByCamp[$cp['id']] ?? 0);
                $cp['last_reply_at'] = $lastByCamp[$cp['id']] ?? null;
            }
            unset($cp);

            // Sync health for the UI.
            $replySync = ['tracked' => true];
            try {
                $rt = new ReplyTracker($pdo, function () { return ['status' => null, 'data' => []]; }, 'dashboard');
                $replySync = array_merge($replySync, $rt->syncStatus());
            } catch (Throwable $e) { $replySync['error'] = 'unavailable'; }

            // Filter dropdown options come from the unfiltered prospect set.
            $prospect = $crm->dashboard([
                'org_type' => (string)($_GET['org_type'] ?? ''),
                'location' => (string)($_GET['location'] ?? ''),
            ]);
            $allOpts = $crm->dashboard([]);

            mo_out(['success' => true, 'dashboard' => [
                'sending' => $sendingPolicy->summary(),
                'range' => ['from' => $from, 'to' => $to, 'days' => $days],
                'filters' => ['campaign_id' => $cid, 'kind' => $kind,
                    'org_type' => (string)($_GET['org_type'] ?? ''), 'location' => (string)($_GET['location'] ?? '')],
                'sends' => [
                    'period' => $sendsPeriod, 'prior' => $sendsPrior,
                    'ledger_total' => $ledgerAll, 'ledger_problems' => $ledgerProblems,
                    'series' => $series,
                ],
                'replies' => [
                    'tracked' => true,
                    'counts' => $replyCounts,
                    'bounce_kinds' => $bounceKinds,
                    'suppressed_contacts' => $suppressedContacts,
                    'period_human' => $replyCounts['human'],
                    'prior_human' => $repliesPrior,
                    'new_review' => $replyNew,
                    'last_reply_at' => $lastReplyAt,
                    'series' => $replySeries,
                    'sync' => $replySync,
                ],
                'campaigns' => $campaignsPerf,
                'campaign_status' => $campaignStatus,
                'prospect' => $prospect,
                'filter_options' => $allOpts['filter_options'],
                'campaign_options' => $pdo->query("SELECT id, name, kind FROM marketing_campaigns ORDER BY created_at DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC),
            ]]);
        }
        case 'replies': {
            // Detected Gmail replies awaiting/undergoing review.
            if (!isFeatureEnabled('MARKETING_CRM_READS')) mo_fail('crm unavailable', 503);
            $rt = new ReplyTracker($pdo, function () { return ['status' => null, 'data' => []]; }, 'admin');
            $rows = $rt->listReplies([
                'status' => (string)($_GET['status'] ?? ''),
                'class' => (string)($_GET['class'] ?? ''),
                'contact_id' => (int)($_GET['contact_id'] ?? 0) ?: null,
                'limit' => (int)($_GET['limit'] ?? 100),
            ]);
            mo_out(['success' => true, 'replies' => $rows, 'sync' => $rt->syncStatus()]);
        }
        case 'prospects': {
            $crm = mo_crm($pdo);
            if ($crm !== null) {
                // Server-side search/filter/sort/pagination in SQL.
                $res = $crm->search([
                    'q' => $_GET['q'] ?? '', 'flag' => $_GET['flag'] ?? '', 'bucket' => $_GET['bucket'] ?? '',
                    'status' => $_GET['status'] ?? '', 'priority' => $_GET['priority'] ?? '',
                    'org_type' => $_GET['org_type'] ?? '', 'eligible' => $_GET['eligible'] ?? '',
                    'review' => $_GET['review'] ?? '', 'country' => $_GET['country'] ?? '',
                    'sort' => $_GET['sort'] ?? '', 'dir' => $_GET['dir'] ?? '',
                    'page' => $_GET['page'] ?? 1, 'per' => $_GET['per'] ?? 50,
                ]);
                mo_out(['success' => true,
                    'prospects' => array_map('mo_prospect_item', $res['rows']),
                    'total' => $res['total'], 'page' => max(1, (int)($_GET['page'] ?? 1)), 'per' => min(200, max(1, (int)($_GET['per'] ?? 50))),
                    'sheet_error' => null, 'source' => 'crm']);
            }
            $q = strtolower(trim((string)($_GET['q'] ?? '')));
            $flag = (string)($_GET['flag'] ?? '');
            $bucket = (string)($_GET['bucket'] ?? '');
            $page = max(1, (int)($_GET['page'] ?? 1));
            $per = 50;
            [$all, $sheetErr] = mo_load_prospects($pdo);
            $filtered = array_values(array_filter($all, function ($p) use ($q, $flag, $bucket) {
                if ($flag !== '' && !in_array($flag, $p['flags'], true)) return false;
                if ($bucket !== '' && $p['bucket'] !== $bucket) return false;
                if ($q !== '') {
                    $hay = strtolower(implode(' ', array_filter([$p['fields']['org'], $p['fields']['parent_org'],
                        $p['contact_name'], $p['fields']['email'], $p['fields']['title'], $p['fields']['location']])));
                    if (strpos($hay, $q) === false) return false;
                }
                return true;
            }));
            $total = count($filtered);
            $slice = array_slice($filtered, ($page - 1) * $per, $per);
            mo_out(['success' => true, 'prospects' => array_map('mo_prospect_item', $slice), 'total' => $total, 'page' => $page, 'per' => $per,
               'sheet_error' => $sheetErr]);
        }
        case 'prospect': {
            $crm = mo_crm($pdo);
            if ($crm !== null) {
                // Phase 3: detail by contact id (stable identity) or email.
                $cid = (int)($_GET['id'] ?? 0);
                $reqEmail = SuppressionService::normalizeEmail((string)($_GET['email'] ?? ''));
                if ($cid <= 0 && $reqEmail === '') mo_fail('email or id required');
                $p = $cid > 0 ? $crm->findById($cid) : $crm->findByEmail($reqEmail);
                if (!$p) mo_fail('not found', 404);
                $contactId = (int)($p['fields']['contact_id'] ?? 0);
                $email = SuppressionService::normalizeEmail((string)$p['fields']['email']);
                $hist = $pdo->prepare("SELECT campaign_ref,status,gmail_message_id,sent_at,created_at FROM marketing_sends WHERE email_normalized=? ORDER BY id DESC LIMIT 50");
                $hist->execute([$email]);
                // Activity timeline (CRM events) - manual entries are
                // labeled distinctly from verified sends.
                $ev = $pdo->prepare("SELECT event_type, details, actor, source, created_at FROM marketing_prospect_events
                                     WHERE contact_id=? ORDER BY id DESC LIMIT 100");
                $ev->execute([$contactId]);
                $events = $ev->fetchAll(PDO::FETCH_ASSOC);
                // Campaign memberships via stable contact_id (Phase 3) or
                // legacy email match for sheet-era recipients.
                $mc = $pdo->prepare("SELECT cr.campaign_id, c.name, c.kind, c.status, cr.status AS recipient_status, cr.sent_at
                                     FROM marketing_campaign_recipients cr
                                     JOIN marketing_campaigns c ON c.id=cr.campaign_id
                                     WHERE cr.contact_id=? OR (cr.contact_id IS NULL AND cr.prospect_email=?)
                                     ORDER BY cr.id DESC LIMIT 50");
                $mc->execute([$contactId, $email]);
                // Org detail for the drawer.
                $orgId = $p['fields']['org_id'] ?? null;
                $org = null;
                if ($orgId) {
                    $og = $pdo->prepare('SELECT * FROM marketing_orgs WHERE id=?');
                    $og->execute([(int)$orgId]);
                    $org = $og->fetch(PDO::FETCH_ASSOC) ?: null;
                    if ($org) {
                        $org = array_intersect_key($org, array_flip(['id','name','org_type','domain','location','website',
                            'parent_org_id','status','tags','dnc','dnc_at','dnc_by','dnc_reason']));
                    }
                }
                // Organization-level block (suppressed domain or Do-Not-Contact
                // organization), reported separately from contact-level state.
                $orgBlock = $email !== '' ? (new SuppressionService($pdo))->orgBlockInfo($email) : null;
                mo_out(['success' => true, 'prospect' => $p, 'org' => $org, 'org_block' => $orgBlock,
                    'events' => $events, 'campaigns' => $mc->fetchAll(PDO::FETCH_ASSOC),
                    'history' => $hist->fetchAll(PDO::FETCH_ASSOC), 'source' => 'crm']);
            }
            $email = SuppressionService::normalizeEmail((string)($_GET['email'] ?? ''));
            if ($email === '') mo_fail('email required');
            [, $sheetErr, $dir] = mo_load_prospects($pdo);
            if ($dir === null) mo_fail('prospect sheet unavailable: ' . $sheetErr, 503);
            $p = $dir->findByEmail($email);
            if (!$p) mo_fail('not found', 404);
            $hist = $pdo->prepare("SELECT campaign_ref,status,gmail_message_id,sent_at,created_at FROM marketing_sends WHERE email_normalized=? ORDER BY id DESC LIMIT 50");
            $hist->execute([$email]);
            mo_out(['success' => true, 'prospect' => [
                'row' => $p['row'], 'fields' => $p['fields'], 'flags' => $p['flags'],
                'bucket' => $p['bucket'], 'eligible' => $p['eligible'],
                'followup_ts' => $p['followup_ts'],
            ], 'history' => $hist->fetchAll(PDO::FETCH_ASSOC)]);
        }
        case 'followups': {
            // 'due' (default) = cadence-recommended follow-up date reached
            // (or recorded follow-up due/overdue when no cadence date
            // exists). 'actionable' restores the pre-cadence default set
            // (adds upcoming + awaiting_response); other values are exact
            // bucket names ('exhausted' shows the completed cadences).
            $bucket = (string)($_GET['bucket'] ?? 'due');
            $sort = (string)($_GET['sort'] ?? 'next_followup');
            $dir = (string)($_GET['dir'] ?? 'asc');
            $minEmails = max(0, (int)($_GET['min_emails'] ?? 0));
            $crm = mo_crm($pdo);
            if ($crm !== null) {
                $all = $crm->followups($bucket, ['sort' => $sort, 'dir' => $dir, 'min_emails' => $minEmails]);
                mo_out(['success' => true, 'followups' => array_map('mo_followup_item', $all),
                    'sheet_error' => null, 'source' => 'crm']);
            }
            [$all, $sheetErr] = mo_load_prospects($pdo);
            $endOfToday = strtotime('today') + 86399;
            $all = array_values(array_filter($all, function ($p) use ($bucket, $endOfToday, $minEmails) {
                if ($minEmails > 0 && (int)($p['outreach']['emails_min'] ?? 0) < $minEmails) return false;
                if ($bucket === 'due' || $bucket === '') {
                    $rec = $p['outreach']['recommended_ts'] ?? null;
                    if ($rec !== null) return $rec <= $endOfToday;
                    return in_array($p['bucket'], ['due_today', 'overdue'], true);
                }
                if ($bucket === 'actionable') {
                    return in_array($p['bucket'], ['due_today', 'overdue', 'upcoming', 'awaiting_response'], true);
                }
                return $p['bucket'] === $bucket;
            }));
            $dirN = strtolower($dir) === 'desc' ? -1 : 1;
            usort($all, function ($a, $b) use ($sort, $dirN) {
                $ka = mo_followup_sort_key($a, $sort); $kb = mo_followup_sort_key($b, $sort);
                if ($ka === $kb) return 0;
                if ($ka === null) return 1;
                if ($kb === null) return -1;
                return ($ka <=> $kb) * $dirN;
            });
            mo_out(['success' => true, 'followups' => array_map('mo_followup_item', $all),
                'sheet_error' => $sheetErr]);
        }
        case 'orgs': {
            $crm = mo_crm($pdo);
            if ($crm === null) mo_fail('crm_disabled', 403);
            $admin = new ProspectCrmAdmin($pdo, $userEmail);
            $res = $admin->listOrgs([
                'q' => $_GET['q'] ?? '', 'country' => $_GET['country'] ?? '',
                'page' => $_GET['page'] ?? 1, 'per' => $_GET['per'] ?? 50,
            ]);
            mo_out(['success' => true, 'orgs' => $res['rows'], 'total' => $res['total'],
                'page' => max(1, (int)($_GET['page'] ?? 1)), 'source' => 'crm']);
        }
        case 'org': {
            $crm = mo_crm($pdo);
            if ($crm === null) mo_fail('crm_disabled', 403);
            $id = (int)($_GET['id'] ?? 0);
            $org = $crm->orgById($id);
            if (!$org) mo_fail('not found', 404);
            // Parent + children for relationship display.
            $parent = $org['parent_org_id'] ? $crm->orgById((int)$org['parent_org_id']) : null;
            $ch = $pdo->prepare('SELECT id,name,org_type FROM marketing_orgs WHERE parent_org_id=? ORDER BY name');
            $ch->execute([$id]);
            mo_out(['success' => true, 'org' => $org, 'parent' => $parent,
                // Do-Not-Contact state + what marking it would cover.
                'dnc' => (new SuppressionService($pdo))->orgDncPlan($id),
                'children' => $ch->fetchAll(PDO::FETCH_ASSOC),
                'contacts' => array_map('mo_prospect_item', $crm->contactsForOrg($id)),
                'source' => 'crm']);
        }
        case 'export': {
            // CSV export - streams text/csv, not JSON. CRM flag required.
            $crm = mo_crm($pdo);
            if ($crm === null) mo_fail('crm_disabled', 403);
            $admin = new ProspectCrmAdmin($pdo, $userEmail);
            $ids = array_filter(array_map('intval', explode(',', (string)($_GET['ids'] ?? ''))));
            $filters = [
                'q' => $_GET['q'] ?? '', 'flag' => $_GET['flag'] ?? '', 'bucket' => $_GET['bucket'] ?? '',
                'status' => $_GET['status'] ?? '', 'priority' => $_GET['priority'] ?? '',
                'org_type' => $_GET['org_type'] ?? '', 'eligible' => $_GET['eligible'] ?? '',
            ];
            $rows = $admin->exportRows($filters, $ids ?: null);
            mo_audit($pdo, $userEmail, 'prospect_export', null,
                ['count' => count($rows), 'ids' => $ids ? count($ids) : null, 'filters' => $filters]);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="prospects-' . gmdate('Ymd-His') . '.csv"');
            $out = fopen('php://output', 'w');
            if ($rows) {
                fputcsv($out, array_keys($rows[0]));
                foreach ($rows as $r) fputcsv($out, $r);
            }
            fclose($out);
            exit;
        }
        case 'campaigns': {
            $rows = $pdo->query("SELECT c.*, 
                (SELECT COUNT(*) FROM marketing_campaign_recipients r WHERE r.campaign_id=c.id) recipients,
                (SELECT COUNT(*) FROM marketing_campaign_recipients r WHERE r.campaign_id=c.id AND r.status='sent') sent
                FROM marketing_campaigns c ORDER BY c.created_at DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
            mo_out(['success' => true, 'campaigns' => $rows]);
        }
        case 'campaign': {
            $id = (string)($_GET['id'] ?? '');
            $c = $pdo->prepare("SELECT * FROM marketing_campaigns WHERE id=?");
            $c->execute([$id]);
            $camp = $c->fetch(PDO::FETCH_ASSOC);
            if (!$camp) mo_fail('not found', 404);
            // Status counts power the progress bar; the full recipient
            // list is served paged via campaign_recipients so large
            // campaigns never ship hundreds of rows in one payload.
            $cnt = $pdo->prepare("SELECT status, COUNT(*) n FROM marketing_campaign_recipients WHERE campaign_id=? GROUP BY status");
            $cnt->execute([$id]);
            $counts = $cnt->fetchAll(PDO::FETCH_KEY_PAIR);
            $total = array_sum(array_map('intval', $counts));
            $pendT = $pdo->prepare("SELECT COUNT(*) FROM marketing_campaign_recipients WHERE campaign_id=? AND status IN ('draft','ready') AND (thread_status IS NULL OR thread_status<>'resolved')");
            $pendT->execute([$id]);
            $sh = $pdo->prepare("SELECT COUNT(*) FROM marketing_campaign_recipients WHERE campaign_id=? AND status='sent' AND sheet_sync_status IN ('pending','failed')");
            $sh->execute([$id]);
            $gen = new CampaignGenerator($pdo, $appConfig, $baseUrl);
            mo_out(['success' => true, 'campaign' => $camp, 'recipient_counts' => $counts,
                'recipient_total' => $total, 'threads_unresolved' => (int)$pendT->fetchColumn(),
                'sheet_pending' => (int)$sh->fetchColumn(),
                'gen' => [
                    'requested' => (int)($camp['gen_requested'] ?? 0),
                    'scope' => (string)($camp['gen_scope'] ?? 'missing'),
                    'pending' => $gen->actionableCount($id, (string)($camp['gen_scope'] ?? 'missing')),
                    'failed' => $gen->failedCount($id),
                ],
                'signature' => MarketingSignature::load($pdo),
                'sending' => $sendingPolicy->summary()]);
        }
        case 'campaign_recipients': {
            // Paged, searchable recipient list for large campaigns.
            $id = (string)($_GET['campaign_id'] ?? '');
            $c = $pdo->prepare("SELECT id FROM marketing_campaigns WHERE id=?");
            $c->execute([$id]);
            if (!$c->fetchColumn()) mo_fail('not found', 404);
            $page = max(1, (int)($_GET['page'] ?? 1));
            $per = min(100, max(1, (int)($_GET['per'] ?? MO_RECIP_PAGE)));
            $q = trim((string)($_GET['q'] ?? ''));
            $status = trim((string)($_GET['status'] ?? ''));
            $review = !empty($_GET['review']);
            $threadUnres = trim((string)($_GET['thread'] ?? '')) === 'unresolved';
            $editedOnly = !empty($_GET['edited']);
            $where = 'campaign_id=?'; $args = [$id];
            if ($threadUnres) {
                $where .= " AND (thread_status IS NULL OR thread_status<>'resolved')";
            }
            if ($editedOnly) {
                $where .= ' AND is_edited=1';
            }
            if ($status !== '') {
                $allowed = ['draft','ready','approved','sending','sent','failed','skipped','suppressed','uncertain'];
                if (in_array($status, $allowed, true)) { $where .= ' AND status=?'; $args[] = $status; }
            }
            if ($review) {
                $where .= " AND (status IN ('draft','ready') AND (subject IS NULL OR subject='' OR body_html IS NULL OR body_html='')
                    OR status IN ('suppressed','skipped') OR status='uncertain')";
            }
            if ($q !== '') {
                $where .= ' AND (prospect_email LIKE ? OR prospect_org LIKE ? OR prospect_contact LIKE ? OR CAST(contact_id AS CHAR) = ?)';
                $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
                array_push($args, $like, $like, $like, ctype_digit($q) ? (int)$q : -1);
            }
            $tot = $pdo->prepare("SELECT COUNT(*) FROM marketing_campaign_recipients WHERE $where");
            $tot->execute($args);
            $total = (int)$tot->fetchColumn();
            $pages = max(1, (int)ceil($total / $per));
            if ($page > $pages) $page = $pages;
            $off = ($page - 1) * $per;
            $st = $pdo->prepare("SELECT id,contact_id,sheet_row,prospect_email,prospect_org,prospect_contact,subject,body_html,status,skip_reason,is_edited,gmail_message_id,gmail_thread_id,error,sent_at,thread_status,thread_reason,thread_source,thread_subject,thread_date,sheet_sync_status,sheet_sync_error,sheet_synced_at FROM marketing_campaign_recipients WHERE $where ORDER BY id LIMIT $per OFFSET $off");
            $st->execute($args);
            mo_out(['success' => true, 'recipients' => $st->fetchAll(PDO::FETCH_ASSOC),
                'page' => $page, 'per' => $per, 'total' => $total, 'pages' => $pages]);
        }
        case 'batch_approvals': {
            // MCP send_batch human-approval queue (pending first).
            mo_out(['success' => true, 'approvals' => McpSendApproval::listForAdmin($pdo)]);
        }
        case 'batch_approval': {
            $id = (string)($_GET['id'] ?? '');
            $d = McpSendApproval::detailForAdmin($pdo, $id);
            if (!$d) mo_fail('not found', 404);
            // Sender context for the review UI: the connected Gmail
            // account. Best-effort - a profile failure never blocks review.
            $sender = null;
            try {
                $mailer = new MarketingMailer($pdo, $baseUrl);
                $prof = $mailer->gmailGet('/profile');
                $sender = $prof['status'] === 200 ? ($prof['data']['emailAddress'] ?? null) : null;
            } catch (Throwable $e) { $sender = null; }
            mo_out(['success' => true, 'approval' => $d, 'sender' => $sender]);
        }
        case 'templates': {
            $rows = $pdo->query("SELECT id,name,kind,subject_tpl,body_tpl,is_default,created_by,updated_at FROM marketing_templates ORDER BY kind, is_default DESC, name")->fetchAll(PDO::FETCH_ASSOC);
            mo_out(['success' => true, 'templates' => $rows]);
        }
        case 'history': {
            $rows = $pdo->query("SELECT s.id,s.campaign_ref,s.email_normalized,s.status,s.gmail_message_id,s.sent_at,s.created_at
                FROM marketing_sends s ORDER BY s.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
            $audit = $pdo->query("SELECT actor_email,action,campaign_id,detail,created_at FROM marketing_audit_log ORDER BY id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
            mo_out(['success' => true, 'sends' => $rows, 'audit' => $audit]);
        }
        default:
            mo_fail('unknown action', 404);
    }
}

// ============================ MUTATIONS ============================
if ($method !== 'POST') mo_fail('method', 405);

switch ($action) {
    case 'create_campaign': {
        $name = trim((string)($in['name'] ?? ''));
        $kind = ($in['kind'] ?? 'initial') === 'followup' ? 'followup' : 'initial';
        $emails = array_values(array_unique(array_filter(array_map(function ($e) use ($svc) {
            return SuppressionService::normalizeEmail((string)$e);
        }, (array)($in['emails'] ?? [])))));
        $emails = array_values(array_filter($emails, fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
        if ($name === '') mo_fail('name required');
        if (!$emails) mo_fail('no valid recipients');
        if (count($emails) > mo_campaign_max()) mo_fail('max ' . mo_campaign_max() . ' recipients per campaign');

        // Resolve each email against the prospect source (CRM when enabled,
        // otherwise the sheet); ineligible prospects are still recorded but
        // flagged so the UI can show why.
        $crm = mo_crm($pdo);
        if ($crm !== null) {
            $crmMap = $crm->findByEmails($emails);
            $sheetErr = null;
        } else {
            [$sheetProspects, $sheetErr] = mo_load_prospects($pdo);
            if ($sheetErr) mo_fail('prospect sheet unavailable: ' . $sheetErr, 503);
            $crmMap = [];
            foreach ($sheetProspects as $p) $crmMap[strtolower($p['fields']['email'])] = $p;
        }
        $prospects = $crmMap;

        $id = mo_uuid();
        $pdo->prepare("INSERT INTO marketing_campaigns (id,name,kind,status,created_by,recipient_count) VALUES (?,?,?,'draft',?,?)")
            ->execute([$id, substr($name, 0, 160), $kind, $userEmail, count($emails)]);
        $ins = $pdo->prepare("INSERT INTO marketing_campaign_recipients
            (campaign_id,contact_id,sheet_row,prospect_email,prospect_org,prospect_contact,status,skip_reason)
            VALUES (?,?,?,?,?,?,?,?)");
        foreach ($emails as $e) {
            $p = $prospects[$e] ?? null;
            $reason = null; $status = 'draft';
            if (!$p) { $status = 'suppressed'; $reason = 'not_in_sheet'; }
            elseif (in_array('missing_contact', $p['flags'], true)) { $status = 'suppressed'; $reason = 'missing_contact'; }
            elseif (empty($p['eligibility'][$kind]['ok'])) {
                // Initial: already contacted / duplicate org. Follow-up: no
                // prior outreach record / replied. Both: permanent exclusions.
                $status = 'suppressed';
                $reason = substr(implode(',', $p['eligibility'][$kind]['flags'] ?? ['ineligible']), 0, 190);
            }
            $ins->execute([$id, isset($p['id']) ? (int)$p['id'] : null, $p['row'] ?? null, $e,
                substr((string)($p['fields']['org'] ?? ''), 0, 255),
                substr((string)($p['contact_name'] ?? ''), 0, 255),
                $status, $reason]);
        }
        mo_audit($pdo, $userEmail, 'campaign_create', $id, ['name' => $name, 'kind' => $kind, 'recipients' => count($emails)]);
        mo_out(['success' => true, 'campaign_id' => $id]);
    }

    case 'generate': {
        // Bounded synchronous generation via the shared service. Bulk
        // generation for large campaigns is queued through
        // campaign_generate_request and drained by the send worker;
        // this action remains for per-recipient regen and small batches.
        $cid = (string)($in['campaign_id'] ?? '');
        $gen = new CampaignGenerator($pdo, $appConfig, $baseUrl);
        $ridFilter = array_values(array_unique(array_filter(array_map('intval', (array)($in['recipient_ids'] ?? [])))));
        if ($ridFilter) {
            $r = $gen->runBatch($cid, count($ridFilter), [
                'recipient_ids' => $ridFilter, 'force' => !empty($in['force']),
            ]);
            $scope = 'ids';
        } else {
            $scope = (string)($in['scope'] ?? 'missing');
            $r = $gen->runBatch($cid, MO_GEN_BATCH, ['scope' => $scope]);
        }
        if (isset($r['error'])) mo_fail($r['error'], $r['error'] === 'not found' ? 404 : 400);
        mo_audit($pdo, $userEmail, 'campaign_generate', $cid,
            ['generated' => $r['generated'], 'failed' => count($r['failed']), 'scope' => $scope]);
        mo_out(['success' => true, 'generated' => $r['generated'],
            'failed' => array_column($r['failed'], 'email'),
            'failed_details' => $r['failed'],
            'skipped_edited' => $r['skipped_edited'],
            'processed' => $r['processed'],
            'draft_remaining' => $r['remaining'],
            'remaining' => $r['remaining'],
            'gen_exhausted' => $r['exhausted'],
            'source_error' => $r['source_error'] ?? null]);
    }

    case 'campaign_generate_request': {
        // Queue (or cancel) background generation. The send worker drains
        // gen_requested campaigns in bounded batches; this never approves
        // or sends anything.
        $cid = (string)($in['campaign_id'] ?? '');
        $gen = new CampaignGenerator($pdo, $appConfig, $baseUrl);
        if (!empty($in['cancel'])) {
            $gen->cancel($cid, $userEmail);
            mo_out(['success' => true, 'requested' => false]);
        }
        $scope = (string)($in['scope'] ?? 'missing');
        $r = $gen->request($cid, $scope, $userEmail);
        if (empty($r['success'])) mo_fail($r['error'] ?? 'failed', $r['error'] === 'not found' ? 404 : 400);
        mo_out($r);
    }

    case 'save_message': {
        $cid = (string)($in['campaign_id'] ?? '');
        $rid = (int)($in['recipient_id'] ?? 0);
        $subject = trim((string)($in['subject'] ?? ''));
        $body = mo_sanitize_html((string)($in['body_html'] ?? ''));
        if ($subject === '' || $body === '') mo_fail('subject and body required');
        $r = $pdo->prepare("SELECT r.*, c.status cstatus, c.kind ckind FROM marketing_campaign_recipients r JOIN marketing_campaigns c ON c.id=r.campaign_id WHERE r.id=? AND r.campaign_id=?");
        $r->execute([$rid, $cid]);
        $row = $r->fetch(PDO::FETCH_ASSOC);
        if (!$row) mo_fail('not found', 404);
        if (!in_array($row['cstatus'], ['draft', 'ready'], true)) mo_fail('campaign locked');
        if (($row['thread_status'] ?? '') === 'resolved' && (string)$row['thread_subject'] !== '') {
            // Gmail only keeps a reply in its conversation when the subject
            // matches, so the subject of a threaded follow-up is fixed.
            $subject = (string)$row['thread_subject'];
        }
        $pdo->prepare("UPDATE marketing_campaign_recipients SET subject=?, body_html=?, is_edited=1, status='ready' WHERE id=?")
            ->execute([substr($subject, 0, 500), $body, $rid]);
        // Follow-ups drafted by hand (outside the generator) resolve the
        // original conversation on save so the thread decision is never
        // left pending for a manual Recheck. Non-fatal: stays retryable.
        if (($row['ckind'] ?? '') === 'followup' && ($row['thread_status'] ?? null) === null) {
            try {
                $notes = '';
                $crm = new ProspectCrm($pdo);
                if ($crm->available()) {
                    $pp = $crm->findByEmails([(string)$row['prospect_email']]);
                    $pe = SuppressionService::normalizeEmail((string)$row['prospect_email']);
                    $notes = (string)($pp[$pe]['fields']['notes'] ?? '');
                }
                mo_resolve_thread($pdo, new MarketingMailer($pdo, $baseUrl), $row, $notes, $cid);
            } catch (Throwable $e) { error_log('[marketing-admin] save_message thread resolve: ' . $e->getMessage()); }
        }
        // Editing after approval invalidates it
        $pdo->prepare("UPDATE marketing_campaigns SET status='ready', approved_by=NULL, approved_at=NULL, content_hash=NULL WHERE id=? AND status='approved'")
            ->execute([$cid]);
        mo_audit($pdo, $userEmail, 'message_edit', $cid, ['recipient_id' => $rid]);
        mo_out(['success' => true]);
    }

    case 'preview_message': {
        // Read-only: assembles the EXACT parts send() would produce -
        // signature + managed footer - using a clearly nonfunctional
        // unsubscribe placeholder. No tokens are issued, nothing is
        // written, and approval state is untouched.
        $cid = (string)($in['campaign_id'] ?? '');
        $rid = (int)($in['recipient_id'] ?? 0);
        $r = $pdo->prepare("SELECT id,campaign_id,prospect_email,prospect_contact,subject,body_html,status,
            thread_status,thread_subject,thread_date FROM marketing_campaign_recipients WHERE id=? AND campaign_id=?");
        $r->execute([$rid, $cid]);
        $row = $r->fetch(PDO::FETCH_ASSOC);
        if (!$row) mo_fail('not found', 404);

        // Optional unsaved editor content may be previewed; it goes through
        // the same sanitizer as save_message.
        $subject = array_key_exists('subject', $in)
            ? substr(trim((string)$in['subject']), 0, 500)
            : (string)$row['subject'];
        $body = array_key_exists('body_html', $in)
            ? mo_sanitize_html((string)$in['body_html'])
            : (string)$row['body_html'];
        if ($body === '') mo_fail('no message content');

        $mailer = new MarketingMailer($pdo, $baseUrl);
        $placeholder = MarketingUnsubscribe::previewUrl($baseUrl);
        $parts = $mailer->composeParts($body, $placeholder);

        // Sender identity comes from the connected Gmail account; the
        // display name is whatever that account sends as (not settable
        // via the API), so show the address honestly.
        $from = '';
        try {
            $prof = $mailer->gmailGet('/profile');
            $from = (string)($prof['data']['emailAddress'] ?? '');
        } catch (Throwable $e) { /* shown as unknown below */ }

        mo_out(['success' => true,
            'from' => $from !== '' ? $from : 'connected Gmail account',
            'to_name' => (string)($row['prospect_contact'] ?? ''),
            'to_email' => (string)$row['prospect_email'],
            'subject' => $subject,
            'html' => $parts['html'],
            'text' => $parts['text'],
            'unsub_placeholder' => true,
            'signature' => MarketingSignature::load($pdo),
            'thread' => [
                'status' => (string)($row['thread_status'] ?? ''),
                'subject' => (string)($row['thread_subject'] ?? ''),
                'date' => (string)($row['thread_date'] ?? ''),
                'evidence' => ($row['thread_reason'] ?? '') === 'transmission_unverified' ? 'unverified' : 'verified',
            ]]);
    }

    case 'save_signature': {
        $sig = MarketingSignature::save($pdo, [
            'name'   => (string)($in['name'] ?? ''),
            'title'  => (string)($in['title'] ?? ''),
            'detail' => (string)($in['detail'] ?? ''),
        ]);
        mo_audit($pdo, $userEmail, 'signature_save', null, $sig);
        mo_out(['success' => true, 'signature' => $sig]);
    }

    case 'reply_mark_reviewed': {
        $id = (int)($in['reply_id'] ?? 0);
        if ($id <= 0) mo_fail('reply_id required');
        $rt = new ReplyTracker($pdo, function () { return ['status' => null, 'data' => []]; }, 'admin');
        if (!$rt->markReviewed($id, (string)$userEmail, !empty($in['dismissed']))) mo_fail('not found', 404);
        mo_audit($pdo, $userEmail, 'reply_review', (string)$id, ['dismissed' => !empty($in['dismissed'])]);
        mo_out(['success' => true]);
    }

    case 'reply_action': {
        // Manual handling for one or many reply/bounce events:
        //   review          - acknowledge only; never changes suppression
        //                     or any sending hold
        //   release_hold    - deliberately end a bounce review hold, then
        //                     acknowledge the event; never suppresses and
        //                     never touches temporary-failure holds
        //   suppress        - permanently suppress the address + sync CRM
        //   suppress_review - both
        $op = (string)($in['op'] ?? '');
        if (!in_array($op, ['review', 'release_hold', 'suppress', 'suppress_review'], true)) mo_fail('invalid op');
        $ids = [];
        foreach ((array)($in['reply_ids'] ?? []) as $raw) { $i = (int)$raw; if ($i > 0) $ids[$i] = true; }
        $ids = array_keys($ids);
        if (!$ids) mo_fail('reply_ids required');
        if (count($ids) > 200) mo_fail('too many replies (max 200)');
        $rt = new ReplyTracker($pdo, function () { return ['status' => null, 'data' => []]; }, 'admin');
        $out = ['reviewed' => 0, 'released' => 0, 'suppressed' => 0, 'already_suppressed' => 0, 'failed' => []];
        foreach ($ids as $id) {
            if ($op === 'review') {
                if ($rt->markReviewed($id, (string)$userEmail)) $out['reviewed']++;
                else $out['failed'][] = ['id' => $id, 'error' => 'not_found'];
                continue;
            }
            if ($op === 'release_hold') {
                // Deliberate hold release: only a bounce_review hold is
                // ended (temporary holds keep their own expiry), and only
                // when no other unresolved bounce covers the address.
                if (!$rt->releaseReviewHoldForEvent($id)) { $out['failed'][] = ['id' => $id, 'error' => 'no_hold']; continue; }
                $out['released']++;
                if ($rt->markReviewed($id, (string)$userEmail)) $out['reviewed']++;
                continue;
            }
            $r = $rt->suppressFromEvent($id, (string)$userEmail, $op === 'suppress_review');
            if (empty($r['ok'])) { $out['failed'][] = ['id' => $id, 'error' => $r['error'] ?? 'failed']; continue; }
            if (!empty($r['already_suppressed'])) $out['already_suppressed']++; else $out['suppressed']++;
            if (!empty($r['reviewed'])) $out['reviewed']++;
        }
        mo_audit($pdo, $userEmail, 'reply_action', null, ['action' => $op, 'reply_ids' => $ids,
            'reviewed' => $out['reviewed'], 'suppressed' => $out['suppressed'],
            'already_suppressed' => $out['already_suppressed'], 'failed' => count($out['failed'])]);
        mo_out(['success' => true] + $out);
    }

    case 'reply_sync_now': {
        // Admin-triggered bounded sync pass (same code path as the scheduler).
        $mailer = new MarketingMailer($pdo, $baseUrl);
        $rt = new ReplyTracker($pdo, function (string $path, array $q = []) use ($mailer) {
            return $mailer->gmailGet($path, $q);
        }, 'admin-manual');
        $r = $rt->sync();
        mo_audit($pdo, $userEmail, 'reply_sync', null, ['ok' => !empty($r['ok']), 'processed' => $r['processed'] ?? 0]);
        mo_out(['success' => !empty($r['ok']), 'result' => $r]);
    }

    case 'reply_backfill': {
        // Controlled historical scan. Dry-run by default; requires explicit
        // apply=1 plus days<=30. Never automatic.
        $days = max(1, min(30, (int)($in['days'] ?? 14)));
        $apply = !empty($in['apply']);
        $mailer = new MarketingMailer($pdo, $baseUrl);
        $rt = new ReplyTracker($pdo, function (string $path, array $q = []) use ($mailer) {
            return $mailer->gmailGet($path, $q);
        }, 'admin-backfill');
        $r = $rt->backfill($days, !$apply);
        mo_audit($pdo, $userEmail, 'reply_backfill', null, ['days' => $days, 'apply' => $apply, 'matched' => $r['matched'] ?? 0]);
        mo_out(['success' => !empty($r['ok']), 'report' => $r]);
    }

    case 'approve': {
        $cid = (string)($in['campaign_id'] ?? '');
        $c = $pdo->prepare("SELECT * FROM marketing_campaigns WHERE id=?");
        $c->execute([$cid]);
        $camp = $c->fetch(PDO::FETCH_ASSOC);
        if (!$camp) mo_fail('not found', 404);
        if (!in_array($camp['status'], ['draft', 'ready'], true)) mo_fail('campaign not approvable');
        // Suppression recheck before anything is approved: a recipient whose
        // address or organization became Do Not Contact since it was added
        // is excluded here (row and history kept), so it is never part of
        // the approved content.
        $rdy = $pdo->prepare("SELECT id, prospect_email FROM marketing_campaign_recipients WHERE campaign_id=? AND status='ready'");
        $rdy->execute([$cid]);
        $excluded = 0;
        foreach ($rdy->fetchAll(PDO::FETCH_ASSOC) as $rr) {
            $em = SuppressionService::normalizeEmail((string)$rr['prospect_email']);
            $why = $svc->isSuppressed($em) ? 'suppressed' : ($svc->isOrgBlocked($em) ? 'org_do_not_contact' : null);
            if ($why === null) continue;
            $pdo->prepare("UPDATE marketing_campaign_recipients SET status='suppressed', skip_reason=? WHERE id=? AND status='ready'")
                ->execute([$why, (int)$rr['id']]);
            $excluded++;
        }
        // Every non-suppressed recipient must have content; cap enforced
        $rs = $pdo->prepare("SELECT status, COUNT(*) n FROM marketing_campaign_recipients WHERE campaign_id=? GROUP BY status");
        $rs->execute([$cid]);
        $counts = $rs->fetchAll(PDO::FETCH_KEY_PAIR);
        $sendable = (int)($counts['ready'] ?? 0);
        if ($sendable === 0) mo_fail('no generated messages to approve');
        if ($sendable > mo_campaign_max()) mo_fail('approval limited to ' . mo_campaign_max() . ' recipients');
        if ($camp['kind'] === 'followup') {
            // Every follow-up gets a thread decision before the content
            // hash is taken, so what is approved is what is sent.
            // Bounded inline: large campaigns resolve via the chunked
            // resolve_threads pass first (the UI loops it automatically).
            $pendCount = (int)$pdo->query("SELECT COUNT(*) FROM marketing_campaign_recipients WHERE campaign_id=" . $pdo->quote($cid) . " AND status='ready' AND thread_status IS NULL")->fetchColumn();
            if ($pendCount > MO_THREAD_BATCH) {
                mo_fail('threads_pending: ' . $pendCount . ' follow-up(s) still need thread resolution - run Recheck threads first', 409);
            }
            $pend = $pdo->prepare("SELECT * FROM marketing_campaign_recipients WHERE campaign_id=? AND status='ready' AND thread_status IS NULL LIMIT " . MO_THREAD_BATCH);
            $pend->execute([$cid]);
            $pending = $pend->fetchAll(PDO::FETCH_ASSOC);
            if ($pending) {
                $crm = mo_crm($pdo);
                $notesByEmail = [];
                if ($crm !== null) {
                    foreach ($crm->findByEmails(array_map(static fn($pr) => (string)$pr['prospect_email'], $pending)) as $e => $pp) {
                        $notesByEmail[$e] = (string)($pp['fields']['notes'] ?? '');
                    }
                } else {
                    [, , $dirForNotes] = mo_load_prospects($pdo);
                    if ($dirForNotes !== null) {
                        foreach ($pending as $pr) {
                            $pp = $dirForNotes->findByEmail((string)$pr['prospect_email']);
                            if ($pp) $notesByEmail[SuppressionService::normalizeEmail((string)$pr['prospect_email'])] = (string)($pp['fields']['notes'] ?? '');
                        }
                    }
                }
                $tm = new MarketingMailer($pdo, $baseUrl);
                foreach ($pending as $pr) {
                    $notes = $notesByEmail[SuppressionService::normalizeEmail((string)$pr['prospect_email'])] ?? '';
                    try { mo_resolve_thread($pdo, $tm, $pr, $notes, $cid); }
                    catch (Throwable $e) { error_log('[marketing-admin] thread resolve: ' . $e->getMessage()); }
                }
            }
        }
        // Follow-ups without a verified original Gmail thread would start
        // NEW conversations. That fallback must be an explicit decision:
        // approval requires allow_new_threads=true and records it on the
        // campaign so the send path can enforce it durably.
        $newThreads = 0;
        if ($camp['kind'] === 'followup') {
            $nt = $pdo->prepare("SELECT COUNT(*) FROM marketing_campaign_recipients
                WHERE campaign_id=? AND status='ready' AND (thread_status IS NULL OR thread_status<>'resolved')");
            $nt->execute([$cid]);
            $newThreads = (int)$nt->fetchColumn();
        }
        if ($newThreads > 0 && empty($in['allow_new_threads'])) {
            mo_fail('unresolved_threads: ' . $newThreads . ' follow-up(s) have no verified original '
                . 'conversation and would start a new email thread. Review them, then approve again '
                . 'with allow_new_threads=true to confirm.', 409);
        }
        if ($newThreads > 0) {
            $pdo->prepare('UPDATE marketing_campaigns SET new_thread_ack=1 WHERE id=?')->execute([$cid]);
        }
        $hash = mo_content_hash($pdo, $cid);
        $pdo->prepare("UPDATE marketing_campaigns SET status='approved', approved_by=?, approved_at=UTC_TIMESTAMP(), content_hash=? WHERE id=?")
            ->execute([$userEmail, $hash, $cid]);
        $pdo->prepare("UPDATE marketing_campaign_recipients SET status='approved' WHERE campaign_id=? AND status='ready'")
            ->execute([$cid]);
        // Approval is the single send authorization: record it on the
        // campaign (legacy send_authorized columns) so the audit trail
        // shows who authorized delivery. No separate authorize step.
        try {
            $pdo->prepare("UPDATE marketing_campaigns SET send_authorized=1, send_authorized_by=?, send_authorized_at=NOW() WHERE id=?")
                ->execute([$userEmail, $cid]);
        } catch (Throwable $e) { /* column absent on unmigrated installs */ }
        mo_audit($pdo, $userEmail, 'campaign_approve', $cid,
            ['recipients' => $sendable, 'new_threads' => $newThreads,
             'allow_new_threads' => $newThreads > 0 ? !empty($in['allow_new_threads']) : null,
             'send_authorized' => true]);
        mo_out(['success' => true, 'approved' => $sendable, 'new_threads' => $newThreads]);
    }

    case 'approve_batch_send': {
        // Human approval for an MCP send_batch request. This endpoint is
        // the ONLY path that can flip an approval to 'approved' - it
        // requires the interactive admin session + CSRF enforced above,
        // which an MCP bearer token cannot provide.
        $aid = trim((string)($in['approval_id'] ?? ''));
        if ($aid === '' || !preg_match('/^[0-9a-f-]{36}$/i', $aid)) mo_fail('approval_id required', 400);
        $r = McpSendApproval::approve($pdo, $aid, (int)($_SESSION['db_user_id'] ?? 0), $userEmail);
        if (empty($r['ok'])) mo_fail((string)($r['error'] ?? 'approve failed'), 409);
        mo_audit($pdo, $userEmail, 'mcp_batch_send_approve', (string)($r['batch_id'] ?? $aid),
            ['approval_id' => $aid]);
        mo_out(['success' => true]);
    }

    case 'deny_batch_send': {
        $aid = trim((string)($in['approval_id'] ?? ''));
        if ($aid === '' || !preg_match('/^[0-9a-f-]{36}$/i', $aid)) mo_fail('approval_id required', 400);
        $r = McpSendApproval::deny($pdo, $aid, $userEmail);
        if (empty($r['ok'])) mo_fail((string)($r['error'] ?? 'deny failed'), 409);
        mo_audit($pdo, $userEmail, 'mcp_batch_send_deny', $aid, []);
        mo_out(['success' => true]);
    }

    case 'send': {
        $cid = (string)($in['campaign_id'] ?? '');
        $c = $pdo->prepare("SELECT * FROM marketing_campaigns WHERE id=?");
        $c->execute([$cid]);
        $camp = $c->fetch(PDO::FETCH_ASSOC);
        if (!$camp) mo_fail('not found', 404);

        // Delivery control: interface access never implies sending.
        $mailer = new MarketingMailer($pdo, $baseUrl);
        if (!$mailer->policy()->enabled()) mo_fail('sending_disabled', 403);

        if (!in_array($camp['status'], ['approved', 'partial', 'sending'], true)) mo_fail('campaign not approved');
        // Content must match what was approved - no unapproved edits send.
        if (!hash_equals((string)$camp['content_hash'], mo_content_hash($pdo, $cid))) {
            mo_fail('content changed since approval - re-approve required');
        }
        // Atomic claim so two admins cannot send the same campaign twice.
        // A 'sending' claim older than the stale window belongs to an
        // interrupted run and may be taken over; its in-flight recipients
        // are reconciled through the ledger, not blindly resent.
        // send_requested marks the campaign for the background worker to
        // keep draining remaining recipients in paced batches; an explicit
        // admin Send also clears any pause.
        $claim = $pdo->prepare("UPDATE marketing_campaigns SET status='sending', send_requested=1, send_paused=0, updated_at=NOW() WHERE id=? AND (
            status IN ('approved','partial')
            OR (status='sending' AND updated_at < NOW() - INTERVAL " . (int)MarketingMailer::STALE_RUNNING_SECONDS . " SECOND))");
        $claim->execute([$cid]);
        if ($claim->rowCount() !== 1) mo_fail('send already in progress', 409);

        // Optional per-recipient selection: recipient_ids narrows this
        // synchronous batch to specific rows (pilot / single sends). It
        // can only shrink the sendable set - every other gate still
        // applies to each row. Larger campaigns drain via the worker.
        $recipIds = [];
        foreach ((array)($in['recipient_ids'] ?? []) as $ridRaw) {
            $rid = (int)$ridRaw;
            if ($rid > 0) $recipIds[$rid] = true;
        }
        $recipIds = array_keys($recipIds);
        $batchSize = mo_send_batch_size();
        if (count($recipIds) > $batchSize) mo_fail('too many recipients (max ' . $batchSize . ' per batch)');

        $runner = new CampaignSendRunner($pdo, $baseUrl, $mailer);
        $recips = $runner->nextBatch($cid, $batchSize, $recipIds ?: null, true);
        $r = $runner->runBatch($camp, $recips);
        if (isset($r['error'])) {
            mo_rollup($pdo, $cid);
            mo_fail($r['error'], 502);
        }

        $roll = mo_rollup($pdo, $cid);
        // When nothing auto-sendable remains the worker has nothing left
        // to do; 'failed' rows stay available for a manual retry batch.
        if (mo_sendable_remaining($pdo, $cid) === 0) {
            $pdo->prepare('UPDATE marketing_campaigns SET send_requested=0 WHERE id=?')->execute([$cid]);
        }
        mo_audit($pdo, $userEmail, 'campaign_send', $cid, ['sent' => $r['sent'], 'skipped' => $r['skipped'], 'failed' => $r['failed'],
            'uncertain' => $r['uncertain'], 'blocked' => $r['blocked'], 'sheet_failed' => $r['sheet_failed'],
            'mode' => $mailer->policy()->mode(), 'recipient_ids' => $recipIds ?: null,
            'send_requested' => mo_sendable_remaining($pdo, $cid) > 0]);
        mo_out(['success' => true, 'sent' => $r['sent'], 'skipped' => $r['skipped'], 'failed' => $r['failed'],
            'uncertain' => $r['uncertain'], 'blocked' => $r['blocked'],
            'sheet_failed' => $r['sheet_failed'], 'sheet_retried' => $r['sheet_retried'],
            'results' => $r['results'], 'campaign_status' => $roll['status'],
            'send_requested' => mo_sendable_remaining($pdo, $cid) > 0,
            'remaining' => mo_sendable_remaining($pdo, $cid)]);
    }

    case 'resolve_threads': {
        // Re-run original-conversation lookup for a follow-up campaign.
        $cid = (string)($in['campaign_id'] ?? '');
        $c = $pdo->prepare("SELECT * FROM marketing_campaigns WHERE id=?");
        $c->execute([$cid]);
        $camp = $c->fetch(PDO::FETCH_ASSOC);
        if (!$camp) mo_fail('not found', 404);
        if ($camp['kind'] !== 'followup') mo_fail('threading applies to follow-up campaigns only');
        if (!in_array($camp['status'], ['draft', 'ready'], true)) mo_fail('campaign locked');
        $crm = mo_crm($pdo);
        $notesByEmail = [];
        $dir = null;
        $sheetErr2 = null;
        if ($crm !== null) {
            $rs0 = $pdo->prepare("SELECT prospect_email FROM marketing_campaign_recipients WHERE campaign_id=? AND status IN ('draft','ready')");
            $rs0->execute([$cid]);
            foreach ($crm->findByEmails($rs0->fetchAll(PDO::FETCH_COLUMN)) as $e => $pp) {
                $notesByEmail[$e] = (string)($pp['fields']['notes'] ?? '');
            }
        } else {
            [, $sheetErr2, $dir] = mo_load_prospects($pdo);
            if ($dir !== null) {
                $rs0 = $pdo->prepare("SELECT prospect_email FROM marketing_campaign_recipients WHERE campaign_id=? AND status IN ('draft','ready')");
                $rs0->execute([$cid]);
                foreach ($rs0->fetchAll(PDO::FETCH_COLUMN) as $pe) {
                    $pp = $dir->findByEmail((string)$pe);
                    if ($pp) $notesByEmail[SuppressionService::normalizeEmail((string)$pe)] = (string)($pp['fields']['notes'] ?? '');
                }
            }
        }
        // Bounded pass: large campaigns resolve in chunks so one request
        // never makes hundreds of sequential Gmail lookups. Only
        // non-resolved rows are (re)checked - resolved threads are final.
        $pendWhere = "campaign_id=? AND status IN ('draft','ready')
            AND (thread_status IS NULL OR thread_status<>'resolved')";
        $pend = $pdo->prepare("SELECT COUNT(*) FROM marketing_campaign_recipients WHERE $pendWhere");
        $pend->execute([$cid]);
        $pendingTotal = (int)$pend->fetchColumn();
        $rs = $pdo->prepare("SELECT * FROM marketing_campaign_recipients WHERE $pendWhere ORDER BY id LIMIT " . MO_THREAD_BATCH);
        $rs->execute([$cid]);
        $tm = new MarketingMailer($pdo, $baseUrl);
        $counts = [];
        foreach ($rs->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $notes = $notesByEmail[SuppressionService::normalizeEmail((string)$r['prospect_email'])] ?? '';
            $t = mo_resolve_thread($pdo, $tm, $r, $notes, $cid);
            $counts[$t['status']] = ($counts[$t['status']] ?? 0) + 1;
        }
        mo_audit($pdo, $userEmail, 'campaign_resolve_threads', $cid, $counts);
        $left = $pdo->prepare("SELECT COUNT(*) FROM marketing_campaign_recipients WHERE $pendWhere");
        $left->execute([$cid]);
        mo_out(['success' => true, 'threads' => $counts, 'sheet_error' => $dir === null ? $sheetErr2 : null,
            'processed' => array_sum($counts), 'remaining' => (int)$left->fetchColumn(), 'pending_total' => $pendingTotal]);
    }

    case 'reconcile': {
        // Settle uncertain sends against Gmail Sent mail. Sends nothing.
        $cid = (string)($in['campaign_id'] ?? '');
        $c = $pdo->prepare("SELECT * FROM marketing_campaigns WHERE id=?");
        $c->execute([$cid]);
        $camp = $c->fetch(PDO::FETCH_ASSOC);
        if (!$camp) mo_fail('not found', 404);
        $mailer = new MarketingMailer($pdo, $baseUrl);
        $rs = $pdo->prepare("SELECT * FROM marketing_campaign_recipients WHERE campaign_id=? AND status='uncertain' ORDER BY id");
        $rs->execute([$cid]);
        $sheet = null;
        $crmMode = mo_crm($pdo) !== null;
        $admin = $crmMode ? mo_crm_admin($pdo, $userEmail) : null;
        $out = ['sent' => 0, 'not_sent' => 0, 'unknown' => 0]; $detail = [];
        foreach ($rs->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rec = $mailer->reconcile(mo_ref($cid), (string)$r['prospect_email']);
            if ($rec['outcome'] === 'sent') {
                $row = mo_mark_recipient_sent($pdo, $r, (string)($rec['message_id'] ?? ''), (string)($rec['thread_id'] ?? ''));
                if ($crmMode) {
                    try { $admin->recordSend($row, $camp); }
                    catch (Throwable $e) { /* stays 'pending'; safe to retry */ }
                } else {
                    try { $sheet = $sheet ?? new McpSheetSync(); mo_sheet_sync_one($pdo, $sheet, $row, $camp); }
                    catch (Throwable $e) { /* stays 'pending'; retry_sheet_sync recovers it */ }
                }
                $out['sent']++;
            } elseif ($rec['outcome'] === 'not_sent' || ($rec['outcome'] === 'not_applicable' && ($rec['reason'] ?? '') === 'failed')) {
                $pdo->prepare("UPDATE marketing_campaign_recipients SET status='failed', error='reconciled_not_sent' WHERE id=?")->execute([$r['id']]);
                $out['not_sent']++;
            } else {
                $pdo->prepare("UPDATE marketing_campaign_recipients SET error=? WHERE id=?")
                    ->execute([substr('reconcile_pending: ' . ($rec['reason'] ?? 'unknown'), 0, 250), $r['id']]);
                $out['unknown']++;
            }
            $detail[] = ['email' => $r['prospect_email'], 'outcome' => $rec['outcome'], 'reason' => $rec['reason'] ?? ''];
        }
        if (in_array($camp['status'], ['partial', 'completed'], true)) mo_rollup($pdo, $cid);
        mo_audit($pdo, $userEmail, 'campaign_reconcile', $cid, $out);
        mo_out(['success' => true] + $out + ['detail' => $detail]);
    }

    case 'resolve_uncertain': {
        // Operator decision for a send Gmail lookup cannot settle.
        $cid = (string)($in['campaign_id'] ?? '');
        $rid = (int)($in['recipient_id'] ?? 0);
        $outcome = (string)($in['outcome'] ?? '');
        if (!in_array($outcome, ['sent', 'not_sent'], true)) mo_fail('outcome must be sent or not_sent');
        $r = $pdo->prepare("SELECT r.*, c.status cstatus FROM marketing_campaign_recipients r
            JOIN marketing_campaigns c ON c.id=r.campaign_id WHERE r.id=? AND r.campaign_id=?");
        $r->execute([$rid, $cid]);
        $row = $r->fetch(PDO::FETCH_ASSOC);
        if (!$row) mo_fail('not found', 404);
        if ($row['status'] !== 'uncertain') mo_fail('recipient is not uncertain');
        $mailer = new MarketingMailer($pdo, $baseUrl);
        $msgId = trim((string)($in['message_id'] ?? ''));
        // The ledger row may already be settled (e.g. by reconcile).
        $mailer->resolveUncertain(mo_ref($cid), (string)$row['prospect_email'], $outcome, $msgId !== '' ? $msgId : null);
        if ($outcome === 'sent') {
            $sentRow = mo_mark_recipient_sent($pdo, $row, preg_match('/^[A-Za-z0-9_-]{6,80}$/', $msgId) ? $msgId : '', '');
            if (mo_crm($pdo) !== null) {
                $cc = $pdo->prepare("SELECT id,name,kind FROM marketing_campaigns WHERE id=?");
                $cc->execute([$cid]);
                $campRow = $cc->fetch(PDO::FETCH_ASSOC) ?: ['id' => $cid, 'name' => '', 'kind' => 'initial'];
                try { mo_crm_admin($pdo, $userEmail)->recordSend($sentRow, $campRow); }
                catch (Throwable $e) { error_log('[marketing-admin] crm recordSend: ' . $e->getMessage()); }
            }
        } else {
            $pdo->prepare("UPDATE marketing_campaign_recipients SET status='failed', error='operator_confirmed_not_sent' WHERE id=?")->execute([$rid]);
        }
        if (in_array($row['cstatus'], ['partial', 'completed'], true)) mo_rollup($pdo, $cid);
        mo_audit($pdo, $userEmail, 'recipient_resolve_uncertain', $cid, ['recipient_id' => $rid, 'outcome' => $outcome]);
        mo_out(['success' => true]);
    }

    case 'retry_sheet_sync': {
        // Re-attempt Google Sheet write-backs for confirmed sends. No mail.
        $cid = (string)($in['campaign_id'] ?? '');
        $c = $pdo->prepare("SELECT * FROM marketing_campaigns WHERE id=?");
        $c->execute([$cid]);
        $camp = $c->fetch(PDO::FETCH_ASSOC);
        if (!$camp) mo_fail('not found', 404);
        if (mo_crm($pdo) !== null) {
            // CRM mode writes back to MySQL synchronously at send time;
            // there is no sheet queue to retry.
            mo_audit($pdo, $userEmail, 'campaign_sheet_sync', $cid, ['synced' => 0, 'failed' => 0, 'crm' => true]);
            mo_out(['success' => true, 'synced' => 0, 'failed' => 0, 'crm' => true]);
        }
        try { $sheet = new McpSheetSync(); $sheet->sheet(); } catch (Throwable $e) { mo_fail('prospect sheet unreachable', 502); }
        $res = mo_sheet_sync_pending($pdo, $sheet, $camp);
        mo_audit($pdo, $userEmail, 'campaign_sheet_sync', $cid, $res);
        mo_out(['success' => true] + $res);
    }

    /* ------------------------------------------------------------------ */
    /* Phase 3: CRM prospect/organization management (MySQL only)          */
    /* ------------------------------------------------------------------ */

    case 'prospect_match_emails': {
        // Read-only batch match for bulk campaign entry. Accepts an
        // 'emails' array or a 'text' blob (any separators - addresses are
        // extracted by pattern). Returns EVERY CRM contact per address so
        // the UI can flag ambiguous shared-email matches; nothing is
        // selected or written here.
        $crm = mo_crm($pdo);
        if ($crm === null) mo_fail('crm_unavailable', 503);
        $raw = [];
        if (isset($in['text']) && is_string($in['text'])) {
            preg_match_all('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $in['text'], $mm);
            $raw = $mm[0] ?? [];
        }
        foreach ((array)($in['emails'] ?? []) as $e) $raw[] = (string)$e;
        if (count($raw) > 200) mo_fail('too many addresses (max 200)');
        $kind = ($in['kind'] ?? 'initial') === 'followup' ? 'followup' : 'initial';
        $matched = $crm->matchEmails($raw);

        // Emails already recipients of the target campaign (when given).
        $inCampaign = [];
        $cid = trim((string)($in['campaign_id'] ?? ''));
        if ($cid !== '') {
            $ex = $pdo->prepare('SELECT prospect_email FROM marketing_campaign_recipients WHERE campaign_id=?');
            $ex->execute([$cid]);
            foreach ($ex->fetchAll(PDO::FETCH_COLUMN) as $e) $inCampaign[strtolower((string)$e)] = true;
        }

        $out = [];
        foreach ($matched as $email => $contacts) {
            $rows = [];
            foreach ($contacts as $p) {
                $f = $p['fields'] ?? [];
                $rows[] = [
                    'id'         => (int)($p['id'] ?? 0),
                    'contact_id' => (int)($f['contact_id'] ?? $p['id'] ?? 0),
                    'name'       => (string)($p['contact_name'] ?? ''),
                    'org'        => (string)($f['org'] ?? ''),
                    'email'      => $email,
                    'eligible'   => !empty($p['eligibility'][$kind]['ok'] ?? false),
                    'flags'      => array_values((array)($p['flags'] ?? [])),
                    'in_campaign' => isset($inCampaign[$email]),
                ];
            }
            $out[] = ['email' => $email, 'matches' => $rows];
        }
        // Preserve submission order of first appearance for unmatched too:
        // matchEmails only returns normalized valid addresses; report the
        // count of unique valid addresses submitted.
        mo_out(['success' => true, 'kind' => $kind, 'results' => $out,
            'matched_count' => count(array_filter($out, fn($r) => $r['matches'] !== []))]);
    }

    case 'prospect_create': {
        $admin = mo_crm_admin($pdo, $userEmail);
        try {
            $r = $admin->createContact($in);
        } catch (InvalidArgumentException $e) { mo_fail($e->getMessage()); }
        mo_audit($pdo, $userEmail, 'prospect_create', null, ['contact_id' => $r['id']]);
        mo_out(['success' => true, 'contact_id' => $r['id'], 'warnings' => $r['warnings'],
            'review_reasons' => $r['review_reasons']]);
    }

    case 'prospect_update': {
        $admin = mo_crm_admin($pdo, $userEmail);
        $id = (int)($in['contact_id'] ?? 0);
        $version = (int)($in['version'] ?? -1);
        if ($id <= 0) mo_fail('contact_id required');
        if ($version < 0) mo_fail('version required');
        try {
            $r = $admin->updateContact($id, $in, $version);
        } catch (CrmConflict $e) { mo_fail($e->getMessage(), 409); }
          catch (InvalidArgumentException $e) { mo_fail($e->getMessage()); }
        mo_audit($pdo, $userEmail, 'prospect_update', null, ['contact_id' => $id, 'changed' => $r['changed']]);
        mo_out(['success' => true, 'warnings' => $r['warnings'], 'changed' => $r['changed'], 'version' => $r['version']]);
    }

    case 'prospect_activity': {
        $admin = mo_crm_admin($pdo, $userEmail);
        $id = (int)($in['contact_id'] ?? 0);
        $type = (string)($in['type'] ?? '');
        $details = (string)($in['details'] ?? '');
        if ($id <= 0) mo_fail('contact_id required');
        try {
            $admin->addActivity($id, $type, $details);
        } catch (InvalidArgumentException $e) { mo_fail($e->getMessage()); }
        mo_audit($pdo, $userEmail, 'prospect_activity', null, ['contact_id' => $id, 'type' => $type]);
        mo_out(['success' => true]);
    }

    case 'prospect_review_resolve': {
        $admin = mo_crm_admin($pdo, $userEmail);
        $id = (int)($in['contact_id'] ?? 0);
        if ($id <= 0) mo_fail('contact_id required');
        try { $admin->resolveReview($id); }
        catch (InvalidArgumentException $e) { mo_fail($e->getMessage()); }
        mo_audit($pdo, $userEmail, 'prospect_review_resolve', null, ['contact_id' => $id]);
        mo_out(['success' => true]);
    }

    case 'prospect_reactivate': {
        // Restart the follow-up cadence on an exhausted prospect. Guarded
        // server-side by reactivateOutreach() (current cycle must hold
        // >= MAX_TOUCHES confirmed sends and no recorded response; DNC/
        // unsubscribed/bounced/invalid can never reactivate). No outreach
        // history is altered and nothing is sent.
        $admin = mo_crm_admin($pdo, $userEmail);
        $id = (int)($in['contact_id'] ?? 0);
        if ($id <= 0) mo_fail('contact_id required');
        try { $r = $admin->reactivateOutreach($id); }
        catch (InvalidArgumentException $e) { mo_fail($e->getMessage()); }
        catch (RuntimeException $e) { mo_fail($e->getMessage(), 503); }
        mo_audit($pdo, $userEmail, 'prospect_reactivate', null,
            ['contact_id' => $id, 'cycle_sends' => $r['cycle_sends']]);
        mo_out(['success' => true]);
    }

    case 'org_create': {
        $admin = mo_crm_admin($pdo, $userEmail);
        try { $r = $admin->createOrg($in); }
        catch (InvalidArgumentException $e) { mo_fail($e->getMessage()); }
        mo_audit($pdo, $userEmail, 'org_create', null, ['org_id' => $r['id']]);
        mo_out(['success' => true, 'org_id' => $r['id'], 'warnings' => $r['warnings']]);
    }

    case 'org_update': {
        $admin = mo_crm_admin($pdo, $userEmail);
        $id = (int)($in['org_id'] ?? 0);
        if ($id <= 0) mo_fail('org_id required');
        try { $r = $admin->updateOrg($id, $in); }
        catch (InvalidArgumentException $e) { mo_fail($e->getMessage()); }
        mo_audit($pdo, $userEmail, 'org_update', null, ['org_id' => $id, 'changed' => $r['changed']]);
        mo_out(['success' => true, 'warnings' => $r['warnings'], 'changed' => $r['changed']]);
    }

    case 'org_dnc_set': {
        // Organization-level Do Not Contact: blocks marketing outreach to
        // every current and future contact of the organization and its
        // verified domain(s). Contacts and history are untouched.
        mo_crm_admin($pdo, $userEmail);
        $id = (int)($in['org_id'] ?? 0);
        $reason = trim((string)($in['reason'] ?? ''));
        if ($id <= 0) mo_fail('org_id required');
        if ($reason === '') mo_fail('reason required');
        try { $r = (new SuppressionService($pdo))->suppressOrganization($id, (string)$userEmail, $reason); }
        catch (RuntimeException $e) { mo_fail($e->getMessage()); }
        mo_audit($pdo, $userEmail, 'org_dnc_set', null, ['org_id' => $id, 'reason' => $reason,
            'already_dnc' => $r['already_dnc'], 'domains' => $r['domains'], 'new_domains' => $r['new_domains'],
            'contacts' => $r['contacts']]);
        mo_out(['success' => true] + $r);
    }

    case 'org_dnc_clear': {
        // Deliberate removal: requires the organization's exact name and a
        // reason. Contact-level suppression is never lifted here.
        mo_crm_admin($pdo, $userEmail);
        $id = (int)($in['org_id'] ?? 0);
        if ($id <= 0) mo_fail('org_id required');
        try {
            $r = (new SuppressionService($pdo))->unsuppressOrganization($id, (string)$userEmail,
                (string)($in['confirm_name'] ?? ''), (string)($in['reason'] ?? ''));
        } catch (RuntimeException $e) { mo_fail($e->getMessage()); }
        mo_audit($pdo, $userEmail, 'org_dnc_clear', null, ['org_id' => $id, 'reason' => trim((string)($in['reason'] ?? '')),
            'was_dnc' => $r['was_dnc'], 'domains_removed' => $r['domains_removed']]);
        mo_out(['success' => true] + $r);
    }

    case 'bulk_update': {
        $admin = mo_crm_admin($pdo, $userEmail);
        $ids = (array)($in['contact_ids'] ?? []);
        $fields = (array)($in['fields'] ?? []);
        try { $r = $admin->bulkUpdate($ids, $fields); }
        catch (InvalidArgumentException $e) { mo_fail($e->getMessage()); }
        mo_audit($pdo, $userEmail, 'bulk_update', null, ['count' => $r['updated'], 'fields' => array_keys($fields)]);
        mo_out(['success' => true] + $r);
    }

    case 'campaign_add_recipients': {
        $admin = mo_crm_admin($pdo, $userEmail);
        $ids = (array)($in['contact_ids'] ?? []);
        $cid = trim((string)($in['campaign_id'] ?? ''));
        $newName = trim((string)($in['new_campaign_name'] ?? ''));
        $kind = ($in['kind'] ?? 'initial') === 'followup' ? 'followup' : 'initial';
        $dryRun = !empty($in['dry_run']);
        try {
            $r = $admin->addToCampaign($ids, $cid !== '' ? $cid : null,
                $newName !== '' ? $newName : null, $kind, mo_campaign_max(), $dryRun);
        } catch (InvalidArgumentException $e) { mo_fail($e->getMessage()); }
        if (!$dryRun) {
            mo_audit($pdo, $userEmail, 'campaign_add_recipients', $r['campaign_id'],
                ['requested' => count($ids), 'added' => $r['added']]);
        }
        mo_out(['success' => true, 'campaign_id' => $r['campaign_id'], 'added' => $r['added'], 'results' => $r['results']]);
    }

    /* Phase 4: campaign wizard + management (CRM mode only). */

    case 'campaign_create': {
        $admin = mo_crm_admin($pdo, $userEmail);
        $ids = array_values(array_filter(array_map('intval', (array)($in['contact_ids'] ?? [])), fn($i) => $i > 0));
        try {
            $r = $admin->createCampaign([
                'name' => (string)($in['name'] ?? ''),
                'kind' => (string)($in['kind'] ?? 'initial'),
                'description' => $in['description'] ?? null,
                'template_id' => $in['template_id'] ?? null,
                'contact_ids' => $ids,
            ], mo_campaign_max());
        } catch (InvalidArgumentException $e) { mo_fail($e->getMessage()); }
        mo_audit($pdo, $userEmail, 'campaign_create', $r['campaign_id'],
            ['name' => (string)($in['name'] ?? ''), 'kind' => (string)($in['kind'] ?? 'initial'), 'recipients' => $r['added']]);
        mo_out(['success' => true, 'campaign_id' => $r['campaign_id'], 'added' => $r['added'], 'results' => $r['results']]);
    }

    case 'campaign_update': {
        $admin = mo_crm_admin($pdo, $userEmail);
        $cid = trim((string)($in['campaign_id'] ?? ''));
        if ($cid === '') mo_fail('campaign_id required');
        try { $r = $admin->updateCampaignMeta($cid, $in); }
        catch (InvalidArgumentException $e) { mo_fail($e->getMessage()); }
        mo_audit($pdo, $userEmail, 'campaign_update', $cid, ['changed' => $r['changed']]);
        mo_out(['success' => true, 'changed' => $r['changed']]);
    }

    case 'campaign_recipient_remove': {
        $admin = mo_crm_admin($pdo, $userEmail);
        $cid = trim((string)($in['campaign_id'] ?? ''));
        $rid = (int)($in['recipient_id'] ?? 0);
        if ($cid === '' || $rid <= 0) mo_fail('campaign_id and recipient_id required');
        try { $r = $admin->removeRecipient($cid, $rid); }
        catch (InvalidArgumentException $e) { mo_fail($e->getMessage()); }
        mo_audit($pdo, $userEmail, 'campaign_recipient_remove', $cid, ['recipient_id' => $rid]);
        mo_out(['success' => true] + $r);
    }

    case 'campaign_recipients_remove': {
        // Bulk removal by CRM contact ids - one transaction, all-or-nothing.
        $admin = mo_crm_admin($pdo, $userEmail);
        $cid = trim((string)($in['campaign_id'] ?? ''));
        $cids = array_values(array_unique(array_filter(array_map('intval', (array)($in['contact_ids'] ?? [])), fn($i) => $i > 0)));
        if ($cid === '' || $cids === []) mo_fail('campaign_id and contact_ids required');
        if (count($cids) > 1000) mo_fail('too many contact_ids (max 1000)');
        try { $r = $admin->removeRecipientsByContact($cid, $cids); }
        catch (InvalidArgumentException $e) { mo_fail($e->getMessage()); }
        mo_audit($pdo, $userEmail, 'campaign_recipients_remove', $cid,
            ['requested' => count($cids), 'removed' => $r['removed_count'], 'missing_contact_ids' => $r['missing_contact_ids']]);
        mo_out(['success' => true] + $r);
    }

    case 'campaign_send_control': {
        // Pause/resume/stop for background campaign sending. Pause only
        // stops the worker from starting NEW batches - an in-flight
        // synchronous batch always finishes. Stop cancels the request
        // entirely; remaining approved recipients can be sent later.
        $cid = trim((string)($in['campaign_id'] ?? ''));
        $action = (string)($in['action'] ?? '');
        if ($cid === '') mo_fail('campaign_id required');
        if (!in_array($action, ['pause', 'resume', 'stop'], true)) mo_fail('action must be pause, resume or stop');
        $c = $pdo->prepare("SELECT * FROM marketing_campaigns WHERE id=?");
        $c->execute([$cid]);
        $camp = $c->fetch(PDO::FETCH_ASSOC);
        if (!$camp) mo_fail('not found', 404);
        if (!in_array($camp['status'], ['approved', 'partial', 'sending'], true)) mo_fail('campaign is not sending');
        if ($action === 'pause') {
            $pdo->prepare('UPDATE marketing_campaigns SET send_paused=1 WHERE id=?')->execute([$cid]);
        } elseif ($action === 'resume') {
            $pdo->prepare('UPDATE marketing_campaigns SET send_paused=0 WHERE id=? AND send_requested=1')->execute([$cid]);
            if ($pdo->query("SELECT send_paused FROM marketing_campaigns WHERE id=" . $pdo->quote($cid))->fetchColumn() != 0) {
                mo_fail('nothing to resume - start sending first', 409);
            }
        } else { // stop
            $pdo->prepare('UPDATE marketing_campaigns SET send_requested=0, send_paused=1 WHERE id=?')->execute([$cid]);
        }
        mo_audit($pdo, $userEmail, 'campaign_send_' . $action, $cid, null);
        $st = $pdo->prepare('SELECT send_requested, send_paused, status FROM marketing_campaigns WHERE id=?');
        $st->execute([$cid]);
        mo_out(['success' => true, 'send' => $st->fetch(PDO::FETCH_ASSOC)]);
    }

    case 'import_preview': {
        $admin = mo_crm_admin($pdo, $userEmail);
        $csv = (string)($in['csv'] ?? '');
        if ($csv === '') mo_fail('csv required');
        try { $rows = $admin->previewImport($csv); }
        catch (InvalidArgumentException $e) { mo_fail($e->getMessage()); }
        mo_out(['success' => true, 'rows' => $rows, 'unmapped_columns' => $admin->unmappedColumns()]);
    }

    case 'import_commit': {
        $admin = mo_crm_admin($pdo, $userEmail);
        $records = (array)($in['records'] ?? []);
        if (!$records) mo_fail('records required');
        if (count($records) > ProspectCrmAdmin::MAX_IMPORT_ROWS) mo_fail('too many records');
        try { $r = $admin->commitImport($records); }
        catch (Throwable $e) { mo_fail('import failed: ' . $e->getMessage(), 500); }
        mo_audit($pdo, $userEmail, 'import_commit', null, $r);
        mo_out(['success' => true] + $r);
    }

    case 'template_save': {
        $tid = (int)($in['id'] ?? 0);
        $name = trim((string)($in['name'] ?? ''));
        $kind = ($in['kind'] ?? 'initial') === 'followup' ? 'followup' : 'initial';
        $subject = trim((string)($in['subject_tpl'] ?? ''));
        $body = mo_sanitize_html((string)($in['body_tpl'] ?? ''));
        $isDefault = !empty($in['is_default']) ? 1 : 0;
        if ($name === '' || $subject === '' || $body === '') mo_fail('name, subject and body required');
        if ($isDefault) {
            $pdo->prepare("UPDATE marketing_templates SET is_default=0 WHERE kind=?")->execute([$kind]);
        }
        if ($tid > 0) {
            $pdo->prepare("UPDATE marketing_templates SET name=?,kind=?,subject_tpl=?,body_tpl=?,is_default=? WHERE id=?")
                ->execute([substr($name,0,120), $kind, substr($subject,0,255), $body, $isDefault, $tid]);
        } else {
            $pdo->prepare("INSERT INTO marketing_templates (name,kind,subject_tpl,body_tpl,is_default,created_by) VALUES (?,?,?,?,?,?)")
                ->execute([substr($name,0,120), $kind, substr($subject,0,255), $body, $isDefault, $userEmail]);
        }
        mo_audit($pdo, $userEmail, 'template_save', null, ['id' => $tid, 'name' => $name]);
        mo_out(['success' => true]);
    }

    case 'template_delete': {
        $tid = (int)($in['id'] ?? 0);
        $pdo->prepare("DELETE FROM marketing_templates WHERE id=?")->execute([$tid]);
        mo_audit($pdo, $userEmail, 'template_delete', null, ['id' => $tid]);
        mo_out(['success' => true]);
    }

    default:
        mo_fail('unknown action', 404);
}
