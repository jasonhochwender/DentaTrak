<?php
/**
 * CRM-backed prospect directory (Phase 2).
 *
 * Reads prospects from marketing_contacts + marketing_orgs instead of the
 * Google Sheet. Record shape and flag/bucket/eligibility semantics are
 * IDENTICAL to ProspectDirectory: annotation is delegated to the shared
 * ProspectDirectory::annotateRecords() so both sources compute the same
 * answers from the same rules.
 *
 * Performance model:
 *  - One slim context query loads the columns annotation needs for every
 *    contact (id, emails, status, dates, notes, org/parent names).
 *  - Page-sized detail queries fetch display fields only for the rows
 *    being returned; search/filter/sort/pagination run in SQL.
 *  - Suppression lookups are served from SuppressionService's batched
 *    in-memory sets (one query each), not per-row queries.
 *  - The Google Sheets API is never touched by this class.
 */
require_once __DIR__ . '/ProspectDirectory.php';
require_once __DIR__ . '/SuppressionService.php';
require_once __DIR__ . '/OutreachEligibility.php';
require_once __DIR__ . '/../countries.php';

final class ProspectCrm
{
    private PDO $pdo;
    private SuppressionService $suppression;
    private ?array $context = null;

    public function __construct(PDO $pdo, ?SuppressionService $suppression = null)
    {
        $this->pdo = $pdo;
        $this->suppression = $suppression ?? new SuppressionService($pdo);
    }

    /** True when the Phase 1/2 CRM tables exist. */
    public function available(): bool
    {
        try {
            $this->pdo->query('SELECT 1 FROM marketing_contacts LIMIT 0');
            $this->pdo->query('SELECT 1 FROM marketing_orgs LIMIT 0');
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    /* ------------------------------------------------------------------ */
    /* Context: slim rows + shared annotation + lookup indexes             */
    /* ------------------------------------------------------------------ */

    private function context(): array
    {
        if ($this->context !== null) return $this->context;

        // practice_id arrives with the registration-link migration; fall
        // back gracefully so the CRM keeps working before it is applied.
        $hasPracticeId = true;
        try {
            $hasPracticeId = (bool)$this->pdo->query(
                "SELECT 1 FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='marketing_orgs'
                    AND COLUMN_NAME='practice_id' LIMIT 1")->fetchColumn();
        } catch (Throwable $e) { $hasPracticeId = false; }
        $practiceCol = $hasPracticeId ? 'o.practice_id' : 'NULL AS practice_id';
        // user_id arrives with the user-registration migration; same
        // graceful fallback as practice_id.
        $hasUserId = true;
        try {
            $hasUserId = (bool)$this->pdo->query(
                "SELECT 1 FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='marketing_contacts'
                    AND COLUMN_NAME='user_id' LIMIT 1")->fetchColumn();
        } catch (Throwable $e) { $hasUserId = false; }
        $userCol = $hasUserId ? 'c.user_id' : 'NULL AS user_id';
        // outreach_reactivated_at arrives with the follow-up cadence
        // migration; same graceful fallback as practice_id/user_id.
        $hasReactivated = true;
        try {
            $hasReactivated = (bool)$this->pdo->query(
                "SELECT 1 FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='marketing_contacts'
                    AND COLUMN_NAME='outreach_reactivated_at' LIMIT 1")->fetchColumn();
        } catch (Throwable $e) { $hasReactivated = false; }
        $reactCol = $hasReactivated ? 'c.outreach_reactivated_at' : 'NULL AS outreach_reactivated_at';

        $rows = $this->pdo->query(
            "SELECT c.id, c.sheet_row, c.org_id, $userCol, $reactCol,
                    o.name AS org_name, po.name AS parent_name, $practiceCol,
                    o.domain AS org_domain, o.website AS org_website,
                    c.email, c.email_normalized, c.status, c.dnc,
                    c.first_name, c.last_name, c.full_name,
                    c.first_contact_date, c.last_contact_date, c.followup_date,
                    c.response, c.notes
               FROM marketing_contacts c
               LEFT JOIN marketing_orgs o  ON o.id  = c.org_id
               LEFT JOIN marketing_orgs po ON po.id = o.parent_org_id"
        )->fetchAll(PDO::FETCH_ASSOC);

        $records = [];
        $reactivatedContacts = []; // id => [email, reactivated_ts] (cadence restart)
        $eligByEmail = [];       // email => list of OutreachEligibility summaries
        $contactedDomains = [];  // non-shared email domain => [email => true]  (contacted statuses)
        $contactedParents = [];  // parent => [email => true]
        $contactedWebsites = []; // verified website domain => [email => true]
        $contactedOrgIds = [];   // org id => [email => true]
        $eligContacted = ['sent' => true, 'contacted' => true, 'replied' => true];

        foreach ($rows as $r) {
            $id = (int)$r['id'];
            $status = (string)($r['status'] ?? '');
            $statusL = strtolower(trim($status));
            $email = strtolower(trim((string)($r['email_normalized'] ?? $r['email'] ?? '')));
            $parent = strtolower(trim((string)($r['parent_name'] ?? '')));
            $dncFlag = ((int)($r['dnc'] ?? 0) === 1) ? 'yes' : '';

            // Registered DentaTrak user: linked practice org, linked user
            // account, or a registration status - even without a practice.
            $registered = ($r['practice_id'] !== null && $r['practice_id'] !== '')
                || ($r['user_id'] !== null && $r['user_id'] !== '')
                || in_array($statusL, ['signed up', 'registered - setup incomplete'], true);
            $orgId = $r['org_id'] !== null && $r['org_id'] !== '' ? (int)$r['org_id'] : null;
            // Verified org identifier: the recorded domain wins, the raw
            // website is the fallback source for the same domain.
            $orgSite = trim((string)($r['org_domain'] ?? '')) !== ''
                ? (string)$r['org_domain'] : (string)($r['org_website'] ?? '');
            $fields = [
                'org_id'         => $orgId,
                'website'        => $orgSite,
                'email'          => $email,
                'registered'     => $registered,
                'org'            => (string)($r['org_name'] ?? ''),
                'parent_org'     => (string)($r['parent_name'] ?? ''),
                'contact_name'   => (string)($r['full_name'] ?? ''),
                'contact_first'  => (string)($r['first_name'] ?? ''),
                'contact_last'   => (string)($r['last_name'] ?? ''),
                'status'         => $status,
                'dnc'            => $dncFlag,
                'first_contact'  => (string)($r['first_contact_date'] ?? ''),
                'last_contact'   => (string)($r['last_contact_date'] ?? ''),
                'followup_date'  => (string)($r['followup_date'] ?? ''),
                'response'       => (string)($r['response'] ?? ''),
                'notes'          => (string)($r['notes'] ?? ''),
                'reactivated_ts' => !empty($r['outreach_reactivated_at'])
                    ? strtotime((string)$r['outreach_reactivated_at'] . ' UTC') : null,
            ];
            $records[] = ['id' => $id, 'row' => (int)($r['sheet_row'] ?? 0), 'fields' => $fields, 'raw' => []];
            if ($fields['reactivated_ts'] !== null && $email !== '') {
                $reactivatedContacts[$id] = [$email, $fields['reactivated_ts']];
            }

            // OutreachEligibility index summary (same shape index() builds).
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $summary = [
                    'row'           => (int)($r['sheet_row'] ?? 0),
                    'status'        => $statusL,
                    'dnc'           => $dncFlag,
                    'parent'        => $parent,
                    'first_contact' => $fields['first_contact'],
                    'last_contact'  => $fields['last_contact'],
                    'notes'         => $fields['notes'],
                    'response'      => strtolower(trim($fields['response'])),
                    'website'       => $orgSite,
                    'org_id'        => $orgId,
                ];
                $eligByEmail[$email][] = $summary;
                if (isset($eligContacted[$statusL])) {
                    $at = strrpos($email, '@');
                    // Shared mailbox providers never identify an org.
                    if ($at !== false && !SuppressionService::isSharedDomain(substr($email, $at + 1))) {
                        $contactedDomains[substr($email, $at + 1)][$email] = true;
                    }
                    if ($parent !== '') $contactedParents[$parent][$email] = true;
                    $site = SuppressionService::cleanDomain($orgSite);
                    if ($site !== '' && !SuppressionService::isSharedDomain($site)) $contactedWebsites[$site][$email] = true;
                    if ($orgId !== null && $orgId > 0) $contactedOrgIds[$orgId][$email] = true;
                }
            }
        }

        $eligIndex = ['byEmail' => $eligByEmail, 'contactedDomains' => $contactedDomains,
            'contactedParents' => $contactedParents, 'contactedWebsites' => $contactedWebsites,
            'contactedOrgIds' => $contactedOrgIds];

        // Ledger of confirmed sends (same source as the sheet directory):
        // presence marks prior outreach; count + latest timestamp feed the
        // follow-up cadence summary.
        $ledger = [];
        $ledgerDetail = [];
        try {
            foreach ($this->pdo->query("SELECT email_normalized, COUNT(*) c, MAX(sent_at) m
                    FROM marketing_sends WHERE status='sent' GROUP BY email_normalized")
                         ->fetchAll(PDO::FETCH_ASSOC) as $lr) {
                $e = strtolower((string)$lr['email_normalized']);
                $ledger[$e] = true;
                $ledgerDetail[$e] = ['count' => (int)$lr['c'],
                    'last' => $lr['m'] !== null ? strtotime((string)$lr['m'] . ' UTC') : null];
            }
        } catch (Throwable $e) {
            // send_ledger_unavailable mirrors ProspectDirectory behavior
        }

        // Post-reactivation send counts: a restarted cadence only counts
        // sends made after the reactivation timestamp. Reactivation is an
        // explicit admin action, so these per-contact queries stay rare.
        if ($reactivatedContacts) {
            try {
                $st = $this->pdo->prepare(
                    "SELECT COUNT(*) FROM marketing_sends
                      WHERE status='sent' AND email_normalized=? AND sent_at > ?");
                $idToIdx = [];
                foreach ($records as $i => $rec) $idToIdx[$rec['id']] = $i;
                foreach ($reactivatedContacts as $id => [$email, $ts]) {
                    $st->execute([$email, gmdate('Y-m-d H:i:s', $ts)]);
                    $records[$idToIdx[$id]]['fields']['cycle_sends'] = (int)$st->fetchColumn();
                }
            } catch (Throwable $e) { /* ledger absent */ }
        }

        $annotated = ProspectDirectory::annotateRecords(
            array_map(static fn($r) => ['row' => $r['row'], 'fields' => $r['fields'], 'raw' => $r['raw']], $records),
            $eligIndex, $this->suppression, $ledger, $ledgerDetail
        );

        // Re-attach ids and build filter lookup maps.
        $byId = []; $flagIds = []; $bucketIds = []; $kindOk = ['initial' => [], 'followup' => []];
        foreach ($records as $i => $r) {
            $id = $r['id'];
            $a = $annotated[$i];
            $a['id'] = $id;
            $a['registered'] = !empty($r['fields']['registered']);
            $byId[$id] = $a;
            foreach ($a['flags'] as $fl) $flagIds[$fl][$id] = true;
            $bucketIds[$a['bucket']][$id] = true;
            if (!empty($a['eligibility']['initial']['ok'])) $kindOk['initial'][$id] = true;
            if (!empty($a['eligibility']['followup']['ok'])) $kindOk['followup'][$id] = true;
        }

        return $this->context = [
            'byId'      => $byId,
            'flagIds'   => $flagIds,
            'bucketIds' => $bucketIds,
            'kindOk'    => $kindOk,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Record assembly                                                     */
    /* ------------------------------------------------------------------ */

    /** Display fields for a set of contact ids (single IN query). */
    private function detailFields(array $ids): array
    {
        if (!$ids) return [];
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $this->pdo->prepare(
            "SELECT c.id, c.sheet_row, c.org_id,
                    o.name AS org_name, o.org_type, o.domain, o.location, o.website, o.phone AS org_phone,
                    po.name AS parent_name,
                    c.first_name, c.last_name, c.full_name, c.email, c.email_normalized,
                    c.title, c.phone, c.status, c.priority, c.fit,
                    c.first_contact_date, c.last_contact_date, c.followup_date,
                    c.response, c.campaign_ref, c.notes, c.contact_notes,
                    c.outreach_method, c.dnc, c.demo_status, c.trial_status,
                    c.outcome, c.objection_reason, c.unsubscribed_at, c.unsubscribe_source,
                    c.owner_email, c.source, c.tags,
                    c.needs_review, c.review_reason, c.version, c.extra_fields
               FROM marketing_contacts c
               LEFT JOIN marketing_orgs o  ON o.id  = c.org_id
               LEFT JOIN marketing_orgs po ON po.id = o.parent_org_id
              WHERE c.id IN ($ph)"
        );
        $st->execute(array_values($ids));
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['id']] = $this->fieldsFromDetail($r);
        }
        return $out;
    }

    /** Full 'fields' map (ProspectDirectory::COLS keys) from a detail row. */
    private function fieldsFromDetail(array $r): array
    {
        $email = (string)($r['email_normalized'] ?? '') !== '' ? (string)$r['email_normalized'] : (string)($r['email'] ?? '');
        return [
            'email'          => $email,
            'org'            => (string)($r['org_name'] ?? ''),
            'parent_org'     => (string)($r['parent_name'] ?? ''),
            'contact_name'   => (string)($r['full_name'] ?? ''),
            'contact_first'  => (string)($r['first_name'] ?? ''),
            'contact_last'   => (string)($r['last_name'] ?? ''),
            'title'          => (string)($r['title'] ?? ''),
            // Sheet "Practice Type" specialty is stored per-org (org_type).
            'practice_type'  => (string)($r['org_type'] ?? ''),
            'fit'            => (string)($r['fit'] ?? ''),
            'priority'       => (string)($r['priority'] ?? ''),
            'status'         => (string)($r['status'] ?? ''),
            'last_contact'   => (string)($r['last_contact_date'] ?? ''),
            'first_contact'  => (string)($r['first_contact_date'] ?? ''),
            'followup_date'  => (string)($r['followup_date'] ?? ''),
            'response'       => (string)($r['response'] ?? ''),
            'campaign'       => (string)($r['campaign_ref'] ?? ''),
            'notes'          => (string)($r['notes'] ?? ''),
            'method'         => (string)($r['outreach_method'] ?? ''),
            'dnc'            => ((int)($r['dnc'] ?? 0) === 1) ? 'yes' : '',
            'location'       => (string)($r['location'] ?? ''),
            'website'        => (string)($r['website'] ?? ''),
            'phone'          => (string)($r['phone'] ?? '') !== '' ? (string)$r['phone'] : (string)($r['org_phone'] ?? ''),
            // Phase 3 editable/detail fields
            'contact_id'     => (int)($r['id'] ?? 0),
            'org_id'         => $r['org_id'] !== null ? (int)$r['org_id'] : null,
            'owner'          => (string)($r['owner_email'] ?? ''),
            'source'         => (string)($r['source'] ?? ''),
            'tags'           => $r['tags'] ?? null,
            'contact_notes'  => (string)($r['contact_notes'] ?? ''),
            'demo_status'    => (string)($r['demo_status'] ?? ''),
            'trial_status'   => (string)($r['trial_status'] ?? ''),
            'outcome'        => (string)($r['outcome'] ?? ''),
            'objection_reason' => (string)($r['objection_reason'] ?? ''),
            'unsubscribed_at'  => (string)($r['unsubscribed_at'] ?? ''),
            'unsubscribe_source' => (string)($r['unsubscribe_source'] ?? ''),
            'needs_review'   => (int)($r['needs_review'] ?? 0) === 1,
            'review_reason'  => (string)($r['review_reason'] ?? ''),
            'version'        => (int)($r['version'] ?? 1),
            'extra_fields'   => $r['extra_fields'] ?? null,
        ];
    }

    /** Merge annotation (context) + detail fields into the public record. */
    private function present(int $id, array $details): ?array
    {
        $ctx = $this->context();
        $a = $ctx['byId'][$id] ?? null;
        if ($a === null) return null;
        $fields = $details[$id] ?? $a['fields'];
        // contact_name display helper (same rule as the sheet directory).
        $a['fields'] = $fields;
        $a['contact_name'] = $fields['contact_name'] !== '' ? $fields['contact_name']
            : trim($fields['contact_first'] . ' ' . $fields['contact_last']);
        $a['followup_ts'] = ProspectDirectory::parseSheetDate($fields['followup_date']);
        return $a;
    }

    /* ------------------------------------------------------------------ */
    /* Public reads                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * Paginated, filtered, sorted prospect search.
     *
     * @param array $o q, flag, bucket, status, priority, org_type,
     *               eligible (initial|followup), sort, dir, page, per
     * @return array{rows: array, total: int}
     */
    public function search(array $o): array
    {
        $ctx = $this->context();
        $where = ['1=1'];
        $args = [];

        $q = trim((string)($o['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where[] = '(o.name LIKE ? OR po.name LIKE ? OR c.full_name LIKE ? OR c.first_name LIKE ?
                         OR c.last_name LIKE ? OR c.email_normalized LIKE ? OR c.email LIKE ? OR o.domain LIKE ?
                         OR c.title LIKE ? OR o.location LIKE ?)';
            array_push($args, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like);
        }
        foreach (['status' => 'c.status', 'priority' => 'c.priority', 'fit' => 'c.fit'] as $param => $col) {
            $v = trim((string)($o[$param] ?? ''));
            if ($v !== '') { $where[] = "LOWER($col) = LOWER(?)"; $args[] = $v; }
        }
        $orgType = trim((string)($o['org_type'] ?? ''));
        if ($orgType !== '') { $where[] = 'LOWER(o.org_type) = LOWER(?)'; $args[] = $orgType; }
        // Geography: city matches the org location/metro text; state
        // matches the imported per-contact State abbreviation (extra_fields).
        $city = trim((string)($o['city'] ?? ''));
        if ($city !== '') { $where[] = 'o.location LIKE ?'; $args[] = '%' . $city . '%'; }
        $state = self::normalizeUsState((string)($o['state'] ?? ''));
        if ($state !== null) {
            $where[] = "UPPER(JSON_UNQUOTE(JSON_EXTRACT(c.extra_fields,'$.State'))) = ?";
            $args[] = $state;
        }
        $country = countryNormalize($o['country'] ?? '');
        if ($country !== null) { $where[] = 'o.country_code = ?'; $args[] = $country; }
        if (!empty($o['review'])) { $where[] = 'c.needs_review = 1'; }

        // Computed filters resolve to contact-id sets from the shared
        // annotation, so flag/bucket/eligibility semantics match exactly.
        foreach (['flag' => 'flagIds', 'bucket' => 'bucketIds'] as $param => $map) {
            $v = trim((string)($o[$param] ?? ''));
            if ($v === '') continue;
            $ids = array_keys($ctx[$map][$v] ?? []);
            if (!$ids) { $where[] = '1=0'; }
            else { $where[] = 'c.id IN (' . implode(',', array_map('intval', $ids)) . ')'; }
        }
        $kind = trim((string)($o['eligible'] ?? ''));
        if ($kind === 'contactable') {
            $ids = [];
            foreach ($ctx['byId'] as $id => $a) if (!empty($a['eligible'])) $ids[] = (int)$id;
            if (!$ids) { $where[] = '1=0'; }
            else { $where[] = 'c.id IN (' . implode(',', $ids) . ')'; }
        } elseif ($kind === 'initial' || $kind === 'followup') {
            $ids = array_keys($ctx['kindOk'][$kind]);
            if (!$ids) { $where[] = '1=0'; }
            else { $where[] = 'c.id IN (' . implode(',', array_map('intval', $ids)) . ')'; }
        }

        $from = 'FROM marketing_contacts c
                 LEFT JOIN marketing_orgs o  ON o.id  = c.org_id
                 LEFT JOIN marketing_orgs po ON po.id = o.parent_org_id
                 WHERE ' . implode(' AND ', $where);

        $cnt = $this->pdo->prepare("SELECT COUNT(*) $from");
        $cnt->execute($args);
        $total = (int)$cnt->fetchColumn();

        $sortMap = [
            'org'       => 'o.name',
            'contact'   => 'c.full_name',
            'email'     => 'c.email_normalized',
            'status'    => 'c.status',
            'priority'  => 'c.priority',
            'fit'       => 'c.fit',
            'followup'  => 'c.followup_date',
            'sheet_row' => 'c.sheet_row',
        ];
        $sort = $sortMap[$o['sort'] ?? ''] ?? 'c.sheet_row';
        $dir = strtolower((string)($o['dir'] ?? 'asc')) === 'desc' ? 'DESC' : 'ASC';
        $orderBy = $sort === 'c.followup_date'
            ? "c.followup_date IS NULL, c.followup_date $dir, c.id ASC"
            : "$sort $dir, c.id ASC";

        $page = max(1, (int)($o['page'] ?? 1));
        $per  = min(200, max(1, (int)($o['per'] ?? 50)));
        $st = $this->pdo->prepare("SELECT c.id $from ORDER BY $orderBy LIMIT $per OFFSET " . (($page - 1) * $per));
        $st->execute($args);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));

        $details = $this->detailFields($ids);
        $rows = [];
        foreach ($ids as $id) {
            $p = $this->present($id, $details);
            if ($p !== null) $rows[] = $p;
        }
        return ['rows' => $rows, 'total' => $total];
    }

    /** First contact matching an email (sheet findByEmail parity). */
    public function findByEmail(string $email): ?array
    {
        $email = SuppressionService::normalizeEmail($email);
        if ($email === '') return null;
        $st = $this->pdo->prepare('SELECT id FROM marketing_contacts WHERE email_normalized=? ORDER BY id LIMIT 1');
        $st->execute([$email]);
        $id = $st->fetchColumn();
        if ($id === false) return null;
        return $this->present((int)$id, $this->detailFields([(int)$id]));
    }

    /** Single contact by primary key (Phase 3 editing/detail). */
    public function findById(int $id): ?array
    {
        if ($id <= 0) return null;
        $st = $this->pdo->prepare('SELECT id FROM marketing_contacts WHERE id=?');
        $st->execute([$id]);
        $cid = $st->fetchColumn();
        if ($cid === false) return null;
        return $this->present((int)$cid, $this->detailFields([(int)$cid]));
    }

    /**
     * All contacts belonging to one organization, annotated. Used by the
     * org detail view; bounded by org size (small in practice).
     */
    public function contactsForOrg(int $orgId): array
    {
        if ($orgId <= 0) return [];
        $st = $this->pdo->prepare('SELECT id FROM marketing_contacts WHERE org_id=? ORDER BY full_name, id');
        $st->execute([$orgId]);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if (!$ids) return [];
        $details = $this->detailFields($ids);
        $out = [];
        foreach ($ids as $id) {
            $p = $this->present($id, $details);
            if ($p !== null) $out[] = $p;
        }
        return $out;
    }

    /** Organization row by id (raw columns for editing). */
    public function orgById(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM marketing_orgs WHERE id=?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r === false ? null : $r;
    }

    /** Contact row by id (raw columns for editing/version checks). */
    public function contactRowById(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM marketing_contacts WHERE id=?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r === false ? null : $r;
    }

    /**
     * Map normalized email => annotated record for a set of emails.
     * Later rows win on duplicate emails, matching the sheet path's
     * `$prospects[$email] = $p` overwrite semantics.
     */
    public function findByEmails(array $emails): array
    {
        $emails = array_values(array_unique(array_filter(array_map(
            static fn($e) => SuppressionService::normalizeEmail((string)$e), $emails))));
        if (!$emails) return [];
        $ph = implode(',', array_fill(0, count($emails), '?'));
        $st = $this->pdo->prepare("SELECT id, email_normalized FROM marketing_contacts
                                    WHERE email_normalized IN ($ph) ORDER BY id");
        $st->execute($emails);
        $pairs = $st->fetchAll(PDO::FETCH_ASSOC);
        $details = $this->detailFields(array_map(static fn($r) => (int)$r['id'], $pairs));
        $out = [];
        foreach ($pairs as $r) {
            $p = $this->present((int)$r['id'], $details);
            if ($p !== null) $out[(string)$r['email_normalized']] = $p;
        }
        return $out;
    }

    /**
     * Batch email -> contact matching for bulk campaign entry.
     * Returns normalized email => list of FULL present() records (every
     * CRM contact sharing the address - callers must handle >1 as
     * ambiguous, never silently pick one).
     * @return array<string, array<int, array>>
     */
    public function matchEmails(array $emails): array
    {
        $seen = []; $norm = [];
        foreach ($emails as $e) {
            $e = trim((string)$e);
            if (!preg_match('/^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$/', $e)) continue;
            $n = SuppressionService::normalizeEmail($e);
            if ($n !== '' && !isset($seen[$n])) { $seen[$n] = true; $norm[] = $n; }
        }
        if (!$norm) return [];
        $ph = implode(',', array_fill(0, count($norm), '?'));
        $st = $this->pdo->prepare("SELECT id, email_normalized FROM marketing_contacts
                                    WHERE email_normalized IN ($ph) ORDER BY id");
        $st->execute($norm);
        $byEmail = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $byEmail[(string)$r['email_normalized']][] = (int)$r['id'];
        }
        $ids = [];
        foreach ($byEmail as $list) foreach ($list as $id) $ids[$id] = true;
        $ids = array_keys($ids);
        $details = $this->detailFields($ids);
        $out = [];
        foreach ($norm as $n) {
            $ms = [];
            foreach ($byEmail[$n] ?? [] as $id) {
                $p = $this->present($id, $details);
                if ($p !== null) $ms[] = $p;
            }
            $out[$n] = $ms;
        }
        return $out;
    }

    /**
     * Follow-up pipeline list.
     *
     * Buckets:
     *   'due'        - DEFAULT. Follow-up due: cadence-recommended date has
     *                  arrived, or (no cadence recommendation) the recorded
     *                  follow-up date is due/overdue. Prospects simply
     *                  awaiting a response are NOT included.
     *   'actionable' - the pre-cadence default set: due_today, overdue,
     *                  upcoming and awaiting_response.
     *   any other bucket name - that stored bucket only ('exhausted'
     *                  returns cadence-exhausted prospects).
     *
     * $o['sort']: 'next_followup' (default, cadence recommendation first,
     *   then recorded date), 'emails' (evidenced send count),
     *   'last_contact' (most recent successful contact). $o['dir'] asc|desc.
     */
    public function followups(string $bucket = '', array $o = []): array
    {
        $ctx = $this->context();
        $endOfToday = strtotime('today') + 86399;
        if ($bucket === '' || $bucket === 'due') {
            $ids = [];
            foreach ($ctx['byId'] as $id => $a) {
                $rec = $a['outreach']['recommended_ts'] ?? null;
                if ($rec !== null) {
                    if ($rec <= $endOfToday) $ids[$id] = true;
                } elseif (in_array($a['bucket'], ['due_today', 'overdue'], true)) {
                    $ids[$id] = true;
                }
            }
            $ids = array_keys($ids);
        } elseif ($bucket === 'actionable') {
            $ids = [];
            foreach (['due_today', 'overdue', 'upcoming', 'awaiting_response'] as $b) {
                foreach (array_keys($ctx['bucketIds'][$b] ?? []) as $id) $ids[$id] = true;
            }
            $ids = array_keys($ids);
        } else {
            $ids = array_keys($ctx['bucketIds'][$bucket] ?? []);
        }
        if (!$ids) return [];
        $minEmails = max(0, (int)($o['min_emails'] ?? 0));
        $details = $this->detailFields($ids);
        $out = [];
        foreach ($ids as $id) {
            $p = $this->present($id, $details);
            if ($p === null) continue;
            if ($minEmails > 0 && (int)($p['outreach']['emails_min'] ?? 0) < $minEmails) continue;
            $out[] = $p;
        }
        $sort = (string)($o['sort'] ?? 'next_followup');
        $dir = strtolower((string)($o['dir'] ?? 'asc')) === 'desc' ? -1 : 1;
        $key = static function (array $p) use ($sort) {
            $o2 = $p['outreach'] ?? [];
            return match ($sort) {
                'emails'       => (int)($o2['emails_min'] ?? 0),
                'last_contact' => $o2['last_contact_ts'] ?? null,
                default        => $o2['recommended_ts'] ?? $p['followup_ts'] ?? null,
            };
        };
        usort($out, static function ($a, $b) use ($key, $dir) {
            $ka = $key($a); $kb = $key($b);
            if ($ka === $kb) return 0;
            if ($ka === null) return 1;    // nulls last either direction
            if ($kb === null) return -1;
            return ($ka <=> $kb) * $dir;
        });
        return $out;
    }

    /** Aggregate counts for the overview card (same semantics as sheet). */
    public function overviewCounts(): array
    {
        $ctx = $this->context();
        $buckets = ['due_today' => 0, 'overdue' => 0, 'upcoming' => 0, 'awaiting_response' => 0,
                    'not_contacted' => 0, 'completed' => 0, 'excluded' => 0, 'registered' => 0,
                    'exhausted' => 0];
        $flags = ['missing_contact' => 0, 'do_not_contact' => 0, 'duplicate_org' => 0];
        $eligible = 0; $eligInitial = 0; $eligFollowup = 0;
        foreach ($ctx['byId'] as $a) {
            $b = $a['bucket'];
            $buckets[$b] = ($buckets[$b] ?? 0) + 1;
            if ($a['eligible']) $eligible++;
            if (!empty($a['eligibility']['initial']['ok'])) $eligInitial++;
            if (!empty($a['eligibility']['followup']['ok'])) $eligFollowup++;
            foreach ($a['flags'] as $fl) $flags[$fl] = ($flags[$fl] ?? 0) + 1;
        }
        return [
            'prospects_total'   => count($ctx['byId']),
            'prospects_eligible' => $eligible,
            'eligible_initial'  => $eligInitial,
            'eligible_followup' => $eligFollowup,
            'flags'             => $flags,
            'followup_buckets'  => $buckets,
        ];
    }

    /**
     * Dashboard aggregates (CRM mode). Prospect-side metrics only -
     * send/campaign figures live in the API action because they come
     * from the send ledger and campaign tables, not contact records.
     *
     * Filters: org_type (practice_type), location (substring match on
     * the recorded location string - no state inference).
     * Everything returned is an all-time INVENTORY count over the
     * filtered prospect set; date-scoped activity is computed
     * separately from marketing_sends.
     */
    public function dashboard(array $o): array
    {
        $ctx = $this->context();
        $orgType = strtolower(trim((string)($o['org_type'] ?? '')));
        // Locations are stored as free-text city/region strings; match by
        // substring rather than inferring a state that is not recorded.
        $locF = strtolower(trim((string)($o['location'] ?? '')));

        $buckets = ['due_today' => 0, 'overdue' => 0, 'upcoming' => 0, 'awaiting_response' => 0,
                    'not_contacted' => 0, 'completed' => 0, 'excluded' => 0, 'registered' => 0,
                    'exhausted' => 0];
        $flags = ['missing_contact' => 0, 'do_not_contact' => 0, 'duplicate_org' => 0];
        $segOrg = []; $segStatus = []; $segPrio = []; $segLoc = []; $segSource = [];
        $needsReview = 0; $recordedResponses = 0; $positiveResponses = 0;
        $total = 0; $eligible = 0; $eligInitial = 0; $eligFollowup = 0;

        // context() annotations carry bucket/flags/eligibility but not the
        // 'fields' map - that is attached per-record by present(). Fetch
        // detail fields for the whole set in one query.
        $details = $this->detailFields(array_keys($ctx['byId']));

        foreach ($ctx['byId'] as $id => $a) {
            $f = $details[(int)$id] ?? ($a['fields'] ?? []);
            if ($orgType !== '' && strtolower(trim((string)($f['practice_type'] ?? ''))) !== $orgType) continue;
            if ($locF !== '' && strpos(strtolower((string)($f['location'] ?? '')), $locF) === false) continue;
            $total++;

            $b = $a['bucket'];
            $buckets[$b] = ($buckets[$b] ?? 0) + 1;
            if ($a['eligible']) $eligible++;
            if (!empty($a['eligibility']['initial']['ok'])) $eligInitial++;
            if (!empty($a['eligibility']['followup']['ok'])) $eligFollowup++;
            foreach ($a['flags'] as $fl) $flags[$fl] = ($flags[$fl] ?? 0) + 1;
            if (!empty($f['needs_review'])) $needsReview++;

            $resp = strtolower(trim((string)($f['response'] ?? '')));
            if ($resp !== '' && $resp !== 'none' && $resp !== 'no response') {
                $recordedResponses++;
                if (in_array($resp, ['replied', 'interested', 'meeting booked'], true)) $positiveResponses++;
            }

            $pt = trim((string)($f['practice_type'] ?? ''));
            if ($pt !== '') $segOrg[$pt] = ($segOrg[$pt] ?? 0) + 1;
            $st = trim((string)($f['status'] ?? ''));
            if ($st !== '') $segStatus[$st] = ($segStatus[$st] ?? 0) + 1;
            $pr = trim((string)($f['priority'] ?? ''));
            if ($pr !== '') $segPrio[$pr] = ($segPrio[$pr] ?? 0) + 1;
            $loc = trim((string)($f['location'] ?? ''));
            if ($loc !== '') $segLoc[$loc] = ($segLoc[$loc] ?? 0) + 1;
            $src = trim((string)($f['source'] ?? ''));
            if ($src !== '') $segSource[$src] = ($segSource[$src] ?? 0) + 1;
        }

        arsort($segOrg); arsort($segStatus); arsort($segPrio); arsort($segLoc); arsort($segSource);
        $top = static function (array $m, int $n = 10): array {
            $out = [];
            $i = 0;
            foreach ($m as $k => $v) {
                if ($i++ >= $n) { $out['Other'] = ($out['Other'] ?? 0) + $v; continue; }
                $out[(string)$k] = $v;
            }
            return $out;
        };

        return [
            'prospects_total'    => $total,
            'prospects_eligible' => $eligible,
            'eligible_initial'   => $eligInitial,
            'eligible_followup'  => $eligFollowup,
            'followup_buckets'   => $buckets,
            'flags'              => $flags,
            'attention'          => [
                'needs_review'        => $needsReview,
                'missing_contact'     => $flags['missing_contact'],
                'do_not_contact'      => $flags['do_not_contact'],
                'duplicate_org'       => $flags['duplicate_org'],
                'recorded_responses'  => $recordedResponses,
                'positive_responses'  => $positiveResponses,
            ],
            // Replies are NOT automatically tracked; `response` is
            // imported/manual data only. Kept separate from verified sends.
            'replies_tracked'    => false,
            'segments'           => [
                'org_type' => $top($segOrg, 8),
                'status'   => $top($segStatus),
                'priority' => $top($segPrio),
                // Recorded location strings (city/region as stored) - no
                // state inference, since the data has no state field.
                'location' => $top($segLoc),
                'source'   => $top($segSource, 8),
            ],
            'filter_options'     => [
                'org_types'  => array_keys($top($segOrg, 50)),
                'locations'  => array_slice(array_keys($segLoc), 0, 60),
            ],
        ];
    }

    /**
     * Normalize a US state name or abbreviation to its uppercase
     * abbreviation. Returns null for empty input; unrecognized values are
     * returned uppercased so they simply match nothing.
     */
    public static function normalizeUsState(string $v): ?string
    {
        $v = strtoupper(trim($v));
        if ($v === '') return null;
        static $map = [
            'ALABAMA'=>'AL','ALASKA'=>'AK','ARIZONA'=>'AZ','ARKANSAS'=>'AR','CALIFORNIA'=>'CA',
            'COLORADO'=>'CO','CONNECTICUT'=>'CT','DELAWARE'=>'DE','DISTRICT OF COLUMBIA'=>'DC',
            'FLORIDA'=>'FL','GEORGIA'=>'GA','HAWAII'=>'HI','IDAHO'=>'ID','ILLINOIS'=>'IL',
            'INDIANA'=>'IN','IOWA'=>'IA','KANSAS'=>'KS','KENTUCKY'=>'KY','LOUISIANA'=>'LA',
            'MAINE'=>'ME','MARYLAND'=>'MD','MASSACHUSETTS'=>'MA','MICHIGAN'=>'MI','MINNESOTA'=>'MN',
            'MISSISSIPPI'=>'MS','MISSOURI'=>'MO','MONTANA'=>'MT','NEBRASKA'=>'NE','NEVADA'=>'NV',
            'NEW HAMPSHIRE'=>'NH','NEW JERSEY'=>'NJ','NEW MEXICO'=>'NM','NEW YORK'=>'NY',
            'NORTH CAROLINA'=>'NC','NORTH DAKOTA'=>'ND','OHIO'=>'OH','OKLAHOMA'=>'OK',
            'OREGON'=>'OR','PENNSYLVANIA'=>'PA','RHODE ISLAND'=>'RI','SOUTH CAROLINA'=>'SC',
            'SOUTH DAKOTA'=>'SD','TENNESSEE'=>'TN','TEXAS'=>'TX','UTAH'=>'UT','VERMONT'=>'VT',
            'VIRGINIA'=>'VA','WASHINGTON'=>'WA','WEST VIRGINIA'=>'WV','WISCONSIN'=>'WI','WYOMING'=>'WY',
        ];
        return $map[$v] ?? $v;
    }
}
