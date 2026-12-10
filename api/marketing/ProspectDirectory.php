<?php
/**
 * Prospect directory over the DentaTrak Prospects Google Sheet.
 *
 * The sheet is the source of truth for prospects; this class only reads
 * (and, via McpSheetSync::updateRow, writes back status fields after a
 * confirmed send). It never invents columns: every accessor resolves
 * headers by name with documented fallbacks and tolerates missing ones.
 *
 * Flags computed per prospect:
 *  - missing_contact : no usable email address
 *  - do_not_contact   : sheet Do Not Contact / DNC cell is set, or the
 *                       email/org is in the authoritative suppression store
 *  - duplicate_org    : another row belonging to the same organization AND
 *                       already has outreach status Sent/Contacted/Replied.
 *                       Organization identity = CRM org id, verified website
 *                       domain, non-shared email domain, or recorded parent
 *                       org. Shared mailbox providers (gmail.com, etc.) never
 *                       identify an organization.
 *  - overdue_followup : follow-up date is in the past and the record is not
 *                       Replied / Do Not Contact / bounced
 *
 * Each prospect also carries `eligibility` => ['initial' => ..., 'followup'
 * => ...] from OutreachEligibility, so campaign creation can apply the rule
 * for its own kind. `eligible` remains the kind-independent answer: the
 * prospect has a usable address and no permanent exclusion.
 */
require_once __DIR__ . '/McpSheetSync.php';
require_once __DIR__ . '/SuppressionService.php';
require_once __DIR__ . '/OutreachEligibility.php';
require_once __DIR__ . '/FollowupCadence.php';
require_once __DIR__ . '/SheetSyncException.php';

final class ProspectDirectory
{
    private McpSheetSync $sheet;
    private ?SuppressionService $suppression;
    private array $problems = [];
    private PDO $pdo;
    private ?array $ledgerSent = null;
    private ?array $ledgerDetail = null;

    public function __construct(PDO $pdo, ?McpSheetSync $sheet = null, ?SuppressionService $suppression = null)
    {
        $this->pdo = $pdo;
        $this->sheet = $sheet ?? new McpSheetSync();
        $this->suppression = $suppression ?? new SuppressionService($pdo);
    }

    /** Header-name candidates, first match wins (case-insensitive). */
    public static function cols(): array { return self::COLS; }

    private const COLS = [
        'email'          => ['Public Email', 'Email', 'Contact Email'],
        'org'            => ['Practice Name', 'Organization', 'Org', 'Company'],
        'parent_org'     => ['Parent Organization', 'Parent Org', 'DSO', 'Group'],
        'contact_name'   => ['Contact Name', 'Name', 'Full Name'],
        'contact_first'  => ['First Name'],
        'contact_last'   => ['Last Name'],
        'title'          => ['Title', 'Contact Title', 'Contact Role', 'Role', 'Position'],
        'practice_type'  => ['Practice Type', 'Org Type', 'Type', 'Segment'],
        'fit'            => ['Fit', 'Fit Score', 'Lead Score'],
        'priority'       => ['Priority'],
        'status'         => ['Outreach Status', 'Status'],
        'last_contact'   => ['Last Contact Date', 'Last Contact'],
        'first_contact'  => ['First Contact Date', 'First Contact'],
        'followup_date'  => ['Follow-up Date', 'Follow Up Date', 'Next Follow-up', 'Next Follow Up', 'Followup Date'],
        'response'       => ['Response Status', 'Response', 'Reply Status'],
        'campaign'       => ['Campaign'],
        'notes'          => ['Outreach Notes', 'Notes', 'Research Notes'],
        'method'         => ['Outreach Method'],
        'dnc'            => ['Do Not Contact', 'DNC'],
        'location'       => ['Location', 'City', 'State', 'Address'],
        'country'        => ['Country', 'Country Code', 'Country Code (ISO)'],
        'website'        => ['Website', 'URL', 'Web'],
        'phone'          => ['Phone', 'Phone Number'],
    ];

    /** All prospects, normalized. Each item: row (sheet row num), fields map, flags. */
    public function prospects(): array
    {
        $snap = $this->sheet->sheet();
        $header = $snap['header'];
        $idx = [];
        foreach (self::COLS as $key => $names) {
            $idx[$key] = $this->sheet->colAny($names);
        }
        // A readable sheet without the columns we depend on is a data
        // problem, not "zero prospects" - report it distinctly.
        if ($idx['email'] === null || $idx['status'] === null) {
            throw new SheetSyncException(SheetSyncException::HEADERS, 'required prospect headers missing');
        }
        $out = [];
        foreach ($snap['rows'] as $i => $row) {
            $rec = ['row' => $i + 2, 'fields' => [], 'raw' => $row];
            foreach (self::COLS as $key => $names) {
                $c = $idx[$key];
                $rec['fields'][$key] = $c === null ? '' : trim((string)($row[$c] ?? ''));
            }
            $out[] = $rec;
        }
        return $this->annotate($out);
    }

    /** Emails with a confirmed send in the ledger (prior outreach record). */
    private function ledgerSentEmails(): array
    {
        if ($this->ledgerSent !== null) return $this->ledgerSent;
        $this->ledgerSent = [];
        foreach ($this->ledgerDetail() as $e => $d) $this->ledgerSent[$e] = true;
        return $this->ledgerSent;
    }

    /**
     * Per-email verified send stats from the ledger:
     * email_normalized(lower) => ['count'=>int, 'last'=>?int unix ts].
     */
    public function ledgerDetail(): array
    {
        if ($this->ledgerDetail !== null) return $this->ledgerDetail;
        $this->ledgerDetail = [];
        try {
            $rows = $this->pdo->query("SELECT email_normalized, COUNT(*) c, MAX(sent_at) m
                FROM marketing_sends WHERE status='sent' GROUP BY email_normalized")
                ->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $this->ledgerDetail[strtolower((string)$r['email_normalized'])] = [
                    'count' => (int)$r['c'],
                    'last'  => $r['m'] !== null ? strtotime((string)$r['m'] . ' UTC') : null,
                ];
            }
        } catch (Throwable $e) {
            $this->problems[] = 'send_ledger_unavailable';
        }
        return $this->ledgerDetail;
    }

    /** Add computed flags + display helpers to raw prospect records. */
    private function annotate(array $records): array
    {
        return self::annotateRecords($records, $this->sheet->eligibilityIndex(),
            $this->suppression, $this->ledgerSentEmails(), $this->ledgerDetail());
    }

    /**
     * Shared annotation used by BOTH the sheet directory and the CRM
     * (MySQL) directory so flags, buckets, and eligibility are computed by
     * exactly one implementation.
     *
     * @param array $records    prospect records ['row','fields','raw']
     * @param array $eligIndex  OutreachEligibility::index() output
     * @param array $ledgerSent map email_normalized(lower) => true
     * @param array $ledgerDetail map email_normalized(lower) =>
     *                            ['count'=>int,'last'=>?int] verified send
     *                            stats (FollowupCadence evidence)
     */
    public static function annotateRecords(array $records, array $eligIndex, SuppressionService $suppression, array $ledgerSent, array $ledgerDetail = []): array
    {
        // Index for duplicate-org detection: real org identifiers ->
        // contacted. Shared mailbox providers (gmail.com, yahoo.com, ...) are
        // never organization identifiers and are skipped on BOTH sides.
        $contactedDomains = [];   // non-shared email domain
        $contactedParents = [];   // recorded parent organization
        $contactedWebsites = [];  // verified website domain
        $contactedOrgIds = [];    // CRM org id (present on CRM records only)
        foreach ($records as $r) {
            $f = $r['fields'];
            $st = strtolower($f['status']);
            $contacted = in_array($st, ['sent', 'contacted', 'replied', 'do not contact'], true);
            if (!$contacted) continue;
            $email = strtolower($f['email']);
            if ($email !== '' && ($p = strrpos($email, '@')) !== false) {
                $d = substr($email, $p + 1);
                if (!SuppressionService::isSharedDomain($d)) $contactedDomains[$d] = true;
            }
            $parent = strtolower(trim($f['parent_org']));
            if ($parent !== '') $contactedParents[$parent] = true;
            $site = SuppressionService::cleanDomain((string)($f['website'] ?? ''));
            if ($site !== '' && !SuppressionService::isSharedDomain($site)) $contactedWebsites[$site] = true;
            $oid = (int)($f['org_id'] ?? 0);
            if ($oid > 0) $contactedOrgIds[$oid] = true;
        }

        $index = $eligIndex;
        $ledger = $ledgerSent;
        $now = time();
        foreach ($records as &$r) {
            $f = &$r['fields'];
            $email = strtolower(trim($f['email']));
            $flags = [];

            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $flags[] = 'missing_contact';
            } else {
                // Contact-level: sheet/CRM DNC or the address itself is in
                // the authoritative suppression store.
                $contactDnc = strtolower($f['dnc']) !== '' || stripos($f['status'], 'do not contact') !== false
                    || $suppression->isSuppressed($email);
                // Organization-level: suppressed domain, or the contact
                // belongs to a Do-Not-Contact organization. Independent of
                // the contact's own status.
                $orgDnc = $suppression->isOrgBlocked($email);
                if ($contactDnc || $orgDnc) $flags[] = 'do_not_contact';
                if ($orgDnc) $flags[] = 'org_do_not_contact';
                $r['dnc_scope'] = $contactDnc && $orgDnc ? 'both' : ($orgDnc ? 'organization' : ($contactDnc ? 'contact' : ''));
                // Duplicate org: another contacted row shares a real org
                // identifier with this contact. Shared mailbox providers are
                // ignored - a gmail.com address proves nothing about org
                // membership.
                $dup = false;
                $selfContacted = self::isContactedStatus($f['status']);
                if (!$selfContacted) {
                    if ($email !== '' && ($p = strrpos($email, '@')) !== false) {
                        $d = substr($email, $p + 1);
                        $dup = !SuppressionService::isSharedDomain($d) && isset($contactedDomains[$d]);
                    }
                    $parent = strtolower(trim($f['parent_org']));
                    if (!$dup && $parent !== '' && isset($contactedParents[$parent])) {
                        $dup = true;
                    }
                    if (!$dup) {
                        $site = SuppressionService::cleanDomain((string)($f['website'] ?? ''));
                        if ($site !== '' && !SuppressionService::isSharedDomain($site)
                            && isset($contactedWebsites[$site])) {
                            $dup = true;
                        }
                    }
                    $oid = (int)($f['org_id'] ?? 0);
                    if (!$dup && $oid > 0 && isset($contactedOrgIds[$oid])) {
                        $dup = true;
                    }
                }
                if ($dup) $flags[] = 'duplicate_org';
            }

            // Registered user who has not finished practice setup: its own
            // searchable flag on top of the 'registered' bucket.
            if (!empty($f['registered'])
                && strtolower(trim($f['status'])) === 'registered - setup incomplete') {
                $flags[] = 'setup_incomplete';
            }

            // Follow-up bucketing. A follow-up requires credible evidence of
            // prior outreach (same rule as OutreachEligibility): a confirmed
            // ledger send, or a contacted status backed by a contact date or
            // a recorded Gmail message id. A bare follow-up date on a
            // never-contacted row is NOT an overdue follow-up.
            $fu = self::parseSheetDate($f['followup_date']);
            $contacted = self::isContactedStatus($f['status']);
            $evidence = trim($f['first_contact']) !== '' || trim($f['last_contact']) !== ''
                || OutreachEligibility::gmailIdsFromNotes((string)($f['notes'] ?? '')) !== [];
            $priorOutreach = isset($ledger[$email]) || ($contacted && $evidence);
            $r['followup_ts'] = $fu;
            $r['prior_outreach'] = $priorOutreach;
            $r['bucket'] = self::bucketFor($f, $fu, $priorOutreach);
            // Follow-up cadence summary: verified ledger sends plus imported
            // contact evidence (contacted status + recorded contact dates).
            // Imported-only history is a floor flagged `history_inferred` -
            // counts/dates are never fabricated beyond the evidence.
            $ld = $ledgerDetail[$email] ?? null;
            $resp = strtolower(trim($f['response']));
            $r['outreach'] = FollowupCadence::summarize([
                'verified_sends'   => (int)($ld['count'] ?? 0),
                'last_send_ts'     => $ld['last'] ?? null,
                'cycle_sends'      => $f['cycle_sends'] ?? null,
                'contacted'        => $contacted,
                'first_contact_ts' => self::parseSheetDate($f['first_contact']),
                'last_contact_ts'  => self::parseSheetDate($f['last_contact']),
                'responded'        => $resp !== '' && $resp !== 'none' && $resp !== 'no response',
                'reactivated_ts'   => isset($f['reactivated_ts']) ? (int)$f['reactivated_ts'] : null,
                'now'              => $now,
            ]);
            // Three successful touches without a response exhausts the
            // cadence: the prospect leaves every actionable bucket until an
            // administrator restarts it.
            if ($r['outreach']['exhausted']
                && in_array($r['bucket'], ['due_today', 'overdue', 'upcoming', 'awaiting_response'], true)) {
                $r['bucket'] = 'exhausted';
            }
            $r['flags'] = $flags;
            $r['dnc_scope'] = $r['dnc_scope'] ?? '';
            $r['contact_name'] = $f['contact_name'] !== '' ? $f['contact_name']
                : trim($f['contact_first'] . ' ' . $f['contact_last']);
            // Per-kind eligibility from the shared rules.
            $suppressed = $email !== '' && $suppression->isSuppressed($email);
            $ctx = [
                'suppressed' => $suppressed,
                'org_suppressed' => $email !== '' && $suppression->isOrgBlocked($email),
                'held' => $email !== '' && $suppression->isHeld($email),
                'ledger_sent' => isset($ledger[$email]),
                'registered' => !empty($f['registered']),
                // Cadence context: keeps exhausted prospects out of
                // follow-up campaigns and recently contacted addresses out
                // of ANY new outreach wave.
                'last_outreach_ts'   => $r['outreach']['last_contact_ts'],
                'next_followup_ts'   => $r['outreach']['recommended_ts'],
                'outreach_exhausted' => $r['outreach']['exhausted'],
                'now'                => $now,
            ];
            $r['eligibility'] = [
                'initial' => OutreachEligibility::evaluate($index, $email, OutreachEligibility::KIND_INITIAL, $ctx),
                'followup' => OutreachEligibility::evaluate($index, $email, OutreachEligibility::KIND_FOLLOWUP, $ctx),
            ];
            if ($r['eligibility']['initial']['hard'] && !in_array('missing_contact', $flags, true)
                && !in_array('do_not_contact', $flags, true)) {
                // unsubscribed / bounced / invalid sheet statuses are
                // permanent exclusions too.
                $flags[] = 'do_not_contact';
                $r['flags'] = $flags;
                $r['dnc_scope'] = 'contact';
            }
            $r['eligible'] = !in_array('missing_contact', $flags, true)
                && !in_array('do_not_contact', $flags, true);
        }
        unset($r);
        return $records;
    }

    private static function isContactedStatus(string $status): bool
    {
        return in_array(strtolower(trim($status)), ['sent', 'contacted', 'replied'], true);
    }

    /**
     * Follow-up buckets:
     *  due_today | overdue | upcoming | awaiting_response | not_contacted
     *  | completed | excluded
     *
     * overdue/due_today/upcoming require priorOutreach (credible evidence
     * of earlier contact); otherwise the row is 'not_contacted' (never
     * contacted) or 'awaiting_response' (contacted status but the prior
     * outreach cannot be evidenced).
     */
    private static function bucketFor(array $f, ?int $fuTs, bool $priorOutreach): string
    {
        $status = strtolower(trim($f['status']));
        $dnc = strtolower(trim($f['dnc'])) !== '' || strpos($status, 'do not contact') !== false;
        if ($dnc || in_array($status, ['replied', 'unsubscribed', 'bounced', 'invalid'], true)) {
            return 'excluded';
        }
        // Registered DentaTrak practices are customers-in-onboarding, not
        // open prospects: they get their own lifecycle bucket instead of
        // 'not_contacted'.
        if (in_array($status, ['signed up', 'registered', 'registered - setup incomplete'], true)) {
            return 'registered';
        }
        $response = strtolower(trim($f['response']));
        if ($response !== '' && $response !== 'none' && $response !== 'no response') {
            return in_array($response, ['replied', 'interested', 'meeting booked'], true) ? 'completed' : 'awaiting_response';
        }
        if (!$priorOutreach) {
            return self::isContactedStatus($f['status']) ? 'awaiting_response' : 'not_contacted';
        }
        if ($fuTs === null) {
            return 'awaiting_response';
        }
        $today = strtotime('today');
        if ($fuTs < $today) return 'overdue';
        if ($fuTs === $today) return 'due_today';
        return 'upcoming';
    }

    /**
     * Tolerant date parser for mixed Sheets formats:
     *  - 'M/D/YYYY', 'MM/DD/YYYY', 'YYYY-MM-DD', 'Mon D, YYYY', serial numbers.
     * Returns unix timestamp at midnight UTC or null.
     */
    public static function parseSheetDate(string $raw): ?int
    {
        $raw = trim($raw);
        if ($raw === '') return null;
        // Sheets serial date (days since 1899-12-30)
        if (is_numeric($raw) && (float)$raw > 20000 && (float)$raw < 80000) {
            return (int)round(((float)$raw - 25569) * 86400);
        }
        $ts = strtotime($raw . ' UTC');
        if ($ts === false) $ts = strtotime($raw);
        return $ts === false ? null : $ts;
    }

    public function formatDate(?int $ts): string
    {
        return $ts === null ? '' : gmdate('Y-m-d', $ts);
    }

    /** Find a prospect record by normalized email. */
    public function findByEmail(string $email): ?array
    {
        $target = strtolower(trim($email));
        foreach ($this->prospects() as $r) {
            if (strtolower($r['fields']['email']) === $target) return $r;
        }
        return null;
    }

    /** Sheet errors encountered while loading (for honest UI reporting). */
    public function problems(): array { return $this->problems; }
}
