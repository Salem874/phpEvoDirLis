<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Config.php';
require_once __DIR__ . '/../src/Auth.php';

/*
 * Tests for EvdirAuth — auth, session hardening decision logic, throttling,
 * IP allowlist (fixes V1/V8/V9/V14/V18). See docs/plans/02-security.md §3.3/§3.4.
 *
 * NOTE ON SESSIONS: no test calls EvdirAuth::boot() or session_start(). Under
 * CLI `$_SESSION` is a plain writable superglobal array; each test seeds it and
 * exercises the pure predicates. session_regenerate_id() in attempt() is guarded
 * behind PHP_SESSION_ACTIVE, so a successful attempt runs without an active
 * session (these tests prove it does not fatal).
 */

test('EvdirAuth::hashPassword produces a verifiable password_hash', function (): void {
    $hash = EvdirAuth::hashPassword('correct horse');
    assert_true(is_string($hash) && $hash !== '', 'hash must be a non-empty string');
    assert_true(password_verify('correct horse', $hash), 'password_verify must accept the original');
    assert_false(password_verify('wrong', $hash), 'password_verify must reject a wrong password');
});

test('attempt() accepts the correct password and rejects wrong / null', function (): void {
    $config = new EvdirConfig(passwordProtect: true, passwordHash: EvdirAuth::hashPassword('correct horse'));
    $auth = new EvdirAuth($config);

    $_SESSION = [];
    assert_true($auth->attempt('correct horse'), 'correct password must succeed');

    $_SESSION = [];
    assert_false($auth->attempt('wrong'), 'wrong password must fail');
    assert_false($auth->attempt(null), 'null password must fail');
});

test('attempt() always fails when the configured passwordHash is empty', function (): void {
    $_SESSION = [];
    $auth = new EvdirAuth(new EvdirConfig(passwordProtect: true, passwordHash: ''));

    assert_false($auth->attempt('anything'), 'empty hash -> always false');
    assert_false($auth->attempt(''), 'empty hash + empty password -> false');
    assert_false($auth->attempt(null), 'empty hash + null -> false');
});

test('V18 fixed: the password is NOT html-escaped before comparison', function (): void {
    // A password containing every char htmlspecialchars would mangle.
    $raw = 'p&a<s"s\'';
    $auth = new EvdirAuth(new EvdirConfig(passwordProtect: true, passwordHash: EvdirAuth::hashPassword($raw)));

    // The legacy bug compared htmlspecialchars($input) against the stored
    // value. If attempt() still escaped, this exact-string login would FAIL.
    $_SESSION = [];
    assert_true($auth->attempt($raw), 'a password containing &<>"\' must verify unescaped (V18)');

    // And the escaped form is a DIFFERENT string, so it must be rejected.
    $_SESSION = [];
    assert_false(
        $auth->attempt(htmlspecialchars($raw, ENT_QUOTES)),
        'the html-escaped form is a different password and must not authenticate',
    );
});

test('auth state: isAuthenticated flips on success and logout clears it (no active session)', function (): void {
    $_SESSION = [];
    $auth = new EvdirAuth(new EvdirConfig(passwordProtect: true, passwordHash: EvdirAuth::hashPassword('secret')));

    assert_false($auth->isAuthenticated(), 'must start unauthenticated');

    assert_true($auth->attempt('secret'), 'login must succeed (and not fatal under CLI)');
    assert_true(!empty($_SESSION['evdir_auth']), '$_SESSION[evdir_auth] must be set on success');
    assert_true($auth->isAuthenticated(), 'must be authenticated after a good attempt');

    $auth->logout();
    assert_false($auth->isAuthenticated(), 'logout must clear authentication');
    assert_true(empty($_SESSION['evdir_auth']), '$_SESSION[evdir_auth] must be cleared by logout');
});

test('throttle: 5 failures lock out with a positive delay; a success resets it', function (): void {
    $_SESSION = [];
    $auth = new EvdirAuth(new EvdirConfig(passwordProtect: true, passwordHash: EvdirAuth::hashPassword('secret')));

    assert_false($auth->isLockedOut(), 'not locked out initially');
    assert_eq(0, $auth->throttleDelaySeconds(), 'no delay initially');

    for ($i = 0; $i < 5; $i++) {
        $auth->attempt('nope');
    }

    assert_eq(5, $_SESSION['evdir_fail'] ?? 0, 'five failures must be recorded');
    assert_true($auth->isLockedOut(), 'locked out after 5 failures');
    assert_true($auth->throttleDelaySeconds() > 0, 'positive back-off delay after lockout');

    assert_true($auth->attempt('secret'), 'the correct password still succeeds');
    assert_false($auth->isLockedOut(), 'a success must reset the lockout');
    assert_eq(0, $auth->throttleDelaySeconds(), 'a success must reset the delay');
});

test('requireAuth: open when passwordProtect is false, regardless of session', function (): void {
    $_SESSION = [];
    $auth = new EvdirAuth(new EvdirConfig(passwordProtect: false));
    assert_true($auth->requireAuth(), 'no protection -> always allowed');

    $_SESSION = ['evdir_auth' => true];
    assert_true($auth->requireAuth(), 'no protection -> still allowed when authed');
});

test('requireAuth: gated when passwordProtect is true', function (): void {
    $_SESSION = [];
    $auth = new EvdirAuth(new EvdirConfig(passwordProtect: true, passwordHash: EvdirAuth::hashPassword('secret')));

    assert_false($auth->requireAuth(), 'protected + unauthenticated -> blocked');

    assert_true($auth->attempt('secret'), 'log in');
    assert_true($auth->requireAuth(), 'protected + authenticated -> allowed');
});

test('enforceIpWhitelist: disabled always allows', function (): void {
    $auth = new EvdirAuth(new EvdirConfig(enableIpWhitelist: false));
    assert_true($auth->enforceIpWhitelist('203.0.113.5'), 'disabled -> allow any address');
    assert_true($auth->enforceIpWhitelist(null), 'disabled -> allow even a null address');
});

test('enforceIpWhitelist: enabled allows listed, blocks unlisted and null', function (): void {
    $auth = new EvdirAuth(new EvdirConfig(enableIpWhitelist: true, ipWhitelist: ['127.0.0.1', '10.0.0.4']));

    assert_true($auth->enforceIpWhitelist('127.0.0.1'), 'listed IP allowed');
    assert_true($auth->enforceIpWhitelist('10.0.0.4'), 'listed IP allowed');
    assert_false($auth->enforceIpWhitelist('8.8.8.8'), 'unlisted IP blocked');
    assert_false($auth->enforceIpWhitelist(null), 'null remoteAddr blocked when enabled');
});
