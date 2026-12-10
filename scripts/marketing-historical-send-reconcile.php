<?php
/**
 * Reconcile the marketing_sends ledger against Gmail Sent mail for the
 * recipients of one campaign.
 *
 * Initial outreach waves sent before the send ledger existed (or outside
 * the campaign system) are verified in the sender's Gmail account but have
 * no marketing_sends row, so the cadence undercounts their verified
 * touches. This script lists every `in:sent` Gmail message to each
 * campaign recipient, keeps the ones whose gmail_message_id is NOT already
 * recorded anywhere in marketing_sends, and inserts a 'sent' ledger row
 * carrying the verified Gmail message id, thread id and internalDate.
 *
 * Safeguards:
 *  - Evidence-based only: a row is inserted only for a real Gmail message
 *    whose To/Cc/Delivered-To header contains the recipient address.
 *    Nothing is fabricated; contacts without Gmail evidence keep their
 *    inferred history flag.
 *  - No duplicates: known gmail_message_ids are skipped up front and each
 *    insert is re-checked against UNIQUE(campaign_ref,email_normalized)
 *    inside the write.
 *  - Read-only otherwise: campaign rows, recipient rows, contacts,
 *    suppressions and existing send rows are never modified. No email is
 *    sent.
 *  - Dry-run by default; pass --apply to write. Idempotent and safe to
 *    rerun.
 *  - Requires GOOGLE_CLIENT_ID, GOOGLE_CLIENT_SECRET, GMAIL_REFRESH_TOKEN.
 *
 * Usage:
 *   php scripts/marketing-historical-send-reconcile.php --campaign-id=<uuid> [--apply]
 */
if (PHP_SAPI !== 'cli') exit("cli only\n");
require_once __DIR__ . '/../api/appConfig.php';
require_once __DIR__ . '/../api/marketing/MarketingMailer.php';
global $pdo;

$apply = in_array('--apply', $argv, true);
$campaignId = null;
foreach ($argv as $a) {
    if (str_starts_with($a, '--campaign-id=')) $campaignId = substr($a, strlen('--campaign-id='));
}
if (!$campaignId) exit("usage: --campaign-id=<uuid> [--apply]\n");

$st = $pdo->prepare('SELECT prospect_email FROM marketing_campaign_recipients WHERE campaign_id=?');
$st->execute([$campaignId]);
$emails = $st->fetchAll(PDO::FETCH_COLUMN);
if (!$emails) exit("no recipients for campaign $campaignId\n");

// Every gmail_message_id already in the ledger, for dedup.
$known = array_fill_keys(
    $pdo->query("SELECT gmail_message_id FROM marketing_sends WHERE gmail_message_id IS NOT NULL AND gmail_message_id<>''")
        ->fetchAll(PDO::FETCH_COLUMN),
    true
);

$mailer = new MarketingMailer($pdo, 'https://localhost');

$plan = []; // email => list of messages to insert
$errors = [];
foreach ($emails as $i => $email) {
    $norm = strtolower(trim($email));
    $list = $mailer->gmailGet('/messages', ['q' => 'in:sent to:' . $email, 'maxResults' => 50]);
    if (($list['status'] ?? 0) !== 200) { $errors[] = [$email, 'list failed']; continue; }
    foreach (($list['data']['messages'] ?? []) as $m) {
        $mid = $m['id'] ?? '';
        if ($mid === '' || isset($known[$mid])) continue;
        $msg = $mailer->gmailGet('/messages/' . rawurlencode($mid), [
            'format' => 'metadata',
            'metadataHeaders' => ['Subject', 'To', 'Cc', 'Delivered-To'],
        ]);
        if (($msg['status'] ?? 0) !== 200) { $errors[] = [$email, "fetch $mid failed"]; continue; }
        $d = $msg['data'];
        $headers = [];
        foreach (($d['payload']['headers'] ?? []) as $h) {
            $headers[strtolower($h['name'])][] = strtolower($h['value']);
        }
        // Confirm the recipient is actually an addressee of this message.
        $hit = false;
        foreach (['to', 'cc', 'delivered-to'] as $h) {
            foreach ($headers[$h] ?? [] as $v) {
                if (str_contains($v, $norm)) { $hit = true; break 2; }
            }
        }
        if (!$hit) continue;
        $ts = (int)floor(((int)($d['internalDate'] ?? 0)) / 1000);
        if ($ts <= 0) { $errors[] = [$email, "no internalDate on $mid"]; continue; }
        $subject = (string)(($d['payload']['headers'] ?? [])[0]['value'] ?? '');
        foreach (($d['payload']['headers'] ?? []) as $h) {
            if (strcasecmp($h['name'], 'Subject') === 0) { $subject = $h['value']; break; }
        }
        $kind = str_starts_with(ltrim($subject), 'Re:') ? 'Follow-up Outreach' : 'Initial Outreach';
        $plan[$norm][] = [
            'campaign_ref' => $kind . ' - ' . gmdate('Y-m-d', $ts),
            'gmail_message_id' => $mid,
            'gmail_thread_id' => $d['threadId'] ?? null,
            'sent_at' => gmdate('Y-m-d H:i:s', $ts),
            'subject' => $subject,
        ];
    }
    if (($i + 1) % 50 === 0) echo "scanned " . ($i + 1) . "/" . count($emails) . "\n";
}

$total = 0;
$byRef = [];
foreach ($plan as $e => $ms) foreach ($ms as $m) { $total++; $byRef[$m['campaign_ref']] = ($byRef[$m['campaign_ref']] ?? 0) + 1; }

echo 'mode: ' . ($apply ? 'APPLY' : 'dry-run') . "\n";
echo 'recipients scanned: ' . count($emails) . "\n";
echo 'gmail-verified sends missing from ledger: ' . $total . ' across ' . count($plan) . " recipient(s)\n";
foreach ($byRef as $ref => $n) echo "  $ref: $n\n";
if ($errors) {
    echo 'errors: ' . count($errors) . "\n";
    foreach (array_slice($errors, 0, 10) as [$e, $w]) {
        $at = strrpos($e, '@');
        echo '  ' . ($at === false ? '***' : substr($e, 0, 2) . '***' . substr($e, $at)) . " $w\n";
    }
}

if ($apply && $total) {
    $ins = $pdo->prepare(
        "INSERT INTO marketing_sends
            (campaign_ref,email_normalized,status,gmail_message_id,sent_at,created_at,idempotency_key,gmail_thread_id)
         SELECT ?,?,?,?,?,?,SHA2(CONCAT(?, CHAR(10), ?),256),?
         WHERE NOT EXISTS (SELECT 1 FROM marketing_sends WHERE campaign_ref=? AND email_normalized=?)"
    );
    $n = 0;
    foreach ($plan as $email => $ms) {
        foreach ($ms as $m) {
            $ins->execute([
                $m['campaign_ref'], $email, 'sent', $m['gmail_message_id'], $m['sent_at'], $m['sent_at'],
                $m['campaign_ref'], $email, $m['gmail_thread_id'],
                $m['campaign_ref'], $email,
            ]);
            $n += $ins->rowCount();
        }
    }
    echo "inserted: $n send row(s)\n";
}
echo "done\n";
