<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/IconRegistry.php';

/*
 * Tests for EvdirIconRegistry — the extension → category whitelist and the
 * human type labels that make the icons redundant for AT (docs/plans/03-design.md
 * §4.3, §3.8). Pure static methods, no fixtures needed.
 */

// ── categories() : exactly the 30 slugs, unique ─────────────────────────────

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
        'svg' => 'image-vector', 'eps' => 'image-vector',
        'cr2' => 'image-raw', 'nef' => 'image-raw', 'dng' => 'image-raw',
        // video / audio
        'mkv' => 'video', 'webm' => 'video', 'mp4' => 'video', 'mov' => 'video',
        'opus' => 'audio', 'flac' => 'audio', 'mp3' => 'audio', 'wav' => 'audio',
        // archive / package
        'zst' => 'archive', '7z' => 'archive', 'zip' => 'archive', 'gz' => 'archive',
        'deb' => 'package', 'whl' => 'package', 'jar' => 'package', 'dmg' => 'package',
        // code / web / data / config
        'py' => 'code', 'go' => 'code', 'rs' => 'code', 'c' => 'code', 'sh' => 'code',
        'ts' => 'web', 'tsx' => 'web', 'html' => 'web', 'css' => 'web', 'js' => 'web',
        'json' => 'data', 'yaml' => 'data', 'yml' => 'data', 'toml' => 'data', 'csv' => 'data',
        'ini' => 'config', 'env' => 'config', 'tf' => 'config',
        // office
        'xlsx' => 'spreadsheet', 'xls' => 'spreadsheet', 'ods' => 'spreadsheet',
        'docx' => 'document', 'doc' => 'document', 'odt' => 'document', 'rtf' => 'document',
        'pdf' => 'pdf',
        'pptx' => 'presentation', 'ppt' => 'presentation', 'odp' => 'presentation',
        'txt' => 'text', 'log' => 'text',
        'md' => 'markup-doc', 'rst' => 'markup-doc', 'adoc' => 'markup-doc',
        'ipynb' => 'notebook', 'rmd' => 'notebook',
        'epub' => 'ebook', 'mobi' => 'ebook', 'cbz' => 'ebook',
        'woff2' => 'font', 'ttf' => 'font', 'otf' => 'font',
        'psd' => 'design', 'fig' => 'design', 'ai' => 'design',
        'blend' => '3d', 'glb' => '3d', 'stl' => '3d', 'obj' => '3d',
        'dwg' => 'cad', 'dxf' => 'cad', 'step' => 'cad',
        'sqlite' => 'database', 'db' => 'database', 'sql' => 'database',
        'iso' => 'disk-image', 'img' => 'disk-image', 'vmdk' => 'disk-image',
        'pem' => 'certificate', 'crt' => 'certificate', 'der' => 'certificate',
        'exe' => 'executable', 'dll' => 'executable', 'so' => 'executable',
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

// ── label() : non-empty, human, for every category ──────────────────────────

test('label() returns a non-empty human label for every category', function (): void {
    foreach (EvdirIconRegistry::categories() as $cat) {
        $label = EvdirIconRegistry::label($cat);
        assert_true(is_string($label) && $label !== '', "label('{$cat}') must be non-empty");
    }
    // a few concrete expectations
    assert_eq('Folder', EvdirIconRegistry::label('folder'));
    assert_eq('PDF document', EvdirIconRegistry::label('pdf'));
    assert_eq('Archive', EvdirIconRegistry::label('archive'));
    assert_eq('Source code', EvdirIconRegistry::label('code'));
    assert_eq('Spreadsheet', EvdirIconRegistry::label('spreadsheet'));
    assert_eq('File', EvdirIconRegistry::label('generic'));
    // an unrecognised slug degrades to the generic label, never empty
    assert_eq('File', EvdirIconRegistry::label('not-a-category'));
});
