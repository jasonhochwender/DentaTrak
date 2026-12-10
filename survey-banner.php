<?php
/**
 * Dashboard survey invitation banner — included from main.php when
 * CUSTOMER_FEEDBACK is enabled and the user has an outstanding invite.
 * Dismissible; respects opt-outs, eligibility, completion and expiry.
 */
$__surveyBanner = null;
if (function_exists('dtSurveyBannerFor') && !empty($_SESSION['db_user_id'])) {
    $__surveyBanner = dtSurveyBannerFor(
        $pdo,
        (int)$_SESSION['db_user_id'],
        isset($_SESSION['current_practice_id']) ? (int)$_SESSION['current_practice_id'] : null,
        $appConfig
    );
}
?>
<?php if ($__surveyBanner): ?>
<div id="survey-banner" style="display:flex;align-items:center;gap:12px;background:#e8f4f6;border:1px solid #b8dde3;color:#134e57;padding:10px 16px;border-radius:8px;margin:0 0 14px;font-size:14px">
    <span style="flex:1"><strong><?= htmlspecialchars($__surveyBanner['campaign_name']) ?></strong> — <?= function_exists('t') ? htmlspecialchars(t('survey.banner_text')) : "we'd love your 1-minute feedback." ?></span>
    <a href="<?= htmlspecialchars($__surveyBanner['url']) ?>" style="background:#0d7a8c;color:#fff;padding:6px 14px;border-radius:5px;text-decoration:none;font-size:13px"><?= function_exists('t') ? htmlspecialchars(t('survey.banner_cta')) : 'Share feedback' ?></a>
    <button id="survey-banner-dismiss" type="button" style="background:none;border:none;color:#5b7c83;font-size:16px;cursor:pointer" aria-label="<?= function_exists('t') ? htmlspecialchars(t('survey.banner_dismiss')) : 'Dismiss' ?>">&times;</button>
</div>
<script>
(function(){
    var b = document.getElementById('survey-banner-dismiss');
    if (!b) return;
    b.addEventListener('click', function(){
        fetch('api/surveys.php?action=dismiss', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': (document.querySelector('meta[name="csrf-token"]') || {}).content || '<?= htmlspecialchars($csrfToken ?? '') ?>'},
            body: 'invitation_id=<?= (int)$__surveyBanner['invitation_id'] ?>'
        }).finally(function(){ document.getElementById('survey-banner').style.display = 'none'; });
    });
})();
</script>
<?php endif; ?>
