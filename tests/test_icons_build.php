<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/IconRegistry.php';
require_once __DIR__ . '/../build.php';

/*
 * Tests for the build-time icon generation (docs/plans/03-design.md §4, issue
 * #16). Requiring build.php only exposes its functions — the auto-build is
 * guarded to fire only when build.php is the invoked script, so this is
 * side-effect-free (it does NOT write 07-icons.css).
 *
 * The revised icon system generates, for every slug in iconSlugs(), a light and
 * a dark full-colour SVG badge and emits them as base64 data-URIs into
 * 07-icons.css. The badge colour comes from EvdirIconRegistry::category() +
 * colors(); the label is the extension uppercased (≤4 chars).
 */

// ── generator: exactly 2 × iconSlugs() base64 data-URIs (light + dark) ───────

test('evdir_build_icons_css() emits exactly 2 data-URIs per slug', function (): void {
    $css = evdir_build_icons_css();
    $slugs = EvdirIconRegistry::iconSlugs();
    assert_eq(
        count($slugs) * 2,
        substr_count($css, 'data:image/svg+xml;base64,'),
        'one light + one dark data-URI per slug',
    );
    // every slug has a rule carrying BOTH a light (--ev-fi-l) and dark (--ev-fi-d) URI
    foreach ($slugs as $slug) {
        $pattern = '/\.ficon-' . preg_quote($slug, '/')
            . '\{--ev-fi-l:url\("data:image\/svg\+xml;base64,[^"]+"\);'
            . '--ev-fi-d:url\("data:image\/svg\+xml;base64,[^"]+"\)\}/';
        assert_eq(1, preg_match($pattern, $css), "missing light+dark rule for .ficon-{$slug}");
    }
});

// ── theme wiring is present (media query + data-theme overrides) ─────────────

test('generated CSS wires theme switching per design §2.1/§2.3', function (): void {
    $css = evdir_build_icons_css();
    // OS preference default
    assert_true(
        str_contains($css, '@media (prefers-color-scheme: dark) { .ficon { background-image: var(--ev-fi-d); } }'),
        'prefers-color-scheme: dark override must be present',
    );
    // explicit toggle overrides that must WIN over the media query (higher specificity)
    assert_true(
        str_contains($css, ':root[data-theme="dark"] .ficon { background-image: var(--ev-fi-d); }'),
        '[data-theme="dark"] override must be present',
    );
    assert_true(
        str_contains($css, ':root[data-theme="light"] .ficon { background-image: var(--ev-fi-l); }'),
        '[data-theme="light"] override must be present',
    );
    // light variant is the default paint
    assert_true(
        str_contains($css, 'background-image: var(--ev-fi-l);'),
        'light variant must be the default background-image',
    );
});

// ── each generated raw SVG is well-formed, clean, and small ─────────────────

test('each generated badge SVG is well-formed XML, script/http-free, < 1.2 KB', function (): void {
    // The raw badge SVGs carry no xmlns (so they contain no `http` token and stay
    // compact); the required SVG namespace is injected only at data-URI time.
    $slugs = EvdirIconRegistry::iconSlugs();
    $maxRaw = 0;
    foreach ($slugs as $slug) {
        [$light, $dark] = evdir_icon_variants($slug);
        foreach (['light' => $light, 'dark' => $dark] as $variant => $svg) {
            assert_true(is_string($svg) && $svg !== '', "{$slug}/{$variant} must be non-empty");
            $len = strlen($svg);
            $maxRaw = max($maxRaw, $len);
            assert_true($len < 1200, "{$slug}/{$variant} must be < 1.2 KB raw (got {$len})");
            assert_false(str_contains($svg, '<script'), "{$slug}/{$variant} must contain no <script");
            assert_false(str_contains($svg, 'http'), "{$slug}/{$variant} (raw) must contain no http token");

            $doc = new DOMDocument();
            $prev = libxml_use_internal_errors(true);
            $ok = $doc->loadXML($svg);
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
            assert_true($ok, "{$slug}/{$variant} must be well-formed XML");
        }
    }
    printf("# largest raw badge SVG: %d bytes\n", $maxRaw);
});

// ── injected data-URIs decode to well-formed, namespaced SVG ────────────────

test('each injected data-URI decodes to well-formed SVG carrying an xmlns', function (): void {
    $css = evdir_build_icons_css();
    preg_match_all('/;base64,([^"]+)/', $css, $m);
    $slugs = EvdirIconRegistry::iconSlugs();
    assert_eq(count($slugs) * 2, count($m[1]), 'expected 2 base64 blobs per slug');

    foreach ($m[1] as $b64) {
        $svg = base64_decode($b64, true);
        assert_true(is_string($svg) && $svg !== '', 'base64 must decode');
        assert_true(str_contains($svg, 'xmlns='), 'decoded SVG must carry the injected xmlns');
        assert_false(str_contains($svg, '<script'), 'decoded SVG must contain no <script');

        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($svg);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        assert_true($ok, 'decoded data-URI must be well-formed SVG');
    }
});

// ── integrity check (§4.5): every slug has both variants; count matches ──────

test('icon integrity check passes (every slug ⇔ light + dark, count = slugs × 2)', function (): void {
    assert_eq([], evdir_icon_integrity_problems(), 'icon set must be internally consistent');
});

// ── payload report + byte budget (issue #16: ceiling 900 KB) ─────────────────

test('icon payload is reported and within the 900 KB base64 ceiling', function (): void {
    $report = evdir_icon_report();
    $slugs = EvdirIconRegistry::iconSlugs();

    assert_eq(count($slugs), $report['slugs'], 'report slug count');
    assert_eq(count($slugs) * 2, $report['icons'], 'report icon count = slugs × 2');

    $rawKb = $report['raw_bytes'] / 1024;
    $b64Kb = $report['base64_bytes'] / 1024;
    $cssKb = $report['css_bytes'] / 1024;
    printf(
        "# icons: %d slugs × 2 = %d | raw %.2f KB | base64 %.2f KB | css %.2f KB\n",
        $report['slugs'],
        $report['icons'],
        $rawKb,
        $b64Kb,
        $cssKb,
    );

    assert_true(
        $report['base64_bytes'] <= 900 * 1024,
        sprintf('base64 payload %.2f KB exceeds the 900 KB ceiling', $b64Kb),
    );
    // sanity: the reported base64 payload equals the payload measured from the CSS
    assert_eq(
        evdir_icon_payload_bytes(evdir_build_icons_css()),
        $report['base64_bytes'],
        'report base64 bytes must match the CSS payload',
    );
});

// ── generated CSS is CSP-safe: no external refs, no inline script sink ───────

test('generated CSS has no external URL and no <script (CSP-safe)', function (): void {
    $css = evdir_build_icons_css();
    // No literal external URLs: the only http lives inside base64 (the xmlns),
    // never as a raw http://…/https://… reference in the CSS text.
    assert_false(str_contains($css, 'http://'), 'CSS must contain no literal http:// reference');
    assert_false(str_contains($css, 'https://'), 'CSS must contain no literal https:// reference');
    assert_false(str_contains($css, '<script'), 'CSS must contain no <script');
});
