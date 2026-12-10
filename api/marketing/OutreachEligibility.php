<?php
/**
 * Outreach eligibility rules for the Prospects sheet. Pure: operates on a
 * sheet snapshot plus facts supplied by the caller (suppression store,
 * send ledger), so the same rules serve the prospect list, campaign
 * creation, and the re-check immediately before each send.
 *
 * Exclusions that apply to EVERY campaign kind (never overridable):
 *   invalid_email, suppressed, org_suppressed, do_not_contact,
 *   unsubscribed, bounced, invalid_address
 *
 * Initial outreach additionally refuses:
 *   already_contacted - this prospect has prior outreach (sheet status
 *                       Sent/Contacted/Replied, or a confirmed ledger send)
 *   duplicate_org     - another row belonging to the same organization has
 *                       already been contacted. "Same organization" means a
 *                       real identifier: the CRM org record id, the verified
 *                       practice website domain, a non-shared (corporate)
 *                       email domain, or the recorded parent organization.
 *                       Shared mailbox providers (gmail.com, outlook.com,
 *                       yahoo.com, ... - SuppressionService::SHARED_DOMAINS)
 *                       never identify an organization and are ignored here.
 *                       Organization NAME alone is deliberately not a match
 *                       signal: distinct practices share names (the importer
 *                       treats same-name + different domain as two orgs).
 *
 * Follow-up additionally refuses:
 *   no_prior_outreach - no valid prior outreach record. A valid record is
 *                       a confirmed send in the ledger, or a sheet status
 *                       of Sent/Contacted backed by a contact date or a
 *                       recorded Gmail message id.
 *   replied           - the prospect answered; that conversation belongs
 *                       to a person, not a campaign.
 *   outreach_exhausted- the cadence completed (3+ successful emails without
 *                       a response); stays out until an admin reactivates.
 *   recently_contacted- the last touch (any evidence) is still inside the
 *                       FollowupCadence cooldown window, or the recommended
 *                       follow-up date has not arrived yet: too early for
 *                       another wave.
 *
 * Follow-ups are NOT blocked by already_contacted or duplicate_org: being
 * previously contacted is the precondition, not a disqualifier.
 */
require_once __DIR__ . '/SuppressionService.php';
require_once __DIR__ . '/FollowupCadence.php';

final class OutreachEligibility
{
    public const KIND_INITIAL = 'initial';
    public const KIND_FOLLOWUP = 'followup';

    /** Flags that exclude a recipient regardless of campaign kind. */
    public const HARD_FLAGS = [
        'invalid_email', 'suppressed', 'org_suppressed', 'do_not_contact',
        'unsubscribed', 'bounced', 'invalid_address', 'not_in_sheet', 'temp_hold',
    ];

    private const CONTACTED = ['sent', 'contacted'];
    private const REPLIED = ['replied'];
    private const STATUS_FLAGS = [
        'do not contact' => 'do_not_contact',
        'do-not-contact' => 'do_not_contact',
        'dnc'            => 'do_not_contact',
        'unsubscribed'   => 'unsubscribed',
        'opted out'      => 'unsubscribed',
        'bounced'        => 'bounced',
        'bounce'         => 'bounced',
        'invalid'        => 'invalid_address',
        'invalid email'  => 'invalid_address',
    ];
    private const REPLIED_RESPONSES = ['replied', 'interested', 'not interested', 'meeting booked', 'declined'];
    private const FALSY = ['', 'no', 'n', 'false', '0'];

    private const COLS = [
        'email'         => ['Public Email', 'Email', 'Contact Email'],
        'status'        => ['Outreach Status', 'Status'],
        'dnc'           => ['Do Not Contact', 'DNC'],
        'parent'        => ['Parent Organization', 'Parent Org'],
        'first_contact' => ['First Contact Date', 'First Contact'],
        'last_contact'  => ['Last Contact Date', 'Last Contact'],
        'notes'         => ['Outreach Notes', 'Notes'],
        'response'      => ['Response Status', 'Response', 'Reply Status'],
        'website'       => ['Website', 'URL', 'Web'],
    ];

    /** Emails listed in one sheet cell (cells may hold several). */
    public static function cellEmails(string $cell): array
    {
        return preg_split('/[\s,;]+/', strtolower(trim($cell)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** Gmail message ids recorded in an Outreach Notes cell ("Gmail <id>"). */
    public static function gmailIdsFromNotes(string $notes): array
    {
        preg_match_all('/\bGmail\s+([A-Za-z0-9_-]{10,})\b/', $notes, $m);
        return array_values(array_unique($m[1] ?? []));
    }

    /**
     * Build a lookup index over a sheet snapshot.
     * @param array $header header row
     * @param array $rows   data rows (row 0 = sheet row 2)
     */
    public static function index(array $header, array $rows): array
    {
        $lower = array_map(static fn($h) => strtolower(trim((string)$h)), $header);
        $col = [];
        foreach (self::COLS as $key => $names) {
            $col[$key] = null;
            foreach ($names as $n) {
                $i = array_search(strtolower($n), $lower, true);
                if ($i !== false) { $col[$key] = $i; break; }
            }
        }
        $cell = static function (array $row, ?int $c): string {
            return $c === null ? '' : trim((string)($row[$c] ?? ''));
        };

        $byEmail = [];            // email => list of row summaries
        $contactedDomains = [];   // non-shared email domain => [email => true]
        $contactedParents = [];   // parent => [email => true]
        $contactedWebsites = [];  // verified website domain => [email => true]
        $contactedOrgIds = [];    // CRM org id => [email => true]
        foreach ($rows as $i => $row) {
            $status = strtolower($cell($row, $col['status']));
            $summary = [
                'row'           => $i + 2,
                'status'        => $status,
                'dnc'           => strtolower($cell($row, $col['dnc'])),
                'parent'        => strtolower($cell($row, $col['parent'])),
                'first_contact' => $cell($row, $col['first_contact']),
                'last_contact'  => $cell($row, $col['last_contact']),
                'notes'         => $cell($row, $col['notes']),
                'response'      => strtolower($cell($row, $col['response'])),
                'website'       => $cell($row, $col['website']),
            ];
            $emails = self::cellEmails($cell($row, $col['email']));
            $contacted = in_array($status, self::CONTACTED, true) || in_array($status, self::REPLIED, true);
            $site = SuppressionService::cleanDomain($summary['website']);
            foreach ($emails as $e) {
                $byEmail[$e][] = $summary;
                if ($contacted) {
                    $at = strrpos($e, '@');
                    // Shared mailbox providers never identify an organization.
                    if ($at !== false && !SuppressionService::isSharedDomain(substr($e, $at + 1))) {
                        $contactedDomains[substr($e, $at + 1)][$e] = true;
                    }
                    if ($summary['parent'] !== '') { $contactedParents[$summary['parent']][$e] = true; }
                    if ($site !== '' && !SuppressionService::isSharedDomain($site)) { $contactedWebsites[$site][$e] = true; }
                }
            }
        }
        return ['byEmail' => $byEmail, 'contactedDomains' => $contactedDomains,
                'contactedParents' => $contactedParents, 'contactedWebsites' => $contactedWebsites,
                'contactedOrgIds' => $contactedOrgIds];
    }

    /**
     * Evaluate one recipient for one campaign kind.
     *
     * @param array  $index from index()
     * @param string $kind  initial | followup
     * @param array  $ctx   suppressed?: bool, org_suppressed?: bool,
     *                      ledger_sent?: bool (a confirmed prior send exists),
     *                      require_in_sheet?: bool
     * @return array{ok: bool, flags: string[], hard: bool, in_sheet: bool, row: ?int, prior_outreach: bool}
     */
    public static function evaluate(array $index, string $email, string $kind, array $ctx = []): array
    {
        $email = strtolower(trim($email));
        $kind = $kind === self::KIND_FOLLOWUP ? self::KIND_FOLLOWUP : self::KIND_INITIAL;
        $flags = [];

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'flags' => ['invalid_email'], 'hard' => true,
                'in_sheet' => false, 'row' => null, 'prior_outreach' => false];
        }
        if (!empty($ctx['suppressed'])) { $flags[] = 'suppressed'; }
        if (!empty($ctx['org_suppressed'])) { $flags[] = 'org_suppressed'; }
        if (!empty($ctx['held'])) { $flags[] = 'temp_hold'; }

        $rows = $index['byEmail'][$email] ?? [];
        $inSheet = !empty($rows);
        if (!$inSheet && !empty($ctx['require_in_sheet'])) { $flags[] = 'not_in_sheet'; }

        $contacted = false; $replied = false; $evidence = false; $parents = [];
        $websites = []; $orgIds = [];
        foreach ($rows as $r) {
            if (!in_array($r['dnc'], self::FALSY, true)) { $flags[] = 'do_not_contact'; }
            if (isset(self::STATUS_FLAGS[$r['status']])) {
                $flags[] = self::STATUS_FLAGS[$r['status']];
            } elseif (strpos($r['status'], 'do not contact') !== false) {
                $flags[] = 'do_not_contact';
            }
            if (in_array($r['status'], self::CONTACTED, true)) {
                $contacted = true;
                if ($r['first_contact'] !== '' || $r['last_contact'] !== '' || self::gmailIdsFromNotes($r['notes'])) {
                    $evidence = true;
                }
            }
            if (in_array($r['status'], self::REPLIED, true) || in_array($r['response'], self::REPLIED_RESPONSES, true)) {
                $replied = true;
            }
            if ($r['parent'] !== '') { $parents[$r['parent']] = true; }
            $site = SuppressionService::cleanDomain((string)($r['website'] ?? ''));
            if ($site !== '' && !SuppressionService::isSharedDomain($site)) { $websites[$site] = true; }
            if (isset($r['org_id']) && (int)$r['org_id'] > 0) { $orgIds[(int)$r['org_id']] = true; }
        }
        $ledgerSent = !empty($ctx['ledger_sent']);
        $priorOutreach = $ledgerSent || ($contacted && $evidence);

        if ($kind === self::KIND_INITIAL) {
            if ($contacted || $replied || $ledgerSent) {
                $flags[] = 'already_contacted';
            } else {
                $at = strrpos($email, '@');
                $domain = $at === false ? '' : substr($email, $at + 1);
                $others = [];
                // Email domain only identifies an org when it is not a
                // shared mailbox provider (gmail.com belongs to nobody).
                if ($domain !== '' && !SuppressionService::isSharedDomain($domain)) {
                    $others += ($index['contactedDomains'][$domain] ?? []);
                }
                foreach (array_keys($parents) as $p) { $others += ($index['contactedParents'][$p] ?? []); }
                foreach (array_keys($websites) as $w) { $others += (($index['contactedWebsites'] ?? [])[$w] ?? []); }
                foreach (array_keys($orgIds) as $o) { $others += (($index['contactedOrgIds'] ?? [])[$o] ?? []); }
                unset($others[$email]);
                if ($others) { $flags[] = 'duplicate_org'; }
            }
            // A practice that registered for DentaTrak is never an
            // introductory-outreach prospect, regardless of contact history.
            // Follow-ups are unaffected (customer communications stay valid).
            if (!empty($ctx['registered'])) { $flags[] = 'already_registered'; }
        } else {
            if ($replied) { $flags[] = 'replied'; }
            if (!$priorOutreach) { $flags[] = 'no_prior_outreach'; }
            // Cadence guards: an exhausted cadence stays out of campaigns
            // until an administrator reactivates it, and a touch still
            // inside its cooldown window - or whose recommended date has
            // not arrived - must not be swept into another wave.
            if (!empty($ctx['outreach_exhausted'])) { $flags[] = 'outreach_exhausted'; }
            $now = (int)($ctx['now'] ?? time());
            $lastOut = isset($ctx['last_outreach_ts']) ? (int)$ctx['last_outreach_ts'] : null;
            $nextFu = isset($ctx['next_followup_ts']) ? (int)$ctx['next_followup_ts'] : null;
            if (($lastOut !== null && $lastOut > $now - FollowupCadence::CONTACT_COOLDOWN_DAYS * 86400)
                || ($nextFu !== null && $nextFu > $now)) {
                $flags[] = 'recently_contacted';
            }
        }

        $flags = array_values(array_unique($flags));
        return [
            'ok' => empty($flags),
            'flags' => $flags,
            'hard' => (bool)array_intersect($flags, self::HARD_FLAGS),
            'in_sheet' => $inSheet,
            'row' => $rows[0]['row'] ?? null,
            'prior_outreach' => $priorOutreach,
        ];
    }
}
