<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Enums.php';
require_once __DIR__ . '/../src/Config.php';
require_once __DIR__ . '/../src/Path.php';
require_once __DIR__ . '/../src/Upload.php';
require_once __DIR__ . '/../src/Archive.php';

/*
 * Tests for EvdirArchive — zip-slip-safe, zip-bomb-capped extraction (Chunk 6).
 *
 * ZipArchive works in CLI, so real archives are built in each test (including a
 * `../` traversal entry, a symlink entry, and a high-ratio bomb entry) and fed
 * to extract(). The critical guarantee — a hostile entry writes NOTHING outside
 * the jail — is asserted by checking the jail's parent directory afterwards. A
 * real jail is built under tests/tmp/arch_<uniqid>/ and torn down on shutdown.
 */

/** Recursively remove a tree (unlinking symlinks without following). */
function evdir_arch_rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);
        }

        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        if (is_link($p)) {
            @unlink($p);
        } elseif (is_dir($p)) {
            evdir_arch_rrmdir($p);
        } else {
            @unlink($p);
        }
    }
    @rmdir($dir);
}

/** Valid PNG bytes (allowed extension + small, so it never trips a cap). */
function evdir_arch_png(): string
{
    if (function_exists('imagecreatetruecolor')) {
        $im = imagecreatetruecolor(3, 3);
        imagefill($im, 0, 0, imagecolorallocate($im, 30, 60, 90));
        ob_start();
        imagepng($im);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);
        if ($bytes !== '') {
            return $bytes;
        }
    }

    return (string) base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
        true,
    );
}

/** A fresh, unique .zip path in $dir. */
function evdir_arch_zippath(string $dir): string
{
    return $dir . '/z_' . bin2hex(random_bytes(6)) . '.zip';
}

// ── Fixture ──────────────────────────────────────────────────────────────────
$archBase = __DIR__ . '/tmp/arch_' . uniqid('', true);
$archJail = $archBase . '/jail';
$archZips = $archBase . '/zips';
mkdir($archJail, 0755, true);
mkdir($archZips, 0755, true);
// A sentinel one level above the jail — a zip-slip must never touch it.
file_put_contents($archBase . '/sentinel.txt', "SENTINEL\n");

register_shutdown_function(static function () use ($archBase): void {
    evdir_arch_rrmdir($archBase);
});

/** Make an EvdirArchive with optional cap overrides. */
function evdir_arch_maker(string $jail, EvdirConfig $cfg = new EvdirConfig(), int $maxEntries = EvdirArchive::MAX_ENTRIES, int $maxEntryBytes = EvdirArchive::MAX_ENTRY_BYTES, int $maxTotalBytes = EvdirArchive::MAX_TOTAL_BYTES, int $maxRatio = EvdirArchive::MAX_RATIO): EvdirArchive
{
    return new EvdirArchive($cfg, new EvdirPath($jail), $maxEntries, $maxEntryBytes, $maxTotalBytes, $maxRatio);
}

// ── Clean archive ─────────────────────────────────────────────────────────────

test('archive: clean zip extracts inside the jail only', function () use ($archBase, $archJail, $archZips): void {
    $png = evdir_arch_png();
    $zp = evdir_arch_zippath($archZips);
    $z = new ZipArchive();
    $z->open($zp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('a.png', $png);
    $z->addFromString('sub/b.png', $png);
    $z->close();

    $ok = evdir_arch_maker($archJail)->extract($zp, '');
    assert_true($ok, 'clean extraction returns true');
    assert_true(is_file($archJail . '/a.png'), 'a.png landed in the jail');
    assert_true(is_file($archJail . '/sub/b.png'), 'nested sub/b.png landed in the jail');
    assert_eq($png, file_get_contents($archJail . '/a.png'), 'bytes preserved');
    // Nothing escaped.
    assert_false(file_exists($archBase . '/a.png'), 'nothing written above the jail');
    assert_true(is_file($archBase . '/sentinel.txt'), 'sentinel untouched');

    @unlink($archJail . '/a.png');
    evdir_arch_rrmdir($archJail . '/sub');
});

test('archive: clean zip extracts into a jail subdirectory', function () use ($archJail, $archZips): void {
    $png = evdir_arch_png();
    $zp = evdir_arch_zippath($archZips);
    $z = new ZipArchive();
    $z->open($zp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('c.png', $png);
    $z->close();

    $ok = evdir_arch_maker($archJail)->extract($zp, 'target');
    assert_true($ok, 'extraction into a (created) subdir returns true');
    assert_true(is_file($archJail . '/target/c.png'), 'c.png landed under target/');

    evdir_arch_rrmdir($archJail . '/target');
});

// ── Zip-slip: the RCE-critical rejections ────────────────────────────────────

test('archive: entry ../../pwn.php → false, nothing escapes the jail', function () use ($archBase, $archJail, $archZips): void {
    $zp = evdir_arch_zippath($archZips);
    $z = new ZipArchive();
    $z->open($zp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('../../pwn.php', "<?php echo 'pwned';");
    $z->close();

    $before = scandir(dirname($archBase));
    $ok = evdir_arch_maker($archJail)->extract($zp, '');
    assert_false($ok, 'zip-slip extraction must return false');
    assert_false(file_exists($archBase . '/pwn.php'), 'no pwn.php one level up');
    assert_false(file_exists(dirname($archBase) . '/pwn.php'), 'no pwn.php two levels up');
    assert_false(file_exists($archJail . '/pwn.php'), 'no pwn.php in the jail either');
    assert_eq($before, scandir(dirname($archBase)), 'the jail grandparent dir is unchanged');
});

test('archive: entry ../escape.png → false, nothing escapes', function () use ($archBase, $archJail, $archZips): void {
    $zp = evdir_arch_zippath($archZips);
    $z = new ZipArchive();
    $z->open($zp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('../escape.png', evdir_arch_png());
    $z->close();

    $ok = evdir_arch_maker($archJail)->extract($zp, '');
    assert_false($ok, 'traversal must return false');
    assert_false(file_exists($archBase . '/escape.png'), 'escape.png must not exist above the jail');
});

test('archive: absolute-path entry /etc/pwn.png → false', function () use ($archJail, $archZips): void {
    $zp = evdir_arch_zippath($archZips);
    $z = new ZipArchive();
    $z->open($zp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('/abs/pwn.png', evdir_arch_png());
    $z->close();
    assert_false(evdir_arch_maker($archJail)->extract($zp, ''), 'leading-slash entry rejected');
});

test('archive: backslash entry a\\b.png → false', function () use ($archJail, $archZips): void {
    $zp = evdir_arch_zippath($archZips);
    $z = new ZipArchive();
    $z->open($zp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('a\\b.png', evdir_arch_png());
    $z->close();
    assert_false(evdir_arch_maker($archJail)->extract($zp, ''), 'backslash entry rejected');
});

// ── Per-entry extension gate: a zip cannot smuggle a .php ─────────────────────

test('archive: clean-named .php entry (evil.php) → false, not written', function () use ($archJail, $archZips): void {
    $zp = evdir_arch_zippath($archZips);
    $z = new ZipArchive();
    $z->open($zp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('evil.php', "<?php echo 1;");
    $z->close();
    assert_false(evdir_arch_maker($archJail)->extract($zp, ''), 'per-entry denylist rejects .php');
    assert_false(file_exists($archJail . '/evil.php'), 'evil.php must not be written');
});

// ── Symlink entry ─────────────────────────────────────────────────────────────

test('archive: symlink entry (shadow.png → /etc/passwd) → false', function () use ($archJail, $archZips): void {
    $zp = evdir_arch_zippath($archZips);
    $z = new ZipArchive();
    $z->open($zp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('shadow.png', '/etc/passwd');
    // 0120777 (octal) = S_IFLNK | 0777, shifted into the external attributes.
    $z->setExternalAttributesName('shadow.png', ZipArchive::OPSYS_UNIX, (0120777 << 16));
    $z->close();
    assert_false(evdir_arch_maker($archJail)->extract($zp, ''), 'symlink entry rejected');
    assert_false(is_link($archJail . '/shadow.png'), 'no symlink created in the jail');
    assert_false(is_file($archJail . '/shadow.png'), 'no file created in the jail');
});

// ── Zip-bomb caps ─────────────────────────────────────────────────────────────

test('archive: high compression-ratio entry → false (bomb ratio cap)', function () use ($archJail, $archZips): void {
    $zp = evdir_arch_zippath($archZips);
    $z = new ZipArchive();
    $z->open($zp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    // 1 MiB of zeros deflates to ~1 KB → ratio ~1000, far over MAX_RATIO (100).
    $z->addFromString('bomb.png', str_repeat("\0", 1024 * 1024));
    $z->close();
    assert_false(evdir_arch_maker($archJail)->extract($zp, ''), 'ratio cap trips');
    assert_false(file_exists($archJail . '/bomb.png'), 'bomb entry not written');
});

test('archive: too many entries → false (entry-count cap, via override)', function () use ($archJail, $archZips): void {
    $png = evdir_arch_png();
    $zp = evdir_arch_zippath($archZips);
    $z = new ZipArchive();
    $z->open($zp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('one.png', $png);
    $z->addFromString('two.png', $png);
    $z->addFromString('three.png', $png);
    $z->close();
    // Cap at 2 entries; the 3-entry zip must be rejected.
    assert_false(evdir_arch_maker($archJail, maxEntries: 2)->extract($zp, ''), '3 > maxEntries(2) rejected');
    assert_false(file_exists($archJail . '/one.png'), 'nothing extracted');
});

test('archive: per-entry size cap → false (via override)', function () use ($archJail, $archZips): void {
    $zp = evdir_arch_zippath($archZips);
    $z = new ZipArchive();
    $z->open($zp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('big.png', str_repeat('P', 4096));
    $z->close();
    assert_false(evdir_arch_maker($archJail, maxEntryBytes: 100)->extract($zp, ''), 'entry > maxEntryBytes rejected');
});

test('archive: cumulative total-size cap → false (via override)', function () use ($archJail, $archZips): void {
    $zp = evdir_arch_zippath($archZips);
    $z = new ZipArchive();
    $z->open($zp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('p1.png', str_repeat('A', 600));
    $z->addFromString('p2.png', str_repeat('B', 600));
    $z->close();
    // Each entry is under maxEntryBytes, but together they exceed maxTotalBytes.
    assert_false(
        evdir_arch_maker($archJail, maxEntryBytes: 1000, maxTotalBytes: 1000)->extract($zp, ''),
        'cumulative total cap trips',
    );
});

// ── Directory entries ─────────────────────────────────────────────────────────

test('archive: explicit directory entry + file extracts cleanly', function () use ($archJail, $archZips): void {
    $png = evdir_arch_png();
    $zp = evdir_arch_zippath($archZips);
    $z = new ZipArchive();
    $z->open($zp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addEmptyDir('folder');
    $z->addFromString('folder/pic.png', $png);
    $z->close();

    $ok = evdir_arch_maker($archJail)->extract($zp, '');
    assert_true($ok, 'dir + file extraction returns true');
    assert_true(is_dir($archJail . '/folder'), 'directory created');
    assert_true(is_file($archJail . '/folder/pic.png'), 'file under directory created');

    evdir_arch_rrmdir($archJail . '/folder');
});

// ── Robustness ────────────────────────────────────────────────────────────────

test('archive: non-existent / non-zip path → false', function () use ($archJail): void {
    assert_false(evdir_arch_maker($archJail)->extract('/no/such/file.zip', ''), 'missing file → false');
});
