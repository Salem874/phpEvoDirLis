<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Config.php';

test('EvdirConfig::fromDefaults returns a readonly EvdirConfig', function (): void {
    $config = EvdirConfig::fromDefaults();
    assert_true($config instanceof EvdirConfig);

    $reflection = new ReflectionClass($config);
    assert_true($reflection->getProperty('startDirectory')->isReadOnly(), 'startDirectory must be readonly');
    assert_true($reflection->getProperty('passwordHash')->isReadOnly(), 'passwordHash must be readonly');
});

test('default allowedUploadMimeTypes excludes text/plain and text/html', function (): void {
    $config = EvdirConfig::fromDefaults();
    assert_false(in_array('text/plain', $config->allowedUploadMimeTypes, true), 'text/plain must not be allowlisted (V2)');
    assert_false(in_array('text/html', $config->allowedUploadMimeTypes, true), 'text/html must not be allowlisted (V2)');
});

test('default allowedUploadExtensions excludes php and other executable types', function (): void {
    $config = EvdirConfig::fromDefaults();
    foreach (['php', 'phtml', 'phar', 'pht', 'php3', 'php4', 'php5', 'html', 'htm', 'exe', 'sh'] as $dangerous) {
        assert_false(
            in_array($dangerous, $config->allowedUploadExtensions, true),
            "allowedUploadExtensions must not contain '{$dangerous}'",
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
