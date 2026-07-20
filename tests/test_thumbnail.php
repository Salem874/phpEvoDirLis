<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Config.php';
require_once __DIR__ . '/../src/Thumbnail.php';

/*
 * Tests for EvdirThumbnail — the hardened preview streamer (docs/plans/02-security.md
 * §3.9, V5/V12). Only the pure predicates are exercised here; stream() emits
 * headers + GD output and always exits, so it is not unit-tested directly.
 */

function evdir_thumb(): EvdirThumbnail
{
    return new EvdirThumbnail(EvdirConfig::fromDefaults());
}

// ── isPreviewableType (§3.9) ────────────────────────────────────────────────

test('isPreviewableType true for JPEG/PNG/GIF/WEBP only', function (): void {
    $t = evdir_thumb();
    assert_true($t->isPreviewableType(IMAGETYPE_JPEG));
    assert_true($t->isPreviewableType(IMAGETYPE_PNG));
    assert_true($t->isPreviewableType(IMAGETYPE_GIF));
    assert_true($t->isPreviewableType(IMAGETYPE_WEBP));
});

test('isPreviewableType false for non-previewable types (BMP, TIFF, ICO)', function (): void {
    $t = evdir_thumb();
    assert_false($t->isPreviewableType(IMAGETYPE_BMP));
    assert_false($t->isPreviewableType(IMAGETYPE_TIFF_II));
    assert_false($t->isPreviewableType(IMAGETYPE_ICO));
    assert_false($t->isPreviewableType(0));
    assert_false($t->isPreviewableType(-1));
});

// ── withinPixelBudget (V12 decompression-bomb guard) ────────────────────────

test('withinPixelBudget rejects a 64000×64000 decompression bomb', function (): void {
    $t = evdir_thumb();
    assert_false($t->withinPixelBudget(64000, 64000), 'a ~4.1e9-pixel bomb must be rejected');
});

test('withinPixelBudget accepts an ordinary 800×600 image', function (): void {
    $t = evdir_thumb();
    assert_true($t->withinPixelBudget(800, 600));
});

test('withinPixelBudget honours the 40 MP boundary', function (): void {
    $t = evdir_thumb();
    assert_eq(40_000_000, EvdirThumbnail::MAX_PIXELS);
    assert_true($t->withinPixelBudget(6000, 6000), '36 MP is within budget');
    assert_false($t->withinPixelBudget(7000, 7000), '49 MP exceeds the budget');
});

test('withinPixelBudget rejects zero or negative dimensions', function (): void {
    $t = evdir_thumb();
    assert_false($t->withinPixelBudget(0, 100));
    assert_false($t->withinPixelBudget(100, 0));
    assert_false($t->withinPixelBudget(-10, -10));
});

// ── targetDimensions (aspect-preserving, no upscale) ────────────────────────

test('targetDimensions scales 500×250 down to 250×125 at max 250', function (): void {
    $t = evdir_thumb();
    assert_eq([250, 125], $t->targetDimensions(500, 250, 250));
});

test('targetDimensions preserves aspect on a landscape image, bounding the long edge', function (): void {
    $t = evdir_thumb();
    [$w, $h] = $t->targetDimensions(800, 600, 250);
    assert_eq(250, $w, 'the long (width) edge is clamped to max');
    assert_true($h > 0 && $h <= 250, 'height stays positive and within max');
    // aspect ratio preserved within a rounding pixel
    assert_true(abs(($w / $h) - (800 / 600)) < 0.02, 'aspect ratio preserved');
});

test('targetDimensions never upscales an image already within max', function (): void {
    $t = evdir_thumb();
    assert_eq([100, 80], $t->targetDimensions(100, 80, 250));
    assert_eq([250, 250], $t->targetDimensions(250, 250, 250));
});

test('targetDimensions clamps degenerate input to at least 1×1', function (): void {
    $t = evdir_thumb();
    assert_eq([1, 1], $t->targetDimensions(0, 0, 250));
});

test('targetDimensions uses the documented default max edge of 250', function (): void {
    $t = evdir_thumb();
    assert_eq(250, EvdirThumbnail::DEFAULT_MAX_EDGE);
    assert_eq([250, 125], $t->targetDimensions(500, 250));
});
