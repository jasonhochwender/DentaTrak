<?php
/**
 * Region selector for public landing pages. Clicking a region records an
 * explicit dt_region cookie (1y) so geographic detection on / never
 * overrides the visitor's own choice. Included by index.php in the nav.
 * Requires $baseUrl (index.php scope) and t().
 */
$rsCurrent = defined('MARKET_LANDING') ? MARKET_LANDING : 'us';
?>
<span class="region-selector" role="group" aria-label="<?php echo htmlspecialchars(t('market_landing.shared.region_label')); ?>">
  <a href="<?php echo $baseUrl; ?>" data-region="us"<?php echo $rsCurrent === 'us' ? ' class="rs-current" aria-current="true"' : ''; ?>><?php echo t('market_landing.shared.region_us'); ?></a>
  <a href="<?php echo $baseUrl; ?>ca/" data-region="ca"<?php echo $rsCurrent === 'ca' ? ' class="rs-current" aria-current="true"' : ''; ?>><?php echo t('market_landing.shared.region_ca'); ?></a>
  <a href="<?php echo $baseUrl; ?>mx/" data-region="mx"<?php echo $rsCurrent === 'mx' ? ' class="rs-current" aria-current="true"' : ''; ?>><?php echo t('market_landing.shared.region_mx'); ?></a>
</span>
<script>
(function () {
    document.addEventListener('click', function (e) {
        var a = e.target.closest('.region-selector a[data-region]');
        if (!a) return;
        try {
            document.cookie = 'dt_region=' + a.getAttribute('data-region') + ';path=/;max-age=31536000;SameSite=Lax';
        } catch (_) {}
    });
})();
</script>
