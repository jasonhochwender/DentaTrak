<?php
namespace NotificationDestinationTest;

if (PHP_SAPI !== 'cli') {
    exit;
}

function functionSource($source, $name) {
    $tokens = token_get_all($source);
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
            continue;
        }
        $j = $i + 1;
        while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
            $j++;
        }
        if (!is_array($tokens[$j]) || $tokens[$j][1] !== $name) {
            continue;
        }
        $result = '';
        $depth = 0;
        $opened = false;
        for (; $i < $count; $i++) {
            $token = $tokens[$i];
            $result .= is_array($token) ? $token[1] : $token;
            if ($token === '{') {
                $depth++;
                $opened = true;
            } elseif ($token === '}') {
                $depth--;
                if ($opened && $depth === 0) {
                    return $result;
                }
            }
        }
    }
    throw new \RuntimeException('Function not found: ' . $name);
}

class FakePDO extends \PDO {
    public array $scenario = [];
    public array $queries = [];
    public array $executions = [];
    public function __construct() {}
    public function prepare(string $query, array $options = []): \PDOStatement|false {
        $this->queries[] = $query;
        return new FakeStatement($this, $query);
    }
}

class FakeStatement extends \PDOStatement {
    private FakePDO $database;
    private string $sql;
    private array $params = [];
    public function __construct(FakePDO $database, string $sql) {
        $this->database = $database;
        $this->sql = $sql;
    }
    public function execute(?array $params = null): bool {
        $this->params = $params ?? [];
        $this->database->executions[] = ['sql' => $this->sql, 'params' => $this->params];
        return true;
    }
    private function parameter($name) {
        return $this->params[$name] ?? $this->params[':' . $name] ?? null;
    }
    private function membership(): bool {
        $s = $this->database->scenario;
        return $s['membership'] && $s['active_user'] && $s['active_practice'] !== false
            && (int)$this->parameter('user_id') === 7
            && (int)$this->parameter('practice_id') === (int)$s['notification']['practice_id'];
    }
    public function fetch(int $mode = \PDO::FETCH_DEFAULT, int $cursorOrientation = \PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed {
        $s = $this->database->scenario;
        if (str_contains($this->sql, 'FROM user_notifications')) {
            if (!$s['notification'] || (int)$this->parameter('id') !== (int)$s['notification']['id']) {
                return false;
            }
            $row = $s['notification'];
            $event = $s['event'];
            $joined = str_contains($this->sql, 'LEFT JOIN notification_events') && $event
                && (int)$event['id'] === (int)($row['event_id'] ?? 0)
                && (int)$event['practice_id'] === (int)$row['practice_id'];
            $row['event_type'] = $joined ? $event['event_type'] : null;
            $row['event_categories'] = $joined ? $event['event_categories'] : null;
            return $row;
        }
        if (str_contains($this->sql, 'FROM cases_cache')) {
            $case = $s['case'];
            return $case && $this->parameter('case_id') === $case['case_id']
                && (int)$this->parameter('practice_id') === (int)$case['practice_id'] ? $case : false;
        }
        if (str_contains($this->sql, 'FROM practice_users pu')) {
            return $this->membership() ? $s['permissions'] : false;
        }
        throw new \RuntimeException('Unexpected fetch: ' . $this->sql);
    }
    public function fetchColumn(int $column = 0): mixed {
        $s = $this->database->scenario;
        if (str_contains($this->sql, 'FROM practice_users pu')) {
            return $this->membership() ? 1 : false;
        }
        if (str_contains($this->sql, 'SELECT email FROM users')) {
            return (int)$this->parameter('id') === 7 ? $s['email'] : false;
        }
        if (str_contains($this->sql, 'FROM practice_assignment_labels l')) {
            return $s['label_member'] && (int)$this->parameter('practice_id') === 42
                && (int)$this->parameter('user_id') === 7 && $this->parameter('label') === 'lab team';
        }
        throw new \RuntimeException('Unexpected fetchColumn: ' . $this->sql);
    }
}

$destinationSource = file_get_contents(__DIR__ . '/../api/notification-destination.php');
$getCaseSource = file_get_contents(__DIR__ . '/../api/get-case.php');
$securitySource = file_get_contents(__DIR__ . '/../api/practice-security.php');
foreach (['getUserPracticePermissions', 'canEditCases', 'canUserAccessCase', 'getUserEmail'] as $name) {
    eval('namespace NotificationDestinationTest; use PDO; use PDOException;' . functionSource($securitySource, $name));
}
eval('namespace NotificationDestinationTest; use PDO;' . functionSource($destinationSource, 'resolveNotificationDestination'));

$pdo = new FakePDO();
$passed = 0;
$failed = 0;
function check($condition, $name) {
    $GLOBALS[$condition ? 'passed' : 'failed']++;
    echo ($condition ? 'PASS: ' : 'FAIL: ') . $name . "\n";
}
function resetScenario($changes = []) {
    global $pdo;
    $_SESSION = ['db_user_id' => 7, 'current_practice_id' => 42];
    $pdo->queries = [];
    $pdo->executions = [];
    $pdo->scenario = array_replace_recursive([
        'notification' => ['id' => 101, 'user_id' => 7, 'practice_id' => 42, 'case_id' => 'case-a',
            'notification_type' => 'mention', 'comment_id' => '23', 'metadata_json' => '{"comment_id":99}', 'event_id' => 8],
        'event' => ['id' => 8, 'practice_id' => 42, 'event_type' => 'mention', 'event_categories' => '["mention"]'],
        'case' => ['case_id' => 'case-a', 'practice_id' => 42, 'assigned_to' => 'person@example.test', 'archived' => 0],
        'membership' => true, 'active_user' => true, 'active_practice' => true,
        'permissions' => ['role' => 'user', 'is_owner' => 0, 'is_lab' => 0, 'limited_visibility' => 1,
            'can_view_analytics' => 1, 'can_edit_cases' => 1],
        'email' => ' Person@Example.Test ', 'label_member' => false,
    ], $changes);
}
function checkDenied($code, $name) {
    $result = resolveNotificationDestination(101);
    check($result['success'] === false && ($result['code'] ?? null) === $code, $name);
    check(!array_key_exists('type', $result) && !array_key_exists('categories', $result)
        && !array_key_exists('comment_id', $result), $name . ' exposes no routing metadata');
}

resetScenario();
$result = resolveNotificationDestination(101);
check($result['success'] === true && $result['case_id'] === 'case-a' && $result['notification_id'] === 101, 'own mention resolves authorized case');
check(($result['type'] ?? null) === 'mention' && ($result['categories'] ?? null) === ['mention'], 'own mention includes routing type and categories');
check(($result['comment_id'] ?? null) === 23, 'row comment ID wins over metadata and is an integer');
check($result['is_archived'] === false, 'active case keeps archive flag false');
$sql = $pdo->queries[0];
check((bool)preg_match('/SELECT\s+n\.id,\s*n\.user_id,\s*n\.practice_id,\s*n\.case_id/s', $sql), 'notification fields use qualified ownership columns');
check(str_contains($sql, 'n.notification_type') && str_contains($sql, 'n.comment_id') && str_contains($sql, 'n.metadata_json'), 'query selects routing source fields');
check((bool)preg_match('/LEFT JOIN notification_events e ON n\.event_id = e\.id\s+AND e\.practice_id = n\.practice_id/s', $sql), 'optional event join is scoped to notification practice');
$membershipSql = $pdo->queries[1];
check(str_contains($membershipSql, 'JOIN users u ON u.id = pu.user_id')
    && str_contains($membershipSql, 'JOIN practices p ON p.id = pu.practice_id')
    && str_contains($membershipSql, 'u.is_active = 1')
    && str_contains($membershipSql, '(p.is_active = 1 OR p.is_active IS NULL)'), 'resolver retains active membership SQL');
check(str_contains($pdo->queries[2], 'case_id = :case_id AND practice_id = :practice_id'), 'case lookup remains practice-scoped');

foreach (['file_added', 'file_deleted', 'notes_changed', 'status_changed', 'case_created'] as $type) {
    resetScenario(['notification' => ['notification_type' => 'case_updated', 'comment_id' => null, 'metadata_json' => null],
        'event' => ['event_type' => $type, 'event_categories' => json_encode([$type])]]);
    $result = resolveNotificationDestination(101);
    check($result['success'] && ($result['type'] ?? null) === $type && ($result['categories'] ?? null) === [$type], $type . ' uses event routing fields');
    check(array_key_exists('comment_id', $result) && $result['comment_id'] === null, $type . ' has no comment destination');
}
resetScenario(['event' => null, 'notification' => ['comment_id' => null, 'metadata_json' => '{"comment_id":"34"}']]);
$result = resolveNotificationDestination(101);
check($result['success'] && ($result['type'] ?? null) === 'mention' && ($result['categories'] ?? null) === [], 'legacy notification without event retains type and empty categories');
check(($result['comment_id'] ?? null) === 34, 'metadata supplies sanitized positive comment ID');
foreach (['{broken', 'null', '42', '"text"', '[]', '{"comment_id":-3}', '{"comment_id":0}', '{"comment_id":"12x"}', '{"comment_id":2.5}', '{"comment_id":true}', '{"comment_id":[]}', '{"comment_id":"999999999999999999999999"}'] as $metadata) {
    resetScenario(['notification' => ['comment_id' => null, 'metadata_json' => $metadata], 'event' => ['event_categories' => 'invalid']]);
    $result = resolveNotificationDestination(101);
    check($result['success'] && array_key_exists('comment_id', $result) && $result['comment_id'] === null
        && ($result['categories'] ?? null) === [], 'invalid metadata safely defaults: ' . $metadata);
}
foreach (['null', '42', '"mention"', '{}'] as $categories) {
    resetScenario(['event' => ['event_categories' => $categories]]);
    check((resolveNotificationDestination(101)['categories'] ?? null) === [], 'invalid or empty categories default: ' . $categories);
}
resetScenario(['event' => ['practice_id' => 99, 'event_type' => 'file_added']]);
$result = resolveNotificationDestination(101);
check($result['success'] && ($result['type'] ?? null) === 'mention' && ($result['categories'] ?? null) === [], 'foreign-practice event cannot supply routing metadata');
resetScenario(['notification' => ['case_id' => null]]);
checkDenied('unavailable', 'non-case notification is unavailable');
resetScenario(['notification' => ['user_id' => 8]]);
checkDenied('unauthorized', 'other user notification rejected');
check(count($pdo->queries) === 1, 'ownership rejection happens before membership or case loading');
resetScenario(['notification' => false]);
checkDenied('unauthorized', 'missing notification rejected');
foreach (['membership' => false, 'active_user' => false, 'active_practice' => false] as $key => $value) {
    resetScenario([$key => $value]);
    checkDenied('unavailable', $key . ' inactive or absent rejected');
    check(count($pdo->queries) === 2, $key . ' rejection occurs before loading case');
}
resetScenario(['active_practice' => null]);
check(resolveNotificationDestination(101)['success'] === true, 'legacy NULL-active practice remains supported');
resetScenario();
$_SESSION['current_practice_id'] = 99;
checkDenied('practice_mismatch', 'cross-practice notification requires switch, never success');
check(count($pdo->queries) === 2, 'practice mismatch occurs before case loading');
$result = resolveNotificationDestination(101);
check($result['practice_id'] === 42 && $result['case_id'] === 'case-a' && $result['notification_id'] === 101, 'practice mismatch retains safe switch payload');
resetScenario(['case' => ['practice_id' => 99]]);
checkDenied('unavailable', 'foreign-practice case unavailable');
resetScenario(['case' => false]);
checkDenied('unavailable', 'deleted case unavailable');
resetScenario(['case' => ['assigned_to' => 'other@example.test']]);
checkDenied('unavailable', 'same-practice assigned-only user denied unassigned case');
resetScenario(['case' => ['assigned_to' => '']]);
checkDenied('unavailable', 'same-practice assigned-only user denied empty assignment');
resetScenario(['case' => ['assigned_to' => 'Lab Team'], 'label_member' => true]);
check(resolveNotificationDestination(101)['success'] === true, 'real case-access helper accepts assigned label recipient');
resetScenario(['permissions' => ['limited_visibility' => 0], 'case' => ['assigned_to' => 'other@example.test']]);
check(resolveNotificationDestination(101)['success'] === true, 'unlimited member retains practice-wide visibility');
resetScenario(['case' => ['archived' => 1]]);
$result = resolveNotificationDestination(101);
check($result['success'] && $result['is_archived'] === true, 'authorized archived case retains archived flow');
resetScenario(['case' => ['archived' => 1, 'assigned_to' => 'other@example.test']]);
checkDenied('unavailable', 'archive does not bypass assignment restriction');
resetScenario();
unset($_SESSION['db_user_id']);
checkDenied('logged_out', 'logged-out user rejected');

$post = strpos($destinationSource, "if (\$_SERVER['REQUEST_METHOD'] !== 'POST')");
$csrf = strpos($destinationSource, 'requireCsrfToken();');
$input = strpos($destinationSource, "file_get_contents('php://input')");
$dispatch = strpos($destinationSource, 'echo json_encode(resolveNotificationDestination($notificationId));');
check($post !== false && $csrf !== false && $input !== false && $dispatch !== false && $post < $csrf && $csrf < $input && $input < $dispatch, 'POST and CSRF checks precede HTTP input and resolver dispatch');
check(str_contains($destinationSource, 'http_response_code(405);') && str_contains($destinationSource, "if (!\$notificationId)")
    && str_contains($destinationSource, "if (isset(\$input['case_id']))"), 'method, notification ID, and unexpected case ID guards retained');
$context = strpos($getCaseSource, '$currentPracticeId = requireValidPracticeContext();');
$access = strpos($getCaseSource, 'requireCaseAccess($caseId, $currentPracticeId);');
$load = strpos($getCaseSource, '$targetCase = getSingleCaseFromCache($caseId, $currentPracticeId);');
check($context !== false && $access !== false && $load !== false && $context < $access && $access < $load, 'get-case context and case access guards precede data loading');
// Audit call evolved to constants (PHI_ACTION_CASE_VIEW = 'view_case') with
// attachment-inclusive views deduplicated - assert the constant form.
check(str_contains($getCaseSource, 'if ($targetCase === null)') && str_contains($getCaseSource, "logPHIAccess(PHI_ACTION_CASE_VIEW, \$caseId")
    && str_contains($getCaseSource, "'case' => \$decryptedCase") && str_contains($getCaseSource, "'files' => \$files")
    && str_contains($getCaseSource, "'activity' => \$activity"), 'get-case keeps not-found, audit, and loaded response data');
$hintExpression = 'canEditCases($currentPracticeId) && empty($targetCase[\'archived\'])';
$hasHint = str_contains($getCaseSource, "'can_edit' => " . $hintExpression);
check($hasHint, 'get-case exposes can_edit from authoritative permission and non-archived state');
if ($hasHint) {
    foreach ([['user', 1, 0, true], ['user', 0, 0, false], ['admin', 0, 0, false], ['admin', 1, 1, false], ['user', 1, 1, false]] as [$role, $edit, $archived, $expected]) {
        resetScenario(['permissions' => ['role' => $role, 'can_edit_cases' => $edit]]);
        $currentPracticeId = 42;
        $targetCase = ['archived' => $archived];
        $hint = eval('namespace NotificationDestinationTest; return ' . $hintExpression . ';');
        check($hint === $expected, 'can_edit real helper: ' . $role . ', permission=' . $edit . ', archived=' . $archived);
    }
}
foreach (['membership', 'active_user', 'active_practice'] as $key) {
    resetScenario([$key => false]);
    check(canEditCases(42) === false, 'real edit helper denies inactive ' . $key);
}

echo "{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
