<?php
/**
 * Practice-scoped subscription access tests for api/subscription-access.php
 * and api/subscription-owner.php.
 *
 * Covers the member-vs-owner entitlement model:
 *   - the resolved subscription belongs to the practice OWNER, so every
 *     member of a subscribed/exempt practice shares its access state
 *   - billing bypass is evaluated on the owner's account, so staff of a
 *     bypassed practice are not gated by a missing subscriptions row
 *   - a missing owner subscription row still resolves to 'none' (read-only)
 *     for non-exempt practices - fail-closed, not a bypass
 *   - owner resolution falls back to practices.created_by when no
 *     is_owner = 1 membership row exists (legacy practices)
 *
 * Runs against a fake PDO - no database required.
 */
if (PHP_SAPI !== 'cli') {
    exit;
}

require_once __DIR__ . '/../api/appConfig.php';
require_once __DIR__ . '/../api/billing-bypass.php';
require_once __DIR__ . '/../api/subscription-owner.php';
require_once __DIR__ . '/../api/subscription-access.php';

$passed = 0;
$failed = 0;
function check($cond, $label) {
    global $passed, $failed;
    if ($cond) { $passed++; echo "PASS  $label\n"; }
    else { $failed++; echo "FAIL  $label\n"; }
}

class FakeStmt {
    private $sql;
    private $scenario;
    public function __construct($sql, $scenario) { $this->sql = $sql; $this->scenario = $scenario; }
    #[ReturnTypeWillChange]
    public function execute($params = []) { return true; }
    #[ReturnTypeWillChange]
    public function fetch($mode = null) {
        if (strpos($this->sql, 'FROM subscriptions') !== false) {
            return $this->scenario['subscription'] ?? false;
        }
        return false;
    }
    #[ReturnTypeWillChange]
    public function fetchColumn($col = 0) {
        if (strpos($this->sql, 'FROM practice_users') !== false && strpos($this->sql, 'is_owner = 1') !== false) {
            return $this->scenario['owner_user_id'] ?? false;
        }
        if (strpos($this->sql, 'created_by FROM practices') !== false || strpos($this->sql, 'SELECT created_by') !== false) {
            return array_key_exists('created_by', $this->scenario) ? $this->scenario['created_by'] : false;
        }
        if (strpos($this->sql, 'SELECT email FROM users') !== false) {
            return $this->scenario['owner_email'] ?? false;
        }
        return false;
    }
}

class FakePDO extends PDO {
    public $scenario;
    public function __construct(array $scenario) { $this->scenario = $scenario; }
    #[ReturnTypeWillChange]
    public function prepare($query, $options = []) { return new FakeStmt($query, $this->scenario); }
    #[ReturnTypeWillChange]
    public function inTransaction() { return false; }
    #[ReturnTypeWillChange]
    public function exec($statement) { return 0; }
}

$ACTIVE_SUB = [
    'status' => 'active', 'trial_ends_at' => null,
    'stripe_subscription_id' => 'sub_123', 'stripe_customer_id' => 'cus_123',
    'current_period_ends_at' => '2027-01-01 00:00:00', 'cancel_at_period_end' => 0,
    'plan' => 'control', 'billing_interval' => 'month',
];
$TRIALING_SUB = [
    'status' => 'trialing', 'trial_ends_at' => date('Y-m-d H:i:s', time() + 86400 * 30),
    'stripe_subscription_id' => null, 'stripe_customer_id' => null,
    'current_period_ends_at' => null, 'cancel_at_period_end' => 0,
    'plan' => null, 'billing_interval' => null,
];
$EXPIRED_TRIAL_SUB = [
    'status' => 'trialing', 'trial_ends_at' => '2020-01-01 00:00:00',
    'stripe_subscription_id' => null, 'stripe_customer_id' => null,
    'current_period_ends_at' => null, 'cancel_at_period_end' => 0,
    'plan' => null, 'billing_interval' => null,
];
$CANCELED_SUB = [
    'status' => 'canceled', 'trial_ends_at' => null,
    'stripe_subscription_id' => 'sub_x', 'stripe_customer_id' => 'cus_x',
    'current_period_ends_at' => null, 'cancel_at_period_end' => 0,
    'plan' => 'control', 'billing_interval' => 'month',
];

// A billing-bypass-pattern owner email (see BILLING_BYPASS_PATTERNS).
$BYPASS_EMAIL = 'owner@verrillo.example';
$PLAIN_EMAIL  = 'owner@regular-dental.example';

// ── 1. Owner with active subscription: full access (member inherits) ────────
$pdo = new FakePDO(['owner_user_id' => 10, 'owner_email' => $PLAIN_EMAIL, 'subscription' => $ACTIVE_SUB]);
$access = getPracticeSubscriptionAccess($pdo, 100);
check($access !== null && $access['status'] === 'active' && $access['full_access'] === true,
    'active owner subscription grants full_access to the practice');

// ── 2. THE BUG: bypassed owner with NO subscriptions row ────────────────────
// Before the fix this returned status 'none' -> "No active subscription
// found" for every member while the bypassed owner never hit the check.
$pdo = new FakePDO(['owner_user_id' => 10, 'owner_email' => $BYPASS_EMAIL, 'subscription' => null]);
$access = getPracticeSubscriptionAccess($pdo, 100);
check($access !== null && $access['full_access'] === true,
    'bypassed owner with no subscription row grants full_access to members');
check($access['subscription_plan'] === 'control',
    'bypassed owner without a plan resolves as control tier');

// ── 3. Bypassed owner whose real row is canceled still grants access ────────
$pdo = new FakePDO(['owner_user_id' => 10, 'owner_email' => $BYPASS_EMAIL, 'subscription' => $CANCELED_SUB]);
$access = getPracticeSubscriptionAccess($pdo, 100);
check($access !== null && $access['full_access'] === true,
    'bypassed owner overrides canceled subscription row');
check($access['subscription_plan'] === 'control',
    'bypassed owner keeps the row plan when present');

// ── 4. Non-bypassed owner with NO subscriptions row: fail closed ────────────
$pdo = new FakePDO(['owner_user_id' => 10, 'owner_email' => $PLAIN_EMAIL, 'subscription' => null]);
$access = getPracticeSubscriptionAccess($pdo, 100);
check($access !== null && $access['status'] === 'none' && $access['full_access'] === false && $access['read_only'] === true,
    'non-bypassed owner without subscription row stays read-only (no bypass)');
check(strpos($access['access_message'], 'No active subscription') !== false,
    'none status emits the no_subscription message');

// ── 5. Owner with expired trial, no Stripe sub: read-only for everyone ──────
$pdo = new FakePDO(['owner_user_id' => 10, 'owner_email' => $PLAIN_EMAIL, 'subscription' => $EXPIRED_TRIAL_SUB]);
$access = getPracticeSubscriptionAccess($pdo, 100);
check($access !== null && $access['status'] === 'trial_expired' && !$access['full_access'],
    'expired practice trial blocks writes for all members');

// ── 6. Owner canceled: read-only ────────────────────────────────────────────
$pdo = new FakePDO(['owner_user_id' => 10, 'owner_email' => $PLAIN_EMAIL, 'subscription' => $CANCELED_SUB]);
$access = getPracticeSubscriptionAccess($pdo, 100);
check($access !== null && $access['status'] === 'canceled' && !$access['full_access'],
    'canceled subscription blocks writes for all members');

// ── 7. Owner resolution fallback: no is_owner row, created_by set ───────────
$pdo = new FakePDO(['owner_user_id' => false, 'created_by' => 42]);
check(getSubscriptionOwnerUserId($pdo, 100) === 42,
    'owner resolution falls back to practices.created_by');
$pdo = new FakePDO(['owner_user_id' => false, 'created_by' => 42, 'owner_email' => $PLAIN_EMAIL, 'subscription' => $ACTIVE_SUB]);
$access = getPracticeSubscriptionAccess($pdo, 100);
check($access !== null && $access['full_access'] === true,
    'legacy practice with only created_by still resolves owner subscription');

// ── 8. No owner at all: null (caller denies with generic message) ───────────
$pdo = new FakePDO(['owner_user_id' => false, 'created_by' => null]);
check(getSubscriptionOwnerUserId($pdo, 100) === null,
    'no is_owner row and no created_by resolves to null');
check(getPracticeSubscriptionAccess($pdo, 100) === null,
    'unresolvable owner returns null access');

// ── 9. hasControlAccess: practice-scoped + bypass behaviors ─────────────────
$activePdo   = new FakePDO(['owner_user_id' => 10, 'owner_email' => $PLAIN_EMAIL, 'subscription' => $ACTIVE_SUB]);
$nonePdo     = new FakePDO(['owner_user_id' => 10, 'owner_email' => $PLAIN_EMAIL, 'subscription' => null]);
$bypassedPdo = new FakePDO(['owner_user_id' => 10, 'owner_email' => $BYPASS_EMAIL, 'subscription' => null]);

check(hasControlAccess($activePdo, 100, 'staff@regular-dental.example') === true,
    'member of Control practice passes hasControlAccess');
check(hasControlAccess($nonePdo, 100, 'staff@regular-dental.example') === false,
    'member of unsubscribed practice fails hasControlAccess');
check(hasControlAccess($bypassedPdo, 100, 'staff@regular-dental.example') === true,
    'member of bypassed-owner practice passes hasControlAccess via owner');
check(hasControlAccess($nonePdo, 100, 'staff@verrillo.example') === true,
    'personally-bypassed member still passes via their own email');

// ── 10. BILLING_ENABLED=false: unconditional full access ────────────────────
// The application reads getenv() FIRST and only falls back to $_ENV - a real
// exported variable is authoritative by design. Manipulating $_ENV alone
// therefore cannot test the disabled path in any environment (like CI) where
// the variable is genuinely exported; the override must go through putenv.
$prevPutenv = getenv('BILLING_ENABLED');
$prevEnv = $_ENV['BILLING_ENABLED'] ?? null;
putenv('BILLING_ENABLED=false');
$_ENV['BILLING_ENABLED'] = 'false';
$pdo = new FakePDO(['owner_user_id' => 10, 'owner_email' => $PLAIN_EMAIL, 'subscription' => null]);
$access = getPracticeSubscriptionAccess($pdo, 100);
check($access !== null && $access['full_access'] === true,
    'billing disabled grants full access regardless of subscription row');
if ($prevPutenv === false) { putenv('BILLING_ENABLED'); } else { putenv('BILLING_ENABLED=' . $prevPutenv); }
if ($prevEnv === null) { unset($_ENV['BILLING_ENABLED']); } else { $_ENV['BILLING_ENABLED'] = $prevEnv; }

echo "\n{$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
