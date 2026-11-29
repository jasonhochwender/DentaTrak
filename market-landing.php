<?php
/**
 * Country-campaign landing page: /ca/ and /mx/ (rewritten in .htaccess).
 *
 * Shares the same signup backend as the US site: this page only presents
 * country-specific copy and preselects the practice country for the
 * onboarding/agreement step, where the person must still confirm it.
 */

require_once __DIR__ . '/api/bootstrap.php';
require_once __DIR__ . '/api/appConfig.php';
require_once __DIR__ . '/api/asset-url.php';
require_once __DIR__ . '/api/brand-assets.php';
require_once __DIR__ . '/api/session.php';
require_once __DIR__ . '/api/security-headers.php';
require_once __DIR__ . '/api/country-onboarding.php';

setSecurityHeaders();

$market = strtolower(trim((string)($_GET['market'] ?? '')));
$marketMeta = [
    'ca' => ['country' => 'CA', 'locale' => 'en-CA'],
    'mx' => ['country' => 'MX', 'locale' => 'es-MX'],
];
if (!isset($marketMeta[$market])) {
    http_response_code(404);
    require __DIR__ . '/404.php';
    exit;
}
$marketCountry = $marketMeta[$market]['country'];

// Remember the campaign country for the onboarding form. Only a default;
// the person confirms or changes it before the practice is created.
$_SESSION['signup_country'] = $marketCountry;

// Default the page locale for the market when the session is still on the
// global fallback (appConfig stamps resolved_locale at load). An explicitly
// chosen non-default locale is preserved; the language selector remains.
if (getResolvedLocale() === ($appConfig['i18n']['fallback_locale'] ?? 'en-US')) {
    setResolvedLocale($marketMeta[$market]['locale']);
}

$appName = $appConfig['appName'] ?? 'DentaTrak';
$baseUrl = rtrim($appConfig['app_base_url'] ?? 'https://dentatrak.com', '/') . '/';
$signupUrl = $baseUrl . 'login.php?country=' . $marketCountry;
$loginUrl = $baseUrl . 'login.php';
$envValue = $appConfig['environment'] ?? 'production';
$envClass = ($envValue === 'production') ? 'env-prod' : 'env-dev';
$tk = function (string $suffix, array $params = []) use ($market) {
    return t('market_landing.' . $market . '.' . $suffix, $params);
};
?>
<!DOCTYPE html>
<html lang="<?php echo getHtmlLang(); ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="description" content="<?php echo htmlspecialchars($tk('seo_description')); ?>">
  <title><?php echo htmlspecialchars($tk('seo_title')); ?> - <?php echo htmlspecialchars($appName); ?></title>
  <?php require __DIR__ . '/partials/brand-icons.php'; ?>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= appAssetUrl('css/app.css') ?>">
  <style>
    body { font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; margin: 0; color: #1e293b; background: #f8fafc; }
    .ml-nav { display: flex; align-items: center; justify-content: space-between; padding: 18px 5%; background: #fff; border-bottom: 1px solid #e2e8f0; }
    .ml-nav img { height: 40px; width: auto; }
    .ml-nav-links { display: flex; gap: 16px; align-items: center; }
    .ml-nav-links a { color: #475569; text-decoration: none; font-weight: 500; font-size: 0.95rem; }
    .ml-cta { background: #2563eb; color: #fff !important; padding: 10px 20px; border-radius: 8px; font-weight: 600 !important; }
    .ml-hero { text-align: center; padding: 88px 5% 64px; background: linear-gradient(135deg, #1e3a5f 0%, #2d5a87 100%); color: #fff; }
    .ml-hero h1 { font-family: 'Poppins', 'Inter', sans-serif; font-size: clamp(1.9rem, 4.5vw, 3rem); margin: 0 0 18px; font-weight: 700; }
    .ml-hero p { font-size: 1.15rem; opacity: 0.92; max-width: 720px; margin: 0 auto 32px; line-height: 1.65; }
    .ml-hero .ml-cta { display: inline-block; padding: 14px 34px; font-size: 1.05rem; text-decoration: none; }
    .ml-badge { display: inline-block; background: rgba(255,255,255,0.14); border: 1px solid rgba(255,255,255,0.3); border-radius: 999px; padding: 6px 16px; font-size: 0.85rem; margin-bottom: 22px; }
    .ml-features { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 24px; max-width: 1000px; margin: 0 auto; padding: 56px 5%; }
    .ml-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 28px; }
    .ml-card h3 { margin: 0 0 10px; font-size: 1.05rem; }
    .ml-card p { margin: 0; color: #475569; font-size: 0.92rem; line-height: 1.6; }
    .ml-terms { max-width: 720px; margin: 0 auto 64px; padding: 0 5%; text-align: center; color: #64748b; font-size: 0.9rem; line-height: 1.7; }
    .ml-footer { text-align: center; padding: 28px 5%; border-top: 1px solid #e2e8f0; color: #94a3b8; font-size: 0.85rem; }
  </style>
</head>
<body class="<?php echo $envClass; ?>">
  <nav class="ml-nav">
    <a href="<?= $baseUrl ?>" aria-label="DentaTrak"><img src="<?= htmlspecialchars(brandAssetUrl('logo_standard', $baseUrl)) ?>" alt="DentaTrak"></a>
    <div class="ml-nav-links">
      <?php echo renderLanguageSelector('api/set-session-locale.php', getResolvedLocale()); ?>
      <a href="<?= htmlspecialchars($loginUrl) ?>"><?php echo t('marketing.navigation.sign_in'); ?></a>
      <a href="<?= htmlspecialchars($signupUrl) ?>" class="ml-cta"><?php echo t('marketing.navigation.start_free'); ?></a>
    </div>
  </nav>

  <header class="ml-hero">
    <span class="ml-badge"><?php echo htmlspecialchars($tk('badge')); ?></span>
    <h1><?php echo htmlspecialchars($tk('headline')); ?></h1>
    <p><?php echo htmlspecialchars($tk('subheadline')); ?></p>
    <a href="<?= htmlspecialchars($signupUrl) ?>" class="ml-cta"><?php echo htmlspecialchars($tk('cta')); ?></a>
  </header>

  <section class="ml-features">
    <div class="ml-card"><h3><?php echo htmlspecialchars($tk('feature1_title')); ?></h3><p><?php echo htmlspecialchars($tk('feature1_body')); ?></p></div>
    <div class="ml-card"><h3><?php echo htmlspecialchars($tk('feature2_title')); ?></h3><p><?php echo htmlspecialchars($tk('feature2_body')); ?></p></div>
    <div class="ml-card"><h3><?php echo htmlspecialchars($tk('feature3_title')); ?></h3><p><?php echo htmlspecialchars($tk('feature3_body')); ?></p></div>
  </section>

  <p class="ml-terms"><?php echo htmlspecialchars($tk('terms_note')); ?></p>

  <footer class="ml-footer">&copy; <?php echo date('Y'); ?> <?php echo htmlspecialchars($appName); ?>. <?php echo t('marketing.footer.all_rights_reserved', [], 'All rights reserved.'); ?></footer>
</body>
</html>
