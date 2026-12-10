<?php
/**
 * Centralized session inactivity-timeout policy resolution.
 *
 * Source of truth for "how long may this session sit idle". Resolution is
 * per request and per CURRENT practice context: a user who switches into a
 * practice with a stricter policy immediately inherits that policy on the
 * next authenticated request - a practice switch can never widen the
 * effective window or revive an expired session.
 *
 * Hierarchy:
 *   1. Practice policy always wins.
 *      - customization disabled -> practice default, member pref ignored.
 *      - customization enabled  -> member pref clamped to practice max.
 *   2. No member pref -> practice default.
 *   3. No practice default -> deployment SESSION_TIMEOUT.
 *
 * Persistence is additive (see migrations/2026_12_09_session_timeout_policy.php)
 * and schema-guarded: without the columns every resolution falls back to the
 * deployment default so a pre-migration deploy cannot break logins.
 */
class SessionTimeoutPolicy
{
    /** Supported inactivity windows in seconds (30m/1h/2h/4h/8h/12h). */
    public const OPTIONS = [1800, 3600, 7200, 14400, 28800, 43200];
    public const MAX_OPTION = 43200;

    /**
     * Request-scoped caches: at most one lookup per practice/user per
     * request, while policy changes still apply on the very next request.
     */
    private static array $policyCache = [];
    private static array $prefCache = [];

    /** Deployment baseline when nothing is configured. */
    private static function deploymentDefault(): int {
        return defined('SESSION_TIMEOUT') ? (int)SESSION_TIMEOUT : 3600;
    }

    public static function isValidOption(int $seconds): bool {
        return in_array($seconds, self::OPTIONS, true);
    }

    /**
     * Clear the request-scoped caches. Used by tests and long-lived CLI
     * workers that resolve policies across multiple request contexts.
     * Web requests never call this - each request re-resolves naturally.
     */
    public static function resetCache(): void {
        self::$policyCache = [];
        self::$prefCache = [];
    }

    /**
     * Practice policy triple: [default, customizeAllowed, max].
     */
    public static function practicePolicy(PDO $pdo, ?int $practiceId): array {
        $key = $practiceId === null ? 0 : $practiceId;
        if (isset(self::$policyCache[$key])) {
            return self::$policyCache[$key];
        }

        $baseline = [self::deploymentDefault(), false, null];
        if ($practiceId === null || $practiceId <= 0) {
            return self::$policyCache[$key] = $baseline;
        }

        try {
            $stmt = $pdo->prepare(
                "SELECT session_timeout_default, session_timeout_customize, session_timeout_max
                 FROM practices WHERE id = :id"
            );
            $stmt->execute(['id' => $practiceId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return self::$policyCache[$key] = $baseline; // pre-migration schema
        }
        if (!$row) {
            return self::$policyCache[$key] = $baseline;
        }

        $default = (int)($row['session_timeout_default'] ?? 0);
        if (!self::isValidOption($default)) {
            $default = self::deploymentDefault();
        }
        $customize = !empty($row['session_timeout_customize']);
        $max = (int)($row['session_timeout_max'] ?? 0);
        if (!self::isValidOption($max)) {
            // An unset/invalid maximum caps member choices at the practice
            // default - customization can never silently widen the window.
            $max = $default;
        }
        // Invariant: the practice default may not exceed the maximum.
        if ($max < $default) {
            $max = $default;
        }

        return self::$policyCache[$key] = [$default, $customize, $max];
    }

    /** Member's stored preference (seconds) or null for practice default. */
    public static function userPreference(PDO $pdo, ?int $userId): ?int {
        $key = $userId === null ? 0 : $userId;
        if (array_key_exists($key, self::$prefCache)) {
            return self::$prefCache[$key];
        }
        if ($userId === null || $userId <= 0) {
            return self::$prefCache[$key] = null;
        }
        try {
            $stmt = $pdo->prepare("SELECT session_timeout_pref FROM users WHERE id = :id");
            $stmt->execute(['id' => $userId]);
            $pref = $stmt->fetchColumn();
        } catch (Throwable $e) {
            return self::$prefCache[$key] = null; // pre-migration schema
        }
        $pref = (int)$pref;
        return self::$prefCache[$key] = self::isValidOption($pref) ? $pref : null;
    }

    /**
     * The effective inactivity timeout in seconds for the session's current
     * user + practice context.
     */
    public static function resolve(PDO $pdo, ?int $userId, ?int $practiceId): int {
        [$default, $customize, $max] = self::practicePolicy($pdo, $practiceId);
        if (!$customize) {
            return $default;
        }
        $pref = self::userPreference($pdo, $userId);
        if ($pref === null) {
            return $default;
        }
        return min($pref, $max);
    }

    /**
     * Options a member may select under the current policy. When
     * customization is disabled this returns an empty list (UI renders the
     * locked state instead of a menu).
     */
    public static function allowedUserOptions(PDO $pdo, ?int $practiceId): array {
        [, $customize, $max] = self::practicePolicy($pdo, $practiceId);
        if (!$customize) {
            return [];
        }
        return array_values(array_filter(self::OPTIONS, fn($s) => $s <= $max));
    }
}
