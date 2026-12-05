<?php
/**
 * Survey email templates — invite, reminder, testimonial approval request.
 * All sends funnel through sendAppEmail() (Resend; honors EMAIL_OUTBOUND_DISABLED
 * and the DENTATRAK_TEST_RECORD_EMAILS local capture).
 *
 * Build/send separation: dtSurveyEmailBuild() renders a fully localized
 * subject/html/text without sending — used by the senders and by admin
 * previews (which must never send or create invitations).
 */

require_once __DIR__ . '/email-sender.php';
require_once __DIR__ . '/survey-store.php';

function dtSurveyEmailWrap(string $firstName, string $bodyHtml, string $ctaUrl, string $ctaLabel, string $optOutUrl, string $locale = 'en-US'): array
{
    $cta = htmlspecialchars($ctaUrl, ENT_QUOTES, 'UTF-8');
    $html = '<div style="font-family:Arial,sans-serif;max-width:560px;margin:0 auto;color:#1f2937">'
        . '<p>' . htmlspecialchars(dtSurveyT($locale, 'survey.email.greeting', ['name' => $firstName ?: dtSurveyT($locale, 'survey.email.greeting_fallback')]), ENT_QUOTES, 'UTF-8') . '</p>'
        . $bodyHtml
        . '<p style="margin:24px 0"><a href="' . $cta . '" style="background:#0d7a8c;color:#fff;padding:12px 24px;border-radius:6px;text-decoration:none;display:inline-block">'
        . htmlspecialchars($ctaLabel, ENT_QUOTES, 'UTF-8') . '</a></p>'
        . '<p>' . htmlspecialchars(dtSurveyT($locale, 'survey.email.closing'), ENT_QUOTES, 'UTF-8') . '</p>'
        . '<p>' . htmlspecialchars(dtSurveyT($locale, 'survey.email.signoff'), ENT_QUOTES, 'UTF-8') . '<br>' . htmlspecialchars(dtSurveyT($locale, 'survey.email.team'), ENT_QUOTES, 'UTF-8') . '</p>'
        . '<hr style="border:none;border-top:1px solid #e5e7eb;margin:24px 0">'
        . '<p style="font-size:12px;color:#6b7280">' . htmlspecialchars(dtSurveyT($locale, 'survey.email.footer')) . ' '
        . '<a href="' . htmlspecialchars($optOutUrl, ENT_QUOTES, 'UTF-8') . '" style="color:#6b7280">' . htmlspecialchars(dtSurveyT($locale, 'survey.email.optout_link'), ENT_QUOTES, 'UTF-8') . '</a></p>'
        . '</div>';
    $text = strip_tags(str_replace(['</p>', '<br>', '<hr'], "\n", $html));
    return ['html' => $html, 'text' => $text];
}

/** Render an email without sending. type: invite|reminder|testimonial. */
function dtSurveyEmailBuild(string $type, string $locale, array $ctx): array
{
    $p = function (string $key) use ($locale) {
        return '<p>' . nl2br(htmlspecialchars(dtSurveyT($locale, $key), ENT_QUOTES, 'UTF-8')) . '</p>';
    };
    switch ($type) {
        case 'invite':
            $body = $p('survey.email.invite_body1') . $p('survey.email.invite_body2') . $p('survey.email.invite_body3');
            $m = dtSurveyEmailWrap($ctx['first_name'] ?? '', $body, $ctx['url'] ?? '#', dtSurveyT($locale, 'survey.email.cta'), $ctx['optout_url'] ?? '#', $locale);
            return ['subject' => dtSurveyT($locale, 'survey.email.invite_subject'), 'html' => $m['html'], 'text' => $m['text']];
        case 'reminder':
            $body = $p('survey.email.reminder_body');
            $m = dtSurveyEmailWrap($ctx['first_name'] ?? '', $body, $ctx['url'] ?? '#', dtSurveyT($locale, 'survey.email.cta'), $ctx['optout_url'] ?? '#', $locale);
            return ['subject' => dtSurveyT($locale, 'survey.email.reminder_subject'), 'html' => $m['html'], 'text' => $m['text']];
        case 'testimonial':
            $proposed = (string)($ctx['proposed_text'] ?? '');
            $attr = (string)($ctx['attribution_label'] ?? '');
            $body = $p('survey.email.testimonial_body')
                . '<blockquote style="border-left:3px solid #0d7a8c;padding-left:12px;color:#374151">'
                . nl2br(htmlspecialchars($proposed, ENT_QUOTES, 'UTF-8')) . '</blockquote>'
                . '<p>' . htmlspecialchars(dtSurveyT($locale, 'survey.email.attribution_label'), ENT_QUOTES, 'UTF-8')
                . ' <strong>' . htmlspecialchars($attr, ENT_QUOTES, 'UTF-8') . '</strong></p>'
                . $p('survey.email.testimonial_review');
            $m = dtSurveyEmailWrap($ctx['first_name'] ?? '', $body, $ctx['url'] ?? '#', dtSurveyT($locale, 'survey.email.approve_cta'), ($ctx['url'] ?? '#') . '&decline=1', $locale);
            return ['subject' => dtSurveyT($locale, 'survey.email.testimonial_subject'), 'html' => $m['html'], 'text' => $m['text']];
    }
    return ['subject' => '', 'html' => '', 'text' => ''];
}

function dtSurveySendInvite(array $appConfig, string $email, string $firstName, string $url, string $optOutUrl, string $locale = 'en-US'): array
{
    $m = dtSurveyEmailBuild('invite', $locale, ['first_name' => $firstName, 'url' => $url, 'optout_url' => $optOutUrl]);
    return sendAppEmail($email, $m['subject'], $m['html'], $m['text']);
}

function dtSurveySendReminder(array $appConfig, string $email, string $firstName, string $url, string $optOutUrl, string $locale = 'en-US'): array
{
    $m = dtSurveyEmailBuild('reminder', $locale, ['first_name' => $firstName, 'url' => $url, 'optout_url' => $optOutUrl]);
    return sendAppEmail($email, $m['subject'], $m['html'], $m['text']);
}

function dtSurveySendTestimonialApproval(array $appConfig, string $email, string $firstName, string $url, string $proposed, string $attribution, string $locale = 'en-US'): array
{
    $m = dtSurveyEmailBuild('testimonial', $locale, [
        'first_name' => $firstName, 'url' => $url,
        'proposed_text' => $proposed, 'attribution_label' => $attribution,
    ]);
    return sendAppEmail($email, $m['subject'], $m['html'], $m['text']);
}
