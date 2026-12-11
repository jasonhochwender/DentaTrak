<?php
/**
 * Feature Flags
 * Controls feature visibility based on environment variables
 */

// Default feature states
$FEATURE_DEFAULTS = [
    'BILLING_ENABLED' => true,     // Master billing feature flag — false = billing completely disabled.
                                    // Set BILLING_ENABLED=true in .env (local) or Cloud Run env vars (prod)
                                    // only after Stripe is fully configured.
    'SHOW_BILLING' => true,
    'SHOW_NOTIFICATIONS' => true,  // Off globally until Phase 3 rollout approval
    'SHOW_AT_RISK' => false,
    'SHOW_COMMENTS' => true,
    'SHOW_REVISION_HISTORY' => true,   // Per-user "Show case history tab"
                                       // preference still controls visibility;
                                       // env var remains the global kill switch.
    'SHOW_ACTIVITY_TIMELINE' => false,
    'SHOW_AI_CHAT' => false,
    'SHOW_IN_STATUS' => false,
    'SHOW_DEV_TOOLS' => false,
    'MARKETING_OUTREACH' => false, // Marketing Administration: Platform
                                   // Administration > Marketing Outreach
                                   // interface (review prospects, generate,
                                   // edit, prepare, approve). Grants NO
                                   // ability to deliver email.
                                   // Enable via env var only.
    'MARKETING_CRM_READS' => false, // Marketing Outreach CRM (Phase 2):
                                     // serve prospect reads from the
                                     // marketing_contacts/marketing_orgs
                                     // MySQL tables instead of the Google
                                     // Sheet. Grants NO sending ability;
                                     // send-time sheet pre-checks are
                                     // unchanged. Enable via env var only
                                     // after the Phase 1 import +
                                     // reconciliation are verified in the
                                     // target environment.
    'MARKETING_SENDING' => false,  // Marketing Sending: whether marketing
                                   // email may be delivered at all. Read
                                   // from the environment only by
                                   // MarketingSendingPolicy (no session
                                   // override). Recipients must also match
                                   // MARKETING_SEND_ALLOWLIST; unset/empty
                                   // allowlist permits nobody, "*" permits
                                   // real prospects. Transactional email
                                   // is unaffected.
    'SHOW_REVISION_COUNT' => true,
    'SHOW_GOOGLE_DRIVE_BACKUP' => false,
    'DATA_EXPORT_V2' => false,    // Async practice-data export pipeline
                                  // (api/data-export-v2.php + export-worker).
                                  // Off by default; enable per environment
                                  // only after verification. The legacy
                                  // synchronous api/data-export.php is
                                  // unaffected either way.
    'SHOW_TOUR' => false,
    'SHOW_LAB_INSIGHTS' => true,   // Lab Insights foundation (assignment-history
                                    // tracking, Lab designation on users/labels).
                                    // Must remain OFF until analytics/UI are built
                                    // and explicitly approved for rollout.
    'SHOW_CASE_DOWNLOAD_ALL' => true, // Bulk case attachment ZIP download.
                                       // Default false until controlled rollout.
    'SHOW_PMS_INTEGRATIONS' => false, // PMS integration surface (connections,
                                       // credentials, mappings, sync runs,
                                       // events, guided Open Dental onboarding).
                                       // Must remain OFF until the first
                                       // integration is end-to-end approved.
    'PMS_OUTBOUND_SYNC' => true,      // Two-way PMS sync (GA): DentaTrak-
                                       // originated changes pushed to the PMS
                                       // via integration_outbound_events.
                                       // GA default ON - every connection
                                       // still requires an admin's explicit
                                       // opt-in (config_json.outbound.enabled)
                                       // plus timezone + field map, so no
                                       // practice writes until it enables
                                       // two-way sync in Settings. Env
                                       // override remains the global kill
                                       // switch (PMS_OUTBOUND_SYNC=false).
    'SCANNER_INBOX' => false,         // Incoming-scans inbox + link/create/
                                       // dismiss/retry API and UI. OFF by
                                       // default: enforced server-side on
                                       // every endpoint, not just by hiding
                                       // navigation. Independent of the
                                       // informational Settings > Integrations
                                       // "Coming soon" scanner cards (those
                                       // follow SHOW_PMS_INTEGRATIONS).
    'SCANNER_SIMULATOR' => false,     // Dev/test-only simulated scanner
                                       // connector. Requires BOTH this flag
                                       // AND a non-production environment -
                                       // SimulatedScannerConnector refuses to
                                       // run in production regardless.
    'DS_CORE_CONNECT' => false,        // DS Core (Primescan) OAuth connection
                                       // flow: api/dscore-auth.php + token
                                       // refresh in the queue worker. OFF by
                                       // default - the DS Core developer
                                       // portal registration and sandbox
                                       // Client ID are still pending
                                       // approval, so the flow cannot be
                                       // completed yet anyway.
    'MEDIT_CONNECT' => false,          // Medit Link OAuth connection flow
                                       // (api/medit-auth.php + callback +
                                       // scan sync + webhook receiver in
                                       // the queue worker). OFF by default;
                                       // additionally gated by
                                       // MEDIT_ALLOWED_PRACTICES so only
                                       // designated staging test practices
                                       // can ever connect. Staging-only
                                       // until live OAuth is verified.
    'OD_DELETE_RECONCILE' => true,     // Daily Open Dental deletion
                                       // reconciliation sweep
                                       // (IntegrationDeleteReconcile) inside
                                       // the queue worker. The strict positive
                                       // control, spaced 404 confirmation and
                                       // mass-missing guard remain mandatory;
                                       // env false is the operational kill switch.
    'INTEGRATION_CASE_RECONCILE' => true, // Bounded periodic re-fetch of existing
                                       // Open Dental case mappings, covering
                                       // missed case/appointment updates without
                                       // enumerating historical unmapped cases.
    'INTEGRATION_CASE_DISCOVERY' => true, // Bounded durable post-activation
                                       // discovery scan for new cases whose
                                       // initial webhooks were never received.
                                       // Strictly limited to upstream creation
                                       // at/after connection activation.

    // ---- Public landing-page section visibility (index.php only) ----
    // These gate PRESENTATION of marketing sections. All markup, styles,
    // and JS remain in the codebase; set the env var to true to restore a
    // section without code changes. They never affect the authenticated app.
    'LANDING_SHOW_WALKTHROUGH' => false,   // 7-step interactive "How DentaTrak
                                           // Works" walkthrough (currently
                                           // replaced by the overview video)
    'LANDING_SHOW_ATTENTION' => false,     // "Keep every case on track"
                                           // status-indicator board
    'LANDING_SHOW_COLLABORATION' => false, // Practice & lab collaboration
    'LANDING_SHOW_INSIGHTS' => false,      // Practice & Lab Insights
                                           // marketing section (the hero
                                           // case-board Insights demo is
                                           // unaffected)
    'LANDING_SHOW_ASK' => false,           // In-Product Assistant
                                           // (Ask DentaTrak) section
    'LANDING_SHOW_PMS' => false,           // Integrations (PMS/scanner)
                                           // section
    'LANDING_SHOW_TESTIMONIALS' => false,  // Customer testimonials sourced
                                           // from approved+published survey
                                           // testimonials (also requires
                                           // CUSTOMER_FEEDBACK)
];

/**
 * Check if a feature is enabled
 *
 * @param string $featureName The feature flag name
 * @return bool True if feature is enabled
 */
function isFeatureEnabled($featureName) {
    global $FEATURE_DEFAULTS, $appConfig;

    // Check environment variable (process env, Dotenv-populated $_ENV, $_SERVER)
    $envValue = getEnvVar($featureName);
    if ($envValue !== null && $envValue !== '') {
        return filter_var($envValue, FILTER_VALIDATE_BOOLEAN);
    }

    // SHOW_DEV_TOOLS has environment-specific defaults:
    // - Local development (MAMP/localhost): visible by default
    // - Cloud Run / production: hidden by default
    if ($featureName === 'SHOW_DEV_TOOLS') {
        // Prefer the environment-derived value already computed by appConfig
        if (isset($appConfig) && is_array($appConfig) && array_key_exists('show_dev_tools', $appConfig)) {
            return (bool) $appConfig['show_dev_tools'];
        }

        // Cloud Run = production = hidden
        if (getEnvVar('K_SERVICE')) {
            return false;
        }

        // Local development heuristic
        $host = strtolower($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost');
        $hostWithoutPort = explode(':', $host)[0];
        $localHosts = ['localhost', '127.0.0.1', '[::1]'];
        if (in_array($hostWithoutPort, $localHosts, true) || str_ends_with($hostWithoutPort, '.localhost')) {
            return true;
        }

        return false;
    }

    // In local/test environments, allow a session-level override for
    // test fixtures.  This is never available in Cloud Run because the
    // override is keyed to a trusted server-side environment indicator,
    // not a user-controlled HTTP_HOST.
    if (in_array($featureName, ['SHOW_NOTIFICATIONS', 'MARKETING_OUTREACH', 'MARKETING_CRM_READS'], true) && session_status() === PHP_SESSION_ACTIVE) {
        $currentEnv = $appConfig['current_environment'] ?? 'production';
        $isTestMode = in_array($currentEnv, ['development', 'test', 'local'], true)
            || getEnvVar('DENTATRAK_TEST_MODE', 'false') === 'true';
        if ($isTestMode && isset($_SESSION[$featureName])) {
            return (bool)$_SESSION[$featureName];
        }
    }

    // Return default value
    return $FEATURE_DEFAULTS[$featureName] ?? false;
}

/**
 * Get all feature flags as JSON for JavaScript
 *
 * @return string JSON-encoded feature flags
 */
function getFeatureFlagsJson() {
    global $FEATURE_DEFAULTS;

    $flags = [];
    foreach ($FEATURE_DEFAULTS as $name => $default) {
        $flags[$name] = isFeatureEnabled($name);
    }

    return json_encode($flags);
}
