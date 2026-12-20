<?php
/**
 * Shared server-test infrastructure: OS-assigned port allocation.
 *
 * Why this exists: self-hosting tests historically used hardcoded ports or
 * scanned small fixed ranges. Killed test runs orphan their `php -S` child
 * (shutdown functions never execute), so subsequent runs collided on the
 * occupied port and timed out; parallel scanning tests additionally raced
 * each other inside the same range. Allocating the port from the OS
 * (bind :0) makes collisions structurally impossible: zombies may linger
 * on their dead ports, but no new run ever wants those ports again.
 *
 * The port is released before php -S binds it, so a theoretical rebind race
 * exists; the readiness probes in callers tolerate slow starts, and the
 * race window is microscopic compared to the certain failure of fixed ports.
 */
if (PHP_SAPI !== 'cli') { exit; }

function allocateTestPort(): int {
    $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($server !== false) {
        $name = stream_socket_get_name($server, false);
        fclose($server);
        if (is_string($name)) {
            $port = (int) substr($name, strrpos($name, ':') + 1);
            if ($port > 1024) {
                return $port;
            }
        }
    }
    return random_int(20000, 59999);
}

/**
 * Error aborts in tests must never use die()/exit() with a string - PHP
 * exits with code 0 in that case, so the failure is invisible to any runner
 * (fail-open). Print and exit non-zero instead.
 */
function testFatal(string $message): void {
    fwrite(STDERR, $message);
    exit(1);
}

/**
 * Self-provisioned login-capable fixture user for server tests.
 *
 * Replaces the hazardous ambient-credential pattern (pre-existing
 * e2e.test@dentatrak.com / e2e_test_browser2@dentatrak.local users that had
 * to be manually maintained in the dev database): each run creates its own
 * uniquely-suffixed user with a random password and removes it in shutdown,
 * so runs are independent of database history, parallel-safe, and leaves no
 * residue. Returns ['id', 'email', 'password'].
 *
 * Note the dev-environment authorization model: admin tooling authorizes
 * any authenticated user when current_environment=development, so a plain
 * verified user suffices - no privilege elevation is embedded in fixtures.
 */
function createLoginFixtureUser(PDO $pdo, string $tag = 'srvtest'): array {
    $suffix = bin2hex(random_bytes(4));
    $email = $tag . '_' . $suffix . '@fixture.invalid';
    $password = 'Fx!' . bin2hex(random_bytes(8));
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $pdo->prepare("INSERT INTO users (email, password_hash, auth_method, first_name, role, is_active, email_verified, created_at)
                   VALUES (?, ?, 'email', 'Fixture', 'user', 1, 1, NOW())")
        ->execute([$email, $hash]);
    $id = (int)$pdo->lastInsertId();
    register_shutdown_function(function () use ($pdo, $id) {
        try {
            $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
        } catch (Throwable $e) { /* cleanup best-effort */ }
    });
    return ['id' => $id, 'email' => $email, 'password' => $password];
}
