<?php

declare(strict_types=1);

/**
 * EvdirAuth — session hardening, authentication, throttling, and the central
 * authorization predicate.
 *
 * Fixes V1 (auth bypass on mutations — via the requireAuth() predicate the
 * dispatcher gates on), V8/V18 (password: hashed storage, constant-time
 * verify, NEVER html-escaped before compare), V9 (session cookie hardening +
 * idle/absolute timeouts + fixation defence), and V14 (error-display policy;
 * IP-whitelist as a pure predicate with no IP echo). See
 * docs/plans/02-security.md §3.3/§3.4 and §1.2 of the architecture plan.
 *
 * ── Testability without a live session ───────────────────────────────────
 * The security-critical DECISION logic (attempt/isAuthenticated/requireAuth/
 * throttle/enforceIpWhitelist) operates purely on the injected EvdirConfig and
 * the `$_SESSION` superglobal, and NEVER calls session_start(). Under the CLI
 * test harness `$_SESSION` is a plain writable array, so tests seed it and
 * exercise every predicate with no active session and no emitted headers.
 *
 * The only method that touches the session lifecycle / headers is the static
 * boot(); tests never call it. attempt() guards session_regenerate_id() behind
 * a PHP_SESSION_ACTIVE check so it is safe to call under CLI too.
 *
 * ── Brute-force throttle: what's where ───────────────────────────────────
 * The IMPLEMENTED layer is per-session (`$_SESSION['evdir_fail']`): fully
 * unit-tested, no I/O. The per-IP file layer is intentionally left as
 * documented stubs (recordIpFailure/isIpLockedOut) for a later chunk — the
 * session layer is the simpler, fully-tested control and is preferred here
 * over a half-tested file one (see the chunk brief). The stubs fail OPEN on
 * the IP dimension only; the session throttle still applies.
 */
final class EvdirAuth
{
    /** Re-authentication required after this many seconds of inactivity. */
    private const IDLE_TIMEOUT = 900;        // 15 minutes

    /** Hard session lifetime regardless of activity. */
    private const ABSOLUTE_TIMEOUT = 28800;  // 8 hours

    /** Failed attempts tolerated before lockout/back-off begins. */
    private const MAX_ATTEMPTS = 5;

    /** Ceiling on the throttle back-off, in seconds. */
    private const MAX_DELAY = 30;

    public function __construct(private readonly EvdirConfig $config)
    {
    }

    // ───────────────────────────── Session lifecycle ─────────────────────────

    /**
     * The ONE place the session is started and hardened. Replaces the legacy
     * bare `session_start()`. Never called from unit tests.
     *
     * Sets a strict error-display policy (V14), hardened session cookie params
     * (HttpOnly, SameSite=Strict, Secure-when-HTTPS — V9), a dedicated session
     * name, then starts the session and enforces idle + absolute timeouts.
     *
     * Guarded so it is a safe no-op on the cookie/start step if a session is
     * already active (avoids "headers already sent" churn in odd flows); the
     * timeout enforcement still runs.
     *
     * @param bool $isHttps True when the current request arrived over HTTPS, so
     *                      the Secure cookie flag can be set.
     */
    public static function boot(bool $isHttps): void
    {
        // Error policy (V14): log, never display — keeps finfo/GD warnings from
        // leaking absolute filesystem paths to clients.
        ini_set('display_errors', '0');
        ini_set('log_errors', '1');
        error_reporting(E_ALL);

        if (session_status() !== PHP_SESSION_ACTIVE) {
            // Reject attacker-supplied session IDs (anti-fixation) and only
            // ever carry the session in a cookie.
            ini_set('session.use_strict_mode', '1');
            ini_set('session.use_only_cookies', '1');

            session_set_cookie_params([
                'lifetime' => 0,
                'path'     => '/',
                'httponly' => true,
                'samesite' => 'Strict',
                'secure'   => $isHttps,
            ]);
            session_name('EVDIRSESS');
            session_start();
        }

        self::enforceTimeouts(time());
    }

    /**
     * Enforce idle + absolute session timeouts, logging the user out on
     * expiry. Refreshes the last-activity marker. Static + `$_SESSION`-only so
     * it needs no instance and no live session.
     */
    private static function enforceTimeouts(int $now): void
    {
        if (!empty($_SESSION['evdir_auth']) && isset($_SESSION['evdir_auth_at'])) {
            $authAt = (int) $_SESSION['evdir_auth_at'];
            $last   = (int) ($_SESSION['evdir_last'] ?? $now);

            if ($now - $last > self::IDLE_TIMEOUT || $now - $authAt > self::ABSOLUTE_TIMEOUT) {
                self::clearSessionAuth();
            }
        }

        $_SESSION['evdir_last'] = $now;
    }

    /**
     * Remove the authentication markers from the session. Leaves the throttle
     * counter (`evdir_fail`) intact so logging out can't be used to reset a
     * brute-force lockout.
     */
    private static function clearSessionAuth(): void
    {
        unset(
            $_SESSION['evdir_auth'],
            $_SESSION['evdir_auth_at'],
            $_SESSION['evdir_last'],
        );
    }

    // ───────────────────────────── Predicates / state ────────────────────────

    /**
     * Whether authentication is required at all (config `passwordProtect`).
     */
    public function isRequired(): bool
    {
        return $this->config->passwordProtect;
    }

    /**
     * Whether the current session is authenticated. Reads `$_SESSION` directly
     * so it is testable by seeding the superglobal.
     */
    public function isAuthenticated(): bool
    {
        return !empty($_SESSION['evdir_auth']);
    }

    /**
     * The central authorization predicate the dispatcher gates every mutating
     * action on (fixes V1). PURE: emits no headers and does not exit — the
     * dispatcher owns the HTTP response and gate ordering (§3.4).
     *
     * @return bool True if access may proceed (not required, or required and
     *              authenticated); false if the caller must show the login
     *              page and stop.
     */
    public function requireAuth(): bool
    {
        if (!$this->isRequired()) {
            return true;
        }

        return $this->isAuthenticated();
    }

    // ───────────────────────────── Authentication ────────────────────────────

    /**
     * Attempt to authenticate with a candidate password.
     *
     * Fixes V8/V18: the password is verified with password_verify()
     * (constant-time by construction) against the stored hash and is NEVER
     * html-escaped before comparison, so a password containing `&<>"'` works
     * exactly as typed.
     *
     * On success: rotates the session ID (anti-fixation) when a real session
     * is active, marks the session authenticated, and resets the throttle. On
     * failure: increments the per-session failure counter.
     *
     * @param string|null $password The candidate password. `#[\SensitiveParameter]`
     *                              keeps it out of stack traces (8.2+, 8.4-legal).
     *
     * @return bool True only on a verified password.
     */
    public function attempt(#[\SensitiveParameter] ?string $password): bool
    {
        if ($password === null || $this->config->passwordHash === '') {
            return false;
        }

        if (!password_verify($password, $this->config->passwordHash)) {
            $this->recordFailure();

            return false;
        }

        // Success. Rotate the session ID to kill any fixed pre-login ID — only
        // when a session is actually active, so CLI tests that seed $_SESSION
        // without session_start() don't fatal.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }

        $now = time();
        $_SESSION['evdir_auth']    = true;
        $_SESSION['evdir_auth_at'] = $now;
        $_SESSION['evdir_last']    = $now;
        unset($_SESSION['evdir_fail']); // reset the throttle on success

        return true;
    }

    /**
     * Clear the authenticated state and rotate the session id so a captured
     * post-logout id cannot be reused (issue #17, defence in depth). The
     * regenerate is guarded behind an active session so it stays a no-op — and
     * doesn't fatal — under the CLI test harness that only seeds $_SESSION.
     */
    public function logout(): void
    {
        self::clearSessionAuth();

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    /**
     * Generate a password_hash() digest suitable for pasting into the config's
     * `passwordHash`. Handy for operators and tests.
     */
    public static function hashPassword(#[\SensitiveParameter] string $plain): string
    {
        return password_hash($plain, PASSWORD_DEFAULT);
    }

    // ───────────────────────────── Throttling ────────────────────────────────

    /**
     * Whether the current session has exceeded the failure budget and is
     * locked out (per-session brute-force control).
     */
    public function isLockedOut(): bool
    {
        return $this->failCount() >= self::MAX_ATTEMPTS;
    }

    /**
     * The back-off delay a locked-out session should incur, in seconds:
     * 0 below the threshold, then an exponentially increasing delay capped at
     * MAX_DELAY. The dispatcher may sleep() this before re-prompting.
     */
    public function throttleDelaySeconds(): int
    {
        $fails = $this->failCount();
        if ($fails < self::MAX_ATTEMPTS) {
            return 0;
        }

        // min(2 ** (fails - (MAX_ATTEMPTS - 1)), MAX_DELAY): 2s at the 5th
        // failure, doubling each further failure, capped at 30s.
        return (int) min(2 ** ($fails - (self::MAX_ATTEMPTS - 1)), self::MAX_DELAY);
    }

    /**
     * The current per-session failure count.
     */
    private function failCount(): int
    {
        return (int) ($_SESSION['evdir_fail'] ?? 0);
    }

    /**
     * Increment the per-session failure counter.
     */
    private function recordFailure(): void
    {
        $_SESSION['evdir_fail'] = $this->failCount() + 1;

        // Best-effort per-IP layer (stubbed — see below). The dispatcher would
        // pass the client IP; a no-op today so it never affects behaviour.
    }

    // ───────────────────────────── IP allowlisting ───────────────────────────

    /**
     * Pure IP-allowlist predicate (fixes the V14 IP-echo info leak: no die(),
     * no echo — the dispatcher renders a generic 403).
     *
     * @param string|null $remoteAddr The client address (REMOTE_ADDR). Never
     *                               X-Forwarded-For (spoofable — see the
     *                               residual-risk note in §5).
     *
     * @return bool True if allowed (whitelist disabled, or the address is
     *              listed); false if blocked (enabled and unlisted, or null).
     */
    public function enforceIpWhitelist(?string $remoteAddr): bool
    {
        if (!$this->config->enableIpWhitelist) {
            return true;
        }

        if ($remoteAddr === null || $remoteAddr === '') {
            return false;
        }

        return in_array($remoteAddr, $this->config->ipWhitelist, true);
    }

    // ───────────────────────────── Per-IP throttle (STUB) ────────────────────
    //
    // TODO (later chunk): a best-effort per-IP file counter to defeat the
    // session-drop bypass of the per-session throttle (docs/plans/02-security.md
    // §3.3, "Per-IP file counter"). Intended design: an flock()-guarded rate
    // file under sys_get_temp_dir() keyed by hash('sha256', $ip), storing a
    // [count, windowStart] sliding window, with the IP and temp-dir path
    // INJECTED so it is fully unit-testable and cleans up after itself. Left as
    // no-op/fail-open stubs here so the session throttle (fully tested above)
    // remains the sole, verified control for this chunk.

    /**
     * STUB — records a failed attempt against a client IP. No-op today.
     */
    public function recordIpFailure(string $ip): void
    {
        // Intentionally empty until the per-IP file layer lands.
    }

    /**
     * STUB — whether a client IP is locked out. Fails open (false) today.
     */
    public function isIpLockedOut(string $ip): bool
    {
        return false;
    }
}
