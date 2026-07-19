<?php

declare(strict_types=1);

/**
 * build.php — deterministic assembly of the src/ class tree into a single
 * scratch preview file (build/preview.php).
 *
 * THIS IS NOT YET THE REAL CUTOVER BUILD. Per docs/plans/01-architecture.md
 * §6 (Chunk 9), the shipped root index.php is only overwritten once the
 * full class set, assets, and template exist. Until then this script
 * writes a scratch file so the assembly pipeline can be exercised and kept
 * green as classes are added, without touching the legacy root index.php.
 *
 * Usage: php build.php
 *
 * Determinism contract: no wall-clock timestamps anywhere in the output.
 * Two consecutive runs against the same source tree and git HEAD must
 * produce byte-identical output:
 *   php build.php && cp build/preview.php /tmp/_a && \
 *   php build.php && diff /tmp/_a build/preview.php
 */

const EVDIR_BUILD_ROOT = __DIR__;
const EVDIR_SRC_DIR = EVDIR_BUILD_ROOT . '/src';
const EVDIR_OUT_DIR = EVDIR_BUILD_ROOT . '/build';
const EVDIR_OUT_FILE = EVDIR_OUT_DIR . '/preview.php';

// Icon system (docs/plans/03-design.md §4). The registry (source of truth for
// the category set) is required so the build can assert every category has a
// glyph and vice-versa.
const EVDIR_ICON_DIR = EVDIR_SRC_DIR . '/assets/icons';
const EVDIR_ICONS_CSS = EVDIR_SRC_DIR . '/assets/css/07-icons.css';
const EVDIR_ICONS_SENTINEL = '/* BUILD:ICONS */';

require_once EVDIR_SRC_DIR . '/IconRegistry.php';

/**
 * Explicit, dependency-ordered list of src/ class files to concatenate.
 *
 * Order matters: each file may only reference symbols defined earlier in
 * this list. New classes are added here as later chunks land; files not
 * yet created are skipped (with a warning), so this array can safely list
 * the whole eventual module set ahead of time — see
 * docs/plans/01-architecture.md §1.2/§2 for the intended final order.
 *
 * @var list<string>
 */
const EVDIR_CLASS_FILES = [
    'Enums.php',
    'Config.php',
    'View.php',
    'Path.php',
    'Csrf.php',
    'Auth.php',
    'IconRegistry.php',
    'Request.php',
    'Listing.php',
    'FileOps.php',
    'Upload.php',
    'Archive.php',
    'Thumbnail.php',
    'Dispatcher.php',
];

/**
 * Strip a source file's leading `<?php` opener and any
 * `declare(strict_types=1);` statement, so it can be concatenated into a
 * single shared PHP block. A single declare is hoisted to the very top of
 * the build output by the caller instead.
 */
function evdir_strip_php_artifacts(string $code): string
{
    // Remove the opening tag (only the very first one, only at the start).
    $code = preg_replace('/^<\?php\b/', '', $code, 1) ?? $code;

    // Remove any strict_types declaration wherever it appears in the file
    // (expected once, near the top).
    $code = preg_replace('/declare\s*\(\s*strict_types\s*=\s*1\s*\)\s*;/', '', $code) ?? $code;

    return trim($code, "\n\r") . "\n";
}

/**
 * A short, stable build identifier: the current git short SHA if available,
 * otherwise a fixed placeholder. Deliberately NOT a wall-clock timestamp —
 * see the determinism contract in the file header.
 */
function evdir_build_stamp(): string
{
    $sha = @shell_exec('git -C ' . escapeshellarg(EVDIR_BUILD_ROOT) . ' rev-parse --short HEAD 2>/dev/null');
    $sha = is_string($sha) ? trim($sha) : '';

    return $sha !== '' ? $sha : 'no-git';
}

/**
 * Force LF line endings throughout, regardless of what the source files or
 * the platform used.
 */
function evdir_enforce_lf(string $content): string
{
    return str_replace("\r\n", "\n", str_replace("\r", "\n", $content));
}

function evdir_fail(string $message): never
{
    fwrite(STDERR, '[build.php] ERROR: ' . $message . PHP_EOL);
    exit(1);
}

/**
 * The category slugs that have an on-disk glyph, derived from the SVG
 * filenames in SORTED order (determinism: sorted glob, not glob order).
 *
 * @return list<string>
 */
function evdir_icon_slugs_on_disk(): array
{
    $files = glob(EVDIR_ICON_DIR . '/*.svg') ?: [];
    sort($files);

    return array_map(static fn (string $f): string => basename($f, '.svg'), $files);
}

/**
 * Integrity check (design §4.5): every EvdirIconRegistry category MUST have a
 * matching SVG, and no SVG may exist without a category. Returns a list of
 * human-readable problems ([] when the two sets agree exactly).
 *
 * @return list<string>
 */
function evdir_icon_integrity_problems(): array
{
    $onDisk = evdir_icon_slugs_on_disk();
    $registry = EvdirIconRegistry::categories();

    $problems = [];
    foreach (array_diff($registry, $onDisk) as $missing) {
        $problems[] = "category '{$missing}' has no src/assets/icons/{$missing}.svg";
    }
    foreach (array_diff($onDisk, $registry) as $orphan) {
        $problems[] = "orphan icon '{$orphan}.svg' maps to no registry category";
    }

    return $problems;
}

/**
 * Encode one monochrome SVG glyph as a base64 data-URI for use as a CSS mask.
 *
 * The on-disk source SVGs deliberately omit the `xmlns` declaration so the
 * files stay free of any `http`/`https` token (a build/smoke-test invariant);
 * the SVG namespace is required for the data-URI to render as an image mask, so
 * it is injected here, at encode time, deterministically.
 */
function evdir_svg_to_data_uri(string $svg): string
{
    if (!str_contains($svg, 'xmlns=')) {
        $svg = preg_replace('/<svg\b/', '<svg xmlns="http://www.w3.org/2000/svg"', $svg, 1) ?? $svg;
    }

    return 'data:image/svg+xml;base64,' . base64_encode($svg);
}

/**
 * Generate the per-category `--icon-glyph` CSS declarations that build.php
 * injects at the `/* BUILD:ICONS *​/` sentinel of 07-icons.css. One rule per
 * category, in sorted-slug order, each carrying the base64 data-URI of its
 * glyph. Fails the build loudly if the icon/registry sets disagree (§4.5).
 *
 * Exposed as a standalone function so tests can assert its output directly
 * without running a full build.
 */
function evdir_build_icons_css(): string
{
    $problems = evdir_icon_integrity_problems();
    if ($problems !== []) {
        evdir_fail("icon integrity check failed:\n  - " . implode("\n  - ", $problems));
    }

    $out = '';
    foreach (evdir_icon_slugs_on_disk() as $slug) {
        $path = EVDIR_ICON_DIR . '/' . $slug . '.svg';
        $svg = file_get_contents($path);
        if ($svg === false) {
            evdir_fail("could not read icon {$path}");
        }

        $svg = evdir_enforce_lf(trim($svg));
        $uri = evdir_svg_to_data_uri($svg);
        $out .= ".ficon-{$slug}{--icon-glyph:url(\"{$uri}\")}\n";
    }

    return $out;
}

/**
 * Total bytes of the raw base64 icon payload (the sum of the encoded blob
 * lengths, excluding CSS scaffolding). Used for the byte-budget report.
 */
function evdir_icon_payload_bytes(string $iconCss): int
{
    if (preg_match_all('/;base64,([^"]+)/', $iconCss, $m) === false) {
        return 0;
    }

    return array_sum(array_map('strlen', $m[1]));
}

function evdir_build(): void
{
    if (!is_dir(EVDIR_SRC_DIR)) {
        evdir_fail('src/ directory not found at ' . EVDIR_SRC_DIR);
    }

    $stamp = evdir_build_stamp();

    $banner = <<<PHP
        // =====================================================================
        // GENERATED FILE — DO NOT EDIT DIRECTLY.
        //
        // Produced by build.php from the src/ tree. To make changes, edit the
        // relevant file(s) under src/ and re-run `php build.php`.
        //
        // Source commit: {$stamp}
        //
        // This is a SCRATCH PREVIEW BUILD (build/preview.php), not the shipped
        // root index.php — see docs/plans/01-architecture.md §6 Chunk 9 for the
        // real cutover build.
        // =====================================================================

        PHP;

    $included = [];
    $skipped = [];
    $body = '';

    foreach (EVDIR_CLASS_FILES as $relativeFile) {
        $path = EVDIR_SRC_DIR . '/' . $relativeFile;

        if (!is_file($path)) {
            $skipped[] = $relativeFile;
            fwrite(STDERR, "[build.php] warning: skipping {$relativeFile} (not created yet)\n");
            continue;
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            evdir_fail("could not read {$path}");
        }

        $included[] = $relativeFile;
        $body .= "// ----- src/{$relativeFile} -----\n";
        $body .= evdir_strip_php_artifacts($raw);
        $body .= "\n";
    }

    if ($included === []) {
        evdir_fail('no class files were found to build — expected at least Enums.php/Config.php/View.php in src/');
    }

    $output = "<?php\n\ndeclare(strict_types=1);\n\n" . $banner . "\n" . $body;
    $output = evdir_enforce_lf($output);

    if (!is_dir(EVDIR_OUT_DIR) && !mkdir(EVDIR_OUT_DIR, 0755, true) && !is_dir(EVDIR_OUT_DIR)) {
        evdir_fail('could not create output directory ' . EVDIR_OUT_DIR);
    }

    if (file_put_contents(EVDIR_OUT_FILE, $output) === false) {
        evdir_fail('could not write ' . EVDIR_OUT_FILE);
    }

    // Fail loudly on any lint error rather than shipping broken output.
    $lintOutput = [];
    $lintExit = 0;
    exec('php -l ' . escapeshellarg(EVDIR_OUT_FILE) . ' 2>&1', $lintOutput, $lintExit);

    if ($lintExit !== 0) {
        fwrite(STDERR, "[build.php] ERROR: build output failed php -l:\n" . implode("\n", $lintOutput) . "\n");
        exit(1);
    }

    // Icon system: assert integrity (every category ⇔ one SVG) and generate the
    // base64 glyph CSS. The actual inlining into the page happens at cutover
    // (Chunk 9); here we exercise the generator + integrity check and report the
    // payload budget. The sentinel must exist so the cutover build can inject.
    $iconCss = evdir_build_icons_css();
    $iconCount = substr_count($iconCss, 'data:image/svg+xml;base64,');
    $iconPayload = evdir_icon_payload_bytes($iconCss);

    $cssPartial = file_get_contents(EVDIR_ICONS_CSS);
    if ($cssPartial === false || !str_contains($cssPartial, EVDIR_ICONS_SENTINEL)) {
        evdir_fail('src/assets/css/07-icons.css is missing the ' . EVDIR_ICONS_SENTINEL . ' injection sentinel');
    }

    fwrite(STDOUT, sprintf(
        "[build.php] OK — wrote %s (%d bytes)\n  included: %s\n  skipped:  %s\n  source commit: %s\n  icons: %d categories, base64 payload %.2f KB\n",
        EVDIR_OUT_FILE,
        strlen($output),
        $included === [] ? '(none)' : implode(', ', $included),
        $skipped === [] ? '(none)' : implode(', ', $skipped),
        $stamp,
        $iconCount,
        $iconPayload / 1024,
    ));
}

// Only auto-build when invoked directly (`php build.php`); stay side-effect-free
// when a test requires this file for its exposed functions.
if (PHP_SAPI === 'cli'
    && isset($_SERVER['argv'][0])
    && realpath($_SERVER['argv'][0]) === __FILE__
) {
    evdir_build();
}
