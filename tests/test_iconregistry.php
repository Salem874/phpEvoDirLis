<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/IconRegistry.php';

/*
 * Tests for EvdirIconRegistry — the extension → category whitelist, the
 * per-extension icon slugs, the per-category band colours, and the human type
 * labels that make the icons redundant for AT (docs/plans/03-design.md §4,
 * §3.8; issue #16). Pure static methods, no fixtures needed.
 */

// ── categories() : the 30 category slugs, unique ────────────────────────────

test('categories() returns exactly 30 unique slugs', function (): void {
    $cats = EvdirIconRegistry::categories();
    assert_eq(30, count($cats), 'design §4.2 mandates 30 categories');
    assert_eq(30, count(array_unique($cats)), 'category slugs must be unique');
    assert_true(in_array('folder', $cats, true), 'folder must be a category');
    assert_true(in_array('generic', $cats, true), 'generic must be a category');
});

// ── category() : the §4.3 mapping, spot-checked across every family ──────────

test('category() maps extensions across all families per §4.3', function (): void {
    $cases = [
        // image family
        'jpg' => 'image', 'jpeg' => 'image', 'png' => 'image', 'gif' => 'image',
        'webp' => 'image', 'avif' => 'image', 'heic' => 'image', 'bmp' => 'image',
        'tga' => 'image', 'jxl' => 'image', 'qoi' => 'image',
        'svg' => 'image-vector', 'eps' => 'image-vector', 'cdr' => 'image-vector',
        'cr2' => 'image-raw', 'nef' => 'image-raw', 'dng' => 'image-raw',
        'arw' => 'image-raw', 'x3f' => 'image-raw',
        // video / audio
        'mkv' => 'video', 'webm' => 'video', 'mp4' => 'video', 'mov' => 'video',
        'mts' => 'video', 'divx' => 'video',
        'opus' => 'audio', 'flac' => 'audio', 'mp3' => 'audio', 'wav' => 'audio',
        'ape' => 'audio', 'm4b' => 'audio',
        // archive / package
        'zst' => 'archive', '7z' => 'archive', 'zip' => 'archive', 'gz' => 'archive',
        'lzh' => 'archive', 'sit' => 'archive',
        'deb' => 'package', 'whl' => 'package', 'jar' => 'package', 'dmg' => 'package',
        'appimage' => 'package', 'nupkg' => 'package',
        // code / web / data / config
        'py' => 'code', 'go' => 'code', 'rs' => 'code', 'c' => 'code', 'sh' => 'code',
        'zig' => 'code', 'rkt' => 'code', 'psm1' => 'code',
        'ts' => 'web', 'tsx' => 'web', 'html' => 'web', 'css' => 'web', 'js' => 'web',
        'vue' => 'web', 'pug' => 'web', 'ejs' => 'web',
        'json' => 'data', 'yaml' => 'data', 'yml' => 'data', 'toml' => 'data', 'csv' => 'data',
        'parquet' => 'data', 'cbor' => 'data', 'proto' => 'data',
        'ini' => 'config', 'env' => 'config', 'tf' => 'config',
        'reg' => 'config', 'desktop' => 'config',
        // office
        'xlsx' => 'spreadsheet', 'xls' => 'spreadsheet', 'ods' => 'spreadsheet',
        'xltx' => 'spreadsheet', 'numbers' => 'spreadsheet',
        'docx' => 'document', 'doc' => 'document', 'odt' => 'document', 'rtf' => 'document',
        'pages' => 'document', 'hwp' => 'document',
        'pdf' => 'pdf', 'xps' => 'pdf', 'oxps' => 'pdf',
        'pptx' => 'presentation', 'ppt' => 'presentation', 'odp' => 'presentation',
        'potx' => 'presentation',
        'txt' => 'text', 'log' => 'text', 'srt' => 'text', 'vtt' => 'text',
        'md' => 'markup-doc', 'rst' => 'markup-doc', 'adoc' => 'markup-doc',
        'tex' => 'markup-doc', 'textile' => 'markup-doc',
        'ipynb' => 'notebook', 'rmd' => 'notebook', 'qmd' => 'notebook',
        'epub' => 'ebook', 'mobi' => 'ebook', 'cbz' => 'ebook', 'azw3' => 'ebook',
        'woff2' => 'font', 'ttf' => 'font', 'otf' => 'font', 'bdf' => 'font',
        'psd' => 'design', 'fig' => 'design', 'ai' => 'design', 'kra' => 'design',
        'blend' => '3d', 'glb' => '3d', 'stl' => '3d', 'obj' => '3d', 'usdz' => '3d',
        'dwg' => 'cad', 'dxf' => 'cad', 'step' => 'cad', 'rvt' => 'cad',
        'sqlite' => 'database', 'db' => 'database', 'sql' => 'database', 'dbf' => 'database',
        'iso' => 'disk-image', 'img' => 'disk-image', 'vmdk' => 'disk-image', 'qcow2' => 'disk-image',
        'pem' => 'certificate', 'crt' => 'certificate', 'der' => 'certificate', 'csr' => 'certificate',
        'exe' => 'executable', 'dll' => 'executable', 'so' => 'executable', 'ko' => 'executable',
    ];

    foreach ($cases as $ext => $want) {
        assert_eq($want, EvdirIconRegistry::category($ext), "category('{$ext}')");
    }
});

// ── tie-breaks (§4.3) ───────────────────────────────────────────────────────

test("tie-break: .ts → web (TypeScript, not MPEG-TS video)", function (): void {
    assert_eq('web', EvdirIconRegistry::category('ts'));
});

test("tie-break: .key → key (PEM key material, not Keynote presentation)", function (): void {
    assert_eq('key', EvdirIconRegistry::category('key'));
});

test("tie-break: .wasm → web and .bin → disk-image", function (): void {
    assert_eq('web', EvdirIconRegistry::category('wasm'));
    assert_eq('disk-image', EvdirIconRegistry::category('bin'));
});

// ── dotfile / extensionless basename matches ────────────────────────────────

test('extensionless & dotfile basenames map correctly', function (): void {
    assert_eq('config', EvdirIconRegistry::category('dockerfile'));
    assert_eq('config', EvdirIconRegistry::category('makefile'));
    assert_eq('config', EvdirIconRegistry::category('.gitignore'));
    assert_eq('config', EvdirIconRegistry::category('.env'));
    assert_eq('config', EvdirIconRegistry::category('.editorconfig'));
    assert_eq('document', EvdirIconRegistry::category('license'));
    assert_eq('markup-doc', EvdirIconRegistry::category('readme'));
    assert_eq('markup-doc', EvdirIconRegistry::category('changelog'));
    // other dotfiles fall through to their extension entry after the leading dot
    assert_eq('config', EvdirIconRegistry::category('.gitattributes'));
});

// ── case-insensitivity ──────────────────────────────────────────────────────

test('category() is case-insensitive', function (): void {
    assert_eq('pdf', EvdirIconRegistry::category('PDF'));
    assert_eq('image', EvdirIconRegistry::category('JPG'));
    assert_eq('image', EvdirIconRegistry::category('PnG'));
    assert_eq('config', EvdirIconRegistry::category('Dockerfile'));
});

// ── unknown / empty / null → generic ────────────────────────────────────────

test('unknown, empty and null extensions fall back to generic', function (): void {
    assert_eq('generic', EvdirIconRegistry::category('zzzznotathing'));
    assert_eq('generic', EvdirIconRegistry::category(''));
    assert_eq('generic', EvdirIconRegistry::category('   '));
    assert_eq('generic', EvdirIconRegistry::category(null));
});

// ── comprehensive coverage: the expanded map is genuinely large ─────────────

test('the extension map covers a comprehensive set (many families)', function (): void {
    // Count distinct extensions that resolve to a non-generic category by
    // probing the slug set (each slug is a mapped extension, minus folder/generic).
    $slugs = EvdirIconRegistry::iconSlugs();
    $mappedExts = array_values(array_filter(
        $slugs,
        static fn (string $s): bool => $s !== 'folder' && $s !== 'generic',
    ));
    assert_true(
        count($mappedExts) > 200,
        'expected a comprehensive extension map (>200), got ' . count($mappedExts),
    );
    printf("# extension map covers %d extensions\n", count($mappedExts));
});

// ── iconSlug() : CSS-safe slugs, digit-leading OK, unknown → generic ────────

test('iconSlug() returns safe slugs; UPPER→lower; unknown/empty/null → generic', function (): void {
    // digit-leading extensions are fine (the class is always prefixed ficon-)
    assert_eq('7z', EvdirIconRegistry::iconSlug('7z'));
    assert_eq('3ds', EvdirIconRegistry::iconSlug('3ds'));
    // case-folding
    assert_eq('jpg', EvdirIconRegistry::iconSlug('JPG'));
    assert_eq('pdf', EvdirIconRegistry::iconSlug('PDF'));
    // leading dot stripped
    assert_eq('gitignore', EvdirIconRegistry::iconSlug('.gitignore'));
    // tie-break extensions keep their own slug (colour comes from category())
    assert_eq('ts', EvdirIconRegistry::iconSlug('ts'));
    assert_eq('bin', EvdirIconRegistry::iconSlug('bin'));
    // unknown / empty / null degrade to generic
    assert_eq('generic', EvdirIconRegistry::iconSlug('zzzznotathing'));
    assert_eq('generic', EvdirIconRegistry::iconSlug(''));
    assert_eq('generic', EvdirIconRegistry::iconSlug('   '));
    assert_eq('generic', EvdirIconRegistry::iconSlug(null));
});

test('iconSlug() never emits a character outside [a-z0-9] for its slug', function (): void {
    foreach (['pdf', 'JPG', '7z', '.gitignore', 'C++ish!', 'a b c', 'weird.ext'] as $probe) {
        $slug = EvdirIconRegistry::iconSlug($probe);
        assert_eq(
            1,
            preg_match('/^[a-z0-9]+$/', $slug),
            "iconSlug('{$probe}') = '{$slug}' must be [a-z0-9]+",
        );
    }
});

// ── iconSlugs() : the full sorted slug set that has icons ───────────────────

test('iconSlugs() is a sorted, unique, [a-z0-9] set including folder + generic', function (): void {
    $slugs = EvdirIconRegistry::iconSlugs();
    assert_true(count($slugs) > 200, 'expected >200 icon slugs, got ' . count($slugs));
    assert_eq(count($slugs), count(array_unique($slugs)), 'slugs must be unique');
    assert_true(in_array('folder', $slugs, true), 'folder icon slug present');
    assert_true(in_array('generic', $slugs, true), 'generic icon slug present');

    $sorted = $slugs;
    sort($sorted);
    assert_eq($sorted, $slugs, 'iconSlugs() must be returned sorted (determinism)');

    foreach ($slugs as $slug) {
        assert_eq(
            1,
            preg_match('/^[a-z0-9]+$/', $slug),
            "slug '{$slug}' must be [a-z0-9]+ so .ficon-<slug> is a valid class",
        );
    }
    printf("# iconSlugs(): %d slugs\n", count($slugs));
});

test('every iconSlug() return value is a member of iconSlugs()', function (): void {
    $set = array_fill_keys(EvdirIconRegistry::iconSlugs(), true);
    foreach (['pdf', 'jpg', '7z', 'docx', 'unknownzz', '', 'ts', 'bin', 'key'] as $probe) {
        $slug = EvdirIconRegistry::iconSlug($probe);
        assert_true(isset($set[$slug]), "iconSlug('{$probe}')='{$slug}' must be a known icon slug");
    }
});

// ── colors() : a light + dark band pair for every category ──────────────────

test('colors() gives a valid #rrggbb light+dark pair for every category', function (): void {
    $colors = EvdirIconRegistry::colors();
    foreach (EvdirIconRegistry::categories() as $cat) {
        assert_true(isset($colors[$cat]), "colors() must define a pair for '{$cat}'");
        [$light, $dark] = $colors[$cat];
        assert_eq(1, preg_match('/^#[0-9a-f]{6}$/', $light), "colors()['{$cat}'] light must be #rrggbb");
        assert_eq(1, preg_match('/^#[0-9a-f]{6}$/', $dark), "colors()['{$cat}'] dark must be #rrggbb");
    }
    // no stray colour keys outside the category set
    foreach (array_keys($colors) as $cat) {
        assert_true(
            in_array($cat, EvdirIconRegistry::categories(), true),
            "colors() key '{$cat}' is not a known category",
        );
    }
});

// ── label() : non-empty, human, for every category ──────────────────────────

test('label() returns a non-empty human label for every category', function (): void {
    foreach (EvdirIconRegistry::categories() as $cat) {
        $label = EvdirIconRegistry::label($cat);
        assert_true(is_string($label) && $label !== '', "label('{$cat}') must be non-empty");
    }
    // a few concrete expectations (category-level; unchanged by the badge redesign)
    assert_eq('Folder', EvdirIconRegistry::label('folder'));
    assert_eq('PDF document', EvdirIconRegistry::label('pdf'));
    assert_eq('Archive', EvdirIconRegistry::label('archive'));
    assert_eq('Source code', EvdirIconRegistry::label('code'));
    assert_eq('Spreadsheet', EvdirIconRegistry::label('spreadsheet'));
    assert_eq('File', EvdirIconRegistry::label('generic'));
    // an unrecognised slug degrades to the generic label, never empty
    assert_eq('File', EvdirIconRegistry::label('not-a-category'));
});
