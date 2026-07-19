<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Config.php';
// EvdirUpload (+ its deps) for the allowlist-consistency regression guard below.
require_once __DIR__ . '/../src/Enums.php';
require_once __DIR__ . '/../src/View.php';
require_once __DIR__ . '/../src/Path.php';
require_once __DIR__ . '/../src/Upload.php';

test('EvdirConfig::fromDefaults returns a readonly EvdirConfig', function (): void {
    $config = EvdirConfig::fromDefaults();
    assert_true($config instanceof EvdirConfig);

    $reflection = new ReflectionClass($config);
    assert_true($reflection->getProperty('startDirectory')->isReadOnly(), 'startDirectory must be readonly');
    assert_true($reflection->getProperty('passwordHash')->isReadOnly(), 'passwordHash must be readonly');
});

test('default allowedUploadMimeTypes excludes in-origin-executable types (html, svg)', function (): void {
    $config = EvdirConfig::fromDefaults();
    // text/html and image/svg+xml execute script in the site origin when served
    // statically (issue #17) — they must never be allowlisted.
    assert_false(in_array('text/html', $config->allowedUploadMimeTypes, true), 'text/html must not be allowlisted');
    assert_false(in_array('image/svg+xml', $config->allowedUploadMimeTypes, true), 'image/svg+xml must not be allowlisted (#17)');
    // text/plain IS allowed (issue #18) so txt/md/csv uploads work; this is safe
    // because the executable-extension denylist rejects php/etc. before the MIME
    // check, so text/plain cannot reintroduce PHP upload.
    assert_true(in_array('text/plain', $config->allowedUploadMimeTypes, true), 'text/plain must be allowlisted so txt/md/csv work (#18)');
});

test('default allowedUploadExtensions excludes php, html AND svg (in-origin executable)', function (): void {
    $config = EvdirConfig::fromDefaults();
    foreach (['php', 'phtml', 'phar', 'pht', 'php3', 'php4', 'php5', 'html', 'htm', 'svg', 'exe', 'sh'] as $dangerous) {
        assert_false(
            in_array($dangerous, $config->allowedUploadExtensions, true),
            "allowedUploadExtensions must not contain '{$dangerous}'",
        );
    }
});

test('every allowlisted upload extension has a reachable MIME pairing (#18)', function (): void {
    // Regression guard: an extension on the allowlist whose EXTENSION_MIME_MAP
    // rows are all absent from allowedUploadMimeTypes can never be uploaded.
    $config = EvdirConfig::fromDefaults();
    $ref = new ReflectionClass('EvdirUpload');
    $map = $ref->getConstant('EXTENSION_MIME_MAP');
    foreach ($config->allowedUploadExtensions as $ext) {
        if (!isset($map[$ext])) {
            continue; // no content-type constraint for this ext
        }
        $reachable = array_intersect($map[$ext], $config->allowedUploadMimeTypes);
        assert_true(
            $reachable !== [],
            "extension '{$ext}' is advertised but none of its MIME types are allowlisted",
        );
    }
});

test('default passwordHash is empty string, not a plaintext password', function (): void {
    $config = EvdirConfig::fromDefaults();
    assert_eq('', $config->passwordHash);
});

test('src/00-header.php contains the sentinel markers and the EvdirConfig factory call', function (): void {
    $path = __DIR__ . '/../src/00-header.php';
    assert_true(is_file($path), 'src/00-header.php must exist');

    $contents = file_get_contents($path);
    assert_true($contents !== false, 'src/00-header.php must be readable');

    assert_true(
        str_contains($contents, '// ===== BEGIN USER CONFIG (safe to edit) ====='),
        'missing BEGIN USER CONFIG sentinel',
    );
    assert_true(
        str_contains($contents, '// ===== END USER CONFIG ====='),
        'missing END USER CONFIG sentinel',
    );
    assert_true(
        str_contains($contents, 'return new EvdirConfig('),
        'missing "return new EvdirConfig(" factory call',
    );
});
