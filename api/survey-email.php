<?php
/**
 * Survey email templates — invite, reminder, testimonial approval request.
 * All sends funnel through sendAppEmail() (Resend; honors EMAIL_OUTBOUND_DISABLED
 * and the DENTATRAK_TEST_RECORD_EMAILS local capture).
 */

require_once __DIR__ . '/email-sender.php';

function dtSurveyEmailWrap(string $firstName, string $bodyHtml, string $ctaUrl, string $ctaLabel, string $optOutUrl): array
{
    $cta = htmlspecialchars($ctaUrl, ENT_QUOTES, 'UTF-8');
    $html = '<div style="font-family:Arial,sans-serif;max-width:560px;margin:0 auto;color:#1f2937">'
        . '<p>Hi ' . htmlspecialchars($firstName ?: 'there', ENT_QUOTES, 'UTF-8') . ',</p>'
        . $bodyHtml
        . '<p style="margin:24px 0"><a href="' . $cta . '" style="background:#0d7a8c;color:#fff;padding:12px 24px;border-radius:6px;text-decoration:none;display:inline-block">'
        . htmlspecialchars($ctaLabel, ENT_QUOTES, 'UTF-8') . '</a></p>'
        . '<p>Your feedback helps us continue improving DentaTrak and better supporting dental practices like yours.</p>'
        . '<p>Thank you,<br>The DentaTrak Team</p>'
        . '<hr style="border:none;border-top:1px solid #e5e7eb;margin:24px 0">'
        . '<p style="font-size:12px;color:#6b7280">You are receiving this survey because you use DentaTrak. '
        . '<a href="' . htmlspecialchars($optOutUrl, ENT_QUOTES, 'UTF-8') . '" style="color:#6b7280">Opt out of future surveys</a>.</p>'
        . '</div>';
    $text = strip_tags(str_replace(['</p>', '<br>', '<hr'], "\n", $html));
    return ['html' => $html, 'text' => $text];
}

function dtSurveySendInvite(array $appConfig, string $email, string $firstName, string $url, string $optOutUrl): array
{
    $body = '<p>We hope DentaTrak has been helping your practice stay organized and simplify dental case management.</p>'
        . '<p>As part of your experience with DentaTrak, we\'d love to hear what\'s working well and where we could improve.</p>'
        . '<p>We\'ve put together a short survey that takes approximately one minute to complete.</p>';
    $m = dtSurveyEmailWrap($firstName, $body, $url, 'Share Your Feedback', $optOutUrl);
    return sendAppEmail($email, 'How is DentaTrak working for your practice?', $m['html'], $m['text']);
}

function dtSurveySendReminder(array $appConfig, string $email, string $firstName, string $url, string $optOutUrl): array
{
    $body = '<p>We recently invited you to share your experience with DentaTrak. '
        . 'If you haven\'t had a chance, we\'d appreciate a minute of your time.</p>';
    $m = dtSurveyEmailWrap($firstName, $body, $url, 'Share Your Feedback', $optOutUrl);
    return sendAppEmail($email, 'We\'d still love to hear your feedback', $m['html'], $m['text']);
}

function dtSurveySendTestimonialApproval(array $appConfig, string $email, string $firstName, string $url, string $proposed, string $attribution): array
{
    $body = '<p>You kindly allowed us to share your feedback about DentaTrak. '
        . 'Before we publish anything, we\'d like your explicit approval of the wording below.</p>'
        . '<blockquote style="border-left:3px solid #0d7a8c;padding-left:12px;color:#374151">'
        . nl2br(htmlspecialchars($proposed, ENT_QUOTES, 'UTF-8')) . '</blockquote>'
        . '<p>Attribution: <strong>' . htmlspecialchars($attribution, ENT_QUOTES, 'UTF-8') . '</strong></p>'
        . '<p>Please review and approve or decline:</p>';
    $m = dtSurveyEmailWrap($firstName, $body, $url, 'Review and Approve', $url . '&decline=1');
    return sendAppEmail($email, 'Please approve your DentaTrak testimonial', $m['html'], $m['text']);
}
