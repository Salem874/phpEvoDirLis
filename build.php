<?php

declare(strict_types=1);

/**
 * build.php — deterministic assembly of the src/ class tree into a single
 * scratch preview file (build/preview.php), plus generation of the
 * per-extension file-badge icon stylesheet (src/assets/css/07-icons.css).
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
 * produce byte-identical output (both build/preview.php and 07-icons.css):
 *   php build.php && cp build/preview.php /tmp/_a && \
 *   php build.php && diff /tmp/_a build/preview.php
 */

// Product version stamped into the built index.php banner. Keep this the single
// source of truth; the release workflow's BASE_VERSION should track its major.minor.
const EVDIR_VERSION = 'v6.0.0';

const EVDIR_BUILD_ROOT = __DIR__;
const EVDIR_SRC_DIR = EVDIR_BUILD_ROOT . '/src';
const EVDIR_OUT_DIR = EVDIR_BUILD_ROOT . '/build';
// The shipped, single-file deliverable (post-cutover, Chunk 9): build.php now
// writes the root index.php users deploy. `php build.php` regenerates it from
// src/. build/app.css and build/app.js below are diagnostic scratch artifacts.
const EVDIR_OUT_FILE = EVDIR_BUILD_ROOT . '/index.php';

// Icon system (docs/plans/03-design.md §4, issue #16). EvdirIconRegistry is the
// single source of truth for the icon slug set (iconSlugs()), the extension →
// category map (category()) and the per-category light/dark band colours
// (colors()). build.php composes a light + dark SVG badge for every slug and
// writes the full 07-icons.css from those bytes — the SVG bytes are generated
// here, never hand-authored.
const EVDIR_ICONS_CSS = EVDIR_SRC_DIR . '/assets/css/07-icons.css';

// Hard ceiling for the base64 icon payload (sum of the distinct base64 blobs,
// i.e. slugs × 2 variants). The user has accepted a large, comprehensive icon
// set; the ceiling only guards against an accidental runaway, it is NOT a
// reason to truncate the extension list.
const EVDIR_ICON_PAYLOAD_CEILING = 900 * 1024;

// Hand-written CSS design system (docs/plans/03-design.md §6, Chunk 7b). These
// partials are authored by hand and concatenated, in EXPLICIT order, with the
// build-generated 07-icons.css spliced in at its numbered position. The single
// @layer declaration is emitted once, before the partials, so the cascade is
// order-independent (design §6.1). app.js is the vanilla, dependency-free
// interaction layer (design §5); it is returned verbatim (LF-normalised).
const EVDIR_CSS_DIR = EVDIR_SRC_DIR . '/assets/css';
const EVDIR_APP_JS = EVDIR_SRC_DIR . '/assets/app.js';
const EVDIR_OUT_CSS = EVDIR_OUT_DIR . '/app.css';
const EVDIR_OUT_JS = EVDIR_OUT_DIR . '/app.js';

// The accessible page template (concatenated as a function; see step 5 of the
// Chunk-8 brief) and its output-escaping audit target.
const EVDIR_TEMPLATE_FILE = EVDIR_SRC_DIR . '/template/page.php';

// The user-editable configuration block (src/00-header.php). Its `return new
// EvdirConfig(...)` literal is wrapped, verbatim between its sentinels, into a
// factory function the single-file build's bootstrap calls.
const EVDIR_USER_CONFIG_FILE = EVDIR_SRC_DIR . '/00-header.php';

// Minimum PHP the built preview.php guards against at runtime (floor 8.4).
const EVDIR_PHP_FLOOR_ID = 80400;

/**
 * The CSS layer order, declared once at the top of the assembled stylesheet.
 * 07-icons.css already scopes its rules to @layer components.
 */
const EVDIR_CSS_LAYER_DECL = '@layer reset, tokens, base, components, utilities;';

/**
 * Explicit concatenation order for the stylesheet. '07-icons.css' is the
 * build-GENERATED partial (evdir_build_icons_css()); every other entry is a
 * hand-written file under src/assets/css/.
 *
 * @var list<string>
 */
const EVDIR_CSS_PARTIALS = [
    '01-reset.css',
    '02-tokens.css',
    '03-base.css',
    '04-layout.css',
    '05-toolbar.css',
    '06-listing.css',
    '07-icons.css',
    '08-dialog.css',
    '09-states.css',
    '10-print.css',
];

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
    'template/page.php',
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
    // A STABLE version string, deliberately NOT the git commit SHA and NOT a
    // wall-clock timestamp. The shipped index.php is a committed artifact; a
    // per-commit SHA would make every rebuild differ from the committed file
    // (rebuild -> new HEAD -> dirty tree, forever). A fixed version keeps the
    // built index.php byte-identical across commits at the same source.
    return EVDIR_VERSION;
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

// ===========================================================================
// ICON GENERATION (issue #16) — coloured, self-labelled, dual-theme file badges
// ===========================================================================
//
// Every slug in EvdirIconRegistry::iconSlugs() gets TWO compact SVG badges:
// a light-theme variant (near-white page) and a dark-theme variant (dark page).
// A badge is a rounded "page" rectangle with a folded top-right corner, a solid
// category-colour band across the lower third, and the extension label
// (uppercased, ≤4 chars) in contrasting text on the band. `folder` and
// `generic` are special-cased (a folder glyph and an unlabelled page dot).
//
// The generated SVGs carry NO xmlns (so the raw bytes contain no `http`/`<script`
// token and stay small); evdir_svg_to_data_uri() injects the required SVG
// namespace at base64-encode time so the data-URI renders as a CSS background.

/** One sRGB channel, linearised for the WCAG relative-luminance formula. */
function evdir_srgb_channel(float $c): float
{
    return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
}

/** WCAG relative luminance of a #rrggbb colour. */
function evdir_relative_luminance(string $hex): float
{
    $hex = ltrim($hex, '#');
    $r = (float) hexdec(substr($hex, 0, 2)) / 255;
    $g = (float) hexdec(substr($hex, 2, 2)) / 255;
    $b = (float) hexdec(substr($hex, 4, 2)) / 255;

    return 0.2126 * evdir_srgb_channel($r)
        + 0.7152 * evdir_srgb_channel($g)
        + 0.0722 * evdir_srgb_channel($b);
}

/** WCAG contrast ratio between two #rrggbb colours (1..21). */
function evdir_contrast_ratio(string $a, string $b): float
{
    $la = evdir_relative_luminance($a);
    $lb = evdir_relative_luminance($b);

    return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
}

/**
 * Choose white or near-black label text for whichever gives more contrast on
 * the given band colour — keeps the label legible on both variants.
 */
function evdir_icon_text_color(string $band): string
{
    return evdir_contrast_ratio($band, '#ffffff') >= evdir_contrast_ratio($band, '#16191d')
        ? '#ffffff'
        : '#16191d';
}

/**
 * Page / border / fold / dot colours for a badge variant.
 *
 * @return array{page: string, border: string, fold: string, dot: string}
 */
function evdir_icon_page_palette(string $variant): array
{
    return $variant === 'dark'
        ? ['page' => '#2a2f37', 'border' => '#454d57', 'fold' => '#363d47', 'dot' => '#9aa4b0']
        : ['page' => '#ffffff', 'border' => '#ccd2da', 'fold' => '#e2e6ec', 'dot' => '#8b93a0'];
}

/** The page silhouette path (rounded rectangle with a folded top-right corner). */
function evdir_icon_page_path(): string
{
    return 'M8 4H25L35 14V41Q35 44 32 44H8Q5 44 5 41V7Q5 4 8 4Z';
}

/**
 * A labelled file badge (raw SVG, no xmlns): page + folded corner + colour band
 * + the extension label. Font size steps down with label length so up to four
 * characters fit inside the band.
 */
function evdir_icon_label_svg(string $label, string $bandLight, string $bandDark, string $variant): string
{
    $p = evdir_icon_page_palette($variant);
    $band = $variant === 'dark' ? $bandDark : $bandLight;
    $text = evdir_icon_text_color($band);

    $len = strlen($label);
    $fontSize = match (true) {
        $len <= 1 => 15,
        $len === 2 => 14,
        $len === 3 => 12,
        default => 10,
    };

    $safeLabel = htmlspecialchars($label, ENT_XML1 | ENT_QUOTES, 'UTF-8');

    return '<svg viewBox="0 0 40 48">'
        . '<path d="' . evdir_icon_page_path() . '" fill="' . $p['page'] . '" stroke="' . $p['border'] . '" stroke-width="1.5"/>'
        . '<path d="M25 4L35 14H25Z" fill="' . $p['fold'] . '"/>'
        . '<path d="M5 30H35V41Q35 44 32 44H8Q5 44 5 41Z" fill="' . $band . '"/>'
        . '<text x="20" y="37" fill="' . $text . '" font-family="sans-serif" font-size="' . $fontSize . '" font-weight="700" text-anchor="middle" dominant-baseline="central">' . $safeLabel . '</text>'
        . '</svg>';
}

/** The distinct folder badge (raw SVG, no xmlns): a two-tone accent folder. */
function evdir_icon_folder_svg(string $variant): string
{
    [$back, $front] = $variant === 'dark'
        ? ['#2563eb', '#60a5fa']
        : ['#1c56c9', '#3b82f6'];

    return '<svg viewBox="0 0 40 48">'
        . '<path d="M5 14Q5 12 7 12H15L18 15H33Q35 15 35 17V36Q35 38 33 38H7Q5 38 5 36Z" fill="' . $back . '"/>'
        . '<path d="M5 21H35V36Q35 38 33 38H7Q5 38 5 36Z" fill="' . $front . '"/>'
        . '</svg>';
}

/** The generic fallback badge (raw SVG, no xmlns): a plain page with a dot. */
function evdir_icon_generic_svg(string $variant): string
{
    $p = evdir_icon_page_palette($variant);

    return '<svg viewBox="0 0 40 48">'
        . '<path d="' . evdir_icon_page_path() . '" fill="' . $p['page'] . '" stroke="' . $p['border'] . '" stroke-width="1.5"/>'
        . '<path d="M25 4L35 14H25Z" fill="' . $p['fold'] . '"/>'
        . '<circle cx="20" cy="31" r="3.2" fill="' . $p['dot'] . '"/>'
        . '</svg>';
}

/**
 * The [light, dark] raw SVG pair for one slug. `folder` and `generic` are
 * special-cased; every other slug is an extension whose category (and thus
 * band colour) comes from EvdirIconRegistry, and whose label is the extension
 * uppercased and truncated to four characters.
 *
 * @return array{0: string, 1: string}
 */
function evdir_icon_variants(string $slug): array
{
    if ($slug === 'folder') {
        return [evdir_icon_folder_svg('light'), evdir_icon_folder_svg('dark')];
    }
    if ($slug === 'generic') {
        return [evdir_icon_generic_svg('light'), evdir_icon_generic_svg('dark')];
    }

    $colors = EvdirIconRegistry::colors();
    $category = EvdirIconRegistry::category($slug);
    $pair = $colors[$category] ?? $colors['generic'];
    $label = strtoupper(substr($slug, 0, 4));

    return [
        evdir_icon_label_svg($label, $pair[0], $pair[1], 'light'),
        evdir_icon_label_svg($label, $pair[0], $pair[1], 'dark'),
    ];
}

/**
 * Encode a raw badge SVG as a base64 data-URI for a CSS `background-image`.
 *
 * The generated SVGs deliberately omit the `xmlns` declaration so the raw bytes
 * carry no `http`/`https` token and stay compact; the SVG namespace is required
 * for the data-URI to render as an image, so it is injected here, at encode
 * time, deterministically.
 */
function evdir_svg_to_data_uri(string $svg): string
{
    if (!str_contains($svg, 'xmlns=')) {
        $svg = preg_replace('/<svg\b/', '<svg xmlns="http://www.w3.org/2000/svg"', $svg, 1) ?? $svg;
    }

    return 'data:image/svg+xml;base64,' . base64_encode($svg);
}

/**
 * Build the complete src/assets/css/07-icons.css content: the `.ficon` base
 * rule, one per-slug rule carrying the light + dark data-URIs as custom
 * properties (`--ev-fi-l` / `--ev-fi-d`), and the theme-switch overrides.
 *
 * Theme wiring (design §2.1/§2.3): the light variant is the default; the OS
 * dark preference (`@media (prefers-color-scheme: dark)`) swaps to the dark
 * variant; the explicit `:root[data-theme=...]` toggle always WINS over the
 * media query by higher specificity. Because the two big data-URIs are stored
 * ONCE per slug as custom properties and the override rules merely re-point
 * `background-image` at them, each SVG blob appears exactly once (slugs × 2
 * base64 occurrences total) — the payload is not multiplied by the overrides.
 *
 * Exposed as a standalone function so tests can assert its output directly
 * without running a full build.
 */
function evdir_build_icons_css(): string
{
    $slugs = EvdirIconRegistry::iconSlugs();

    $defs = '';
    foreach ($slugs as $slug) {
        [$light, $dark] = evdir_icon_variants($slug);
        if ($light === '' || $dark === '') {
            evdir_fail("icon '{$slug}' is missing a light or dark variant");
        }
        $defs .= sprintf(
            "  .ficon-%s{--ev-fi-l:url(\"%s\");--ev-fi-d:url(\"%s\")}\n",
            $slug,
            evdir_svg_to_data_uri($light),
            evdir_svg_to_data_uri($dark),
        );
    }

    $header = "/* =========================================================================="
        . "\n * 07-icons.css — per-extension file-type badges (design §4, issue #16)"
        . "\n *"
        . "\n * GENERATED BY build.php — DO NOT EDIT BY HAND. Re-run `php build.php`."
        . "\n *"
        . "\n * One distinct, full-colour, self-labelled badge per file extension, in two"
        . "\n * theme variants (light + dark). Each `.ficon-<slug>` rule stores its light and"
        . "\n * dark badge as base64 SVG data-URIs in the `--ev-fi-l` / `--ev-fi-d` custom"
        . "\n * properties; the base `.ficon` rule paints the light variant, and the theme"
        . "\n * overrides at the foot re-point `background-image` for dark. `background-image:"
        . "\n * url(data:…)` is governed by `img-src 'self' data:` (allowed) — CSP-compliant,"
        . "\n * no inline SVG in the DOM. Icons are decorative (`aria-hidden`); file type is"
        . "\n * conveyed by the Type column (design §3.7/§3.8)."
        . "\n * ======================================================================== */\n\n";

    $open = "@layer components {\n"
        . "  .ficon {\n"
        . "    display: inline-block;\n"
        . "    inline-size: 1.25rem;\n"
        . "    block-size: 1.5rem;\n"
        . "    flex: 0 0 auto;\n"
        . "    vertical-align: text-bottom;\n"
        . "    background-repeat: no-repeat;\n"
        . "    background-position: center;\n"
        . "    background-size: contain;\n"
        . "    background-image: var(--ev-fi-l);\n"
        . "  }\n\n"
        . "  /* Per-extension file badges (light + dark data-URIs). Generated. */\n";

    $close = "\n"
        . "  /* Theme switching (design §2.1/§2.3): light is the default; the OS dark\n"
        . "     preference swaps to the dark variant; the explicit data-theme toggle wins\n"
        . "     over the media query via higher specificity. */\n"
        . "  @media (prefers-color-scheme: dark) { .ficon { background-image: var(--ev-fi-d); } }\n"
        . "  :root[data-theme=\"dark\"] .ficon { background-image: var(--ev-fi-d); }\n"
        . "  :root[data-theme=\"light\"] .ficon { background-image: var(--ev-fi-l); }\n"
        . "}\n";

    return evdir_enforce_lf($header . $open . $defs . $close);
}

/**
 * Total bytes of the distinct base64 icon payload (the sum of the encoded blob
 * lengths, excluding CSS scaffolding). With the custom-property layout each
 * blob appears once, so this is the true unique payload (slugs × 2 blobs).
 */
function evdir_icon_payload_bytes(string $iconCss): int
{
    if (preg_match_all('/;base64,([^"]+)/', $iconCss, $m) === false) {
        return 0;
    }

    return array_sum(array_map('strlen', $m[1]));
}

/**
 * Integrity check (design §4.5, issue #16): every slug must have BOTH a light
 * and a dark variant rule in the generated CSS, each backed by a base64 SVG,
 * and the total data-URI count must be exactly slugs × 2. Returns a list of
 * human-readable problems ([] when everything is consistent).
 *
 * @return list<string>
 */
function evdir_icon_integrity_problems(?string $css = null): array
{
    $css ??= evdir_build_icons_css();
    $slugs = EvdirIconRegistry::iconSlugs();
    $problems = [];

    foreach ($slugs as $slug) {
        $pattern = '/\.ficon-' . preg_quote($slug, '/')
            . '\{--ev-fi-l:url\("data:image\/svg\+xml;base64,[^"]+"\);'
            . '--ev-fi-d:url\("data:image\/svg\+xml;base64,[^"]+"\)\}/';
        if (preg_match($pattern, $css) !== 1) {
            $problems[] = "slug '{$slug}' is missing a light and/or dark variant rule";
        }
    }

    $found = substr_count($css, 'data:image/svg+xml;base64,');
    $expected = count($slugs) * 2;
    if ($found !== $expected) {
        $problems[] = "expected {$expected} data-URIs (slugs × 2), found {$found}";
    }

    return $problems;
}

/**
 * Payload report for the icon set. Exposed so a test can assert the numbers.
 *
 * @return array{slugs: int, icons: int, raw_bytes: int, base64_bytes: int, css_bytes: int}
 */
function evdir_icon_report(): array
{
    $css = evdir_build_icons_css();
    $slugs = EvdirIconRegistry::iconSlugs();

    $rawBytes = 0;
    foreach ($slugs as $slug) {
        [$light, $dark] = evdir_icon_variants($slug);
        $rawBytes += strlen($light) + strlen($dark);
    }

    return [
        'slugs' => count($slugs),
        'icons' => count($slugs) * 2,
        'raw_bytes' => $rawBytes,
        'base64_bytes' => evdir_icon_payload_bytes($css),
        'css_bytes' => strlen($css),
    ];
}

/**
 * Generate + integrity-check the icon CSS and write it to 07-icons.css. Fails
 * the build on any integrity problem or if the payload blows the ceiling.
 *
 * @return array{slugs: int, icons: int, raw_bytes: int, base64_bytes: int, css_bytes: int}
 */
function evdir_write_icons_css(): array
{
    $css = evdir_build_icons_css();

    $problems = evdir_icon_integrity_problems($css);
    if ($problems !== []) {
        evdir_fail("icon integrity check failed:\n  - " . implode("\n  - ", $problems));
    }

    $report = evdir_icon_report();
    if ($report['base64_bytes'] > EVDIR_ICON_PAYLOAD_CEILING) {
        evdir_fail(sprintf(
            'icon base64 payload %.1f KB exceeds the %.0f KB ceiling',
            $report['base64_bytes'] / 1024,
            EVDIR_ICON_PAYLOAD_CEILING / 1024,
        ));
    }

    if (!is_dir(dirname(EVDIR_ICONS_CSS))) {
        evdir_fail('icon CSS output directory missing: ' . dirname(EVDIR_ICONS_CSS));
    }
    if (file_put_contents(EVDIR_ICONS_CSS, $css) === false) {
        evdir_fail('could not write ' . EVDIR_ICONS_CSS);
    }

    return $report;
}

// ===========================================================================
// CSS + JS ASSEMBLY (Chunk 7b) — the inlined <style> / <script> inputs
// ===========================================================================
//
// evdir_build_css() concatenates the layer declaration + the ordered partials
// (07-icons.css is generated in-memory here, byte-identical to the on-disk
// file). evdir_build_js() returns app.js. Both are the inputs the Chunk 9
// cutover will inline into the shipped page; for now they are exposed so tests
// can assert them and so the build writes them to build/ for inspection.

/**
 * Light, deterministic CSS minify: strip block comments and collapse blank
 * lines / trailing whitespace. Deliberately conservative — it must NOT break
 * @layer / @media / @container / @supports blocks or `data:` URIs.
 *
 * Safety note on comment stripping: a base64 `data:` payload uses the alphabet
 * [A-Za-z0-9+/=]; `*` is NOT a base64 character, so the token `/` + `*` can
 * never occur inside an icon data-URI. Stripping `/* … *\/` is therefore safe.
 */
function evdir_light_minify_css(string $css): string
{
    $css = preg_replace('#/\*.*?\*/#s', '', $css) ?? $css;
    $css = evdir_enforce_lf($css);
    // Drop trailing whitespace on every line, then collapse blank-line runs.
    $css = preg_replace('/[ \t]+\n/', "\n", $css) ?? $css;
    $css = preg_replace('/\n{2,}/', "\n", $css) ?? $css;

    return trim($css) . "\n";
}

/**
 * Assemble the complete stylesheet string: the single @layer order declaration
 * followed by every partial in EVDIR_CSS_PARTIALS order. 07-icons.css is taken
 * from the generator (not disk) so this function is self-contained and
 * deterministic regardless of build ordering. Light-minified at the end.
 *
 * Determinism: no timestamps, fixed partial order, LF only — two runs against
 * the same source tree produce byte-identical output.
 */
function evdir_build_css(): string
{
    $parts = [EVDIR_CSS_LAYER_DECL];

    foreach (EVDIR_CSS_PARTIALS as $name) {
        if ($name === '07-icons.css') {
            // Build-generated partial (already @layer components-scoped).
            $parts[] = evdir_build_icons_css();
            continue;
        }

        $path = EVDIR_CSS_DIR . '/' . $name;
        if (!is_file($path)) {
            evdir_fail("CSS partial not found: {$path}");
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            evdir_fail("could not read CSS partial {$path}");
        }
        $parts[] = evdir_enforce_lf($raw);
    }

    return evdir_light_minify_css(implode("\n", $parts));
}

/**
 * Return the vanilla interaction layer (src/assets/app.js), LF-normalised. Kept
 * verbatim (no minify) so it stays safe and deterministic — app.js is already
 * a compact single IIFE with no dependencies.
 */
function evdir_build_js(): string
{
    if (!is_file(EVDIR_APP_JS)) {
        evdir_fail('app.js not found: ' . EVDIR_APP_JS);
    }
    $js = file_get_contents(EVDIR_APP_JS);
    if ($js === false) {
        evdir_fail('could not read ' . EVDIR_APP_JS);
    }

    return evdir_enforce_lf(rtrim($js, "\n") . "\n");
}

// ===========================================================================
// SINGLE-FILE APP ASSEMBLY (Chunk 8) — template audit, config wrap, asset embed
// ===========================================================================

/**
 * Output-escaping audit of the accessible template (docs/plans/02-security.md
 * §3.7). Tokenises page.php and fails the build if:
 *   - any `<?=` echo does not begin with `Html::` (the escaping funnel) — the
 *     only whitelisted raw echoes are `$inlineCss` / `$inlineJs`, which are
 *     build-trusted asset strings, never request data;
 *   - a `<?php echo` / `echo` statement is used (must be `<?=` + Html::);
 *   - any inline HTML carries a `style="` attribute or an `onclick` handler.
 * Comments are ignored (the tokeniser skips T_COMMENT/T_DOC_COMMENT), so prose
 * in the docblock that mentions `<?=` / `style="` cannot trip the audit.
 */
function evdir_audit_template(string $path): void
{
    if (!is_file($path)) {
        evdir_fail("template not found for audit: {$path}");
    }
    $src = file_get_contents($path);
    if ($src === false) {
        evdir_fail("could not read template {$path}");
    }

    $tokens = token_get_all($src);
    $n = count($tokens);
    $problems = [];

    for ($i = 0; $i < $n; $i++) {
        $tok = $tokens[$i];

        if (is_array($tok) && $tok[0] === T_OPEN_TAG_WITH_ECHO) {
            // Find the first meaningful token after `<?=`.
            $j = $i + 1;
            while ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }
            $next = $tokens[$j] ?? null;

            $ok = false;
            if (is_array($next) && $next[0] === T_VARIABLE
                && ($next[1] === '$inlineCss' || $next[1] === '$inlineJs')
            ) {
                $ok = true;
            } elseif (is_array($next) && $next[0] === T_STRING && $next[1] === 'Html') {
                // must be `Html::`
                $k = $j + 1;
                while ($k < $n && is_array($tokens[$k]) && $tokens[$k][0] === T_WHITESPACE) {
                    $k++;
                }
                if (isset($tokens[$k]) && is_array($tokens[$k]) && $tokens[$k][0] === T_DOUBLE_COLON) {
                    $ok = true;
                }
            }

            if (!$ok) {
                $where = is_array($next) ? (string) ($next[1] ?? '') : (string) $next;
                $line = is_array($next) ? (int) ($next[2] ?? 0) : 0;
                $problems[] = "raw `<?=` not routed through Html:: (near '{$where}', line {$line})";
            }
            continue;
        }

        if (is_array($tok) && $tok[0] === T_ECHO) {
            $problems[] = "use of `echo` at line {$tok[2]} — every emit must be `<?= Html::…`";
            continue;
        }

        if (is_array($tok) && $tok[0] === T_INLINE_HTML) {
            if (preg_match('/\sstyle\s*=\s*"/i', $tok[1]) === 1) {
                $problems[] = "inline style=\"\" attribute in markup near line {$tok[2]}";
            }
            if (stripos($tok[1], 'onclick') !== false) {
                $problems[] = "inline onclick handler in markup near line {$tok[2]}";
            }
        }
    }

    if ($problems !== []) {
        evdir_fail("template audit failed (src/template/page.php):\n  - " . implode("\n  - ", $problems));
    }
}

/**
 * Wrap the user-editable config block (src/00-header.php) into a factory
 * function `evdir_user_config(): EvdirConfig` for the single-file build. The
 * `return new EvdirConfig(...)` literal — and its BEGIN/END USER CONFIG
 * sentinels — are preserved verbatim so operators can still edit the built
 * file between the sentinels. `<?php` and any `declare` are stripped.
 */
function evdir_build_user_config_fn(): string
{
    if (!is_file(EVDIR_USER_CONFIG_FILE)) {
        evdir_fail('user config not found: ' . EVDIR_USER_CONFIG_FILE);
    }
    $raw = file_get_contents(EVDIR_USER_CONFIG_FILE);
    if ($raw === false) {
        evdir_fail('could not read ' . EVDIR_USER_CONFIG_FILE);
    }

    $body = evdir_strip_php_artifacts($raw);

    return "// ----- user configuration (from src/00-header.php) -----\n"
        . "// Edit the values between the USER CONFIG sentinels below, then re-run\n"
        . "// `php build.php` (or edit this built copy directly and skip the rebuild).\n"
        . "function evdir_user_config(): EvdirConfig\n{\n"
        . $body
        . "}\n";
}

/**
 * The inlined-asset constant block: the assembled CSS and app.js, base64-encoded
 * so the CSS's `data:` URIs, braces and quotes cannot collide with any PHP
 * string delimiter (the base64 alphabet [A-Za-z0-9+/=] contains no quote or
 * backslash, so a single-quoted literal is exact and safe). The bootstrap
 * base64_decode()s each ONCE per request and hands the strings to EvdirView,
 * which stamps them into the nonce'd <style>/<script>.
 */
function evdir_build_asset_constants(string $css, string $js): string
{
    return "// ----- inlined assets (assembled CSS + app.js, base64-embedded) -----\n"
        . "// Decoded once at bootstrap and inlined into the nonce'd <style>/<script>.\n"
        . "// base64 keeps the CSS `data:`/braces/quotes from colliding with PHP delimiters.\n"
        . 'const EVDIR_INLINE_CSS_B64 = ' . "'" . base64_encode($css) . "';\n"
        . 'const EVDIR_INLINE_JS_B64 = ' . "'" . base64_encode($js) . "';\n";
}

/**
 * The runtime bootstrap appended to the very end of build/preview.php: build the
 * user config, decode the inlined assets, and run the dispatcher.
 */
function evdir_build_bootstrap(): string
{
    return "// ----- runtime bootstrap — the single entry point -----\n"
        . "\$__evdirConfig = function_exists('evdir_user_config') ? evdir_user_config() : EvdirConfig::fromDefaults();\n"
        . "(new EvdirDispatcher(\n"
        . "    \$__evdirConfig,\n"
        . "    (string) base64_decode(EVDIR_INLINE_CSS_B64),\n"
        . "    (string) base64_decode(EVDIR_INLINE_JS_B64),\n"
        . "))->run();\n";
}

function evdir_build(): void
{
    if (!is_dir(EVDIR_SRC_DIR)) {
        evdir_fail('src/ directory not found at ' . EVDIR_SRC_DIR);
    }

    // Output-escaping audit of the template BEFORE anything is assembled, so a
    // by-construction escaping violation fails the build (security §3.7).
    evdir_audit_template(EVDIR_TEMPLATE_FILE);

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
        // This IS the shipped single-file build: the complete application (all
        // classes, the accessible template, and the inlined CSS/JS/SVG-icon
        // assets) assembled into one drop-in file. Deploy this file alone.
        // The user-editable configuration is the `EvdirConfig(...)` block below,
        // between the "BEGIN/END USER CONFIG" markers.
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

    // Icon system (issue #16): generate + integrity-check 07-icons.css from
    // EvdirIconRegistry, then assemble the inlined CSS + app.js. These are the
    // exact bytes embedded (base64) into the single-file build below.
    $iconReport = evdir_write_icons_css();
    $cssOut = evdir_build_css();
    $jsOut = evdir_build_js();

    // Runtime floor guard (PHP 8.4) + the assembled COMPLETE single-file app:
    // the concatenated classes (including the template function), the
    // base64-embedded assets, the wrapped user-config factory, and the bootstrap
    // that instantiates and runs the dispatcher. build/preview.php is a runnable
    // entry point servable with `php -S 127.0.0.1:PORT build/preview.php`.
    $guard = 'if (PHP_VERSION_ID < ' . EVDIR_PHP_FLOOR_ID
        . ") { die('phpEvoDirLis requires PHP 8.4+'); }\n";

    $output = "<?php\n\ndeclare(strict_types=1);\n\n"
        . $guard . "\n"
        . $banner . "\n"
        . $body . "\n"
        . evdir_build_asset_constants($cssOut, $jsOut) . "\n"
        . evdir_build_user_config_fn() . "\n"
        . evdir_build_bootstrap();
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

    // Also write the standalone CSS/JS to build/ for inspection (not inlined
    // here — build/preview.php already carries them base64-embedded).
    if (file_put_contents(EVDIR_OUT_CSS, $cssOut) === false) {
        evdir_fail('could not write ' . EVDIR_OUT_CSS);
    }
    if (file_put_contents(EVDIR_OUT_JS, $jsOut) === false) {
        evdir_fail('could not write ' . EVDIR_OUT_JS);
    }

    fwrite(STDOUT, sprintf(
        "[build.php] OK — wrote %s (%d bytes)\n"
        . "  included: %s\n"
        . "  skipped:  %s\n"
        . "  source commit: %s\n"
        . "  icons: %d slugs × 2 variants = %d icons\n"
        . "  raw SVG payload: %.2f KB | base64 payload: %.2f KB (ceiling %.0f KB)\n"
        . "  wrote %s (%.2f KB)\n"
        . "  wrote %s (%.2f KB) | wrote %s (%.2f KB)\n",
        EVDIR_OUT_FILE,
        strlen($output),
        $included === [] ? '(none)' : implode(', ', $included),
        $skipped === [] ? '(none)' : implode(', ', $skipped),
        $stamp,
        $iconReport['slugs'],
        $iconReport['icons'],
        $iconReport['raw_bytes'] / 1024,
        $iconReport['base64_bytes'] / 1024,
        EVDIR_ICON_PAYLOAD_CEILING / 1024,
        EVDIR_ICONS_CSS,
        $iconReport['css_bytes'] / 1024,
        EVDIR_OUT_CSS,
        strlen($cssOut) / 1024,
        EVDIR_OUT_JS,
        strlen($jsOut) / 1024,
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
