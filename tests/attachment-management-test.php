<?php
/**
 * Attachment-management V1 source-level + behavior test.
 *
 * Extracts applyAttachmentReassignments() from api/update-case.php and runs
 * it against fixture records (the real function, not a copy), then asserts
 * the wiring: POST parsing, both save paths applying it, activity logging,
 * the JS resolver/collector/payload, i18n keys, and CSS hooks.
 *
 * Run: php tests/attachment-management-test.php
 */

$root = dirname(__DIR__);
$passed = 0;
$failed = 0;

function check($label, $cond) {
    global $passed, $failed;
    if ($cond) { $passed++; echo "  PASS  $label\n"; }
    else { $failed++; echo "  FAIL  $label\n"; }
}

echo "== applyAttachmentReassignments behavior ==\n";

$src = file_get_contents("$root/api/update-case.php");
check('update-case.php readable', is_string($src) && strlen($src) > 0);

// Extract the real function definition and evaluate it.
if (preg_match('/function applyAttachmentReassignments\(.*?\n    \}\r?\n/s', $src, $m)) {
    eval($m[0]);
    check('function extracted', function_exists('applyAttachmentReassignments'));
} else {
    check('function extracted', false);
}

if (function_exists('applyAttachmentReassignments')) {
    $mkAtt = function ($id, $type, $path) {
        return [
            'id' => $id,
            'type' => $type,
            'fileName' => 'photo.jpg',
            'name' => 'photo.jpg',
            'storagePath' => $path,
            'storageType' => 'gcs',
            'size' => 1234,
        ];
    };

    // 1. Reassign by attachmentId: type -> ucfirst(newType), storagePath intact
    $atts = [$mkAtt('a1', 'Photos', 'cases/1/C1/photos/aa-photo.jpg')];
    $n = applyAttachmentReassignments($atts, [['attachmentId' => 'a1', 'type' => 'intraoralScans']]);
    check('id match applied', $n === 1);
    check('type updated ucfirst', $atts[0]['type'] === 'IntraoralScans');
    check('storagePath untouched', $atts[0]['storagePath'] === 'cases/1/C1/photos/aa-photo.jpg');
    check('fileName untouched', $atts[0]['fileName'] === 'photo.jpg');

    // 2. Reassign by storagePath fallback (no id)
    $atts = [$mkAtt('', 'Photos', 'cases/1/C1/photos/bb-scan.stl')];
    $n = applyAttachmentReassignments($atts, [['storagePath' => 'cases/1/C1/photos/bb-scan.stl', 'type' => 'completedDesigns']]);
    check('storagePath match applied', $n === 1 && $atts[0]['type'] === 'CompletedDesigns');

    // 3. Invalid type rejected
    $atts = [$mkAtt('a1', 'Photos', 'cases/1/C1/photos/aa.jpg')];
    $n = applyAttachmentReassignments($atts, [['attachmentId' => 'a1', 'type' => 'bogus']]);
    check('invalid type rejected', $n === 0 && $atts[0]['type'] === 'Photos');

    // 4. Type validated case-sensitively against canonical keys
    $n = applyAttachmentReassignments($atts, [['attachmentId' => 'a1', 'type' => 'PHOTOS']]);
    check('non-canonical case rejected', $n === 0 && $atts[0]['type'] === 'Photos');

    // 5. Missing both keys skipped
    $n = applyAttachmentReassignments($atts, [['type' => 'photos']]);
    check('missing match keys skipped', $n === 0 && $atts[0]['type'] === 'Photos');

    // 6. Unmatched id skipped (cannot touch another case's record - the
    //    function only ever scans the attachments array it is given)
    $n = applyAttachmentReassignments($atts, [['attachmentId' => 'other-case-id', 'type' => 'photos']]);
    check('foreign id unmatched', $n === 0);

    // 7. Non-array entries and non-array payload tolerated
    $n = applyAttachmentReassignments($atts, ['junk', 42, null]);
    check('junk entries tolerated', $n === 0);
    $n = applyAttachmentReassignments($atts, 'not-an-array');
    check('non-array payload tolerated', $n === 0);

    // 8. Multiple reassignments each apply once to the right record
    $atts = [
        $mkAtt('a1', 'Photos', 'cases/1/C1/photos/aa.jpg'),
        $mkAtt('a2', 'Photos', 'cases/1/C1/photos/bb.jpg'),
        $mkAtt('a3', 'FacialScans', 'cases/1/C1/facialScans/cc.jpg'),
    ];
    $n = applyAttachmentReassignments($atts, [
        ['attachmentId' => 'a1', 'type' => 'photogrammetry'],
        ['attachmentId' => 'a3', 'type' => 'facialScans'],
    ]);
    check('multiple applied', $n === 2);
    check('a1 -> Photogrammetry', $atts[0]['type'] === 'Photogrammetry');
    check('a2 unchanged', $atts[1]['type'] === 'Photos');
    check('a3 -> FacialScans (same-value write ok)', $atts[2]['type'] === 'FacialScans');
}

echo "\n== resolveAttachmentDisplayName (PHP) ==\n";

require_once "$root/api/attachment-display.php";
check('php helper loaded', function_exists('resolveAttachmentDisplayName'));

if (function_exists('resolveAttachmentDisplayName')) {
    $eq = function ($label, $actual, $expected) {
        check($label, $actual === $expected);
    };
    $eq('plain filename', resolveAttachmentDisplayName(['fileName' => 'photo.jpg']), 'photo.jpg');
    $eq('name fallback', resolveAttachmentDisplayName(['name' => 'legacy.stl']), 'legacy.stl');
    $eq('fileName wins', resolveAttachmentDisplayName(['fileName' => 'a.png', 'name' => 'b.png']), 'a.png');
    $eq('empty fileName -> name', resolveAttachmentDisplayName(['fileName' => '', 'name' => 'b.png']), 'b.png');
    $eq('missing -> null', resolveAttachmentDisplayName([]), null);
    $eq('blank -> null', resolveAttachmentDisplayName(['fileName' => '   ']), null);
    $eq('non-array -> null', resolveAttachmentDisplayName('x'), null);
    $eq('dashed name', resolveAttachmentDisplayName(['fileName' => 'my-scan-2024.stl']), 'my-scan-2024.stl');
    $eq('raw 4-seg path', resolveAttachmentDisplayName(['fileName' => 'cases/20/69a70732abcd/photos/a1b2c3d4e5f60718-photo.jpg']), 'photo.jpg');
    $eq('raw comment path', resolveAttachmentDisplayName(['fileName' => 'cases/20/69a70732abcd/comments/a1b2c3d4e5f60718-x.png']), 'x.png');
    $eq('raw pending path', resolveAttachmentDisplayName(['fileName' => 'cases/20/pending_5_1699000000/photos/a1b2c3d4e5f60718-raw.jpg']), 'raw.jpg');
    $eq('windows path', resolveAttachmentDisplayName(['fileName' => 'cases\\20\\69a70732abcd\\photos\\a1b2c3d4e5f60718-win.jpg']), 'win.jpg');
    $eq('flattened 2-seg', resolveAttachmentDisplayName(['fileName' => 'cases_20_a1b2c3d4e5f60718-IMG_1234.jpg']), 'IMG_1234.jpg');
    $eq('flattened 4-seg', resolveAttachmentDisplayName(['fileName' => 'cases_20_69a70732abcd_photos_a1b2c3d4e5f60718-scan.stl']), 'scan.stl');
    $eq('flattened pending', resolveAttachmentDisplayName(['fileName' => 'cases_20_pending_5_1699_photos_a1b2c3d4e5f60718-p.jpg']), 'p.jpg');
    $eq('flattened multi-dash', resolveAttachmentDisplayName(['fileName' => 'cases_20_a1b2c3d4e5f60718-my-scan-2024.stl']), 'my-scan-2024.stl');
    $eq('flattened no name -> null', resolveAttachmentDisplayName(['fileName' => 'cases_20_69a70732']), null);
    $eq('dir only -> null', resolveAttachmentDisplayName(['fileName' => 'cases/20/69a70732/photos/']), null);
    $eq('trailing dash -> null', resolveAttachmentDisplayName(['fileName' => 'cases_20_a1b2c3d4e5f60718-']), null);
}

echo "\n== endpoint wiring (shared helper) ==\n";
$zipH = file_get_contents("$root/api/case-zip-helpers.php");
check('zip helper requires display helper', strpos($zipH, "attachment-display.php") !== false);
check('zip uses resolver', strpos($zipH, 'resolveAttachmentDisplayName($att)') !== false);
check('zip nameless fallback', strpos($zipH, "t('attachments.unnamed_file')") !== false);
check('zip keeps fileName field', strpos($zipH, "'fileName' => \$fileName") !== false);

$print = file_get_contents("$root/api/print-case.php");
check('print requires helper', strpos($print, "attachment-display.php") !== false);
check('print resolver call sites', substr_count($print, 'resolveAttachmentDisplayName($attachment)') === 5);
check('print no raw fallback left', strpos($print, "\$attachment['fileName'] ?? \$attachment['name']") === false);

$export = file_get_contents("$root/api/data-export.php");
check('export requires helper', strpos($export, "attachment-display.php") !== false);
check('export resolver call', strpos($export, 'resolveAttachmentDisplayName($attachment)') !== false);
check('export no raw fallback left', strpos($export, "\$attachment['fileName'] ?? \$attachment['name']") === false);

echo "\n== update-case.php wiring ==\n";
check('POST field parsed', strpos($src, "\$_POST['attachmentReassignments']") !== false);
check('json_decode on field', strpos($src, "json_decode(\$_POST['attachmentReassignments']") !== false);
check('updateCase signature', strpos($src, 'function updateCase($caseId, $caseData, $files, $filesToDelete = [], $attachmentReassignments = [])') !== false);
check('db-only signature', strpos($src, 'function updateCaseInDatabaseOnly($caseData, $files = [], $filesToDelete = [], $attachmentReassignments = [])') !== false);
check('call site passes param', strpos($src, 'updateCase($_POST[\'caseId\'], $caseData, $_FILES, $filesToDelete, $attachmentReassignments)') !== false);
check('db-only call passes param', substr_count($src, 'updateCaseInDatabaseOnly($caseData, $files, $filesToDelete, $attachmentReassignments)') >= 3);
check('applied in db path', strpos($src, 'applyAttachmentReassignments($existingAttachments, $attachmentReassignments)') !== false);
check('applied in drive path', strpos($src, 'applyAttachmentReassignments($existingCaseData[\'attachments\'], $attachmentReassignments)') !== false);
check('result carries count', substr_count($src, "'attachmentsReassigned'") >= 3);
check('activity log on reassign', strpos($src, "'reassigned_count' => \$reassignedCount") !== false);
check('category allowlist present', strpos($src, "['photos', 'intraoralScans', 'facialScans', 'photogrammetry', 'completedDesigns']") !== false);
check('requireCaseAccess still gates', strpos($src, 'requireCaseAccess($_POST[\'caseId\'], $currentPracticeId)') !== false);

echo "\n== js/app.js wiring ==\n";
$js = file_get_contents("$root/js/app.js");
check('resolver defined', strpos($js, 'function resolveAttachmentDisplayName(file)') !== false);
check('type label defined', strpos($js, 'function attachmentTypeLabel(file)') !== false);
check('meta defined', strpos($js, 'function attachmentMetaText(file)') !== false);
check('categories constant', strpos($js, "ATTACHMENT_CATEGORIES = ['photos', 'intraoralScans', 'facialScans', 'photogrammetry', 'completedDesigns']") !== false);
check('unnamed fallback used', strpos($js, "t('attachments.unnamed_file')") !== false);
check('displayName in viewer call', strpos($js, 'openAttachmentViewer(file.storagePath, displayName') !== false);
check('select created', strpos($js, "className = 'file-category-select'") !== false);
check('originalCategory stored', strpos($js, 'dataset.originalCategory') !== false);
check('collector defined', strpos($js, 'function collectAttachmentReassignments()') !== false);
check('payload appended', strpos($js, "formData.append('attachmentReassignments'") !== false);
check('deletion rows skipped', strpos($js, "row.classList.contains('marked-for-deletion')") !== false);
check('delete disables select', strpos($js, "querySelector('.file-category-select')") !== false);
check('never displays raw path', strpos($js, 'nameSpan.textContent = file.fileName') === false);

echo "\n== i18n + CSS ==\n";
$loc = json_decode(file_get_contents("$root/locales/en-US.json"), true);
check('en-US parses', is_array($loc));
check('unnamed_file key', isset($loc['attachments']['unnamed_file']));
check('change_category key', isset($loc['attachments']['change_category']));
check('category labels exist', isset($loc['attachments']['photos'], $loc['attachments']['intraoral_scans'], $loc['attachments']['facial_scans'], $loc['attachments']['photogrammetry'], $loc['attachments']['completed_designs']));

$css = file_get_contents("$root/css/app.light.css");
check('file-info css', strpos($css, '.existing-file .file-info') !== false);
check('badge css', strpos($css, '.file-type-badge') !== false);
check('meta css', strpos($css, '.existing-file .file-meta') !== false);
check('select css', strpos($css, '.file-category-select') !== false);
check('name ellipsis css', strpos($css, '.existing-file .file-name-text') !== false);

echo "\n== summary ==\n";
echo "passed: $passed, failed: $failed\n";
exit($failed === 0 ? 0 : 1);
