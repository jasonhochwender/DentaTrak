<?php
/**
 * Regression -> remake prompt tests.
 *
 * Source-level assertions covering the remake-workflow improvement:
 *   - both status-update endpoints emit isRegression (single server-side
 *     source of truth: isBackwardStatusMovement in cases-cache.php)
 *   - drag/drop and Edit Case success paths open the classification prompt
 *     AFTER the move is saved (never before, never blocking)
 *   - the prompt only classifies: "Yes" opens the existing structured
 *     remake modal; "No"/dismiss records nothing
 *   - an existing open remake surfaces a notice instead of auto-creating
 *   - explicit Record Remake action still exists in the shared actions
 *     menu AND in the case-modal Remake History header for active
 *     (non-archived) cases
 *   - archived cases stay excluded (UI + server)
 *   - accessibility: alertdialog semantics, labelled buttons, Escape
 *
 * Run: php tests/regression-remake-prompt-test.php
 */

if (PHP_SAPI !== 'cli') {
    exit;
}

$pass = 0;
$fail = 0;

function assertTrue($condition, $message) {
    global $pass, $fail;
    if ($condition) { $pass++; echo "PASS: {$message}\n"; }
    else { $fail++; echo "FAIL: {$message}\n"; }
}

$main      = file_get_contents(__DIR__ . '/../main.php');
$appJs     = file_get_contents(__DIR__ . '/../js/app.js');
$remakesJs = file_get_contents(__DIR__ . '/../js/case-remakes.js');
$menuJs    = file_get_contents(__DIR__ . '/../js/case-actions-menu.js');
$css       = file_get_contents(__DIR__ . '/../css/case-remakes.css');
$statusApi = file_get_contents(__DIR__ . '/../api/update-case-status.php');
$updateApi = file_get_contents(__DIR__ . '/../api/update-case.php');
$cacheApi  = file_get_contents(__DIR__ . '/../api/cases-cache.php');
$remakeApi = file_get_contents(__DIR__ . '/../api/case-remakes.php');
$locale    = json_decode(file_get_contents(__DIR__ . '/../locales/en-US.json'), true);
assertTrue(is_array($locale), 'en-US.json parses');

$remakeKeys = $locale['remakes'] ?? [];

// ── Server emits isRegression; detection stays centralized ────────────
assertTrue(strpos($statusApi, "'isRegression' => \$isRegression") !== false,
    'update-case-status.php emits isRegression in the JSON response');
assertTrue(strpos($updateApi, "\$result['isRegression'] = true") !== false,
    'update-case.php emits isRegression in the JSON response');
assertTrue(substr_count($cacheApi, 'function isBackwardStatusMovement') === 1,
    'isBackwardStatusMovement remains the single shared detector');
assertTrue(strpos($remakeApi, 'never inferred') !== false
    && strpos($remakeApi, 'isBackwardStatusMovement') === false,
    'case-remakes.php never infers remakes from status movement');

// ── Drag/drop path prompts after a saved backward move ────────────────
assertTrue(strpos($appJs, "data.isRegression === true && typeof window.promptRemakeForRegression === 'function'") !== false,
    'updateCardStatus checks data.isRegression before prompting');
$regCall = strpos($appJs, 'data.isRegression === true');
$successBlock = strpos($appJs, 'if (data.success) {');
$failBranch = strpos($appJs, "throw new Error(data.message || 'Update failed')");
assertTrue($regCall !== false && $successBlock !== false && $regCall > $successBlock && $regCall < $failBranch,
    'drag/drop prompt fires inside the success branch (move already saved)');

// ── Edit Case path prompts after a saved backward move ────────────────
assertTrue(strpos($appJs, 'data.isRegression === true) ? form.dataset.caseId : null') !== false,
    'handleCaseSubmissionSuccess captures caseId when isRegression');
$editCapture = strpos($appJs, 'var regressionCaseId');
$editFire = strrpos($appJs, 'window.promptRemakeForRegression(regressionCaseId)');
$resetCall = strrpos($appJs, 'resetFormAndClose(form, submitBtn, isUpdate);');
assertTrue($editCapture !== false && $editFire !== false && $resetCall !== false
    && $editFire > $resetCall,
    'Edit Case prompt fires after resetFormAndClose (post-save, post-close)');

// ── Prompt is a classifier only - it creates nothing itself ───────────
assertTrue(strpos($remakesJs, 'window.promptRemakeForRegression = function') !== false,
    'promptRemakeForRegression is exposed for status paths');
$promptBlock = substr($remakesJs, strpos($remakesJs, 'window.promptRemakeForRegression = function'));
assertTrue(strpos($promptBlock, "'record'") === false && strpos($promptBlock, 'method: \'POST\'') === false
    && strpos($promptBlock, 'method: "POST"') === false,
    'prompt itself never POSTs - no remake is created by prompting');
assertTrue(strpos($promptBlock, 'case-remakes.php?caseId=') !== false,
    'prompt GETs remake history to detect an existing open remake');
assertTrue(strpos($promptBlock, 'r.completed_at') !== false,
    'open-remake detection checks completed_at');
assertTrue(strpos($remakesJs, "typeof window.openCaseRemakesModal === 'function'") !== false,
    '"Yes" transitions into the existing structured remake modal');
assertTrue(substr_count($remakesJs, 'closePrompt()') >= 3,
    'No/dismiss/backdrop all route through closePrompt');

// ── Prompt modal markup (main.php) ────────────────────────────────────
assertTrue(strpos($main, 'id="regressionRemakePrompt"') !== false
    && strpos($main, 'role="alertdialog"') !== false,
    'prompt modal exists with alertdialog semantics');
assertTrue(strpos($main, 'id="regressionRemakeYes"') !== false
    && strpos($main, 'id="regressionRemakeNo"') !== false,
    'prompt has explicit Yes/No buttons');
assertTrue(strpos($main, 'id="regressionRemakePromptOpen"') !== false
    && strpos($main, 'hidden') !== false,
    'open-remake notice exists and starts hidden');
assertTrue(strpos($main, "t('remakes.regression_prompt_title')") !== false
    && strpos($main, "t('remakes.regression_prompt_yes')") !== false
    && strpos($main, "t('remakes.regression_prompt_no')") !== false,
    'prompt copy is localized');

// ── i18n keys ─────────────────────────────────────────────────────────
foreach (['regression_prompt_title', 'regression_prompt_body', 'regression_prompt_open',
          'regression_prompt_yes', 'regression_prompt_no'] as $k) {
    assertTrue(isset($remakeKeys[$k]) && $remakeKeys[$k] !== '',
        "i18n key remakes.$k exists");
}
assertTrue(strpos($remakeKeys['regression_prompt_body'], 'moved backward') !== false
    && strpos($remakeKeys['regression_prompt_body'], 'Lab Insights') !== false,
    'prompt body explains the backward move and Lab Insights context');
assertTrue(strpos($remakeKeys['regression_prompt_open'], 'already has an open remake') !== false,
    'open-remake notice copy exists');

// ── Explicit Record Remake stays discoverable ─────────────────────────
assertTrue(strpos($menuJs, 'data-action="remake"') !== false,
    'shared actions menu still renders Record Remake');
assertTrue(strpos($main, 'id="recordRemakeBtn"') !== false,
    'case modal has an explicit Record Remake button');
assertTrue(strpos($main, 'id="caseRemakeHistory"') !== false
    && strpos($main, 'recordRemakeBtn') !== false
    && strpos($main, 'id="caseRemakeHistory"') < strpos($main, 'recordRemakeBtn')
    && strpos($main, 'recordRemakeBtn') < strpos($main, 'id="caseRemakeHistoryList"')
    && strpos($main, 'recordRemakeBtn') < strpos($main, 'createCaseSubmit'),
    'Record Remake lives in the Remake History header, not meta row or footer');
assertTrue(strpos($main, "t('remakes.record_remake')") !== false,
    'Record Remake button label is localized');
assertTrue(strpos($appJs, 'recordRemakeBtn.hidden = !(caseData && (caseData.id || caseData.case_id) && !caseData.archived)') !== false,
    'Record Remake shows only for saved non-archived cases');
assertTrue(strpos($appJs, "newCaseRemakeBtn.hidden = true") !== false,
    'Record Remake is hidden when the modal resets to new-case state');
assertTrue(strpos($remakesJs, "modalRemakeBtn.addEventListener('click'") !== false
    && strpos($remakesJs, 'openModal(caseId)') !== false,
    'Record Remake opens the same structured remake modal');

// ── Archived cases stay excluded ──────────────────────────────────────
assertTrue(strpos($menuJs, 'cardData.archived') !== false,
    'actions menu hides Record Remake for archived cases');
assertTrue(strpos($remakeApi, 'api.remakes.case_archived') !== false,
    'server rejects remake creation on archived cases');

// ── Accessibility ─────────────────────────────────────────────────────
assertTrue(strpos($remakesJs, "e.key === 'Escape'") !== false
    && strpos($remakesJs, 'true);') !== false,
    'prompt has a capture-phase Escape handler');
assertTrue(strpos($remakesJs, 'yesBtn.focus()') !== false,
    'prompt moves focus to an actionable button on open');
assertTrue(strpos($remakesJs, 'previousFocus.focus()') !== false,
    'prompt restores focus on close');
assertTrue(strpos($remakesJs, 'e.target === prompt') !== false,
    'prompt supports backdrop dismissal');

// ── CSS ───────────────────────────────────────────────────────────────
assertTrue(strpos($css, '.regression-prompt-modal') !== false
    && strpos($css, 'max-width: 420px') !== false,
    'prompt modal is sized as a small focused dialog');
assertTrue(strpos($css, '.regression-prompt-open') !== false,
    'open-remake notice is styled');
assertTrue(strpos($css, '.btn-remake-action') !== false,
    'Record Remake button is styled');
assertTrue(strpos($css, 'max-width: 480px') !== false,
    'mobile breakpoint exists for prompt/meta-row stacking');

// ── Close-on-success for Record Remake ────────────────────────────────
$submitBlock = substr($remakesJs, strpos($remakesJs, 'function submitRemake'));
assertTrue(strpos($submitBlock, 'closeModal();') !== false
    && strpos($submitBlock, 'refreshActivityTimeline(recordedCaseId)') !== false
    && strpos($submitBlock, 'refreshCaseRemakeHistory(recordedCaseId, true)') !== false,
    'successful record closes modal and refreshes timeline + history strip');
assertTrue(strpos($submitBlock, 'showToast') !== false,
    'successful record shows a confirmation toast');
$successPos = strpos($submitBlock, 'data && data.success');
$closePos = strpos($submitBlock, 'closeModal();');
$errPos = strpos($submitBlock, "showError((data && data.message)");
assertTrue($closePos > $successPos && $closePos < $errPos,
    'modal only closes inside the success branch (errors keep it open)');
$catchBlock = substr($submitBlock, strpos($submitBlock, '.catch(function ()'),
    strpos($submitBlock, 'submitting = false;') - strpos($submitBlock, '.catch(function ()'));
assertTrue(strpos($catchBlock, 'closeModal') === false,
    'network-error catch never closes the modal');

// ── Remake History strip in the case modal ────────────────────────────
assertTrue(strpos($main, 'id="caseRemakeHistory"') !== false
    && strpos($main, 'remake-history-strip') !== false
    && strpos($main, 'display: none') !== false,
    'case modal has a hidden-by-default remake history strip');
assertTrue(strpos($main, 'id="caseRemakeHistoryToggle"') !== false
    && strpos($main, 'aria-expanded') !== false
    && strpos($main, 'aria-controls="caseRemakeHistoryList"') !== false
    && strpos($main, 'id="caseRemakeHistoryList"') !== false,
    'strip is collapsible with an accessible toggle');
assertTrue(strpos($remakesJs, "toggle.setAttribute('aria-expanded', 'false')") !== false
    && strpos($remakesJs, 'list.hidden = true') !== false,
    'strip defaults to collapsed on every load');
assertTrue(strpos($remakesJs, 'remake-history-empty') !== false
    && strpos($remakesJs, 'toggle.disabled = !hasRemakes') !== false,
    'empty strip is a compact non-expandable action row');
assertTrue(strpos($remakesJs, 'window.loadCaseRemakeHistory = function') !== false,
    'loadCaseRemakeHistory is exposed for the case modal');
assertTrue(strpos($remakesJs, 'remakeItemHtml(r, !archived') !== false,
    'strip suppresses Mark complete on archived cases');
assertTrue(strpos($remakesJs, "t('remakes.in_progress')") !== false,
    'open remakes render as In progress in the strip');
assertTrue(strpos($remakesJs, 'strip.dataset.caseId !== caseId') !== false,
    'async strip render is guarded against case switches');
assertTrue(strpos($remakesJs, 'renderCaseRemakeHistoryError') !== false
    && strpos($remakesJs, 'history_load_error') !== false,
    'history fetch failure renders a localized error without blocking');
assertTrue(strpos($remakesJs, 'caseRemakesCache[caseId]') !== false
    && substr_count($remakesJs, 'delete caseRemakesCache[') >= 2,
    'remake data is cached per case and invalidated on mutations');
assertTrue(substr_count($appJs, 'window.loadCaseRemakeHistory(') >= 3,
    'app.js loads the strip from edit, view, and new-case-reset paths');
assertTrue(substr_count($appJs, 'dataset.caseArchived') >= 2,
    'app.js passes archived state for history display rules');

// ── History shows structured remakes only, not regressions ────────────
$stripStart = strpos($remakesJs, 'window.loadCaseRemakeHistory');
$stripEnd = strpos($remakesJs, 'window.openCaseRemakesModal = openModal');
$stripBlock = substr($remakesJs, $stripStart, $stripEnd - $stripStart);
assertTrue(strpos($stripBlock, 'case_regression') === false
    && strpos($stripBlock, 'revisionCount') === false
    && strpos($stripBlock, 'revision_count') === false,
    'history strip never reads regression/revision data');

// ── Shared completion request (no duplicated logic) ───────────────────
assertTrue(strpos($remakesJs, 'function requestCompleteRemake') !== false
    && substr_count($remakesJs, 'requestCompleteRemake(') >= 3,
    'complete action is a shared request used by modal list and strip');

// ── i18n + CSS for history ────────────────────────────────────────────
foreach (['in_progress', 'history_load_error'] as $k) {
    assertTrue(isset($remakeKeys[$k]) && $remakeKeys[$k] !== '',
        "i18n key remakes.$k exists");
}
assertTrue(strpos($css, '.remake-history-strip-header') !== false
    && strpos($css, '.remake-history-strip-list') !== false,
    'history strip is styled');
assertTrue(strpos($css, 'aria-expanded="false"') !== false,
    'collapsed strip caret state is styled');
assertTrue(strpos($css, '.remake-history-strip-list[hidden]') !== false,
    'collapsed list is hidden despite display:flex (explicit [hidden] rule)');

// ── Modal section ordering (Edit Case hierarchy) ──────────────────────
$posWorkflow = strpos($main, 'id="workflowSection"');
$posCore     = strpos($main, 'id="patientFirstName"');
$posClinical = strpos($main, 'id="clinicalDetailsSection"');
$posStrip    = strpos($main, 'id="caseRemakeHistory"');
$posDates    = strpos($main, 'date-status-row');
assertTrue($posWorkflow !== false && $posWorkflow < $posCore,
    'Workflow section renders above the core case-information grid');
assertTrue($posCore < $posClinical,
    'Clinical Details immediately follows the core case fields');
assertTrue($posStrip > $posClinical && $posStrip < $posDates,
    'remake strip sits between Clinical Details and the dates row');
assertTrue(strpos($appJs, "dateRow.insertBefore(assignedWrap") === false,
    'Assigned To stays in the Workflow grid for Create Case (no relocation)');
assertTrue(strpos($main, 'id="workflowSection"') < strpos($main, 'id="assignedToFieldWrap"')
    && strpos($main, 'id="assignedToFieldWrap"') < strpos($main, 'id="reviewStatusContainer"'),
    'Assigned To lives inside the Workflow grid, ahead of Review Status');
// Status is deliberately editable in BOTH modes since the workflow-stage
// feature: create-mode preselects the practice's first active stage and
// create-case.php validates the submission server-side via
// isValidWorkflowStatusForPractice. The security invariant lives server-side.
assertTrue(strpos($appJs, 'status.disabled = false') !== false,
    'Status select is enabled (editable in both create and edit modes)');
$createCaseApi = file_get_contents(__DIR__ . '/../api/create-case.php');
assertTrue(strpos($createCaseApi, 'isValidWorkflowStatusForPractice') !== false,
    'create-case.php validates submitted status against practice workflow stages');
assertTrue(strpos($main, 'workflow-title') === false,
    'Workflow section renders without a visible section title');

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
