<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/IconRegistry.php';
require_once __DIR__ . '/../build.php';

/*
 * Tests for the build-time icon injection (docs/plans/03-design.md §4.5/§4.6).
 * Requiring build.php only exposes its functions — the auto-build is guarded to
 * fire only when build.php is the invoked script, so this is side-effect-free.
 */

// ── generator: exactly one data-URI per category ────────────────────────────

test('evdir_build_icons_css() emits exactly 30 base64 SVG data-URIs', function (): void {
    $css = evdir_build_icons_css();
    assert_eq(
        30,
        substr_count($css, 'data:image/svg+xml;base64,'),
        'one --icon-glyph data-URI per category',
    );
    // one CSS rule per category, keyed by the .ficon-<slug> selector
    foreach (EvdirIconRegistry::categories() as $slug) {
        assert_true(
            str_contains($css, ".ficon-{$slug}{--icon-glyph:url(\"data:image/svg+xml;base64,"),
            "missing injected rule for .ficon-{$slug}",
        );
    }
});

// ── byte budget (§4.6): base64 payload ≤ 30 KB (ceiling) ─────────────────────

test('base64 icon payload is within the 30 KB ceiling', function (): void {
    $css = evdir_build_icons_css();
    $bytes = evdir_icon_payload_bytes($css);
    $kb = $bytes / 1024;
    printf("# icon base64 payload: %.2f KB (%d bytes across 30 glyphs)\n", $kb, $bytes);
    assert_true($bytes <= 30 * 1024, sprintf('payload %.2f KB exceeds the 30 KB ceiling', $kb));
});

// ── injected data-URIs decode to well-formed, namespaced SVG ────────────────

test('each injected data-URI decodes to well-formed SVG with an xmlns', function (): void {
    $css = evdir_build_icons_css();
    preg_match_all('/;base64,([^"]+)/', $css, $m);
    assert_eq(30, count($m[1]), 'expected 30 base64 blobs');

    foreach ($m[1] as $b64) {
        $svg = base64_decode($b64, true);
        assert_true(is_string($svg) && $svg !== '', 'base64 must decode');
        assert_true(str_contains($svg, 'xmlns='), 'decoded SVG must carry the injected xmlns');

        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($svg);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        assert_true($ok, 'decoded data-URI must be well-formed SVG');
    }
});

// ── integrity check (§4.5): registry ⇔ on-disk SVGs, both ways ───────────────

test('icon integrity check passes (every category ⇔ one SVG, no orphans)', function (): void {
    assert_eq([], evdir_icon_integrity_problems(), 'registry and on-disk glyph sets must match exactly');

    // and the two sets are literally the same set
    $onDisk = evdir_icon_slugs_on_disk();
    $registry = EvdirIconRegistry::categories();
    sort($onDisk);
    sort($registry);
    assert_eq($registry, $onDisk);
});

// ── each source SVG is clean and small (§4.6) ───────────────────────────────

test('every source SVG is < 1500 bytes and free of <script and http', function (): void {
    $files = glob(__DIR__ . '/../src/assets/icons/*.svg') ?: [];
    sort($files);
    assert_eq(30, count($files), 'exactly 30 source SVGs');

    $totalRaw = 0;
    foreach ($files as $f) {
        $svg = file_get_contents($f);
        assert_true(is_string($svg) && $svg !== '', basename($f) . ' must be readable and non-empty');
        $len = strlen($svg);
        $totalRaw += $len;
        assert_true($len < 1500, basename($f) . " must be < 1500 bytes (got {$len})");
        assert_false(str_contains($svg, '<script'), basename($f) . ' must contain no <script');
        assert_false(str_contains($svg, 'http'), basename($f) . ' must contain no http token');
    }
    printf("# icon source raw total: %.2f KB across 30 files\n", $totalRaw / 1024);
});
