<?php
require_once __DIR__ . '/api/appConfig.php';
require_once __DIR__ . '/api/brand-assets.php';
require_once __DIR__ . '/api/feature-flags.php';
require_once __DIR__ . '/api/security-headers.php';
setSecurityHeaders();

// Regional market landing pages (/ca/, /mx/ via market-landing.php) set
// MARKET_LANDING / MARKET_COUNTRY; the root page does geographic routing.
$marketLanding = defined('MARKET_LANDING') ? MARKET_LANDING : '';
$marketCountry = defined('MARKET_COUNTRY') ? MARKET_COUNTRY : '';
$canonicalPath = $marketLanding !== '' ? $marketLanding . '/' : '';

if ($marketLanding === '') {
    header('Vary: X-Client-Geo-Location, Cookie');
    require_once __DIR__ . '/api/geo-routing.php';
    $geoTarget = dtGeoRouteTarget();
    if ($geoTarget !== null) {
        header('Location: ' . $geoTarget, true, 302);
        exit;
    }
}

$showLabInsights = isFeatureEnabled('SHOW_LAB_INSIGHTS');
// Public landing-page section visibility (env-overridable; see feature-flags.php)
$showLandingWalkthrough = isFeatureEnabled('LANDING_SHOW_WALKTHROUGH');
$showLandingAttention = isFeatureEnabled('LANDING_SHOW_ATTENTION');
$showLandingCollaboration = isFeatureEnabled('LANDING_SHOW_COLLABORATION');
$showLandingInsights = isFeatureEnabled('LANDING_SHOW_INSIGHTS');
$showLandingAsk = isFeatureEnabled('LANDING_SHOW_ASK');
$showLandingPms = isFeatureEnabled('LANDING_SHOW_PMS');
$showLandingTestimonials = isFeatureEnabled('LANDING_SHOW_TESTIMONIALS') && isFeatureEnabled('CUSTOMER_FEEDBACK');
$appName = $appConfig['appName'] ?? 'DentaTrak';
$baseUrl = rtrim($appConfig['baseUrl'], '/') . '/';
$signupParams = ['signup' => '1'];
if ($marketCountry !== '') {
    $signupParams['country'] = $marketCountry;
}
$signupUrl = $baseUrl . 'login.php?' . http_build_query($signupParams);
$articleUrls = $appConfig['public_urls'] ?? [];
require_once __DIR__ . '/api/csrf.php';
$csrfToken = generateCsrfToken();
$hipaaUrl = $baseUrl . ($articleUrls['page_hipaa_security'] ?? 'hipaa-security');
$softwareOffers = [];
foreach (['operate', 'control', 'scale'] as $plan) {
    foreach (['month' => 'P1M', 'year' => 'P1Y'] as $interval => $duration) {
        $price = $appConfig['stripe']['display_prices'][$plan][$interval] / 100;
        $softwareOffers[] = [
            '@type' => 'Offer',
            'name' => t('marketing.pricing.' . $plan) . ($interval === 'month' ? ' (monthly billing)' : ' (annual billing)'),
            'url' => 'https://dentatrak.com/#pricing',
            'price' => $price,
            'priceCurrency' => 'USD',
            'description' => t('marketing.pricing.' . $plan . '_description'),
            'seller' => ['@id' => 'https://dentatrak.com/#organization'],
            'priceSpecification' => [
                '@type' => 'UnitPriceSpecification',
                'price' => $price,
                'priceCurrency' => 'USD',
                'billingDuration' => $duration,
            ],
        ];
    }
}
?><!DOCTYPE html>
<html lang="<?php echo getHtmlLang(); ?>">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">

  <!-- Google Analytics -->
  <script async src="https://www.googletagmanager.com/gtag/js?id=G-MBJDENR3H2"></script>
  <script>
    window.dataLayer = window.dataLayer || [];
    function gtag(){dataLayer.push(arguments);}
    gtag('js', new Date());
    gtag('config', 'G-MBJDENR3H2');
  </script>
  <?php require_once __DIR__ . '/partials/clarity.php'; ?>

  <meta name="description" content="<?php echo htmlspecialchars(t('marketing.seo.index.description')); ?>">
  <title><?php echo htmlspecialchars(t('marketing.seo.index.title')); ?></title>
  <link rel="canonical" href="https://dentatrak.com/<?php echo $canonicalPath; ?>">
  <link rel="alternate" hreflang="en-US" href="https://dentatrak.com/">
  <link rel="alternate" hreflang="en-CA" href="https://dentatrak.com/ca/">
  <link rel="alternate" hreflang="fr-CA" href="https://dentatrak.com/ca/">
  <link rel="alternate" hreflang="es-MX" href="https://dentatrak.com/mx/">
  <link rel="alternate" hreflang="x-default" href="https://dentatrak.com/">

  <!-- Favicon / App Icons -->
  <?php require __DIR__ . '/partials/brand-icons.php'; ?>

  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Poppins:wght@400;500;600;700&family=Noto+Sans+KR:wght@400;500;600;700&display=swap" rel="stylesheet">

  <!-- Structured Data: Organization, WebSite, SoftwareApplication -->
  <script type="application/ld+json">
  {
    "@context": "https://schema.org",
    "@graph": [
      {
        "@type": "Organization",
        "@id": "https://dentatrak.com/#organization",
        "name": <?php echo json_encode($appName, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>,
        "url": "https://dentatrak.com/",
        "logo": <?= json_encode(brandAssetPublicUrl('logo_standard'), JSON_UNESCAPED_SLASHES) ?>,
        "founder": { "@id": "https://dentatrak.com/about#william-verrillo" },
        "email": <?php echo json_encode(t('marketing.footer.support_email'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>
      },
      {
        "@type": "WebSite",
        "@id": "https://dentatrak.com/#website",
        "name": <?php echo json_encode($appName, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>,
        "url": "https://dentatrak.com/",
        "publisher": { "@id": "https://dentatrak.com/#organization" }
      },
      {
        "@type": "SoftwareApplication",
        "@id": "https://dentatrak.com/#software",
        "name": <?php echo json_encode($appName, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>,
        "applicationCategory": "BusinessApplication",
        "operatingSystem": "Web",
        "description": <?php echo json_encode(t('marketing.seo.index.description'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>,
        "url": "https://dentatrak.com/",
        "publisher": { "@id": "https://dentatrak.com/#organization" },
        "creator": { "@id": "https://dentatrak.com/about#william-verrillo" },
        "image": <?= json_encode(brandAssetPublicUrl('logo_standard'), JSON_UNESCAPED_SLASHES) ?>,
        "featureList": [
          "Visual dental case workflow tracking",
          "Customizable workflow stages",
          "Case status, ownership, and assignments",
          "Due dates, late cases, and appointment-risk visibility",
          "Lab activity and turnaround tracking",
          "Case files and supported 3D dental files",
          "Shipping information",
          "Practice and Lab Insights on Control and Scale plans",
          "Ask DentaTrak in-product assistant",
          "Open Dental lab case integration on Control and Scale plans",
          "In-app notifications",
          "Case comments and @mentions",
          "Interface in nine languages",
          "Mobile-browser access",
          "Role-based access and secure file access"
        ],
        "offers": <?php echo json_encode($softwareOffers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>
      }
    ]
  }
  </script>

  <style>
    :root {
      --dt-warm: #fdfbf7;
      --dt-cream: #f7f4ef;
      --dt-pale: #f2f6fc;
      --dt-ink: #111827;
      --dt-ink-secondary: #3d464f;
      --dt-ink-muted: #6b7280;
      --dt-blue: #1e40af;
      --dt-blue-light: #2563eb;
      --dt-blue-dark: #1e3a8a;
      --dt-cyan: #06b6d4;
      --dt-border: #e8e4df;
      --dt-radius: 18px;
      --dt-radius-sm: 12px;
      --dt-shadow: 0 22px 55px -14px rgba(0,0,0,0.1);
    }

    * { margin: 0; padding: 0; box-sizing: border-box; }
    html { scroll-behavior: smooth; }
    body { font-family: 'Poppins', 'Inter', 'Noto Sans KR', system-ui, -apple-system, sans-serif; background: var(--dt-warm); color: var(--dt-ink); line-height: 1.6; }
    img { max-width: 100%; height: auto; display: block; }
    a { text-decoration: none; color: inherit; }

    .container { width: 100%; max-width: 1200px; margin: 0 auto; padding: 0 24px; }
    .section { padding: 96px 0; }

    .eyebrow { display: inline-block; font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.12em; color: var(--dt-blue); margin-bottom: 16px; }
    h2 { font-size: clamp(1.9rem, 4vw, 2.8rem); font-weight: 700; letter-spacing: -0.02em; line-height: 1.15; margin-bottom: 18px; }
    .lead { font-size: 1.1rem; color: var(--dt-ink-secondary); line-height: 1.65; max-width: 680px; }

    .btn { display: inline-flex; align-items: center; justify-content: center; padding: 13px 28px; border-radius: 100px; font-size: 0.95rem; font-weight: 600; transition: transform 0.15s ease, background 0.2s ease, border-color 0.2s ease; }
    .btn:hover { transform: translateY(-1px); }
    .btn-primary { background: var(--dt-blue); color: #fff; }
    .btn-primary:hover { background: var(--dt-blue-light); }
    .btn-secondary { background: #fff; color: var(--dt-ink); border: 1px solid var(--dt-border); }
    .btn-secondary:hover { border-color: var(--dt-blue); color: var(--dt-blue); }

    /* Header */
    .site-header { position: fixed; top: 0; left: 0; right: 0; z-index: 100; background: rgba(253,251,247,0.95); border-bottom: 1px solid var(--dt-border); -webkit-backdrop-filter: blur(8px); backdrop-filter: blur(8px); }
    .site-header .container { height: 72px; display: flex; align-items: center; justify-content: space-between; }
    .site-logo img { height: auto; width: auto; max-width: 140px; object-fit: contain; display: block; }
    .site-nav { display: flex; align-items: center; gap: 20px; }
    .site-nav .nav-divider { height: 20px; border-inline-start: 1px solid var(--dt-border); flex-shrink: 0; }
    .site-nav a { font-size: 0.9rem; font-weight: 500; color: var(--dt-ink-secondary); white-space: nowrap; }
    .site-nav a:hover { color: var(--dt-blue); }
    .site-nav a.nav-cta,
    .nav-cta, .nav-cta:visited { background: var(--dt-blue); color: #fff; padding: 9px 20px; border-radius: 100px; font-weight: 600; }
    .site-nav a.nav-cta:hover, .nav-cta:hover { background: var(--dt-blue-light); color: #fff; }
    .nav-cta { display: inline-flex; align-items: center; justify-content: center; min-height: 44px; white-space: nowrap; flex-shrink: 0; text-decoration: none; }

    /* Collapsed header: hamburger toggle + dropdown panel */
    .nav-collapsed { display: none; align-items: center; gap: 12px; }
    .nav-toggle { display: inline-flex; align-items: center; justify-content: center; width: 44px; height: 44px; padding: 0; background: #fff; border: 1px solid var(--dt-border); border-radius: 10px; color: var(--dt-ink); cursor: pointer; }
    .nav-toggle:hover { border-color: var(--dt-blue); color: var(--dt-blue); }
    .nav-toggle:focus-visible { outline: 2px solid var(--dt-blue-light); outline-offset: 2px; }
    .nav-menu { position: absolute; top: 100%; left: 0; right: 0; background: #fff; border-bottom: 1px solid var(--dt-border); box-shadow: 0 18px 40px -18px rgba(0,0,0,0.18); padding: 10px 0 18px; }
    .nav-menu[hidden] { display: none; }
    .nav-menu a.nav-link { display: block; padding: 12px 28px; font-size: 1rem; font-weight: 500; color: var(--dt-ink-secondary); text-decoration: none; }
    .nav-menu a.nav-link:hover, .nav-menu a.nav-link:focus-visible { color: var(--dt-blue); background: var(--dt-pale); outline: none; }
    .nav-menu .nav-menu-lang { padding: 10px 28px 4px; border-top: 1px solid var(--dt-border); margin-top: 6px; }

    /* Below this width the full nav (links + Sign In + Start Free +
       language selector) no longer fits on one line - collapse it. */
    @media (max-width: 1220px) {
      .site-nav { display: none; }
      .nav-collapsed { display: flex; }
    }

    /* Hero */
    .hero { padding: 150px 0 80px; text-align: center; }
    .hero h1 { font-size: clamp(2rem, 4.6vw, 3.6rem); font-weight: 700; line-height: 1.12; letter-spacing: -0.03em; max-width: 880px; margin: 0 auto 24px; }
    .hero .lead { margin: 0 auto 34px; }
    .hero-actions { display: flex; justify-content: center; gap: 16px; flex-wrap: wrap; margin-bottom: 14px; }
    .hero-trial-terms { margin: 0 auto 38px; font-size: 0.94rem; font-weight: 600; color: var(--dt-ink-secondary); }

    /* Product board */
    .product-preview { background: #fff; border: 1px solid var(--dt-border); border-radius: 24px; box-shadow: var(--dt-shadow); overflow: hidden; text-align: left; }
    .app-header { display: flex; align-items: center; justify-content: space-between; padding: 14px 20px; background: #fafafa; border-bottom: 1px solid var(--dt-border); }
    .app-brand { display: flex; align-items: center; gap: 10px; font-size: 1rem; font-weight: 700; }
    .app-brand img { height: auto; width: auto; max-width: 105px; object-fit: contain; display: block; }
    .app-practice { font-size: 0.78rem; color: var(--dt-ink-muted); padding: 4px 10px; background: #fff; border: 1px solid var(--dt-border); border-radius: 100px; }
    .app-header-right { display: flex; align-items: center; gap: 8px; }
    .app-tabs { display: flex; align-items: center; gap: 8px; padding: 10px 20px; background: #fafafa; border-bottom: 1px solid var(--dt-border); font-size: 0.85rem; font-weight: 600; }
    .app-tab { padding: 6px 12px; border-radius: 8px; color: var(--dt-ink-muted); background: transparent; border: 1px solid transparent; font: inherit; font-size: 0.85rem; font-weight: 600; cursor: pointer; transition: background 0.15s ease, border-color 0.15s ease, color 0.15s ease; }
    .app-tab:hover { color: var(--dt-ink); }
    .app-tab:focus-visible { outline: 2px solid var(--dt-blue-light); outline-offset: 2px; }
    .app-tab.active { background: #fff; color: var(--dt-ink); border: 1px solid var(--dt-border); }
    .app-filter { margin-left: auto; font-size: 0.78rem; color: var(--dt-ink-muted); font-weight: 500; }
    .app-views { position: relative; min-height: 420px; transition: height 0.4s ease; }
    .app-view { position: absolute; top: 0; left: 0; width: 100%; opacity: 0; transform: translateY(12px); pointer-events: none; transition: opacity 0.4s ease, transform 0.4s ease; }
    .app-view.active { opacity: 1; transform: translateY(0); pointer-events: auto; z-index: 1; }
    .app-board { padding: 20px; }

    /* Board / List view toggle in the product preview */
    .demo-toolbar { display: flex; justify-content: flex-end; margin-bottom: 14px; }
    .demo-view-toggle { display: inline-flex; background: #fff; border: 1px solid var(--dt-border); border-radius: 8px; padding: 2px; gap: 2px; }
    .demo-view-toggle button { padding: 4px 14px; font-size: 0.72rem; font-weight: 600; font-family: inherit; border: none; background: transparent; color: var(--dt-ink-muted); border-radius: 6px; cursor: pointer; transition: background 0.15s ease, color 0.15s ease; }
    .demo-view-toggle button.active { background: var(--dt-blue); color: #fff; }
    .demo-view-toggle button:focus-visible { outline: 2px solid var(--dt-blue-light); outline-offset: 2px; }

    /* Demo List view: compact sortable rows with one expanded detail row */
    .demo-list { border: 1px solid var(--dt-border); border-radius: 10px; overflow: hidden; background: #fff; }
    .demo-list-row { display: grid; grid-template-columns: 18px minmax(0,1.3fr) minmax(0,0.6fr) minmax(0,1fr) minmax(0,0.7fr) minmax(0,0.95fr); align-items: center; gap: 8px; padding: 9px 12px; border-bottom: 1px solid #eef0f3; font-size: 0.75rem; color: var(--dt-ink-secondary); }
    .demo-list-row.demo-list-head { background: #fafafa; font-size: 0.58rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: var(--dt-ink-muted); padding-top: 8px; padding-bottom: 8px; }
    .demo-list-row:last-child { border-bottom: none; }
    .demo-caret { color: var(--dt-ink-muted); font-size: 0.62rem; }
    .demo-list-name { font-weight: 700; color: var(--dt-ink); }
    .demo-list-status { display: inline-block; padding: 2px 8px; font-size: 0.6rem; font-weight: 600; border-radius: 999px; background: #f3f4f6; color: var(--dt-ink-secondary); white-space: nowrap; }
    .demo-list-status.is-late { background: #fee2e2; color: #b91c1c; }
    .demo-list-status.is-due { background: #eff6ff; color: #1d4ed8; }
    .review-chip { display: inline-block; font-size: 0.55rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; padding: 2px 7px; border-radius: 999px; white-space: nowrap; }
    .review-chip.needs-review { background: #fef3c7; color: #92400e; }
    .review-chip.reviewed { background: #d1fae5; color: #065f46; }
    .demo-list-detail { background: #f9fafb; padding: 10px 12px 10px 38px; border-bottom: 1px solid #eef0f3; display: flex; flex-wrap: wrap; gap: 4px 22px; font-size: 0.7rem; color: var(--dt-ink-muted); line-height: 1.5; }
    .demo-list-detail strong { color: var(--dt-ink-secondary); font-weight: 600; }

    .board { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 12px; }
    .board-col { min-width: 0; }
    .board-stage { display: flex; align-items: center; justify-content: space-between; gap: 6px; padding: 10px 0; font-size: 0.6rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--dt-ink-muted); border-top: 3px solid var(--dt-border); border-bottom: 1px solid var(--dt-border); margin-bottom: 10px; line-height: 1.35; }
    .stage-count { font-size: 0.6rem; background: #f3f4f6; padding: 2px 6px; border-radius: 100px; flex-shrink: 0; }
    .stage-originated { border-top-color: #64748b; }
    .stage-lab { border-top-color: #3b82f6; }
    .stage-designed { border-top-color: #8b5cf6; }
    .stage-manufactured { border-top-color: #f59e0b; }
    .stage-received { border-top-color: #14b8a6; }
    .stage-delivered { border-top-color: #22c55e; }

    .case-card { background: #fff; border: 1px solid var(--dt-border); border-radius: 10px; padding: 10px; margin-bottom: 8px; box-shadow: 0 1px 2px rgba(0,0,0,0.04); }
    .case-card:last-child { margin-bottom: 0; }
    .case-card h4 { font-size: 0.82rem; font-weight: 700; margin-bottom: 3px; }
    .case-type { font-size: 0.7rem; color: var(--dt-ink-muted); margin-bottom: 6px; }
    .case-meta { font-size: 0.68rem; color: var(--dt-ink-muted); line-height: 1.4; }
    .case-flag { display: inline-block; margin-top: 6px; padding: 2px 6px; font-size: 0.55rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; border-radius: 999px; }
    .flag-due { color: #1d4ed8; background: #eff6ff; }
    .flag-late { color: #b91c1c; background: #fee2e2; }
    .flag-appt { color: #7c3aed; background: #ede9fe; }
    .flag-needs-review { color: #92400e; background: #fef3c7; }
    .flag-reviewed { color: #065f46; background: #d1fae5; }
    .case-card.due { border-left: 3px solid #3b82f6; }
    .case-card.late { border-left: 3px solid #dc2626; }
    .case-card.appt { border-left: 3px solid #8b5cf6; }

    /* Demo Insights view */
    .demo-insights { padding: 24px 20px; }
    .di-header { margin-bottom: 20px; }
    .di-header h3 { font-size: 1.15rem; font-weight: 700; color: var(--dt-ink); margin-bottom: 2px; }
    .di-header p { font-size: 0.78rem; color: var(--dt-ink-muted); }

    .di-metrics { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin-bottom: 20px; }
    .di-metric { background: #fff; border: 1px solid var(--dt-border); border-radius: 14px; padding: 16px 14px; box-shadow: 0 1px 2px rgba(0,0,0,0.04); transition: transform 0.2s ease, box-shadow 0.2s ease; }
    .di-metric:hover { transform: translateY(-2px); box-shadow: 0 8px 20px -8px rgba(0,0,0,0.08); }
    .di-metric-value { font-size: 1.75rem; font-weight: 700; line-height: 1; margin-bottom: 6px; color: var(--dt-ink); }
    .di-metric-label { font-size: 0.65rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.05em; color: var(--dt-ink-muted); }
    .di-metric.due .di-metric-value { color: #1d4ed8; }
    .di-metric.late .di-metric-value { color: #dc2626; }
    .di-metric.delivered .di-metric-value { color: #15803d; }

    .di-charts { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 20px; }
    .di-chart { background: #fff; border: 1px solid var(--dt-border); border-radius: 16px; padding: 16px; box-shadow: 0 1px 2px rgba(0,0,0,0.04); }
    .di-chart-title { font-size: 0.85rem; font-weight: 600; color: var(--dt-ink); margin-bottom: 12px; }
    .di-donut { width: 100%; height: 160px; }
    .di-donut svg { display: block; width: 100%; height: 100%; }
    .di-donut-track { fill: none; stroke: #f3f4f6; stroke-width: 10; }
    .di-donut-seg { fill: none; stroke-width: 10; stroke-linecap: round; transition: stroke-dasharray 0.8s ease, stroke-dashoffset 0.8s ease; }
    .di-legend { display: flex; flex-wrap: wrap; gap: 8px 14px; margin-top: 10px; font-size: 0.65rem; color: var(--dt-ink-muted); }
    .di-legend span { display: inline-flex; align-items: center; gap: 5px; }
    .di-legend-dot { width: 7px; height: 7px; border-radius: 50%; }

    .di-line-chart { width: 100%; height: 160px; }
    .di-line-chart svg { display: block; width: 100%; height: 100%; overflow: visible; }
    .di-line-grid { stroke: #f3f4f6; stroke-width: 1; }
    .di-line-area { fill: url(#diAreaGradient); transition: opacity 0.6s ease; }
    .di-line-path { fill: none; stroke: var(--dt-blue); stroke-width: 2.5; stroke-linecap: round; stroke-linejoin: round; stroke-dasharray: 1000; stroke-dashoffset: 1000; transition: stroke-dashoffset 1s ease; }
    .di-line-dot { fill: #fff; stroke: var(--dt-blue); stroke-width: 2; r: 3; opacity: 0; transition: opacity 0.3s ease; }
    .di-line-chart.animated .di-line-path { stroke-dashoffset: 0; }
    .di-line-chart.animated .di-line-dot { opacity: 1; }

    .di-split { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 20px; }
    .di-card { background: #fff; border: 1px solid var(--dt-border); border-radius: 16px; padding: 16px; box-shadow: 0 1px 2px rgba(0,0,0,0.04); }
    .di-card h4 { font-size: 0.78rem; font-weight: 600; color: var(--dt-ink-muted); text-transform: uppercase; letter-spacing: 0.04em; margin-bottom: 12px; }
    .di-bar { display: flex; align-items: center; gap: 8px; margin-bottom: 8px; font-size: 0.7rem; }
    .di-bar:last-child { margin-bottom: 0; }
    .di-bar-label { width: 80px; color: var(--dt-ink-secondary); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .di-bar-track { flex: 1; height: 6px; background: #f3f4f6; border-radius: 3px; overflow: hidden; }
    .di-bar-fill { height: 100%; border-radius: 3px; width: 0; transition: width 0.7s ease; }
    .di-bar-value { width: 22px; text-align: right; color: var(--dt-ink); font-weight: 600; }
    .di-kpis { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
    .di-kpi { background: #f9fafb; border-radius: 12px; padding: 12px; }
    .di-kpi-value { font-size: 1.3rem; font-weight: 700; color: var(--dt-ink); }
    .di-kpi-label { font-size: 0.68rem; color: var(--dt-ink-muted); }

    .di-smart { background: #fff; border: 1px solid var(--dt-border); border-left: 4px solid #f59e0b; border-radius: 16px; padding: 16px; display: flex; gap: 12px; align-items: flex-start; box-shadow: 0 1px 2px rgba(0,0,0,0.04); }
    .di-smart-icon { flex-shrink: 0; width: 34px; height: 34px; border-radius: 50%; background: #fef3c7; color: #b45309; display: flex; align-items: center; justify-content: center; }
    .di-smart-icon svg { width: 18px; height: 18px; stroke: currentColor; }
    .di-smart h4 { font-size: 0.8rem; font-weight: 700; margin-bottom: 4px; }
    .di-smart p { font-size: 0.75rem; color: var(--dt-ink-secondary); line-height: 1.5; }
    .di-kpi-note { font-size: 0.72rem; font-weight: 600; color: #15803d; }

    .problem-outcome { margin-top: 22px; padding: 16px 18px; background: #fff; border: 1px solid var(--dt-border); border-left: 4px solid var(--dt-blue); border-radius: 12px; color: var(--dt-ink); font-weight: 600; line-height: 1.55; box-shadow: 0 8px 24px -18px rgba(15,23,42,0.18); }

    /* Problem visual animation */
    .problem-connections { position: absolute; inset: 0; width: 100%; height: 100%; pointer-events: none; z-index: 1; }
    .problem-connections line { stroke-width: 1.5; stroke-linecap: round; opacity: 0; transition: opacity 0.5s ease; }
    .fragment { transition: transform 0.55s cubic-bezier(0.22, 1, 0.36, 1), opacity 0.35s ease; }
    .problem-case { transition: transform 0.55s cubic-bezier(0.22, 1, 0.36, 1), box-shadow 0.55s ease; }
    .problem-visual.is-converging .fragment { transition-duration: 0.8s; }
    .problem-visual.is-converging .problem-case { transform: translateY(-6px); box-shadow: var(--dt-shadow), 0 0 0 1px rgba(30,64,175,0.08); }

    /* Problem fragment outward spread on hover/enter */
    .problem-visual.is-active .f-1 { transform: translate(-10px, -10px) rotate(-3deg); }
    .problem-visual.is-active .f-2 { transform: translate(10px, -8px) rotate(3deg); }
    .problem-visual.is-active .f-3 { transform: translate(-14px, 4px) rotate(-2deg); }
    .problem-visual.is-active .f-4 { transform: translate(12px, 6px) rotate(2deg); }
    .problem-visual.is-active .f-5 { transform: translate(-8px, 14px) rotate(-1deg); }
    .problem-visual.is-active .f-6 { transform: translate(10px, 16px) rotate(2deg); }

    /* Problem connections visible when converged */
    .problem-visual.is-converging .problem-connections line { opacity: 0.65; }

    /* Problem visual reduced motion fallback */
    @media (prefers-reduced-motion: reduce) {
      .app-view, .app-views, .fragment, .problem-case, .problem-connections line { transition: none; }
      .di-line-path, .di-donut-seg, .di-bar-fill, .di-metric-value { transition: none; }
      .problem-visual.is-active .fragment { transform: none; }
      .problem-visual.is-converging .problem-case { transform: none; }
    }
    .problem { background: var(--dt-cream); }
    .problem-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 64px; align-items: center; }
    .problem-visual { position: relative; min-height: 360px; display: grid; place-items: center; }
    .problem-case { background: #fff; border: 1px solid var(--dt-border); border-left: 4px solid var(--dt-blue); border-radius: 18px; padding: 26px; box-shadow: var(--dt-shadow); max-width: 300px; z-index: 2; }
    .problem-case h3 { font-size: 1.15rem; margin-bottom: 4px; }
    .problem-case p { font-size: 0.85rem; color: var(--dt-ink-muted); }
    .fragment { position: absolute; background: #fff; border: 1px solid var(--dt-border); border-radius: 12px; padding: 12px 14px; box-shadow: 0 10px 30px -12px rgba(0,0,0,0.08); font-size: 0.8rem; max-width: 200px; }
    .fragment strong { color: var(--dt-ink); }
    .fragment small { display: block; color: var(--dt-ink-muted); font-size: 0.72rem; margin-top: 4px; }
    .f-1 { top: 6%; left: 0; border-left: 3px solid #8b5cf6; }
    .f-2 { top: 12%; right: 0; border-left: 3px solid #3b82f6; }
    .f-3 { top: 40%; left: -6%; border-left: 3px solid #f59e0b; }
    .f-4 { top: 36%; right: -4%; border-left: 3px solid #22c55e; }
    .f-5 { bottom: 14%; left: 0; }
    .f-6 { bottom: 8%; right: 0; border-left: 3px solid #64748b; }

    /* Scattered-information animated illustration */
    .pv-stage { position: relative; width: 100%; max-width: 480px; height: 380px; overflow: hidden; margin: 0 auto; }
    .pv-trails { position: absolute; inset: 0; width: 100%; height: 100%; }
    .pv-trail { fill: none; stroke: #c7d3e6; stroke-width: 1.6; stroke-dasharray: 6 8; opacity: 0.7; }
    .pv-obj { position: absolute; will-change: transform; filter: drop-shadow(0 10px 14px rgba(30,58,95,0.16)); }
    .pv-obj svg { display: block; }
    .pv-wob { transform-origin: 50% 50%; }
    .pv-o1 { top: 2%; left: 6%; width: 60px; animation: pv-a1 5.4s ease-in-out infinite alternate; }
    .pv-o2 { top: 8%; right: 10%; width: 78px; animation: pv-a2 6.6s ease-in-out infinite alternate; }
    .pv-o3 { top: 30%; left: 2%; width: 82px; animation: pv-a3 4.6s ease-in-out infinite alternate; }
    .pv-o4 { top: 34%; right: 4%; width: 94px; animation: pv-a4 5.9s ease-in-out infinite alternate; }
    .pv-o5 { top: 56%; left: 10%; width: 80px; animation: pv-a5 4.2s ease-in-out infinite alternate; }
    .pv-o6 { top: 58%; right: 16%; width: 58px; animation: pv-a6 6.9s ease-in-out infinite alternate; }
    .pv-o7 { bottom: 4%; left: 30%; width: 70px; animation: pv-a7 5.1s ease-in-out infinite alternate; }
    .pv-o8 { bottom: 14%; right: 4%; width: 62px; animation: pv-a8 4.8s ease-in-out infinite alternate; }
    .pv-o9 { top: 6%; left: 40%; width: 74px; animation: pv-a9 6.3s ease-in-out infinite alternate; }
    .pv-o1 .pv-wob, .pv-o5 .pv-wob, .pv-o9 .pv-wob { animation: pv-wob 1.9s ease-in-out infinite; }
    .pv-o2 .pv-wob, .pv-o6 .pv-wob { animation: pv-wob 2.6s ease-in-out -0.7s infinite; }
    .pv-o3 .pv-wob, .pv-o7 .pv-wob { animation: pv-wob 1.6s ease-in-out -0.4s infinite; }
    .pv-o4 .pv-wob, .pv-o8 .pv-wob { animation: pv-wob 2.9s ease-in-out -1.1s infinite; }
    @keyframes pv-wob {
      0%,100% { transform: rotate(0deg); }
      30% { transform: rotate(4.5deg) translateY(-3px); }
      65% { transform: rotate(-4deg) translateY(2px); }
    }
    @keyframes pv-a1 { 0% { transform: translate(0,0) rotate(-7deg); } 50% { transform: translate(46px,26px) rotate(-2deg); } 100% { transform: translate(-14px,44px) rotate(-10deg); } }
    @keyframes pv-a2 { 0% { transform: translate(0,0) rotate(10deg); } 50% { transform: translate(-52px,20px) rotate(4deg); } 100% { transform: translate(-24px,-30px) rotate(13deg); } }
    @keyframes pv-a3 { 0% { transform: translate(0,0) rotate(-4deg); } 50% { transform: translate(60px,-24px) rotate(3deg); } 100% { transform: translate(30px,36px) rotate(-8deg); } }
    @keyframes pv-a4 { 0% { transform: translate(0,0) rotate(5deg); } 50% { transform: translate(-46px,30px) rotate(-3deg); } 100% { transform: translate(-70px,-16px) rotate(8deg); } }
    @keyframes pv-a5 { 0% { transform: translate(0,0) rotate(-9deg); } 50% { transform: translate(52px,-34px) rotate(2deg); } 100% { transform: translate(18px,28px) rotate(-5deg); } }
    @keyframes pv-a6 { 0% { transform: translate(0,0) rotate(8deg); } 50% { transform: translate(-38px,-44px) rotate(-2deg); } 100% { transform: translate(-58px,14px) rotate(11deg); } }
    @keyframes pv-a7 { 0% { transform: translate(0,0) rotate(-3deg); } 50% { transform: translate(48px,-26px) rotate(5deg); } 100% { transform: translate(-30px,-38px) rotate(-7deg); } }
    @keyframes pv-a8 { 0% { transform: translate(0,0) rotate(12deg); } 50% { transform: translate(-44px,26px) rotate(5deg); } 100% { transform: translate(-20px,-22px) rotate(15deg); } }
    @keyframes pv-a9 { 0% { transform: translate(0,0) rotate(-6deg); } 50% { transform: translate(38px,36px) rotate(4deg); } 100% { transform: translate(-44px,12px) rotate(-9deg); } }
    .pv-toggle { position: absolute; bottom: 6px; right: 6px; z-index: 3; background: rgba(255,255,255,0.9); border: 1px solid var(--dt-border); border-radius: 999px; padding: 4px 12px; font-size: 0.68rem; color: var(--dt-ink-muted); cursor: pointer; }
    .pv-toggle:hover, .pv-toggle:focus-visible { color: var(--dt-ink); border-color: var(--dt-blue); }
    .problem-visual.pv-paused .pv-obj,
    .problem-visual.pv-paused .pv-wob { animation-play-state: paused; }
    @media (prefers-reduced-motion: reduce) {
      .pv-obj, .pv-wob { animation: none !important; }
      .pv-toggle { display: none; }
    }
    @media (max-width: 720px) {
      .pv-stage { max-width: 340px; height: 300px; }
      .pv-obj { transform-origin: 50% 50%; }
      .pv-o4 { width: 76px; } .pv-o3 { width: 66px; } .pv-o5 { width: 64px; }
      .pv-o2 { width: 62px; } .pv-o9 { width: 58px; } .pv-o7 { width: 56px; }
    }

    /* How it works */
    .steps-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 24px; margin-top: 48px; }
    .step { background: #fff; border: 1px solid var(--dt-border); border-radius: var(--dt-radius); padding: 32px; position: relative; border-bottom: 3px solid var(--dt-border); }
    .step-1 { border-bottom-color: #3b82f6; }
    .step-2 { border-bottom-color: #8b5cf6; }
    .step-3 { border-bottom-color: #14b8a6; }
    .step-4 { border-bottom-color: #f59e0b; }
    .step-num { width: 40px; height: 40px; display: flex; align-items: center; justify-content: center; border-radius: 50%; font-size: 0.85rem; font-weight: 700; margin-bottom: 18px; color: #fff; }
    .step-1 .step-num { background: #3b82f6; }
    .step-2 .step-num { background: #8b5cf6; }
    .step-3 .step-num { background: #14b8a6; }
    .step-4 .step-num { background: #f59e0b; }
    .step-icon { position: absolute; top: 28px; right: 28px; width: 22px; height: 22px; color: var(--dt-ink-muted); }
    .step-1 .step-icon { color: #3b82f6; }
    .step-2 .step-icon { color: #8b5cf6; }
    .step-3 .step-icon { color: #14b8a6; }
    .step-4 .step-icon { color: #f59e0b; }
    .step h3 { font-size: 1.2rem; font-weight: 700; margin-bottom: 10px; }
    .step p { font-size: 0.95rem; color: var(--dt-ink-secondary); line-height: 1.6; }
    .section-body { margin-top: 40px; }

    /* Attention */
    .attention { background: var(--dt-pale); text-align: center; }
    .attention .lead { margin: 0 auto 48px; }
    .attention-board { display: grid; grid-template-columns: repeat(4, 1fr); gap: 20px; text-align: left; }
    .attention-col { background: #fff; border: 1px solid var(--dt-border); border-radius: var(--dt-radius); padding: 20px; }
    .attention-title { font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; margin-bottom: 14px; padding-bottom: 10px; border-bottom: 2px solid var(--dt-border); }
    .attention-title.late { color: #b91c1c; border-color: #dc2626; }
    .attention-title.due { color: #1d4ed8; border-color: #3b82f6; }
    .attention-title.appt { color: #7c3aed; border-color: #8b5cf6; }
    .attention-title.ready { color: #15803d; border-color: #22c55e; }
    .attention-title.review { color: #b45309; border-color: #d97706; }

    /* Founder */
    .founder { background: #fff; }
    .founder-grid { display: grid; grid-template-columns: 0.45fr 0.55fr; gap: 64px; align-items: center; }
    .founder-card { background: var(--dt-warm); border: 1px solid var(--dt-border); border-radius: var(--dt-radius); padding: 24px; text-align: center; }
    .founder-portrait { width: 100%; height: auto; border-radius: 16px; margin-bottom: 18px; object-fit: cover; }
    .founder-initials { font-size: 4.5rem; font-weight: 700; letter-spacing: -0.04em; margin-bottom: 16px; }
    .founder-initials span { color: var(--dt-cyan); }
    .founder-name { font-size: 1.4rem; font-weight: 700; }
    .founder-role { font-size: 0.95rem; color: var(--dt-ink-muted); margin-top: 4px; }

    /* Pricing */
    .pricing { background: var(--dt-cream); }
    .pricing-intro { text-align: center; margin-bottom: 48px; }
    .pricing-intro .lead { margin: 0 auto; }
    .plans { display: grid; grid-template-columns: repeat(3, 1fr); gap: 24px; align-items: start; }
    .plan { background: #fff; border: 1px solid var(--dt-border); border-radius: var(--dt-radius); padding: 32px; display: flex; flex-direction: column; }
    .plan.featured { border: 2px solid var(--dt-blue); }
    .plan-popular { align-self: flex-start; font-size: 0.62rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; color: #fff; background: var(--dt-blue); padding: 5px 10px; border-radius: 100px; margin-bottom: 14px; }
    .plan-name { font-size: 1.25rem; font-weight: 700; margin-bottom: 8px; }
    .plan-price { font-size: 2.6rem; font-weight: 700; line-height: 1; margin-bottom: 6px; }
    .plan-price span { font-size: 1rem; font-weight: 500; color: var(--dt-ink-muted); margin-left: 4px; }
    .plan-annual { font-size: 0.9rem; color: var(--dt-ink-muted); margin-bottom: 20px; }
    .plan p { font-size: 0.95rem; color: var(--dt-ink-secondary); line-height: 1.55; margin-bottom: 18px; }
    .plan ul { list-style: none; flex: 1; }
    .plan li { font-size: 0.9rem; padding: 6px 0; padding-left: 20px; position: relative; }
    .plan li::before { content: '✓'; position: absolute; left: 0; color: var(--dt-blue); font-weight: 700; }
    .plan li.plan-soon { color: var(--dt-ink-muted); }
    .plan li.plan-soon::before { content: ''; }
    .plan-extra { margin-top: 18px; padding-top: 16px; border-top: 1px solid var(--dt-border); font-size: 0.85rem; color: var(--dt-ink-secondary); }

    /* Plan feature comparison */
    .plan-compare { margin-top: 56px; background: #fff; border: 1px solid var(--dt-border); border-radius: var(--dt-radius); box-shadow: var(--dt-shadow); padding: 32px 36px 24px; overflow-x: clip; }
    @supports not (overflow-x: clip) { .plan-compare { overflow-x: hidden; } }
    .plan-compare h3 { font-size: 1.4rem; font-weight: 700; margin: 0 0 6px; }
    .plan-compare-lead { font-size: 0.98rem; color: var(--dt-ink-secondary); margin: 0 0 22px; }
    .plan-compare-scroll { overflow-x: auto; -webkit-overflow-scrolling: touch; margin: 0 -36px; padding: 0 36px; }
    .plan-features { background: var(--dt-cream); }
    .plan-features .plan-compare { margin-top: 0; }
    .plan-table { width: 100%; min-width: 620px; border-collapse: collapse; font-size: 0.92rem; }
    .plan-table th, .plan-table td { padding: 11px 14px; text-align: center; vertical-align: middle; }
    .plan-table thead th { font-size: 0.78rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.07em; color: var(--dt-ink-secondary); border-bottom: 2px solid var(--dt-border); }
    .plan-table thead th.pf-first, .plan-table tbody th[scope="row"] { text-align: left; font-weight: 500; color: var(--dt-ink); }
    .plan-table thead th.pf-first { background: #fff; position: sticky; left: 0; z-index: 3; }
    .plan-table tbody th[scope="row"] { background: #fff; position: sticky; left: 0; z-index: 2; min-width: 200px; font-weight: 500; box-shadow: inset -1px 0 0 var(--dt-border); }
    .plan-table tbody td { border-bottom: 1px solid var(--dt-border); }
    .plan-table tbody tr:last-child th, .plan-table tbody tr:last-child td { border-bottom: none; }
    .plan-table tr.pf-cat th { text-align: left; background: var(--dt-pale); color: var(--dt-blue-dark); font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.09em; padding: 9px 14px; border-bottom: 1px solid var(--dt-border); }
    .pf-check { color: var(--dt-blue); font-weight: 700; font-size: 1rem; }
    .pf-dash { color: var(--dt-ink-muted); }
    .pf-text { font-size: 0.86rem; color: var(--dt-ink-secondary); }
    .pf-soon { font-size: 0.8rem; color: var(--dt-ink-muted); font-style: italic; }
    .pf-info { position: relative; display: inline-flex; align-items: center; justify-content: center; width: 18px; height: 18px; margin-left: 6px; border: 1px solid var(--dt-border); border-radius: 50%; background: #fff; color: var(--dt-ink-muted); font-size: 0.68rem; font-weight: 700; font-style: italic; cursor: help; padding: 0; vertical-align: 2px; }
    .pf-info:hover, .pf-info:focus-visible { border-color: var(--dt-blue); color: var(--dt-blue); outline: none; }
    .pf-tip { position: absolute; left: 0; bottom: calc(100% + 8px); width: 240px; padding: 10px 12px; background: var(--dt-ink); color: #fff; border-radius: var(--dt-radius-sm); font-size: 0.78rem; font-weight: 400; font-style: normal; line-height: 1.5; text-align: left; box-shadow: var(--dt-shadow); opacity: 0; visibility: hidden; transition: opacity 0.15s ease; z-index: 20; pointer-events: none; }
    .pf-info:hover .pf-tip, .pf-info:focus-within .pf-tip, .pf-info[aria-expanded="true"] .pf-tip { opacity: 1; visibility: visible; }
    .visually-hidden { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; border: 0; }

    /* Final CTA */
    .final-cta { text-align: center; background: var(--dt-warm); }
    .final-cta h2 { margin-bottom: 16px; }
    .final-cta .lead { margin: 0 auto 32px; }
    .final-cta .btn { margin: 0 6px; }

    /* Trust strip */
    .trust { padding: 32px 0; background: var(--dt-cream); border-top: 1px solid var(--dt-border); border-bottom: 1px solid var(--dt-border); }
    .trust-items { display: flex; flex-wrap: wrap; justify-content: center; gap: 12px 28px; font-size: 0.9rem; color: var(--dt-ink-secondary); font-weight: 500; }
    .trust-items span { display: inline-flex; align-items: center; gap: 8px; }
    .trust-items span::before { content: ''; width: 6px; height: 6px; border-radius: 50%; background: var(--dt-blue); }

    /* Footer */
    .footer { background: var(--dt-ink); color: #d1d5db; padding: 64px 0 32px; }
    .footer a { color: #9ca3af; }
    .footer a:hover { color: #fff; }
    .footer-grid { display: flex; justify-content: space-between; gap: 40px; flex-wrap: wrap; }
    .footer-brand img { height: 28px; margin-bottom: 14px; }
    .footer-brand p { font-size: 0.9rem; color: #9ca3af; max-width: 280px; }
    .footer-nav { display: flex; gap: 64px; }
    .footer-nav h4 { font-size: 0.7rem; text-transform: uppercase; letter-spacing: 0.08em; color: #9ca3af; margin-bottom: 14px; }
    .footer-nav a { display: block; font-size: 0.9rem; margin-bottom: 10px; }
    .footer-bottom { border-top: 1px solid #374151; padding-top: 24px; margin-top: 48px; display: flex; justify-content: space-between; flex-wrap: wrap; gap: 16px; font-size: 0.85rem; color: #9ca3af; }
    .footer-wordmark { display: inline-flex; align-items: center; gap: 0; font-size: 22px; font-weight: 700; text-decoration: none; line-height: 1.2; margin-bottom: 14px; }
    .footer-wordmark .denta { color: #fff; }
    .footer-wordmark .trak { color: var(--dt-cyan); }
    @media (max-width: 640px) { .footer-wordmark { font-size: 18px; } }

    @media (max-width: 900px) {
      .site-nav a:not(.nav-cta), .site-nav .nav-divider { display: none; }
      .site-nav { gap: 16px; }
      .founder-grid { grid-template-columns: 1fr; text-align: center; }
      .founder .lead { margin-left: auto; margin-right: auto; }
      .di-metrics, .di-charts, .di-split { grid-template-columns: 1fr; }
      .di-metric-value { font-size: 1.45rem; }
      .steps-grid { grid-template-columns: 1fr; }
      .attention-board { grid-template-columns: 1fr; }
      .plans { grid-template-columns: 1fr; max-width: 600px; margin: 0 auto; }
      .plan.featured { order: -1; }
    }

    @media (max-width: 480px) {
      .nav-collapsed { gap: 10px; }
    }

    /* Phone layout for the problem section: text first, then a compact
       two-column grid of source fragments with the consolidated case card
       spanning the full width beneath them. */
    @media (max-width: 767px) {
      .problem-grid { grid-template-columns: 1fr; text-align: center; gap: 28px; }
      .problem .lead { margin-left: auto; margin-right: auto; }
      .problem-visual {
        order: 0;
        min-height: auto;
        display: grid;
        grid-template-columns: repeat(2, 1fr);
        gap: 10px;
        place-items: stretch;
      }
      .problem-visual .fragment {
        position: relative;
        inset: auto !important;
        top: auto !important;
        left: auto !important;
        right: auto !important;
        bottom: auto !important;
        margin: 0;
        padding: 10px;
        max-width: none;
        width: auto;
        min-height: 70px;
        font-size: 0.75rem;
        display: flex;
        flex-direction: column;
        justify-content: center;
        align-items: flex-start;
      }
      .problem-visual .fragment strong { font-size: 0.78rem; }
      .problem-visual .fragment small { font-size: 0.65rem; line-height: 1.35; margin-top: 3px; }
      .problem-case {
        grid-column: 1 / -1;
        max-width: none;
        width: auto;
        padding: 16px;
      }
      .problem-case h3 { font-size: 1rem; }
      .problem-case p { font-size: 0.8rem; }
      .problem-connections { display: none; }
      .problem-visual.is-active .fragment,
      .problem-visual.is-converging .problem-case { transform: none !important; }
    }

    @media (max-width: 720px) {
      .section { padding: 72px 0; }
      .hero { padding: 120px 0 60px; }
      .hero h1 { font-size: clamp(1.85rem, 6.4vw, 2.2rem); }
      .hero .lead { font-size: 1rem; }
      .footer-nav { flex-direction: column; gap: 32px; }
      .board { grid-template-columns: repeat(3, 1fr); }
      .board-col:nth-child(n+4) { display: none; }
      .demo-list-row { grid-template-columns: 18px minmax(0,1.4fr) minmax(0,0.7fr) minmax(0,1fr); }
      .demo-list-row .optional { display: none; }
      .demo-list-detail { padding-left: 12px; }
      .footer-grid { flex-direction: column; }
    }

    /* ============================================================
       Scroll reveal and section animations (remaining landing sections)
       ============================================================ */

    /* Base transitions for hover on interactive cards */
    .step { transition: transform 0.25s ease, box-shadow 0.25s ease; }
    .step:hover {
      transform: translateY(-4px);
      box-shadow: 0 16px 40px -12px rgba(0,0,0,0.1);
    }

    .plan { transition: transform 0.25s ease, box-shadow 0.25s ease; }
    .plan:hover {
      transform: translateY(-4px);
      box-shadow: 0 18px 48px -12px rgba(0,0,0,0.12);
    }
    .plan.featured:hover {
      box-shadow: 0 18px 48px -12px rgba(0,0,0,0.12);
    }

    .founder-card { transition: transform 0.3s ease, box-shadow 0.3s ease; }
    .founder-card:hover {
      transform: translateY(-3px);
      box-shadow: 0 16px 40px -12px rgba(0,0,0,0.08);
    }

    /* Scroll reveal core */
    .reveal {
      opacity: 0;
      visibility: hidden;
      transform: translateY(20px);
      transition: opacity 0.8s cubic-bezier(0.22, 1, 0.36, 1),
                  transform 0.8s cubic-bezier(0.22, 1, 0.36, 1),
                  box-shadow 0.25s ease,
                  visibility 0s;
      will-change: opacity, transform;
    }
    .reveal-left { transform: translateX(-20px); }
    .reveal-right { transform: translateX(20px); }

    .reveal.is-revealed,
    .reveal-left.is-revealed,
    .reveal-right.is-revealed,
    .is-revealed {
      opacity: 1;
      visibility: visible;
      transform: none;
      will-change: auto;
    }

    /* Step icon animations (triggered after card reveal) */
    .step-icon { transform-origin: center; }
    .step-icon-animated .step-icon {
      animation-duration: 0.6s;
      animation-fill-mode: both;
    }
    .step-1.step-icon-animated .step-icon { animation-name: stepRefresh; }
    .step-2.step-icon-animated .step-icon { animation-name: stepPlus; }
    .step-3.step-icon-animated .step-icon { animation-name: stepChat; }
    .step-4.step-icon-animated .step-icon { animation-name: stepAlert; }

    @keyframes stepPlus {
      from { opacity: 0; transform: scale(0.6); }
      to { opacity: 1; transform: scale(1); }
    }
    @keyframes stepRefresh {
      from { transform: rotate(0deg); }
      to { transform: rotate(360deg); }
    }
    @keyframes stepChat {
      from { opacity: 0; transform: translateY(5px); }
      to { opacity: 1; transform: translateY(0); }
    }
    @keyframes stepAlert {
      0% { transform: scale(1); }
      50% { transform: scale(1.15); }
      100% { transform: scale(1); }
    }

    /* Product view status pulse */
    .status-pulse .case-flag { display: inline-block; animation: statusPulse 0.6s ease; }
    @keyframes statusPulse {
      0% { transform: scale(1); }
      50% { transform: scale(1.12); }
      100% { transform: scale(1); }
    }

    /* Pricing featured emphasis (applied after all three plans have revealed) */
    .plan.featured.is-featured-emphasized {
      box-shadow: 0 0 0 4px rgba(30,64,175,0.08), 0 18px 48px -12px rgba(0,0,0,0.12);
    }
    .plan.featured.is-featured-emphasized:hover {
      transform: translateY(-4px);
      box-shadow: 0 18px 48px -12px rgba(0,0,0,0.12);
    }

    /* Mobile and tablet reveal sizing */
    @media (max-width: 900px) {
      .reveal,
      .reveal-left,
      .reveal-right {
        transform: translateY(12px);
        transition: opacity 0.6s cubic-bezier(0.22, 1, 0.36, 1),
                    transform 0.6s cubic-bezier(0.22, 1, 0.36, 1),
                    box-shadow 0.25s ease,
                    visibility 0s;
      }
      .reveal.is-revealed,
      .reveal-left.is-revealed,
      .reveal-right.is-revealed,
      .is-revealed {
        transform: translateY(0);
      }
    }

    /* Homepage additions: Insights, Security, Mobile, demo CTA */
    .content-link { color: var(--dt-blue); font-weight: 600; text-decoration: underline; }
    .content-link:hover { color: var(--dt-blue-light); }
    .content-link:focus-visible { outline: 2px solid var(--dt-blue-light); outline-offset: 2px; }

    .hero-link { color: var(--dt-ink-secondary); font-weight: 500; text-decoration: underline; }
    .hero-link:hover { color: var(--dt-blue); }
    .hero-link:focus-visible { outline: 2px solid var(--dt-blue-light); outline-offset: 2px; }
    .trial-sep { color: var(--dt-ink-muted); margin: 0 6px; }

    .feature-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 20px; margin-top: 48px; }
    .feature-card { background: #fff; border: 1px solid var(--dt-border); border-radius: var(--dt-radius-sm); padding: 28px; transition: transform 0.2s ease, box-shadow 0.2s ease; }
    .feature-card:hover { transform: translateY(-3px); box-shadow: 0 12px 32px -12px rgba(0,0,0,0.08); }
    .feature-card h3 { font-size: 1.05rem; font-weight: 600; margin-bottom: 8px; color: var(--dt-ink); }
    .feature-card p { font-size: 0.95rem; color: var(--dt-ink-secondary); line-height: 1.6; margin: 0; }
    .insights .feature-card:nth-child(1) { border-top: 3px solid #3b82f6; }
    .insights .feature-card:nth-child(2) { border-top: 3px solid #8b5cf6; }
    .insights .feature-card:nth-child(3) { border-top: 3px solid #f59e0b; }
    .insights .feature-card:nth-child(4) { border-top: 3px solid #22c55e; }

    /* Already-tracking comparison: four question cards */
    .compare-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 24px; margin-top: 48px; }
    .compare-card { background: #fff; border: 1px solid var(--dt-border); border-radius: 14px; padding: 28px 26px; box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04); }
    .compare-card h3 { font-size: 1.05rem; font-weight: 700; margin: 0 0 10px; color: var(--dt-ink); line-height: 1.35; }
    .compare-card p { font-size: 0.92rem; color: var(--dt-ink-secondary); line-height: 1.6; margin: 0; }
    @media (max-width: 720px) {
      .compare-grid { grid-template-columns: 1fr; }
    }
    .section-note { font-size: 0.95rem; color: var(--dt-ink-muted); margin-top: 28px; }
    .section-cta { margin-top: 28px; }

    .security .lead { max-width: 760px; }
    .security-intro { text-align: center; margin-bottom: 48px; }
    .security-intro .lead { margin-left: auto; margin-right: auto; }
    .security-link { display: inline-flex; align-items: center; gap: 8px; margin-top: 14px; }
    .security-panel { background: linear-gradient(135deg, #0f172a 0%, #1e3a8a 100%); color: #fff; border-radius: 24px; padding: 40px 32px; box-shadow: 0 18px 50px -14px rgba(30,64,175,0.18); margin-bottom: 48px; }
    .security-panel-title { font-size: 1.25rem; font-weight: 700; text-align: center; margin-bottom: 36px; }
    .security-flow { display: flex; align-items: center; justify-content: center; gap: 10px; margin-bottom: 32px; }
    .security-stage { background: rgba(255,255,255,0.08); border: 1px solid rgba(255,255,255,0.12); border-radius: 18px; padding: 22px 16px; text-align: center; width: 170px; }
    .security-stage-icon { width: 44px; height: 44px; margin: 0 auto 12px; color: #93c5fd; }
    .security-stage-icon svg { width: 100%; height: 100%; }
    .security-stage-text { font-size: 0.84rem; font-weight: 600; line-height: 1.4; margin-bottom: 10px; color: #fff; }
    .security-stage-check { font-size: 1.1rem; color: #86efac; font-weight: 700; }
    .security-connector { width: 34px; height: 2px; background: rgba(255,255,255,0.25); }
    .security-trust { display: flex; justify-content: center; flex-wrap: wrap; gap: 10px 28px; font-size: 0.84rem; color: rgba(255,255,255,0.82); }
    .security-trust span { display: inline-flex; align-items: center; gap: 8px; }
    .security-trust span::before { content: ""; display: inline-block; width: 6px; height: 6px; border-radius: 50%; background: #60a5fa; }
    .security-cards { display: grid; grid-template-columns: 1fr 1fr; gap: 24px; }
    .security-card { background: #fff; border: 1px solid var(--dt-border); border-radius: 18px; padding: 28px; box-shadow: 0 2px 8px rgba(0,0,0,0.03); }
    .security-card h3 { font-size: 1.05rem; font-weight: 700; margin: 16px 0 8px; color: var(--dt-ink); }
    .security-card p { font-size: 0.95rem; color: var(--dt-ink-secondary); line-height: 1.55; margin: 0; }
    .security-card-icon { width: 48px; height: 48px; border-radius: 14px; display: flex; align-items: center; justify-content: center; }
    .security-card-icon svg { width: 26px; height: 26px; }
    .security-card:nth-child(1) .security-card-icon { background: #eff6ff; color: #1e40af; }
    .security-card:nth-child(2) .security-card-icon { background: #f0fdf4; color: #15803d; }
    .security-card:nth-child(3) .security-card-icon { background: #fff7ed; color: #c2410c; }
    .security-card:nth-child(4) .security-card-icon { background: #faf5ff; color: #7c3aed; }
    .security-card:nth-child(5) .security-card-icon { background: #fff1f2; color: #be123c; }
    .security-card:nth-child(3) .security-card-icon svg { color: #ea580c; }
    @media (max-width: 900px) {
      .security-panel { padding: 28px 20px; }
      .security-flow { flex-direction: column; }
      .security-stage { width: 100%; max-width: 280px; }
      .security-connector { width: 2px; height: 20px; }
      .security-cards { grid-template-columns: 1fr; }
    }
    @media (max-width: 640px) {
      .security-intro { margin-bottom: 36px; }
      .security-panel { padding: 24px 18px; border-radius: 18px; }
      .security-panel-title { font-size: 1.05rem; margin-bottom: 24px; }
      .security-stage { padding: 16px 12px; }
      .security-stage-icon { width: 36px; height: 36px; }
      .security-stage-text { font-size: 0.78rem; }
      .security-trust { flex-direction: column; align-items: flex-start; gap: 8px; }
      .security-card { padding: 20px; }
    }

    .mobile-grid { display: grid; grid-template-columns: 0.42fr 0.58fr; gap: 64px; align-items: center; margin-top: 48px; }
    .phone-frame { width: 280px; height: 560px; border: 12px solid var(--dt-ink); border-radius: 36px; background: #fff; position: relative; overflow: hidden; margin: 0 auto; box-shadow: var(--dt-shadow); }
    .phone-notch { position: absolute; top: 0; left: 50%; transform: translateX(-50%); width: 110px; height: 22px; background: var(--dt-ink); border-bottom-left-radius: 12px; border-bottom-right-radius: 12px; z-index: 2; }
    .phone-screen { height: 100%; padding: 30px 14px 18px; overflow: hidden; display: flex; flex-direction: column; }
    .phone-header { display: flex; align-items: center; justify-content: space-between; padding-bottom: 10px; border-bottom: 1px solid var(--dt-border); margin-bottom: 10px; font-size: 0.65rem; color: var(--dt-ink-muted); }
    .phone-logo { font-weight: 700; color: var(--dt-ink); }
    .phone-board { display: flex; gap: 10px; overflow: hidden; flex: 1; }
    .phone-col { flex: 0 0 85%; border-top: 3px solid #3b82f6; background: #fafafa; border-radius: 10px; padding: 10px; }
    .phone-col.next { border-top-color: #8b5cf6; }
    .phone-stage { font-size: 0.55rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--dt-ink-muted); padding: 6px 0; border-bottom: 1px solid var(--dt-border); margin-bottom: 8px; }
    .phone-card { background: #fff; border: 1px solid var(--dt-border); border-radius: 8px; padding: 8px; margin-bottom: 6px; box-shadow: 0 1px 2px rgba(0,0,0,0.04); }
    .phone-card h4 { font-size: 0.75rem; font-weight: 700; margin-bottom: 2px; }
    .phone-type { font-size: 0.6rem; color: var(--dt-ink-muted); margin-bottom: 6px; }
    .phone-flag { display: inline-block; padding: 2px 5px; font-size: 0.5rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.03em; border-radius: 999px; }
    .phone-flag.due { color: #1d4ed8; background: #eff6ff; }
    .phone-flag.late { color: #b91c1c; background: #fee2e2; }

    .mobile-features { list-style: none; display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
    .mobile-features li strong { display: block; font-size: 1rem; color: var(--dt-ink); margin-bottom: 4px; }
    .mobile-features li p { font-size: 0.9rem; color: var(--dt-ink-secondary); line-height: 1.55; margin: 0; }
    .mobile-note { font-size: 0.9rem; color: var(--dt-ink-muted); margin-top: 24px; }

    .cta-signin { font-size: 0.95rem; color: var(--dt-ink-secondary); margin-top: 18px; }
    .cta-signin a { color: var(--dt-ink-secondary); text-decoration: underline; }
    .cta-signin a:hover { color: var(--dt-blue); }
    .cta-signin a:focus-visible { outline: 2px solid var(--dt-blue-light); outline-offset: 2px; }

    a:focus-visible, button:focus-visible, .btn:focus-visible { outline: 2px solid var(--dt-blue-light); outline-offset: 2px; }

    @media (max-width: 900px) {
      .mobile-grid { grid-template-columns: 1fr; text-align: center; }
      .mobile-features { text-align: left; }
      .phone-frame { margin-bottom: 32px; }
    }
    @media (max-width: 720px) {
      .mobile-features { grid-template-columns: 1fr; }
      .feature-grid { grid-template-columns: 1fr; }
      .hero-actions .btn { width: 100%; justify-content: center; }
    }

    .pricing-trial-note { font-size: 0.95rem; font-weight: 600; color: var(--dt-blue); margin: 8px auto 0; }
    .pricing-transparency { font-size: 0.98rem; color: var(--dt-ink-secondary); max-width: 760px; margin: 20px auto 0; line-height: 1.6; }
    .pricing-transparency strong { display: block; font-size: 1.1rem; color: var(--dt-ink); margin-bottom: 6px; }

    .cta-note { font-size: 0.95rem; color: var(--dt-ink-muted); margin-top: 14px; }
    .market-note { font-size: 0.95rem; color: var(--dt-ink-muted); margin: 14px auto 0; max-width: 640px; }

    /* Insights section: two-column layout and snapshot */
    .insights-grid { display: grid; grid-template-columns: 0.46fr 0.54fr; gap: 56px; align-items: start; }
    .insights-copy .eyebrow { text-align: left; }
    .insights-copy h2 { margin-bottom: 16px; }
    .insights-copy .lead { margin: 0 0 18px 0; max-width: 460px; }
    .insights-callouts { list-style: none; margin: 24px 0 0; padding: 0; }
    .insights-callouts li { position: relative; padding-left: 28px; margin-bottom: 18px; font-size: 0.96rem; color: var(--dt-ink-secondary); line-height: 1.55; }
    .insights-callouts li strong { display: block; color: var(--dt-ink); font-weight: 600; margin-bottom: 4px; }
    .insights-callouts li::before { content: ""; position: absolute; left: 0; top: 6px; width: 10px; height: 10px; border-radius: 50%; background: var(--dt-blue); }
    .insights-copy .section-note { text-align: left; margin: 22px 0 0 0; max-width: 460px; }
    .insights-copy .section-note + .section-note { margin-top: 10px; }

    .insights-snapshot { background: #fff; border: 1px solid var(--dt-border); border-radius: 16px; padding: 22px; box-shadow: 0 8px 24px -12px rgba(0,0,0,0.08); overflow: hidden; }
    .is-header { margin-bottom: 14px; }
    .is-header h3 { font-size: 1.1rem; font-weight: 700; color: var(--dt-ink); margin-bottom: 2px; }
    .is-header p { font-size: 0.75rem; color: var(--dt-ink-muted); }
    .is-metrics { grid-template-columns: repeat(2, 1fr); gap: 10px; margin-bottom: 14px; }
    .is-metrics .di-metric { padding: 12px; border-radius: 12px; }
    .is-metrics .di-metric-value { font-size: 1.4rem; margin-bottom: 4px; }
    .is-charts { grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 14px; }
    .is-charts .di-chart { padding: 12px; border-radius: 12px; }
    .is-charts .di-chart-title { font-size: 0.78rem; margin-bottom: 8px; }
    .is-charts .di-donut { height: 110px; }
    .is-charts .di-line-chart { height: 110px; }
    .is-lab { padding: 12px; margin-bottom: 12px; }
    .is-lab .di-kpi-value { font-size: 1.5rem; color: var(--dt-ink); }
    .is-smart { padding: 12px; border-left-width: 3px; border-radius: 12px; }
    .is-smart .di-smart-icon { width: 30px; height: 30px; }
    .is-smart .di-smart-icon svg { width: 16px; height: 16px; }
    .is-smart h4 { font-size: 0.78rem; }
    .is-smart p { font-size: 0.72rem; }

    @media (max-width: 900px) {
      .insights-grid { grid-template-columns: 1fr; }
      .insights-snapshot { margin-top: 40px; }
      .is-metrics { grid-template-columns: repeat(2, 1fr); }
    }
    @media (max-width: 720px) {
      .insights-grid { gap: 40px; }
      .is-charts { grid-template-columns: 1fr; }
      .insights-snapshot { padding: 16px; }
    }
    @media (max-width: 360px) {
      .is-metrics { grid-template-columns: 1fr; }
    }

    /* Collaboration: comment thread mockup */
    .collab { background: #fff; }
    .collab-grid, .ask-grid { display: grid; grid-template-columns: 0.46fr 0.54fr; gap: 56px; align-items: center; }
    .ct-panel { background: #fff; border: 1px solid var(--dt-border); border-radius: 16px; box-shadow: 0 8px 24px -12px rgba(0,0,0,0.08); overflow: hidden; }
    .ct-head { display: flex; align-items: center; justify-content: space-between; padding: 14px 18px; border-bottom: 1px solid var(--dt-border); background: var(--dt-warm); }
    .ct-head strong { font-size: 0.85rem; color: var(--dt-ink); }
    .ct-head span { font-size: 0.7rem; color: var(--dt-ink-muted); }
    .ct-comment { display: flex; gap: 12px; padding: 14px 18px; border-bottom: 1px solid var(--dt-border); }
    .ct-avatar { width: 32px; height: 32px; border-radius: 50%; background: var(--dt-blue); color: #fff; font-size: 0.62rem; font-weight: 700; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .ct-avatar.alt { background: #14b8a6; }
    .ct-meta { font-size: 0.68rem; color: var(--dt-ink-muted); margin-bottom: 3px; }
    .ct-meta strong { color: var(--dt-ink); font-weight: 600; }
    .ct-body p { font-size: 0.82rem; color: var(--dt-ink-secondary); line-height: 1.5; margin: 0; }
    .ct-mention { color: var(--dt-blue); font-weight: 600; }
    .ct-attach { display: inline-flex; align-items: center; gap: 6px; margin-top: 8px; padding: 4px 10px; background: var(--dt-pale); border: 1px solid var(--dt-border); border-radius: 999px; font-size: 0.68rem; color: var(--dt-ink-secondary); }
    .ct-attach svg { width: 12px; height: 12px; color: var(--dt-ink-muted); }
    .ct-activity { display: flex; align-items: center; gap: 8px; padding: 12px 18px; font-size: 0.72rem; color: var(--dt-ink-muted); background: #fafbfc; }
    .ct-activity svg { width: 13px; height: 13px; flex-shrink: 0; }
    .ct-composer { display: flex; align-items: center; gap: 8px; padding: 12px 18px; border-top: 1px solid var(--dt-border); font-size: 0.74rem; color: var(--dt-ink-muted); }

    /* Ask DentaTrak: chat mockup */
    .ask { background: var(--dt-pale); }
    .ask-panel { background: #fff; border: 1px solid var(--dt-border); border-radius: 16px; box-shadow: 0 8px 24px -12px rgba(0,0,0,0.08); overflow: hidden; }
    .ask-head { display: flex; align-items: center; justify-content: space-between; padding: 14px 18px; border-bottom: 1px solid var(--dt-border); background: var(--dt-warm); }
    .ask-head strong { font-size: 0.85rem; color: var(--dt-ink); }
    .ask-head kbd { font-size: 0.62rem; font-weight: 600; color: var(--dt-ink-muted); background: #fff; border: 1px solid var(--dt-border); border-radius: 6px; padding: 2px 7px; font-family: inherit; }
    .ask-body { padding: 16px 18px; display: flex; flex-direction: column; gap: 10px; }
    .ask-msg { max-width: 82%; padding: 9px 13px; border-radius: 14px; font-size: 0.8rem; line-height: 1.5; }
    .ask-msg.user { align-self: flex-end; background: var(--dt-blue); color: #fff; border-bottom-right-radius: 4px; }
    .ask-msg.ai { align-self: flex-start; background: var(--dt-warm); border: 1px solid var(--dt-border); color: var(--dt-ink-secondary); border-bottom-left-radius: 4px; }
    .ask-msg.ai strong { color: var(--dt-ink); }
    .ask-input { display: flex; align-items: center; gap: 8px; margin: 0 18px 16px; padding: 9px 12px; border: 1px solid var(--dt-border); border-radius: 10px; font-size: 0.74rem; color: var(--dt-ink-muted); background: #fafbfc; }

    /* Open Dental: compact integration flow */
    .pms { background: #fff; }
    .pms-inner { max-width: 780px; margin: 0 auto; text-align: center; }
    .pms-inner .lead { margin: 0 auto 40px; }
    .pms-flow { display: flex; align-items: center; justify-content: center; gap: 28px; margin: 0 auto 36px; max-width: 860px; }
    .pms-flow-col { display: flex; flex-direction: column; gap: 12px; text-align: left; min-width: 200px; }
    .pms-flow-label { font-size: 0.64rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; color: var(--dt-ink-muted); margin-bottom: 2px; }
    .pms-flow-item { display: flex; align-items: center; gap: 10px; background: #fff; border: 1px solid var(--dt-border); border-radius: 12px; padding: 10px 12px; box-shadow: 0 4px 14px -8px rgba(0,0,0,0.08); }
    .pms-flow-item strong { display: block; font-size: 0.8rem; color: var(--dt-ink); }
    .pms-flow-item div span { display: block; font-size: 0.68rem; color: var(--dt-ink-muted); line-height: 1.35; }
    .pms-ico { flex-shrink: 0; width: 30px; height: 30px; border-radius: 8px; background: var(--dt-pale); color: var(--dt-blue); display: inline-flex; align-items: center; justify-content: center; }
    .pms-ico svg { width: 17px; height: 17px; }
    .pms-ico-lg { width: 44px; height: 44px; border-radius: 12px; background: #fff; border: 1px solid var(--dt-border); }
    .pms-ico-lg img { width: 30px; height: auto; }
    .pms-flow-arrow { color: var(--dt-blue); font-size: 1.4rem; flex-shrink: 0; }
    .pms-flow-hub { display: flex; flex-direction: column; align-items: center; gap: 4px; background: var(--dt-ink); color: #fff; border-radius: 16px; padding: 18px 22px; min-width: 150px; text-align: center; }
    .pms-flow-hub strong { font-size: 0.95rem; }
    .pms-flow-hub > span:not(.pms-ico) { font-size: 0.68rem; color: #cbd5e1; }
    .pms-card { background: #fff; border: 1px solid var(--dt-border); border-radius: 14px; padding: 16px 18px; text-align: left; min-width: 230px; box-shadow: 0 4px 14px -8px rgba(0,0,0,0.08); }
    .pms-card-label { font-size: 0.64rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; color: var(--dt-ink-muted); margin-bottom: 8px; }
    .pms-card h4 { font-size: 0.9rem; font-weight: 700; color: var(--dt-ink); margin: 0 0 4px; }
    .pms-card p { font-size: 0.74rem; color: var(--dt-ink-secondary); margin: 0; line-height: 1.5; }
    .pms-arrow { color: var(--dt-blue); flex-shrink: 0; }
    .pms-arrow svg { width: 30px; height: 30px; }
    .pms-cards { display: flex; gap: 20px; justify-content: center; align-items: stretch; text-align: left; }
    .pms-cards .pms-card { flex: 1 1 0; max-width: 340px; }
    .pms-note { font-size: 0.78rem; color: var(--dt-ink-muted); margin: 22px 0 0; }
    .pms-plan-note { font-size: 0.72rem; color: var(--dt-ink-secondary); margin: 6px 0 0; }

    /* Languages */
    .langs { background: var(--dt-cream); text-align: center; }
    .langs .lead { margin: 0 auto 36px; }
    .lang-grid { display: flex; flex-wrap: wrap; justify-content: center; gap: 10px; max-width: 760px; margin: 0 auto; }
    .lang-chip { display: inline-flex; align-items: center; gap: 8px; padding: 8px 16px 8px 10px; background: #fff; border: 1px solid var(--dt-border); border-radius: 999px; font-size: 0.88rem; font-weight: 500; color: var(--dt-ink-secondary); }
    .lang-flag { width: 22px; height: 22px; border-radius: 4px; overflow: hidden; flex-shrink: 0; box-shadow: 0 0 0 1px rgba(0,0,0,0.08); }
    .lang-flag svg { display: block; width: 100%; height: 100%; }
    .lang-note { margin-top: 30px; font-size: 0.88rem; color: var(--dt-ink-muted); max-width: 620px; margin-left: auto; margin-right: auto; }

    @media (max-width: 900px) {
      .collab-grid, .ask-grid { grid-template-columns: 1fr; }
      .pms-flow { flex-direction: column; gap: 14px; }
      .pms-flow-col { min-width: 0; width: 100%; max-width: 340px; }
      .pms-flow-arrow { transform: rotate(90deg); }
      .pms-cards { flex-direction: column; }
      .pms-cards .pms-card { max-width: 340px; margin: 0 auto; width: 100%; }
    }
    @media (max-width: 720px) {
      .collab-grid, .ask-grid { gap: 40px; }
      .pms-card { min-width: 0; width: 100%; max-width: 340px; }
    }

    /* Mobile browser: dark product section */
    .mobile-dark { background: var(--dt-ink); color: #fff; }
    .mobile-dark .eyebrow { color: #60a5fa; }
    .mobile-dark h2 { color: #fff; }
    .mobile-dark .lead { color: rgba(255,255,255,0.75); margin: 0 0 24px 0; max-width: 420px; }
    .mobile-showcase { display: grid; grid-template-columns: 0.42fr 0.58fr; gap: 60px; align-items: center; }
    .mobile-copy .eyebrow { text-align: left; margin-bottom: 14px; }
    .mobile-copy h2 { margin-bottom: 16px; }
    .mobile-callouts { list-style: none; margin: 0 0 24px; padding: 0; }
    .mobile-callouts li { position: relative; padding-left: 32px; margin-bottom: 16px; font-size: 0.95rem; color: rgba(255,255,255,0.78); line-height: 1.55; }
    .mobile-callouts li strong { display: block; color: #fff; font-weight: 600; margin-bottom: 3px; }
    .mobile-callouts li::before { content: ""; position: absolute; left: 0; top: 5px; width: 20px; height: 20px; border-radius: 50%; background: var(--dt-blue); }
    .mobile-note { display: inline-flex; align-items: center; gap: 8px; font-size: 0.86rem; color: rgba(255,255,255,0.75); margin: 0; }
    .mobile-note svg { width: 18px; height: 18px; color: #60a5fa; flex-shrink: 0; }
    .mobile-phones { position: relative; min-height: 640px; display: flex; align-items: center; justify-content: center; background: radial-gradient(circle at 50% 45%, rgba(37,99,235,0.16) 0%, rgba(15,23,42,0) 65%); background-size: 520px 520px; background-repeat: no-repeat; background-position: center; }
    .m-device { background: #fff; border: 14px solid #0f172a; border-radius: 42px; box-shadow: 0 28px 60px -12px rgba(0,0,0,0.5); overflow: hidden; position: relative; box-sizing: border-box; z-index: 2; }
    .m-notch { position: absolute; top: 0; left: 50%; transform: translateX(-50%); width: 110px; height: 24px; background: #0f172a; border-bottom-left-radius: 14px; border-bottom-right-radius: 14px; z-index: 2; }
    .m-screen { height: 100%; padding: 44px 14px 16px; display: flex; flex-direction: column; color: var(--dt-ink); overflow: hidden; box-sizing: border-box; }
    .m-device-primary { width: 320px; height: 660px; z-index: 2; }
    .m-device-secondary { width: 280px; height: 580px; position: absolute; right: -20px; bottom: 10px; z-index: 1; transform: rotate(2deg); }
    .m-appbar { display: flex; align-items: center; justify-content: space-between; padding-bottom: 8px; border-bottom: 1px solid var(--dt-border); margin-bottom: 10px; font-size: 0.7rem; }
    .m-appbar-left { display: flex; align-items: center; }
    .m-appbar-logo { font-weight: 700; color: var(--dt-ink); font-size: 0.78rem; }
    .m-appbar-right { display: flex; align-items: center; gap: 10px; }
    .m-bell { width: 18px; height: 18px; color: var(--dt-ink-muted); display: flex; align-items: center; }
    .m-bell svg { width: 100%; height: 100%; }
    .m-appbar-practice { color: var(--dt-ink-muted); padding: 3px 8px; background: #f3f4f6; border-radius: 100px; font-size: 0.6rem; }
    .m-searchbar { display: flex; align-items: center; gap: 8px; background: #f3f4f6; border-radius: 10px; padding: 6px 10px; margin-bottom: 10px; }
    .m-searchbar input { flex: 1; border: none; background: transparent; font: inherit; font-size: 0.75rem; color: var(--dt-ink); outline: none; }
    .m-searchbar input::placeholder { color: var(--dt-ink-muted); }
    .m-search-icon, .m-filter-icon { width: 16px; height: 16px; color: var(--dt-ink-muted); display: flex; align-items: center; }
    .m-kanban-nav { display: flex; align-items: center; gap: 8px; margin-bottom: 10px; }
    .m-kanban-nav select { flex: 1; border: 1px solid var(--dt-border); border-radius: 8px; padding: 6px 8px; background: #fff; font-size: 0.75rem; font-family: inherit; color: var(--dt-ink); }
    .m-kanban-prev, .m-kanban-next { width: 26px; height: 26px; border: 1px solid var(--dt-border); background: #fff; border-radius: 8px; color: var(--dt-ink-muted); font-size: 1rem; display: flex; align-items: center; justify-content: center; cursor: pointer; }
    .m-kanban-next { color: var(--dt-blue); }
    .m-kanban-prev:disabled { opacity: 0.45; }
    .m-board { flex: 1; overflow: hidden; position: relative; }
    .m-board-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px; }
    .m-board-title { font-size: 0.75rem; font-weight: 700; color: var(--dt-ink); }
    .m-board-count { font-size: 0.7rem; font-weight: 600; color: #fff; background: var(--dt-ink); padding: 1px 6px; border-radius: 100px; }
    .m-board-cards { overflow: hidden; }
    .m-case-card { background: #fff; border: 1px solid var(--dt-border); border-radius: 12px; padding: 10px; margin-bottom: 8px; box-shadow: 0 1px 2px rgba(0,0,0,0.04); }
    .m-case-top { display: flex; align-items: flex-start; justify-content: space-between; margin-bottom: 6px; }
    .m-case-top h4 { font-size: 0.78rem; font-weight: 700; color: var(--dt-ink); margin: 0 0 2px 0; }
    .m-case-sub { display: block; font-size: 0.6rem; color: var(--dt-ink-muted); }
    .m-case-details { display: flex; gap: 12px; font-size: 0.6rem; color: var(--dt-ink-secondary); margin-bottom: 4px; }
    .m-case-details strong { color: var(--dt-ink); font-weight: 600; }
    .m-case-appt { font-size: 0.6rem; color: var(--dt-ink-muted); padding-top: 4px; border-top: 1px dashed var(--dt-border); margin-top: 4px; }
    .m-case-flag { display: inline-block; padding: 2px 5px; font-size: 0.5rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.03em; border-radius: 100px; }
    .m-case-flag.due { color: #1d4ed8; background: #eff6ff; }
    .m-case-flag.late { color: #b91c1c; background: #fee2e2; }
    .m-case-flag.appt { color: #7c3aed; background: #ede9fe; }
    .m-case-flag.ready { color: #15803d; background: #dcfce7; }
    .m-column-peek { position: absolute; right: -12px; top: 80px; bottom: 80px; width: 24px; display: flex; align-items: center; justify-content: center; pointer-events: none; z-index: 3; }
    .m-peek-col { width: 14px; height: 70%; background: linear-gradient(to bottom, rgba(243,244,246,0.9), rgba(229,231,235,0.6)); border-radius: 8px; box-shadow: -2px 0 6px rgba(0,0,0,0.05); }
    .m-modal-header { display: flex; align-items: center; justify-content: space-between; padding-bottom: 10px; border-bottom: 1px solid var(--dt-border); margin-bottom: 10px; }
    .m-modal-title { font-weight: 700; color: var(--dt-ink); font-size: 0.8rem; }
    .m-modal-back, .m-modal-actions { color: var(--dt-ink-muted); font-size: 1rem; }
    .m-modal-tabs { display: flex; gap: 6px; margin-bottom: 10px; border-bottom: 1px solid var(--dt-border); padding-bottom: 6px; }
    .m-modal-tab { font-size: 0.7rem; font-weight: 600; color: var(--dt-ink-muted); padding: 4px 8px; border-radius: 6px; }
    .m-modal-tab.active { color: var(--dt-ink); background: #f3f4f6; }
    .m-section-nav { margin-bottom: 10px; }
    .m-section-nav select { width: 100%; padding: 6px 8px; border-radius: 8px; border: 1px solid var(--dt-border); background: #fff; font-size: 0.7rem; font-family: inherit; color: var(--dt-ink); }
    .m-modal-summary { background: #f9fafb; border-radius: 12px; padding: 12px; margin-bottom: 10px; }
    .m-modal-patient { font-size: 0.9rem; font-weight: 700; color: var(--dt-ink); margin-bottom: 2px; }
    .m-modal-meta { font-size: 0.62rem; color: var(--dt-ink-muted); margin-bottom: 8px; }
    .m-patient-status { display: inline-block; font-size: 0.55rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.03em; border-radius: 100px; padding: 2px 5px; }
    .m-patient-status.due { color: #1d4ed8; background: #eff6ff; }
    .m-patient-status.appt { color: #7c3aed; background: #ede9fe; }
    .m-patient-status.late { color: #b91c1c; background: #fee2e2; }
    .m-patient-status.ready { color: #15803d; background: #dcfce7; }
    .m-modal-body { flex: 1; overflow-y: auto; font-size: 0.7rem; }
    .m-field-row { display: flex; justify-content: space-between; padding: 5px 0; border-bottom: 1px solid #f3f4f6; }
    .m-field-label { color: var(--dt-ink-muted); }
    .m-field-value { font-weight: 500; color: var(--dt-ink); }
    .m-detail-block { margin-top: 9px; }
    .m-block-label { font-size: 0.62rem; color: var(--dt-ink-muted); text-transform: uppercase; letter-spacing: 0.03em; margin-bottom: 4px; }
    .m-detail-block p { margin: 0 0 6px; color: var(--dt-ink-secondary); line-height: 1.4; }
    .m-attachment-row { display: flex; align-items: center; justify-content: space-between; }
    .m-attachment { display: inline-block; background: #eff6ff; color: #1e40af; font-size: 0.6rem; font-weight: 600; padding: 4px 8px; border-radius: 6px; }
    .m-attachment-label { font-size: 0.6rem; color: var(--dt-ink-muted); }
    .m-modal-footer { padding-top: 10px; border-top: 1px solid var(--dt-border); margin-top: auto; }
    .m-save-btn { width: 100%; background: var(--dt-blue); color: #fff; border: none; border-radius: 10px; padding: 10px; font-size: 0.75rem; font-weight: 600; cursor: pointer; }

    @media (max-width: 1220px) {
      .m-device-secondary { right: 10px; }
    }
    @media (max-width: 900px) {
      .mobile-showcase { grid-template-columns: 1fr; text-align: center; }
      .mobile-phones { min-height: 560px; margin-top: 48px; }
      .m-device-secondary { right: auto; left: 52%; bottom: 10px; top: auto; transform: rotate(2deg); }
      .m-device-primary { margin: 0 auto; }
      .mobile-copy .lead { margin-left: auto; margin-right: auto; }
      .mobile-callouts { text-align: left; max-width: 500px; margin-left: auto; margin-right: auto; }
      .mobile-note { justify-content: center; }
    }
    @media (max-width: 720px) {
      .m-device-secondary { display: none; }
      .m-device-primary { width: 280px; height: 580px; }
      .mobile-phones { min-height: auto; }
    }
    @media (max-width: 390px) {
      .m-device-primary { width: 260px; height: 540px; }
    }
    @media (max-width: 360px) {
      .m-device-primary { width: 240px; height: 500px; }
      .m-case-card { padding: 8px; margin-bottom: 6px; }
      .m-case-top h4 { font-size: 0.72rem; }
      .m-case-sub { font-size: 0.55rem; }
      .m-case-details { gap: 8px; font-size: 0.55rem; }
      .m-case-flag { font-size: 0.45rem; padding: 2px 4px; }
    }

    /* Demo request modal */
    .demo-field { display: flex; flex-direction: column; }
    .demo-field-wide { grid-column: 1 / -1; }
    .demo-field label { font-size: 0.8rem; font-weight: 600; margin-bottom: 5px; color: var(--dt-ink); }
    .demo-field label span[aria-label="required"] { color: #dc2626; }
    .demo-field input, .demo-field textarea, .demo-field select { font: inherit; padding: 10px 12px; border: 1px solid var(--dt-border); border-radius: 10px; font-size: 0.95rem; background: #fff; color: var(--dt-ink); }
    .demo-field input:focus, .demo-field textarea:focus, .demo-field select:focus { outline: 2px solid var(--dt-blue-light); border-color: var(--dt-blue-light); }
    .demo-field.is-invalid input, .demo-field.is-invalid textarea, .demo-field.is-invalid select { border-color: #dc2626; }
    .demo-field.is-invalid label { color: #dc2626; }
    .hp { display: none; }
    @media (max-width: 600px) {
    }

    /* Reduced motion: show everything immediately, no movement/animation */
    @media (prefers-reduced-motion: reduce) {
      .reveal, .reveal-left, .reveal-right,
      .reveal.is-revealed, .reveal-left.is-revealed, .reveal-right.is-revealed,
      .is-revealed {
        opacity: 1 !important;
        visibility: visible !important;
        transform: none !important;
        transition: none !important;
        animation: none !important;
        will-change: auto !important;
      }
      .step-icon-animated .step-icon,
      .status-pulse .case-flag,
      .plan.featured.is-featured-emphasized {
        animation: none !important;
        transform: none !important;
        box-shadow: none !important;
      }
      html { scroll-behavior: auto; }
    }
    /* How-it-works walkthrough */
    .hw-walk { display: grid; grid-template-columns: 230px 1fr; gap: 36px; margin-top: 40px; text-align: left; }
    .hw-steps { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 4px; }
    .hw-step { display: flex; align-items: center; gap: 10px; width: 100%; padding: 9px 12px; border: 1px solid transparent; border-radius: 10px; background: none; cursor: pointer; font-size: 0.82rem; color: var(--dt-ink-secondary); text-align: left; }
    .hw-step:hover { background: var(--dt-warm); }
    .hw-step[aria-selected="true"] { background: #eef4fb; border-color: var(--dt-border); color: var(--dt-ink); font-weight: 600; }
    .hw-step:focus-visible { outline: 2px solid var(--dt-blue); outline-offset: 2px; }
    .hw-step-num { width: 22px; height: 22px; border-radius: 50%; background: var(--dt-blue); color: #fff; font-size: 0.68rem; font-weight: 700; display: grid; place-items: center; flex-shrink: 0; }
    .hw-main { min-width: 0; }
    .hw-scene-title { font-size: 1.15rem; color: var(--dt-ink); margin: 0 0 4px; }
    .hw-scene-copy { font-size: 0.85rem; color: var(--dt-ink-secondary); margin: 0 0 14px; }
    .hw-stage { position: relative; background: #fff; border: 1px solid var(--dt-border); border-radius: 18px; padding: 20px; height: 360px; overflow: hidden; box-shadow: var(--dt-shadow); }
    .hw-scene { --hwk: 0.5615795; position: absolute; inset: 20px; opacity: 0; transition: opacity calc(0.45s * var(--hwk)) ease; pointer-events: none; overflow: hidden; }
    .hw-scene.hw-active { opacity: 1; pointer-events: auto; }
    .hw-paused .hw-scene *, .hw-paused .hw-cursor { animation-play-state: paused !important; }
    .hw-cursor { position: absolute; left: 0; top: 0; width: 18px; height: 18px; z-index: 6; pointer-events: none; opacity: 0;
      transform: translate(-2px, -2px); filter: drop-shadow(0 2px 3px rgba(0,0,0,0.35)); }
    /* SCENE 1 */
    .hw1-board { display: flex; gap: 12px; height: 78%; }
    .hw1-col { flex: 1; min-width: 0; background: var(--dt-warm); border: 1.5px solid var(--dt-border); border-radius: 12px; padding: 10px; overflow: hidden; }
    .hw1-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 9px; }
    .hw1-name { font-size: 0.78rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.05em; color: var(--dt-ink-secondary); position: relative; }
    .hw1-name-new i { font-style: normal; display: block; }
    .hw1-name-new .hw1-n0 { position: absolute; left: 0; top: 0; }
    .hw1-name-new .hw1-n1 { color: var(--dt-ink); background: #fef3c7; border-radius: 4px; padding: 0 4px; opacity: 0; }
    .hw1-edit { font-size: 0.75rem; color: var(--dt-ink-muted); }
    .hw1-card { background: #fff; border: 1.5px solid var(--dt-border); border-left: 4px solid var(--dt-blue); border-radius: 9px; padding: 9px 11px; font-size: 0.85rem; font-weight: 700; color: var(--dt-ink); margin-bottom: 8px; box-shadow: 0 3px 8px -3px rgba(30,58,95,0.15); }
    .hw1-card-ghost { border-left-color: var(--dt-border); color: var(--dt-ink-muted); font-weight: 400; }
    .hw1-qc { flex: 0.001 1 0; opacity: 0; padding: 0; border-width: 0; min-width: 0; }
    .hw1-qcname { color: #0ea5a8; opacity: 0; }
    .hw1-addbtn { position: absolute; right: 24px; bottom: 16px; background: var(--dt-blue); color: #fff; border-radius: 10px; padding: 10px 18px; font-size: 0.85rem; font-weight: 700; box-shadow: 0 6px 16px -6px rgba(37,99,235,0.5); }
    .hw1-cap { position: absolute; left: 24px; bottom: 18px; font-size: 0.95rem; font-weight: 600; color: var(--dt-ink); opacity: 0; }
    .hw-anim .hw1-addbtn { animation: hw1-btnpulse calc(0.8s * var(--hwk)) ease calc(1.2s * var(--hwk)) 2; }
    @keyframes hw1-btnpulse { 50% { box-shadow: 0 0 0 6px rgba(37,99,235,0.35); } }
    .hw-anim .hw1-qc { animation: hw1-expand calc(1.1s * var(--hwk)) ease calc(2.8s * var(--hwk)) forwards; }
    .hw-anim .hw1-qcname { animation: hw-fade calc(0.5s * var(--hwk)) ease calc(3.6s * var(--hwk)) forwards; }
    @keyframes hw1-expand { to { flex: 1 1 0; opacity: 1; padding: 10px; border-width: 1.5px; } }
    .hw-anim .hw1-qc { animation-name: hw1-expand, hw1-glow; animation-duration: calc(1.1s * var(--hwk)), calc(1.2s * var(--hwk)); animation-delay: calc(2.8s * var(--hwk)), calc(3.9s * var(--hwk)); animation-fill-mode: forwards, both; }
    @keyframes hw1-glow { 0%,100% { box-shadow: none; } 50% { box-shadow: inset 0 0 0 4px rgba(14,165,168,0.45); } }
    .hw-anim .hw1-cap1 { animation: hw1-caplife calc(2.6s * var(--hwk)) ease calc(4.4s * var(--hwk)) forwards; }
    .hw-anim .hw1-cap2 { animation: hw1-caplife calc(2.6s * var(--hwk)) ease calc(7.4s * var(--hwk)) forwards; }
    @keyframes hw1-caplife { 0% { opacity: 0; transform: translateY(6px); } 15%,80% { opacity: 1; transform: none; } 100% { opacity: 0; } }
    .hw-anim .hw1-edit { animation: hw1-btnpulse calc(0.8s * var(--hwk)) ease calc(6.6s * var(--hwk)) 1; }
    .hw-anim .hw1-n1 { animation: hw-fade calc(0.5s * var(--hwk)) ease calc(7.2s * var(--hwk)) forwards; }
    .hw-anim .hw1-n0 { animation: hw-out calc(0.4s * var(--hwk)) ease calc(7.2s * var(--hwk)) forwards; }
    @keyframes hw-fade { to { opacity: 1; } }
    @keyframes hw-out { to { opacity: 0; } }
    .hw-scene[data-scene="1"] .hw-cursor { width: 34px; height: 34px; }
    .hw-scene[data-scene="1"] .hw-cursor svg { filter: drop-shadow(0 2px 4px rgba(0,0,0,0.5)); }
    .hw-anim .hw-cursor { animation: hw1-cursor calc(8.8s * var(--hwk)) ease forwards; }
    @keyframes hw1-cursor {
      0% { opacity: 0; left: var(--cx1, 80%); top: var(--cy1, 80%); }
      6% { opacity: 1; left: var(--cx1, 80%); top: var(--cy1, 80%); }
      12% { transform: translate(-4px,-3px) scale(0.8); }
      15% { transform: translate(-4px,-3px) scale(1); }
      30% { opacity: 1; left: var(--cx1, 80%); top: var(--cy1, 80%); }
      40% { opacity: 0; }
      50% { left: var(--cx2, 30%); top: var(--cy2, 20%); opacity: 0; }
      57% { opacity: 1; left: var(--cx2, 30%); top: var(--cy2, 20%); }
      62% { transform: translate(-4px,-3px) scale(0.8); }
      65% { transform: translate(-4px,-3px) scale(1); }
      80% { opacity: 1; left: var(--cx2, 30%); top: var(--cy2, 20%); }
      100% { opacity: 0; left: var(--cx2, 30%); top: var(--cy2, 20%); }
    }
    /* SCENE 2: two invite cycles */
    .hw-team { display: grid; grid-template-columns: 1.1fr 1fr; gap: 16px; height: 100%; }
    .hw-panel-head { font-size: 0.64rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: var(--dt-ink-muted); margin-bottom: 10px; }
    .hw-field { display: flex; align-items: center; gap: 8px; background: var(--dt-warm); border: 1px solid var(--dt-border); border-radius: 10px; padding: 9px 11px; font-size: 0.76rem; margin-bottom: 12px; }
    .hw-field-text { flex: 1; color: var(--dt-ink-secondary); white-space: nowrap; overflow: hidden; position: relative; min-height: 1.2em; }
    .hw-field-text i { font-style: normal; position: absolute; left: 0; top: 0; }
    .hw-anim .hw-e1::after { content: 'maya.chen@example.com'; display: block; overflow: hidden; white-space: nowrap; animation: hw-typeline calc(1.4s * var(--hwk)) steps(21) calc(0.6s * var(--hwk)) both; }
    .hw-anim .hw-e1 { animation: hw-e1v calc(13s * var(--hwk)) steps(1) forwards; }
    @keyframes hw-e1v { 0%,44% { opacity: 1; } 45%,100% { opacity: 0; } }
    .hw-anim .hw-e2 { animation: hw-e2v calc(13s * var(--hwk)) steps(1) forwards; }
    .hw-anim .hw-e2::after { content: 'jordan.lee@example.com'; display: block; overflow: hidden; white-space: nowrap; animation: hw-typeline calc(1.4s * var(--hwk)) steps(22) calc(5.9s * var(--hwk)) both; }
    @keyframes hw-e2v { 0%,44% { opacity: 0; } 45%,100% { opacity: 1; } }
    @keyframes hw-typeline { from { max-width: 0; } to { max-width: 100%; } }
    .hw-btn-mini { background: var(--dt-blue); color: #fff; border-radius: 7px; padding: 5px 12px; font-size: 0.7rem; font-weight: 600; white-space: nowrap; }
    .hw-anim .hw-invbtn { animation: hw-inv calc(13s * var(--hwk)) linear forwards; }
    @keyframes hw-inv { 0%,15% { box-shadow: none; } 17%,21% { box-shadow: 0 0 0 5px rgba(37,99,235,0.35); } 23%,55% { box-shadow: none; } 57%,61% { box-shadow: 0 0 0 5px rgba(37,99,235,0.35); } 63%,100% { box-shadow: none; } }
    .hw-emailcard { display: flex; align-items: center; gap: 10px; background: #fff; border: 1px solid var(--dt-border); border-left: 3px solid var(--dt-blue); border-radius: 10px; padding: 10px 12px; font-size: 0.7rem; opacity: 0; }
    .hw-email-ic { font-size: 1.1rem; }
    .hw-emailcard b { display: block; font-size: 0.72rem; }
    .hw-email-sub { font-size: 0.6rem; color: var(--dt-ink-muted); position: relative; display: inline-block; min-width: 160px; min-height: 1.1em; }
    .hw-email-sub i { font-style: normal; position: absolute; left: 0; top: 0; white-space: nowrap; }
    .hw-to2 { opacity: 0; }
    .hw-anim .hw-emailcard { animation: hw-email calc(13s * var(--hwk)) linear forwards; }
    @keyframes hw-email { 0%,18% { opacity: 0; transform: translateY(10px); } 20%,88% { opacity: 1; transform: none; } 92%,100% { opacity: 0; } }
    .hw-anim .hw-to1 { animation: hw-to1v calc(13s * var(--hwk)) steps(1) forwards; }
    .hw-anim .hw-to2 { animation: hw-to2v calc(13s * var(--hwk)) steps(1) forwards; }
    @keyframes hw-to1v { 0%,62% { opacity: 1; } 63%,100% { opacity: 0; } }
    @keyframes hw-to2v { 0%,62% { opacity: 0; } 63%,100% { opacity: 1; } }
    .hw-accept { margin-left: auto; position: relative; min-width: 64px; min-height: 1.4em; }
    .hw-accept i { font-style: normal; position: absolute; left: 0; top: 0; white-space: nowrap; padding: 0 2px; }
    .hw-accept .hw-ac1 { opacity: 0; color: #fff; }
    .hw-anim .hw-accept { animation: hw-acc calc(13s * var(--hwk)) linear forwards; }
    @keyframes hw-acc { 0%,27% { background: var(--dt-blue); } 30%,62% { background: #0ea5a8; } 63%,75% { background: var(--dt-blue); } 78%,100% { background: #0ea5a8; } }
    .hw-anim .hw-ac0 { animation: hw-ac0v calc(13s * var(--hwk)) steps(1) forwards; }
    .hw-anim .hw-ac1 { animation: hw-ac1v calc(13s * var(--hwk)) steps(1) forwards; }
    @keyframes hw-ac0v { 0%,29% { opacity: 1; } 30%,62% { opacity: 0; } 63%,77% { opacity: 1; } 78%,100% { opacity: 0; } }
    @keyframes hw-ac1v { 0%,29% { opacity: 0; } 30%,62% { opacity: 1; } 63%,77% { opacity: 0; } 78%,100% { opacity: 1; } }
    .hw-rm { display: none; font-size: 0.68rem; color: var(--dt-ink-muted); margin-top: 10px; }
    .hw-freenote { font-size: 0.62rem; color: var(--dt-ink-muted); margin-top: 8px; }
    .hw-roster { border-left: 1px solid var(--dt-border); padding-left: 16px; }
    .hw-person { display: flex; align-items: center; gap: 9px; background: #fff; border: 1px solid var(--dt-border); border-radius: 9px; padding: 8px 10px; margin-bottom: 7px; }
    .hw-av { width: 30px; height: 30px; border-radius: 50%; display: grid; place-items: center; font-size: 0.58rem; font-weight: 700; color: #fff; flex-shrink: 0; }
    .hw-av-b { background: var(--dt-blue); } .hw-av-p { background: #8b5cf6; } .hw-av-t { background: #0ea5a8; }
    .hw-p-info b { display: block; font-size: 0.72rem; color: var(--dt-ink); }
    .hw-p-info i { font-style: normal; font-size: 0.58rem; color: var(--dt-ink-muted); }
    .hw-join1, .hw-join2 { opacity: 0; }
    .hw-anim .hw-join1 { animation: hw-join calc(0.7s * var(--hwk)) ease calc(4.2s * var(--hwk)) forwards; }
    .hw-anim .hw-join2 { animation: hw-join calc(0.7s * var(--hwk)) ease calc(10.4s * var(--hwk)) forwards; }
    /* SCENE 2 rebuild: invite team then lab partner */
    .hw2-headwrap { position: relative; min-height: 1.6em; margin-top: 16px; }
    .hw2-head { font-size: 1.3rem; font-weight: 800; color: var(--dt-ink); }
    .hw2-h2 { position: absolute; left: 0; top: 0; opacity: 0; }
    .hw-anim .hw2-h1 { animation: hw2-h1v calc(13s * var(--hwk)) steps(1) forwards; }
    .hw-anim .hw2-h2 { animation: hw2-h2v calc(13s * var(--hwk)) steps(1) forwards; }
    @keyframes hw2-h1v { 0%,55% { opacity: 1; } 56%,100% { opacity: 0; } }
    @keyframes hw2-h2v { 0%,55% { opacity: 0; } 56%,100% { opacity: 1; } }
    .hw-field { font-size: 0.95rem; padding: 12px 14px; }
    .hw-anim .hw-e1::after { content: 'maya.chen@dentalpractice.com' !important; }
    .hw-anim .hw-e2::after { content: 'jordan.lee@dentalpractice.com' !important; }
    .hw-anim .hw-e1 { animation: hw2e1v calc(13s * var(--hwk)) steps(1) forwards; }
    .hw-anim .hw-e2 { animation: hw2e2v calc(13s * var(--hwk)) steps(1) forwards; }
    .hw-anim .hw-e3 { animation: hw2e3v calc(13s * var(--hwk)) steps(1) forwards; }
    .hw-anim .hw-e3::after { content: 'alex@lab.com'; display: block; overflow: hidden; white-space: nowrap; animation: hw-typeline calc(1.2s * var(--hwk)) steps(11) calc(7.9s * var(--hwk)) both; }
    @keyframes hw2e1v { 0%,30% { opacity: 1; } 31%,100% { opacity: 0; } }
    @keyframes hw2e2v { 0%,30% { opacity: 0; } 31%,58% { opacity: 1; } 59%,100% { opacity: 0; } }
    @keyframes hw2e3v { 0%,58% { opacity: 0; } 59%,100% { opacity: 1; } }
    .hw-j1, .hw-j2, .hw-j3 { opacity: 0; }
    .hw-anim .hw-j1 { animation: hw-j1v calc(13s * var(--hwk)) ease forwards; }
    .hw-anim .hw-j2 { animation: hw-j2v calc(13s * var(--hwk)) ease forwards; }
    .hw-anim .hw-j3 { animation: hw-j3v calc(13s * var(--hwk)) ease forwards; }
    @keyframes hw-j1v { 0%,24% { opacity: 0; transform: translateY(10px); } 27%,100% { opacity: 1; transform: none; } }
    @keyframes hw-j2v { 0%,50% { opacity: 0; transform: translateY(10px); } 53%,100% { opacity: 1; transform: none; } }
    @keyframes hw-j3v { 0%,76% { opacity: 0; transform: translateY(10px); } 79%,100% { opacity: 1; transform: none; } }
    .hw-person-lab { border-left: 3px solid #0ea5a8; background: #f4fbfa; }
    .hw-status { margin-left: auto; position: relative; min-width: 60px; min-height: 1.3em; }
    .hw-status i { font-style: normal; position: absolute; right: 0; top: 0; white-space: nowrap; font-size: 0.58rem; font-weight: 700; border-radius: 999px; padding: 2px 9px; opacity: 0; }
    .hw-st-inv { color: #b45309; background: #fef3c7; }
    .hw-st-join { color: #0ea5a8; background: #e0f7f5; }
    .hw-anim .hw-j1 .hw-st-inv { animation: hw-sv1 calc(13s * var(--hwk)) steps(1) forwards; }
    .hw-anim .hw-j1 .hw-st-join { animation: hw-sj1 calc(13s * var(--hwk)) steps(1) forwards; }
    .hw-anim .hw-j2 .hw-st-inv { animation: hw-sv2 calc(13s * var(--hwk)) steps(1) forwards; }
    .hw-anim .hw-j2 .hw-st-join { animation: hw-sj2 calc(13s * var(--hwk)) steps(1) forwards; }
    .hw-anim .hw-j3 .hw-st-inv { animation: hw-sv3 calc(13s * var(--hwk)) steps(1) forwards; }
    .hw-anim .hw-j3 .hw-st-join { animation: hw-sj3 calc(13s * var(--hwk)) steps(1) forwards; }
    @keyframes hw-sv1 { 0%,24% { opacity: 0; } 25%,36% { opacity: 1; } 37%,100% { opacity: 0; } }
    @keyframes hw-sj1 { 0%,36% { opacity: 0; } 37%,100% { opacity: 1; } }
    @keyframes hw-sv2 { 0%,50% { opacity: 0; } 51%,62% { opacity: 1; } 63%,100% { opacity: 0; } }
    @keyframes hw-sj2 { 0%,62% { opacity: 0; } 63%,100% { opacity: 1; } }
    @keyframes hw-sv3 { 0%,76% { opacity: 0; } 77%,88% { opacity: 1; } 89%,100% { opacity: 0; } }
    @keyframes hw-sj3 { 0%,88% { opacity: 0; } 89%,100% { opacity: 1; } }
    .hw-anim .hw-invbtn { animation: hw-inv calc(13s * var(--hwk)) linear forwards; }
    @keyframes hw-inv { 0%,16% { box-shadow: none; } 18%,22% { box-shadow: 0 0 0 5px rgba(37,99,235,0.35); } 24%,43% { box-shadow: none; } 45%,49% { box-shadow: 0 0 0 5px rgba(37,99,235,0.35); } 51%,70% { box-shadow: none; } 72%,76% { box-shadow: 0 0 0 5px rgba(37,99,235,0.35); } 78%,100% { box-shadow: none; } }
    .hw-anim .hw-scene[data-scene="2"] .hw-cursor { animation: hw2-cursor calc(13s * var(--hwk)) ease forwards; }
    @keyframes hw2-cursor {
      0% { opacity: 0; left: var(--f2x, 30%); top: var(--f2y, 30%); }
      4% { opacity: 1; } 15% { left: var(--f2x, 30%); top: var(--f2y, 30%); }
      19% { left: var(--b2x, 55%); top: var(--b2y, 30%); } 20.5% { transform: translate(-2px,-2px) scale(0.8); } 22% { transform: translate(-2px,-2px) scale(1); }
      27% { left: var(--b2x, 55%); top: var(--b2y, 30%); } 31% { left: var(--f2x, 30%); top: var(--f2y, 30%); }
      45% { left: var(--f2x, 30%); top: var(--f2y, 30%); } 49% { left: var(--b2x, 55%); top: var(--b2y, 30%); }
      50.5% { transform: translate(-2px,-2px) scale(0.8); } 52% { transform: translate(-2px,-2px) scale(1); }
      57% { left: var(--b2x, 55%); top: var(--b2y, 30%); } 61% { left: var(--f2x, 30%); top: var(--f2y, 30%); }
      71% { left: var(--f2x, 30%); top: var(--f2y, 30%); } 75% { left: var(--b2x, 55%); top: var(--b2y, 30%); }
      76.5% { transform: translate(-2px,-2px) scale(0.8); } 78% { transform: translate(-2px,-2px) scale(1); }
      92% { opacity: 1; left: var(--b2x, 55%); top: var(--b2y, 30%); } 100% { opacity: 0; left: var(--b2x, 55%); top: var(--b2y, 30%); }
    }
    @keyframes hw-join { from { opacity: 0; transform: translateY(12px); box-shadow: 0 0 0 4px rgba(14,165,168,0.3); } 60% { box-shadow: 0 0 0 4px rgba(14,165,168,0.3); } to { opacity: 1; transform: none; box-shadow: none; } }
    .hw-joined { margin-left: auto; font-size: 0.56rem; font-weight: 700; color: #0ea5a8; background: #e0f7f5; border-radius: 999px; padding: 2px 8px; }
    @media (prefers-reduced-motion: reduce) {
      .hw-emailcard { display: none; }
      .hw-rm { display: block; }
    }
    /* SCENE 3 */
    .hw3-lanes { display: grid; grid-template-columns: repeat(3, 1fr); gap: 14px; height: 100%; }
    .hw3-lane { flex: 1; min-width: 0; display: flex; flex-direction: column; align-items: center; }
    .hw3-src { text-align: center; padding: 10px 6px; margin-bottom: 14px; border-radius: 12px; width: 100%; height: 118px; box-sizing: border-box; display: flex; flex-direction: column; align-items: center; overflow: visible; }
    .hw3-art { width: auto; max-width: 110px; height: 68px; }
    .hw3-label { display: block; font-size: 0.74rem; font-weight: 700; color: var(--dt-ink); margin-top: 2px; white-space: nowrap; }
    .hw3-sub { display: block; font-size: 0.66rem; color: var(--dt-ink-muted); }
    .hw3-act { height: 40px; display: flex; align-items: center; justify-content: center; gap: 8px; flex-wrap: wrap; opacity: 0; }
    .hw3-btn { background: var(--dt-blue); color: #fff; border-radius: 8px; padding: 7px 16px; font-size: 0.78rem; font-weight: 700; }
    .hw3-inbx { display: flex; flex-direction: column; background: var(--dt-warm); border: 1.5px solid var(--dt-blue); border-radius: 8px; padding: 4px 10px; text-align: left; }
    .hw3-inbx i { font-style: normal; font-size: 0.56rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: var(--dt-ink-muted); }
    .hw3-inbx b { font-size: 0.68rem; color: var(--dt-ink); }
    .hw3-act-inbox { flex-direction: column; flex-wrap: nowrap; gap: 10px; min-height: 0; justify-content: flex-start; }
    .hw3-l2 .hw3-art { max-width: 100px; }
    
    .hw3-l2 .hw3-act .hw3-btn { opacity: 0; }
    .hw-anim .hw3-l2 .hw3-act .hw3-btn { animation: hw-fade calc(0.5s * var(--hwk)) ease calc(4.6s * var(--hwk)) forwards; }
    .hw-anim .hw3-l2 .hw3-act .hw3-btn2 { animation-delay: calc(5.1s * var(--hwk)); }
    .hw3-link { position: relative; flex: 1; min-height: 44px; width: 20px; margin-top: 14px; margin-bottom: 6px; }
    .hw3-link svg { display: block; width: 20px; height: 100%; overflow: visible; }
    .hw3-ln { stroke: var(--dt-blue); stroke-width: 2.5; opacity: 0; }
    .hw3-ah { fill: none; stroke: var(--dt-blue); stroke-width: 2.5; stroke-linecap: round; stroke-linejoin: round; opacity: 0; }
    .hw3-pkg { position: absolute; left: 50%; top: 0; width: 12px; height: 14px; margin-left: -6px; background: #fff; border: 2px solid var(--dt-blue); border-radius: 3px; opacity: 0; }
    .hw3-case { background: #fff; border: 1.5px solid var(--dt-border); border-left: 4px solid var(--dt-blue); border-radius: 10px; padding: 9px 13px; font-size: 0.85rem; font-weight: 700; color: var(--dt-ink); box-shadow: 0 4px 10px -4px rgba(30,58,95,0.18); opacity: 0; transform: translateY(14px) scale(0.9); margin-top: auto; white-space: nowrap; }
    .hw3-badge { float: right; margin-left: 10px; font-size: 0.56rem; font-weight: 700; padding: 2px 7px; border-radius: 999px; }
    .hw3-bg-pms { background: #eef4fb; color: #2563eb; } .hw3-bg-scan { background: #e0f7f5; color: #0ea5a8; } .hw3-bg-man { background: #f3eafb; color: #8b5cf6; }
    /* lane-phased animation on an 11.2s scene */
    .hw-anim .hw3-l1 .hw3-src { animation: hw3-g calc(11.2s * var(--hwk)) linear forwards; }
    .hw-anim .hw3-l2 .hw3-src { animation: hw3-g2 calc(11.2s * var(--hwk)) linear forwards; }
    .hw-anim .hw3-l3 .hw3-src { animation: hw3-g3 calc(11.2s * var(--hwk)) linear forwards; }
    @keyframes hw3-g { 0%,5% { box-shadow: none; } 9%,30% { box-shadow: inset 0 0 0 4px rgba(37,99,235,0.3); } 34%,100% { box-shadow: none; } }
    @keyframes hw3-g2 { 0%,37% { box-shadow: none; } 41%,62% { box-shadow: inset 0 0 0 4px rgba(14,165,168,0.3); } 66%,100% { box-shadow: none; } }
    @keyframes hw3-g3 { 0%,69% { box-shadow: none; } 73%,94% { box-shadow: inset 0 0 0 4px rgba(139,92,246,0.3); } 98%,100% { box-shadow: none; } }
    .hw-anim .hw3-l1 .hw3-act { animation: hw-fade calc(0.5s * var(--hwk)) ease calc(1s * var(--hwk)) forwards; }
    .hw-anim .hw3-l2 .hw3-act { animation: hw-fade calc(0.5s * var(--hwk)) ease calc(4.6s * var(--hwk)) forwards; }
    .hw-anim .hw3-l3 .hw3-act { animation: hw-fade calc(0.5s * var(--hwk)) ease calc(8.2s * var(--hwk)) forwards; }
    .hw-anim .hw3-l1 .hw3-ln, .hw-anim .hw3-l1 .hw3-ah { animation: hw3-lnl calc(11.2s * var(--hwk)) linear forwards; }
    .hw-anim .hw3-l2 .hw3-ln, .hw-anim .hw3-l2 .hw3-ah { animation: hw3-lnl2 calc(11.2s * var(--hwk)) linear forwards; }
    .hw-anim .hw3-l3 .hw3-ln, .hw-anim .hw3-l3 .hw3-ah { animation: hw3-lnl3 calc(11.2s * var(--hwk)) linear forwards; }
    @keyframes hw3-lnl { 0%,9% { opacity: 0; } 13%,30% { opacity: 1; } 34%,100% { opacity: 0.45; } }
    @keyframes hw3-lnl2 { 0%,41% { opacity: 0; } 45%,62% { opacity: 1; } 66%,100% { opacity: 0.45; } }
    @keyframes hw3-lnl3 { 0%,73% { opacity: 0; } 77%,94% { opacity: 1; } 98%,100% { opacity: 0.45; } }
    .hw-anim .hw3-l1 .hw3-pkg { animation: hw3-move calc(0.9s * var(--hwk)) ease calc(1.8s * var(--hwk)) both; }
    .hw-anim .hw3-l2 .hw3-pkg { animation: hw3-move calc(0.9s * var(--hwk)) ease calc(5.7s * var(--hwk)) both; }
    .hw-anim .hw3-l3 .hw3-pkg { animation: hw3-move calc(0.9s * var(--hwk)) ease calc(9.1s * var(--hwk)) both; }
    @keyframes hw3-move { 0% { opacity: 1; top: 2px; } 90% { opacity: 1; top: calc(100% - 16px); } 100% { opacity: 0; top: calc(100% - 12px); } }
    @keyframes hw3-move-m { 0% { opacity: 1; left: 1px; } 90% { opacity: 1; left: calc(100% - 13px); } 100% { opacity: 0; left: calc(100% - 9px); } }
    .hw-anim .hw3-l1 .hw3-case { animation: hw3-born calc(0.6s * var(--hwk)) ease calc(2.9s * var(--hwk)) forwards; }
    .hw-anim .hw3-l2 .hw3-case { animation: hw3-born calc(0.6s * var(--hwk)) ease calc(6.8s * var(--hwk)) forwards; }
    .hw-anim .hw3-l3 .hw3-case { animation: hw3-born calc(0.6s * var(--hwk)) ease calc(10.2s * var(--hwk)) forwards; }
    @keyframes hw3-born { to { opacity: 1; transform: none; } }
    /* SCENE 4: two people, one reassignment */
    .hw4-wrap { position: relative; height: 100%; display: flex; flex-direction: column; justify-content: center; }
    .hw4-case { position: absolute; left: var(--c0x, 60px); top: var(--c0y, 8px); z-index: 3; background: var(--dt-warm); border: 1.5px solid var(--dt-border); border-left: 4px solid var(--dt-blue); border-radius: 12px; padding: 11px 16px; min-width: 232px; box-shadow: 0 8px 20px -10px rgba(30,58,95,0.3); }
    .hw-anim .hw4-case { animation: hw4-travel calc(10.5s * var(--hwk)) ease forwards; }
    @keyframes hw4-travel { 0%,22% { left: var(--c0x, 60px); top: var(--c0y, 8px); } 34%,54% { left: var(--c1x, 20px); top: var(--c1y, 8px); } 66%,76% { left: var(--c2x, 40%); top: var(--c2y, 8px); } 88%,100% { left: var(--c3x, 60%); top: var(--c3y, 8px); } }
    .hw4-fig { width: 46px; height: 46px; }
    .hw4-reb { float: right; margin: -2px 0 6px 10px; background: #e0f7f5; color: #0ea5a8; font-size: 0.62rem; font-weight: 700; border-radius: 999px; padding: 3px 10px; opacity: 0; }
    .hw4-case-h { clear: both; font-size: 0.92rem; font-weight: 800; color: var(--dt-ink); margin-bottom: 8px; }
    .hw4-meta { font-size: 0.72rem; color: var(--dt-ink-muted); margin-bottom: 6px; }
    .hw4-meta span { font-weight: 700; color: var(--dt-ink-secondary); }
    .hw4-at { display: flex; align-items: center; gap: 8px; font-size: 0.72rem; color: var(--dt-ink-muted); }
    .hw4-at > span { font-weight: 700; color: var(--dt-ink-secondary); white-space: nowrap; }
    .hw4-aval { position: relative; display: inline-flex; align-items: center; min-width: 120px; min-height: 1.35em; font-size: 0.9rem; color: var(--dt-ink); }
    .hw4-aval i { font-style: normal; position: absolute; left: 0; top: 50%; transform: translateY(-50%); white-space: nowrap; opacity: 0; }
    .hw4-aval small { display: block; font-size: 0.6rem; font-weight: 400; color: var(--dt-ink-muted); }
    .hw4-aval .hw4-a0 { opacity: 1; color: var(--dt-ink-muted); }
    .hw4-people { margin-top: auto; display: flex; gap: 14px; justify-content: center; z-index: 2; }
    .hw4-person { flex: 1; max-width: 200px; min-width: 0; display: flex; flex-direction: column; align-items: center; gap: 4px; background: #fff; border: 1.5px solid var(--dt-border); border-radius: 12px; padding: 12px 8px; text-align: center; }
    .hw4-person .hw-av { width: 40px; height: 40px; font-size: 0.72rem; }
    .hw4-person b { font-size: 0.82rem; color: var(--dt-ink); }
    .hw4-person i { font-style: normal; font-size: 0.62rem; color: var(--dt-ink-muted); }
    .hw-anim .hw4-p1 { animation: hw4-p1 calc(10.5s * var(--hwk)) linear forwards; }
    .hw-anim .hw4-p2 { animation: hw4-p2 calc(10.5s * var(--hwk)) linear forwards; }
    .hw-anim .hw4-p3 { animation: hw4-p3 calc(10.5s * var(--hwk)) linear forwards; }
    @keyframes hw4-p1 { 0%,34% { border-color: var(--dt-border); box-shadow: none; } 36%,54% { border-color: var(--dt-blue); box-shadow: 0 0 0 4px rgba(37,99,235,0.2); } 60%,100% { border-color: var(--dt-border); box-shadow: none; } }
    @keyframes hw4-p2 { 0%,64% { border-color: var(--dt-border); box-shadow: none; } 66%,76% { border-color: #8b5cf6; box-shadow: 0 0 0 4px rgba(139,92,246,0.2); } 82%,100% { border-color: var(--dt-border); box-shadow: none; } }
    @keyframes hw4-p3 { 0%,86% { border-color: var(--dt-border); box-shadow: none; } 88%,100% { border-color: #0ea5a8; box-shadow: 0 0 0 4px rgba(14,165,168,0.2); } }
    .hw-anim .hw4-aval { animation: hw4-at2 calc(10.5s * var(--hwk)) linear forwards; }
    @keyframes hw4-at2 { 0%,35% { color: var(--dt-ink); } 36%,44% { color: var(--dt-blue); } 45%,65% { color: var(--dt-ink); } 66%,74% { color: #8b5cf6; } 75%,87% { color: var(--dt-ink); } 88%,96% { color: #0ea5a8; } 97%,100% { color: var(--dt-ink); } }
    .hw-anim .hw4-a0 { animation: hw4-a0v calc(10.5s * var(--hwk)) steps(1) forwards; }
    .hw-anim .hw4-a1 { animation: hw4-a1v calc(10.5s * var(--hwk)) steps(1) forwards; }
    .hw-anim .hw4-a2 { animation: hw4-a2v calc(10.5s * var(--hwk)) steps(1) forwards; }
    .hw-anim .hw4-a3 { animation: hw4-a3v calc(10.5s * var(--hwk)) steps(1) forwards; }
    @keyframes hw4-a0v { 0%,35% { opacity: 1; } 36%,100% { opacity: 0; } }
    @keyframes hw4-a1v { 0%,35% { opacity: 0; } 36%,65% { opacity: 1; } 66%,100% { opacity: 0; } }
    @keyframes hw4-a2v { 0%,65% { opacity: 0; } 66%,87% { opacity: 1; } 88%,100% { opacity: 0; } }
    @keyframes hw4-a3v { 0%,87% { opacity: 0; } 88%,100% { opacity: 1; } }
    .hw-anim .hw4-reb { animation: hw4-reb calc(10.5s * var(--hwk)) linear forwards; }
    @keyframes hw4-reb { 0%,69% { opacity: 0; transform: scale(0.8); } 73%,100% { opacity: 1; transform: scale(1); } }
    /* SCENE 5 */
    .hw5-record { background: #fff; border: 1.5px solid var(--dt-border); border-radius: 14px; height: 100%; display: flex; flex-direction: column; overflow: hidden; }
    .hw5-head { background: var(--dt-warm); border-bottom: 1.5px solid var(--dt-border); padding: 10px 18px; display: flex; align-items: baseline; gap: 10px; }
    .hw5-head b { font-size: 0.95rem; color: var(--dt-ink); } .hw5-head span { font-size: 0.7rem; color: var(--dt-ink-muted); }
    .hw5-cols { display: grid; grid-template-columns: 1fr 1.3fr; gap: 12px; padding: 12px 16px 8px; flex: 1 1 0; min-height: 0; overflow: hidden; }
    .hw5-area { background: var(--dt-warm); border: 1px dashed var(--dt-border); border-radius: 10px; padding: 8px 10px; }
    .hw5-ah { font-size: 0.6rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: var(--dt-ink-muted); margin-bottom: 6px; }
    .hw5-note { background: #fef9e7; border-left: 3px solid #f59e0b; border-radius: 7px; padding: 9px 11px; font-size: 0.82rem; color: var(--dt-ink); opacity: 0; }
    .hw5-cmt { border-left: 2px solid var(--dt-border); padding: 1px 0 1px 8px; font-size: 0.68rem; line-height: 1.35; color: var(--dt-ink-secondary); margin-bottom: 7px; opacity: 0; }
    .hw5-cmt b { font-size: 0.68rem; color: var(--dt-ink); }
    .hw5-strip { padding: 0 16px 12px; flex-shrink: 0; }
    .hw5-trow { display: flex; gap: 10px; }
    .hw5-thumb { width: 70px; height: 52px; border-radius: 8px; overflow: hidden; border: 1px solid var(--dt-border); background: #fff; opacity: 0; flex-shrink: 0; }
    .hw5-thumb svg { width: 100%; height: 100%; display: block; }
    .hw5-area:last-child { overflow: hidden; }
    .hw5-trow { display: grid; grid-template-columns: repeat(6, 1fr); gap: 8px; }
    .hw5-thumb { width: auto; height: 48px; }
    .hw5-thumb svg { height: 100%; }
    .hw-anim .hw5-note { animation: hw5-in calc(0.5s * var(--hwk)) ease calc(1s * var(--hwk)) forwards; }
    .hw-anim #hw5C1 { animation: hw5-in calc(0.5s * var(--hwk)) ease calc(1.8s * var(--hwk)) forwards; }
    .hw-anim #hw5C2 { animation: hw5-in calc(0.5s * var(--hwk)) ease calc(2.6s * var(--hwk)) forwards; }
    .hw-anim #hw5T1 { animation: hw5-in calc(0.5s * var(--hwk)) ease calc(3.3s * var(--hwk)) forwards; }
    .hw-anim #hw5T2 { animation: hw5-in calc(0.5s * var(--hwk)) ease calc(3.7s * var(--hwk)) forwards; }
    .hw-anim #hw5N2 { animation: hw5-in calc(0.5s * var(--hwk)) ease calc(4.2s * var(--hwk)) forwards; }
    .hw-anim #hw5C3 { animation: hw5-in calc(0.5s * var(--hwk)) ease calc(4.8s * var(--hwk)) forwards; }
    .hw-anim #hw5C4 { animation: hw5-in calc(0.5s * var(--hwk)) ease calc(5.4s * var(--hwk)) forwards; }
    .hw-anim #hw5C5 { animation: hw5-in calc(0.5s * var(--hwk)) ease calc(6s * var(--hwk)) forwards; }
    .hw-anim #hw5T3 { animation: hw5-in calc(0.5s * var(--hwk)) ease calc(6.6s * var(--hwk)) forwards; }
    .hw-anim #hw5T4 { animation: hw5-in calc(0.5s * var(--hwk)) ease calc(7s * var(--hwk)) forwards; }
    .hw-anim #hw5T5 { animation: hw5-in calc(0.5s * var(--hwk)) ease calc(7.4s * var(--hwk)) forwards; }
    .hw-anim #hw5T6 { animation: hw5-in calc(0.5s * var(--hwk)) ease calc(7.8s * var(--hwk)) forwards; }
    @keyframes hw5-in { from { opacity: 0; transform: translateY(12px); box-shadow: 0 0 0 3px rgba(37,99,235,0.3); } 60% { box-shadow: 0 0 0 3px rgba(37,99,235,0.3); } to { opacity: 1; transform: none; box-shadow: none; } }
    /* SCENE 6 */
    .hw6-sample { position: absolute; right: 6px; top: -4px; font-size: 0.6rem; color: var(--dt-ink-muted); }
    .hw6-board { display: flex; gap: 10px; height: 100%; }
    .hw6-col { flex: 1; min-width: 0; background: var(--dt-warm); border: 1.5px solid var(--dt-border); border-radius: 12px; padding: 9px; }
    .hw6-ch { font-size: 0.68rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.05em; color: var(--dt-ink-secondary); margin-bottom: 8px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .hw6-card { position: relative; background: #fff; border: 1.5px solid var(--dt-border); border-radius: 9px; padding: 8px 10px; font-size: 0.78rem; font-weight: 700; color: var(--dt-ink); margin-bottom: 7px; box-shadow: 0 2px 7px -3px rgba(30,58,95,0.14); }
    .hw6-sub { display: none; font-style: normal; font-size: 0.62rem; font-weight: 700; margin-top: 3px; margin-right: 8px; }
    .hw6-card i { display: block; font-style: normal; font-size: 0.58rem; font-weight: 400; color: var(--dt-ink-muted); margin-top: 2px; }
    .hw6-flag { display: inline-block; font-size: 0.64rem; font-weight: 800; letter-spacing: 0.05em; text-transform: uppercase; border-radius: 999px; padding: 3px 10px; margin-top: 5px; opacity: 0; box-shadow: 0 2px 6px -2px rgba(0,0,0,0.25); }
    .hw6-fa { background: #fff; color: #1d4ed8 !important; } .hw6-fr { background: #fff; color: #b91c1c !important; }
    .hw-anim .hw6-card:not(.hw6-due):not(.hw6-late) { animation: hw6-dim calc(10s * var(--hwk)) ease forwards; }
    @keyframes hw6-dim { 0%,18% { opacity: 1; } 22%,36% { opacity: 0.72; } 40%,60% { opacity: 1; } 64%,82% { opacity: 0.72; } 88%,100% { opacity: 1; } }
    .hw-anim .hw6-due { animation: hw6-duelift calc(10s * var(--hwk)) ease forwards; }
    @keyframes hw6-duelift {
      0%,15% { transform: none; background: #fff; }
      20%,38% { transform: translateY(-4px) scale(1.07); background: #dbeafe; border-color: #3b82f6; box-shadow: 0 14px 26px -10px rgba(59,130,246,0.45); z-index: 5; }
      42%,100% { transform: none; background: #dbeafe; border-color: #3b82f6; }
    }
    .hw-anim .hw6-due .hw6-flag, .hw-anim .hw6-due .hw6-sub { animation: hw-fade calc(0.4s * var(--hwk)) ease calc(1.9s * var(--hwk)) forwards; display: inline-block; }
    .hw-anim .hw6-late { animation: hw6-latelift calc(10s * var(--hwk)) ease forwards, hw6-latestate calc(10s * var(--hwk)) steps(1) forwards; }
    @keyframes hw6-latelift {
      0%,58% { transform: none; box-shadow: 0 2px 7px -3px rgba(30,58,95,0.14); }
      62% { transform: translateY(-6px) scale(1.11); box-shadow: 0 16px 30px -10px rgba(185,28,28,0.55); z-index: 5; }
      68%,80% { transform: translateY(-4px) scale(1.07); box-shadow: 0 14px 26px -10px rgba(185,28,28,0.55); z-index: 5; }
      86%,100% { transform: none; box-shadow: 0 2px 7px -3px rgba(30,58,95,0.14); }
    }
    @keyframes hw6-latestate { 0%,61% { background: #fff; border-color: var(--dt-border); color: var(--dt-ink); } 62%,100% { background: #b91c1c; border-color: #7f1d1d; color: #fff; } }
    .hw-anim .hw6-late i { animation: hw6-latemeta calc(10s * var(--hwk)) steps(1) forwards; }
    .hw-anim .hw6-due i { animation: hw6-duemeta calc(10s * var(--hwk)) steps(1) forwards; }
    @keyframes hw6-duemeta { 0%,19% { color: var(--dt-ink-muted); } 20%,100% { color: #1e3a8a; } }
    @keyframes hw6-latemeta { 0%,61% { color: var(--dt-ink-muted); } 62%,100% { color: rgba(255,255,255,0.85); } }
    .hw-anim .hw6-late .hw6-flag { animation: hw-fade calc(0.4s * var(--hwk)) ease calc(6.6s * var(--hwk)) forwards; display: inline-block; }
    .hw-anim .hw6-late .hw6-sub { animation: hw-fade calc(0.4s * var(--hwk)) ease calc(6.6s * var(--hwk)) forwards; display: inline-block; color: #fff; }
    /* SCENE 7 */
    .hw7 { height: 100%; display: flex; flex-direction: column; }
    .hw7-head { display: flex; align-items: baseline; justify-content: space-between; font-size: 0.9rem; font-weight: 800; color: var(--dt-ink); padding-bottom: 8px; border-bottom: 1.5px solid var(--dt-border); background: #fff; position: relative; z-index: 2; }
    .hw7-sample { font-size: 0.62rem; font-weight: 400; color: var(--dt-ink-muted); }
    .hw7-view { flex: 1; overflow-y: auto; overflow-x: hidden; position: relative; scrollbar-width: thin; }
    .hw7-inner { padding: 10px 2px 14px; }
    .hw7-kpis { display: flex; gap: 14px; }
    .hw7-kpi { flex: 1; border-radius: 12px; padding: 12px 14px; color: #fff; }
    .hw7-k1 { background: linear-gradient(135deg,#2563eb,#1e40af); } .hw7-k2 { background: linear-gradient(135deg,#0ea5a8,#0f766e); } .hw7-k3 { background: linear-gradient(135deg,#8b5cf6,#6d28d9); }
    .hw7-kv { display: block; font-size: 1.7rem; font-weight: 800; line-height: 1.1; }
    .hw7-kpi span { font-size: 0.66rem; opacity: 0.9; }
    .hw7-charts { display: grid; grid-template-columns: 1.2fr 1fr; gap: 12px; margin-top: 12px; }
    .hw7-cbox { background: var(--dt-warm); border: 1.5px solid var(--dt-border); border-radius: 12px; padding: 10px 14px; }
    .hw7-ct { font-size: 0.72rem; font-weight: 700; color: var(--dt-ink); margin-bottom: 6px; }
    .hw7-line { width: 100%; height: 74px; }
    .hw7-line polyline { stroke: #2563eb; stroke-width: 3; stroke-dasharray: 420; stroke-dashoffset: 420; }
    .hw-anim .hw7-line polyline { animation: hw7-draw calc(1.1s * var(--hwk)) ease calc(0.4s * var(--hwk)) forwards; }
    @keyframes hw7-draw { to { stroke-dashoffset: 0; } }
    .hw7-pt { fill: #0ea5a8; opacity: 0; }
    .hw7-call { fill: #1e3a5f; opacity: 0; }
    .hw7-callt { fill: #fff; font-size: 11px; font-weight: 700; opacity: 0; }
    .hw-anim .hw7-pt { animation: hw-fade calc(0.4s * var(--hwk)) ease calc(1.5s * var(--hwk)) forwards; }
    .hw-anim .hw7-call, .hw-anim .hw7-callt { animation: hw-fade calc(0.4s * var(--hwk)) ease calc(1.6s * var(--hwk)) forwards; }
    .hw7-hb, .hw7-lab { display: flex; align-items: center; gap: 8px; font-size: 0.68rem; margin-bottom: 6px; }
    .hw7-lab { display: grid; grid-template-columns: 96px 1fr 34px; gap: 8px; align-items: center; }
    .hw7-lab b { text-align: right; }
    .hw7-hb i, .hw7-lab i { font-style: normal; color: var(--dt-ink-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .hw7-hb i { width: 92px; }
    .hw7-hb b, .hw7-lab b { font-size: 0.66rem; color: var(--dt-ink); }
    .hw7-fill { height: 10px; border-radius: 5px; background: var(--dt-blue); opacity: 0.85; transform: scaleX(0); transform-origin: left; }
    .hw7-fill-t { background: #0ea5a8; } .hw7-fill-b { background: #2563eb; } .hw7-fill-p { background: #8b5cf6; }
    .hw-anim .hw7-fill { animation: hw7-bar calc(0.8s * var(--hwk)) ease both; }
    .hw-anim .hw7-hb:nth-child(2) .hw7-fill { animation-delay: calc(0.6s * var(--hwk)); } .hw-anim .hw7-hb:nth-child(3) .hw7-fill { animation-delay: calc(0.75s * var(--hwk)); } .hw-anim .hw7-hb:nth-child(4) .hw7-fill { animation-delay: calc(0.9s * var(--hwk)); } .hw-anim .hw7-hb:nth-child(5) .hw7-fill { animation-delay: calc(1.05s * var(--hwk)); }
    @keyframes hw7-bar { to { transform: scaleX(1); } }
    .hw7-labs { margin-top: 12px; } .hw7-ontime { margin-top: 12px; opacity: 0; }
    .hw-anim .hw7-ontime { animation: hw-fade calc(0.5s * var(--hwk)) ease calc(6.4s * var(--hwk)) forwards; }
    .hw7-note { font-style: normal; font-size: 0.58rem; color: var(--dt-ink-muted); margin-left: 8px; }
    .hw7-rings { display: flex; justify-content: space-around; gap: 10px; padding: 4px 0 2px; }
    .hw7-ring { text-align: center; }
    .hw7-ring-svg { width: 64px; height: 64px; transform: rotate(-90deg); }
    .hw7-rbg { fill: none; stroke: var(--dt-border); stroke-width: 6; }
    .hw7-rf { fill: none; stroke: var(--rc, #2563eb); stroke-width: 6; stroke-linecap: round; stroke-dasharray: 163.4; stroke-dashoffset: 163.4; }
    .hw7-rv { fill: var(--dt-ink); font-size: 14px; font-weight: 800; text-anchor: middle; transform: rotate(90deg); transform-origin: 32px 32px; }
    .hw7-ring i { display: block; font-style: normal; font-size: 0.6rem; color: var(--dt-ink-muted); margin-top: 4px; }
    /* ring arcs are drawn by runRingCounts() via rAF so arc and counter
       stay synchronized regardless of keyframe var() support */
    .hw7-lab .hw7-fill { transform: scaleX(0); transform-origin: left; opacity: 0.85; }
    .hw-anim .hw7-labs .hw7-lab:nth-child(2) .hw7-fill { animation: hw7-bar calc(0.8s * var(--hwk)) ease calc(4.6s * var(--hwk)) both; }
    .hw-anim .hw7-labs .hw7-lab:nth-child(3) .hw7-fill { animation: hw7-bar calc(0.8s * var(--hwk)) ease calc(4.75s * var(--hwk)) both; }
    .hw-anim .hw7-labs .hw7-lab:nth-child(4) .hw7-fill { animation: hw7-bar calc(0.8s * var(--hwk)) ease calc(4.9s * var(--hwk)) both; }
    .hw-controls { display: flex; align-items: center; gap: 10px; margin-top: 14px; flex-wrap: wrap; }
    .hw-ctl { background: #fff; border: 1px solid var(--dt-border); border-radius: 8px; width: 30px; height: 30px; display: grid; place-items: center; cursor: pointer; font-size: 0.9rem; color: var(--dt-ink-secondary); }
    .hw-ctl:hover, .hw-ctl:focus-visible { border-color: var(--dt-blue); color: var(--dt-ink); outline: none; }
    .hw-pause, .hw-replay { width: auto; padding: 0 14px; font-size: 0.7rem; }
    .hw-dots { display: flex; gap: 5px; align-items: center; }
    .hw-dot { width: 7px; height: 7px; border-radius: 50%; background: var(--dt-border); }
    .hw-dot.on { background: var(--dt-blue); }
    .hw-cta { display: inline-block; margin-top: 16px; }
    @media (max-width: 900px) {
      .hw-walk { grid-template-columns: 1fr; }
      .hw-steps { display: none; }
      .hw-stage { height: 330px; padding: 14px; }
      .hw-scene { inset: 14px; }
      .hw-team, .hw-dp-cols, .hw5-grid { grid-template-columns: 1fr; gap: 8px; }
      .hw-roster { border-left: none; padding-left: 0; }
      .hw1-board { gap: 6px; flex-wrap: wrap; } .hw1-col { flex: 1 1 44%; }
      .hw1-col, .hw6-col { padding: 6px; }
      .hw1-card, .hw6-card { font-size: 0.62rem; padding: 5px 6px; }
      .hw6-board { flex-wrap: wrap; gap: 6px; } .hw6-col { flex: 1 1 44%; min-height: 0; }
      .hw3-lanes { display: grid; grid-template-columns: 1fr; gap: 6px; }
      .hw3-lane { flex-direction: row; align-items: center; gap: 8px; }
      .hw3-src { width: 62px; flex-shrink: 0; }
      .hw3-art { max-width: 56px; } .hw3-label { font-size: 0.68rem; white-space: normal; } .hw3-sub { font-size: 0.52rem; } .hw3-src { min-height: 0; }
      .hw3-act { min-height: 0; opacity: 1; }
      .hw3-link { width: 30px; height: 14px; flex: 0 0 30px; min-height: 0; margin-top: 0; margin-bottom: 0; } .hw3-link svg { width: 30px; height: 14px; transform: rotate(-90deg); transform-origin: 10px 10px; }
      .hw3-lane .hw3-pkg { left: 1px; top: 1px; margin-left: 0; }
      .hw-anim .hw3-l1 .hw3-pkg, .hw-anim .hw3-l2 .hw3-pkg, .hw-anim .hw3-l3 .hw3-pkg { animation-name: hw3-move-m; }
      .hw3-case { margin-top: 0; font-size: 0.7rem; padding: 6px 9px; }
      .hw4-case { min-width: 0; width: 100%; }
      .hw7-charts { grid-template-columns: 1fr; }
      .hw-controls { justify-content: center; }
    }
    @media (prefers-reduced-motion: reduce) {
      .hw-scene * { animation: none !important; }
      .hw-scene { transition: none; }
      .hw-pause { display: none; }
      .hw1-qc { flex: 1 1 0; opacity: 1; padding: 10px; border-width: 1.5px; }
      .hw1-qcname, .hw1-n1 { opacity: 1 !important; } .hw1-n0 { opacity: 0 !important; }
      .hw-emailcard, .hw-join1, .hw-join2, .hw3-case, .hw3-act, .hw5-note, .hw5-cmt, .hw5-thumb { opacity: 1 !important; transform: none; }
      .hw3-ln, .hw3-ah { opacity: 0.45 !important; }
      .hw-j1, .hw-j2, .hw-j3 { opacity: 1 !important; transform: none; }
      .hw4-case { left: var(--c3x, 60%) !important; top: var(--c3y, 8px) !important; } .hw4-a3 { opacity: 1 !important; } .hw4-a0, .hw4-a1, .hw4-a2 { opacity: 0 !important; } .hw4-reb { opacity: 1 !important; transform: none !important; } .hw4-p3 { border-color: #0ea5a8 !important; box-shadow: 0 0 0 4px rgba(14,165,168,0.2) !important; } .hw-st-join { opacity: 1 !important; } .hw2-h2 { opacity: 1 !important; } .hw2-h1 { opacity: 0 !important; } .hw-e3::after { content: 'alex@lab.com' !important; } .hw-e1::after, .hw-e2::after { content: '' !important; }
      .hw4-aval .hw4-a2 { opacity: 1 !important; } .hw4-aval .hw4-a1 { opacity: 0 !important; } .hw4-reb { opacity: 1 !important; } .hw4-p3 { border-color: #0ea5a8; } .hw4-l2 { opacity: 1 !important; stroke-dashoffset: 0 !important; } .hw4-l1 { opacity: 0 !important; }
      .hw6-flag { opacity: 1 !important; } .hw6-due .hw6-sub { display: inline-block !important; color: #1e3a8a; } .hw6-late .hw6-sub { display: inline-block !important; color: #fff; }
      .hw6-due { background: #dbeafe; border-color: #3b82f6; } .hw6-sub { display: inline-block !important; } .hw6-flag { opacity: 1 !important; }
      .hw6-late { background: #b91c1c; border-color: #7f1d1d; color: #fff; }
      .hw6-late i { color: rgba(255,255,255,0.85); }
      .hw7-fill { transform: scaleX(1); opacity: 0.85; }
      .hw7-ontime { opacity: 1; }
      .hw7-lab .hw7-fill { transform: none; opacity: 0.85; }
      .hw7-rf { stroke-dashoffset: calc(163.4 * (1 - var(--pc) / 100)); }
      .hw7-line polyline { stroke-dashoffset: 0; }
      .hw7-pt, .hw7-call, .hw7-callt { opacity: 1; }
    }
    /* Ask DentaTrak animated demo */
    .ask-demo { display: flex; flex-direction: column; height: 100%; }
    .ask-body { display: flex; flex-direction: column; gap: 10px; padding: 16px 18px; min-height: 150px; }
    .ask-msg { max-width: 88%; padding: 11px 15px; font-size: 1rem; line-height: 1.55; }
    .ask-msg.user, .ask-msg.ai { animation: ask-in 0.35s ease both; }
    @keyframes ask-in { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: none; } }
    .ask-dots { display: inline-flex; gap: 4px; align-self: flex-start; background: var(--dt-warm); border: 1px solid var(--dt-border); border-radius: 14px; padding: 11px 14px; }
    .ask-dots span { width: 6px; height: 6px; border-radius: 50%; background: var(--dt-ink-muted); animation: ask-dot 1s ease-in-out infinite; }
    .ask-dots span:nth-child(2) { animation-delay: 0.15s; } .ask-dots span:nth-child(3) { animation-delay: 0.3s; }
    @keyframes ask-dot { 0%,60%,100% { transform: none; opacity: 0.5; } 30% { transform: translateY(-3px); opacity: 1; } }
    .ask-typed { color: var(--dt-ink-secondary); }
    .ask-caret { display: inline-block; width: 2px; height: 1em; background: var(--dt-blue); vertical-align: text-bottom; animation: ask-blink 0.9s steps(1) infinite; }
    @keyframes ask-blink { 50% { opacity: 0; } }
    .ask-demo-foot { display: flex; align-items: center; justify-content: space-between; padding: 0 18px 14px; }
    .ask-example { font-size: 0.62rem; color: var(--dt-ink-muted); }
    .ask-demo-ctl { display: flex; gap: 6px; }
    .ask-ctl { background: #fff; border: 1px solid var(--dt-border); border-radius: 7px; min-width: 26px; height: 26px; padding: 0 9px; display: grid; place-items: center; cursor: pointer; font-size: 0.72rem; color: var(--dt-ink-secondary); }
    .ask-ctl:hover, .ask-ctl:focus-visible { border-color: var(--dt-blue); color: var(--dt-ink); outline: none; }
    .ask-paused .ask-caret, .ask-paused .ask-dots span, .ask-paused .ask-msg { animation-play-state: paused !important; }
    @media (max-width: 720px) { .ask-msg { font-size: 0.94rem; } .ask-body { min-height: 130px; } }
    @media (prefers-reduced-motion: reduce) {
      .ask-msg, .ask-dots span, .ask-caret { animation: none !important; }
      .ask-caret { display: none; }
      #askPause { display: none; }
    }
    /* Security illustration */
    .sec-illus { max-width: 480px; margin: 0 auto 28px; text-align: center; }
    .sec-frame { position: relative; display: inline-block; padding: 16px; border: 2px dashed #0ea5a8; border-radius: 20px; }
    .sec-case2 { background: #fff; border-radius: 14px; width: 300px; max-width: 100%; text-align: left; box-shadow: 0 16px 38px -12px rgba(0,0,0,0.4); }
    .sec-case-head { background: #eef4fb; border-radius: 14px 14px 0 0; padding: 10px 16px; border-bottom: 1px solid #c7d3e6; }
    .sec-case-head b { font-size: 0.82rem; color: #1e3a5f; }
    .sec-case-head span { font-size: 0.66rem; color: #5c6b80; margin-left: 8px; }
    .sec-items { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; padding: 12px 14px 14px; }
    .sec-item { display: flex; align-items: center; gap: 8px; background: var(--dt-warm); border: 1px solid var(--dt-border); border-radius: 9px; padding: 9px 10px; }
    .sec-item svg { width: 18px; height: 18px; color: #2563eb; flex-shrink: 0; }
    .sec-item span { font-size: 0.68rem; font-weight: 600; color: #1e3a5f; line-height: 1.25; }
    .sec-shield { position: absolute; top: -12px; right: -10px; width: 44px; filter: drop-shadow(0 4px 8px rgba(0,0,0,0.25)); }
    .sec-shield svg { display: block; width: 100%; height: auto; }
    .sec-conn { width: 0; height: 24px; margin: 0 auto; border-left: 2px dashed #0ea5a8; }
    .sec-member { display: inline-flex; align-items: center; gap: 8px; background: rgba(255,255,255,0.97); border-radius: 10px; padding: 8px 14px; box-shadow: 0 8px 20px -8px rgba(0,0,0,0.35); }
    .sec-member-av { width: 26px; height: 26px; border-radius: 50%; background: #8b5cf6; color: #fff; font-size: 0.52rem; font-weight: 700; display: grid; place-items: center; }
    .sec-member-info b { display: block; font-size: 0.66rem; color: #1e3a5f; }
    .sec-member-info i { font-style: normal; font-size: 0.54rem; color: #5c6b80; }
    .sec-member-check { font-size: 0.56rem; font-weight: 700; color: #0ea5a8; background: #e0f7f5; border-radius: 999px; padding: 2px 8px; }
    .sec-proofs { display: flex; flex-wrap: wrap; justify-content: center; gap: 10px 22px; }
    .sec-proof { display: flex; align-items: center; gap: 8px; font-size: 0.72rem; }
    .sec-proof svg { width: 18px; height: 18px; color: #93c5fd; flex-shrink: 0; }
    .sec-proof b { font-weight: 600; color: #fff; white-space: nowrap; }
    .sec-proof i { font-style: normal; color: rgba(255,255,255,0.55); font-size: 0.62rem; }
    /* entrance: highlight items, draw frame, close lock - opacity/transform only */
    .is-revealed .sec-i1 { animation: sec-hi 0.9s ease 0.8s both; }
    .is-revealed .sec-i2 { animation: sec-hi 0.9s ease 1.5s both; }
    .is-revealed .sec-i3 { animation: sec-hi 0.9s ease 2.2s both; }
    .is-revealed .sec-i4 { animation: sec-hi 0.9s ease 2.9s both; }
    @keyframes sec-hi { 0% { box-shadow: 0 0 0 0 rgba(14,165,168,0); } 40% { box-shadow: 0 0 0 4px rgba(14,165,168,0.35); border-color: #0ea5a8; } 100% { box-shadow: none; } }
    .is-revealed .sec-frame { animation: sec-frame-in 0.9s ease 3.4s both; }
    @keyframes sec-frame-in { from { box-shadow: 0 0 0 0 rgba(14,165,168,0); } 50% { box-shadow: 0 0 0 5px rgba(14,165,168,0.3); } to { box-shadow: none; } }
    .is-revealed .sec-shield { animation: sec-lockpop 0.5s cubic-bezier(0.34,1.56,0.64,1) 4.1s both; }
    @keyframes sec-lockpop { from { transform: scale(0.6); opacity: 0; } to { transform: none; opacity: 1; } }
    .is-revealed .sec-lockshackle { stroke-dasharray: 40; stroke-dashoffset: 40; animation: sec-shackle 0.5s ease 4.4s forwards; }
    @keyframes sec-shackle { to { stroke-dashoffset: 0; } }
    .is-revealed .sec-member, .is-revealed .sec-conn { animation: sec-mem 0.5s ease 4.9s both; }
    @keyframes sec-mem { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: none; } }
    @media (max-width: 720px) {
      .sec-illus { max-width: 340px; }
      .sec-case2 { width: 100%; }
      .sec-items { grid-template-columns: 1fr 1fr; gap: 6px; padding: 10px; }
      .sec-item { padding: 7px 8px; }
      .sec-item span { font-size: 0.62rem; }
      .sec-proofs { gap: 8px 14px; }
    }
    @media (max-width: 400px) {
      .sec-items { grid-template-columns: 1fr; }
    }
    @media (prefers-reduced-motion: reduce) {
      .is-revealed .sec-i1, .is-revealed .sec-i2, .is-revealed .sec-i3, .is-revealed .sec-i4,
      .is-revealed .sec-frame, .is-revealed .sec-shield, .is-revealed .sec-lockshackle,
      .is-revealed .sec-member, .is-revealed .sec-conn { animation: none !important; opacity: 1 !important; transform: none !important; }
      .sec-lockshackle { stroke-dashoffset: 0 !important; }
    }
    /* Compare checklist panel */
    .cmp-panel { margin: 40px 0 0; background: #fff; border: 1px solid var(--dt-border); border-radius: 18px; overflow: hidden; box-shadow: var(--dt-shadow); }
    .cmp-head { display: grid; grid-template-columns: 1fr 165px; }
    .cmp-h-q { padding: 16px 26px; font-size: 0.82rem; font-weight: 700; color: var(--dt-ink-secondary); }
    .cmp-h-a { padding: 16px 18px; font-size: 0.86rem; font-weight: 800; color: var(--dt-blue); background: #eef4fb; border-left: 1px solid var(--dt-border); text-align: center; }
    .cmp-row { display: grid; grid-template-columns: 1fr 165px; border-top: 1px solid var(--dt-border); }
    .cmp-row:nth-child(even) { background: #fafcfe; }
    .cmp-q { padding: 20px 26px; }
    .cmp-q-text { display: block; font-size: 1.06rem; font-weight: 600; color: var(--dt-ink); line-height: 1.45; }
    .cmp-q-sub { display: block; font-size: 0.94rem; color: var(--dt-ink-muted); margin-top: 6px; line-height: 1.5; max-width: 640px; }
    .cmp-a { display: grid; place-items: center; background: #f4f9fe; border-left: 1px solid var(--dt-border); padding: 14px 10px; }
    .cmp-check svg { width: 30px; height: 30px; }
    .cmp-ck-circle { fill: #e0f7f5; stroke: #0ea5a8; stroke-width: 1.4; }
    .cmp-ck-path { stroke: #0ea5a8; stroke-width: 2.6; stroke-linecap: round; stroke-linejoin: round; stroke-dasharray: 16; stroke-dashoffset: 0; }
    .is-revealed .cmp-ck-path { animation: cmp-draw 0.45s ease 0.15s; }
    @keyframes cmp-draw { from { stroke-dashoffset: 16; } to { stroke-dashoffset: 0; } }
    .cmp-note { padding: 12px 26px; font-size: 0.72rem; color: var(--dt-ink-muted); border-top: 1px solid var(--dt-border); }
    .cmp-sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0,0,0,0); white-space: nowrap; }
    @media (max-width: 620px) {
      .cmp-head, .cmp-row { grid-template-columns: 1fr 84px; }
      .cmp-h-a { font-size: 0.7rem; padding: 12px 8px; }
      .cmp-q { padding: 13px 16px; }
      .cmp-check svg { width: 26px; height: 26px; }
    }
    @media (prefers-reduced-motion: reduce) { .cmp-ck-path { stroke-dashoffset: 0 !important; animation: none !important; } }

    /* Overview video */
    .video-section { background: #fff; text-align: center; }
    .video-section .lead { margin-left: auto; margin-right: auto; }
    .video-wrap { max-width: 900px; margin: 44px auto 0; }
    .video-frame { position: relative; width: 100%; aspect-ratio: 16 / 9; border-radius: 18px; overflow: hidden; background: #0f172a; border: 1px solid var(--dt-border); box-shadow: var(--dt-shadow); }
    .video-frame iframe { position: absolute; inset: 0; width: 100%; height: 100%; border: 0; display: block; }
    .video-poster { position: absolute; inset: 0; width: 100%; height: 100%; padding: 0; border: 0; background: #0f172a; cursor: pointer; display: block; }
    .video-poster img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; opacity: 0.92; }
    .video-play { position: absolute; inset: 0; margin: auto; width: 76px; height: 76px; border-radius: 50%; background: rgba(30,64,175,0.92); display: grid; place-items: center; box-shadow: 0 12px 32px rgba(0,0,0,0.35); transition: transform 0.18s ease, background 0.2s ease; }
    .video-poster:hover .video-play, .video-poster:focus-visible .video-play { transform: scale(1.06); background: var(--dt-blue-light); }
    .video-poster:focus-visible { outline: 3px solid var(--dt-blue-light); outline-offset: -3px; }
    .video-play svg { width: 30px; height: 30px; fill: #fff; margin-left: 4px; }
    .video-fallback { margin-top: 14px; font-size: 0.85rem; color: var(--dt-ink-muted); }
    .video-fallback a { color: var(--dt-blue); font-weight: 600; text-decoration: underline; }
    .video-fallback a:hover { color: var(--dt-blue-light); }
    .video-fallback a:focus-visible { outline: 2px solid var(--dt-blue-light); outline-offset: 2px; border-radius: 4px; }
    .video-cta { margin-top: 30px; }
    @media (max-width: 720px) {
      .video-play { width: 60px; height: 60px; }
      .video-play svg { width: 24px; height: 24px; }
    }
  </style>
</head>
<body>

  <header class="site-header">
    <div class="container">
      <a href="<?= $baseUrl ?>" class="site-logo" aria-label="<?php echo htmlspecialchars(t('marketing.accessibility.home_aria')); ?>">
        <img src="<?= htmlspecialchars(brandAssetUrl('logo_standard', $baseUrl)) ?>" alt="<?php echo htmlspecialchars(t('marketing.accessibility.logo_alt')); ?>">
      </a>
      <nav class="site-nav" aria-label="<?php echo htmlspecialchars(t('marketing.navigation.primary_nav')); ?>">
        <a href="#how-it-works"><?php echo t('marketing.navigation.how_it_works'); ?></a>
        <a href="#pricing"><?php echo t('marketing.navigation.pricing'); ?></a>
        <span class="nav-divider" aria-hidden="true"></span>
        <a href="<?= $baseUrl . ($articleUrls['page_resources'] ?? 'resources') ?>"><?php echo t('marketing.navigation.resources'); ?></a>
        <a href="<?= $baseUrl ?>login.php"><?php echo t('marketing.navigation.sign_in'); ?></a>
        <a href="<?= $signupUrl ?>" class="nav-cta"><?php echo t('marketing.navigation.start_free'); ?></a>
        <?php echo renderLanguageSelector('api/set-session-locale.php', getResolvedLocale(), false); ?>
      </nav>
      <div class="nav-collapsed">
        <a href="<?= $signupUrl ?>" class="nav-cta"><?php echo t('marketing.navigation.start_free'); ?></a>
        <button type="button" class="nav-toggle" id="nav-menu-toggle" aria-expanded="false" aria-controls="nav-menu" aria-label="<?php echo htmlspecialchars(t('marketing.navigation.menu_open')); ?>">
          <svg width="20" height="20" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><line x1="2.5" y1="5" x2="17.5" y2="5"/><line x1="2.5" y1="10" x2="17.5" y2="10"/><line x1="2.5" y1="15" x2="17.5" y2="15"/></svg>
        </button>
      </div>
    </div>
    <div class="nav-menu" id="nav-menu" hidden>
      <nav aria-label="<?php echo htmlspecialchars(t('marketing.navigation.primary_nav')); ?>">
        <a class="nav-link" href="#how-it-works"><?php echo t('marketing.navigation.how_it_works'); ?></a>
        <a class="nav-link" href="#pricing"><?php echo t('marketing.navigation.pricing'); ?></a>
        <a class="nav-link" href="<?= $baseUrl . ($articleUrls['page_resources'] ?? 'resources') ?>"><?php echo t('marketing.navigation.resources'); ?></a>
        <a class="nav-link" href="<?= $baseUrl ?>login.php"><?php echo t('marketing.navigation.sign_in'); ?></a>
      </nav>
      <div class="nav-menu-lang"><?php echo renderLanguageSelector('api/set-session-locale.php?nav=mobile', getResolvedLocale(), false); ?></div>
    </div>
  </header>

  <section class="hero">
    <div class="container">
      <h1><?php echo t('marketing.hero.title'); ?></h1>
      <p class="lead"><?php echo t('marketing.hero.lead'); ?></p>
      <div class="hero-actions">
        <a href="<?= $signupUrl ?>" class="btn btn-primary"><?php echo t('marketing.hero.start_free'); ?></a>
        <a href="#how-it-works" class="btn btn-secondary"><?php echo t('marketing.hero.see_how'); ?></a>
      </div>
      <?php if ($marketLanding === ''): ?>
      <p class="hero-trial-terms"><?php echo t('marketing.cta.no_credit_card'); ?></p>
      <?php endif; ?>
      <?php if ($marketLanding !== ''): ?>
      <p class="market-note"><?php echo t('market_landing.shared.' . $marketLanding . '_note'); ?></p>
      <?php endif; ?>

      <div class="product-preview">
        <div class="app-header">
          <div class="app-brand">
            <img src="<?= htmlspecialchars(brandAssetUrl('logo_standard')) ?>" alt="" aria-hidden="true">
          </div>
          <span class="app-header-right">
            <span class="app-practice">Demo Dental Practice</span>
          </span>
        </div>
        <div class="app-tabs" role="tablist" aria-label="Product preview">
          <button class="app-tab active" id="demo-tab-cases" role="tab" aria-selected="true" aria-controls="demo-cases">Cases</button>
          <button class="app-tab" id="demo-tab-insights" role="tab" aria-selected="false" aria-controls="demo-insights" tabindex="-1">Insights</button>
          <span class="app-filter" id="demo-filter">Filters: All Cases</span>
        </div>
        <div class="app-views" id="demo-views">
          <div class="app-view active" id="demo-cases" role="tabpanel" aria-labelledby="demo-tab-cases">
            <div class="app-board">
              <div class="demo-toolbar">
                <div class="demo-view-toggle" role="group" aria-label="Case view">
                  <button type="button" id="demo-view-board" class="active" aria-pressed="true">Board</button>
                  <button type="button" id="demo-view-list" aria-pressed="false">List</button>
                </div>
              </div>
              <div id="demo-board-view">
              <div class="board">
                <div class="board-col">
                  <div class="board-stage stage-originated"><span>Originated</span><span class="stage-count">2</span></div>
                  <div class="case-card appt">
                    <h4>Hannah Lindqvist</h4>
                    <div class="case-type">Crown</div>
                    <div class="case-meta">Due: Mar 12</div>
                    <div class="case-meta">Patient Appt: Mar 10</div>
                    <div class="case-meta">Precision Dental Lab &middot; Dr. Rivera</div>
                    <span class="case-flag flag-appt">Appt Risk</span>
                  </div>
                  <div class="case-card">
                    <h4>Michael Torres</h4>
                    <div class="case-type">Implant</div>
                    <div class="case-meta">Due: Mar 18</div>
                    <div class="case-meta">Front Desk &middot; Atlas Dental Lab</div>
                  </div>
                </div>

                <div class="board-col">
                  <div class="board-stage stage-lab"><span>Sent To External Lab</span><span class="stage-count">2</span></div>
                  <div class="case-card late">
                    <h4>Justin Vance</h4>
                    <div class="case-type">Partial</div>
                    <div class="case-meta">Due: Mar 16</div>
                    <div class="case-meta">Precision Dental Lab</div>
                    <div class="case-meta">Revision 2</div>
                    <span class="case-flag flag-late">Late</span>
                  </div>
                  <div class="case-card">
                    <h4>Emily Sanders</h4>
                    <div class="case-type">Bridge</div>
                    <div class="case-meta">Due: Mar 18</div>
                    <div class="case-meta">Dr. Chen &middot; SmileCraft Lab</div>
                    <span class="case-flag flag-needs-review">Needs Review</span>
                  </div>
                </div>

                <div class="board-col hide-mobile">
                  <div class="board-stage stage-designed"><span>Designed</span><span class="stage-count">2</span></div>
                  <div class="case-card appt">
                    <h4>Sofia Patel</h4>
                    <div class="case-type">Veneer</div>
                    <div class="case-meta">Due: Mar 22</div>
                    <div class="case-meta">Patient Appt: Mar 14</div>
                    <div class="case-meta">Design Team</div>
                    <span class="case-flag flag-appt">Appt Risk</span>
                  </div>
                  <div class="case-card">
                    <h4>David Okafor</h4>
                    <div class="case-type">Crown</div>
                    <div class="case-meta">Due: Mar 23</div>
                    <div class="case-meta">Dr. Lin</div>
                  </div>
                </div>

                <div class="board-col hide-mobile">
                  <div class="board-stage stage-manufactured"><span>Manufactured</span><span class="stage-count">3</span></div>
                  <div class="case-card">
                    <h4>Ava Moreno</h4>
                    <div class="case-type">Crown</div>
                    <div class="case-meta">Due: Mar 24</div>
                    <div class="case-meta">Precision Dental Lab</div>
                  </div>
                  <div class="case-card due">
                    <h4>Noah Kim</h4>
                    <div class="case-type">Inlay</div>
                    <div class="case-meta">Due: Mar 26</div>
                    <div class="case-meta">Dr. Ortiz</div>
                    <span class="case-flag flag-due">Due Soon</span>
                  </div>
                  <div class="case-card">
                    <h4>Olivia Brooks</h4>
                    <div class="case-type">Onlay</div>
                    <div class="case-meta">Due: Mar 28</div>
                    <div class="case-meta">Dr. Patel</div>
                  </div>
                </div>

                <div class="board-col hide-mobile">
                  <div class="board-stage stage-received"><span>Received From External Lab</span><span class="stage-count">2</span></div>
                  <div class="case-card">
                    <h4>Marcus Webb</h4>
                    <div class="case-type">Implant</div>
                    <div class="case-meta">Seat: Mar 27</div>
                    <div class="case-meta">Patient Appt: Mar 19</div>
                    <div class="case-meta">Dr. Patel</div>
                  </div>
                  <div class="case-card">
                    <h4>Grace Hall</h4>
                    <div class="case-type">Bridge</div>
                    <div class="case-meta">Seat: Mar 29</div>
                    <div class="case-meta">Dr. Chen</div>
                  </div>
                </div>

                <div class="board-col hide-mobile">
                  <div class="board-stage stage-delivered"><span>Delivered</span><span class="stage-count">1</span></div>
                  <div class="case-card">
                    <h4>Isabella Reed</h4>
                    <div class="case-type">Crown</div>
                    <div class="case-meta">Delivered: Mar 4</div>
                    <div class="case-meta">Dr. Chen</div>
                    <span class="case-flag flag-reviewed">Reviewed</span>
                  </div>
                </div>
              </div>
              </div>

              <div id="demo-list-view" hidden>
                <div class="demo-list" role="table" aria-label="Case list preview">
                  <div class="demo-list-row demo-list-head" role="row">
                    <span aria-hidden="true"></span>
                    <span role="columnheader">Patient</span>
                    <span role="columnheader">Type</span>
                    <span role="columnheader" class="optional">Status</span>
                    <span role="columnheader" class="optional">Due</span>
                    <span role="columnheader">Review</span>
                  </div>
                  <div class="demo-list-row" role="row">
                    <span class="demo-caret" aria-hidden="true">&#9662;</span>
                    <span class="demo-list-name">Justin Vance</span>
                    <span>Partial</span>
                    <span class="optional"><span class="demo-list-status is-late">Sent To External Lab</span></span>
                    <span class="optional">Mar 16</span>
                    <span><span class="review-chip needs-review">Needs Review</span></span>
                  </div>
                  <div class="demo-list-detail">
                    <span><strong>Created</strong> Mar 2 &middot; Dr. Rivera</span>
                    <span><strong>Status Changed</strong> Mar 6</span>
                    <span><strong>Lab</strong> Precision Dental Lab</span>
                    <span><strong>Files</strong> shade_photo.jpg &middot; rx_form.pdf</span>
                    <span><strong>Notes</strong> Shade mismatch &mdash; verify photos before remake.</span>
                    <span><strong>Latest comment</strong> Front Desk: &ldquo;Lab confirmed the revision ships Mar 12.&rdquo;</span>
                  </div>
                  <div class="demo-list-row" role="row">
                    <span class="demo-caret" aria-hidden="true">&#9656;</span>
                    <span class="demo-list-name">Hannah Lindqvist</span>
                    <span>Crown</span>
                    <span class="optional"><span class="demo-list-status is-due">Originated</span></span>
                    <span class="optional">Mar 12</span>
                    <span><span class="review-chip needs-review">Needs Review</span></span>
                  </div>
                  <div class="demo-list-row" role="row">
                    <span class="demo-caret" aria-hidden="true">&#9656;</span>
                    <span class="demo-list-name">Sofia Patel</span>
                    <span>Veneer</span>
                    <span class="optional"><span class="demo-list-status">Designed</span></span>
                    <span class="optional">Mar 22</span>
                    <span><span class="review-chip reviewed">Reviewed</span></span>
                  </div>
                  <div class="demo-list-row" role="row">
                    <span class="demo-caret" aria-hidden="true">&#9656;</span>
                    <span class="demo-list-name">Marcus Webb</span>
                    <span>Implant</span>
                    <span class="optional"><span class="demo-list-status">Received</span></span>
                    <span class="optional">Mar 27</span>
                    <span><span class="review-chip reviewed">Reviewed</span></span>
                  </div>
                  <div class="demo-list-row" role="row">
                    <span class="demo-caret" aria-hidden="true">&#9656;</span>
                    <span class="demo-list-name">Isabella Reed</span>
                    <span>Crown</span>
                    <span class="optional"><span class="demo-list-status">Delivered</span></span>
                    <span class="optional">Mar 4</span>
                    <span><span class="review-chip reviewed">Reviewed</span></span>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <div class="app-view" id="demo-insights" role="tabpanel" aria-labelledby="demo-tab-insights" aria-hidden="true">
            <div class="demo-insights">
              <div class="di-header">
                <h3>Insights</h3>
                <p>Practice and lab performance in one place</p>
              </div>

              <div class="di-metrics" id="di-metrics">
                <div class="di-metric" data-target="11" data-prefix="">
                  <div class="di-metric-value" data-value="11">0</div>
                  <div class="di-metric-label">Active Cases</div>
                </div>
                <div class="di-metric due" data-target="1" data-prefix="">
                  <div class="di-metric-value" data-value="1">0</div>
                  <div class="di-metric-label">Due Soon</div>
                </div>
                <div class="di-metric late" data-target="1" data-prefix="">
                  <div class="di-metric-value" data-value="1">0</div>
                  <div class="di-metric-label">Late</div>
                </div>
                <div class="di-metric delivered" data-target="1" data-prefix="">
                  <div class="di-metric-value" data-value="1">0</div>
                  <div class="di-metric-label">Delivered</div>
                </div>
              </div>

              <div class="di-charts">
                <div class="di-chart">
                  <div class="di-chart-title">Case Flow Status</div>
                  <div class="di-donut" id="di-donut">
                    <svg viewBox="0 0 100 100" aria-label="Case flow status donut chart">
                      <circle class="di-donut-track" cx="50" cy="50" r="40"></circle>
                      <circle class="di-donut-seg" cx="50" cy="50" r="40" stroke="#22c55e" stroke-dasharray="0 251.2" data-pct="59" transform="rotate(-90 50 50)"></circle>
                      <circle class="di-donut-seg" cx="50" cy="50" r="40" stroke="#3b82f6" stroke-dasharray="0 251.2" data-pct="8" transform="rotate(-90 50 50)"></circle>
                      <circle class="di-donut-seg" cx="50" cy="50" r="40" stroke="#8b5cf6" stroke-dasharray="0 251.2" data-pct="17" transform="rotate(-90 50 50)"></circle>
                      <circle class="di-donut-seg" cx="50" cy="50" r="40" stroke="#dc2626" stroke-dasharray="0 251.2" data-pct="8" transform="rotate(-90 50 50)"></circle>
                      <circle class="di-donut-seg" cx="50" cy="50" r="40" stroke="#14b8a6" stroke-dasharray="0 251.2" data-pct="8" transform="rotate(-90 50 50)"></circle>
                    </svg>
                  </div>
                  <div class="di-legend" aria-hidden="true">
                    <span><span class="di-legend-dot" style="background:#22c55e"></span>On Track (7)</span>
                    <span><span class="di-legend-dot" style="background:#3b82f6"></span>Due Soon (1)</span>
                    <span><span class="di-legend-dot" style="background:#8b5cf6"></span>Appt Risk (2)</span>
                    <span><span class="di-legend-dot" style="background:#dc2626"></span>Late (1)</span>
                    <span><span class="di-legend-dot" style="background:#14b8a6"></span>Delivered (1)</span>
                  </div>
                </div>

                <div class="di-chart">
                  <div class="di-chart-title">Monthly Case Volume</div>
                  <div class="di-line-chart" id="di-line-chart">
                    <svg viewBox="0 0 240 140" aria-label="Monthly case volume chart">
                      <defs>
                        <linearGradient id="diAreaGradient" x1="0" y1="0" x2="0" y2="1">
                          <stop offset="0%" stop-color="rgba(30,64,175,0.18)"></stop>
                          <stop offset="100%" stop-color="rgba(30,64,175,0)"></stop>
                        </linearGradient>
                      </defs>
                      <line class="di-line-grid" x1="0" y1="35" x2="240" y2="35"></line>
                      <line class="di-line-grid" x1="0" y1="70" x2="240" y2="70"></line>
                      <line class="di-line-grid" x1="0" y1="105" x2="240" y2="105"></line>
                      <path class="di-line-area" d="M0,140 L0,110 C40,100 80,90 120,70 S200,40 240,20 L240,140 Z" style="fill:url(#diAreaGradient)"></path>
                      <path class="di-line-path" d="M0,110 C40,100 80,90 120,70 S200,40 240,20"></path>
                      <circle class="di-line-dot" cx="0" cy="110" r="3"></circle>
                      <circle class="di-line-dot" cx="120" cy="70" r="3"></circle>
                      <circle class="di-line-dot" cx="240" cy="20" r="3"></circle>
                      <text x="0" y="135" font-size="8" fill="#6b7280">Jan</text>
                      <text x="110" y="135" font-size="8" fill="#6b7280">Feb</text>
                      <text x="225" y="135" font-size="8" fill="#6b7280">Mar</text>
                    </svg>
                  </div>
                </div>
              </div>

              <div class="di-split">
                <div class="di-card">
                  <h4>Practice &amp; Lab Performance</h4>
                  <div class="di-kpis">
                    <div class="di-kpi">
                      <div class="di-kpi-value">2</div>
                      <div class="di-kpi-label">Appointment Risk</div>
                    </div>
                    <div class="di-kpi">
                      <div class="di-kpi-value">8.2 <small style="font-size:0.65rem;font-weight:500;color:var(--dt-ink-muted)">days</small></div>
                      <div class="di-kpi-label">Avg. Lab Turnaround</div>
                    </div>
                  </div>
                  <div style="margin-top:12px;">
                    <div class="di-bar">
                      <div class="di-bar-label">Precision</div>
                      <div class="di-bar-track"><div class="di-bar-fill" style="background:#3b82f6;" data-width="45"></div></div>
                      <div class="di-bar-value">5</div>
                    </div>
                    <div class="di-bar">
                      <div class="di-bar-label">Atlas</div>
                      <div class="di-bar-track"><div class="di-bar-fill" style="background:#8b5cf6;" data-width="18"></div></div>
                      <div class="di-bar-value">2</div>
                    </div>
                    <div class="di-bar">
                      <div class="di-bar-label">SmileCraft</div>
                      <div class="di-bar-track"><div class="di-bar-fill" style="background:#14b8a6;" data-width="18"></div></div>
                      <div class="di-bar-value">2</div>
                    </div>
                    <div class="di-bar">
                      <div class="di-bar-label">In-House</div>
                      <div class="di-bar-track"><div class="di-bar-fill" style="background:#f59e0b;" data-width="18"></div></div>
                      <div class="di-bar-value">2</div>
                    </div>
                  </div>
                </div>

                <div class="di-card">
                  <h4>Turnaround Trend</h4>
                  <div class="di-line-chart" id="di-trend-chart" style="height:120px;">
                    <svg viewBox="0 0 200 120" aria-label="Average turnaround trend">
                      <line class="di-line-grid" x1="0" y1="30" x2="200" y2="30"></line>
                      <line class="di-line-grid" x1="0" y1="60" x2="200" y2="60"></line>
                      <line class="di-line-grid" x1="0" y1="90" x2="200" y2="90"></line>
                      <defs>
                        <linearGradient id="diAreaGradient2" x1="0" y1="0" x2="0" y2="1">
                          <stop offset="0%" stop-color="rgba(30,64,175,0.18)"></stop>
                          <stop offset="100%" stop-color="rgba(30,64,175,0)"></stop>
                        </linearGradient>
                      </defs>
                      <path class="di-line-area" d="M0,120 L0,100 C50,95 100,85 150,55 S175,35 200,25 L200,120 Z" style="fill:url(#diAreaGradient2)"></path>
                      <path class="di-line-path" d="M0,100 C50,95 100,85 150,55 S175,35 200,25"></path>
                      <circle class="di-line-dot" cx="0" cy="100" r="3"></circle>
                      <circle class="di-line-dot" cx="100" cy="85" r="3"></circle>
                      <circle class="di-line-dot" cx="200" cy="25" r="3"></circle>
                      <text x="0" y="115" font-size="8" fill="#6b7280">Wk 1</text>
                      <text x="90" y="115" font-size="8" fill="#6b7280">Wk 2</text>
                      <text x="180" y="115" font-size="8" fill="#6b7280">Wk 3</text>
                    </svg>
                  </div>
                </div>
              </div>

              <div class="di-smart">
                <div class="di-smart-icon">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3v18h18"/><path d="M7 14l4-4 4 3 5-6"/></svg>
                </div>
                <div>
                  <h4>On-Time Delivery</h4>
                  <p>94% of cases delivered on or before the due date this month. Average lab turnaround is 8.2 days, with Precision Dental Lab the fastest at 6.9.</p>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>

  <section id="problem" class="section problem">
    <div class="container">
      <div class="problem-grid">
        <div>
          <span class="eyebrow"><?php echo t('marketing.problem.eyebrow'); ?></span>
          <h2><?php echo t('marketing.problem.title'); ?></h2>
          <p class="lead"><?php echo t('marketing.problem.lead'); ?></p>
          <p class="problem-outcome"><?php echo t('marketing.problem.outcome'); ?></p>
        </div>
        <div class="problem-visual" id="problem-visual">
          <div class="pv-stage" aria-hidden="true">
            <svg class="pv-trails" viewBox="0 0 480 380" preserveAspectRatio="none" aria-hidden="true">
              <path class="pv-trail" d="M40,300 C120,180 260,340 430,120" />
              <path class="pv-trail" d="M30,90 C160,30 300,210 450,270" />
              <path class="pv-trail" d="M60,200 C180,140 240,300 400,190" />
            </svg>

            <div class="pv-obj pv-o1"><div class="pv-wob">
              <svg viewBox="0 0 64 110"><rect x="6" y="4" width="52" height="102" rx="10" fill="#fff" stroke="#1e3a5f" stroke-width="2.5"/><rect x="10" y="14" width="44" height="80" rx="4" fill="#eef4fb"/><circle cx="32" cy="100" r="3.5" fill="#1e3a5f"/><rect x="16" y="24" width="26" height="12" rx="6" fill="#2563eb"/><rect x="22" y="44" width="26" height="12" rx="6" fill="#dbe7f6" stroke="#1e3a5f" stroke-width="1.6"/><rect x="16" y="64" width="30" height="12" rx="6" fill="#2563eb"/></svg>
            </div></div>

            <div class="pv-obj pv-o2"><div class="pv-wob">
              <svg viewBox="0 0 80 60"><g transform="rotate(-18 40 30)"><path d="M18 44 L18 30 Q18 12 40 12 Q62 12 62 30 L62 44" fill="none" stroke="#1e3a5f" stroke-width="3"/><rect x="10" y="38" width="18" height="14" rx="7" fill="#8b5cf6" stroke="#1e3a5f" stroke-width="2"/><rect x="52" y="38" width="18" height="14" rx="7" fill="#8b5cf6" stroke="#1e3a5f" stroke-width="2"/><path d="M64 8 q6 -6 12 -2 M68 14 q8 -8 16 -4" stroke="#f59e0b" stroke-width="2.4" fill="none" stroke-linecap="round"/></g></svg>
            </div></div>

            <div class="pv-obj pv-o3"><div class="pv-wob">
              <svg viewBox="0 0 84 60"><rect x="4" y="8" width="76" height="46" rx="6" fill="#fff" stroke="#1e3a5f" stroke-width="2.5"/><path d="M8 12 L42 38 L76 12" fill="none" stroke="#2563eb" stroke-width="2.5" stroke-linecap="round"/><rect x="4" y="8" width="76" height="46" rx="6" fill="none" stroke="#1e3a5f" stroke-width="2.5"/></svg>
            </div></div>

            <div class="pv-obj pv-o4"><div class="pv-wob">
              <svg viewBox="0 0 96 62"><ellipse cx="48" cy="50" rx="44" ry="10" fill="#dbe7f6" stroke="#1e3a5f" stroke-width="2"/><rect x="30" y="16" width="36" height="30" rx="5" fill="#fef3e2" stroke="#1e3a5f" stroke-width="2.2"/><path d="M34 30 q6 -8 12 0 M50 30 q6 -8 12 0" fill="none" stroke="#f59e0b" stroke-width="2.2"/><path d="M36 40 q4 -4 8 0 M52 40 q4 -4 8 0" fill="none" stroke="#f59e0b" stroke-width="2"/></svg>
            </div></div>

            <div class="pv-obj pv-o5"><div class="pv-wob">
              <svg viewBox="0 0 84 64"><rect x="18" y="10" width="44" height="38" rx="4" fill="#eef4fb" stroke="#1e3a5f" stroke-width="2.2" transform="rotate(-8 40 29)"/><rect x="26" y="16" width="44" height="38" rx="4" fill="#fff" stroke="#1e3a5f" stroke-width="2.2" transform="rotate(4 48 35)"/><ellipse cx="48" cy="34" rx="9" ry="12" fill="#0ea5a8" transform="rotate(4 48 35)"/></svg>
            </div></div>

            <div class="pv-obj pv-o6"><div class="pv-wob">
              <svg viewBox="0 0 62 78"><path d="M8 4 h46 v70 l-8 -6 -8 6 -8 -6 -8 6 -8 -6 -6 4 z" fill="#fff" stroke="#1e3a5f" stroke-width="2.2"/><rect x="15" y="14" width="32" height="4" rx="2" fill="#1e3a5f"/><rect x="15" y="26" width="24" height="3" rx="1.5" fill="#8b9bb4"/><rect x="15" y="34" width="28" height="3" rx="1.5" fill="#8b9bb4"/><rect x="15" y="42" width="20" height="3" rx="1.5" fill="#8b9bb4"/><rect x="15" y="54" width="18" height="10" rx="2" fill="none" stroke="#0ea5a8" stroke-width="1.6"/></svg>
            </div></div>

            <div class="pv-obj pv-o7"><div class="pv-wob">
              <svg viewBox="0 0 72 68"><rect x="4" y="12" width="64" height="52" rx="7" fill="#fff" stroke="#1e3a5f" stroke-width="2.5"/><rect x="4" y="12" width="64" height="14" rx="7" fill="#2563eb"/><rect x="14" y="6" width="5" height="12" rx="2.5" fill="#1e3a5f"/><rect x="53" y="6" width="5" height="12" rx="2.5" fill="#1e3a5f"/><circle cx="36" cy="46" r="9" fill="#eef4fb" stroke="#0ea5a8" stroke-width="2"/></svg>
            </div></div>

            <div class="pv-obj pv-o8"><div class="pv-wob">
              <svg viewBox="0 0 66 62"><rect x="8" y="6" width="50" height="50" rx="5" fill="#fde68a" stroke="#1e3a5f" stroke-width="2.2" transform="rotate(6 33 31)"/><rect x="18" y="18" width="30" height="4" rx="2" fill="#b45309" transform="rotate(6 33 31)"/><rect x="18" y="28" width="24" height="4" rx="2" fill="#b45309" transform="rotate(6 33 31)"/><rect x="18" y="38" width="27" height="4" rx="2" fill="#b45309" transform="rotate(6 33 31)"/></svg>
            </div></div>

            <div class="pv-obj pv-o9"><div class="pv-wob">
              <svg viewBox="0 0 76 56"><rect x="4" y="6" width="68" height="44" rx="5" fill="#fff" stroke="#1e3a5f" stroke-width="2.2"/><path d="M27 6 v44 M50 6 v44 M4 20 h68 M4 35 h68" stroke="#c7d3e6" stroke-width="1.6"/><rect x="31" y="23" width="16" height="9" fill="#8b5cf6" opacity="0.55"/><rect x="7" y="38" width="16" height="9" fill="#2563eb" opacity="0.45"/></svg>
            </div></div>
          </div>
          <button type="button" class="pv-toggle" id="pvToggle" aria-pressed="false"><?php echo t('marketing.problem.anim_pause'); ?></button>
        </div>
      </div>
    </div>
  </section>


  <section id="how-it-works" class="section<?php echo $showLandingWalkthrough ? '' : ' video-section'; ?>">
    <div class="container">
      <?php if ($showLandingWalkthrough): ?>
      <span class="eyebrow" data-reveal><?php echo t('marketing.walkthrough.eyebrow'); ?></span>
      <h2 data-reveal><?php echo t('marketing.walkthrough.title'); ?></h2>
      <p class="lead" data-reveal><?php echo t('marketing.walkthrough.lead'); ?></p>
      <div class="hw-walk" id="hwWalk">
        <ol class="hw-steps" role="tablist" aria-label="<?php echo htmlspecialchars(t('marketing.walkthrough.steps_aria')); ?>">
          <?php for ($i = 1; $i <= 7; $i++): ?>
          <li><button type="button" role="tab" class="hw-step" data-step="<?php echo $i; ?>" aria-selected="<?php echo $i === 1 ? 'true' : 'false'; ?>">
            <span class="hw-step-num"><?php echo $i; ?></span>
            <span class="hw-step-label"><?php echo t('marketing.walkthrough.step' . $i . '_title'); ?></span>
          </button></li>
          <?php endfor; ?>
        </ol>
        <div class="hw-main">
          <h3 class="hw-scene-title" id="hwSceneTitle"><?php echo t('marketing.walkthrough.step1_title'); ?></h3>
          <p class="hw-scene-copy" id="hwSceneCopy"><?php echo t('marketing.walkthrough.step1_copy'); ?></p>
                              <div class="hw-stage" id="hwStage" aria-hidden="true">

            <!-- SCENE 1: add stage + rename -->
            <div class="hw-scene hw-active" data-scene="1">
              <div class="hw1-board">
                <div class="hw1-col"><div class="hw1-head"><span class="hw1-name hw1-name-new"><i class="hw1-n0"><?php echo t('marketing.walkthrough.stage_new'); ?></i><i class="hw1-n1"><?php echo t('marketing.walkthrough.stage_ready'); ?></i></span><span class="hw1-edit">✎</span></div>
                  <div class="hw1-card">Crown #14</div><div class="hw1-card">Bridge #7</div></div>
                <div class="hw1-col"><div class="hw1-head"><span class="hw1-name"><?php echo t('marketing.walkthrough.stage_lab'); ?></span></div>
                  <div class="hw1-card">Inlay #2</div></div>
                <div class="hw1-col hw1-qc"><div class="hw1-head"><span class="hw1-name hw1-qcname"><?php echo t('marketing.walkthrough.qc_stage'); ?></span></div>
                  <div class="hw1-card hw1-card-ghost">—</div></div>
                <div class="hw1-col"><div class="hw1-head"><span class="hw1-name"><?php echo t('marketing.walkthrough.stage_done'); ?></span></div>
                  <div class="hw1-card">Crown #9</div></div>
              </div>
              <div class="hw1-addbtn">+ <?php echo t('marketing.walkthrough.add_stage'); ?></div>
              <div class="hw1-cap hw1-cap1"><?php echo t('marketing.walkthrough.cap_addstage'); ?></div>
              <div class="hw1-cap hw1-cap2"><?php echo t('marketing.walkthrough.cap_rename'); ?></div>
              <div class="hw-cursor"><svg viewBox="0 0 18 18" width="34" height="34"><path d="M2 1.5 L2 14.5 L5.2 11.6 L7.6 16.4 L10.2 15 L7.7 10 L12.6 10 Z" fill="#1e3a5f" stroke="#fff" stroke-width="1.3" stroke-linejoin="round"/></svg></div>
            </div>

            <!-- SCENE 2: invite + roster (unchanged) -->
                        <!-- SCENE 2: invite + roster -->
            <div class="hw-scene" data-scene="2" hidden>
              <div class="hw-cursor"><svg viewBox="0 0 18 18" width="18" height="18"><path d="M2 1.5 L2 14.5 L5.2 11.6 L7.6 16.4 L10.2 15 L7.7 10 L12.6 10 Z" fill="#1e3a5f" stroke="#fff" stroke-width="1.3" stroke-linejoin="round"/></svg></div>
              <div class="hw-team">
                <div class="hw-inviteX">
                  <div class="hw-field"><span class="hw-field-text"><i class="hw-e1"></i><i class="hw-e2"></i><i class="hw-e3"></i></span><span class="hw-btn-mini hw-invbtn"><?php echo t('marketing.walkthrough.invite_btn'); ?></span></div>
                  <div class="hw2-headwrap"><span class="hw2-head hw2-h1"><?php echo t('marketing.walkthrough.invite_head'); ?></span><span class="hw2-head hw2-h2"><?php echo t('marketing.walkthrough.invite_head_lab'); ?></span></div>
                </div>
                <div class="hw-roster">
                  <div class="hw-panel-head"><?php echo t('marketing.walkthrough.roster_head'); ?></div>
                  <div class="hw-person"><span class="hw-av hw-av-b">AR</span><span class="hw-p-info"><b>Dr. Alex Rivera</b><i><?php echo t('marketing.walkthrough.role_dentist'); ?> · <?php echo t('marketing.walkthrough.org_yours'); ?></i></span></div>
                  <div class="hw-person hw-j1"><span class="hw-av hw-av-p">MC</span><span class="hw-p-info"><b>Maya Chen</b><i><?php echo t('marketing.walkthrough.role_coord'); ?> · <?php echo t('marketing.walkthrough.org_yours'); ?></i></span><span class="hw-status"><i class="hw-st-inv"><?php echo t('marketing.walkthrough.invited'); ?></i><i class="hw-st-join"><?php echo t('marketing.walkthrough.joined'); ?></i></span></div>
                  <div class="hw-person hw-j2"><span class="hw-av hw-av-b">JL</span><span class="hw-p-info"><b>Jordan Lee</b><i><?php echo t('marketing.walkthrough.role_member'); ?> · <?php echo t('marketing.walkthrough.org_yours'); ?></i></span><span class="hw-status"><i class="hw-st-inv"><?php echo t('marketing.walkthrough.invited'); ?></i><i class="hw-st-join"><?php echo t('marketing.walkthrough.joined'); ?></i></span></div>
                  <div class="hw-person hw-j3 hw-person-lab"><span class="hw-av hw-av-t">AM</span><span class="hw-p-info"><b>Alex Morgan</b><i><?php echo t('marketing.walkthrough.role_labpartner'); ?> · <?php echo t('marketing.walkthrough.org_lab'); ?></i></span><span class="hw-status"><i class="hw-st-inv"><?php echo t('marketing.walkthrough.invited'); ?></i><i class="hw-st-join"><?php echo t('marketing.walkthrough.joined'); ?></i></span></div>
                </div>
              </div>
            </div>
<!-- SCENE 3: three creation paths -->
                        <!-- SCENE 3: three creation paths -->
            <div class="hw-scene" data-scene="3" hidden>
              <div class="hw3-lanes">
                <div class="hw3-lane hw3-l1">
                  <div class="hw3-src">
                    <svg viewBox="0 0 120 76" class="hw3-art"><rect x="14" y="6" width="92" height="56" rx="6" fill="#eef4fb" stroke="#1e3a5f" stroke-width="3"/><rect x="22" y="14" width="40" height="34" rx="4" fill="#fff" stroke="#2563eb" stroke-width="2"/><circle cx="34" cy="24" r="5" fill="#2563eb"/><rect x="24" y="33" width="20" height="3" rx="1.5" fill="#2563eb"/><rect x="24" y="40" width="16" height="3" rx="1.5" fill="#8b9bb4"/><rect x="68" y="18" width="30" height="4" rx="2" fill="#8b9bb4"/><rect x="68" y="26" width="30" height="4" rx="2" fill="#c7d3e6"/><rect x="68" y="34" width="22" height="4" rx="2" fill="#c7d3e6"/><rect x="48" y="62" width="24" height="5" fill="#1e3a5f"/><rect x="38" y="67" width="44" height="4" rx="2" fill="#1e3a5f"/></svg>
                    <span class="hw3-label"><?php echo t('marketing.walkthrough.src_pms'); ?></span>
                                      </div>
                  <div class="hw3-act"><span class="hw3-btn"><?php echo t('marketing.walkthrough.act_import'); ?></span></div>
                  <div class="hw3-link"><svg viewBox="0 0 20 60" preserveAspectRatio="none"><line class="hw3-ln" x1="10" y1="2" x2="10" y2="46"/><path class="hw3-ah" d="M4 44 L10 54 L16 44"/></svg><i class="hw3-pkg"></i></div>
                  <div class="hw3-case"><b>DentaTrak Case</b><span class="hw3-badge hw3-bg-pms">PMS</span></div>
                </div>
                <div class="hw3-lane hw3-l2">
                  <div class="hw3-src">
                    <svg viewBox="0 0 120 76" class="hw3-art"><g transform="rotate(-24 60 38)"><rect x="30" y="28" width="58" height="20" rx="10" fill="#2563eb" stroke="#1e3a5f" stroke-width="2.6"/><path d="M84 30 L100 36 L100 42 L84 46 Z" fill="#1e3a5f"/><rect x="90" y="35" width="7" height="6" rx="1.5" fill="#0ea5a8"/><rect x="40" y="33" width="18" height="4" rx="2" fill="#fff" opacity="0.55"/></g><g transform="translate(78,50)"><path d="M8 4 C4 4 2 8 3 12 C4 16 5 20 6 20 C7 20 7.5 16 9 16 C10.5 16 11 20 12 20 C13 20 14 16 15 12 C16 8 14 4 10 4 Z" fill="#fff" stroke="#0ea5a8" stroke-width="2.2"/><rect x="0" y="22" width="24" height="4" rx="2" fill="#c7d3e6"/></g></svg>
                    <span class="hw3-label"><?php echo t('marketing.walkthrough.src_scanner'); ?></span>
                                      </div>
                  <div class="hw3-act hw3-act-inbox"><span class="hw3-btn"><?php echo t('marketing.walkthrough.act_import_scans'); ?></span></div>
                  <div class="hw3-link"><svg viewBox="0 0 20 60" preserveAspectRatio="none"><line class="hw3-ln" x1="10" y1="2" x2="10" y2="46"/><path class="hw3-ah" d="M4 44 L10 54 L16 44"/></svg><i class="hw3-pkg"></i></div>
                  <div class="hw3-case"><b>DentaTrak Case</b><span class="hw3-badge hw3-bg-scan"><?php echo t('marketing.walkthrough.badge_scan'); ?></span></div>
                </div>
                <div class="hw3-lane hw3-l3">
                  <div class="hw3-src">
                    <svg viewBox="0 0 120 76" class="hw3-art"><rect x="30" y="8" width="54" height="62" rx="6" fill="#fff" stroke="#1e3a5f" stroke-width="2.6"/><rect x="40" y="14" width="20" height="4" rx="2" fill="#2563eb"/><rect x="40" y="24" width="34" height="5" rx="2.5" fill="#dbe7f6"/><rect x="40" y="36" width="34" height="5" rx="2.5" fill="#dbe7f6"/><rect x="40" y="48" width="24" height="5" rx="2.5" fill="#dbe7f6"/><path d="M88 50 L104 34 l7 7 -16 16 -9 2 z" fill="#f59e0b" stroke="#1e3a5f" stroke-width="2" stroke-linejoin="round"/></svg>
                    <span class="hw3-label"><?php echo t('marketing.walkthrough.src_manual'); ?></span>
                                      </div>
                  <div class="hw3-act"><span class="hw3-btn"><?php echo t('marketing.walkthrough.manual_sub'); ?></span></div>
                  <div class="hw3-link"><svg viewBox="0 0 20 60" preserveAspectRatio="none"><line class="hw3-ln" x1="10" y1="2" x2="10" y2="46"/><path class="hw3-ah" d="M4 44 L10 54 L16 44"/></svg><i class="hw3-pkg"></i></div>
                  <div class="hw3-case"><b>DentaTrak Case</b><span class="hw3-badge hw3-bg-man"><?php echo t('marketing.walkthrough.badge_manual'); ?></span></div>
                </div>
              </div>
            </div>
<!-- SCENE 4: assignment handoff -->
            <div class="hw-scene" data-scene="4" hidden>
              <div class="hw4-wrap">
                <div class="hw4-case"><div class="hw4-reb"><?php echo t('marketing.walkthrough.reassigned'); ?></div><div class="hw4-case-h">DentaTrak Case</div>
                  <div class="hw4-meta">Crown #14 · Hannah Lindqvist</div>
                  <div class="hw4-meta"><span><?php echo t('marketing.walkthrough.created_by'); ?></span> Dr. Alex Rivera</div>
                  <div class="hw4-at"><span><?php echo t('marketing.walkthrough.assigned_to'); ?></span>
                    <b class="hw4-aval"><i class="hw4-a0">—</i><i class="hw4-a1">Dr. Alex Rivera</i><i class="hw4-a2">Maya Chen</i><i class="hw4-a3">Jordan Lee</i></b></div>
                </div>
                <div class="hw4-people">
                  <div class="hw4-person hw4-p1"><svg class="hw4-fig" viewBox="0 0 48 48"><circle cx="24" cy="24" r="22" fill="#dbeafe"/><circle cx="24" cy="19" r="8" fill="#2563eb"/><path d="M9 42 C11 33 16 29 24 29 C32 29 37 33 39 42 Z" fill="#2563eb"/></svg><b>Dr. Alex Rivera</b><i><?php echo t('marketing.walkthrough.role_dentist'); ?></i></div>
                  <div class="hw4-person hw4-p2"><svg class="hw4-fig" viewBox="0 0 48 48"><circle cx="24" cy="24" r="22" fill="#ede9fe"/><circle cx="24" cy="19" r="8" fill="#8b5cf6"/><path d="M9 42 C11 33 16 29 24 29 C32 29 37 33 39 42 Z" fill="#8b5cf6"/></svg><b>Maya Chen</b><i><?php echo t('marketing.walkthrough.role_coord'); ?></i></div>
                  <div class="hw4-person hw4-p3"><svg class="hw4-fig" viewBox="0 0 48 48"><circle cx="24" cy="24" r="22" fill="#d1f5f2"/><circle cx="24" cy="19" r="8" fill="#0ea5a8"/><path d="M9 42 C11 33 16 29 24 29 C32 29 37 33 39 42 Z" fill="#0ea5a8"/></svg><b>Jordan Lee</b><i><?php echo t('marketing.walkthrough.role_labtech'); ?></i></div>
                </div>
              </div>
            </div>
            <!-- SCENE 5: case detail accumulation -->
            <div class="hw-scene" data-scene="5" hidden>
              <div class="hw5-record">
                <div class="hw5-head"><b>DentaTrak Case</b><span>Hannah Lindqvist</span></div>
                <div class="hw5-cols">
                  <div class="hw5-area"><div class="hw5-ah"><?php echo t('marketing.walkthrough.sec_notes'); ?></div>
                    <div class="hw5-note" id="hw5Note"><?php echo t('marketing.walkthrough.note_txt'); ?></div>
                    <div class="hw5-note" id="hw5N2"><?php echo t('marketing.walkthrough.note_txt2'); ?></div></div>
                  <div class="hw5-area"><div class="hw5-ah"><?php echo t('marketing.walkthrough.sec_comments'); ?></div>
                    <div class="hw5-cmt" id="hw5C1"><b>Maya Chen:</b> <?php echo t('marketing.walkthrough.comment_txt'); ?></div>
                    <div class="hw5-cmt" id="hw5C2"><b>Jordan Lee:</b> <?php echo t('marketing.walkthrough.comment_reply'); ?></div>
                    <div class="hw5-cmt" id="hw5C3"><b>Dr. Alex Rivera:</b> <?php echo t('marketing.walkthrough.cmt_txt3'); ?></div>
                    <div class="hw5-cmt" id="hw5C4"><b>Jordan Lee:</b> <?php echo t('marketing.walkthrough.cmt_txt4'); ?></div>
                    <div class="hw5-cmt" id="hw5C5"><b>Maya Chen:</b> <?php echo t('marketing.walkthrough.cmt_txt5'); ?></div></div>
                </div>
                <div class="hw5-strip"><div class="hw5-ah"><?php echo t('marketing.walkthrough.sec_images'); ?></div>
                  <div class="hw5-trow">
                    <div class="hw5-thumb" id="hw5T1"><svg viewBox="0 0 70 52"><rect x="4" y="6" width="62" height="40" rx="6" fill="#e8eef7"/><path d="M30 12 C24 12 21 17 22 22 C23 27 24 33 26 33 C28 33 28.5 27 30 27 C31.5 27 32 33 34 33 C36 33 37 27 38 22 C39 17 36 12 30 12 Z" fill="#fdfaf2" stroke="#b89b5e" stroke-width="1.8"/><rect x="46" y="14" width="14" height="5" rx="2.5" fill="#f3e9d0" stroke="#b89b5e" stroke-width="1"/><rect x="46" y="23" width="14" height="5" rx="2.5" fill="#e6d3a8" stroke="#b89b5e" stroke-width="1"/><rect x="46" y="32" width="14" height="5" rx="2.5" fill="#d4bb82" stroke="#b89b5e" stroke-width="1"/></svg></div>
                    <div class="hw5-thumb" id="hw5T2"><svg viewBox="0 0 70 52"><rect x="4" y="6" width="62" height="40" rx="6" fill="#12263f"/><path d="M14 38 C14 22 24 14 35 14 C46 14 56 22 56 38" fill="none" stroke="#5fd4cf" stroke-width="2.4"/><g fill="#dbe7f6"><rect x="15" y="30" width="7" height="9" rx="2.5"/><rect x="23" y="22" width="7" height="9" rx="2.5"/><rect x="31" y="18" width="7" height="9" rx="2.5"/><rect x="39" y="20" width="7" height="9" rx="2.5"/><rect x="47" y="27" width="7" height="9" rx="2.5"/></g></svg></div>
                    <div class="hw5-thumb" id="hw5T3"><svg viewBox="0 0 70 52"><rect x="4" y="6" width="62" height="40" rx="6" fill="#0d1f33"/><g stroke="#3b82f6" stroke-width="1"><line x1="10" y1="14" x2="60" y2="14"/><line x1="10" y1="22" x2="60" y2="22"/><line x1="10" y1="30" x2="60" y2="30"/><line x1="10" y1="38" x2="60" y2="38"/><line x1="14" y1="10" x2="14" y2="42"/><line x1="28" y1="10" x2="28" y2="42"/><line x1="42" y1="10" x2="42" y2="42"/><line x1="56" y1="10" x2="56" y2="42"/></g><circle cx="35" cy="26" r="9" fill="none" stroke="#5fd4cf" stroke-width="2"/></svg></div>
                    <div class="hw5-thumb" id="hw5T4"><svg viewBox="0 0 70 52"><rect x="4" y="6" width="62" height="40" rx="6" fill="#eef2fb"/><path d="M20 40 L26 16 L35 24 L44 16 L50 40 Z" fill="#dbe7f6" stroke="#2563eb" stroke-width="1.8" stroke-linejoin="round"/><line x1="20" y1="40" x2="50" y2="40" stroke="#2563eb" stroke-width="1.8"/></svg></div>
                    <div class="hw5-thumb" id="hw5T5"><svg viewBox="0 0 70 52"><rect x="4" y="6" width="62" height="40" rx="6" fill="#f2fbf6"/><circle cx="35" cy="26" r="14" fill="#fff" stroke="#0ea5a8" stroke-width="1.8"/><circle cx="35" cy="26" r="6" fill="#e0f7f5" stroke="#0ea5a8" stroke-width="1.5"/><g stroke="#0ea5a8" stroke-width="1"><line x1="35" y1="12" x2="35" y2="18"/><line x1="35" y1="34" x2="35" y2="40"/><line x1="21" y1="26" x2="27" y2="26"/><line x1="43" y1="26" x2="49" y2="26"/></g></svg></div>
                    <div class="hw5-thumb" id="hw5T6"><svg viewBox="0 0 70 52"><rect x="4" y="6" width="62" height="40" rx="6" fill="#fdf6e4"/><path d="M35 12 C29 12 26 17 27 22 C28 27 29 34 31 34 C33 34 33.5 27 35 27 C36.5 27 37 34 39 34 C41 34 42 27 43 22 C44 17 41 12 35 12 Z" fill="#f6e3ae" stroke="#c9a24b" stroke-width="2"/><circle cx="54" cy="16" r="4" fill="#f59e0b"/></svg></div>
                  </div></div>
              </div>
            </div>
<!-- SCENE 6: board + two big alerts -->
            <div class="hw-scene" data-scene="6" hidden>
              <div class="hw6-sample"><?php echo t('marketing.walkthrough.sample_data'); ?></div>
              <div class="hw6-board">
                <div class="hw6-col"><div class="hw6-ch"><?php echo t('marketing.walkthrough.stage_ready'); ?></div>
                  <div class="hw6-card">Bridge #7<i>M. Chen · Apr 12</i></div>
                  <div class="hw6-card">Inlay #5<i>A. Rivera · Apr 14</i></div>
                  <div class="hw6-card">Onlay #1<i>M. Chen · Apr 15</i></div></div>
                <div class="hw6-col"><div class="hw6-ch"><?php echo t('marketing.walkthrough.stage_lab'); ?></div>
                  <div class="hw6-card hw6-due" id="hw6Due">Crown #14<i>M. Chen · Apr 10</i><em class="hw6-sub"><?php echo t('marketing.walkthrough.due_sub'); ?></em><b class="hw6-flag hw6-fa"><?php echo t('marketing.walkthrough.due_soon'); ?></b></div>
                  <div class="hw6-card hw6-late" id="hw6Late">Denture #3<i>Lab · Apr 6</i><em class="hw6-sub"><?php echo t('marketing.walkthrough.late_sub'); ?></em><b class="hw6-flag hw6-fr"><?php echo t('marketing.walkthrough.late_lbl'); ?></b></div>
                  <div class="hw6-card">Crown #11<i>A. Rivera · Apr 16</i></div></div>
                <div class="hw6-col"><div class="hw6-ch"><?php echo t('marketing.walkthrough.qc_stage'); ?></div>
                  <div class="hw6-card">Veneer #3<i>M. Chen · Apr 11</i></div>
                  <div class="hw6-card hw6-due" id="hw6Due2">Crown #16<i>Lab · Apr 13</i><em class="hw6-sub"><?php echo t('marketing.walkthrough.due_sub2'); ?></em><b class="hw6-flag hw6-fa"><?php echo t('marketing.walkthrough.due_soon'); ?></b></div></div>
                <div class="hw6-col"><div class="hw6-ch"><?php echo t('marketing.walkthrough.stage_done'); ?></div>
                  <div class="hw6-card">Crown #9<i>J. Lee · Apr 4</i></div>
                  <div class="hw6-card">Inlay #2<i>M. Chen · Apr 5</i></div>
                  <div class="hw6-card">Bridge #4<i>A. Rivera · Apr 7</i></div></div>
              </div>
            </div>

            <!-- SCENE 7: insights dashboard -->
            <div class="hw-scene" data-scene="7" hidden>
              <div class="hw7">
                <div class="hw7-head"><?php echo t('marketing.walkthrough.dash_head'); ?><span class="hw7-sample"><?php echo t('marketing.walkthrough.sample_data'); ?></span></div>
                <div class="hw7-view"><div class="hw7-inner">
                  <div class="hw7-kpis">
                    <div class="hw7-kpi hw7-k1"><b class="hw7-kv" data-v="12">0</b><span><?php echo t('marketing.walkthrough.kpi_active'); ?></span></div>
                    <div class="hw7-kpi hw7-k2"><b class="hw7-kv" data-v="4.2">0</b><span><?php echo t('marketing.walkthrough.kpi_turn'); ?></span></div>
                    <div class="hw7-kpi hw7-k3"><b class="hw7-kv" data-v="93">0</b><span><?php echo t('marketing.walkthrough.kpi_ontime'); ?></span></div>
                  </div>
                  <div class="hw7-charts">
                    <div class="hw7-cbox"><div class="hw7-ct"><?php echo t('marketing.walkthrough.chart_volume'); ?></div>
                      <svg viewBox="0 0 300 90" class="hw7-line"><polyline points="0,64 50,56 100,60 150,40 200,46 250,24 300,30" fill="none"/><circle class="hw7-pt" cx="250" cy="24" r="6"/><rect class="hw7-call" x="216" y="0" width="84" height="20" rx="6"/><text class="hw7-callt" x="258" y="14" text-anchor="middle">18</text></svg>
                    </div>
                    <div class="hw7-cbox"><div class="hw7-ct"><?php echo t('marketing.walkthrough.chart_stages'); ?></div>
                      <div class="hw7-hb"><i><?php echo t('marketing.walkthrough.stage_ready'); ?></i><div class="hw7-fill" style="width:55%"></div><b>5</b></div>
                      <div class="hw7-hb"><i><?php echo t('marketing.walkthrough.stage_lab'); ?></i><div class="hw7-fill" style="width:40%"></div><b>4</b></div>
                      <div class="hw7-hb"><i><?php echo t('marketing.walkthrough.qc_stage'); ?></i><div class="hw7-fill" style="width:20%"></div><b>2</b></div>
                      <div class="hw7-hb"><i><?php echo t('marketing.walkthrough.stage_done'); ?></i><div class="hw7-fill" style="width:10%"></div><b>1</b></div>
                    </div>
                  </div>
                  <div class="hw7-cbox hw7-labs"><div class="hw7-ct"><?php echo t('marketing.walkthrough.chart_labs'); ?><em class="hw7-note"><?php echo t('marketing.walkthrough.lower_better'); ?></em></div>
                    <div class="hw7-lab"><i>Precision Dental Lab</i><div class="hw7-fill hw7-fill-t" style="width:71%"></div><b>4.1d</b></div>
                    <div class="hw7-lab"><i>Lab B</i><div class="hw7-fill hw7-fill-b" style="width:100%"></div><b>5.8d</b></div>
                    <div class="hw7-lab"><i>Lab C</i><div class="hw7-fill hw7-fill-p" style="width:84%"></div><b>4.9d</b></div>
                  </div>
                  <div class="hw7-cbox hw7-ontime"><div class="hw7-ct"><?php echo t('marketing.walkthrough.chart_ontime'); ?></div>
                    <div class="hw7-rings">
                      <div class="hw7-ring"><svg viewBox="0 0 64 64" class="hw7-ring-svg"><circle cx="32" cy="32" r="26" class="hw7-rbg"/><circle cx="32" cy="32" r="26" class="hw7-rf" style="--pc:95; --rc:#0ea5a8;"/><text x="32" y="37" class="hw7-rv">95%</text></svg><i>Precision Dental Lab</i></div>
                      <div class="hw7-ring"><svg viewBox="0 0 64 64" class="hw7-ring-svg"><circle cx="32" cy="32" r="26" class="hw7-rbg"/><circle cx="32" cy="32" r="26" class="hw7-rf" style="--pc:88; --rc:#2563eb;"/><text x="32" y="37" class="hw7-rv">88%</text></svg><i>Lab B</i></div>
                      <div class="hw7-ring"><svg viewBox="0 0 64 64" class="hw7-ring-svg"><circle cx="32" cy="32" r="26" class="hw7-rbg"/><circle cx="32" cy="32" r="26" class="hw7-rf" style="--pc:91; --rc:#8b5cf6;"/><text x="32" y="37" class="hw7-rv">91%</text></svg><i>Lab C</i></div>
                    </div>
                  </div>
                </div></div>
              </div>
            </div>

          </div>
          <div class="hw-controls">
            <button type="button" class="hw-ctl" id="hwPrev" aria-label="<?php echo htmlspecialchars(t('marketing.walkthrough.prev_aria')); ?>">‹</button>
            <span class="hw-dots" id="hwDots"></span>
            <button type="button" class="hw-ctl" id="hwNext" aria-label="<?php echo htmlspecialchars(t('marketing.walkthrough.next_aria')); ?>">›</button>
            <button type="button" class="hw-ctl hw-pause" id="hwPause" aria-pressed="false"><?php echo t('marketing.walkthrough.pause'); ?></button>
            <button type="button" class="hw-ctl hw-replay" id="hwReplay" hidden><?php echo t('marketing.walkthrough.replay'); ?></button>
          </div>
          <a href="<?= $signupUrl ?>" class="btn btn-primary hw-cta"><?php echo t('marketing.pricing.start_free'); ?></a>
        </div>
      </div>
      <?php else: ?>
      <h2 id="video-heading" data-reveal><?php echo t('marketing.video.heading'); ?></h2>
      <p class="lead" data-reveal data-reveal-delay="75"><?php echo t('marketing.video.description'); ?></p>

      <div class="video-wrap" data-reveal data-reveal-delay="150">
        <div class="video-frame" id="videoFrame">
          <button type="button" class="video-poster" id="videoPoster" aria-label="<?php echo htmlspecialchars(t('marketing.video.play_aria')); ?>">
            <img id="videoPosterImg" src="https://i.ytimg.com/vi/i_o2POqMX3U/maxresdefault.jpg" alt="" loading="lazy" decoding="async">
            <span class="video-play" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg></span>
          </button>
        </div>
        <p class="video-fallback"><a href="https://www.youtube.com/watch?v=i_o2POqMX3U" target="_blank" rel="noopener"><?php echo t('marketing.video.youtube_link'); ?></a></p>
      </div>

      <div class="video-cta" data-reveal data-reveal-delay="200">
        <a href="<?= $signupUrl ?>" class="btn btn-primary"><?php echo t('marketing.video.cta'); ?></a>
      </div>
      <?php endif; ?>
      <p class="section-body" data-reveal>
        <?php
          $catUrl = $baseUrl . ($articleUrls['article_dental_case_tracking_software'] ?? 'dental-case-tracking-software');
          $catLink = '<a href="' . $catUrl . '" class="content-link">' . t('marketing.workflow.link_label') . '</a>';
          echo t('marketing.workflow.body', ['link' => $catLink]);
        ?>
      </p>
    </div>
  </section>

    <?php if ($showLandingAttention): ?>
    <section class="section attention">
    <div class="container">
      <span class="eyebrow" data-reveal><?php echo t('marketing.attention.eyebrow'); ?></span>
      <h2 data-reveal><?php echo t('marketing.attention.title'); ?></h2>
      <p class="lead" data-reveal><?php echo t('marketing.attention.lead'); ?></p>
      <div class="attention-board">
        <div class="attention-col" data-reveal data-reveal-stagger="1" data-reveal-delay="150">
          <div class="attention-title late"><?php echo t('marketing.attention.late'); ?></div>
          <div class="case-card late" data-reveal data-reveal-stagger="1" data-reveal-delay="250">
            <h4>Justin Vance</h4>
            <div class="case-type">Partial</div>
            <div class="case-meta">Due: Mar 16</div>
            <div class="case-meta">Assigned: Front Desk</div>
            <div class="case-meta">Precision Dental Lab &middot; Revision 2</div>
            <span class="case-flag flag-late">Late</span>
          </div>
        </div>
        <div class="attention-col" data-reveal data-reveal-stagger="2" data-reveal-delay="150">
          <div class="attention-title due"><?php echo t('marketing.attention.due_soon'); ?></div>
          <div class="case-card due" data-reveal data-reveal-stagger="2" data-reveal-delay="250">
            <h4>Noah Kim</h4>
            <div class="case-type">Inlay</div>
            <div class="case-meta">Due: Mar 26</div>
            <div class="case-meta">Assigned: Dr. Ortiz</div>
            <div class="case-meta">SmileCraft Lab</div>
            <span class="case-flag flag-due">Due Soon</span>
          </div>
        </div>
        <div class="attention-col" data-reveal data-reveal-stagger="3" data-reveal-delay="150">
          <div class="attention-title appt"><?php echo t('marketing.attention.appointment_risk'); ?></div>
          <div class="case-card appt" data-reveal data-reveal-stagger="3" data-reveal-delay="250">
            <h4>Hannah Lindqvist</h4>
            <div class="case-type">Crown</div>
            <div class="case-meta">Due: Mar 12</div>
            <div class="case-meta">Assigned: Dr. Rivera</div>
            <div class="case-meta">Patient Appt: Mar 10</div>
            <span class="case-flag flag-appt">Appt Risk</span>
          </div>
        </div>
        <div class="attention-col" data-reveal data-reveal-stagger="4" data-reveal-delay="150">
          <div class="attention-title review"><?php echo t('marketing.attention.needs_review'); ?></div>
          <div class="case-card" data-reveal data-reveal-stagger="4" data-reveal-delay="250">
            <h4>Sarah Bennett</h4>
            <div class="case-type">Bridge</div>
            <div class="case-meta">Received: Mar 4</div>
            <div class="case-meta">Assigned: Dr. Chen</div>
            <div class="case-meta">Precision Dental Lab</div>
            <span class="case-flag flag-needs-review"><?php echo t('marketing.attention.needs_review'); ?></span>
          </div>
        </div>
      </div>
    </div>
  </section>
    <?php endif; ?>

  <?php if ($showLandingCollaboration): ?>
  <section class="section collab">
    <div class="container">
      <div class="collab-grid" data-reveal>
        <div class="insights-copy">
          <span class="eyebrow"><?php echo t('marketing.collaboration.eyebrow'); ?></span>
          <h2><?php echo t('marketing.collaboration.title'); ?></h2>
          <p class="lead"><?php echo t('marketing.collaboration.lead'); ?></p>
          <ul class="insights-callouts">
            <?php for ($i = 1; $i <= 4; $i++) : ?>
            <li>
              <strong><?php echo t('marketing.collaboration.features.' . $i . '_title'); ?></strong>
              <?php echo t('marketing.collaboration.features.' . $i . '_body'); ?>
            </li>
            <?php endfor; ?>
          </ul>
          <p class="section-note"><?php echo t('marketing.collaboration.ack_note'); ?></p>
          <p class="section-note"><?php echo t('marketing.collaboration.lab_note'); ?></p>
        </div>
        <div class="ct-panel" role="img" aria-label="<?php echo htmlspecialchars(t('marketing.collaboration.mock_aria')); ?>">
          <div class="ct-head">
            <strong><?php echo t('marketing.collaboration.mock_case'); ?></strong>
            <span><?php echo t('marketing.collaboration.mock_tab'); ?></span>
          </div>
          <div class="ct-comment">
            <div class="ct-avatar" aria-hidden="true">DR</div>
            <div class="ct-body">
              <div class="ct-meta"><strong>Dr. Rivera</strong> &middot; Mar 6</div>
              <p><?php echo t('marketing.collaboration.mock_c1', ['mention' => '<span class="ct-mention">@' . t('marketing.mock.front_desk') . '</span>']); ?></p>
            </div>
          </div>
          <div class="ct-comment">
            <div class="ct-avatar alt" aria-hidden="true">FD</div>
            <div class="ct-body">
              <div class="ct-meta"><strong><?php echo t('marketing.mock.front_desk'); ?></strong> &middot; Mar 6</div>
              <p><?php echo t('marketing.collaboration.mock_c2'); ?></p>
              <span class="ct-attach"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg>shade_photo.jpg</span>
            </div>
          </div>
          <div class="ct-activity">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
            <?php echo t('marketing.collaboration.mock_activity'); ?>
          </div>
          <div class="ct-composer"><?php echo t('marketing.collaboration.mock_composer'); ?></div>
        </div>
      </div>
    </div>
  </section>
  <?php endif; ?>

  <!--SECTION_INSIGHTS_MOVED-->
  <?php if ($showLandingInsights): ?>
  <section id="insights" class="section insights">
    <div class="container">
      <div class="insights-grid" data-reveal>
        <div class="insights-copy">
          <span class="eyebrow"><?php echo t('marketing.insights_section.eyebrow'); ?></span>
          <h2><?php echo t('marketing.insights_section.title'); ?></h2>
          <p class="lead"><?php echo t('marketing.insights_section.lead'); ?></p>
          <ul class="insights-callouts">
            <?php for ($i = 1; $i <= 3; $i++) : ?>
            <li>
              <strong><?php echo t('marketing.insights_section.features.' . $i . '_title'); ?></strong>
              <?php echo t('marketing.insights_section.features.' . $i . '_body'); ?>
            </li>
            <?php endfor; ?>
          </ul>
          <p class="section-note"><?php echo t('marketing.insights_section.included'); ?></p>
          <p class="section-note"><?php echo t('marketing.insights_section.org_note'); ?></p>
        </div>
        <div class="insights-snapshot" role="img" aria-label="Practice and Lab Insights snapshot showing active, overdue, and appointment-risk cases, case health status, monthly case volume, average lab turnaround with on-time delivery, and lab performance comparison.">
          <div class="is-header">
            <h3>Insights</h3>
            <p>Practice and lab performance in one place</p>
          </div>
          <div class="di-metrics is-metrics">
            <div class="di-metric">
              <div class="di-metric-value" data-value="11">11</div>
              <div class="di-metric-label">Active Cases</div>
            </div>
            <div class="di-metric late">
              <div class="di-metric-value" data-value="1">1</div>
              <div class="di-metric-label">Overdue</div>
            </div>
            <div class="di-metric due">
              <div class="di-metric-value" data-value="2">2</div>
              <div class="di-metric-label">Appt Risk</div>
            </div>
            <div class="di-metric delivered">
              <div class="di-metric-value" data-value="94" data-suffix="%">94%</div>
              <div class="di-metric-label">On-Time</div>
            </div>
          </div>
          <div class="di-charts is-charts">
            <div class="di-chart">
              <div class="di-chart-title">Case Flow Status</div>
              <div class="di-donut">
                <svg viewBox="0 0 100 100" role="img" aria-label="Case flow status: 7 On Track, 1 Due Soon, 2 Appointment Risk, 1 Late, 1 Delivered.">
                  <circle class="di-donut-track" cx="50" cy="50" r="40"></circle>
                  <circle class="di-donut-seg" cx="50" cy="50" r="40" stroke="#22c55e" data-pct="58.3" stroke-dasharray="148 251.2" transform="rotate(-90 50 50)"></circle>
                  <circle class="di-donut-seg" cx="50" cy="50" r="40" stroke="#3b82f6" data-pct="8.3" stroke-dasharray="21 251.2" stroke-dashoffset="-148" transform="rotate(-90 50 50)"></circle>
                  <circle class="di-donut-seg" cx="50" cy="50" r="40" stroke="#8b5cf6" data-pct="16.7" stroke-dasharray="42 251.2" stroke-dashoffset="-169" transform="rotate(-90 50 50)"></circle>
                  <circle class="di-donut-seg" cx="50" cy="50" r="40" stroke="#dc2626" data-pct="8.3" stroke-dasharray="20 251.2" stroke-dashoffset="-211" transform="rotate(-90 50 50)"></circle>
                  <circle class="di-donut-seg" cx="50" cy="50" r="40" stroke="#14b8a6" data-pct="8.3" stroke-dasharray="20 251.2" stroke-dashoffset="-231" transform="rotate(-90 50 50)"></circle>
                </svg>
              </div>
              <div class="di-legend" aria-hidden="true">
                <span><span class="di-legend-dot" style="background:#22c55e"></span>On Track (7)</span>
                <span><span class="di-legend-dot" style="background:#3b82f6"></span>Due Soon (1)</span>
                <span><span class="di-legend-dot" style="background:#8b5cf6"></span>Appt Risk (2)</span>
                <span><span class="di-legend-dot" style="background:#dc2626"></span>Late (1)</span>
                <span><span class="di-legend-dot" style="background:#14b8a6"></span>Delivered (1)</span>
              </div>
            </div>
            <div class="di-chart">
              <div class="di-chart-title">Monthly Case Volume</div>
              <div class="di-line-chart" style="height:110px;">
                <svg viewBox="0 0 240 120" role="img" aria-label="Monthly case volume chart showing cases in and out from January through March.">
                  <defs>
                    <linearGradient id="isAreaGradient" x1="0" y1="0" x2="0" y2="1">
                      <stop offset="0%" stop-color="rgba(30,64,175,0.18)"></stop>
                      <stop offset="100%" stop-color="rgba(30,64,175,0)"></stop>
                    </linearGradient>
                  </defs>
                  <line class="di-line-grid" x1="0" y1="30" x2="240" y2="30"></line>
                  <line class="di-line-grid" x1="0" y1="60" x2="240" y2="60"></line>
                  <line class="di-line-grid" x1="0" y1="90" x2="240" y2="90"></line>
                  <path class="di-line-area" d="M0,120 L0,100 C40,95 80,90 120,70 S200,40 240,20 L240,120 Z" style="fill:url(#isAreaGradient)"></path>
                  <path class="di-line-path" d="M0,100 C40,95 80,90 120,70 S200,40 240,20" style="stroke-dashoffset:0"></path>
                  <circle class="di-line-dot" cx="0" cy="100" r="3" data-dot="1" style="opacity:1"></circle>
                  <circle class="di-line-dot" cx="120" cy="70" r="3" data-dot="2" style="opacity:1"></circle>
                  <circle class="di-line-dot" cx="240" cy="20" r="3" data-dot="3" style="opacity:1"></circle>
                  <text x="0" y="115" font-size="8" fill="#6b7280">Jan</text>
                  <text x="110" y="115" font-size="8" fill="#6b7280">Feb</text>
                  <text x="225" y="115" font-size="8" fill="#6b7280">Mar</text>
                </svg>
              </div>
            </div>
          </div>
          <div class="di-card is-lab">
            <h4>Average Lab Turnaround</h4>
            <div class="di-kpi-value"><span class="di-kpi-number" data-value="8.2">8.2</span> <small style="font-size:0.65rem;font-weight:500;color:var(--dt-ink-muted)">days</small> <span class="di-kpi-note">&middot; 94% on-time</span></div>
          </div>
          <div class="di-smart is-smart">
            <div class="di-smart-icon">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3v18h18"/><path d="M7 14l4-4 4 3 5-6"/></svg>
            </div>
            <div>
              <h4>Lab Performance</h4>
              <p>Precision Dental Lab leads this period: 6.9-day average turnaround and 97% on-time delivery across 5 cases. Atlas Dental Lab is trending slower at 9.4 days.</p>
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>
  <?php endif; ?>

  <?php if ($showLandingAsk): ?>
  <section class="section ask">
    <div class="container">
      <div class="ask-grid" data-reveal>
        <div class="ask-panel" role="img" aria-label="<?php echo htmlspecialchars(t('marketing.ask.mock_aria')); ?>">
          <div class="ask-head">
            <strong><?php echo t('marketing.ask.name'); ?></strong>
            <kbd>Ctrl + /</kbd>
          </div>
          <div class="ask-demo" id="askDemo">
            <div class="ask-body" id="askBody" aria-live="off">
              <div class="ask-msg user" id="askUserMsg"></div>
              <div class="ask-dots" id="askDots" hidden><span></span><span></span><span></span></div>
              <div class="ask-msg ai" id="askAiMsg" hidden></div>
            </div>
            <div class="ask-input"><span id="askTyped" class="ask-typed"></span><span class="ask-caret" id="askCaret"></span></div>
            <div class="ask-demo-foot">
              <span class="ask-example"><?php echo t('marketing.askdemo.example_label'); ?></span>
              <span class="ask-demo-ctl">
                <button type="button" class="ask-ctl" id="askPrev" aria-label="<?php echo htmlspecialchars(t('marketing.askdemo.prev_aria')); ?>">‹</button>
                <button type="button" class="ask-ctl" id="askPause" aria-pressed="false"><?php echo t('marketing.askdemo.pause'); ?></button>
                <button type="button" class="ask-ctl" id="askNext" aria-label="<?php echo htmlspecialchars(t('marketing.askdemo.next_aria')); ?>">›</button>
              </span>
            </div>
          </div>
        </div>
        <div class="insights-copy">
          <span class="eyebrow"><?php echo t('marketing.ask.eyebrow'); ?></span>
          <h2><?php echo t('marketing.ask.title'); ?></h2>
          <p class="lead"><?php echo t('marketing.ask.lead'); ?></p>
          <ul class="insights-callouts">
            <?php for ($i = 1; $i <= 3; $i++) : ?>
            <li>
              <strong><?php echo t('marketing.ask.features.' . $i . '_title'); ?></strong>
              <?php echo t('marketing.ask.features.' . $i . '_body'); ?>
            </li>
            <?php endfor; ?>
          </ul>
          <p class="section-note"><?php echo t('marketing.ask.note'); ?></p>
        </div>
      </div>
    </div>
  </section>
  <?php endif; ?>

  <section class="section founder">
    <div class="container">
      <div class="founder-grid">
        <div class="founder-card" data-reveal data-reveal-dir="left">
          <img src="<?= $baseUrl ?>images/dr-william-verrillo-dds.webp" alt="<?php echo htmlspecialchars(t('marketing.about.founder_name')); ?>" width="664" height="784" loading="lazy" decoding="async" class="founder-portrait">
          <div class="founder-name"><?php echo t('marketing.about.founder_name'); ?></div>
          <div class="founder-role"><?php echo t('marketing.founder.role'); ?></div>
        </div>
        <div class="founder-copy" data-reveal data-reveal-dir="right" data-reveal-delay="100">
          <span class="eyebrow"><?php echo t('marketing.founder.eyebrow'); ?></span>
          <h2><?php echo t('marketing.founder.title'); ?></h2>
          <p class="lead"><?php echo t('marketing.founder.lead'); ?></p>
        </div>
      </div>
    </div>
  </section>

  <?php if ($showLandingPms): ?>
  <section class="section pms">
    <div class="container">
      <div class="pms-inner" data-reveal>
        <span class="eyebrow"><?php echo t('marketing.pms.eyebrow'); ?></span>
        <h2><?php echo t('marketing.pms.title'); ?></h2>
        <p class="lead"><?php echo t('marketing.pms.lead'); ?></p>
        <div class="pms-flow" role="img" aria-label="<?php echo htmlspecialchars(t('marketing.pms.flow_aria')); ?>">
          <div class="pms-flow-col">
            <div class="pms-flow-label"><?php echo t('marketing.pms.col_sources'); ?></div>
            <div class="pms-flow-item">
              <span class="pms-ico" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/></svg></span>
              <div><strong><?php echo t('marketing.pms.card_od_title'); ?></strong><span><?php echo t('marketing.pms.col_pms_sub'); ?></span></div>
            </div>
            <div class="pms-flow-item">
              <span class="pms-ico" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3c3 4 6 7 6 11a6 6 0 0 1-12 0c0-4 3-7 6-11z"/><path d="M9 14a3 3 0 0 0 3 3"/></svg></span>
              <div><strong><?php echo t('marketing.pms.card_scan_title'); ?></strong><span><?php echo t('marketing.pms.col_scan_sub'); ?></span></div>
            </div>
            <div class="pms-flow-item">
              <span class="pms-ico" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14M5 12h14"/></svg></span>
              <div><strong><?php echo t('marketing.pms.col_scans_title'); ?></strong><span><?php echo t('marketing.pms.col_scans_sub'); ?></span></div>
            </div>
          </div>
          <div class="pms-flow-arrow" aria-hidden="true">&rarr;</div>
          <div class="pms-flow-hub">
            <span class="pms-ico pms-ico-lg" aria-hidden="true"><img src="<?= htmlspecialchars(brandAssetUrl('logo_standard')) ?>" alt=""></span>
            <strong>DentaTrak</strong>
            <span><?php echo t('marketing.pms.hub_sub'); ?></span>
          </div>
        </div>
        <div class="pms-cards">
          <div class="pms-card">
            <div class="pms-card-label"><?php echo t('marketing.pms.card_od_cat'); ?></div>
            <h4><?php echo t('marketing.pms.card_od_title'); ?></h4>
            <p><?php echo t('marketing.pms.card_od_body'); ?></p>
          </div>
          <div class="pms-card">
            <div class="pms-card-label"><?php echo t('marketing.pms.card_scan_cat'); ?></div>
            <h4><?php echo t('marketing.pms.card_scan_title'); ?></h4>
            <p><?php echo t('marketing.pms.card_scan_body'); ?></p>
          </div>
        </div>
        <p class="pms-note"><?php echo t('marketing.pms.more'); ?></p>
        <p class="pms-plan-note"><?php echo t('marketing.pms.plan_note'); ?></p>
      </div>
    </div>
  </section>
  <?php endif; ?>

  <section id="security" class="section security">
    <div class="container">
      <div class="security-intro" data-reveal>
        <span class="eyebrow"><?php echo t('marketing.security_section.eyebrow'); ?></span>
        <h2><?php echo t('marketing.security_section.title'); ?></h2>
        <p class="lead"><?php echo t('marketing.security_section.lead'); ?></p>
        <a href="<?= $hipaaUrl ?>" class="btn btn-secondary security-link"><?php echo t('marketing.security_section.link'); ?> &rarr;</a>
      </div>

      <div class="security-panel" data-reveal>
        <div class="sec-illus" id="secIllus" aria-hidden="true">
          <div class="sec-frame">
            <div class="sec-case2">
              <div class="sec-case-head"><b>DentaTrak Case</b><span>Hannah Lindqvist</span></div>
              <div class="sec-items">
                <div class="sec-item sec-i1"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M5 21c0-4 3-6 7-6s7 2 7 6"/></svg><span><?php echo t('marketing.security_section.it_patient'); ?></span></div>
                <div class="sec-item sec-i2"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg><span><?php echo t('marketing.security_section.it_rx'); ?></span></div>
                <div class="sec-item sec-i3"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="9" cy="9" r="2"/><path d="M21 15l-5-5-9 9"/></svg><span><?php echo t('marketing.security_section.it_images'); ?></span></div>
                <div class="sec-item sec-i4"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg><span><?php echo t('marketing.security_section.it_chat'); ?></span></div>
              </div>
            </div>
            <div class="sec-shield">
              <svg viewBox="0 0 44 52"><path d="M22 3 L40 11 V26 C40 38 32 46 22 50 C12 46 4 38 4 26 V11 Z" fill="#eef4fb" stroke="#1e3a8a" stroke-width="2.4"/><rect x="13" y="24" width="18" height="14" rx="3" fill="#2563eb"/><path class="sec-lockshackle" d="M16 24 V19 a6 6 0 0 1 12 0 v5" fill="none" stroke="#1e3a8a" stroke-width="2.6" stroke-linecap="round"/><circle cx="22" cy="31" r="2.4" fill="#fff"/></svg>
            </div>
          </div>
          <div class="sec-conn" aria-hidden="true"></div>
          <div class="sec-member"><span class="sec-member-av">MC</span><span class="sec-member-info"><b>Maya Chen</b><i><?php echo t('marketing.security_section.member_role'); ?></i></span><span class="sec-member-check"><?php echo t('marketing.security_section.member_ok'); ?></span></div>
        </div>
        <div class="sec-proofs">
          <span class="sec-proof"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="10" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg><b><?php echo t('marketing.security_section.proof1'); ?></b><i><?php echo t('marketing.security_section.proof1_sub'); ?></i></span>
          <span class="sec-proof"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="7" y="2" width="10" height="20" rx="2"/><line x1="11" y1="18" x2="13" y2="18"/></svg><b><?php echo t('marketing.security_section.proof2'); ?></b><i><?php echo t('marketing.security_section.proof2_sub'); ?></i></span>
          <span class="sec-proof"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/></svg><b><?php echo t('marketing.security_section.proof3'); ?></b><i><?php echo t('marketing.security_section.proof3_sub'); ?></i></span>
          <span class="sec-proof"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg><b><?php echo t('marketing.security_section.proof4'); ?></b><i><?php echo t('marketing.security_section.proof4_sub'); ?></i></span>
          <span class="sec-proof"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg><b><?php echo t('marketing.security_section.proof5'); ?></b><i><?php echo t('marketing.security_section.proof5_sub'); ?></i></span>
        </div>
      </div>

      <?php
      $securityIcons = [
        1 => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
        2 => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="M9 12l2 2 4-4"/></svg>',
        3 => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>',
        4 => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>',
        5 => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>',
      ];
      ?>
      <div class="security-cards" data-reveal>
        <?php for ($i = 1; $i <= 5; $i++) : ?>
        <div class="security-card">
          <div class="security-card-icon" aria-hidden="true"><?php echo $securityIcons[$i]; ?></div>
          <h3><?php echo t('marketing.security_section.cards.' . $i . '_title'); ?></h3>
          <p><?php echo t('marketing.security_section.cards.' . $i . '_body'); ?></p>
        </div>
        <?php endfor; ?>
      </div>

    </div>
  </section>

  <section id="mobile" class="section mobile-dark">
    <div class="container">
      <div class="mobile-showcase" data-reveal>
        <div class="mobile-copy">
          <span class="eyebrow"><?php echo t('marketing.mobile_section.eyebrow'); ?></span>
          <h2><?php echo t('marketing.mobile_section.title'); ?></h2>
          <p class="lead"><?php echo t('marketing.mobile_section.lead'); ?></p>
          <ul class="mobile-callouts">
            <?php for ($i = 1; $i <= 3; $i++) : ?>
            <li>
              <strong><?php echo t('marketing.mobile_section.features.' . $i . '_title'); ?></strong>
              <?php echo t('marketing.mobile_section.features.' . $i . '_body'); ?>
            </li>
            <?php endfor; ?>
          </ul>
          <p class="mobile-note">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>
            <?php echo t('marketing.mobile_section.pill'); ?>
          </p>
        </div>
        <div class="mobile-phones" aria-label="<?php echo htmlspecialchars(t('marketing.mock.phones_aria')); ?>">
          <div class="m-device m-device-primary" role="img" aria-label="<?php echo htmlspecialchars(t('marketing.mock.kanban_aria')); ?>">
            <div class="m-notch"></div>
            <div class="m-screen">
              <div class="m-appbar">
                <div class="m-appbar-left">
                  <span class="m-appbar-logo">DentaTrak</span>
                </div>
                <div class="m-appbar-right">
                  <span class="m-bell" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
                  </span>
                  <span class="m-appbar-practice"><?php echo t('marketing.mock.demo_practice'); ?></span>
                </div>
              </div>
              <div class="m-searchbar">
                <span class="m-search-icon" aria-hidden="true">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                </span>
                <input type="text" placeholder="<?php echo htmlspecialchars(t('marketing.mock.search_cases')); ?>" aria-label="<?php echo htmlspecialchars(t('marketing.mock.search_cases')); ?>">
                <span class="m-filter-icon" aria-hidden="true">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="4" y1="21" x2="4" y2="14"/><line x1="4" y1="10" x2="4" y2="3"/><line x1="12" y1="21" x2="12" y2="12"/><line x1="12" y1="8" x2="12" y2="3"/><line x1="20" y1="21" x2="20" y2="16"/><line x1="20" y1="12" x2="20" y2="3"/></svg>
                </span>
              </div>
              <div class="m-kanban-nav">
                <button type="button" class="m-kanban-prev" aria-label="<?php echo htmlspecialchars(t('marketing.mock.prev_column')); ?>" disabled>&lsaquo;</button>
                <select aria-label="<?php echo htmlspecialchars(t('marketing.mock.select_column')); ?>">
                  <option><?php echo t('cases.status.originated'); ?></option>
                  <option><?php echo t('cases.status.sent_to_external_lab'); ?></option>
                </select>
                <button type="button" class="m-kanban-next" aria-label="<?php echo htmlspecialchars(t('marketing.mock.next_column')); ?>">&rsaquo;</button>
              </div>
              <div class="m-board">
                <div class="m-board-header">
                  <span class="m-board-title"><?php echo t('cases.status.originated'); ?></span>
                  <span class="m-board-count">4</span>
                </div>
                <div class="m-board-cards">
                  <div class="m-case-card">
                    <div class="m-case-top">
                      <div>
                        <h4>Hannah Lindqvist</h4>
                        <span class="m-case-sub"><?php echo t('case_types.crown'); ?> &middot; Precision Dental Lab</span>
                      </div>
                      <span class="m-case-flag due"><?php echo t('marketing.mock.due_soon'); ?></span>
                    </div>
                    <div class="m-case-details">
                      <span><strong><?php echo t('marketing.mock.due_label'); ?></strong> Mar 9</span>
                      <span><strong><?php echo t('marketing.mock.assigned_label'); ?></strong> <?php echo t('marketing.mock.front_desk'); ?></span>
                    </div>
                    <div class="m-case-appt"><?php echo t('marketing.mock.appt_label'); ?> Mar 10</div>
                  </div>
                  <div class="m-case-card">
                    <div class="m-case-top">
                      <div>
                        <h4>Justin Vance</h4>
                        <span class="m-case-sub"><?php echo t('case_types.partial'); ?> &middot; SmileCraft Lab</span>
                      </div>
                      <span class="m-case-flag late"><?php echo t('marketing.mock.late'); ?></span>
                    </div>
                    <div class="m-case-details">
                      <span><strong><?php echo t('marketing.mock.due_label'); ?></strong> Mar 16</span>
                      <span><strong><?php echo t('marketing.mock.assigned_label'); ?></strong> <?php echo t('marketing.mock.back_office'); ?></span>
                    </div>
                  </div>
                  <div class="m-case-card">
                    <div class="m-case-top">
                      <div>
                        <h4>Sofia Patel</h4>
                        <span class="m-case-sub"><?php echo t('case_types.veneer'); ?> &middot; <?php echo t('marketing.mock.design_team'); ?></span>
                      </div>
                      <span class="m-case-flag appt"><?php echo t('marketing.mock.appt_risk'); ?></span>
                    </div>
                    <div class="m-case-details">
                      <span><strong><?php echo t('marketing.mock.due_label'); ?></strong> Mar 12</span>
                      <span><strong><?php echo t('marketing.mock.assigned_label'); ?></strong> Dr. Verrillo</span>
                    </div>
                    <div class="m-case-appt"><?php echo t('marketing.mock.appt_label'); ?> Mar 14</div>
                  </div>
                  <div class="m-case-card">
                    <div class="m-case-top">
                      <div>
                        <h4>Sarah Bennett</h4>
                        <span class="m-case-sub"><?php echo t('case_types.bridge'); ?> &middot; ReadyMADE Lab</span>
                      </div>
                      <span class="m-case-flag ready"><?php echo t('marketing.mock.ready'); ?></span>
                    </div>
                    <div class="m-case-details">
                      <span><strong><?php echo t('marketing.mock.due_label'); ?></strong> Mar 11</span>
                      <span><strong><?php echo t('marketing.mock.assigned_label'); ?></strong> <?php echo t('marketing.mock.front_desk'); ?></span>
                    </div>
                  </div>
                </div>
              </div>
              <div class="m-column-peek" aria-hidden="true">
                <div class="m-peek-col"></div>
              </div>
            </div>
          </div>

          <div class="m-device m-device-secondary" role="img" aria-label="<?php echo htmlspecialchars(t('marketing.mock.modal_aria')); ?>">
            <div class="m-notch"></div>
            <div class="m-screen">
              <div class="m-modal-header">
                <span class="m-modal-back" aria-hidden="true">&larr;</span>
                <span class="m-modal-title"><?php echo t('marketing.mock.edit_case'); ?></span>
                <span class="m-modal-actions" aria-hidden="true">&middot;&middot;&middot;</span>
              </div>
              <div class="m-modal-tabs">
                <span class="m-modal-tab active"><?php echo t('marketing.mock.details'); ?></span>
                <span class="m-modal-tab"><?php echo t('marketing.mock.comments'); ?></span>
              </div>
              <div class="m-section-nav">
                <select aria-label="<?php echo htmlspecialchars(t('marketing.mock.jump_to_section')); ?>">
                  <option><?php echo t('marketing.mock.jump_to_section'); ?></option>
                </select>
              </div>
              <div class="m-modal-summary">
                <div class="m-modal-patient">Sofia Patel</div>
                <div class="m-modal-meta"><?php echo t('case_types.veneer'); ?> &middot; SmileCraft Lab</div>
                <span class="m-patient-status appt"><?php echo t('marketing.mock.appt_risk'); ?></span>
              </div>
              <div class="m-modal-body">
                <div class="m-field-row">
                  <span class="m-field-label"><?php echo t('marketing.mock.dentist'); ?></span>
                  <span class="m-field-value">Dr. Verrillo</span>
                </div>
                <div class="m-field-row">
                  <span class="m-field-label"><?php echo t('marketing.mock.due'); ?></span>
                  <span class="m-field-value">Mar 12</span>
                </div>
                <div class="m-field-row">
                  <span class="m-field-label"><?php echo t('marketing.mock.assigned'); ?></span>
                  <span class="m-field-value">Dr. Verrillo</span>
                </div>
                <div class="m-field-row">
                  <span class="m-field-label"><?php echo t('marketing.mock.appt'); ?></span>
                  <span class="m-field-value">Mar 14, 2:00 PM</span>
                </div>
                <div class="m-field-row">
                  <span class="m-field-label"><?php echo t('marketing.mock.lab_ack'); ?></span>
                  <span class="m-field-value"><?php echo t('marketing.mock.lab_ack_value'); ?></span>
                </div>
                <div class="m-field-row">
                  <span class="m-field-label"><?php echo t('marketing.mock.promised'); ?></span>
                  <span class="m-field-value">Mar 15</span>
                </div>
                <div class="m-field-row">
                  <span class="m-field-label"><?php echo t('marketing.mock.shipment'); ?></span>
                  <span class="m-field-value">Tracking #1Z999AA</span>
                </div>
                <div class="m-detail-block">
                  <div class="m-block-label"><?php echo t('marketing.mock.notes'); ?></div>
                  <p><?php echo t('marketing.mock.notes_body'); ?></p>
                </div>
                <div class="m-detail-block">
                  <div class="m-block-label"><?php echo t('marketing.mock.attachments'); ?></div>
                  <div class="m-attachment-row">
                    <span class="m-attachment">scan_0314.stl</span>
                    <span class="m-attachment-label"><?php echo t('marketing.mock.scan_3d'); ?></span>
                  </div>
                </div>
              </div>
              <div class="m-modal-footer">
                <button type="button" class="m-save-btn"><?php echo t('marketing.mock.save_changes'); ?></button>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>

  <section class="section langs">
    <div class="container" data-reveal>
      <span class="eyebrow"><?php echo t('marketing.languages.eyebrow'); ?></span>
      <h2><?php echo t('marketing.languages.title'); ?></h2>
      <p class="lead"><?php echo t('marketing.languages.lead'); ?></p>
      <div class="lang-grid">
        <span class="lang-chip"><span class="lang-flag" aria-hidden="true"><svg viewBox="0 0 640 480"><rect width="640" height="480" fill="#fff"/><?php
          for ($i = 0; $i < 13; $i++) { printf('<rect y="%.2f" width="640" height="37.5" fill="%s"/>', $i * 480 / 13, $i % 2 ? '#fff' : '#B22234'); }
          echo '<rect width="255" height="259" fill="#3C3B6E"/>';
          for ($row = 0; $row < 9; $row++) {
              $count = $row % 2 ? 5 : 6;
              $y = 22 + $row * 26.5;
              $xStart = $row % 2 ? 36 : 20;
              for ($col = 0; $col < $count; $col++) {
                  $cx = $xStart + $col * 38; $cy = $y; $pts = [];
                  for ($k = 0; $k < 10; $k++) {
                      $a = -M_PI / 2 + $k * M_PI / 5;
                      $r = $k % 2 ? 2.6 : 6.2;
                      $pts[] = round($cx + $r * cos($a), 1) . ',' . round($cy + $r * sin($a), 1);
                  }
                  echo '<polygon points="' . implode(' ', $pts) . '" fill="#fff"/>';
              }
          }
        ?></svg></span>English</span>
        <span class="lang-chip"><span class="lang-flag" aria-hidden="true"><svg viewBox="0 0 640 480"><rect width="640" height="160" fill="#000"/><rect y="160" width="640" height="160" fill="#DD0000"/><rect y="320" width="640" height="160" fill="#FFCE00"/></svg></span>Deutsch</span>
        <span class="lang-chip"><span class="lang-flag" aria-hidden="true"><svg viewBox="0 0 640 480"><rect width="640" height="160" fill="#AA151B"/><rect y="160" width="640" height="160" fill="#F1BF00"/><rect y="320" width="640" height="160" fill="#AA151B"/></svg></span>Espa&ntilde;ol</span>
        <span class="lang-chip"><span class="lang-flag" aria-hidden="true"><svg viewBox="0 0 640 480"><rect width="640" height="480" fill="#0055A4"/><rect x="200" y="120" width="240" height="240" fill="#fff"/><rect x="240" y="160" width="160" height="160" fill="#EF4135"/></svg></span>Fran&ccedil;ais</span>
        <span class="lang-chip"><span class="lang-flag" aria-hidden="true"><svg viewBox="0 0 640 480"><rect width="640" height="160" fill="#D80621"/><rect y="160" width="640" height="160" fill="#fff"/><rect y="320" width="640" height="160" fill="#003DA5"/><path d="M320 60l17 52h55l-44 32 17 52-45-33-45 33 17-52-44-32h55z" fill="#FFD700"/></svg></span>Fran&ccedil;ais (Canada)</span>
        <span class="lang-chip"><span class="lang-flag" aria-hidden="true"><svg viewBox="0 0 640 480"><rect width="640" height="160" fill="#009246"/><rect y="160" width="640" height="160" fill="#fff"/><rect y="320" width="640" height="160" fill="#CE2B37"/></svg></span>Italiano</span>
        <span class="lang-chip"><span class="lang-flag" aria-hidden="true"><svg viewBox="0 0 640 480"><rect width="640" height="480" fill="#009C3B"/><path d="M320 120l40 90 98 8-75 60 26 96-89-55-89 55 26-96-75-60 98-8z" fill="#FFDF00"/><circle cx="320" cy="240" r="80" fill="#002776"/></svg></span>Portugu&ecirc;s (Brasil)</span>
        <span class="lang-chip"><span class="lang-flag" aria-hidden="true"><svg viewBox="0 0 640 480"><rect width="640" height="320" fill="#fff"/><rect y="320" width="640" height="160" fill="#0039A6"/></svg></span>&#1056;&#1091;&#1089;&#1089;&#1082;&#1080;&#1081;</span>
        <span class="lang-chip"><span class="lang-flag" aria-hidden="true"><svg viewBox="0 0 640 480"><rect width="640" height="320" fill="#fff"/><rect y="320" width="640" height="80" fill="#CD2E3A"/><rect y="400" width="640" height="80" fill="#0047A0"/><g fill="#111"><circle cx="120" cy="120" r="28"/><circle cx="200" cy="80" r="28"/><circle cx="280" cy="60" r="28"/><circle cx="360" cy="60" r="28"/><circle cx="440" cy="80" r="28"/><circle cx="520" cy="120" r="28"/></g></svg></span>&#54620;&#44397;&#50612;</span>
      </div>
    </div>
  </section>

  <section class="section plan-features">
    <div class="container">
      <?php
      // Plan feature comparison - every row reflects an enforced gate:
      //   all plans       max_cases=0 / no tier check (cases, attachments,
      //                   workflow stages, views, comments, Ask DentaTrak)
      //   practices/users PLAN_INCLUDED_PRACTICES + tier max_users
      //   Control+        hasControlAccess() (Insights, Recommendations)
      //   Scale           hasScaleAccess() (consolidated view, org Insights)
      //   Control+        Open Dental (hasIntegrationAccess() -> Control-tier
      //                   gate); scanner import remains in development.
      $planFeatureGroups = [
          ['label' => t('marketing.plan_features.cat_cases'), 'rows' => [
              ['label' => t('marketing.plan_features.unlimited_cases'), 'cells' => ['check', 'check', 'check']],
              ['label' => t('marketing.plan_features.unlimited_attachments'), 'cells' => ['check', 'check', 'check']],
              ['label' => t('marketing.plan_features.workflow_stages'), 'cells' => ['check', 'check', 'check']],
              ['label' => t('marketing.plan_features.views'), 'cells' => ['check', 'check', 'check']],
              ['label' => t('marketing.plan_features.comments'), 'cells' => ['check', 'check', 'check']],
              ['label' => t('marketing.plan_features.ask_dt'), 'info' => t('marketing.plan_features.ask_dt_info'), 'cells' => ['check', 'check', 'check']],
          ]],
          ['label' => t('marketing.plan_features.cat_practices'), 'rows' => [
              ['label' => t('marketing.plan_features.practices_included'), 'info' => t('marketing.plan_features.practices_included_info'), 'cells' => [t('marketing.plan_features.operate_practices'), t('marketing.plan_features.control_practices'), t('marketing.plan_features.scale_practices')]],
              ['label' => t('marketing.plan_features.team_members'), 'cells' => [t('marketing.plan_features.operate_users'), t('marketing.plan_features.unlimited'), t('marketing.plan_features.unlimited')]],
              ['label' => t('marketing.plan_features.consolidated_view'), 'info' => t('marketing.plan_features.consolidated_view_info'), 'cells' => ['dash', 'dash', 'check']],
          ]],
          ['label' => t('marketing.plan_features.cat_insights'), 'rows' => [
              ['label' => t('marketing.plan_features.practice_insights'), 'cells' => ['dash', 'check', 'check']],
              ['label' => t('marketing.plan_features.lab_insights'), 'cells' => ['dash', 'check', 'check']],
              ['label' => t('marketing.plan_features.org_insights'), 'info' => t('marketing.plan_features.org_insights_info'), 'cells' => ['dash', 'dash', 'check']],
          ]],
          ['label' => t('marketing.plan_features.cat_integrations'), 'rows' => [
              ['label' => t('marketing.plan_features.open_dental'), 'info' => t('marketing.plan_features.open_dental_info'), 'cells' => ['dash', 'check', 'check']],
              ['label' => t('marketing.plan_features.scanners'), 'info' => t('marketing.plan_features.scanners_info'), 'cells' => ['dash', t('marketing.plan_features.in_development'), t('marketing.plan_features.in_development')]],
          ]],
      ];
      ?>
      <div class="plan-compare" data-reveal>
        <h3><?php echo t('marketing.plan_features.title'); ?></h3>
        <p class="plan-compare-lead"><?php echo t('marketing.plan_features.lead'); ?></p>
        <div class="plan-compare-scroll">
          <table class="plan-table">
            <thead>
              <tr>
                <th scope="col" class="pf-first"><?php echo t('marketing.plan_features.feature_col'); ?></th>
                <th scope="col"><?php echo t('marketing.pricing.operate'); ?></th>
                <th scope="col"><?php echo t('marketing.pricing.control'); ?></th>
                <th scope="col"><?php echo t('marketing.pricing.scale'); ?></th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($planFeatureGroups as $group): ?>
              <tr class="pf-cat"><th scope="rowgroup" colspan="4"><?php echo $group['label']; ?></th></tr>
              <?php foreach ($group['rows'] as $row): ?>
              <tr>
                <th scope="row">
                  <?php echo $row['label']; ?><?php if (!empty($row['info'])): ?><button type="button" class="pf-info" aria-expanded="false" aria-label="<?php echo htmlspecialchars(t('marketing.plan_features.more_info', ['feature' => $row['label']])); ?>"><span aria-hidden="true">i</span><span class="pf-tip" role="tooltip"><?php echo $row['info']; ?></span></button><?php endif; ?>
                </th>
                <?php foreach ($row['cells'] as $cell): ?>
                <td><?php
                  if ($cell === 'check') {
                      echo '<span class="pf-check" aria-hidden="true">&#10003;</span><span class="visually-hidden">' . t('marketing.plan_features.included') . '</span>';
                  } elseif ($cell === 'dash') {
                      echo '<span class="pf-dash" aria-hidden="true">&mdash;</span><span class="visually-hidden">' . t('marketing.plan_features.not_included') . '</span>';
                  } elseif ($cell === 'soon') {
                      echo '<span class="pf-soon">' . t('marketing.plan_features.coming_soon') . '</span>';
                  } else {
                      echo '<span class="pf-text">' . $cell . '</span>';
                  }
                ?></td>
                <?php endforeach; ?>
              </tr>
              <?php endforeach; ?>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </section>

  <section id="pricing" class="section pricing">
    <div class="container">
      <div class="pricing-intro" data-reveal>
        <span class="eyebrow"><?php echo t('marketing.pricing.eyebrow'); ?></span>
        <h2><?php echo t('marketing.pricing.title'); ?></h2>
        <p class="lead"><?php echo t('marketing.pricing.lead'); ?></p>
        <p class="pricing-trial-note"><?php echo t('marketing.cta.no_credit_card'); ?></p>
        <p class="pricing-transparency"><strong><?php echo t('marketing.pricing.transparency_title'); ?></strong> <?php echo t('marketing.pricing.transparency_body'); ?></p>
      </div>
      <div class="plans">
        <div class="plan" data-reveal data-reveal-stagger="1" data-reveal-delay="150">
          <div class="plan-name"><?php echo t('marketing.pricing.operate'); ?></div>
          <div class="plan-price"><?php echo t('marketing.pricing.operate_price_month'); ?><span><?php echo t('marketing.pricing.per_month'); ?></span></div>
          <div class="plan-annual"><?php echo t('marketing.pricing.operate_annual'); ?></div>
          <a href="<?= $signupUrl ?>" class="btn btn-primary" style="width:100%;"><?php echo t('marketing.pricing.start_free'); ?></a>
          <p><?php echo t('marketing.pricing.operate_description'); ?></p>
          <ul>
            <li><?php echo t('marketing.pricing.operate_features_1'); ?></li>
            <li><?php echo t('marketing.pricing.operate_features_attachments'); ?></li>
            <li><?php echo t('marketing.pricing.operate_features_4'); ?></li>
            <li><?php echo t('marketing.pricing.operate_features_5'); ?></li>
            <li><?php echo t('marketing.pricing.operate_features_6'); ?></li>
            <li><?php echo t('marketing.pricing.operate_features_2'); ?></li>
            <li><?php echo t('marketing.pricing.operate_features_3'); ?></li>
          </ul>
        </div>
        <div class="plan featured" data-reveal data-reveal-stagger="2" data-reveal-delay="150">
          <span class="plan-popular"><?php echo t('marketing.pricing.most_popular'); ?></span>
          <div class="plan-name"><?php echo t('marketing.pricing.control'); ?></div>
          <div class="plan-price"><?php echo t('marketing.pricing.control_price_month'); ?><span><?php echo t('marketing.pricing.per_month'); ?></span></div>
          <div class="plan-annual"><?php echo t('marketing.pricing.control_annual'); ?></div>
          <a href="<?= $signupUrl ?>" class="btn btn-primary" style="width:100%;"><?php echo t('marketing.pricing.start_free'); ?></a>
          <p><?php echo t('marketing.pricing.control_description'); ?></p>
          <ul>
            <li><?php echo t('marketing.pricing.control_features_1'); ?></li>
            <li><?php echo t('marketing.pricing.control_features_2'); ?></li>
            <li><?php echo t('marketing.pricing.control_features_3'); ?></li>
            <li><?php echo t('marketing.pricing.control_features_4'); ?></li>
            <li><?php echo t('marketing.pricing.control_features_6'); ?></li>
            <li><?php echo t('marketing.pricing.scanner_available'); ?></li>
          </ul>
        </div>
        <div class="plan" data-reveal data-reveal-stagger="3" data-reveal-delay="150">
          <div class="plan-name"><?php echo t('marketing.pricing.scale'); ?></div>
          <div class="plan-price"><?php echo t('marketing.pricing.scale_price_month'); ?><span><?php echo t('marketing.pricing.per_month'); ?></span></div>
          <div class="plan-annual"><?php echo t('marketing.pricing.scale_annual'); ?></div>
          <a href="<?= $signupUrl ?>" class="btn btn-primary" style="width:100%;"><?php echo t('marketing.pricing.start_free'); ?></a>
          <p><?php echo t('marketing.pricing.scale_description'); ?></p>
          <ul>
            <li><?php echo t('marketing.pricing.scale_features_1'); ?></li>
            <li><?php echo t('marketing.pricing.scale_features_2'); ?></li>
            <li><?php echo t('marketing.pricing.scale_features_4'); ?></li>
            <li><?php echo t('marketing.pricing.scale_features_5'); ?></li>
            <li><?php echo t('marketing.pricing.scale_features_3'); ?></li>
          </ul>
          <div class="plan-extra"><strong><?php echo t('marketing.pricing.scale_addon_title'); ?></strong><br><?php echo t('marketing.pricing.scale_addon_month'); ?><br><?php echo t('marketing.pricing.scale_addon_year'); ?></div>
        </div>
      </div>
      </div>
    </div>
  </section>

  <section id="already-tracking" class="section compare">
    <div class="container">
      <h2 data-reveal><?php echo t('marketing.compare.title'); ?></h2>
      <p class="lead" data-reveal><?php echo t('marketing.compare.lead'); ?></p>
      <div class="cmp-panel" role="table" aria-label="<?php echo htmlspecialchars(t('marketing.compare.panel_aria')); ?>">
        <div class="cmp-head" role="row">
          <div class="cmp-h-q" role="columnheader"><?php echo t('marketing.compare.col_q'); ?></div>
          <div class="cmp-h-a" role="columnheader"><?php echo t('marketing.compare.col_a'); ?></div>
        </div>
        <?php for ($i = 1; $i <= 6; $i++) : ?>
        <div class="cmp-row" role="row" data-reveal data-reveal-stagger="<?php echo $i; ?>" data-reveal-delay="140">
          <div class="cmp-q" role="cell">
            <span class="cmp-q-text"><?php echo t('marketing.compare.r' . $i . 'q'); ?></span>
            <span class="cmp-q-sub"><?php echo t('marketing.compare.r' . $i . 's'); ?></span>
          </div>
          <div class="cmp-a" role="cell">
            <span class="cmp-check" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none"><circle class="cmp-ck-circle" cx="12" cy="12" r="11"/><path class="cmp-ck-path" d="M7 12.5l3.2 3.2L17 8.5"/></svg>
            </span>
            <span class="cmp-sr"><?php echo t('marketing.compare.sr_yes'); ?></span>
          </div>
        </div>
        <?php endfor; ?>
        <div class="cmp-note"><?php echo t('marketing.compare.note'); ?></div>
      </div>
    </div>
  </section>

<?php if ($showLandingTestimonials):
    require_once __DIR__ . '/api/survey-store.php';
    include __DIR__ . '/landing-testimonials.php';
endif; ?>

  <section class="section final-cta">
    <div class="container">
      <h2 data-reveal><?php echo t('marketing.cta.final_title'); ?></h2>
      <p class="lead" data-reveal data-reveal-delay="75"><?php echo t('marketing.cta.final_lead'); ?></p>
      <div data-reveal data-reveal-delay="150">
        <a href="<?= $signupUrl ?>" class="btn btn-primary"><?php echo t('marketing.cta.start_free'); ?></a>
        <a href="<?php echo htmlspecialchars($appConfig['demo_schedule_url'] ?? 'https://calendar.app.google/yAqq1U1VtvcSavqo7'); ?>" class="btn btn-secondary" target="_blank" rel="noopener"><?php echo t('marketing.demo.request_demo'); ?></a>
      </div>
      <p class="cta-note" data-reveal data-reveal-delay="200"><?php echo t('marketing.cta.no_credit_card'); ?></p>
      <p class="cta-signin" data-reveal data-reveal-delay="225"><a href="<?= $baseUrl ?>login.php"><?php echo t('marketing.cta.sign_in'); ?></a></p>
    </div>
  </section>

  <section class="trust">
    <div class="container">
      <div class="trust-items" data-reveal>
        <span><?php echo t('marketing.security.practice_based_access'); ?></span>
        <span><?php echo t('marketing.security.user_permissions'); ?></span>
        <span><?php echo t('marketing.security.encrypted_data_storage'); ?></span>
        <span><?php echo t('marketing.security.google_sign_in'); ?></span>
      </div>
    </div>
  </section>

  <footer class="footer">
    <div class="container">
      <div class="footer-grid">
        <div class="footer-brand">
          <a href="<?= $baseUrl ?>" class="footer-wordmark" aria-label="<?php echo htmlspecialchars(t('marketing.accessibility.home_aria')); ?>"><span class="denta">Denta</span><span class="trak">Trak</span></a>
          <p><?php echo t('marketing.footer.tagline'); ?></p>
        </div>
        <nav class="footer-nav" aria-label="Footer">
          <div>
            <h4><?php echo t('marketing.footer.product'); ?></h4>
            <a href="#how-it-works"><?php echo t('marketing.footer.how_it_works'); ?></a>
            <a href="#pricing"><?php echo t('marketing.footer.pricing'); ?></a>
            <a href="<?= $baseUrl ?>login.php"><?php echo t('marketing.footer.sign_in'); ?></a>
          </div>
          <div>
            <h4><?php echo t('marketing.footer.resources'); ?></h4>
            <a href="<?= $baseUrl . ($articleUrls['page_resources'] ?? 'resources') ?>"><?php echo t('marketing.footer.resources'); ?></a>
            <a href="<?= $baseUrl . ($articleUrls['page_about'] ?? 'about') ?>"><?php echo t('marketing.footer.about'); ?></a>
            <a href="mailto:<?php echo t('marketing.footer.support_email'); ?>"><?php echo t('marketing.footer.support'); ?></a>
          </div>
          <div>
            <h4><?php echo t('marketing.footer.legal'); ?></h4>
            <a href="<?php echo htmlspecialchars($hipaaUrl); ?>"><?php echo t('marketing.hipaa.h1'); ?></a>
            <a href="<?= $baseUrl ?>privacy.php"><?php echo t('marketing.footer.privacy'); ?></a>
            <a href="<?= $baseUrl ?>terms.php"><?php echo t('marketing.footer.terms'); ?></a>
          </div>
        </nav>
      </div>
      <div class="footer-bottom">
        <span>&copy; <?php echo date('Y'); ?> <?php echo htmlspecialchars($appName); ?>. <?php echo t('marketing.footer.copyright'); ?></span>
        <span><?php echo t('marketing.footer.support_email'); ?></span>
      </div>
    </div>
  </footer>

  <script>
    (function() {
      'use strict';

      // ============================================================
      // Product preview demo: Cases / Insights
      // ============================================================
      var demoViews = document.getElementById('demo-views');
      var demoCases = document.getElementById('demo-cases');
      var demoInsights = document.getElementById('demo-insights');
      var tabCases = document.getElementById('demo-tab-cases');
      var tabInsights = document.getElementById('demo-tab-insights');
      var demoFilter = document.getElementById('demo-filter');
      var appTabs = document.querySelectorAll('.app-tab');
      var appViews = document.querySelectorAll('.app-view');
      var insightsAnimated = false;
      var demoInView = false;

      function setViewHeight() {
        if (!demoViews || !demoCases || !demoInsights) return;
        var active = document.querySelector('.app-view.active');
        if (!active) return;
        // Measure the active panel's natural height
        demoViews.style.height = active.scrollHeight + 'px';
      }

      function animateMetricValue(el, target, duration) {
        var start = 0;
        var startTime = null;
        function step(timestamp) {
          if (!startTime) startTime = timestamp;
          var progress = Math.min((timestamp - startTime) / duration, 1);
          var current = Math.floor(start + (target - start) * progress);
          el.textContent = current;
          if (progress < 1) {
            requestAnimationFrame(step);
          } else {
            el.textContent = target;
          }
        }
        requestAnimationFrame(step);
      }

      function animateDemoInsights() {
        if (insightsAnimated) return;
        insightsAnimated = true;

        // Animate metric values
        var metricValues = document.querySelectorAll('#di-metrics .di-metric-value');
        metricValues.forEach(function(el) {
          var target = parseInt(el.getAttribute('data-value'), 10) || 0;
          el.textContent = '0';
          if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            animateMetricValue(el, target, 700);
          } else {
            el.textContent = target;
          }
        });

        // Animate donut chart segments
        var donut = document.getElementById('di-donut');
        if (donut) {
          var segs = donut.querySelectorAll('.di-donut-seg');
          var cumulative = 0;
          var circumference = 2 * Math.PI * 40; // ~251.2
          segs.forEach(function(seg) {
            var pct = parseFloat(seg.getAttribute('data-pct')) || 0;
            var offset = -cumulative * circumference / 100;
            var visible = pct * circumference / 100;
            // Start hidden (dash length 0) with the correct offset so the
            // final arc starts at the right point around the circle.
            seg.style.strokeDasharray = '0 ' + circumference;
            seg.style.strokeDashoffset = offset;
            if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
              setTimeout(function() {
                seg.style.strokeDasharray = visible + ' ' + circumference;
              }, 50);
            } else {
              seg.style.strokeDasharray = visible + ' ' + circumference;
            }
            cumulative += pct;
          });
        }

        // Animate line charts
        var lineCharts = demoInsights.querySelectorAll('.di-line-chart');
        lineCharts.forEach(function(chart) {
          chart.classList.add('animated');
        });

        // Animate bars
        var fills = demoInsights.querySelectorAll('.di-bar-fill');
        fills.forEach(function(fill) {
          var width = fill.getAttribute('data-width') || '0';
          fill.style.width = '0';
          if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            setTimeout(function() {
              fill.style.width = width + '%';
            }, 100);
          } else {
            fill.style.width = width + '%';
          }
        });
      }

      function switchDemoView(viewName) {
        var nextView = viewName === 'insights' ? demoInsights : demoCases;
        var nextTab = viewName === 'insights' ? tabInsights : tabCases;
        if (!nextView || !nextTab) return;
        if (nextTab.classList.contains('active')) return;

        if (demoFilter) {
          demoFilter.textContent = viewName === 'insights' ? 'Last 30 days' : 'Filters: All Cases';
        }
        appTabs.forEach(function(tab) {
          var isNext = tab === nextTab;
          tab.classList.toggle('active', isNext);
          tab.setAttribute('aria-selected', isNext ? 'true' : 'false');
          tab.setAttribute('tabindex', isNext ? '0' : '-1');
        });

        appViews.forEach(function(view) {
          var isNext = view === nextView;
          view.classList.toggle('active', isNext);
          view.setAttribute('aria-hidden', isNext ? 'false' : 'true');
        });

        setViewHeight();

        if (viewName === 'insights' && demoInView) {
          setTimeout(function() {
            animateDemoInsights();
          }, 100);
        }
      }

      if (tabCases && tabInsights) {
        tabCases.addEventListener('click', function() { switchDemoView('cases'); });
        tabInsights.addEventListener('click', function() { switchDemoView('insights'); });

        // Keyboard support: Left/Right arrows, Home/End
        appTabs.forEach(function(tab) {
          tab.addEventListener('keydown', function(e) {
            if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
              e.preventDefault();
              switchDemoView(tab === tabCases ? 'insights' : 'cases');
            } else if (e.key === 'Home') {
              e.preventDefault();
              switchDemoView('cases');
            } else if (e.key === 'End') {
              e.preventDefault();
              switchDemoView('insights');
            }
          });
        });
      }

      // Board / List toggle inside the demo Cases panel
      var demoViewBoardBtn = document.getElementById('demo-view-board');
      var demoViewListBtn = document.getElementById('demo-view-list');
      var demoBoardView = document.getElementById('demo-board-view');
      var demoListView = document.getElementById('demo-list-view');

      function setDemoCaseView(mode) {
        if (!demoBoardView || !demoListView) return;
        var isList = mode === 'list';
        demoBoardView.hidden = isList;
        demoListView.hidden = !isList;
        if (demoViewBoardBtn) {
          demoViewBoardBtn.classList.toggle('active', !isList);
          demoViewBoardBtn.setAttribute('aria-pressed', isList ? 'false' : 'true');
        }
        if (demoViewListBtn) {
          demoViewListBtn.classList.toggle('active', isList);
          demoViewListBtn.setAttribute('aria-pressed', isList ? 'true' : 'false');
        }
        setViewHeight();
      }
      if (demoViewBoardBtn && demoViewListBtn) {
        demoViewBoardBtn.addEventListener('click', function() { setDemoCaseView('board'); });
        demoViewListBtn.addEventListener('click', function() { setDemoCaseView('list'); });
      }

      // Observe demo visibility to pause/resume animations
      if ('IntersectionObserver' in window) {
        var demoObserver = new IntersectionObserver(function(entries) {
          entries.forEach(function(entry) {
            demoInView = entry.isIntersecting;
            if (entry.isIntersecting && demoInsights && demoInsights.classList.contains('active') && !insightsAnimated) {
              animateDemoInsights();
            }
          });
        }, { threshold: 0.3 });
        if (demoViews) demoObserver.observe(demoViews);
      } else {
        demoInView = true;
      }

      // Set initial view height once fonts/rendering settle
      if (window.requestAnimationFrame) {
        requestAnimationFrame(function() {
          setViewHeight();
          if (demoInsights) {
            // Pre-animate on initial load if prefers-reduced-motion is on
            if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
              animateDemoInsights();
            }
          }
        });
      } else {
        setViewHeight();
      }
      window.addEventListener('resize', setViewHeight);

      // ============================================================
      // Problem illustration: fragmented information becomes one case
      // ============================================================
      var problemVisual = document.getElementById('problem-visual');
      var problemConnections = document.getElementById('problem-connections');
      var problemGroup = document.getElementById('problem-connections-group');
      var fragments = document.querySelectorAll('.fragment');
      var problemCase = document.querySelector('.problem-case');
      var illustrationInView = false;
      var hasAnimated = false;
      var hoverTimer = null;
      var reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

      function updateConnectionLines() {
        if (!problemVisual || !problemConnections || !problemCase || !problemGroup) return;
        // Skip on mobile where fragments are no longer absolute
        if (window.getComputedStyle(fragments[0]).position !== 'absolute') {
          problemGroup.innerHTML = '';
          return;
        }

        var visualRect = problemVisual.getBoundingClientRect();
        var caseRect = problemCase.getBoundingClientRect();
        var cx = (caseRect.left - visualRect.left) + caseRect.width / 2;
        var cy = (caseRect.top - visualRect.top) + caseRect.height / 2;

        var svgWidth = visualRect.width;
        var svgHeight = visualRect.height;
        problemConnections.setAttribute('viewBox', '0 0 ' + svgWidth + ' ' + svgHeight);

        var lines = [];
        fragments.forEach(function(fragment) {
          var rect = fragment.getBoundingClientRect();
          var fx = (rect.left - visualRect.left) + rect.width / 2;
          var fy = (rect.top - visualRect.top) + rect.height / 2;
          var color = fragment.getAttribute('data-color') || '#9ca3af';
          lines.push('<line x1="' + fx.toFixed(1) + '" y1="' + fy.toFixed(1) + '" x2="' + cx.toFixed(1) + '" y2="' + cy.toFixed(1) + '" stroke="' + color + '"></line>');
        });
        problemGroup.innerHTML = lines.join('');
      }

      function spreadFragments() {
        if (!problemVisual) return;
        problemVisual.classList.add('is-active');
      }

      function convergeFragments() {
        if (!problemVisual) return;
        problemVisual.classList.remove('is-active');
        if (reduceMotion) {
          problemVisual.classList.add('is-converging');
          updateConnectionLines();
          return;
        }
        problemVisual.classList.add('is-converging');
        // Update connection lines after the inward animation completes so the
        // lines draw from the converged positions and do not detach mid-motion.
        setTimeout(function() {
          if (!problemVisual) return;
          updateConnectionLines();
        }, 900);
      }

      function resetIllustration() {
        if (!problemVisual) return;
        problemVisual.classList.remove('is-active', 'is-converging');
      }

      function playIllustrationOnce() {
        if (hasAnimated || reduceMotion) return;
        spreadFragments();
        setTimeout(function() {
          convergeFragments();
        }, 400);
        hasAnimated = true;
      }

      function playHoverIn() {
        if (reduceMotion) {
          problemVisual.classList.add('is-converging');
          updateConnectionLines();
          return;
        }
        clearTimeout(hoverTimer);
        spreadFragments();
        hoverTimer = setTimeout(function() {
          convergeFragments();
        }, 400);
      }

      function playHoverOut() {
        clearTimeout(hoverTimer);
        resetIllustration();
      }

      if (problemVisual && !reduceMotion) {
        problemVisual.addEventListener('mouseenter', playHoverIn);
        problemVisual.addEventListener('mouseleave', playHoverOut);
        problemVisual.addEventListener('focus', playHoverIn, true);
        problemVisual.addEventListener('blur', playHoverOut, true);

        // Tap/click to replay on touch or keyboard-activated devices.
        // Click does not fire during scroll, so it will not replay while the
        // user is simply scrolling past the section.
        problemVisual.addEventListener('click', function() {
          if (problemVisual.classList.contains('is-active') || problemVisual.classList.contains('is-converging')) {
            resetIllustration();
            setTimeout(playHoverIn, 80);
          } else {
            playHoverIn();
          }
        });
      } else if (problemVisual && reduceMotion) {
        // Reduced motion: keep the resting layout; connection lines fade in on
        // hover/focus/click, but the cards themselves do not move.
      }

      // Trigger once when substantially in viewport on mobile/no-hover
      if ('IntersectionObserver' in window && problemVisual) {
        var problemObserver = new IntersectionObserver(function(entries) {
          entries.forEach(function(entry) {
            if (entry.isIntersecting && !illustrationInView) {
              illustrationInView = true;
              if (window.matchMedia('(pointer: coarse)').matches || reduceMotion) {
                playIllustrationOnce();
              }
            }
          });
        }, { threshold: 0.4 });
        problemObserver.observe(problemVisual);
      }

      // Recalculate connection lines on resize (debounced)
      var resizeTimer;
      window.addEventListener('resize', function() {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(function() {
          if (problemVisual && problemVisual.classList.contains('is-converging')) {
            updateConnectionLines();
          }
        }, 150);
      });

      // ============================================================
      // Shared scroll reveal for remaining landing sections
      // ============================================================
      (function() {
        var revealSelector = '[data-reveal]';
        var revealElements = document.querySelectorAll(revealSelector);
        if (!revealElements.length) return;

        var reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        var isMobile = window.matchMedia('(max-width: 900px)').matches;
        var staggerStep = isMobile ? 80 : 140;
        var groupMultiplier = isMobile ? 0.5 : 1;
        var rootMargin = isMobile ? '0px 0px -12% 0px' : '0px 0px -25% 0px';

        function cleanRevealClasses(el) {
          el.classList.remove('reveal', 'reveal-up', 'reveal-left', 'reveal-right');
          el.classList.remove('reveal-stagger-1', 'reveal-stagger-2', 'reveal-stagger-3', 'reveal-stagger-4', 'reveal-stagger-5', 'reveal-stagger-6');
        }

        function revealAll() {
          revealElements.forEach(function(el) {
            cleanRevealClasses(el);
            el.classList.add('is-revealed');
            el.style.transitionDelay = '';
          });
        }

        function setRevealDelay(el) {
          var stagger = parseInt(el.getAttribute('data-reveal-stagger'), 10) || 0;
          var group = parseInt(el.getAttribute('data-reveal-delay'), 10) || 0;
          var delay = Math.round((group * groupMultiplier) + (stagger > 1 ? (stagger - 1) * staggerStep : 0));
          el.style.transitionDelay = delay + 'ms';
        }

        function onRevealTransitionEnd(el, cb) {
          function handler(e) {
            if (e.propertyName === 'transform') {
              el.removeEventListener('transitionend', handler);
              cleanRevealClasses(el);
              if (cb) cb();
            }
          }
          el.addEventListener('transitionend', handler);
        }

        function handleStepIcon(el) {
          if (!el.classList.contains('step')) return;
          onRevealTransitionEnd(el, function() {
            el.classList.add('step-icon-animated');
          });
        }

        function handleStatusPulse(el) {
          if (!el.classList.contains('case-card') || !el.closest('.attention-col')) return;
          onRevealTransitionEnd(el, function() {
            el.classList.add('status-pulse');
          });
        }

        function handlePricingEmphasis(el) {
          if (!el.classList.contains('plan')) return;
          onRevealTransitionEnd(el, function() {
            var plans = document.querySelectorAll('.plan');
            var allRevealed = true;
            plans.forEach(function(plan) {
              if (!plan.classList.contains('is-revealed')) allRevealed = false;
            });
            if (allRevealed) {
              var featured = document.querySelector('.plan.featured');
              if (featured) featured.classList.add('is-featured-emphasized');
            }
          });
        }

        if (reduceMotion || !('IntersectionObserver' in window)) {
          revealAll();
          return;
        }

        try {
          // Re-order pricing stagger indices by visual position so the featured
          // plan still leads naturally on mobile where .plan.featured has order:-1.
          var planEls = Array.prototype.slice.call(document.querySelectorAll('.plan'));
          if (planEls.length > 1) {
            planEls.sort(function(a, b) {
              var ar = a.getBoundingClientRect();
              var br = b.getBoundingClientRect();
              if (Math.abs(ar.top - br.top) > 2) return ar.top - br.top;
              return ar.left - br.left;
            });
            planEls.forEach(function(plan, i) {
              plan.setAttribute('data-reveal-stagger', i + 1);
            });
          }

          revealElements.forEach(function(el) {
            var dir = el.getAttribute('data-reveal-dir') || 'up';
            el.classList.add('reveal');
            if (dir !== 'up') el.classList.add('reveal-' + dir);
            setRevealDelay(el);
          });

          var observer = new IntersectionObserver(function(entries, obs) {
            entries.forEach(function(entry) {
              if (entry.isIntersecting) {
                var el = entry.target;
                el.classList.add('is-revealed');
                obs.unobserve(el);
                handleStepIcon(el);
                handleStatusPulse(el);
                handlePricingEmphasis(el);
              }
            });
          }, { threshold: 0, rootMargin: rootMargin });

          revealElements.forEach(function(el) {
            observer.observe(el);
          });
        } catch (e) {
          // If the reveal engine fails at runtime, make sure content remains visible.
          revealAll();
        }
      })();

      // ============================================================
      // Demo request modal
      // ============================================================
      if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', startDemoModal);
      } else {
        startDemoModal();
      }

      function startDemoModal() {
        (function() {
        'use strict';
        var snapshot = document.querySelector('#insights .insights-snapshot');
        if (!snapshot || !('IntersectionObserver' in window)) return;
        var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        var animated = false;

        function animateFloatValue(el, target, duration) {
          var startTime = null;
          function step(timestamp) {
            if (!startTime) startTime = timestamp;
            var progress = Math.min((timestamp - startTime) / duration, 1);
            var current = (target * progress).toFixed(1);
            el.textContent = current;
            if (progress < 1) {
              requestAnimationFrame(step);
            } else {
              el.textContent = target.toFixed(1);
            }
          }
          requestAnimationFrame(step);
        }

        function start() {
          if (animated) return;
          animated = true;
          if (reduce) return;

          // Metric values
          var metrics = snapshot.querySelectorAll('.di-metric-value[data-value]');
          metrics.forEach(function(el, i) {
            var target = parseInt(el.getAttribute('data-value'), 10);
            el.textContent = '0';
            setTimeout(function() {
              animateMetricValue(el, target, 500);
            }, i * 80);
          });

          // Donut chart segments
          var donut = snapshot.querySelector('.di-donut');
          if (donut) {
            var segs = donut.querySelectorAll('.di-donut-seg');
            var cumulative = 0;
            var circumference = 2 * Math.PI * 40; // ~251.2
            segs.forEach(function(seg, i) {
              var pct = parseFloat(seg.getAttribute('data-pct')) || 0;
              var offset = -cumulative * circumference / 100;
              var visible = pct * circumference / 100;
              seg.style.strokeDasharray = '0 ' + circumference;
              seg.style.strokeDashoffset = offset;
              seg.style.transitionDelay = (i * 80) + 'ms';
              setTimeout(function() {
                seg.style.strokeDasharray = visible + ' ' + circumference;
              }, 30);
              cumulative += pct;
            });
          }

          // Line chart
          var chart = snapshot.querySelector('.di-line-chart');
          if (chart) {
            var path = chart.querySelector('.di-line-path');
            var dots = chart.querySelectorAll('.di-line-dot[data-dot]');
            if (path) {
              var length = path.getTotalLength();
              path.style.transition = 'none';
              path.style.strokeDasharray = length + ' ' + length;
              path.style.strokeDashoffset = length;
              path.getBoundingClientRect();
              setTimeout(function() {
                path.style.transition = 'stroke-dashoffset 0.8s ease';
                path.style.strokeDashoffset = '0';
              }, 250);
            }
            dots.forEach(function(dot, i) {
              dot.style.transition = 'none';
              dot.style.opacity = '0';
              dot.getBoundingClientRect();
              dot.style.transition = 'opacity 0.3s ease ' + (250 + (i * 180)) + 'ms';
              dot.style.opacity = '1';
            });
          }

          // Average Lab Turnaround
          var lab = snapshot.querySelector('.di-kpi-number[data-value]');
          if (lab) {
            var labTarget = parseFloat(lab.getAttribute('data-value'));
            setTimeout(function() {
              animateFloatValue(lab, labTarget, 500);
            }, 700);
          }

          // Recommendation
          var smart = snapshot.querySelector('.di-smart');
          if (smart) {
            smart.style.transition = 'none';
            smart.style.opacity = '0';
            smart.style.transform = 'translateY(8px)';
            smart.getBoundingClientRect();
            setTimeout(function() {
              smart.style.transition = 'opacity 0.4s ease, transform 0.4s ease';
              smart.style.opacity = '1';
              smart.style.transform = 'translateY(0)';
            }, 1000);
          }
        }

        var io = new IntersectionObserver(function(entries) {
          if (entries[0].isIntersecting) {
            start();
            io.disconnect();
          }
        }, { threshold: 0.2 });
        io.observe(snapshot);
      })();
      }
    })();
  </script>

  

  <script>
    // Plan-feature info tooltips: click toggles for touch; focus/hover are
    // handled in CSS; Escape or an outside tap dismisses.
    (function () {
      var tips = document.querySelectorAll('.pf-info');
      function closeAll(except) {
        tips.forEach(function (b) { if (b !== except) b.setAttribute('aria-expanded', 'false'); });
      }
      tips.forEach(function (btn) {
        btn.addEventListener('click', function (e) {
          e.stopPropagation();
          var open = btn.getAttribute('aria-expanded') === 'true';
          closeAll(btn);
          btn.setAttribute('aria-expanded', open ? 'false' : 'true');
        });
      });
      document.addEventListener('click', function () { closeAll(null); });
      document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { closeAll(null); }
      });
    })();
  </script>

  <script>
    // Collapsed navigation: hamburger toggle, Escape closes and returns
    // focus, link selection closes, and resizing back to desktop clears
    // any open-menu state. Closed menu is `hidden`, so its items are
    // never keyboard-focusable.
    (function () {
      var toggle = document.getElementById('nav-menu-toggle');
      var menu = document.getElementById('nav-menu');
      if (!toggle || !menu) return;
      var labelOpen = <?php echo json_encode(t('marketing.navigation.menu_open')); ?>;
      var labelClose = <?php echo json_encode(t('marketing.navigation.menu_close')); ?>;
      var mq = window.matchMedia('(max-width: 1220px)');
      function closeMenu() {
        menu.hidden = true;
        toggle.setAttribute('aria-expanded', 'false');
        toggle.setAttribute('aria-label', labelOpen);
      }
      toggle.addEventListener('click', function () {
        var open = menu.hidden;
        menu.hidden = !open;
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        toggle.setAttribute('aria-label', open ? labelClose : labelOpen);
      });
      menu.addEventListener('click', function (e) {
        if (e.target.closest('a')) closeMenu();
      });
      document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && !menu.hidden) { closeMenu(); toggle.focus(); }
      });
      document.addEventListener('click', function (e) {
        if (!menu.hidden && !menu.contains(e.target) && !toggle.contains(e.target)) closeMenu();
      });
      (mq.addEventListener ? mq.addEventListener.bind(mq, 'change') : mq.addListener.bind(mq))(function (e) {
        if (!e.matches) closeMenu();
      });
    })();
  </script>

  <script>
  // Scattered-info illustration: pause offscreen + manual pause/resume.
  (function () {
    var stage = document.getElementById('problem-visual');
    var btn = document.getElementById('pvToggle');
    if (!stage || !btn) return;
    var userPaused = false;
    var labels = {
      pause: <?php echo json_encode(t('marketing.problem.anim_pause')); ?>,
      resume: <?php echo json_encode(t('marketing.problem.anim_resume')); ?>
    };
    function apply() {
      stage.classList.toggle('pv-paused', userPaused || stage.classList.contains('pv-offscreen'));
      btn.textContent = userPaused ? labels.resume : labels.pause;
      btn.setAttribute('aria-pressed', userPaused ? 'true' : 'false');
    }
    btn.addEventListener('click', function () { userPaused = !userPaused; apply(); });
    if ('IntersectionObserver' in window) {
      new IntersectionObserver(function (entries) {
        stage.classList.toggle('pv-offscreen', !entries[0].isIntersecting);
        apply();
      }, { threshold: 0.05 }).observe(stage);
    }
    apply();
  })();
  </script>

    <script>
  // How-it-works walkthrough: 7 scenes, autoplay once then hold, full controls.
  (function () {
    var wrap = document.getElementById('hwWalk');
    if (!wrap) return;
    var scenes = wrap.querySelectorAll('.hw-scene');
    var steps = wrap.querySelectorAll('.hw-step');
    var title = document.getElementById('hwSceneTitle');
    var copy = document.getElementById('hwSceneCopy');
    var dots = document.getElementById('hwDots');
    var btnPrev = document.getElementById('hwPrev');
    var btnNext = document.getElementById('hwNext');
    var btnPause = document.getElementById('hwPause');
    var btnReplay = document.getElementById('hwReplay');
    var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var labels = {
      pause: <?php echo json_encode(t('marketing.walkthrough.pause')); ?>,
      play: <?php echo json_encode(t('marketing.walkthrough.play')); ?>
    };
    var meta = <?php $o=[];$c=[];for($i=1;$i<=7;$i++){$o[$i]=t('marketing.walkthrough.step'.$i.'_title');$c[$i]=t('marketing.walkthrough.step'.$i.'_copy');}echo json_encode(['t'=>$o,'c'=>$c],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE); ?>;
    var HW_K = 0.5615795;
    var DUR = {1:Math.round(9500*HW_K), 2:Math.round(13000*HW_K), 3:Math.round(11200*HW_K), 4:Math.round(10800*HW_K), 5:Math.round(9800*HW_K), 6:Math.round(10400*HW_K), 7:Math.round(12200*HW_K)};
    var current = 1, playing = false, cssFrozen = false, timer = null, visible = false;
    for (var i = 1; i <= 7; i++) { var d = document.createElement('span'); d.className = 'hw-dot'; dots.appendChild(d); }
    var dotEls = dots.querySelectorAll('.hw-dot');
    function applyFreeze() {
      wrap.classList.toggle('hw-paused', cssFrozen || !visible || document.hidden);
    }
    function show(n, userInitiated) {
      current = n;
      scenes.forEach(function (s) {
        var on = +s.dataset.scene === n;
        s.classList.toggle('hw-active', on);
        if (on) s.removeAttribute('hidden'); else s.setAttribute('hidden', '');
      });
      steps.forEach(function (s) { s.setAttribute('aria-selected', +s.dataset.step === n ? 'true' : 'false'); });
      dotEls.forEach(function (d, i) { d.classList.toggle('on', i === n - 1); });
      title.textContent = meta.t[n]; copy.textContent = meta.c[n];
      if (n === 7 && !reduced) { runKpis(); planDashScroll(); runRingCounts(); } else if (n === 7) { var v = wrap.querySelector('.hw7-view'); if (v) v.scrollTop = 0; resetRingText(); }
      if (n === 1) positionHw1Cursor();
      if (n === 4) positionHw4Lines();
      if (n === 2) positionHw2Cursor();
      wrap.classList.remove('hw-anim'); void wrap.offsetWidth;
      if (!reduced) wrap.classList.add('hw-anim');
      if (userInitiated) { playing = false; syncPause(); }
      queue();
    }
    function queue() {
      clearTimeout(timer);
      if (!playing || !visible) return;
      timer = setTimeout(function () {
        if (current >= 7) { finish(); return; }
        show(current + 1, false);
      }, DUR[current] || 9000);
    }
    function finish() { playing = false; clearTimeout(timer); btnReplay.hidden = false; btnPause.hidden = true; }
    function syncPause() {
      btnPause.textContent = playing ? labels.pause : labels.play;
      btnPause.setAttribute('aria-pressed', playing ? 'false' : 'true');
    }
    btnPrev.addEventListener('click', function () { show(current === 1 ? 7 : current - 1, true); });
    btnNext.addEventListener('click', function () { show(current === 7 ? 1 : current + 1, true); });
    btnPause.addEventListener('click', function () {
      cssFrozen = !cssFrozen; playing = !cssFrozen; syncPause(); applyFreeze();
      if (playing) queue(); else clearTimeout(timer);
    });
    btnReplay.addEventListener('click', function () {
      btnReplay.hidden = true; btnPause.hidden = false;
      cssFrozen = false; playing = visible && !reduced; syncPause(); applyFreeze();
      show(1, false);
    });
    steps.forEach(function (s) { s.addEventListener('click', function () { show(+s.dataset.step, true); }); });
    if ('IntersectionObserver' in window) {
      new IntersectionObserver(function (e) {
        visible = e[0].isIntersecting;
        applyFreeze();
        if (visible && !playing && !reduced && !cssFrozen) { playing = true; syncPause(); queue(); }
        if (!visible) { playing = false; clearTimeout(timer); syncPause(); }
      }, { threshold: 0.35 }).observe(wrap);
    } else { visible = true; playing = !reduced; syncPause(); queue(); }
    document.addEventListener('visibilitychange', function () {
      applyFreeze();
      if (document.hidden) { clearTimeout(timer); } else if (playing && visible) { queue(); }
    });
    var dashRaf = null, dashTimer = null, cur2Timer = null, ringTimers = [];
    function resetRingText() { wrap.querySelectorAll('.hw7-rv').forEach(function (t, i) { t.textContent = [95,88,91][i] + '%'; var ring = t.closest('.hw7-ring'), arc = ring ? ring.querySelector('.hw7-rf') : null; if (arc) arc.style.strokeDashoffset = ''; }); }
    function runRingCounts() {
      var vals = [95, 88, 91], delays = [6600*HW_K, 6750*HW_K, 6900*HW_K];
      wrap.querySelectorAll('.hw7-rv').forEach(function (t, i) {
        var ring = t.closest('.hw7-ring'), arc = ring ? ring.querySelector('.hw7-rf') : null;
        t.textContent = '0%';
        if (arc) arc.style.strokeDashoffset = '163.4';
        ringTimers.push(setTimeout(function () {
          var t0 = null;
          function step(ts) { if (!t0) t0 = ts; var p = Math.min((ts - t0) / (1000*HW_K), 1);
            t.textContent = Math.round(vals[i] * p) + '%';
            if (arc) arc.style.strokeDashoffset = (163.4 * (1 - vals[i] * p / 100)).toFixed(1);
            if (p < 1) ringTimers.push(requestAnimationFrame(step)); }
          ringTimers.push(requestAnimationFrame(step));
        }, delays[i]));
      });
    }
    function planDashScroll() {
      var view = wrap.querySelector('.hw7-view'), target = wrap.querySelector('.hw7-labs');
      if (!view || !target) return;
      view.scrollTop = 0;
      var vr = view.getBoundingClientRect(), tr = target.getBoundingClientRect();
      var dest = Math.max(0, tr.top - vr.top - 6);
      if (dest < 4) return;
      dashTimer = setTimeout(function () {
        var from = view.scrollTop, t0 = null, dur = 800*HW_K;
        function step(ts) {
          if (!t0) t0 = ts;
          var p = Math.min((ts - t0) / dur, 1);
          var e = p < 0.5 ? 2 * p * p : 1 - Math.pow(-2 * p + 2, 2) / 2;
          view.scrollTop = from + (dest - from) * e;
          if (p < 1) dashRaf = requestAnimationFrame(step);
        }
        dashRaf = requestAnimationFrame(step);
      }, 3600*HW_K);
    }
    function runKpis() {
      wrap.querySelectorAll('.hw7-kv').forEach(function (el) {
        var target = parseFloat(el.dataset.v), dec = el.dataset.v.indexOf('.') > -1 ? 1 : 0;
        var t0 = null;
        function tick(ts) { if (!t0) t0 = ts; var p = Math.min((ts - t0) / (1100*HW_K), 1);
          el.textContent = (target * p).toFixed(dec) + (dec ? 'd' : target === 93 ? '%' : '');
          if (p < 1 && playing !== null) requestAnimationFrame(tick); }
        requestAnimationFrame(tick);
      });
    }
    var hw1Scene = wrap.querySelector('.hw-scene[data-scene="1"]');
    function positionHw1Cursor() {
      if (!hw1Scene) return;
      if (hw1Scene.getBoundingClientRect().width < 2) {
        if (current === 1) { clearTimeout(cur2Timer); cur2Timer = setTimeout(positionHw1Cursor, 200); }
        return;
      }
      requestAnimationFrame(function () {
        var s = hw1Scene.getBoundingClientRect();
        if (s.width < 2) { if (current === 1) { clearTimeout(cur2Timer); cur2Timer = setTimeout(positionHw1Cursor, 200); } return; }
        function cx(el) { var r = el.getBoundingClientRect(); return (r.left + r.width / 2 - s.left) + 'px'; }
        function cy(el) { var r = el.getBoundingClientRect(); return (r.top + r.height / 2 - s.top) + 'px'; }
        var add = hw1Scene.querySelector('.hw1-addbtn'), ed = hw1Scene.querySelector('.hw1-edit'), qc = hw1Scene.querySelector('.hw1-qc');
        if (add) { hw1Scene.style.setProperty('--cx1', cx(add)); hw1Scene.style.setProperty('--cy1', cy(add)); }
        // The pencil sits in column 1's head; the Quality Check expansion
        // squeezes column widths, so a pre-expansion cx2 lands right of the
        // pencil on the AT LAB column (Inlay #2). Only cache it once the
        // layout has actually expanded - retry every 200ms until it has.
        var expanded = !qc || qc.getBoundingClientRect().width > 60;
        if (ed && expanded) { hw1Scene.style.setProperty('--cx2', cx(ed)); hw1Scene.style.setProperty('--cy2', cy(ed)); }
        // Keep re-measuring for ~1s after the column starts expanding: the
        // squeeze animates column widths, so the first expanded frame is
        // still shifting - the last write lands on the settled pencil.
        if (expanded && !hw1Scene._qcDoneAt) hw1Scene._qcDoneAt = Date.now();
        var pending = !expanded || (Date.now() - hw1Scene._qcDoneAt < 1000);
        if (pending && current === 1) { clearTimeout(cur2Timer); cur2Timer = setTimeout(positionHw1Cursor, 200); }
      });
    }
    var hw4Wrap = wrap.querySelector('.hw-scene[data-scene="4"] .hw4-wrap');
    function positionHw4Lines() {
      if (!hw4Wrap || hw4Wrap.getBoundingClientRect().width < 2) return;
      requestAnimationFrame(function () {
        var w = hw4Wrap.getBoundingClientRect(); if (w.width < 2) return;
        var card = hw4Wrap.querySelector('.hw4-case'); if (!card) return;
        var cw = card.offsetWidth, ch = card.offsetHeight;
        function tx(el) {
          var p = el.getBoundingClientRect();
          var cx = Math.min(Math.max(p.left + p.width / 2 - w.left - cw / 2, 4), w.width - cw - 4);
          var cy = Math.max(p.top - w.top - ch - 10, 4);
          return [cx + 'px', cy + 'px'];
        }
        var p1 = hw4Wrap.querySelector('.hw4-p1'), p2 = hw4Wrap.querySelector('.hw4-p2'), p3 = hw4Wrap.querySelector('.hw4-p3');
        var c0x = Math.min(Math.max(w.width / 2 - cw / 2, 4), w.width - cw - 4) + 'px';
        var c0y = '8px';
        if (p1) { var t1 = tx(p1); c0y = t1[1]; hw4Wrap.style.setProperty('--c1x', t1[0]); hw4Wrap.style.setProperty('--c1y', t1[1]); }
        if (p2) { var t2 = tx(p2); hw4Wrap.style.setProperty('--c2x', t2[0]); hw4Wrap.style.setProperty('--c2y', t2[1]); }
        if (p3) { var t3 = tx(p3); hw4Wrap.style.setProperty('--c3x', t3[0]); hw4Wrap.style.setProperty('--c3y', t3[1]); }
        hw4Wrap.style.setProperty('--c0x', c0x); hw4Wrap.style.setProperty('--c0y', c0y);
      });
    }
    var hw2Scene = wrap.querySelector('.hw-scene[data-scene="2"]');
    function positionHw2Cursor() {
      if (!hw2Scene || hw2Scene.getBoundingClientRect().width < 2) return;
      requestAnimationFrame(function () {
        var s = hw2Scene.getBoundingClientRect(); if (s.width < 2) return;
        function mx(el) { var r = el.getBoundingClientRect(); return ((r.left + r.width / 2 - s.left) / s.width * 100) + '%'; }
        function my(el) { var r = el.getBoundingClientRect(); return ((r.top + r.height / 2 - s.top) / s.height * 100) + '%'; }
        var f = hw2Scene.querySelector('.hw-field'), b = hw2Scene.querySelector('.hw-invbtn');
        if (f) { hw2Scene.style.setProperty('--f2x', mx(f)); hw2Scene.style.setProperty('--f2y', my(f)); }
        if (b) { hw2Scene.style.setProperty('--b2x', mx(b)); hw2Scene.style.setProperty('--b2y', my(b)); }
      });
    }
    window.addEventListener('resize', function () { if (current === 1) positionHw1Cursor(); if (current === 4) positionHw4Lines(); if (current === 2) positionHw2Cursor(); });
    if (document.fonts && document.fonts.ready) { document.fonts.ready.then(function () { if (current === 1) positionHw1Cursor(); if (current === 4) positionHw4Lines(); if (current === 2) positionHw2Cursor(); }); }
    show(1, false);
    if (reduced) { btnPause.hidden = true; }
  })();
  </script>
  <script>
  // Ask DentaTrak demo: typed question -> bubble -> dots -> answer -> hold -> next.
  (function () {
    var root = document.getElementById('askDemo');
    if (!root) return;
    var userMsg = document.getElementById('askUserMsg');
    var aiMsg = document.getElementById('askAiMsg');
    var dots = document.getElementById('askDots');
    var typed = document.getElementById('askTyped');
    var caret = document.getElementById('askCaret');
    var btnPause = document.getElementById('askPause');
    var btnPrev = document.getElementById('askPrev');
    var btnNext = document.getElementById('askNext');
    var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var EX = <?php $a=[];for($i=1;$i<=6;$i++){$a[]=['q'=>t('marketing.askdemo.q'.$i),'a'=>t('marketing.askdemo.a'.$i)];}echo json_encode($a,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE); ?>;
    var labels = { pause: <?php echo json_encode(t('marketing.askdemo.pause')); ?>, play: <?php echo json_encode(t('marketing.askdemo.play')); ?> };
    var N = EX.length, cur = 0, timer = null, paused = false, visible = false, started = false;

    function setT(id, fn, ms) { timer = setTimeout(fn, ms); }
    function clearT() { clearTimeout(timer); timer = null; }
    function renderStatic(i) {
      clearT();
      userMsg.hidden = false; userMsg.textContent = EX[i].q;
      dots.hidden = true;
      aiMsg.hidden = false; aiMsg.textContent = EX[i].a;
      typed.textContent = '';
    }
    function play(i) {
      clearT();
      if (reduced) { renderStatic(i); return; }
      var q = EX[i].q, a = EX[i].a;
      userMsg.hidden = true; aiMsg.hidden = true; dots.hidden = true;
      userMsg.textContent = ''; aiMsg.textContent = '';
      typed.textContent = ''; caret.style.display = '';
      var p = 0;
      (function type() {
        if (p <= q.length) { typed.textContent = q.slice(0, p++); timer = setTimeout(type, 34); }
        else setT('t1', function () {
          userMsg.hidden = false; userMsg.textContent = q; typed.textContent = '';
          dots.hidden = false;
          setT('t2', function () {
            dots.hidden = true; aiMsg.hidden = false; aiMsg.textContent = a;
            setT('hold', function () { if (!paused && visible) next(); }, 5000 + Math.min(a.length * 28, 3000));
          }, 1000);
        }, 350);
      })();
    }
    function go(i) { cur = ((i % N) + N) % N; play(cur); }
    function next() { go(cur + 1); }
    function sync() {
      btnPause.textContent = paused ? labels.play : labels.pause;
      btnPause.setAttribute('aria-pressed', paused ? 'true' : 'false');
      root.classList.toggle('ask-paused', paused || !visible || document.hidden);
    }
    btnPause.addEventListener('click', function () {
      paused = !paused;
      if (paused) clearT(); else play(cur);
      sync();
    });
    btnPrev.addEventListener('click', function () { paused = true; sync(); go(cur - 1); });
    btnNext.addEventListener('click', function () { paused = true; sync(); next(); });
    if ('IntersectionObserver' in window) {
      new IntersectionObserver(function (e) {
        visible = e[0].isIntersecting;
        if (visible && !started) { started = true; play(cur); }
        else if (visible && !paused && !timer) { play(cur); }
        else if (!visible) clearT();
        sync();
      }, { threshold: 0.3 }).observe(root);
    } else { visible = true; started = true; play(cur); }
    document.addEventListener('visibilitychange', function () {
      if (document.hidden) clearT();
      else if (visible && !paused && started) play(cur);
      sync();
    });
    if (reduced) { renderStatic(0); }
    sync();
  })();
  </script>
  <script>
  (function () {
    if (typeof window.gtag !== 'function') return;
    function track(name, params) {
      window.gtag('event', name, params || {});
    }
    document.querySelectorAll('a[href*="signup=1"]').forEach(function (link) {
      link.addEventListener('click', function () {
        var location = 'other';
        if (link.closest('.hero')) location = 'hero';
        else if (link.closest('#pricing')) location = 'pricing';
        else if (link.closest('.final-cta')) location = 'final_cta';
        else if (link.closest('.video-section')) location = 'overview_video';
        else if (link.closest('.site-header')) location = 'navigation';
        track('trial_cta_click', { cta_location: location });
      });
    });
    document.querySelectorAll('a[href*="calendar.app.google"]').forEach(function (link) {
      link.addEventListener('click', function () {
        track('walkthrough_cta_click', { cta_location: link.closest('.final-cta') ? 'final_cta' : 'other' });
      });
    });
    var poster = document.getElementById('videoPoster');
    if (poster) {
      poster.addEventListener('click', function () {
        track('overview_video_play');
      }, { once: true });
    }
  })();
  </script>
  <script>
  // Overview video: the YouTube iframe (privacy-enhanced host) is only
  // inserted after the visitor activates the poster - nothing loads upfront.
  (function () {
    var poster = document.getElementById('videoPoster');
    var frame = document.getElementById('videoFrame');
    if (!poster || !frame) return;
    var thumb = document.getElementById('videoPosterImg');
    if (thumb) {
      thumb.addEventListener('error', function () {
        if (thumb.dataset.fb === '1') { thumb.src = 'https://i.ytimg.com/vi/i_o2POqMX3U/hqdefault.jpg'; thumb.dataset.fb = '2'; }
        else if (thumb.dataset.fb === '2') { thumb.onerror = null; }
        else { thumb.dataset.fb = '1'; thumb.src = 'https://i.ytimg.com/vi/i_o2POqMX3U/sddefault.jpg'; }
      });
    }
    poster.addEventListener('click', function () {
      var iframe = document.createElement('iframe');
      iframe.src = 'https://www.youtube-nocookie.com/embed/i_o2POqMX3U?autoplay=1&rel=0';
      iframe.title = <?php echo json_encode(t('marketing.video.iframe_title')); ?>;
      iframe.allow = 'accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share';
      iframe.allowFullscreen = true;
      iframe.referrerPolicy = 'strict-origin-when-cross-origin';
      frame.textContent = '';
      frame.appendChild(iframe);
    });
  })();
  </script>
</body>
</html>
