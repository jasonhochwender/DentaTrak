<?php
/**
 * Bounded incremental discovery of post-activation upstream cases.
 *
 * Webhooks are the primary delivery mechanism, but they are not a complete
 * source of truth during onboarding or subscription outages. Open Dental
 * cannot filter /labcases server-side by creation date or scan backwards,
 * so this component performs a slow, durable, resource-bounded inventory
 * scan. It imports ONLY rows whose upstream creation time is at or after
 * the connection activation timestamp. Rows created before activation are
 * historical-backfill territory and are deliberately never queued here;
 * they remain available only through the explicit preview+confirmation
 * historical-import flow.
 *
 * The first scan must enumerate the inventory once. Completion is durable,
 * after which routine passes scan only a tail overlap (new rows append to
 * the end in Open Dental's oldest-first pagination). A periodic full refresh
 * protects against large offset shifts caused by upstream deletions.
 */
class IntegrationCaseDiscovery {
    const PAGE_LIMIT = 100;
    const DEFAULT_PAGES_PER_PASS = 1;
    const DEFAULT_INTERVAL_SECONDS = 900;       // 15m tail checks
    const DEFAULT_FULL_REFRESH_SECONDS = 604800; // 7d full validation
    const DEFAULT_TAIL_OVERLAP_ROWS = 500;
    // Alerting baseline: upstream interruptions are routine (office-hours
    // eConnector behavior, vendor API instability) and the durable checkpoint
    // design already rides through them, so transient interruptions are not
    // alertable. The safety net is only genuinely degraded when NO scan has
    // completed for a sustained period spanning normal business cycles.
    const DEFAULT_ALERT_AFTER_SECONDS = 172800; // 48h without scan completion

    private static function config(array $connection): array {
        $cfg = json_decode((string)($connection['config_json'] ?? ''), true);
        return is_array($cfg) && is_array($cfg['case_discovery'] ?? null) ? $cfg['case_discovery'] : [];
    }

    private static function patch(PDO $pdo, int $connectionId, array $fields): void {
        IntegrationManager::patchConfigFields($pdo, $connectionId, 'case_discovery', $fields);
    }

    private static function activationBoundary(array $connection): ?string {
        $created = trim((string)($connection['created_at'] ?? ''));
        return $created !== '' ? $created : null;
    }

    private static function caseEventExists(PDO $pdo, int $connectionId, string $externalId): bool {
        $stmt = $pdo->prepare("
            SELECT 1 FROM integration_external_events
            WHERE connection_id = :c AND external_entity_type = 'labcase'
              AND external_entity_id = :e LIMIT 1
        ");
        $stmt->execute([':c' => $connectionId, ':e' => $externalId]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Decide whether an interrupted scan justifies the discovery-failing
     * alert. Transient upstream interruptions are expected and self-healing
     * (the scan resumes from its durable checkpoint), so the alert is only
     * due when no scan has completed successfully within the sustained
     * window. Connections that never completed a scan fall back to their
     * activation time as the baseline; an unreadable baseline fails toward
     * visibility rather than silence. The message content must stay free of
     * volatile durations so deduplicated open alerts compare unchanged.
     */
    public static function sustainedFailureAlertDue(?string $lastCompletionAt, ?string $connectionCreatedAt,
                                                    int $consecutiveFailures, int $now, int $alertAfterSec): bool {
        if ($consecutiveFailures < 3) {
            return false;
        }
        $basis = trim((string)$lastCompletionAt);
        if ($basis === '') {
            $basis = trim((string)$connectionCreatedAt);
        }
        $basisTs = $basis !== '' ? (strtotime($basis) ?: 0) : 0;
        if ($basisTs <= 0) {
            return true;
        }
        return ($now - $basisTs) >= $alertAfterSec;
    }

    /**
     * Process due discovery work. Normally called once per worker minute;
     * one page per connection per invocation is deliberate upstream-rate
     * protection. Multiple worker instances cannot overlap because of the
     * per-connection MySQL lock.
     */
    public static function processDue(PDO $pdo, ?int $onlyConnectionId = null): array {
        $pagesPerPass = max(1, min(5, (int)(getenv('INTEGRATION_DISCOVERY_PAGES_PER_PASS') ?: self::DEFAULT_PAGES_PER_PASS)));
        $interval = max(300, min(86400, (int)(getenv('INTEGRATION_DISCOVERY_INTERVAL_SEC') ?: self::DEFAULT_INTERVAL_SECONDS)));
        $fullRefresh = max(86400, min(2592000, (int)(getenv('INTEGRATION_DISCOVERY_FULL_REFRESH_SEC') ?: self::DEFAULT_FULL_REFRESH_SECONDS)));
        $tailOverlap = max(100, min(2000, (int)(getenv('INTEGRATION_DISCOVERY_TAIL_OVERLAP_ROWS') ?: self::DEFAULT_TAIL_OVERLAP_ROWS)));

        if ($onlyConnectionId !== null) {
            $stmt = $pdo->prepare("
                SELECT * FROM integration_connections
                WHERE id = :id AND provider = 'open_dental' AND status = 'active' AND sync_enabled = 1
            ");
            $stmt->execute([':id' => $onlyConnectionId]);
            $connections = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } else {
            $connections = $pdo->query("
                SELECT * FROM integration_connections
                WHERE provider = 'open_dental' AND status = 'active' AND sync_enabled = 1
            ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
        $summary = ['connections' => 0, 'pages' => 0, 'rows' => 0, 'discovered' => 0, 'already_present' => 0, 'locked' => 0, 'deferred' => 0, 'errors' => 0];

        foreach ($connections as $connection) {
            $connectionId = (int)$connection['id'];
            $practiceId = (int)$connection['practice_id'];
            $boundary = self::activationBoundary($connection);
            if ($boundary === null) {
                continue;
            }

            $lockName = 'integration_case_discovery_' . $connectionId;
            $lock = $pdo->prepare('SELECT GET_LOCK(:n, 0)');
            $lock->execute([':n' => $lockName]);
            if ((int)$lock->fetchColumn() !== 1) {
                $summary['locked']++;
                continue;
            }

            try {
                // Re-read inside the lock so two workers cannot use stale checkpoint state.
                $connection = IntegrationManager::findConnection($pdo, $connectionId) ?: $connection;
                $cfg = self::config($connection);
                $now = time();
                $retryAt = strtotime((string)($cfg['next_retry_at'] ?? '')) ?: 0;
                if ($retryAt > $now) {
                    $summary['deferred']++;
                    continue;
                }

                $initialComplete = !empty($cfg['initial_complete']);
                $scanInProgress = !empty($cfg['scan_in_progress']);
                $lastTail = strtotime((string)($cfg['last_tail_completed_at'] ?? '')) ?: 0;
                $lastFull = strtotime((string)($cfg['last_full_completed_at'] ?? '')) ?: 0;

                if (!$scanInProgress) {
                    if (!$initialComplete || ($lastFull > 0 && $now - $lastFull >= $fullRefresh)) {
                        $mode = 'full';
                        $offset = 0;
                        $scanGeneration = (int)($cfg['scan_generation'] ?? 0) + 1;
                    } elseif ($lastTail === 0 || $now - $lastTail >= $interval) {
                        $mode = 'tail';
                        $inventoryRows = max(0, (int)($cfg['inventory_rows_observed'] ?? 0));
                        $offset = max(0, $inventoryRows - $tailOverlap);
                        $scanGeneration = (int)($cfg['scan_generation'] ?? 0) + 1;
                    } else {
                        $summary['deferred']++;
                        continue;
                    }
                    self::patch($pdo, $connectionId, [
                        'scan_in_progress' => true,
                        'scan_mode' => $mode,
                        'scan_generation' => $scanGeneration,
                        'scan_offset' => $offset,
                        'scan_started_at' => gmdate('Y-m-d H:i:s'),
                        'scan_rows' => 0,
                        'scan_pages' => 0,
                        'scan_discovered' => 0,
                        'scan_already_present' => 0,
                        'error' => null,
                    ]);
                    $cfg = self::config(IntegrationManager::findConnection($pdo, $connectionId) ?: $connection);
                }

                $mode = (string)($cfg['scan_mode'] ?? ($initialComplete ? 'tail' : 'full'));
                $offset = max(0, (int)($cfg['scan_offset'] ?? 0));
                $adapter = IntegrationManager::getAdapter($connection);
                $credentials = IntegrationManager::getConnectionCredentials($pdo, $connectionId);
                if (!method_exists($adapter, 'listLabCases') || !method_exists($adapter, 'normalizeCase')) {
                    throw new RuntimeException('Adapter does not support discovery enumeration.');
                }

                $pagesThisPass = 0;
                $rowsThisPass = 0;
                $discoveredThisPass = 0;
                $alreadyThisPass = 0;
                $complete = false;
                $scanRows = (int)($cfg['scan_rows'] ?? 0);
                $scanPages = (int)($cfg['scan_pages'] ?? 0);
                $scanDiscovered = (int)($cfg['scan_discovered'] ?? 0);
                $scanAlready = (int)($cfg['scan_already_present'] ?? 0);
                $maxSeen = (int)($cfg['max_external_id'] ?? 0);

                while ($pagesThisPass < $pagesPerPass && !$complete) {
                    $page = $adapter->listLabCases($credentials, [], $offset);
                    if (!is_array($page)) {
                        throw new RuntimeException('Upstream discovery page was malformed.');
                    }
                    $pageCount = count($page);
                    $pagesThisPass++;
                    $scanPages++;
                    $rowsThisPass += $pageCount;
                    $scanRows += $pageCount;

                    foreach ($page as $raw) {
                        if (!is_array($raw)) {
                            continue;
                        }
                        try {
                            $canonical = $adapter->normalizeCase($raw);
                        } catch (Throwable $e) {
                            continue; // malformed rows remain visible in scan row counts
                        }
                        $externalId = trim((string)($canonical->externalCaseId ?? ''));
                        if ($externalId === '') {
                            continue;
                        }
                        $maxSeen = max($maxSeen, (int)$externalId);
                        $created = $canonical->metadata['date_time_created'] ?? null;
                        // Strict post-activation boundary. Pre-activation rows
                        // belong only to explicit confirmed historical imports.
                        if ($created === null || strcmp((string)$created, $boundary) < 0) {
                            continue;
                        }
                        if (SyncEngine::findMapping($pdo, $connectionId, SyncEngine::ENTITY_CASE, $externalId)
                            || self::caseEventExists($pdo, $connectionId, $externalId)) {
                            $scanAlready++;
                            $alreadyThisPass++;
                            continue;
                        }
                        $result = IntegrationEvents::record($pdo, $connectionId,
                            IntegrationEvents::EVENT_ENTITY_LABCASE, $externalId,
                            'disc:' . $externalId, null);
                        if (!empty($result['inserted'])) {
                            $scanDiscovered++;
                            $discoveredThisPass++;
                            IntegrationEvents::recordRecoveryAction($pdo, $connectionId, $practiceId,
                                'incremental_discovery_case_queued', 'external_case', $externalId, 'queued');
                        }
                    }

                    $offset += $pageCount;
                    $complete = $pageCount < self::PAGE_LIMIT;
                }

                if ($complete) {
                    $fields = [
                        'scan_in_progress' => false,
                        'scan_offset' => 0,
                        'initial_complete' => true,
                        'inventory_rows_observed' => $mode === 'full' ? $offset : max((int)($cfg['inventory_rows_observed'] ?? 0), $offset),
                        'max_external_id' => $maxSeen,
                        'last_scan_rows' => $scanRows,
                        'last_scan_pages' => $scanPages,
                        'last_scan_discovered' => $scanDiscovered,
                        'last_scan_already_present' => $scanAlready,
                        'total_discovered' => (int)($cfg['total_discovered'] ?? 0) + $scanDiscovered,
                        'error' => null,
                        'consecutive_failures' => 0,
                        'next_retry_at' => null,
                    ];
                    if ($mode === 'full') {
                        $fields['last_full_completed_at'] = gmdate('Y-m-d H:i:s');
                    }
                    $fields['last_tail_completed_at'] = gmdate('Y-m-d H:i:s');
                    self::patch($pdo, $connectionId, $fields);
                    IntegrationEvents::recordRecoveryAction($pdo, $connectionId, $practiceId,
                        'incremental_discovery_scan_completed', 'connection', (string)$connectionId, 'completed', 'system', null, [
                            'count' => $scanRows,
                        ]);
                    if (IntegrationAlerts::resolve($pdo, $connectionId, IntegrationHealth::ALERT_DISCOVERY_FAILING, 'auto_recovered') > 0) {
                        IntegrationAlerts::recovered($pdo, $connectionId, $practiceId,
                            IntegrationHealth::ALERT_RECOVERED, 'Case discovery recovered',
                            'Incremental post-activation case discovery completed successfully again.');
                    }
                } else {
                    self::patch($pdo, $connectionId, [
                        'scan_offset' => $offset,
                        'scan_rows' => $scanRows,
                        'scan_pages' => $scanPages,
                        'scan_discovered' => $scanDiscovered,
                        'scan_already_present' => $scanAlready,
                        'max_external_id' => $maxSeen,
                    ]);
                }

                $summary['connections']++;
                $summary['pages'] += $pagesThisPass;
                $summary['rows'] += $rowsThisPass;
                $summary['discovered'] += $discoveredThisPass;
                $summary['already_present'] += $alreadyThisPass;
            } catch (Throwable $e) {
                $cfg = self::config(IntegrationManager::findConnection($pdo, $connectionId) ?: $connection);
                $failures = (int)($cfg['consecutive_failures'] ?? 0) + 1;
                $delay = min(900, 60 * (2 ** min(4, $failures - 1)));
                self::patch($pdo, $connectionId, [
                    'error' => 'Discovery scan interrupted: ' . substr($e->getMessage(), 0, 240),
                    'consecutive_failures' => $failures,
                    'next_retry_at' => gmdate('Y-m-d H:i:s', time() + $delay),
                    'last_error_at' => gmdate('Y-m-d H:i:s'),
                ]);
                IntegrationEvents::recordRecoveryAction($pdo, $connectionId, $practiceId,
                    'incremental_discovery_scan_interrupted', 'connection', (string)$connectionId, 'retry_scheduled');
                $alertAfterSec = max(21600, min(604800, (int)(getenv('INTEGRATION_DISCOVERY_ALERT_AFTER_SEC') ?: self::DEFAULT_ALERT_AFTER_SECONDS)));
                if (self::sustainedFailureAlertDue($cfg['last_tail_completed_at'] ?? null, $connection['created_at'] ?? null, $failures, time(), $alertAfterSec)) {
                    IntegrationAlerts::raise($pdo, $connectionId, $practiceId,
                        IntegrationHealth::ALERT_DISCOVERY_FAILING, IntegrationAlerts::SEVERITY_WARNING,
                        'Case discovery persistently failing',
                        'The durable post-activation discovery scan has not completed successfully for an extended period despite automatic retries.',
                        'Check upstream connectivity and API health; the scan will resume automatically from its durable checkpoint.');
                }
                $summary['errors']++;
                error_log('[IntegrationCaseDiscovery] connection ' . $connectionId . ': ' . substr($e->getMessage(), 0, 160));
            } finally {
                try {
                    $pdo->prepare('SELECT RELEASE_LOCK(:n)')->execute([':n' => $lockName]);
                } catch (Throwable $ignored) {}
            }
        }
        return $summary;
    }

    /**
     * Read-only initial-inventory preview. This enumerates upstream pages and
     * classifies missing post-activation rows for human review, but writes no
     * events, cases, mappings, or upstream data and does not advance the
     * automatic discovery checkpoint.
     */
    public static function previewInitialInventory(PDO $pdo, array $connection, object $adapter,
                                                   array $credentials, int $offset = 0, int $maxPages = 3): array {
        $connectionId = (int)$connection['id'];
        $boundary = self::activationBoundary($connection);
        if ($boundary === null || !method_exists($adapter, 'listLabCases') || !method_exists($adapter, 'normalizeCase')) {
            throw new RuntimeException('Connection or adapter cannot support discovery preview.');
        }
        $maxPages = max(1, min(5, $maxPages));
        $offset = max(0, $offset);
        $out = [
            'complete' => false, 'offset_start' => $offset, 'next_offset' => $offset,
            'pages' => 0, 'rows' => 0, 'pre_activation' => 0, 'already_present' => 0,
            'malformed' => 0, 'candidate_count' => 0, 'candidate_external_ids' => [],
        ];
        while ($out['pages'] < $maxPages && !$out['complete']) {
            $page = $adapter->listLabCases($credentials, [], $out['next_offset']);
            if (!is_array($page)) {
                throw new RuntimeException('Upstream discovery page was malformed.');
            }
            $out['pages']++;
            $out['rows'] += count($page);
            foreach ($page as $raw) {
                if (!is_array($raw)) { $out['malformed']++; continue; }
                try { $canonical = $adapter->normalizeCase($raw); }
                catch (Throwable $e) { $out['malformed']++; continue; }
                $externalId = trim((string)($canonical->externalCaseId ?? ''));
                if ($externalId === '') { $out['malformed']++; continue; }
                $created = $canonical->metadata['date_time_created'] ?? null;
                if ($created === null || strcmp((string)$created, $boundary) < 0) {
                    $out['pre_activation']++;
                    continue;
                }
                if (SyncEngine::findMapping($pdo, $connectionId, SyncEngine::ENTITY_CASE, $externalId)
                    || self::caseEventExists($pdo, $connectionId, $externalId)) {
                    $out['already_present']++;
                    continue;
                }
                $out['candidate_count']++;
                if (count($out['candidate_external_ids']) < 200) {
                    $out['candidate_external_ids'][] = $externalId;
                }
            }
            $out['next_offset'] += count($page);
            $out['complete'] = count($page) < self::PAGE_LIMIT;
        }
        return $out;
    }

    /** Operator-safe progress projection (counts/timestamps only). */
    public static function statusProjection(array $connection): array {
        $cfg = self::config($connection);
        return [
            'initial_complete' => !empty($cfg['initial_complete']),
            'scan_in_progress' => !empty($cfg['scan_in_progress']),
            'scan_mode' => $cfg['scan_mode'] ?? null,
            'scan_offset' => (int)($cfg['scan_offset'] ?? 0),
            'scan_rows' => (int)($cfg['scan_rows'] ?? 0),
            'scan_pages' => (int)($cfg['scan_pages'] ?? 0),
            'inventory_rows_observed' => (int)($cfg['inventory_rows_observed'] ?? 0),
            'last_full_completed_at' => $cfg['last_full_completed_at'] ?? null,
            'last_tail_completed_at' => $cfg['last_tail_completed_at'] ?? null,
            'last_scan_discovered' => (int)($cfg['last_scan_discovered'] ?? 0),
            'total_discovered' => (int)($cfg['total_discovered'] ?? 0),
            'consecutive_failures' => (int)($cfg['consecutive_failures'] ?? 0),
            'last_error_at' => $cfg['last_error_at'] ?? null,
            'next_retry_at' => $cfg['next_retry_at'] ?? null,
        ];
    }
}
