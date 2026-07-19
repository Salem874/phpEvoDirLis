<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/IconRegistry.php';
require_once __DIR__ . '/../build.php';

/*
 * Tests for the Chunk 7b design system: the assembled CSS (evdir_build_css())
 * and the vanilla interaction layer (evdir_build_js()), plus a structural check
 * that the markup contract documents the hooks CSS/JS rely on.
 *
 * Requiring build.php only exposes its functions — the auto-build is guarded to
 * fire only when build.php is the invoked script, so this is side-effect-free.
 *
 * Authorities: docs/plans/03-design.md §2/§3/§5/§6, docs/plans/02-security.md
 * §3.8 (nonce CSP: no external refs, no inline-style reliance).
 */

// ── CSS: layer order declaration is present, exactly once ────────────────────

test('evdir_build_css() declares the @layer order once', function (): void {
    $css = evdir_build_css();
    assert_true(
        str_contains($css, '@layer reset, tokens, base, components, utilities;'),
        'the @layer order declaration must be emitted',
    );
    assert_eq(
        1,
        substr_count($css, '@layer reset, tokens, base, components, utilities;'),
        'the @layer order declaration must appear exactly once',
    );
});

// ── CSS: core --ev-* tokens are defined ──────────────────────────────────────

test('evdir_build_css() defines --ev-accent and the core semantic tokens', function (): void {
    $css = evdir_build_css();
    foreach (['--ev-accent', '--ev-bg', '--ev-surface', '--ev-text', '--ev-text-muted', '--ev-border', '--ev-danger'] as $token) {
        assert_true(str_contains($css, $token . ':'), "token {$token} must be defined");
    }
    // the light-dark() theme mechanism (design §2.3) is present
    assert_true(str_contains($css, 'light-dark('), 'tokens must use light-dark()');
});

// ── CSS: both the OS media default AND the toggle-wins override exist ─────────

test('evdir_build_css() has prefers-color-scheme dark AND [data-theme=dark] (toggle wins)', function (): void {
    $css = evdir_build_css();
    assert_true(
        str_contains($css, '@media (prefers-color-scheme: dark)'),
        'OS dark media query must be present',
    );
    assert_true(
        str_contains($css, ':root[data-theme="dark"]'),
        'explicit [data-theme="dark"] override must be present (toggle beats OS)',
    );
    assert_true(
        str_contains($css, ':root[data-theme="light"]'),
        'explicit [data-theme="light"] override must be present',
    );
});

// ── CSS: the generated .ficon base (07-icons) is spliced in ──────────────────

test('evdir_build_css() includes the generated .ficon icon base', function (): void {
    $css = evdir_build_css();
    assert_true(str_contains($css, '.ficon'), '.ficon rules must be present');
    // a per-slug badge rule proves 07-icons.css was concatenated, not just base
    assert_true(str_contains($css, '.ficon-folder'), '.ficon-folder badge rule must be present');
    assert_true(str_contains($css, '--ev-fi-l'), 'icon light-variant custom property must be present');
});

// ── CSS: container-query card reflow is present (design §2.4) ─────────────────

test('evdir_build_css() carries the container-query card reflow', function (): void {
    $css = evdir_build_css();
    assert_true(str_contains($css, 'container-type'), 'listing must establish a query container');
    assert_true(str_contains($css, '@container listing'), 'the card reflow container query must be present');
});

// ── CSS: no external URL, no @import, no inline-style dependency ──────────────

test('evdir_build_css() has no external URL, no @import (CSP-safe / offline)', function (): void {
    $css = evdir_build_css();
    // Icon data-URIs are fully base64-encoded, so the xmlns http token never
    // appears as literal text; the only assertion needed is that no literal
    // external URL scheme survives in the CSS text.
    assert_false(str_contains($css, 'http://'), 'CSS must contain no literal http:// reference');
    assert_false(str_contains($css, 'https://'), 'CSS must contain no literal https:// reference');
    assert_false(str_contains($css, 'url(http'), 'CSS must contain no external url(http…) reference');
    assert_false(str_contains($css, '@import'), 'CSS must not @import any external stylesheet');
});

// ── CSS: braces balance, and print the total size ────────────────────────────

test('evdir_build_css() has balanced braces and a reported size', function (): void {
    $css = evdir_build_css();
    $open = substr_count($css, '{');
    $close = substr_count($css, '}');
    assert_eq($open, $close, "unbalanced braces: {$open} '{' vs {$close} '}'");

    printf("# assembled CSS: %.2f KB (%d bytes)\n", strlen($css) / 1024, strlen($css));
});

// ── CSS: determinism (two calls are byte-identical) ──────────────────────────

test('evdir_build_css() is deterministic (byte-identical across calls)', function (): void {
    assert_eq(evdir_build_css(), evdir_build_css(), 'CSS assembly must be deterministic');
});

// ── JS: no legacy/external sinks ─────────────────────────────────────────────

test('evdir_build_js() is vanilla — no legacy dep, no external, no document.write', function (): void {
    $js = evdir_build_js();
    assert_false(str_contains($js, 'jQuery'), 'app.js must not reference jQuery');
    assert_false(str_contains($js, '$('), 'app.js must not use the $() legacy pattern');
    assert_false(str_contains($js, 'http'), 'app.js must contain no http token (no external refs)');
    assert_false(str_contains($js, 'document.write'), 'app.js must not use document.write');
    assert_false(str_contains($js, 'import '), 'app.js must not import external modules');
});

// ── JS: wrapped (no leaked globals) + required APIs referenced ────────────────

test('evdir_build_js() is a self-contained IIFE referencing localStorage + addEventListener', function (): void {
    $js = evdir_build_js();
    assert_true(str_contains($js, '(function'), 'app.js must be wrapped in an IIFE');
    assert_true(str_ends_with(rtrim($js), '})();'), 'app.js IIFE must be self-invoking (})();)');
    assert_true(str_contains($js, '"use strict"'), 'app.js must run in strict mode');
    assert_true(str_contains($js, 'localStorage'), 'app.js must use localStorage (theme persistence)');
    assert_true(str_contains($js, 'addEventListener'), 'app.js must bind via addEventListener');
    assert_true(str_contains($js, 'DOMContentLoaded'), 'app.js must boot on DOMContentLoaded');
    // Upload-outcome honesty (WCAG 3.3.1 / 4.1.3): the real server-rendered flash
    // must surface via a fetch + a real navigation — never a hardcoded success.
    assert_true(str_contains($js, 'fetch('), 'app.js must submit uploads via fetch');
    assert_true(str_contains($js, 'redirect'), 'the upload fetch must control redirect handling (manual) so the one-shot PRG flash survives to the followed GET');
    assert_false(str_contains($js, 'Upload complete'), 'app.js must NOT hardcode an "Upload complete." success announcement on the load path');

    printf("# app.js: %.2f KB (%d bytes)\n", strlen($js) / 1024, strlen($js));
});

// ── JS: determinism ──────────────────────────────────────────────────────────

test('evdir_build_js() is deterministic (byte-identical across calls)', function (): void {
    assert_eq(evdir_build_js(), evdir_build_js(), 'JS assembly must be deterministic');
});

// ── Markup contract exists and documents the key hooks ───────────────────────

test('docs/plans/04-markup-contract.md exists and documents the key CSS/JS hooks', function (): void {
    $path = __DIR__ . '/../docs/plans/04-markup-contract.md';
    assert_true(is_file($path), 'markup contract doc must exist');

    $doc = file_get_contents($path);
    assert_true(is_string($doc) && $doc !== '', 'markup contract doc must be readable');

    foreach (['data-theme', 'aria-sort', 'aria-live', '.ficon', '<dialog', 'evdir-theme', 'nonce', 'data-label'] as $needle) {
        assert_true(str_contains($doc, $needle), "markup contract must document '{$needle}'");
    }
});
