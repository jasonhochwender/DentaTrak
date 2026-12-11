<?php
/**
 * Integration Event Worker
 *
 * Drains queued inbound PMS events (integration_external_events) recorded by
 * the webhook endpoints. Designed for Cloud Scheduler invoking this Cloud Run
 * endpoint every minute; safe under overlapping invocations because
 * IntegrationEvents claims rows atomically.
 *
 * Auth: shared-secret X-Queue-Worker-Token header (same mechanism as
 * notification-queue-worker.php). POST only. Never accepts caller-supplied
 * connection/event identifiers. Output is PHI-free counts only.
 */

require_once __DIR__ . '/appConfig.php';
require_once __DIR__ . '/feature-flags.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/queue-worker-auth.php';
require_once __DIR__ . '/integrations/IntegrationEvents.php';
require_once __DIR__ . '/integrations/IntegrationHealth.php';
require_once __DIR__ . '/integrations/IntegrationDeleteReconcile.php';
require_once __DIR__ . '/integrations/IntegrationCaseReconcile.php';
require_once __DIR__ . '/integrations/IntegrationCaseDiscovery.php';
require_once __DIR__ . '/integrations/IntegrationOutbound.php';
require_once __DIR__ . '/integrations/register-adapters.php';
require_once __DIR__ . '/integrations/dscore/DsCoreAuthService.php';
require_once __DIR__ . '/integrations/dscore/DsCoreScanSync.php';
require_once __DIR__ . '/integrations/medit/MeditAuthService.php';
require_once __DIR__ . '/integrations/medit/MeditScanSync.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

requireQueueWorkerToken();

if (!isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database not available']);
    exit;
}

if (!isFeatureEnabled('SHOW_PMS_INTEGRATIONS')) {
    http_response_code(503);
    echo json_encode(['success' => false, 'message' => 'PMS integrations are disabled']);
    exit;
}

$BATCH_SIZE = (int)(getEnvVar('INTEGRATION_EVENT_WORKER_BATCH_SIZE') ?? 25);
$BATCH_SIZE = max(1, min(200, $BATCH_SIZE));

try {
    $summary = IntegrationEvents::processDue($pdo, $BATCH_SIZE);

    try {
        $pdo->query('SELECT 1 FROM marketing_sync_queue LIMIT 1');
        require __DIR__ . '/marketing/sync-worker.php';
    } catch (Throwable $syncErr) { /* unmigrated or sync failure - jobs stay queued */ }
    // Phase 2: the same invocation drains the outbound queue (writes stay
    // impossible until PMS_OUTBOUND_SYNC + per-connection opt-in are both
    // on, so this is inert until explicitly enabled).
    $outbound = IntegrationOutbound::processDue($pdo, $BATCH_SIZE);

    // Remote subscription health verification: read-only GET
    // /subscriptions per active Open Dental connection, interval-gated
    // (default 15 min) and per-connection locked inside IntegrationHealth.
    // Failures here never break the event batch.
    $health = null;
    try {
        $health = IntegrationHealth::processDue($pdo);
    } catch (Throwable $e) {
        error_log('[integration-event-worker] Integration health pass failed: ' . $e->getMessage());
        $health = ['error' => true];
    }

    // Daily Open Dental deletion reconciliation: strict upstream existence
    // checks with multi-confirmation gating, backstopping LabCaseDeleted
    // watch gaps. Interval-gated per connection and per-connection locked;
    // one unavailable practice cannot disrupt another. Gated by
    // OD_DELETE_RECONCILE so it is inert until explicitly enabled.
    $reconcile = null;
    if (isFeatureEnabled('OD_DELETE_RECONCILE')) {
        try {
            $reconcile = IntegrationDeleteReconcile::processDue($pdo);
        } catch (Throwable $e) {
            error_log('[integration-event-worker] Deletion reconciliation pass failed: ' . $e->getMessage());
            $reconcile = ['error' => true];
        }
    }

    $caseReconcile = null;
    if (isFeatureEnabled('INTEGRATION_CASE_RECONCILE')) {
        try {
            $caseReconcile = IntegrationCaseReconcile::processDue($pdo);
        } catch (Throwable $e) {
            error_log('[integration-event-worker] Case reconciliation pass failed: ' . $e->getMessage());
            $caseReconcile = ['error' => true];
        }
    }

    $caseDiscovery = null;
    if (isFeatureEnabled('INTEGRATION_CASE_DISCOVERY')) {
        try {
            $caseDiscovery = IntegrationCaseDiscovery::processDue($pdo);
        } catch (Throwable $e) {
            error_log('[integration-event-worker] Case discovery pass failed: ' . $e->getMessage());
            $caseDiscovery = ['error' => true];
        }
    }

    // DS Core token maintenance: refresh access tokens entering the safety
    // margin even when no scan activity is happening. Behind the same
    // per-minute schedule; gated by DS_CORE_CONNECT so it is inert until
    // the feature ships. Failures here never break the event batch.
    $dscore = null;
    if (isFeatureEnabled('DS_CORE_CONNECT')) {
        try {
            $dscore = (new DsCoreAuthService())->refreshDueConnections($pdo);
        } catch (Throwable $e) {
            error_log('[integration-event-worker] DS Core refresh pass failed: ' . $e->getMessage());
            $dscore = ['error' => true];
        }
    }

    // DS Core scan polling: discovers digital impressions through the
    // read-only connector. Same per-minute schedule; additionally gated
    // by SCANNER_INBOX so the inbox pipeline is only fed when it is on.
    // Locked per connection, so overlapping invocations converge.
    $dscoreScans = null;
    if (isFeatureEnabled('DS_CORE_CONNECT')) {
        try {
            $dscoreScans = (new DsCoreScanSync())->processDue($pdo);
        } catch (Throwable $e) {
            error_log('[integration-event-worker] DS Core scan sync failed: ' . $e->getMessage());
            $dscoreScans = ['error' => true];
        }
    }

    // Medit Link token maintenance + scan polling + webhook drain: the
    // same per-minute schedule, gated by MEDIT_CONNECT so it is inert
    // until the staging feature is explicitly enabled. Per-connection
    // allowlist + environment checks live inside the services.
    $medit = null;
    $meditScans = null;
    if (isFeatureEnabled('MEDIT_CONNECT')) {
        try {
            $medit = (new MeditAuthService())->refreshDueConnections($pdo);
        } catch (Throwable $e) {
            error_log('[integration-event-worker] Medit refresh pass failed: ' . $e->getMessage());
            $medit = ['error' => true];
        }
        try {
            $meditScans = (new MeditScanSync())->processDue($pdo);
        } catch (Throwable $e) {
            error_log('[integration-event-worker] Medit scan sync failed: ' . $e->getMessage());
            $meditScans = ['error' => true];
        }
    }

    $out = ['success' => true, 'totals' => $summary, 'outbound' => $outbound];
    if ($health !== null) {
        $out['health'] = $health;
    }
    if ($reconcile !== null) {
        $out['delete_reconcile'] = $reconcile;
    }
    if ($caseReconcile !== null) {
        $out['case_reconcile'] = $caseReconcile;
    }
    if ($caseDiscovery !== null) {
        $out['case_discovery'] = $caseDiscovery;
    }
    if ($dscore !== null) {
        $out['dscore'] = $dscore;
    }
    if ($dscoreScans !== null) {
        $out['dscore_scans'] = $dscoreScans;
    }
    if ($medit !== null) {
        $out['medit'] = $medit;
    }
    if ($meditScans !== null) {
        $out['medit_scans'] = $meditScans;
    }
    echo json_encode($out);
} catch (Throwable $e) {
    error_log('[integration-event-worker] Batch error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Batch processing failed']);
}
