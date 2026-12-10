<?php
/**
 * Landing-page testimonials section.
 *
 * Included by index.php only when LANDING_SHOW_TESTIMONIALS and
 * CUSTOMER_FEEDBACK are enabled. Renders ONLY published testimonials with
 * active marketing consent; attribution labels are the customer-approved
 * snapshots (never recomputed with more identifying detail). Withdrawn,
 * unpublished or flagged testimonials drop out on the next request — this
 * is a live DB query with no result cache. Renders nothing when empty.
 *
 * @var PDO    $pdo
 * @var array  $appConfig
 * @var string $activeLocale (from api/i18n.php)
 */

$dtTestimonials = dtSurveyPublishedTestimonials($pdo, $activeLocale ?? 'en-US');
if ($dtTestimonials): ?>
  <style>
  .section.testimonials{padding:64px 0}
  .testimonial-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:20px;margin-top:28px}
  .testimonial{margin:0;background:#f8fafc;border:1px solid #e5e7eb;border-radius:10px;padding:22px}
  .testimonial blockquote{margin:0 0 12px;color:#1f2937;font-size:15px;line-height:1.55}
  .testimonial figcaption{color:#6b7280;font-size:13px}
  </style>
  <section class="section testimonials">
    <div class="container">
      <h2 data-reveal><?php echo t('marketing.testimonials.heading'); ?></h2>
      <div class="testimonial-grid">
        <?php foreach ($dtTestimonials as $dtTm): ?>
        <figure class="testimonial" data-reveal>
          <blockquote><?php echo nl2br(htmlspecialchars($dtTm['text'])); ?></blockquote>
          <figcaption>— <?php echo htmlspecialchars($dtTm['attribution']); ?></figcaption>
        </figure>
        <?php endforeach; ?>
      </div>
    </div>
  </section>
<?php endif; ?>
