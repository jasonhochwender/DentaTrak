<?php
/**
 * Static regression test for Marketing Outreach administration.
 *
 * Verifies:
 *  - MARKETING_OUTREACH flag exists and defaults off
 *  - marketing-outreach.php uses the shared admin shell and is gated by
 *    super-user/dev AND the feature flag
 *  - admin nav only shows Marketing when the flag is enabled
 *  - api/marketing-admin.php enforces session, super-user/dev, flag,
 *    and CSRF before any action
 *  - approval binds a content hash; send re-checks suppression and caps
 *    recipients at 10
 *  - marketing-send.php still delegates to the shared mailer and keeps
 *    its token contract
 *  - footer/mailer preserve unsubscribe + suppression mechanics
 *  - locale coverage for marketing_admin in every locale
 *
 * No database or browser required.
 */

declare(strict_types=1);

$baseDir = __DIR__ . '/..';
$failures = [];
$passes = 0;

function assertContains(string $path, string $pattern, string $message): void
{
    global $failures, $passes;
    $content = @file_get_contents($path);
    if ($content === false || !preg_match($pattern, $content)) {
        $failures[] = $message;
    } else {
        $passes++;
    }
}

function assertNotContains(string $path, string $pattern, string $message): void
{
    global $failures, $passes;
    $content = @file_get_contents($path);
    if ($content === false || preg_match($pattern, $content)) {
        $failures[] = $message;
    } else {
        $passes++;
    }
}

$api = $baseDir . '/api/marketing-admin.php';
$page = $baseDir . '/marketing-outreach.php';
$flags = $baseDir . '/api/feature-flags.php';
$layout = $baseDir . '/admin-layout.php';
$mailer = $baseDir . '/api/marketing/MarketingMailer.php';
$sendEp = $baseDir . '/api/marketing-send.php';
$cliSend = $baseDir . '/scripts/marketing-campaign-send.php';
$footer = $baseDir . '/api/marketing/MarketingFooter.php';
$dir = $baseDir . '/api/marketing/ProspectDirectory.php';
$migration = $baseDir . '/migrations/2026_11_03_marketing_admin.php';

// ---- 1. Feature flag ----
assertContains($flags, '/MARKETING_OUTREACH.\s*=>\s*false/', 'MARKETING_OUTREACH must default to false');

// ---- 2. Admin page gating + shell ----
assertContains($page, '/isSuperUser\(\$appConfig, \$userEmail\) \|\| \$isDev/', 'page must gate on super-user or dev');
assertContains($page, '/isFeatureEnabled\(\'MARKETING_OUTREACH\'\)/', 'page must require MARKETING_OUTREACH flag');
assertContains($page, '/paAdminChrome\(\'marketing\'/', 'page must render inside the shared admin shell');
assertContains($page, '/paAdminChromeEnd\(\)/', 'page must close the shared admin shell');
assertContains($page, '/meta name="csrf-token"/', 'page must expose the CSRF token');
assertContains($page, '/api\/marketing-admin\.php/', 'page must call the marketing admin API');

// ---- 3. Nav integration ----
assertContains($layout, '/marketing-outreach\.php/', 'admin nav must link marketing-outreach.php');
assertContains($layout, '/isFeatureEnabled\(\'MARKETING_OUTREACH\'\)/', 'nav item must be flag-gated');

// ---- 4. API gates ----
assertContains($api, '/empty\(\$_SESSION\[\'db_user_id\'\]\)/', 'API must require an authenticated session');
assertContains($api, '/!isSuperUser\(\$appConfig, \$userEmail\) && !\$isDev/', 'API must 403 non-super-users outside dev');
assertContains($api, '/isFeatureEnabled\(\'MARKETING_OUTREACH\'\)/', 'API must 404 when the flag is off');
assertContains($api, '/hash_equals\(\(string\)\(\$_SESSION\[\'csrf_token\'\]/', 'POST mutations must verify the session CSRF token');
assertContains($api, '/mo_fail\(\'unauthenticated\', 401\)/', 'API must 401 unauthenticated requests');
assertContains($api, '/mo_fail\(\'forbidden\', 403\)/', 'API must 403 unauthorized requests');
assertContains($api, '/mo_fail\(\'not_found\', 404\)/', 'API must 404 when flag disabled');

// ---- 5. Send safety ----
assertContains($api, '/const MO_MAX_RECIPIENTS = 500/', 'campaign cap must allow large campaigns (500 default)');
assertContains($api, '/function mo_campaign_max\(\)/', 'campaign cap must be configurable via MARKETING_CAMPAIGN_MAX');
assertContains($api, '/content_hash/', 'approval must bind a content hash');
assertContains($api, '/content changed since approval/', 'send must refuse content edited after approval');
$runner = $baseDir . '/api/marketing/CampaignSendRunner.php';
$support = $baseDir . '/api/marketing/CampaignSendSupport.php';
assertContains($support, '/isSuppressed\(\$email\)/', 'send must re-check email suppression');
assertContains($support, '/isOrgBlocked\(\$email\)/', 'send must re-check org suppression and org-level Do Not Contact');
assertContains($runner, '/preCheck\(\$email, \$camp\[\'kind\'\], \$ctx\)/', 'send must run the kind-aware sheet pre-check');
assertContains($runner, '/mo_elig_ctx\(/', 'send must build per-recipient eligibility context');
assertContains($runner, '/new_thread_not_acknowledged/', 'send must skip unacknowledged unthreaded follow-ups');
assertContains($api, '/mo_audit\(/', 'mutations must write the audit log');
assertContains($api, '/send_requested=1, send_paused=0/', 'send must mark the campaign for the background worker');
assertContains($api, '/send already in progress/', 'concurrent send must be refused');

// ---- 5c. Large campaigns: paging, batching, pause/resume, worker ----
assertContains($api, "/case 'campaign_recipients'/", 'API must serve paged campaign recipients');
assertContains($api, '/recipient_counts/', 'campaign detail must return status counts for progress');
assertContains($api, "/case 'campaign_send_control'/", 'API must expose pause/resume/stop');
assertContains($api, '/send_paused=1/', 'pause must set the worker gate');
assertContains($api, '/MO_THREAD_BATCH/', 'thread resolution must be bounded per request');
assertContains($api, '/MO_GEN_BATCH/', 'message generation must be bounded per request');
$worker = $baseDir . '/api/marketing-send-worker.php';
assertContains($worker, '/requireQueueWorkerToken\(\)/', 'send worker must require the queue worker token');
assertContains($worker, '/send_requested=1 AND send_paused=0/', 'worker must only drain authorized unpaused campaigns');
assertContains($worker, '/CampaignSendRunner/', 'worker must reuse the shared send runner');
assertContains($worker, '/hash_equals/', 'worker must re-verify the approval content hash');
assertContains($baseDir . '/scripts/provision-send-worker.sh', '/marketing-send-worker\.php/', 'scheduler provisioning must target the send worker');
assertContains($baseDir . '/cloudbuild.yaml', '/provision-send-worker\.sh/', 'cloudbuild must provision the send worker schedule');
assertContains($baseDir . '/migrations/2026_11_22_marketing_large_campaigns.php', '/send_requested/', 'migration must add send_requested');
assertContains($baseDir . '/migrations/2026_11_22_marketing_large_campaigns.php', '/send_paused/', 'migration must add send_paused');
assertContains($baseDir . '/js/marketing-crm.js', '/campaign_recipients/', 'CRM UI must page recipients through the API');
assertContains($baseDir . '/js/marketing-crm.js', '/campaign_send_control/', 'CRM UI must expose send controls');
assertContains($page, '/id="moRecipBar"/', 'page must render the recipient filter bar');
assertContains($page, '/id="moCampProgress"/', 'page must render the campaign progress bar');
assertContains($baseDir . '/api/marketing/McpCampaignTools.php', '/RECIPIENTS_PAGE_MAX/', 'MCP get_campaign must paginate recipients');
assertContains($baseDir . '/api/marketing/McpCampaignTools.php', '/CAMPAIGN_MAX = 500/', 'MCP campaign capacity must match the raised cap');

// ---- 5d. Approval is the single send authorization ----
// There is no separate Authorize Sending step: approving a campaign
// authorizes its recipients (legacy send_authorized flag still honored),
// and the allowlist lift applies only to approved-or-later campaigns.
assertNotContains($api, "/case 'campaign_send_auth'/", 'separate send-authorization endpoint must be removed');
assertContains($api, '/send_authorized=1, send_authorized_by=/', 'approval must record send authorization on the campaign');
assertContains($baseDir . '/api/marketing/CampaignSendSupport.php', '/function mo_campaign_send_authorized/', 'runner must read authorization fresh per batch');
assertContains($baseDir . '/api/marketing/CampaignSendSupport.php', "/'approved', 'partial', 'sending', 'completed'/", 'approved-or-later campaigns must count as send-authorized');
assertContains($baseDir . '/api/marketing/CampaignSendSupport.php', '/send_authorized, status/', 'legacy send_authorized flag must still be honored');
assertContains($baseDir . '/api/marketing/MarketingMailer.php', '/function deliveryCheck/', 'mailer must expose the campaign-aware delivery gate');
assertContains($baseDir . '/api/marketing/MarketingMailer.php', "/'campaign_authorized'/", 'send must honor the server-side authorization flag');
assertContains($baseDir . '/api/marketing/CampaignSendRunner.php', '/campaign_authorized/', 'runner must pass authorization to the mailer');
assertContains($baseDir . '/migrations/2026_11_23_marketing_campaign_send_auth.php', '/send_authorized/', 'migration must add send_authorized');
assertNotContains($baseDir . '/js/marketing-crm.js', '/campaign_send_auth/', 'CRM UI must not expose a separate authorization control');
assertNotContains($page, '/id="moCampAuth/', 'page must not render an authorization button');
assertContains($baseDir . '/js/marketing-crm.js', '/confirmSendCampaignInfo/', 'approve-and-send must confirm with campaign name and recipient count');
assertContains($page, '/confirm_send_campaign_info/', 'page must pass the send-confirmation string');

// ---- 5e. Background message generation ----
assertContains($api, "/case 'campaign_generate_request'/", 'API must expose queued generation');
assertContains($api, '/CampaignGenerator/', 'admin endpoint must delegate generation to the shared service');
assertContains($baseDir . '/api/marketing/CampaignGenerator.php', '/gen_attempts/', 'generator must track per-recipient attempts');
assertContains($baseDir . '/api/marketing/CampaignGenerator.php', '/prospect_not_found/', 'generator must record durable failures');
assertContains($worker, '/CampaignGenerator/', 'send worker must drain queued generation');
assertContains($worker, '/gen_requested=1/', 'worker must select queued generation campaigns');
assertContains($baseDir . '/migrations/2026_11_24_marketing_campaign_generation.php', '/gen_requested/', 'migration must add gen_requested');
assertContains($baseDir . '/js/marketing-crm.js', '/campaign_generate_request/', 'CRM UI must queue generation');
assertContains($baseDir . '/js/marketing-crm.js', '/refreshCampaign/', 'CRM UI must preserve recipient page state on refresh');

// ---- 5a. Controlled pilot: per-recipient send selection ----
// recipient_ids may only narrow the sendable set; every other gate still
// applies per row. The env allowlist remains the hard delivery gate.
assertContains($api, '/\$in\[\'recipient_ids\'\]/', 'send must accept an optional recipient_ids selection');
assertContains($runner, '/AND id IN \(/', 'recipient_ids must filter the recipient query');
assertContains($api, '/\'recipient_ids\' => \$recipIds/', 'send audit must record the recipient selection');
assertContains($baseDir . '/js/marketing-crm.js', '/data-act="sendone"/', 'campaign UI must offer a per-recipient send action');
assertContains($baseDir . '/js/marketing-crm.js', '/recipient_ids: \[r\.id\]/', 'per-recipient send must pass recipient_ids to the API');
assertContains($baseDir . '/api/marketing/CampaignContentHash.php', '/function compute\(PDO \$pdo, string \$campaignId\)/', 'content hash must be shared with verification tooling');
assertContains($baseDir . '/scripts/marketing-inspect.php', '/--pilot-check/', 'inspector must support read-only pilot verification');
assertContains($baseDir . '/scripts/marketing-inspect.php', '/CampaignContentHash::compute/', 'pilot check must recompute the approval hash');

// ---- 5b. Pre-launch hardening ----
$elig = $baseDir . '/api/marketing/OutreachEligibility.php';
$policy = $baseDir . '/api/marketing/MarketingSendingPolicy.php';
$thread = $baseDir . '/api/marketing/OutreachThreadResolver.php';
$hardening = $baseDir . '/migrations/2026_11_12_marketing_send_hardening.php';
$schemaCheck = $baseDir . '/scripts/marketing-schema-check.php';

assertContains($flags, '/MARKETING_SENDING.\s*=>\s*false/', 'MARKETING_SENDING must default to false');
assertContains($flags, '/MARKETING_SEND_ALLOWLIST/', 'allowlist env var must be documented in flags');
// Administration vs sending separation
assertContains($api, '/sending_disabled/', 'admin send must refuse when sending is disabled');
assertContains($api, '/new MarketingSendingPolicy\(\)/', 'admin API must build the sending policy');
assertContains($sendEp, '/sending_disabled|recipient_not_allowlisted/', 'token endpoint must surface delivery-control blocks');
// Kind-aware eligibility
assertContains($elig, '/KIND_INITIAL/', 'eligibility must define campaign kinds');
assertContains($elig, '/no_prior_outreach/', 'follow-ups must require prior outreach');
assertContains($elig, '/already_contacted/', 'initial outreach must refuse contacted prospects');
assertContains($elig, '/do_not_contact/', 'eligibility must enforce Do Not Contact');
assertContains($runner, '/mo_elig_ctx\(/', 'send must build per-recipient eligibility context (5c duplicate guard)');
// Threading
assertContains($thread, '/campaign_record/', 'thread resolver must use campaign records');
assertContains($thread, '/send_ledger/', 'thread resolver must use the send ledger');
assertContains($thread, '/sheet_notes/', 'thread resolver must use sheet notes');
assertContains($thread, '/ambiguous/', 'thread resolver must refuse ambiguous threads');
assertContains($api, '/resolve_threads/', 'admin API must expose thread re-resolution');
// Uncertain/reconciliation + sheet write-back
assertContains($api, '/resolve_uncertain/', 'admin API must expose operator resolution');
assertContains($api, '/reconcile/', 'admin API must expose ledger reconciliation');
assertContains($api, '/retry_sheet_sync/', 'admin API must expose sheet write-back retry');
assertContains($api, '/sheet_sync_status/', 'recipients must track sheet write-back state');
assertContains($mailer, '/uncertain/', 'mailer must model uncertain outcomes');
assertContains($mailer, '/X-DentaTrak-Send-Id/', 'mailer must stamp sends for reconciliation');
assertContains($mailer, '/idempotency_key/', 'mailer must persist the idempotency key');
// Recovery actions must never send mail: they are separate cases that do
// not call MarketingMailer::send (checked structurally below).
$apiSrc = (string)@file_get_contents($api);
foreach (['reconcile', 'resolve_uncertain', 'retry_sheet_sync', 'resolve_threads'] as $act) {
    if (preg_match('/case \'' . $act . '\'\s*:\s*\{(.*?)\n    \}/s', $apiSrc, $m)) {
        ok2(!str_contains($m[1], "->send("), "action '$act' must not send mail");
    }
}
function ok2(bool $cond, string $msg): void {
    global $failures, $passes;
    if ($cond) $passes++; else $failures[] = $msg;
}
// Migrations + schema check
assertContains($hardening, '/idempotency_key/', 'hardening migration must add the idempotency key');
assertContains($hardening, '/uncertain/', 'hardening migration must allow the uncertain status');
assertContains($schemaCheck, '/--post/', 'schema check must support post verification');

// ---- 6. Shared mailer + endpoint contract ----
assertContains($sendEp, '/new MarketingMailer\(/', 'marketing-send.php must delegate to the shared mailer');
assertContains($sendEp, '/HTTP_X_OUTREACH_TOKEN/', 'marketing-send.php must keep token auth');
assertContains($mailer, '/marketing_sends/', 'mailer must use the send ledger for idempotency');
assertContains($mailer, '/eligibility\(\[\$to\]\)/', 'mailer must re-check eligibility before send');
assertContains($mailer, '/issueToken\(/', 'mailer must issue per-recipient unsubscribe tokens');
assertContains($mailer, '/List-Unsubscribe/', 'mailer must emit RFC 8058 headers');
assertContains($mailer, '/thread_id/', 'mailer must support Gmail thread_id for follow-ups');

// ---- 7. Footer ----
assertContains($footer, '/PO Box 1/', 'footer must carry the postal address');
assertContains($footer, '/Tryon, NC 28782/', 'footer must carry the city/state/zip');
assertContains($footer, '/dentatrak\.com/', 'footer must link to the site');
assertContains($footer, '/unsubscribe/', 'footer must include an unsubscribe link');
assertContains($footer, '/brandAssetPublicUrl\(\'logo_standard\'\)/', 'footer logo must reference the central Standard Logo asset');

// ---- 8. Prospect directory ----
assertContains($dir, '/missing_contact/', 'directory must flag missing contact details');
assertContains($dir, '/do_not_contact/', 'directory must flag do-not-contact');
assertContains($dir, '/duplicate_org/', 'directory must flag duplicate organizations');
assertContains($dir, '/parseSheetDate/', 'directory must parse mixed sheet date formats');
assertContains($dir, '/followup_ts/', 'directory must expose follow-up timestamps');

// ---- 9. Migration tables ----
foreach (['marketing_templates', 'marketing_campaigns', 'marketing_campaign_recipients', 'marketing_audit_log'] as $t) {
    assertContains($migration, '/CREATE TABLE IF NOT EXISTS ' . $t . '/', "migration must create $t");
}

// ---- 10. Locale coverage ----
$required = ['title','tab_prospects','tab_campaigns','tab_followups','tab_templates','tab_history',
    'confirm_send','approve_warn','send_result','retry_failed','new_campaign','generate_emails'];
foreach (glob($baseDir . '/locales/*.json') as $f) {
    $loc = basename($f);
    $j = json_decode((string)@file_get_contents($f), true);
    if (!is_array($j) || !isset($j['marketing_admin']) || !is_array($j['marketing_admin'])) {
        $failures[] = "$loc missing marketing_admin section";
        continue;
    }
    foreach ($required as $k) {
        if (!isset($j['marketing_admin'][$k]) || $j['marketing_admin'][$k] === '') {
            $failures[] = "$loc marketing_admin.$k missing";
        } else { $passes++; }
    }
    if (!isset($j['admin_nav']['marketing']) || $j['admin_nav']['marketing'] === '') {
        $failures[] = "$loc admin_nav.marketing missing";
    } else { $passes++; }
}

// ---- 11. New-conversation acknowledgment + editor + MIME ----
// Follow-ups that cannot be matched to an original Gmail thread must be
// explicitly acknowledged at approval; the send path enforces the flag.
assertContains($api, '/allow_new_threads/', 'approve must require explicit new-thread acknowledgment');
assertContains($api, '/unresolved_threads/', 'approve must fail closed when unthreaded follow-ups are unacknowledged');
assertContains($api, '/new_thread_ack/', 'campaign must persist the new-thread acknowledgment');
assertContains($runner, '/new_thread_not_acknowledged/', 'send must skip unacknowledged unthreaded follow-ups');
$mig17 = $baseDir . '/migrations/2026_11_17_marketing_new_thread_ack.php';
assertContains($mig17, '/new_thread_ack/', 'migration must add new_thread_ack column');
// Outbound mail is multipart/alternative with a plain-text part so the
// compliance footer and unsubscribe link reach every client.
assertContains($mailer, '/multipart\/alternative/', 'mailer must send multipart/alternative');
assertContains($mailer, '/text\/plain/', 'mailer must include a plain-text part');
assertContains($mailer, '/MarketingFooter::text\(/', 'plain-text part must carry the text footer');
assertContains($mailer, '/MarketingFooter::html\(/', 'html part must carry the html footer');
// AI prompt must forbid outcome guarantees and invented facts. The
// generator moved into the shared CampaignGenerator service (admin
// endpoint + send worker both use it).
$genSrc = $baseDir . '/api/marketing/CampaignGenerator.php';
assertContains($genSrc, '/Do NOT claim DentaTrak eliminates manual work/', 'AI prompt must ban elimination claims');
assertContains($genSrc, '/never invent facts/', 'AI prompt must forbid invented facts');
assertContains($genSrc, '/complements practice-management software/', 'AI prompt must position as complementary');
// Editor: rich-text surface + plain-text paste + server-side sanitize on save.
assertContains($page, '/mo-body-edit/', 'campaign editor must use the rich-text surface');
assertContains($baseDir . '/js/marketing-crm.js', '/contenteditable="true"/', 'editor must be contenteditable');
assertContains($baseDir . '/js/marketing-crm.js', '/insertText/', 'editor must paste as plain text');
assertContains($api, '/mo_sanitize_html\(\(string\)\(\$in\[\'body_html\'\]/', 'save_message must sanitize HTML');
// Thread status reasons must be explainable in the UI.
foreach (['threadReasonNone','threadReasonAmbiguous','threadReasonUnavailable','threadReasonUnverified','threadReasonInvalid','threadReasonAction','newThreadsWarn','newThreadsAck'] as $k) {
    assertContains($page, '/' . $k . ':/', "page must pass $k to the CRM UI");
}

// ---- 11. Canonical unsubscribe construction + fail-closed send safeguard ----
$unsubSrc = $baseDir . '/api/marketing/MarketingUnsubscribe.php';
$workerSrc = $baseDir . '/api/marketing-send-worker.php';
$unsubPage = $baseDir . '/unsubscribe.php';
$oneClick = $baseDir . '/api/unsubscribe-one-click.php';
$mcpTools = $baseDir . '/api/marketing/McpCampaignTools.php';
assertContains($unsubSrc, '/PRODUCTION_ORIGIN = \'https:\/\/dentatrak\.com\'/', 'central unsubscribe builder must define the canonical production origin');
assertContains($unsubSrc, '/unapproved_scheme/', 'central unsubscribe builder must reject non-HTTPS base URLs');
assertContains($unsubSrc, '/unapproved_domain/', 'central unsubscribe builder must reject unapproved domains');
assertContains($unsubSrc, '/invalid_token/', 'central unsubscribe builder must validate token shape');
assertContains($unsubSrc, '/validateTransmissionMaterials/', 'central unsubscribe builder must validate footer/header transmission materials');
assertContains($mailer, '/MarketingUnsubscribe::urlForToken/', 'mailer must use the central unsubscribe URL builder');
assertContains($mailer, '/MarketingUnsubscribe::validateTransmissionMaterials/', 'mailer must validate unsubscribe materials immediately before transmission');
assertContains($mailer, '/unsubscribe validation failed/', 'mailer must fail closed with a token-free validation error');
assertContains($mailer, '/unsubscribe_validation_failed/', 'mailer must write token-free administrative audit failures');
assertContains($workerSrc, '/MarketingUnsubscribe::baseUrlFromConfig\(\$appConfig\)/', 'scheduled send worker must use the validated configured base URL');
assertContains($sendEp, '/MarketingUnsubscribe::baseUrlFromConfig\(\$appConfig\)/', 'token send endpoint must use the validated configured base URL');
assertContains($api, '/MarketingUnsubscribe::baseUrlFromConfig\(\$appConfig\)/', 'admin campaign send path must use the validated configured base URL');
assertContains($cliSend, '/MarketingUnsubscribe::baseUrlFromConfig\(\$appConfig\)/', 'CLI campaign send path must use the validated configured base URL');
assertNotContains($workerSrc, '/getBaseUrl\(\)/', 'scheduled send worker must not use the missing getBaseUrl fallback that produced relative links');
assertContains($api, '/MarketingUnsubscribe::previewUrl/', 'admin preview must use the centralized unsubscribe URL builder');
assertContains($mcpTools, '/MarketingUnsubscribe::previewUrl/', 'MCP preview must use the centralized unsubscribe URL builder');
assertContains($unsubPage, '/GET renders confirmation only/', 'footer unsubscribe GET must not mutate suppression');
assertContains($unsubPage, '/REQUEST_METHOD.*POST/', 'footer unsubscribe mutation must require POST');
assertContains($oneClick, '/REQUEST_METHOD.*POST/', 'one-click endpoint must require POST');
assertContains($oneClick, '/List-Unsubscribe.*One-Click/', 'one-click endpoint must validate the RFC 8058 POST field');

echo "marketing-admin-test: $passes passed, " . count($failures) . " failed\n";
foreach ($failures as $f) echo "  FAIL: $f\n";
exit($failures ? 1 : 0);
