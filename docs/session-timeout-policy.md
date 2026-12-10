# Session Timeout Policy

DentaTrak sessions are bounded by two independent clocks. Both are enforced
server-side; nothing in the browser can extend either one.

## 1. Inactivity timeout (configurable)

The session expires after a period with no genuine user activity. The
effective window is resolved per request by `SessionTimeoutPolicy`
(`api/session-policy.php`) against the session's **current** practice
context:

1. Practice policy always wins.
   - Customization disabled → the practice default applies to every member;
     stored member preferences are preserved but ignored.
   - Customization enabled → the member's saved preference applies, clamped
     to the practice maximum.
2. No member preference → practice default.
3. No practice configuration → deployment `SESSION_TIMEOUT` (default 3600s).

Options: 30m / 1h / 2h / 4h / 8h / 12h. A practice switch applies the new
practice's policy on the very next authenticated request — switching can
tighten but never widen the window or revive an expired session.

### What counts as activity

- Page loads (non-API GET), state-changing requests (POST/PUT/DELETE/PATCH),
  and the debounced JS activity ping (`session-status.php` `action=activity`,
  at most once/minute) triggered by real input events only (mousedown,
  keydown, scroll, touchstart, click, pointerdown — never mousemove/focus).
- Upload keepalive pings (`api/ping.php`) renew only while an upload is in
  progress: a ping is valid within `getEffectiveSessionTimeout()` seconds of
  the last `last_upload_ping` stamp, which is set when a signed upload URL is
  issued. An abandoned upload chain lapses at the same deadline as any other
  inactivity.
- Passive traffic never renews: `notifications.php`/`check-updates.php` GETs,
  all API read GETs, `session-status.php` GET.

### Practice administrator responsibilities

Admins configure three controls in Settings → Security → Practice Session
Timeout: the default, whether members may customize, and the maximum member
choice. Selecting a default or maximum of 8–12 hours requires explicit
confirmation (unattended/shared-workstation risk warning); the confirmation
is recorded in the security audit event
`practice_session_timeout_policy_updated` along with the actor, practice,
and resulting policy — no sensitive data is collected.

Policy changes take effect on members' next authenticated request — no
sign-out is required. Disabling customization never deletes stored member
preferences; re-enabling restores them (still clamped to the maximum).

## 2. Absolute lifetime (fixed, not configurable per practice)

`SESSION_ABSOLUTE_LIFETIME` (env, default 86400s = 24h, clamp 1h–7d) bounds
total login-to-logout duration regardless of activity. It is stamped at
login into `session_created_at` and:

- cannot be extended by activity, session ID rotation, practice switching,
  or the "Stay Logged In" action — the stamp never moves after login;
- applies only to authenticated sessions (`db_user_id` present); anonymous
  sessions are never stamped;
- sessions predating the feature are stamped lazily on their first
  post-deploy request so existing users are not force-logged-out en masse.

`getSessionTimeRemaining()` returns `min(inactivity remaining, absolute
remaining)` so the client-side countdown always reflects whichever clock
expires first.

## 3. Storage lifetime

`SESSION_GC_LIFETIME` = `max(SESSION_TIMEOUT × 1.5, 46800)` (12h + 1h
margin). The floor guarantees the `php_sessions` row outlives the longest
selectable inactivity window even when the user produces no writes; each
write resets `expires_at = now + gc_maxlifetime`, so deploying the raised
floor never deletes a live row early.

## 4. Warning & enforcement

`session-timeout.js` polls `session-status.php` (60s normally, 10s while the
warning is visible). The server returns `showWarning` at
`SESSION_WARNING_TIME` (default 300s) remaining; the modal is an
`alertdialog` with a quiet countdown and per-minute screen-reader
announcements. "Stay Logged In" posts `action=extend`, which counts as real
activity only while the session is still valid — expired, revoked, and
deactivated sessions return 401 and redirect to login.

## 5. Storage of policy

`migrations/2026_12_09_session_timeout_policy.php` (additive, idempotent):

- `users.session_timeout_pref` INT NULL — member preference in seconds.
- `practices.session_timeout_default` INT NULL.
- `practices.session_timeout_customize` TINYINT default 0 — **off by
  default** so no practice's posture weakens silently.
- `practices.session_timeout_max` INT NULL — caps member choice; NULL caps
  at the practice default.

Endpoints: `api/user-session-timeout.php` (member pref; CSRF; refuses when
customization is disabled), `api/practice-session-policy.php`
(`requirePracticeAdmin` + `requireNotLabCollaborator` + CSRF + audit).

Regression: `php tests/session-timeout-policy-test.php` (resolver +
migration), `session-timeout-test.php`, `session-db-handler-test.php`,
`session-timeout-js-test.js`, `session-remember-timeout-test.php`.
