<?php
/**
 * Ask DentaTrak - product-help knowledge corpus.
 *
 * Builds a factual, flag-aware description of real DentaTrak functionality
 * for the assistant's planner prompt. Steps reference UI elements through
 * t() so the guidance names the same labels the user actually sees in the
 * active locale. Feature sections gated by feature flags or practice
 * settings are only included when that surface really exists for the
 * current practice - the model must never describe capabilities that are
 * not present.
 *
 * This corpus deliberately documents HOW to perform actions; Ask DentaTrak
 * itself stays read-only.
 *
 * MAINTENANCE: this file is the single authoritative knowledge source for
 * product-help answers. When a release adds, renames, moves or gates a
 * user-facing surface, update the matching section here in the same
 * release (see "Ask DentaTrak knowledge review" in AGENTS.md). Every UI
 * reference must resolve through t() against shipped locale keys - never
 * hardcode a label, and never describe functionality that is not deployed
 * and enabled for the asking practice.
 */

require_once __DIR__ . '/practice-security.php';
require_once __DIR__ . '/workflow-stages.php';
require_once __DIR__ . '/feature-flags.php';
require_once __DIR__ . '/keyboard-shortcuts.php';
require_once __DIR__ . '/export-artifacts.php';
require_once __DIR__ . '/subscription-access.php';
require_once __DIR__ . '/lab-acknowledgment.php';

/**
 * Build the help corpus text for the AI planner prompt.
 *
 * @param int $practiceId Active practice (already validated upstream).
 * @return string
 */
function buildAskDentatrakHelpText(int $practiceId): string {
    global $appConfig;

    $menu  = t('settings.settings');                    // profile menu item label
    $users = t('settings.navigation.users');            // "Practice Users & Roles"
    $display = t('settings.navigation.display');        // "Display & Behavior"
    $security = t('settings.navigation.security');      // "Security"
    $integrations = t('settings.navigation.integrations');
    $casesTab = t('navigation.cases');
    $insightsTab = t('navigation.insights');
    $createCase = t('cases.create_new_case');
    $dueDate = t('cases.due_date');
    $apptDate = t('cases.patient_appointment_date');
    $assignedTo = t('cases.assigned_to');
    $addUser = t('settings.users.practice_users.add_user');
    $stages = buildWorkflowStagesPromptText($practiceId);

    // Verified UI labels for the workflow guide below - every step names
    // the control exactly as it appears in the active locale.
    $saveSettings = t('settings.common.save_settings');
    $roleAdmin = t('settings.users.practice_users.admin');
    $roleInsights = t('settings.users.practice_users.insights');
    $roleAssignedOnly = t('settings.users.practice_users.assigned_only');
    $roleLab = t('settings.users.practice_users.lab');
    $roleRemove = t('settings.users.practice_users.remove');
    $labelsTitle = t('settings.users.shared_assignment_labels.title');
    $labelsAdd = t('settings.users.shared_assignment_labels.add');
    $labelsLab = t('settings.users.shared_assignment_labels.lab_checkbox');
    $btnCreateCase = t('cases.create_case');
    $btnSaveAll = t('cases.save_all_changes');
    $viewCaseTitle = t('cases.view_case');
    $editLabel = t('common.edit');
    $moveTo = t('cases.move_to');
    $shippingLabel = t('cases.shipping_optional');
    $viewFull = t('cases.list.view_board');
    $viewCompact = t('cases.list.view_compact');
    $viewList = t('cases.list.view_list');
    $filterSort = t('filters.filters');
    $filterClear = t('filters.clear_filters');
    $filterSearchHint = t('filters.search_placeholder');
    $sortHeading = t('filters.sort_heading');
    $sortAdd = t('filters.add_sort');
    $sortReset = t('filters.reset_sort');
    $caseTypeLabel = t('cases.case_type');
    $reviewStatusLabel = t('filters.review_status');
    $carrierLabel = t('cases.carrier');
    $lateLabel = t('filters.late_cases');
    $dueSoonLabel = t('filters.due_soon');
    $apptRiskLabel = t('filters.appt_risk');
    $atRiskLabel = t('filters.at_risk_only');
    $workflowColsTitle = t('settings.workflow_columns.title');
    $stageNamesTitle = t('settings.display.workflow_stage_names.title');
    $settingsPhoneNote = t('settings.messages.phone_unavailable');
    $practiceInsights = t('insights.practice_insights');
    $labInsights = t('insights.lab_insights');

    $help = [];
    $help[] = "DENTATRAK PRODUCT GUIDE (verified current functionality and approved public product information)";

    /* --- Who is asking: role-scoped surfaces differ (admins configure the
       practice; members get personal settings only; lab collaborators and
       assigned-only members are narrower still). The planner must use this
       to avoid pointing the asker at controls they cannot reach. --- */
    $perms = function_exists('getUserPracticePermissions') ? getUserPracticePermissions($practiceId) : null;
    if ($perms) {
        $roleLine = $perms['is_admin']
            ? 'a practice administrator - full Settings (all sections), practice-wide configuration, user management'
            : 'a standard member - Settings shows only their personal sections (Appearance plus personal Security); practice-wide sections do not exist for them';
        $notes = [];
        if (!empty($perms['is_owner'])) $notes[] = 'practice owner';
        if (!empty($perms['is_lab'])) $notes[] = 'a LAB COLLABORATOR (external lab participant; never a practice admin, cannot change practice settings, sees only cases assigned to them or their lab labels)';
        if (!empty($perms['limited_visibility'])) $notes[] = 'assigned-only visibility (sees only cases assigned to them or to labels they receive)';
        $notes[] = !empty($perms['can_view_analytics']) ? 'has the Insights tab' : 'does NOT have the Insights tab (the Insights permission is off for them)';
        $help[] = "THE PERSON ASKING is {$roleLine}."
            . ($notes ? "\nAdditional membership flags: " . implode('; ', $notes) . '.' : '')
            . "\nNever send them to controls outside this reach - if a step needs an administrator, say a practice administrator must do it.";
    }

    /* --- Product basics: what DentaTrak is (public marketing copy plus a
       verified feature summary; this was historically a thin answer) --- */
    $help[] = "What DentaTrak is:\n" . t('marketing.hero.lead')
        . "\nIn practice that means: a Kanban-style case board per practice where each case card carries the patient, dentist, case type, due/appointment dates, assignee, comments, attachments, and shipping/tracking; columns map to the practice's own workflow stages; filters, sorting, list/board views, notifications, Insights reporting, and PMS integrations (such as Open Dental) sit on top of that board."
        . "\nDentaTrak is NOT a practice-management system and does not replace one: it does not do scheduling, charting, claims, or billing of patients. It tracks lab/case work for the practice team and lab partners.";

    /* --- Pricing & plans: all values from the localized public pricing
       section (marketing.pricing) and display_prices in appConfig - never
       invent numbers or features. Pricing feature strings may carry
       presentational emphasis markup for the landing page; the knowledge
       corpus is plain text, so it is stripped here. --- */
    $p = function (string $k) { return strip_tags(t('marketing.pricing.' . $k)); };
    $perMonth = $p('per_month'); // "/month"
    $help[] = <<<TXT
Pricing and plans (current public pricing):
- {$p('operate')}: {$p('operate_price_month')}{$perMonth}, {$p('operate_annual')}. {$p('operate_description')} Includes: {$p('operate_features_1')}, {$p('operate_features_attachments')}, {$p('operate_features_2')}, {$p('operate_features_3')}.
- {$p('control')}: {$p('control_price_month')}{$perMonth}, {$p('control_annual')}. {$p('control_description')} Includes: {$p('control_features_1')}, {$p('control_features_2')}, {$p('control_features_3')}, {$p('control_features_4')}, {$p('control_features_5')}, {$p('control_features_6')}.
- {$p('scale')}: {$p('scale_price_month')}{$perMonth}, {$p('scale_annual')}. {$p('scale_description')} Includes: {$p('scale_features_1')}, {$p('scale_features_2')}, {$p('scale_features_3')}. {$p('scale_addon_title')}: {$p('scale_addon_month')} / {$p('scale_addon_year')}.
Trial: {$p('lead')}
{$p('transparency_body')}
TXT;

    /* --- Support & contact: approved public addresses only. The support
       email comes from appConfig/footer string; the security address is
       extracted from the approved HIPAA page copy so there is no second
       hardcoded copy to go stale. --- */
    $supportEmail = $appConfig['support_email'] ?? 'support@dentatrak.com';
    $securityEmail = 'security@dentatrak.com';
    $hipaaContact = t('marketing.hipaa.contact_body');
    if (preg_match('/[\w.+-]+@[\w-]+\.[\w.]+/', $hipaaContact, $m)) {
        $securityEmail = $m[0];
    }
    $feedback = t('navigation.feedback');
    $help[] = <<<TXT
Support and contact (approved public channels):
- Product support email: {$supportEmail}
- Security, privacy, data-handling, BAA, or vulnerability reports: {$securityEmail} (advise users NOT to include patient health information in security reports).
- In-app "{$feedback}" option in the profile menu for general feedback.
- There is no separate support portal; the channels above are the way to reach DentaTrak.
TXT;

    if (isFeatureEnabled('CUSTOMER_FEEDBACK')) {
        $help[] = <<<'TXT'
Customer surveys (optional feedback invitations):
- DentaTrak occasionally emails targeted survey invitations (for example near the end of a trial); eligible users may also see a dismissible survey banner in the app. Participation is always optional.
- The invitation email link opens the survey page; links expire and each invitation accepts one response. Do not include patient health information in free-text answers.
- Every invitation email includes an opt-out link; opting out stops all future survey invitations. The in-app banner can also be dismissed without answering.
- A survey may ask to reuse a quote as a public testimonial; that only happens after the customer reviews the exact wording and attribution and gives explicit consent on the testimonial review page. Nothing is published without consent plus DentaTrak approval.
TXT;
    }

    /* --- Other public product facts --- */
    $localeNames = [];
    foreach (getSupportedLocales() as $code => $meta) {
        if (!empty($meta['enabled'])) {
            $localeNames[] = $meta['nativeName'] ?? $meta['name'] ?? $code;
        }
    }
    $langList = implode(', ', $localeNames);
    $billing = t('navigation.billing');
    $hipaaTitle = t('marketing.seo.hipaa.title');
    $help[] = <<<TXT
Other product facts (public):
- Attachments/storage: "{$p('operate_features_attachments')}" on every plan - no per-practice attachment limit is advertised.
- Interface languages: {$langList}. Users pick a language from the header language selector or "{$menu}".
- Billing & subscription management: profile menu > "{$billing}".
- Security & HIPAA: DentaTrak publishes a "{$hipaaTitle}" page on the public site covering encryption, access controls, audit logging and Business Associate Agreements. Practice admins manage the BAA under "{$menu}" > Practice.
TXT;

    /* --- Keyboard shortcuts: the registry is the complete, verified list.
       The model must answer only from this list and must say a shortcut
       does not exist rather than inventing one. Key combinations are
       platform-specific and never translated. --- */
    $byScope = [];
    foreach (getLocalizedKeyboardShortcuts() as $s) {
        if (empty($s['enabled'])) {
            continue;
        }
        $byScope[$s['scope_label']][] =
            '- Windows/Linux "' . $s['win'] . '", macOS "' . $s['mac'] . '": ' . $s['description'];
    }
    $shortcutText = 'Keyboard shortcuts (complete verified list - do not invent others):';
    foreach ($byScope as $scopeLabel => $lines) {
        $shortcutText .= "\n" . $scopeLabel . ":\n" . implode("\n", $lines);
    }
    $shortcutText .= "\nGlobal shortcuts do not fire while the user is typing into a text field, and standard dialog keys (Esc closes the active dialog, Enter submits forms) follow normal conventions.";
    $help[] = $shortcutText;

    /* --- Settings access model (verified): every signed-in user gets the
       Settings menu item, but the sections are role-scoped. Members see
       only personal sections; practice-wide sections never render for
       them. The whole dialog is desktop/tablet-only. --- */
    $settingsNav = implode('", "', [
        t('settings.navigation.practice'), $display, $users,
        $security, t('settings.navigation.data_privacy'), $integrations,
    ]);
    $saveSettings = t('settings.common.save_settings');
    $cancelSettings = t('common.cancel');
    $scopeAccount = t('settings.display.scope.account');
    $scopePractice = t('settings.display.scope.practice');
    $help[] = <<<TXT
Settings (who and where):
- "{$menu}" appears in the profile menu for EVERY user, not only administrators. What each person sees inside depends on their role.
- Section headers carry a "{$scopeAccount}" or "{$scopePractice}" scope label - account-scoped items are personal to the signed-in user; practice-scoped items are practice-wide and admin-managed.
- Practice ADMINISTRATORS see all sections: "{$settingsNav}". Standard MEMBERS see only "{$display}" (the personal Appearance group) and "{$security}" (their own password, two-factor, session-timeout preference and active sessions). Lab collaborators and other non-admin members get the same reduced view.
- Members never see the Practice, Users & Roles, Data & Privacy or Integrations sections at all - do not tell a member to look for them; those steps require a practice administrator.
- Settings is desktop/tablet only. On a phone the app shows "{$settingsPhoneNote}" equivalent - tell phone users to continue on a larger screen.
- One "{$saveSettings}" button at the bottom saves every pending change in the dialog (personal and practice-wide together); "{$cancelSettings}" discards all pending edits and reverts controls to their saved values.
TXT;

    $help[] = <<<TXT
Add a user / team member (practice admin, desktop or tablet):
1. Open the profile menu (top right) and choose "{$menu}".
2. Go to "{$users}".
3. Type the person's email address into the email field.
4. Click "{$addUser}" (or press Enter) - the person appears as a new row in the Practice Users table.
5. In their row, set the access checkboxes: "{$roleAdmin}" (manage practice settings and users), "{$roleInsights}" (view Insights analytics), "{$roleAssignedOnly}" (only sees cases assigned to them), "{$roleLab}" (lab participant; only shown when Lab Insights is enabled).
6. Click "{$saveSettings}". Nothing is saved - and no invitation goes out - until "{$saveSettings}" is clicked. On save, the person is added to the practice and receives an invitation email.
Important order: the email is entered FIRST, "{$addUser}" is clicked SECOND, roles are set THIRD, and "{$saveSettings}" LAST. Clicking "{$addUser}" alone does not invite anyone.
TXT;

    $help[] = <<<TXT
Change a user's role or remove a user (practice admin):
1. "{$menu}" > "{$users}". The Practice Users table lists every member with role checkboxes.
2. Tick or untick "{$roleAdmin}", "{$roleInsights}", "{$roleAssignedOnly}", or "{$roleLab}" in their row, or click "{$roleRemove}" to remove them.
3. Click "{$saveSettings}" - role edits are staged in the table and only take effect on save.
TXT;

    $help[] = <<<TXT
Add a lab or shared assignment label (practice admin):
1. "{$menu}" > "{$users}" > "{$labelsTitle}".
2. Type the label name in the input, tick "{$labelsLab}" if it represents a lab partner (only shown when Lab Insights is enabled), and click "{$labelsAdd}".
3. Click "{$saveSettings}". Labels then appear alongside people in the "{$assignedTo}" dropdown on every case and on board cards; they are not user accounts.
TXT;

    $help[] = <<<TXT
Create a case:
1. On the "{$casesTab}" tab, click "+ {$createCase}".
2. Fill in patient name, dentist, case type, "{$dueDate}", optional "{$apptDate}", "{$assignedTo}", notes and attachments. The Status dropdown defaults to the first workflow stage but a different stage can be selected before saving (for cases already underway).
3. Click "{$btnCreateCase}". The card appears in the chosen board column.
TXT;

    $help[] = <<<TXT
Open and edit a case:
1. Desktop: double-click the card, or open the card's case-actions menu (the three-dot button on the card) and choose "{$editLabel}". Phone: tap the card. List view: open the case from the row's actions.
2. Update "{$dueDate}", status, "{$assignedTo}", or any other field - including the "{$shippingLabel}" section (carrier + tracking number).
3. Click "{$btnSaveAll}". The board, filters and Insights metrics update automatically.
Cases a user may not edit (or archived cases) open read-only as "{$viewCaseTitle}".
TXT;

    $help[] = <<<TXT
Case statuses / workflow:
Cases move across a Kanban board with the practice's columns: {$stages}.
- Desktop: drag a card between columns, or change Status inside the case form. Moving a case BACKWARD may prompt to record a remake.
- Phone: cards cannot be dragged - use the case-actions menu's "{$moveTo}" dropdown instead; columns are navigated with the arrows and column dropdown at the bottom of the board.
- Admins customize the workflow itself in "{$menu}" > "{$display}": "{$workflowColsTitle}" adds, renames, reorders and archives columns (the first and last are required; 2-10 active columns), and "{$stageNamesTitle}" changes stage display labels.
TXT;

    $help[] = <<<TXT
Case views, filters and sorting:
- The "{$casesTab}" toolbar switches between "{$viewFull}" (full cards), "{$viewCompact}" (smaller cards) and "{$viewList}" (a sortable table of all cases).
- The "{$filterSort}" button opens the filter bar: a search box ("{$filterSearchHint}"), "{$caseTypeLabel}", "{$assignedTo}", "{$reviewStatusLabel}", "{$carrierLabel}" dropdowns, and "{$lateLabel}", "{$dueSoonLabel}", "{$apptRiskLabel}" / "{$atRiskLabel}" checkboxes. "{$filterClear}" resets them.
- The same bar has a "{$sortHeading}" section that orders cards within each column ("{$sortAdd}", "{$sortReset}").
TXT;

    $caseActions = t('cases.actions_menu');
    $printLabel = t('common.print');
    $archiveLabel = t('common.archive');
    $recordRemake = t('remakes.record_remake');
    $help[] = <<<TXT
Case actions menu and printing:
Every case card has a "{$caseActions}" menu (the three-dot button). Its actions are "{$editLabel}", "{$printLabel}", "{$recordRemake}", and "{$archiveLabel}" - plus a "{$moveTo}" dropdown on phones. "{$printLabel}" prints the case details. The same menu exists on rows in "{$viewList}" view.
TXT;

    $attachmentsLabel = t('cases.attachments_optional');
    $trackingLabel = t('cases.tracking_number');
    $trackLink = t('cases.track_package');

    // Comments and revision-history tabs are feature-flagged surfaces; only
    // describe the ones this deployment actually shows.
    $caseDetailLines = [];
    if (isFeatureEnabled('SHOW_COMMENTS')) {
        $commentsTab = t('cases.comments.title');
        $caseDetailLines[] = "- Inside an open case, the \"{$commentsTab}\" tab holds team comments with @mentions that notify the mentioned member.";
    }
    if (isFeatureEnabled('SHOW_REVISION_HISTORY')) {
        $historyTab = t('cases.history.title');
        $caseDetailLines[] = "- The \"{$historyTab}\" tab shows the case's revision history.";
    }
    // Supported attachment types come from the upload allowlist in
    // appConfig - the single source the upload endpoint enforces.
    $exts = $appConfig['gcs']['allowed_extensions'] ?? [];
    $modelExts = array_values(array_intersect($exts, ['stl', 'obj', 'ply', 'dcm']));
    $imageExts = array_values(array_intersect($exts, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'tiff', 'tif', 'bmp', 'svg']));
    $docExts   = array_values(array_intersect($exts, ['pdf', 'zip']));
    $fmtParts = [];
    if ($modelExts) $fmtParts[] = '3D models/scans (' . implode(', ', $modelExts) . ')';
    if ($imageExts) $fmtParts[] = 'images (' . implode(', ', $imageExts) . ')';
    if ($docExts)   $fmtParts[] = 'documents (' . implode(', ', $docExts) . ')';
    $fmtText = $fmtParts ? implode('; ', $fmtParts) : 'the configured allowed file types';
    $caseDetailLines[] = "- \"{$attachmentsLabel}\" in the case form: upload files while creating or editing. Supported types: {$fmtText}. Images open in an in-app preview viewer; other files (including STL scan files) download through each file's action. If an upload is rejected, the file type or size is outside the allowed set.";
    $caseDetailLines[] = "- \"{$shippingLabel}\" in the case form: \"{$carrierLabel}\" dropdown plus \"{$trackingLabel}\"; a \"{$trackLink}\" link appears next to a saved tracking number.";
    $help[] = "Comments, attachments, shipping and history on a case:\n" . implode("\n", $caseDetailLines);

    if (isFeatureEnabled('SHOW_CASE_DOWNLOAD_ALL')) {
        $downloadAll = t('attachments.download_all');
        $help[] = <<<TXT
Download all files for a case:
1. Open the case.
2. In the Attachments area, click "{$downloadAll}" to get a ZIP of every eligible file.
Individual files can also be downloaded one at a time with each file's Download action.
TXT;
    }

    $help[] = <<<TXT
Two-factor authentication (your own account):
1. "{$menu}" > "{$security}".
2. Under Two-Factor Authentication, click Enable and scan the QR code with an authenticator app.
3. Enter the 6-digit code to confirm.
Practice admins can require 2FA for the whole practice in "{$security}" as well.
TXT;

    /* --- Session timeouts & staying signed in (verified against
       api/session-policy.php + session-timeout.js). All names come from
       the Settings > Security labels the user actually sees. --- */
    $stTitle = t('settings.security.session_timeout.title');
    $stLabel = t('settings.security.session_timeout.label');
    $stDesc = t('settings.security.session_timeout.description');
    $stEffective = t('settings.security.session_timeout.effective', ['value' => '<selected or default>']);
    $stLocked = t('settings.security.session_timeout.practice_locked');
    $polTitle = t('settings.security.practice_session_policy.title');
    $polDefault = t('settings.security.practice_session_policy.default_label');
    $polCustomize = t('settings.security.practice_session_policy.customize_label');
    $polMax = t('settings.security.practice_session_policy.max_label');
    $polExtended = t('settings.security.practice_session_policy.extended_confirm_label');
    $sessTitle = t('settings.security.sessions.title');
    $sessBtn = t('settings.security.sessions.button');
    $warnTitle = t('session.expiring_title');
    $stayIn = t('session.stay_logged_in');
    $logoutNow = t('session.logout_now');
    $optList = implode(', ', array_map(function ($s) { return t('settings.security.session_timeout.option.' . $s); }, [1800, 3600, 7200, 14400, 28800, 43200]));
    $help[] = <<<TXT
Session timeouts, sign-out and staying signed in (account vs practice):
- "{$stTitle}" ("{$menu}" > "{$security}", "{$scopeAccount}" scope): "{$stDesc}" Every member sees the "{$stEffective}" line and, when the practice allows it, a "{$stLabel}" menu. Choices: {$optList}, plus a "Practice default" choice that follows whatever the practice sets.
- When the practice does NOT allow customization, the menu is hidden and the member sees "{$stLocked}" - an individual timeout simply cannot be chosen; only a practice administrator can change that.
- "{$polTitle}" ("{$menu}" > "{$security}", "{$scopePractice}" scope, practice administrators only): "{$polDefault}" for everyone, "{$polCustomize}", and "{$polMax}". The practice default applies to every member; a member's own choice is never allowed above the maximum; when customization is off, everyone's stored preference is kept but ignored - re-enabling restores it (still capped at the maximum). Policy changes apply on each member's next request - nobody needs to sign out and back in.
- Extended policy values (8 hours or 12 hours for the default or the maximum) require the administrator to tick an acknowledgment ("{$polExtended}") before saving - the warning explains the unattended/shared-workstation risk. Members picking their own timeout never need that acknowledgment.
- Two different clocks bound a session: the configurable INACTIVITY timeout above (no genuine user input - typing, clicks, scrolling, page actions; background notifications and read-only checks do not count), and a fixed absolute lifetime of 24 hours from sign-in that activity and "{$stayIn}" cannot extend. Whichever ends first signs the user out.
- Workstation sleep is NOT the same as inactivity: closing the laptop or letting it sleep does not pause the clock - the session still ends on its schedule, and the app detects it on the next check after wake. Being asleep is neither required for, nor protective against, expiry.
- Shortly before the inactivity timeout ends (about five minutes by default), a "{$warnTitle}" dialog offers "{$stayIn}" (extends the inactivity window - it cannot push past the 24-hour absolute cap) and "{$logoutNow}". If the dialog is ignored the user is signed out and returns to the login page.
- "{$sessTitle}" ("{$menu}" > "{$security}", "{$scopeAccount}"): "{$sessBtn}" signs out every OTHER device/browser where this account is logged in while keeping the current one - the answer for "I lost my laptop" or "I left myself signed in at the office".
- "Remember my email" on the sign-in page only pre-fills the email field - it never extends a session or keeps anyone signed in.
TXT;

    if (isCaseReviewTrackingEnabled($practiceId)) {
        $help[] = <<<TXT
"Needs Review" status:
The practice has Case Review Tracking enabled (set under "{$menu}" > "{$display}"). Cases can be flagged Needs Review and then Mark Reviewed from the case card or case view - it is a review flag, not a workflow stage.
TXT;
    }

    /* Lab acknowledgment is an optional practice-level toggle; only
       describe it when the practice actually has it on. */
    if (function_exists('isLabAcknowledgmentEnabled')
        && isLabAcknowledgmentEnabled($practiceId)) {
        $laLabel = t('settings.display.lab_ack.label');
        $laAwaiting = t('cases.lab_ack.awaiting');
        $laNeedsInfo = t('cases.lab_ack.needs_info');
        $laConfirm = t('cases.lab_ack.confirm_receipt');
        $laRecord = t('cases.lab_ack.record_confirmation');
        $laPromised = t('cases.lab_ack.promised_label');
        $help[] = <<<TXT
Lab acknowledgment (enabled for this practice):
- "{$menu}" > "{$display}" > "{$laLabel}" asks labs to confirm receipt and give an expected return date. Assigning a case to a lab member or lab label marks it "{$laAwaiting}".
- The lab opens the case and clicks "{$laConfirm}" (optionally setting a "{$laPromised}") or "{$laNeedsInfo}" to say what is missing; practice staff can "{$laRecord}" for confirmations received by phone or email. The promised return date is the lab's own commitment - it never overwrites the due date or the patient appointment.
- Acknowledgment is a receipt flag, not a workflow stage: it never changes the case's column or blocks progress. Reassigning to a different lab starts a fresh request - the old lab's confirmation never transfers.
TXT;
    }

    $help[] = <<<TXT
Appointment Risk:
When enabled under "{$menu}" > "{$display}", cases whose "{$dueDate}" is close to (or past) the "{$apptDate}" are highlighted At Risk so the team can act before the appointment. "At Risk only" in the filter panel shows them.
TXT;

    $pastDueLabel = t('settings.display.past_due.label');
    $comingDueLabel = t('settings.display.coming_due.label');
    $autoArchiveLabel = t('settings.display.auto_archive.label');
    $help[] = <<<TXT
Board highlighting and auto-archive (Display & Behavior):
- "{$pastDueLabel}" and "{$comingDueLabel}" tint board cards when a case is past due or approaching its due date; admins set the day thresholds.
- "{$autoArchiveLabel}" moves cases in the final column out of the board after the configured number of days (0 = never). Archived cases are never deleted - they stay restorable on the Archived Cases screen.
TXT;

    if (isFeatureEnabled('SHOW_GOOGLE_DRIVE_BACKUP')) {
        $gdLabel = t('settings.display.google_drive.label');
        $help[] = <<<TXT
Google Drive backup (available in this deployment):
- "{$menu}" > "{$display}" > "{$gdLabel}" backs up every practice case (details and attached files) to a shared Google Drive folder kept in sync as cases change. Requirements: a Google sign-in account, Google Workspace with a signed BAA (PHI is copied), only new cases created after enabling are backed up, and disabling preserves existing backup files.
TXT;
    }

    if (isFeatureEnabled('SHOW_PMS_INTEGRATIONS')) {
        $help[] = buildAskDentatrakOpenDentalHelp($menu, $integrations, $casesTab, $caseActions);
    }

    // Scanner help is gated on the scanner rollout itself - NOT on
    // SHOW_PMS_INTEGRATIONS - so scanner questions are answered (or
    // correctly declined) for every practice.
    $help[] = buildAskDentatrakScannerHelp($practiceId);

    $viewArchived = t('archive.view_archived_button');
    $restoreLabel = t('archive.actions.restore');
    $deletePerm = t('archive.actions.delete_permanently');
    $help[] = <<<TXT
Archive, restore and delete cases:
1. Archive: open the case's "{$caseActions}" menu and choose "{$archiveLabel}", then confirm. The card leaves the board.
2. Restore or review: click "{$viewArchived}" on the "{$casesTab}" toolbar to open the Archived Cases screen, where cases can be searched, filtered, viewed, printed, and "{$restoreLabel}"d back onto the board.
3. "{$deletePerm}" on the Archived Cases screen removes a case forever - this cannot be undone.
TXT;

    $help[] = <<<TXT
Remakes:
"{$recordRemake}" in a case's "{$caseActions}" menu records a remake with a reason and attribution. Moving a case backward in the workflow may also prompt to record one. Remake counts and trends are analyzed in Insights; the assistant can report recorded remake counts and remake rates.
TXT;

    $attTitle = t('insights.attention.title');
    $attViewAll = t('insights.attention.view_all');
    $help[] = <<<TXT
Insights:
"{$insightsTab}" (visible only to users whose "{$roleInsights}" permission is enabled in "{$users}") contains "{$practiceInsights}" (volume, turnaround, workload, Recommendations) and "{$labInsights}" (lab comparison and performance). Deep analysis questions belong there.
- The "{$attTitle}" section inside "{$practiceInsights}" lists the active cases needing action now - overdue, appointment risk, due soon, and lab-acknowledgment follow-ups - each with a View Case link; "{$attViewAll}" opens the "{$casesTab}" board filtered to just those cases.
TXT;

    /* --- Multiple practices & the consolidated Scale view --- */
    $switchPractice = t('practice_switcher.switch_practice');
    $allPractices = t('org_view.all_practices');
    $orgInsightsTitle = t('org_insights.title');
    $scaleName = t('marketing.pricing.scale', [], 'Scale');
    $help[] = <<<TXT
Multiple practices:
- Users who belong to more than one practice pick the active practice in "{$switchPractice}" (profile menu / top bar). "{$allPractices}" appears there as an additional scope only when the organization is on the {$scaleName} plan and owns at least two authorized practices.
- "{$allPractices}" is a consolidated LIST of cases across the user's authorized practices (board/compact views stay per-practice). Creating or editing a case still happens inside one real practice; a member only sees the practices they actually belong to.
- "{$orgInsightsTitle}" ({$scaleName} plan) aggregates workload, completions, on-time rate and lab turnaround across authorized practices in "{$insightsTab}"; practices where the user lacks Insights permission are excluded.
TXT;

    $notifTitle = t('notifications.title');
    $notifAll = t('notifications.all');
    $notifUnread = t('notifications.unread');
    $notifMarkAll = t('notifications.mark_all_read');
    $prefsTitle = t('preferences.title');
    // The event list is generated from the same preference keys the UI
    // renders, so the corpus names exactly the toggles the user sees.
    $prefEvents = [];
    foreach (['case_created', 'assignment_changed', 'file_added', 'file_deleted',
              'notes_changed', 'status_changed', 'due_date_changed',
              'appointment_date_changed', 'case_details_changed', 'mention',
              'comment_added'] as $ev) {
        $prefEvents[] = t('preferences.events.' . $ev);
    }
    $masterLabel = t('preferences.master_label');
    $help[] = <<<TXT
Notifications and preferences:
- The bell icon in the header opens "{$notifTitle}" with "{$notifAll}" / "{$notifUnread}" tabs and "{$notifMarkAll}". Clicking a notification opens the case it refers to.
- "{$prefsTitle}" opens from the profile menu or the link at the bottom of the notification dropdown. Each toggle controls one kind of email: {$prefEvents[0]}; {$prefEvents[1]}; {$prefEvents[2]}; {$prefEvents[3]}; {$prefEvents[4]}; {$prefEvents[5]}; {$prefEvents[6]}; {$prefEvents[7]}; {$prefEvents[8]}; {$prefEvents[9]}; {$prefEvents[10]}. A master switch ("{$masterLabel}") turns all email notifications off while preserving the individual choices.
TXT;

    /* --- Lab collaboration & case visibility (who can see what) --- */
    $labelsSeeNote = t('settings.users.practice_users.assigned_only');
    $help[] = <<<TXT
Labs, shared assignment labels, and who can see a case:
- Labs are not separate accounts in the case workflow - a lab is represented by a shared assignment label (created in "{$menu}" > "{$users}" > "{$labelsTitle}") or by a lab-flagged team member. Assigning a case to a lab label hands it to that lab on the board.
- A member with "{$labelsSeeNote}" enabled sees ONLY cases assigned to them (by their email) or to a label they are a recipient of - lab partners are typically set up this way so they see just their own work, never the whole practice.
- Everyone else sees all non-archived practice cases. Ask DentaTrak itself answers data questions only within the asking user's own visibility - a limited member never gets numbers or lists for cases they cannot see.
TXT;

    /* --- Multiple practices / account --- */
    $help[] = <<<TXT
Multiple practices and accounts:
- A user invited to more than one practice switches between them with the practice-name switcher in the header (next to the logo); every practice's cases, settings, users, and billing are completely separate.
- One person can belong to several practices with a different role in each. Invitations are per-practice and per-email.
TXT;

    $dataPrivacyNav = t('settings.navigation.data_privacy');
    $exportV2Enabled = function_exists('dataExportV2PracticeAllowed')
        && dataExportV2PracticeAllowed($practiceId);
    if ($exportV2Enabled) {
        $exportTitle = t('settings.data_privacy.export_v2.title');
        $exportDesc = t('settings.data_privacy.export_v2.description');
        $formatCsv = t('settings.data_privacy.export_v2.format_csv');
        $formatJson = t('settings.data_privacy.export_v2.format_json');
        $exportBtnV2 = t('settings.data_privacy.export_v2.button');
        $archiveTitle = t('settings.data_privacy.export_v2.archive_title');
        $archiveDesc = t('settings.data_privacy.export_v2.archive_description');
        $archiveBtn = t('settings.data_privacy.export_v2.archive_button');
        $historyTitle = t('settings.data_privacy.export_v2.history_title');
        $help[] = <<<TXT
Exporting practice data (Data Export V2 - enabled for this practice):
- Located in "{$menu}" > "{$dataPrivacyNav}". Only the practice owner or an unrestricted practice administrator can create exports; other members can view the page but not request exports.
- "{$exportTitle}": choose a format with the "{$formatCsv}" / "{$formatJson}" selector, then click "{$exportBtnV2}". The export runs in the background - the user is notified by email when it is ready.
- "{$archiveTitle}": "{$archiveBtn}" creates a ZIP "{$archiveTitle}" containing the complete practice data set: cases in BOTH CSV and JSON formats, comments, activity history, assignments, lab data, remakes, labels, scanner records, access/audit logs, integrations, members, practice settings, user preferences, and the actual case attachments and scanner files (each with size and checksum verification). The CSV/JSON selector above does NOT affect the archive - it always contains both formats.
- "{$historyTitle}": lists every export with its type, creation date, status (Queued, Processing, Ready, Failed, Expired), file size, and expiration date in the viewer's local time. Download appears only on Ready exports; clicking it issues a short-lived secure download link. Failed exports show an error reason; there is no automatic download.
- Completed exports are available for 7 days, then they show "Expired" and can no longer be downloaded. Export expiry only affects the exported file copy - it never deletes or changes the practice's live data, and the export request history is retained for audit.
- This is a point-in-time snapshot for reporting, backup, or moving data - it is not a live sync.
TXT;
    } else {
        $exportBtn = t('settings.data_privacy.export.button');
        $help[] = <<<TXT
Exporting practice data:
- "{$menu}" > "{$dataPrivacyNav}": "{$exportBtn}" requests a full practice data export delivered as a download link by email (links expire after 7 days). This is the standard export for this practice.
- Only practice owners and administrators can request exports. Export expiry only affects the download link - it never deletes the practice's live data.
TXT;
    }

    $practiceNav = t('settings.navigation.practice');
    $help[] = <<<TXT
Account, security and data:
- "{$menu}" > "{$security}": change password (password accounts), enable two-factor authentication, and - for admins - require 2FA practice-wide.
- "{$menu}" > "{$practiceNav}": practice display name and logo.
TXT;

    /* --- Password & sign-in --- */
    $forgotLabel = t('auth.login.forgot_password');
    $help[] = <<<TXT
Password and sign-in:
- Forgotten password: use the "{$forgotLabel}" link on the sign-in page to receive a reset email; it is not changed inside the app.
- Signed-in password accounts change their password under "{$menu}" > "{$security}". Accounts that sign in with Google manage the password on the Google account instead.
TXT;

    /* --- Theme / appearance --- */
    $themeLabel = t('settings.display.theme.label');
    $themeSys = t('settings.display.theme.system');
    $themeLight = t('settings.display.theme.light');
    $themeDark = t('settings.display.theme.dark');
    $help[] = <<<TXT
Appearance (theme):
- "{$menu}" > "{$display}" > "{$themeLabel}": choose "{$themeSys}" (follow the device), "{$themeLight}", or "{$themeDark}". This is a PERSONAL account-scoped preference - every user sets their own; it is saved with "{$saveSettings}" like everything else in the dialog.
TXT;

    $takeTour = t('navigation.take_tour');
    $userGuide = t('navigation.user_guide');
    $help[] = <<<TXT
Language and tour:
The language selector in the header changes the interface language instantly ({$langList}). The profile menu also offers "{$takeTour}" and "{$userGuide}".
TXT;

    /* --- Data ownership, retention, deletion --- */
    $privacyEmail = 'privacy@dentatrak.com';
    $hipaaRetention = t('marketing.hipaa.retention_body');
    $hipaaBaa = t('marketing.hipaa.baa_body');
    $help[] = <<<TXT
Data ownership, export, retention and deletion (verified policy - distinguish these categories; do not conflate them):
- Who owns the data: the practice owns its case and patient information (PHI). DentaTrak processes it to provide the service; the practice controls who inside the practice can see it.
- Practice case/patient data retention: kept while the subscription/account is active. There is no automatic deletion of active practice data or archived cases - archived cases stay until a user permanently deletes them from the Archived Cases screen, and permanent deletion cannot be undone. After cancellation or deactivation, retention is governed by the executed agreements: the published security page states practice data is retained for seven years following practice deactivation, while the Terms allow the practice to request an export within 30 days of termination. These public documents describe different windows - for the exact terms that apply to a specific account, direct the user to {$privacyEmail} or {$securityEmail} rather than guessing.
- Account information (non-PHI): the Privacy Policy commits to removing account data within 30 days of a verified deletion request, except where retention is required or permitted for legal, security, or technical reasons; complete erasure from all backups or logs may not always be technically possible. Deletion requests go to {$privacyEmail}.
- Export files: a requested export (CSV/JSON or archive) is a point-in-time copy kept available for download for 7 days, then it expires. Export expiry affects only the exported file copy - it never deletes or changes the practice's live data.
- Backups: DentaTrak uses managed platform backups and point-in-time recovery; deleting data from the live service does not guarantee immediate removal from backup copies, which age out on the provider's backup schedule (no published window). See the Backups and recovery section below.
- Ask DentaTrak telemetry: usage records (fixed-category metadata only - never question text or case content) are retained for 180 days and then deleted by a scheduled cleanup job.
- Getting your data out: use the export options under "{$menu}" > "{$dataPrivacyNav}" described above. Export before leaving - an export is a point-in-time copy, not a live connection.
TXT;

    /* --- Backups & recovery --- */
    $hipaaBackups = t('marketing.hipaa.backups_body');
    $help[] = <<<TXT
Backups and recovery:
- {$hipaaBackups} These are platform-level managed backups - the practice does not configure or schedule them.
- Do not promise specifics: no published backup frequency, retention window, or recovery-time guarantee exists, so say "managed backups and point-in-time recovery are used" and offer {$securityEmail} for operational details.
- Recovery after accidental deletion: deleted cases are not recoverable through the app once permanently deleted; contact {$supportEmail} promptly for help - do not promise a restore.
- Google Drive backup (when enabled in the deployment and turned on in Display settings) is an OPTIONAL practice-managed copy of cases to the practice's own Google Drive - it is separate from DentaTrak's platform backups and only covers cases created after it is enabled.
- Business continuity: DentaTrak runs on Google Cloud managed infrastructure; there is no published uptime guarantee or disaster-recovery commitment to quote - direct questions about continuity commitments to {$securityEmail}.
TXT;

    /* --- Security, HIPAA, compliance --- */
    $hipaaEncryption = t('marketing.hipaa.encryption_app_body');
    $hipaaAudit = t('marketing.hipaa.audit_body');
    $hipaaAssurance = t('marketing.hipaa.assurance_body');
    $hipaaShared = t('marketing.hipaa.shared_responsibility_body');
    $help[] = <<<TXT
Security, HIPAA and compliance (published position - do not overstate):
- {$hipaaShared}
- {$hipaaEncryption} In addition, traffic uses HTTPS/TLS, passwords are bcrypt-hashed, and case attachments live in private cloud storage served only through short-lived signed URLs.
- {$hipaaAudit} Practice admins can review the PHI access report under "{$menu}" > "{$dataPrivacyNav}".
- {$hipaaBaa}
- {$hipaaAssurance} Never claim SOC 2, ISO 27001, or any certification DentaTrak does not hold, and never say DentaTrak "is HIPAA certified" - the accurate phrasing is "designed and operated to support HIPAA-compliant use" with a BAA for practices handling PHI.
- Can DentaTrak employees see patient information? Access is limited to what is needed to operate and support the service and is protected by the same access controls and audit logging; the BAA and security policies govern any such access. For specifics about staff-access commitments, refer to {$securityEmail} and the executed BAA.
- Suspected security incidents or breaches: practices should report concerns to {$securityEmail} (without including patient information). Do not describe notification timelines or procedures beyond what is published - refer specifics to {$securityEmail}.
- Does Ask DentaTrak send patient data to an AI provider? It depends on the question type. Product-help questions send only the question text and bounded conversation context to the configured AI provider (Google Gemini or OpenAI). When live case-data answers are enabled for the deployment, the authorized case records fetched for the answer - which can include patient names and case details the user is already permitted to see - are ALSO sent to that provider to compose the reply. Ask DentaTrak never stores conversations server-side, and its telemetry stores only fixed-category metadata (question category, intent, tool names used, outcome, locale, latency) - never question text, answers, patient names, or case content. If asked whether case-data transmission is currently enabled, say it depends on the deployment's privacy configuration and refer specifics to {$securityEmail} - do not claim it is or is not enabled.
TXT;

    /* --- Ask DentaTrak self-description --- */
    $help[] = <<<TXT
About Ask DentaTrak itself:
- It is a read-only assistant: it answers product questions and, when live case-data answers are enabled for the deployment, questions about cases the asking user is authorized to see. It cannot create, edit, delete, or change anything - for actions, it explains the steps instead.
- It is available when the assistant feature is enabled for the deployment; if it is unavailable the panel does not appear.
- Conversation history is not stored on DentaTrak servers; only the bounded transcript the client sends back for follow-up context is used, and it is truncated and stripped of markup.
- For anything it cannot verify, it should say so rather than guess - and users can always reach {$supportEmail}.
TXT;

    /* --- Supported routes the assistant may reference in answers. These
       are the only in-app deep links; do not invent others. --- */
    $help[] = <<<TXT
Linkable screens (only these deep links exist):
- A specific case: main.php?case=<case_id> (opens the case view; access is still enforced server-side).
- Insights: #insights, #insights/practice, #insights/labs.
- Billing modal: ?billing=1.
TXT;

    return implode("\n\n", $help);
}

/**
 * Open Dental integration knowledge for the planner prompt.
 *
 * Built from the same t() keys the Settings > Integrations card renders
 * (setup.*, toolbar.*, outbound.*, import.*, meta.*, subscription.*,
 * messages.*) plus od_send.* for the case action, so the instructions can
 * never drift from what the UI actually says. Only the behavioral facts
 * that are NOT user-facing strings (approval ordering, overwrite policy,
 * version minimum, scope limits) are stated inline - they mirror the
 * enforced code paths in api/integrations.php, IntegrationOutbound and
 * OpenDentalAdapter.
 *
 * Only called when SHOW_PMS_INTEGRATIONS is enabled.
 */
function buildAskDentatrakOpenDentalHelp(string $menu, string $integrations, string $casesTab, string $caseActions): string {
    global $appConfig;
    $i = function (string $k) { return t('settings.integrations.' . $k); };
    $provider = $i('providers.open_dental.name');
    $planNote = t('api.integrations.plan_required');

    $out = [];
    $out[] = <<<TXT
{$provider} integration (all under "{$menu}" > "{$integrations}"):
What it is: {$i('providers.open_dental.description')} Access {$planNote} - practices on the Control or Scale plan can connect, and eligible trials also qualify; the card shows a lock notice when the practice is not entitled. An Operate subscriber CANNOT use the integration while on Operate - tell them an upgrade to Control is required.
TXT;

    /* --- Connect / setup flow, from the rendered step copy --- */
    $out[] = <<<TXT
Connect a {$provider} practice (practice administrator):
1. "{$menu}" > "{$integrations}" > {$provider} card > "{$i('connect')}" - "{$i('setup.step1_title')}": {$i('setup.step1_desc')} {$i('setup.key_once_note')}
2. "{$i('setup.step2_title')}": {$i('setup.step2_a')} {$i('setup.step2_b')} {$i('setup.step2_c')}
3. "{$i('setup.step3_title')}": {$i('setup.step3_desc')} {$i('setup.step3_local')} {$i('setup.step3_cloud')}
4. "{$i('setup.step4_title')}": {$i('setup.step4_desc')}
A connection key may be regenerated later ("{$i('setup.regenerate_key')}"), which replaces the key in Open Dental too.
TXT;

    /* --- Inbound sync (Open Dental -> DentaTrak) --- */
    $out[] = <<<TXT
Inbound sync ({$provider} -> DentaTrak):
- Once connected, "{$i('subscription.enable')}" turns on automatic lab case updates: new Open Dental lab cases are imported and Open Dental-managed fields (patient, provider, appointment, due date, instructions) stay in sync. DentaTrak-only details - comments, attachments, custom workflow columns, assignees, carrier/tracking, notes made in DentaTrak - are never touched by inbound sync.
- "{$i('import.button')}" backfills existing lab cases for a chosen look-back window ({$i('import.scope_30')} / {$i('import.scope_90')} / {$i('import.scope_180')} / {$i('import.scope_365')}). {$i('import.confirm_message')}
- Where Open Dental supports it, DentaTrak also watches for lab cases deleted in Open Dental - via upstream deletion events and via the record going missing during synchronization. A case deleted in Open Dental is NEVER deleted in DentaTrak: the DentaTrak case and its history, comments and attachments are preserved - the sync mapping is retained but flagged as source-deleted, so no further Open Dental changes flow into that case. If the Open Dental record is restored or syncs again, the flag clears and the link resumes automatically.
- A source-deleted case shows a small unlink icon beside the patient name on its card - hovering, focusing or tapping it explains "Deleted in Open Dental. The DentaTrak case has been retained." - and the case details carry a notice that the record is retained but no longer synced. The case stays fully usable in DentaTrak; only upstream updates stop.
- Sync status (last event, last import, imported count, issues) is shown on the integration card.
TXT;

    /* --- Toolbar button + patient launch --- */
    $launchUrl = rtrim($appConfig['baseUrl'] ?? '', '/') . '/od-launch.php?pat=[PatNum]';
    $out[] = <<<TXT
{$provider} toolbar button (open a patient's cases from Open Dental):
{$i('toolbar.intro')}
1. {$i('toolbar.step1')}
2. {$i('toolbar.step_enabled')}
3. {$i('toolbar.step2_intro')} {$i('toolbar.field_description')}: DentaTrak; {$i('toolbar.field_path')}: {$launchUrl}; {$i('toolbar.field_args')}: {$i('toolbar.field_args_blank')}; {$i('toolbar.field_button')}: DentaTrak.
4. {$i('toolbar.step3')}
5. {$i('toolbar.step4')}
6. {$i('toolbar.step5')}
{$i('toolbar.how_it_works')} The patient number is only a lookup hint - the user still signs in normally and only sees cases they are authorized for. Troubleshooting: {$i('toolbar.trouble_1')} {$i('toolbar.trouble_2')} {$i('toolbar.trouble_3')}
TXT;

    /* --- Two-way sync (DentaTrak -> Open Dental writes) --- */
    $sendMenuItem = t('od_send.menu_item');
    $out[] = <<<TXT
Two-way sync (DentaTrak -> {$provider}; practice administrator opt-in):
- {$i('outbound.description')}
- Requirements to enable: an active connection with inbound updates on, an office timezone ("{$i('outbound.timezone_label')}"), and the "All Others" API permission on the connection key in Open Dental (Setup > Advanced Setup > API). DentaTrak verifies the connection and that permission when "{$i('outbound.enable')}" is clicked and refuses with guidance if the permission is missing ("{$i('outbound.missing_permission_help')}"). Lab case writes require Open Dental 24.4.19 or later.
- Approved write mappings: {$i('outbound.map_sent')} {$i('outbound.map_received')} {$i('outbound.map_note')} Delivered is intentionally never written back.
- {$i('outbound.create_note')} Open Dental LabCases are created through the "{$caseActions}" menu action "{$sendMenuItem}" - the sender confirms the matching Open Dental patient, provider, and laboratory; DentaTrak never auto-creates or auto-duplicates records.
- Overwrite and conflict policy: existing Open Dental dates are never overwritten; when Open Dental already holds a different value the update is parked as a conflict for review instead of clobbering it. The card shows sync health ("{$i('outbound.health_synced')}", "{$i('outbound.health_pending')}", "{$i('outbound.health_failed')}", "{$i('outbound.health_conflicts')}", "{$i('outbound.health_last_sync')}") and "{$i('outbound.retry_failed')}" requeues failed updates.
- "{$i('outbound.disable')}" turns write-back off while inbound updates keep flowing; "{$i('outbound.disable_confirm_message')}"
- Outbound writes are lifecycle progress only: comments, attachments, tooth shade, material, carrier/tracking, assignee and custom workflow internals are never sent to Open Dental.
TXT;

    return implode("\n\n", $out);
}

/**
 * Practice-level scanner availability for the help corpus.
 *
 * Mirrors the rollout gates userCanAccessScanInbox() applies, minus the
 * per-member permission: SCANNER_INBOX flag + at least one provider
 * allowlist hit (or the simulated connector in dev) + Control-or-higher
 * effective plan. Per-provider detail is reported separately so the
 * corpus never describes a provider this practice cannot actually use.
 */
function askScannerPracticeAvailability(int $practiceId): array {
    $avail = ['any' => false, 'ds_core' => false, 'medit' => false];
    if (!isFeatureEnabled('SCANNER_INBOX')) {
        return $avail;
    }
    require_once __DIR__ . '/integrations/DsCoreConfig.php';
    require_once __DIR__ . '/integrations/MeditConfig.php';
    require_once __DIR__ . '/integrations/scanners/SimulatedScannerConnector.php';
    $avail['ds_core'] = DsCoreConfig::isPracticeAllowed($practiceId);
    $avail['medit'] = MeditConfig::isPracticeAllowed($practiceId);
    $sim = SimulatedScannerConnector::isAvailable();
    if (!$avail['ds_core'] && !$avail['medit'] && !$sim) {
        return $avail;
    }
    global $pdo;
    $email = (string)($_SESSION['user_email'] ?? '');
    if (!$pdo || !hasControlAccess($pdo, $practiceId, $email)) {
        return ['any' => false, 'ds_core' => false, 'medit' => false];
    }
    $avail['any'] = true;
    return $avail;
}

/**
 * Scanner-integration knowledge for the planner prompt.
 *
 * Independent of SHOW_PMS_INTEGRATIONS: scanner help is gated on the
 * SCANNER_INBOX rollout (flag + provider allowlists + plan), so a
 * practice without Open Dental can still get accurate scanner guidance
 * and a practice without scanner access is never told it has an inbox.
 */
function buildAskDentatrakScannerHelp(int $practiceId): string {
    $avail = askScannerPracticeAvailability($practiceId);
    $menu = t('settings.settings');
    $integrations = t('settings.navigation.integrations');
    $users = t('settings.navigation.users');
    $roleAdmin = t('settings.users.practice_users.admin');

    if (!$avail['any']) {
        global $appConfig;
        $supportEmail = $appConfig['support_email'] ?? 'support@dentatrak.com';
        return "Scanner integrations (DS Core / Primescan, Medit Link): DentaTrak supports digital-impression scanner integrations on Control and Scale plans, but they are enabled per-practice through a rollout allowlist and this practice is not currently enabled. If the practice believes it should have access, direct them to {$supportEmail} - do not describe inbox features as available.";
    }

    $statusReconnect = t('settings.integrations.status.reconnect_required');
    $statusConnected = t('settings.integrations.status.connected');
    $meditHint = t('settings.integrations.medit.reconnect_hint');
    $providers = [];
    if ($avail['ds_core']) {
        $providers[] = "DS Core (Primescan) is enabled for this practice: connect the practice's own DS Core account from \"{$menu}\" > \"{$integrations}\" (practice administrator only, OAuth).";
    }
    if ($avail['medit']) {
        $providers[] = "Medit Link is enabled for this practice: connect the practice's own Medit Link account from \"{$menu}\" > \"{$integrations}\" (practice administrator only, OAuth). Patient details are imported when the practice's Medit authorization includes patient access - scan import itself does not depend on it. New scans arrive by polling; updates to existing cases are picked up by manual refresh rather than guaranteed real-time delivery.";
    }
    if (!$providers) {
        $providers[] = "A scanner provider is enabled for this practice; connect it from \"{$menu}\" > \"{$integrations}\" (practice administrator only, OAuth).";
    }
    $providerText = implode("\n", $providers);

    return <<<TXT
Incoming Scans inbox (scanner integrations - enabled for this practice):
- Availability: scanner integrations (Incoming Scans inbox) are available on Control and Scale plans only - this is the ONE integration with a plan-tier gate (unlike the Open Dental/PMS integration, which every plan includes). A feature flag, a per-practice rollout allowlist, an effective Control-or-higher plan, and a per-member "Incoming Scans" permission all apply. This practice currently has scanner access.
{$providerText}
- Scan import works once the practice authorizes the connection; nothing imports before that explicit authorization.
- Connection status is shown on the scanner card in "{$menu}" > "{$integrations}": "{$statusConnected}" means healthy; "{$statusReconnect}" (Medit shows "{$meditHint}") means the authorization expired - a practice administrator clicks the same Connect button and re-approves access at the provider to restore it. Imported scans and cases already in DentaTrak are unaffected by an expired connection; only new imports pause until reconnection. If a member asks about reconnecting, only a practice administrator can do it.
- The inbox has four views: "Needs attention" (unlinked scans awaiting action, processing, failed imports, plus partially-linked scans that still have unlinked files), "Linked", "Dismissed", and "All". Search covers patient name and scan ID across the whole filtered set (not just the visible page); filters combine view + provider + scan-date range; results paginate 25/page with a match count; an empty filtered result is distinguished from an empty inbox.
- Per scan: compact row expands for technical scan ID, patient reference, instructions, and the file list. Ready STL/OBJ/PLY files have "View" (in-app 3D preview with rotate/zoom/reset; nothing is sent to an external viewer) and "Download"; preview works before any case exists and respects the same practice + membership access checks.
- Workflows: "Attach to case" or "Create case" from a scan (fields prefilled but editable, no auto-matching), "Dismiss"/"Restore", and "Retry" for failed imports. Linked scans show a readable case reference that opens the case through the normal permissions path; a deleted/inaccessible case degrades to "unavailable" without exposing details. Partially linked scans (linked but with new/unlinked files) stay in Needs attention.
- User access control: practice admins always have access. Other members need the "Incoming Scans" grant in "{$menu}" > "{$users}" (set by an admin with "{$roleAdmin}"); Lab and "Assigned Only" members can never hold it. Revoking takes effect on the next request - no logout needed. Files already attached to an authorized case remain reachable through normal case access.
- If a member cannot see Incoming Scans, an admin must grant it in "{$menu}" > "{$users}" - it is a per-member permission, not a plan upgrade.
TXT;
}
