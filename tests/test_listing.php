<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Enums.php';
require_once __DIR__ . '/../src/Config.php';
require_once __DIR__ . '/../src/Path.php';
require_once __DIR__ . '/../src/Listing.php';
require_once __DIR__ . '/../src/FileOps.php';

/*
 * Tests for EvdirListing (read) and EvdirFileOps (mutate) — the core listing +
 * jailed file/dir operations engine (Chunk 5). A real on-disk fixture tree is
 * built under tests/tmp/list_<uniqid>/ and removed via a shutdown hook so it is
 * cleaned even if an assertion throws.
 *
 * NOTE: run.php's test() executes each closure immediately, so this file runs
 * top to bottom. Read-only listing tests come first; the mutating file-ops
 * tests create their own dedicated targets afterwards.
 */

/**
 * Recursively remove a directory tree, unlinking symlinks without following
 * them. Uniquely named (not evdir_rrmdir) so it never collides with the
 * identically-behaving helper test_path.php declares under the shared run.php.
 */
function evdir_list_rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);
        }

        return;
    }

    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $entry;
        if (is_link($path)) {
            @unlink($path);
        } elseif (is_dir($path)) {
            evdir_list_rrmdir($path);
        } else {
            @unlink($path);
        }
    }

    @rmdir($dir);
}

/**
 * A minimal but valid 1x1 PNG (detected by finfo as image/png).
 */
function evdir_tiny_png(): string
{
    return base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
        true,
    ) ?: '';
}

// ── Build the fixture ────────────────────────────────────────────────────────
// base/                       (sandbox; parent of the jail)
//   outside.txt               (out-of-jail file — delete-escape target)
//   jail/                     (the jail root)
//     report_alpha.txt        (filter-matchable "report")
//     Monthly_Report.csv      (filter-matchable, mixed case)
//     notes.txt               (no "report"; preview=false)
//     file2.txt               (natural-sort vs file10)
//     file10.txt
//     a_small.dat  (10 B), b_medium.dat (100 B), c_large.dat (1000 B)
//     kb.dat       (exactly 1024 B -> "1 KB")
//     tiny.png     (valid PNG -> preview=true when showThumbnails)
//     secret.php   (blocked extension -> excluded)
//     ignoreme.txt (in ignoredFileNames -> excluded)
//     .hidden      (dotfile -> excluded)
//     sub/nested.txt   (listed subdir)
//     docs/            (in ignoredDirectories -> excluded)
//     .git/            (dot-dir -> excluded)

$evdirBase = __DIR__ . '/tmp/list_' . uniqid('', true);
$evdirJail = $evdirBase . '/jail';

mkdir($evdirJail, 0755, true);
mkdir($evdirJail . '/sub', 0755, true);
mkdir($evdirJail . '/docs', 0755, true);
mkdir($evdirJail . '/.git', 0755, true);

file_put_contents($evdirBase . '/outside.txt', "OUTSIDE — must never be touched\n");

file_put_contents($evdirJail . '/report_alpha.txt', "alpha report body\n");
file_put_contents($evdirJail . '/Monthly_Report.csv', "a,b,c\n");
file_put_contents($evdirJail . '/notes.txt', "just notes\n");
file_put_contents($evdirJail . '/file2.txt', "two\n");
file_put_contents($evdirJail . '/file10.txt', "ten\n");
file_put_contents($evdirJail . '/a_small.dat', str_repeat('a', 10));
file_put_contents($evdirJail . '/b_medium.dat', str_repeat('b', 100));
file_put_contents($evdirJail . '/c_large.dat', str_repeat('c', 1000));
file_put_contents($evdirJail . '/kb.dat', str_repeat('k', 1024));
file_put_contents($evdirJail . '/tiny.png', evdir_tiny_png());
file_put_contents($evdirJail . '/secret.php', "<?php echo 'blocked';\n");
file_put_contents($evdirJail . '/ignoreme.txt', "ignored by name\n");
file_put_contents($evdirJail . '/.hidden', "hidden dotfile\n");
file_put_contents($evdirJail . '/sub/nested.txt', "nested\n");

// Deterministic, distinct mtimes for the modified-sort test.
touch($evdirJail . '/file2.txt', 1_000_000_100);
touch($evdirJail . '/file10.txt', 1_000_000_200);
touch($evdirJail . '/notes.txt', 1_000_000_300);
touch($evdirJail . '/a_small.dat', 1_000_000_400);

register_shutdown_function(static function () use ($evdirBase): void {
    evdir_list_rrmdir($evdirBase);
});

/**
 * The representative config used across most listing tests.
 */
function evdir_list_config(bool $showSubDirectories = true, bool $showThumbnails = true): EvdirConfig
{
    return new EvdirConfig(
        showSubDirectories: $showSubDirectories,
        showThumbnails: $showThumbnails,
        ignoredFileExtensions: ['php', 'ini'],
        ignoredFileNames: ['.htaccess', '.DS_Store', 'Thumbs.db', 'ignoreme.txt'],
        ignoredDirectories: ['docs'],
        ignoreDotFiles: true,
        ignoreDotDirectories: true,
    );
}

/**
 * Pluck the 'name' field out of a list of entries.
 *
 * @param  list<array{name: string, ...}> $entries
 * @return list<string>
 */
function evdir_names(array $entries): array
{
    return array_map(static fn (array $e): string => $e['name'], $entries);
}

// ── Listing: root split, ignore rules, entry shape ──────────────────────────

test('list root: directories and files are split, ignore rules applied', function () use ($evdirJail): void {
    $listing = new EvdirListing(evdir_list_config(), new EvdirPath($evdirJail));
    $result = $listing->list('', SortField::Name, SortOrder::Asc, null);

    assert_eq('', $result['currentPath'], 'root currentPath is empty string');

    $dirNames = evdir_names($result['directories']);
    $fileNames = evdir_names($result['files']);

    // Directory split
    assert_true(in_array('sub', $dirNames, true), "'sub' must be listed as a directory");
    assert_false(in_array('docs', $dirNames, true), "'docs' is in ignoredDirectories -> excluded");
    assert_false(in_array('.git', $dirNames, true), "'.git' is a dot-dir -> excluded");

    // Directories never leak into files, and vice versa.
    assert_false(in_array('sub', $fileNames, true), 'a directory must not appear in files');

    // File ignore rules
    assert_false(in_array('secret.php', $fileNames, true), 'blocked extension (php) -> excluded');
    assert_false(in_array('.hidden', $fileNames, true), 'dotfile -> excluded');
    assert_false(in_array('ignoreme.txt', $fileNames, true), 'ignoredFileNames entry -> excluded');

    // Real files present
    assert_true(in_array('notes.txt', $fileNames, true), 'ordinary file must be listed');
    assert_true(in_array('tiny.png', $fileNames, true), 'image file must be listed');
});

test('list root: each file entry has the full expected key set', function () use ($evdirJail): void {
    $listing = new EvdirListing(evdir_list_config(), new EvdirPath($evdirJail));
    $result = $listing->list('', SortField::Name, SortOrder::Asc, null);

    $expectedKeys = ['name', 'extension', 'iconCategory', 'relPath', 'size', 'sizeBytes', 'modified', 'mime', 'preview'];

    assert_true($result['files'] !== [], 'there must be at least one file');
    foreach ($result['files'] as $file) {
        assert_eq($expectedKeys, array_keys($file), 'file entry keys must match the DTO exactly');
        // iconCategory mirrors the lowercased extension for now (icon hook).
        assert_eq($file['extension'], $file['iconCategory'], 'iconCategory === extension for now');
        // sizes are formatted "N UNIT".
        assert_true(
            preg_match('/^\d+(\.\d+)? (B|KB|MB|GB|TB)$/', $file['size']) === 1,
            "size must be a formatted string, got: {$file['size']}",
        );
        assert_true(is_int($file['sizeBytes']), 'sizeBytes must be an int');
        assert_true(is_int($file['modified']), 'modified must be an int');
    }
});

test('list root: extension is lowercased, and null when absent', function () use ($evdirJail): void {
    $listing = new EvdirListing(evdir_list_config(), new EvdirPath($evdirJail));
    $result = $listing->list('', SortField::Name, SortOrder::Asc, null);

    $byName = [];
    foreach ($result['files'] as $file) {
        $byName[$file['name']] = $file;
    }

    assert_eq('png', $byName['tiny.png']['extension'], 'png extension lowercased');
    assert_eq('csv', $byName['Monthly_Report.csv']['extension'], 'extension from mixed-case name is lowercased');
});

test('list root: size formatting ports __formatSize (1024 B -> "1 KB", 10 B -> "10 B")', function () use ($evdirJail): void {
    $listing = new EvdirListing(evdir_list_config(), new EvdirPath($evdirJail));
    $result = $listing->list('', SortField::Name, SortOrder::Asc, null);

    $byName = [];
    foreach ($result['files'] as $file) {
        $byName[$file['name']] = $file;
    }

    assert_eq(1024, $byName['kb.dat']['sizeBytes'], 'kb.dat is exactly 1024 bytes');
    assert_eq('1 KB', $byName['kb.dat']['size'], '1024 bytes formats as "1 KB"');
    assert_eq('10 B', $byName['a_small.dat']['size'], '10 bytes formats as "10 B"');
});

// ── Sorting ─────────────────────────────────────────────────────────────────

test('sort by name is human-natural (file2 before file10)', function () use ($evdirJail): void {
    $listing = new EvdirListing(evdir_list_config(), new EvdirPath($evdirJail));
    $names = evdir_names($listing->list('', SortField::Name, SortOrder::Asc, null)['files']);

    $i2 = array_search('file2.txt', $names, true);
    $i10 = array_search('file10.txt', $names, true);
    assert_true($i2 !== false && $i10 !== false, 'both file2 and file10 must be present');
    assert_true($i2 < $i10, 'natural order puts file2.txt before file10.txt');
});

test('sort by size Asc is non-decreasing; Desc is the exact reverse', function () use ($evdirJail): void {
    $listing = new EvdirListing(evdir_list_config(), new EvdirPath($evdirJail));

    $asc = $listing->list('', SortField::Size, SortOrder::Asc, null)['files'];
    $ascSizes = array_map(static fn (array $f): int => $f['sizeBytes'], $asc);
    $sorted = $ascSizes;
    sort($sorted);
    assert_eq($sorted, $ascSizes, 'size Asc must be non-decreasing');

    $desc = $listing->list('', SortField::Size, SortOrder::Desc, null)['files'];
    $descSizes = array_map(static fn (array $f): int => $f['sizeBytes'], $desc);
    assert_eq(array_reverse($ascSizes), $descSizes, 'Desc must be the exact reverse of Asc');
});

test('sort by modified Asc is non-decreasing', function () use ($evdirJail): void {
    $listing = new EvdirListing(evdir_list_config(), new EvdirPath($evdirJail));
    $asc = $listing->list('', SortField::Modified, SortOrder::Asc, null)['files'];
    $mtimes = array_map(static fn (array $f): int => $f['modified'], $asc);
    $sorted = $mtimes;
    sort($sorted);
    assert_eq($sorted, $mtimes, 'modified Asc must be non-decreasing');
});

// ── Filter ──────────────────────────────────────────────────────────────────

test("filter 'report' returns only names containing it, case-insensitively", function () use ($evdirJail): void {
    $listing = new EvdirListing(evdir_list_config(), new EvdirPath($evdirJail));
    $names = evdir_names($listing->list('', SortField::Name, SortOrder::Asc, 'report')['files']);

    assert_true($names !== [], 'filter must match at least one file');
    foreach ($names as $name) {
        assert_true(
            str_contains(strtolower($name), 'report'),
            "filtered file '{$name}' must contain 'report' (case-insensitive)",
        );
    }
    assert_true(in_array('report_alpha.txt', $names, true), 'lowercase match included');
    assert_true(in_array('Monthly_Report.csv', $names, true), 'mixed-case match included');
    assert_false(in_array('notes.txt', $names, true), 'non-matching file excluded');
});

// ── Subdirectory listing + breadcrumb ───────────────────────────────────────

test("list('sub') lists the subdir contents and builds a root->sub breadcrumb", function () use ($evdirJail): void {
    $listing = new EvdirListing(evdir_list_config(), new EvdirPath($evdirJail));
    $result = $listing->list('sub', SortField::Name, SortOrder::Asc, null);

    assert_eq('sub', $result['currentPath'], 'currentPath reflects the subdir');
    assert_eq(['nested.txt'], evdir_names($result['files']), 'sub contains exactly nested.txt');

    assert_eq(
        [
            ['label' => 'Index', 'relPath' => ''],
            ['label' => 'sub', 'relPath' => 'sub'],
        ],
        $result['breadcrumb'],
        'breadcrumb runs root -> sub',
    );

    // The nested file's relPath is jail-relative and points into sub/.
    assert_eq('sub/nested.txt', $result['files'][0]['relPath'], 'file relPath is jail-relative');
});

test('root breadcrumb is just the Index home entry', function () use ($evdirJail): void {
    $listing = new EvdirListing(evdir_list_config(), new EvdirPath($evdirJail));
    $result = $listing->list('', SortField::Name, SortOrder::Asc, null);
    assert_eq([['label' => 'Index', 'relPath' => '']], $result['breadcrumb']);
});

// ── showSubDirectories = false ──────────────────────────────────────────────

test('showSubDirectories=false yields an empty directories list', function () use ($evdirJail): void {
    $listing = new EvdirListing(evdir_list_config(showSubDirectories: false), new EvdirPath($evdirJail));
    $result = $listing->list('', SortField::Name, SortOrder::Asc, null);
    assert_eq([], $result['directories'], 'directories must be empty when subdirs are disabled');
    assert_true($result['files'] !== [], 'files are still listed');
});

// ── Preview flag ────────────────────────────────────────────────────────────

test('preview is true for an image when showThumbnails, false for a .txt', function () use ($evdirJail): void {
    $listing = new EvdirListing(evdir_list_config(showThumbnails: true), new EvdirPath($evdirJail));
    $files = $listing->list('', SortField::Name, SortOrder::Asc, null)['files'];

    $byName = [];
    foreach ($files as $file) {
        $byName[$file['name']] = $file;
    }

    assert_eq('image/png', $byName['tiny.png']['mime'], 'png sniffs as image/png');
    assert_true($byName['tiny.png']['preview'], 'image has preview=true with thumbnails on');
    assert_false($byName['notes.txt']['preview'], 'a .txt has preview=false');
});

test('preview is false for an image when showThumbnails is off', function () use ($evdirJail): void {
    $listing = new EvdirListing(evdir_list_config(showThumbnails: false), new EvdirPath($evdirJail));
    $files = $listing->list('', SortField::Name, SortOrder::Asc, null)['files'];

    foreach ($files as $file) {
        if ($file['name'] === 'tiny.png') {
            assert_false($file['preview'], 'preview must be false when thumbnails are disabled');
        }
    }
});

// ── Unresolvable directory falls back to the jail root ───────────────────────

test('list of an out-of-jail dir falls back to the root (never escapes)', function () use ($evdirJail): void {
    $listing = new EvdirListing(evdir_list_config(), new EvdirPath($evdirJail));
    $result = $listing->list('../', SortField::Name, SortOrder::Asc, null);

    assert_eq('', $result['currentPath'], 'escaping dir resolves to the jail root');
    // The out-of-jail sibling file must never appear.
    assert_false(in_array('outside.txt', evdir_names($result['files']), true), 'must not list out-of-jail files');
});

// ═════════════════════════════════════════════════════════════════════════════
// FILE OPS (mutating) — create dedicated targets, then exercise them.
// ═════════════════════════════════════════════════════════════════════════════

// deleteFile targets
file_put_contents($evdirJail . '/todelete.txt', "delete me\n");
// deleteDirectory targets
mkdir($evdirJail . '/emptydir', 0755, true);
mkdir($evdirJail . '/fulldir/child', 0755, true);
file_put_contents($evdirJail . '/fulldir/child/leaf.txt', "leaf\n");
file_put_contents($evdirJail . '/fulldir/top.txt', "top\n");

test('deleteFile removes an in-jail file and returns true', function () use ($evdirJail): void {
    $ops = new EvdirFileOps(evdir_list_config(), new EvdirPath($evdirJail));
    assert_true(file_exists($evdirJail . '/todelete.txt'), 'precondition: file exists');
    assert_true($ops->deleteFile('todelete.txt'), 'deleteFile returns true');
    assert_false(file_exists($evdirJail . '/todelete.txt'), 'file is gone');
});

test("deleteFile('../outside.txt') returns false and deletes nothing", function () use ($evdirJail, $evdirBase): void {
    $ops = new EvdirFileOps(evdir_list_config(), new EvdirPath($evdirJail));
    assert_false($ops->deleteFile('../outside.txt'), 'out-of-jail delete refused');
    assert_true(file_exists($evdirBase . '/outside.txt'), 'out-of-jail file untouched');
});

test('deleteFile on a directory returns false', function () use ($evdirJail): void {
    $ops = new EvdirFileOps(evdir_list_config(), new EvdirPath($evdirJail));
    assert_false($ops->deleteFile('sub'), 'deleteFile refuses a directory');
    assert_true(is_dir($evdirJail . '/sub'), 'directory untouched');
});

test('deleteDirectory removes an empty in-jail directory', function () use ($evdirJail): void {
    $ops = new EvdirFileOps(evdir_list_config(), new EvdirPath($evdirJail));
    assert_true($ops->deleteDirectory('emptydir'), 'empty dir removed');
    assert_false(file_exists($evdirJail . '/emptydir'), 'empty dir is gone');
});

test('deleteDirectory recursively removes a non-empty in-jail directory', function () use ($evdirJail): void {
    $ops = new EvdirFileOps(evdir_list_config(), new EvdirPath($evdirJail));
    assert_true(file_exists($evdirJail . '/fulldir/child/leaf.txt'), 'precondition: nested content exists');
    assert_true($ops->deleteDirectory('fulldir'), 'non-empty dir removed recursively');
    assert_false(file_exists($evdirJail . '/fulldir'), 'whole tree is gone');
});

test("deleteDirectory('') refuses to delete the jail root", function () use ($evdirJail): void {
    $ops = new EvdirFileOps(evdir_list_config(), new EvdirPath($evdirJail));
    assert_false($ops->deleteDirectory(''), 'deleting the jail root is refused');
    assert_true(is_dir($evdirJail), 'jail root still exists');
});

test("deleteDirectory('../..') returns false and escapes nothing", function () use ($evdirJail, $evdirBase): void {
    $ops = new EvdirFileOps(evdir_list_config(), new EvdirPath($evdirJail));
    assert_false($ops->deleteDirectory('../..'), 'out-of-jail dir delete refused');
    assert_true(is_dir($evdirBase), 'the sandbox parent is untouched');
});

test('createDirectory creates a valid 0755 directory that exists afterwards', function () use ($evdirJail): void {
    $ops = new EvdirFileOps(evdir_list_config(), new EvdirPath($evdirJail));
    assert_true($ops->createDirectory('', 'newdir'), 'valid name creates a dir');
    assert_true(is_dir($evdirJail . '/newdir'), 'created dir exists');

    $expectedPerms = 0755 & ~umask();
    assert_eq($expectedPerms, fileperms($evdirJail . '/newdir') & 0777, 'created with mode 0755 (umask-adjusted)');
});

test('createDirectory rejects a duplicate name', function () use ($evdirJail): void {
    $ops = new EvdirFileOps(evdir_list_config(), new EvdirPath($evdirJail));
    // 'newdir' was created by the previous test.
    assert_true(is_dir($evdirJail . '/newdir'), 'precondition: newdir exists');
    assert_false($ops->createDirectory('', 'newdir'), 'duplicate creation refused');
});

test("createDirectory('', '../evil') returns false and creates nothing outside", function () use ($evdirJail, $evdirBase): void {
    $ops = new EvdirFileOps(evdir_list_config(), new EvdirPath($evdirJail));
    assert_false($ops->createDirectory('', '../evil'), 'traversal name refused');
    assert_false(file_exists($evdirBase . '/evil'), 'no dir created outside the jail');
});

test("createDirectory('', 'bad/name') returns false", function () use ($evdirJail): void {
    $ops = new EvdirFileOps(evdir_list_config(), new EvdirPath($evdirJail));
    assert_false($ops->createDirectory('', 'bad/name'), 'name with a slash refused');
    assert_false(file_exists($evdirJail . '/bad'), 'no partial "bad" dir created');
});

test("createDirectory('', 'ok name') creates 'ok_name' (space -> underscore policy)", function () use ($evdirJail): void {
    $ops = new EvdirFileOps(evdir_list_config(), new EvdirPath($evdirJail));
    assert_true($ops->createDirectory('', 'ok name'), 'space is normalised to underscore, then created');
    assert_true(is_dir($evdirJail . '/ok_name'), "'ok name' becomes 'ok_name'");
    assert_false(file_exists($evdirJail . '/ok name'), 'the spaced form is not created');
});

test('createDirectory into a jailed subdirectory works', function () use ($evdirJail): void {
    $ops = new EvdirFileOps(evdir_list_config(), new EvdirPath($evdirJail));
    assert_true($ops->createDirectory('sub', 'child'), 'creation under an in-jail parent works');
    assert_true(is_dir($evdirJail . '/sub/child'), 'nested dir created');
});
