<?php

declare(strict_types=1);

/**
 * EvdirCsrf — per-session CSRF token minting, validation, and field rendering.
 *
 * Fixes V10 (no CSRF protection). Every state-changing request (upload,
 * create-directory, delete-file, delete-directory, login) must carry a token
 * produced by token()/field() and be checked with validate() before any
 * filesystem call — see docs/plans/02-security.md §3.4 (the dispatcher owns
 * that ordering; this class only provides the primitives).
 *
 * ── Testability without a live session ───────────────────────────────────
 * This class reads and writes `$_SESSION` DIRECTLY and never calls
 * session_start(). Under the CLI test harness `$_SESSION` is just a writable
 * superglobal array, so a test can seed `$_SESSION = []` and exercise every
 * method with no active session and no emitted headers. Starting/hardening
 * the session is EvdirAuth::boot()'s job, not this class's.
 *
 * The token is 32 random bytes (256 bits) hex-encoded via random_bytes(),
 * which is cryptographically secure; validation is constant-time via
 * hash_equals() so a token value can't be recovered by timing.
 */
final class EvdirCsrf
{
    /** The `$_SESSION` key under which the per-session token is stored. */
    private const SESSION_KEY = 'evdir_csrf';

    /** The form field / POST parameter name carrying the token. */
    private const FIELD_NAME = 'csrf';

    /**
     * The per-session CSRF token, minting and storing one on first use.
     *
     * Idempotent within a session: repeated calls return the same value until
     * the session is reset (or rotated on a privilege change elsewhere).
     *
     * @return string A 64-character hex string (32 random bytes).
     */
    public function token(): string
    {
        $stored = $_SESSION[self::SESSION_KEY] ?? null;

        if (!is_string($stored) || $stored === '') {
            $stored = bin2hex(random_bytes(32));
            $_SESSION[self::SESSION_KEY] = $stored;
        }

        return $stored;
    }

    /**
     * Constant-time validation of a caller-supplied candidate token.
     *
     * @param string|null $candidate The token submitted with the request
     *                               (typically `$_POST['csrf']`).
     *
     * @return bool True only if a token has been minted this session and the
     *              candidate matches it exactly. False for a null/empty
     *              candidate or when no token has been stored yet.
     */
    public function validate(?string $candidate): bool
    {
        if ($candidate === null || $candidate === '') {
            return false;
        }

        $stored = $_SESSION[self::SESSION_KEY] ?? null;
        if (!is_string($stored) || $stored === '') {
            return false;
        }

        return hash_equals($stored, $candidate);
    }

    /**
     * A ready-to-embed hidden input carrying the current token.
     *
     * The value is routed through Html::attr() (from View.php) so the field is
     * safe to drop straight into a form. Callers must ensure View.php is
     * loaded (the build concatenates it before this file; tests require it).
     *
     * @return string e.g. `<input type="hidden" name="csrf" value="...">`
     */
    public function field(): string
    {
        return '<input type="hidden" name="' . self::FIELD_NAME . '" value="'
            . Html::attr($this->token()) . '">';
    }
}
