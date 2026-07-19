<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/View.php';   // Html::attr (used by field())
require_once __DIR__ . '/../src/Csrf.php';

/*
 * Tests for EvdirCsrf — per-session CSRF tokens (fixes V10). See
 * docs/plans/02-security.md §3.4.
 *
 * NOTE ON SESSIONS: these tests never call session_start(). Under CLI
 * `$_SESSION` is a plain writable superglobal array, so each test seeds
 * `$_SESSION = []` to simulate a fresh session and exercises the pure logic
 * with no emitted headers.
 */

test('EvdirCsrf::token() mints a stable, 256-bit token stored in the session', function (): void {
    $_SESSION = [];
    $csrf = new EvdirCsrf();

    $t1 = $csrf->token();
    assert_true(is_string($t1) && $t1 !== '', 'token must be a non-empty string');
    assert_eq(64, strlen($t1), '32 random bytes hex-encoded = 64 chars');

    $t2 = $csrf->token();
    assert_eq($t1, $t2, 'token must be stable across calls within a session');
    assert_eq($t1, $_SESSION['evdir_csrf'] ?? null, 'token must be stored in $_SESSION');
});

test('EvdirCsrf::validate rejects null / empty / wrong and accepts the minted token', function (): void {
    $_SESSION = [];
    $csrf = new EvdirCsrf();
    $token = $csrf->token();

    assert_false($csrf->validate(null), 'null candidate must be rejected');
    assert_false($csrf->validate(''), 'empty candidate must be rejected');
    assert_false($csrf->validate('wrong'), 'mismatched candidate must be rejected');
    assert_true($csrf->validate($token), 'the minted token must validate');
});

test('EvdirCsrf::validate returns false when no token has been minted', function (): void {
    $_SESSION = [];
    $csrf = new EvdirCsrf();
    assert_false($csrf->validate('anything'), 'no stored token -> reject');
});

test('EvdirCsrf::field embeds the token in a hidden input named csrf', function (): void {
    $_SESSION = [];
    $csrf = new EvdirCsrf();
    $token = $csrf->token();
    $field = $csrf->field();

    assert_true(str_contains($field, 'type="hidden"'), 'field must be a hidden input');
    assert_true(str_contains($field, 'name="csrf"'), 'field must be named csrf');
    assert_true(str_contains($field, 'value="' . $token . '"'), 'field must embed the token value');
    assert_true(str_contains($field, $token), 'the raw token must appear in the field');
});

test('EvdirCsrf::field HTML-attr-escapes the token value (attribute-breakout defence)', function (): void {
    // Real tokens are hex (nothing to escape); seed a hostile stored value to
    // prove field() routes it through Html::attr() rather than raw echo.
    $_SESSION = ['evdir_csrf' => 'a"><script>x'];
    $csrf = new EvdirCsrf();
    $field = $csrf->field();

    assert_false(str_contains($field, '"><script>'), 'raw breakout sequence must not survive');
    assert_true(str_contains($field, Html::attr('a"><script>x')), 'value must be Html::attr-escaped');
});

test('two separate sessions get different CSRF tokens', function (): void {
    $_SESSION = [];
    $a = (new EvdirCsrf())->token();

    $_SESSION = [];               // simulate a completely fresh session
    $b = (new EvdirCsrf())->token();

    assert_false($a === $b, 'distinct sessions must mint distinct tokens');
});
