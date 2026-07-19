<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Enums.php';
require_once __DIR__ . '/../src/Config.php';
require_once __DIR__ . '/../src/Path.php';
require_once __DIR__ . '/../src/Upload.php';
require_once __DIR__ . '/../src/Archive.php';

/*
 * Tests for EvdirUpload — the RCE-critical upload pipeline (Chunk 6).
 *
 * is_uploaded_file()/move_uploaded_file() only succeed for genuine HTTP uploads,
 * so they are reached through injected callables (see EvdirUpload's constructor):
 * the test passes is_file() / rename() stand-ins. The PURE validation
 * (validate()) is exercised directly with real temp files so the finfo MIME
 * sniff is real. A real on-disk jail is built under tests/tmp/upload_<uniqid>/
 * and torn down by a shutdown hook.
 */

/** Recursively remove a tree (unlinking symlinks without following). */
function evdir_up_rrmdir(string $dir): void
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
            evdir_up_rrmdir($p);
        } else {
            @unlink($p);
        }
    }
    @rmdir($dir);
}

/** Valid PNG bytes (finfo → image/png), via GD with a base64 fallback. */
function evdir_up_png(): string
{
    if (function_exists('imagecreatetruecolor')) {
        $im = imagecreatetruecolor(3, 3);
        imagefill($im, 0, 0, imagecolorallocate($im, 10, 20, 30));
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

/** Valid GIF bytes (finfo → image/gif), via GD with a fallback. */
function evdir_up_gif(): string
{
    if (function_exists('imagecreatetruecolor') && function_exists('imagegif')) {
        $im = imagecreatetruecolor(3, 3);
        imagefill($im, 0, 0, imagecolorallocate($im, 5, 5, 5));
        ob_start();
        imagegif($im);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);
        if ($bytes !== '') {
            return $bytes;
        }
    }

    return "GIF89a\x01\x00\x01\x00\x00\x00\x00;";
}

/** Write bytes to a fresh temp file in $dir, return its path. */
function evdir_up_tmp(string $dir, string $bytes): string
{
    $p = $dir . '/in_' . bin2hex(random_bytes(6));
    file_put_contents($p, $bytes);

    return $p;
}

/** Build an EvdirUpload with test hooks for is_uploaded_file/move_uploaded_file. */
function evdir_up_maker(EvdirConfig $cfg, string $jail, bool $isUploaded = true): EvdirUpload
{
    return new EvdirUpload(
        $cfg,
        new EvdirPath($jail),
        isUploadedFile: static fn (string $t): bool => $isUploaded && is_file($t),
        moveUploaded: static fn (string $t, string $d): bool => @rename($t, $d),
    );
}

/** A single-file $_FILES['upload'] shape. */
function evdir_up_single(string $name, string $tmp, ?int $size = null, int $error = UPLOAD_ERR_OK): array
{
    return [
        'name'     => $name,
        'type'     => '',
        'tmp_name' => $tmp,
        'error'    => $error,
        'size'     => $size ?? (is_file($tmp) ? (int) filesize($tmp) : 0),
    ];
}

/** A normalised per-file row (what validate() consumes). */
function evdir_up_row(string $name, string $tmp, ?int $size = null, int $error = UPLOAD_ERR_OK): array
{
    return [
        'name'     => $name,
        'tmp_name' => $tmp,
        'size'     => $size ?? (is_file($tmp) ? (int) filesize($tmp) : 0),
        'error'    => $error,
    ];
}

// ── Fixture ──────────────────────────────────────────────────────────────────
$upBase = __DIR__ . '/tmp/upload_' . uniqid('', true);
$upJail = $upBase . '/jail';
$upIn   = $upBase . '/incoming';
mkdir($upJail, 0755, true);
mkdir($upIn, 0755, true);
file_put_contents($upBase . '/outside.txt', "OUTSIDE — must never be written by an upload\n");

register_shutdown_function(static function () use ($upBase): void {
    evdir_up_rrmdir($upBase);
});

// ── normalize (was __formatUploadArray) ──────────────────────────────────────

test('upload normalize: single shape → one row', function () use ($upIn): void {
    $u = evdir_up_maker(new EvdirConfig(), sys_get_temp_dir());
    $tmp = evdir_up_tmp($upIn, 'x');
    $rows = $u->normalize(evdir_up_single('a.png', $tmp, 5));
    assert_eq(1, count($rows), 'single upload → 1 row');
    assert_eq('a.png', $rows[0]['name']);
    assert_eq(5, $rows[0]['size']);
    assert_eq(UPLOAD_ERR_OK, $rows[0]['error']);
});

test('upload normalize: multi shape → N rows', function (): void {
    $u = evdir_up_maker(new EvdirConfig(), sys_get_temp_dir());
    $files = [
        'name'     => ['a.png', 'b.gif'],
        'type'     => ['', ''],
        'tmp_name' => ['/tmp/a', '/tmp/b'],
        'error'    => [UPLOAD_ERR_OK, UPLOAD_ERR_NO_FILE],
        'size'     => [10, 0],
    ];
    $rows = $u->normalize($files);
    assert_eq(2, count($rows), 'two files → 2 rows');
    assert_eq('b.gif', $rows[1]['name']);
    assert_eq(UPLOAD_ERR_NO_FILE, $rows[1]['error']);
});

test('upload normalize: missing name key → empty list', function (): void {
    $u = evdir_up_maker(new EvdirConfig(), sys_get_temp_dir());
    assert_eq([], $u->normalize([]));
});

// ── The RCE denylist: PHP payloads must never be accepted ─────────────────────

test('upload: shell.php (real PHP bytes) → BlockedType, not written', function () use ($upJail, $upIn): void {
    $u = evdir_up_maker(new EvdirConfig(), $upJail);
    $tmp = evdir_up_tmp($upIn, "<?php echo 1;");

    // Pure validation.
    assert_eq(UploadResult::BlockedType, $u->validate(evdir_up_row('shell.php', $tmp), ''));

    // Full pipeline: refused and nothing lands in the jail.
    $tmp2 = evdir_up_tmp($upIn, "<?php echo 1;");
    $res = $u->handle(evdir_up_single('shell.php', $tmp2), '');
    assert_eq([UploadResult::BlockedType], $res);
    assert_false(file_exists($upJail . '/shell.php'), 'shell.php must not be written');
});

test('upload: double extension x.php.gif (real GIF bytes) → BlockedType', function () use ($upJail, $upIn): void {
    $u = evdir_up_maker(new EvdirConfig(), $upJail);
    $tmp = evdir_up_tmp($upIn, evdir_up_gif());
    // Even though the bytes are a valid GIF and the final ext is allowed, the
    // 'php' extension segment is on the denylist.
    assert_eq(UploadResult::BlockedType, $u->validate(evdir_up_row('x.php.gif', $tmp), ''));

    $tmp2 = evdir_up_tmp($upIn, evdir_up_gif());
    assert_eq([UploadResult::BlockedType], $u->handle(evdir_up_single('x.php.gif', $tmp2), ''));
    assert_false(file_exists($upJail . '/x.php.gif'), 'must not be written');
});

test('upload: leading-dot hidden name (.htaccess) → BlockedType', function () use ($upJail, $upIn): void {
    $u = evdir_up_maker(new EvdirConfig(), $upJail);
    $tmp = evdir_up_tmp($upIn, "deny from all\n");
    assert_eq(UploadResult::BlockedType, $u->validate(evdir_up_row('.htaccess', $tmp), ''));
});

// ── The happy path: a real PNG lands ──────────────────────────────────────────

test('upload: real PNG pic.png → Ok and lands at the resolved dest', function () use ($upJail, $upIn): void {
    $bytes = evdir_up_png();
    $u = evdir_up_maker(new EvdirConfig(), $upJail);

    // validate() alone says Ok.
    $tmp = evdir_up_tmp($upIn, $bytes);
    assert_eq(UploadResult::Ok, $u->validate(evdir_up_row('pic.png', $tmp), ''));

    // handle() moves it into the jail.
    $tmp2 = evdir_up_tmp($upIn, $bytes);
    $res = $u->handle(evdir_up_single('pic.png', $tmp2), '');
    assert_eq([UploadResult::Ok], $res);
    assert_true(file_exists($upJail . '/pic.png'), 'pic.png must land in the jail');
    assert_eq($bytes, file_get_contents($upJail . '/pic.png'), 'bytes preserved');
    @unlink($upJail . '/pic.png');
});

// ── Size bounds ──────────────────────────────────────────────────────────────

test('upload: oversize (size > maxUploadBytes) → TooLarge', function () use ($upJail, $upIn): void {
    $cfg = new EvdirConfig(maxUploadBytes: 10);
    $u = evdir_up_maker($cfg, $upJail);
    $tmp = evdir_up_tmp($upIn, str_repeat('A', 100));
    assert_eq(UploadResult::TooLarge, $u->validate(evdir_up_row('big.png', $tmp, 100), ''));
    $tmp2 = evdir_up_tmp($upIn, str_repeat('A', 100));
    assert_eq([UploadResult::TooLarge], $u->handle(evdir_up_single('big.png', $tmp2, 100), ''));
});

test('upload: zero-size → Empty', function () use ($upJail, $upIn): void {
    $u = evdir_up_maker(new EvdirConfig(), $upJail);
    $tmp = evdir_up_tmp($upIn, '');
    assert_eq(UploadResult::Empty, $u->validate(evdir_up_row('empty.png', $tmp, 0), ''));
});

// ── Upload error codes ───────────────────────────────────────────────────────

test('upload: UPLOAD_ERR_NO_FILE → Empty', function () use ($upJail): void {
    $u = evdir_up_maker(new EvdirConfig(), $upJail);
    assert_eq(UploadResult::Empty, $u->validate(evdir_up_row('x.png', '', 0, UPLOAD_ERR_NO_FILE), ''));
    assert_eq([UploadResult::Empty], $u->handle(evdir_up_single('x.png', '', 0, UPLOAD_ERR_NO_FILE), ''));
});

test('upload: UPLOAD_ERR_INI_SIZE → TooLarge', function () use ($upJail): void {
    $u = evdir_up_maker(new EvdirConfig(), $upJail);
    assert_eq(UploadResult::TooLarge, $u->validate(evdir_up_row('x.png', '', 0, UPLOAD_ERR_INI_SIZE), ''));
});

// ── Filename sanitisation: trailing dot/space must not survive ───────────────

test('upload: trailing dot+space "pic.png. " → sanitised to pic.png and lands', function () use ($upJail, $upIn): void {
    $bytes = evdir_up_png();
    $u = evdir_up_maker(new EvdirConfig(), $upJail);

    $tmp = evdir_up_tmp($upIn, $bytes);
    assert_eq(UploadResult::Ok, $u->validate(evdir_up_row('pic.png. ', $tmp), ''), 'trailing dot/space trimmed → Ok');

    $tmp2 = evdir_up_tmp($upIn, $bytes);
    assert_eq([UploadResult::Ok], $u->handle(evdir_up_single('pic.png. ', $tmp2), ''));
    assert_true(file_exists($upJail . '/pic.png'), 'sanitised name pic.png lands');
    assert_false(file_exists($upJail . '/pic.png. '), 'the trailing-dot name is never written');
    @unlink($upJail . '/pic.png');
});

// ── MIME/extension agreement: no jpeg/png interchange ────────────────────────

test('upload: PNG bytes named pic.jpg → BlockedType (MIME/extension mismatch)', function () use ($upJail, $upIn): void {
    $u = evdir_up_maker(new EvdirConfig(), $upJail);
    $tmp = evdir_up_tmp($upIn, evdir_up_png());
    assert_eq(UploadResult::BlockedType, $u->validate(evdir_up_row('pic.jpg', $tmp), ''), 'image/png ≠ jpg map');
    $tmp2 = evdir_up_tmp($upIn, evdir_up_png());
    assert_eq([UploadResult::BlockedType], $u->handle(evdir_up_single('pic.jpg', $tmp2), ''));
    assert_false(file_exists($upJail . '/pic.jpg'));
});

test('upload: evil.svg (script-bearing SVG) → BlockedType, not written (#17)', function () use ($upJail, $upIn): void {
    // SVG served statically runs its <script> in the site origin (no app CSP),
    // so it must be rejected regardless of it sniffing as image/svg+xml.
    $u = evdir_up_maker(new EvdirConfig(), $upJail);
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(document.domain)</script></svg>';
    $tmp = evdir_up_tmp($upIn, $svg);
    assert_eq(UploadResult::BlockedType, $u->validate(evdir_up_row('evil.svg', $tmp), ''));
    $tmp2 = evdir_up_tmp($upIn, $svg);
    assert_eq([UploadResult::BlockedType], $u->handle(evdir_up_single('evil.svg', $tmp2), ''));
    assert_false(file_exists($upJail . '/evil.svg'), 'SVG must never land in the served jail');
});

test('upload: note.txt (plain text) → Ok, written (#18)', function () use ($upJail, $upIn): void {
    // txt/md/csv are advertised and must actually upload now that text/plain has
    // a reachable MIME pairing.
    $u = evdir_up_maker(new EvdirConfig(), $upJail);
    $tmp = evdir_up_tmp($upIn, "just some plain text content\nsecond line\n");
    assert_eq(UploadResult::Ok, $u->validate(evdir_up_row('note.txt', $tmp), ''));
    $tmp2 = evdir_up_tmp($upIn, "just some plain text content\nsecond line\n");
    assert_eq([UploadResult::Ok], $u->handle(evdir_up_single('note.txt', $tmp2), ''));
    assert_true(file_exists($upJail . '/note.txt'), 'plain-text upload should be accepted');
    @unlink($upJail . '/note.txt');
});

// ── Destination jailing ──────────────────────────────────────────────────────

test('upload: out-of-jail relDir "../" → Failed, nothing escapes', function () use ($upBase, $upJail, $upIn): void {
    $u = evdir_up_maker(new EvdirConfig(), $upJail);
    $tmp = evdir_up_tmp($upIn, evdir_up_png());
    $res = $u->handle(evdir_up_single('pic.png', $tmp), '../');
    assert_eq([UploadResult::Failed], $res);
    assert_false(file_exists($upBase . '/pic.png'), 'must not write one level above the jail');
    assert_true(is_file($tmp), 'source temp is not moved when the dest is refused');
});

test('upload: duplicate with overwriteOnUpload=false → Exists', function () use ($upJail, $upIn): void {
    file_put_contents($upJail . '/dup.png', 'ORIGINAL');
    $u = evdir_up_maker(new EvdirConfig(overwriteOnUpload: false), $upJail);
    $tmp = evdir_up_tmp($upIn, evdir_up_png());
    assert_eq(UploadResult::Exists, $u->validate(evdir_up_row('dup.png', $tmp), ''));
    $tmp2 = evdir_up_tmp($upIn, evdir_up_png());
    assert_eq([UploadResult::Exists], $u->handle(evdir_up_single('dup.png', $tmp2), ''));
    assert_eq('ORIGINAL', file_get_contents($upJail . '/dup.png'), 'existing file untouched');
    @unlink($upJail . '/dup.png');
});

// ── Config gates ─────────────────────────────────────────────────────────────

test('upload: enableUploads=false → [Disabled]', function () use ($upJail, $upIn): void {
    $u = evdir_up_maker(new EvdirConfig(enableUploads: false), $upJail);
    $tmp = evdir_up_tmp($upIn, evdir_up_png());
    assert_eq([UploadResult::Disabled], $u->handle(evdir_up_single('pic.png', $tmp), ''));
    assert_eq(UploadResult::Disabled, $u->validate(evdir_up_row('pic.png', $tmp), ''));
});

test('upload: is_uploaded_file hook false → Failed (anti-tmp-path-spoof)', function () use ($upJail, $upIn): void {
    // A real file exists, but the (injected) is_uploaded_file() returns false —
    // the same as a forged tmp_name pointing at an arbitrary server file.
    $u = evdir_up_maker(new EvdirConfig(), $upJail, isUploaded: false);
    $tmp = evdir_up_tmp($upIn, evdir_up_png());
    assert_eq([UploadResult::Failed], $u->handle(evdir_up_single('pic.png', $tmp), ''));
    assert_false(file_exists($upJail . '/pic.png'), 'a non-uploaded tmp path is never moved');
});

// ── Multi-file handling ──────────────────────────────────────────────────────

test('upload: multi-file handle → one result per file (mix of Ok/BlockedType)', function () use ($upJail, $upIn): void {
    $u = evdir_up_maker(new EvdirConfig(), $upJail);
    $good = evdir_up_tmp($upIn, evdir_up_png());
    $bad  = evdir_up_tmp($upIn, "<?php echo 2;");
    $files = [
        'name'     => ['ok.png', 'evil.php'],
        'type'     => ['', ''],
        'tmp_name' => [$good, $bad],
        'error'    => [UPLOAD_ERR_OK, UPLOAD_ERR_OK],
        'size'     => [strlen(evdir_up_png()), 12],
    ];
    $res = $u->handle($files, '');
    assert_eq(2, count($res), 'two results');
    assert_eq(UploadResult::Ok, $res[0]);
    assert_eq(UploadResult::BlockedType, $res[1]);
    assert_true(file_exists($upJail . '/ok.png'));
    assert_false(file_exists($upJail . '/evil.php'));
    @unlink($upJail . '/ok.png');
});

// ── Shared static extension helper (also used by EvdirArchive) ────────────────

test('upload: extensionAllowed shared helper — denylist wins over allowlist', function (): void {
    $allow = (new EvdirConfig())->allowedUploadExtensions;
    assert_false(EvdirUpload::extensionAllowed('shell.php', $allow));
    assert_false(EvdirUpload::extensionAllowed('x.php.gif', $allow), 'double extension rejected');
    assert_false(EvdirUpload::extensionAllowed('a.phtml', $allow));
    assert_false(EvdirUpload::extensionAllowed('a.PHAR', $allow), 'case-insensitive denylist');
    assert_false(EvdirUpload::extensionAllowed('noext', $allow), 'no extension → not allowed');
    assert_true(EvdirUpload::extensionAllowed('pic.png', $allow));
    assert_true(EvdirUpload::extensionAllowed('sh.png', $allow), 'denied token as STEM is fine');
    assert_true(EvdirUpload::extensionAllowed('archive.tar.gz', $allow));
});

// ── Integration: zip upload flows through EvdirArchive ────────────────────────

test('upload: clean .zip → Ok, extracted into the jail (delegates to EvdirArchive)', function () use ($upJail, $upIn): void {
    $png = evdir_up_png();
    $zipPath = $upIn . '/bundle_src_' . bin2hex(random_bytes(4)) . '.zip';
    $z = new ZipArchive();
    $z->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('inside.png', $png);
    $z->close();

    // finfo of a real zip must be application/zip for the pipeline to accept it.
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($zipPath);
    assert_true(in_array($mime, ['application/zip', 'application/x-zip', 'application/x-zip-compressed'], true), "zip mime was {$mime}");

    // Move the built zip to a fresh tmp that the mover will consume.
    $tmp = $upIn . '/in_' . bin2hex(random_bytes(6));
    copy($zipPath, $tmp);
    @unlink($zipPath);

    $u = evdir_up_maker(new EvdirConfig(), $upJail);
    $res = $u->handle(evdir_up_single('bundle.zip', $tmp), '');
    assert_eq([UploadResult::Ok], $res);
    assert_true(file_exists($upJail . '/inside.png'), 'zip contents extracted into the jail');
    assert_true(file_exists($upJail . '/bundle.zip'), 'zip kept (deleteZipAfterUploading=false)');
    @unlink($upJail . '/inside.png');
    @unlink($upJail . '/bundle.zip');
});

test('upload: malicious .zip (../escape.png) → Failed, zip removed, nothing escapes', function () use ($upBase, $upJail, $upIn): void {
    $zipPath = $upIn . '/evil_src_' . bin2hex(random_bytes(4)) . '.zip';
    $z = new ZipArchive();
    $z->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('../escape.png', evdir_up_png());
    $z->close();

    $tmp = $upIn . '/in_' . bin2hex(random_bytes(6));
    copy($zipPath, $tmp);
    @unlink($zipPath);

    $u = evdir_up_maker(new EvdirConfig(), $upJail);
    $res = $u->handle(evdir_up_single('evil.zip', $tmp), '');
    assert_eq([UploadResult::Failed], $res);
    assert_false(file_exists($upBase . '/escape.png'), 'zip-slip target must not exist above the jail');
    assert_false(file_exists($upJail . '/evil.zip'), 'the hostile zip is removed after a failed extraction');
});
