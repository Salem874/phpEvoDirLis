<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Path.php';

/*
 * Tests for EvdirPath — the realpath-based filesystem jail (security
 * keystone). See docs/plans/02-security.md §3.2 and V4/V6/V7/V17.
 *
 * A real, on-disk fixture is built under tests/tmp/path_<uniqid>/ and removed
 * at the end. Symlink-based escape cases are guarded by a capability check so
 * the suite still passes on a filesystem that forbids symlink() (they are
 * reported as skipped rather than failed).
 *
 * IMPORTANT NOTE ON §3.2 (documented deviation from the chunk brief's literal
 * test list): under the canonical realpath algorithm, a NON-EXISTENT weird
 * name such as '....//' or the literal (un-decoded) '..%2f..%2f' is NOT an
 * escape — its parent is the jail root and its leaf is a legal (if odd) file
 * name, so §3.2's not-yet-existing-target branch returns an IN-JAIL create
 * target, not null. That is the security-correct result: these strings are
 * "treated as a name and cannot escape" (exactly the property the brief asks
 * for). We therefore assert CONTAINMENT for those two rather than null; true
 * escapes ('../', '../../etc/passwd', '/etc/passwd', drive, NUL) still return
 * null. Forcing them to null would require reintroducing the blacklist string
 * matching §3.2 exists to eliminate (and would break legit names containing
 * '..'), so we deliberately do not.
 */

/**
 * Recursively remove a directory tree, unlinking symlinks without following
 * them (so a symlink pointing outside the fixture never deletes real data).
 */
function evdir_rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);
        }

        return;
    }

    $entries = scandir($dir) ?: [];
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $entry;
        // Never descend into a symlink — remove the link itself.
        if (is_link($path)) {
            @unlink($path);
        } elseif (is_dir($path)) {
            evdir_rrmdir($path);
        } else {
            @unlink($path);
        }
    }

    @rmdir($dir);
}

/**
 * Build the fixture tree. Returns [baseDir, jailRoot, symlinksAvailable].
 *
 * Layout:
 *   base/                         (sandbox; parent of the jail)
 *     outside.txt                 (out-of-jail real file, symlink target)
 *     jail/                       (the jail root)
 *       inside.txt
 *       sub/deep.txt
 *       escape   -> base          (symlink: parent of jail, "escapes")
 *       outfile  -> base/outside.txt (symlink to out-of-jail real file)
 *       inlink   -> jail/inside.txt  (in-jail symlink, must still resolve)
 *
 * @return array{0: string, 1: string, 2: bool}
 */
function evdir_make_fixture(): array
{
    $base = __DIR__ . '/tmp/path_' . uniqid('', true);
    $jail = $base . '/jail';

    mkdir($base, 0755, true);
    mkdir($jail, 0755, true);
    mkdir($jail . '/sub', 0755, true);
    file_put_contents($jail . '/inside.txt', "inside\n");
    file_put_contents($jail . '/sub/deep.txt', "deep\n");
    file_put_contents($base . '/outside.txt', "outside\n");

    // Probe symlink support without leaving a stray link behind on failure.
    $symlinksAvailable = false;
    $probeLink = $jail . '/.__symprobe';
    if (@symlink($jail . '/inside.txt', $probeLink)) {
        $symlinksAvailable = true;
        @unlink($probeLink);

        @symlink($base, $jail . '/escape');                 // -> parent of jail
        @symlink($base . '/outside.txt', $jail . '/outfile'); // -> out-of-jail file
        @symlink($jail . '/inside.txt', $jail . '/inlink');   // -> in-jail file
    }

    return [$base, $jail, $symlinksAvailable];
}

// ── Build fixture once for the whole file; clean up via a shutdown hook so
//    it is removed even if an assertion throws. ──────────────────────────────
[$evdirBase, $evdirJail, $evdirSymlinks] = evdir_make_fixture();
register_shutdown_function(static function () use ($evdirBase): void {
    evdir_rrmdir($evdirBase);
});

// ── Construction ─────────────────────────────────────────────────────────────

test('EvdirPath constructs with a valid directory root', function () use ($evdirJail): void {
    $path = new EvdirPath($evdirJail);
    assert_true($path instanceof EvdirPath);
    // jailRoot() is the realpath of the start directory.
    assert_eq(realpath($evdirJail), $path->jailRoot());
});

test('EvdirPath throws RuntimeException for a non-existent root', function () use ($evdirBase): void {
    assert_throws(static function () use ($evdirBase): void {
        new EvdirPath($evdirBase . '/does-not-exist');
    }, 'RuntimeException');
});

test('EvdirPath throws RuntimeException when the root is a file, not a directory', function () use ($evdirJail): void {
    assert_throws(static function () use ($evdirJail): void {
        new EvdirPath($evdirJail . '/inside.txt');
    }, 'RuntimeException');
});

// ── Valid in-jail resolution ─────────────────────────────────────────────────

test('resolve() returns the correct absolute path for a top-level file', function () use ($evdirJail): void {
    $path = new EvdirPath($evdirJail);
    assert_eq($path->jailRoot() . DIRECTORY_SEPARATOR . 'inside.txt', $path->resolve('inside.txt'));
});

test('resolve() returns the correct absolute path for a nested file', function () use ($evdirJail): void {
    $path = new EvdirPath($evdirJail);
    $expected = $path->jailRoot() . DIRECTORY_SEPARATOR . 'sub' . DIRECTORY_SEPARATOR . 'deep.txt';
    assert_eq($expected, $path->resolve('sub/deep.txt'));
});

test("resolve('') returns the jail root itself", function () use ($evdirJail): void {
    $path = new EvdirPath($evdirJail);
    assert_eq($path->jailRoot(), $path->resolve(''));
});

test('resolve() re-anchors a leading-slash path to the jail (strips the slash)', function () use ($evdirJail): void {
    $path = new EvdirPath($evdirJail);
    // '/inside.txt' -> ltrim -> 'inside.txt' -> in-jail file.
    assert_eq($path->jailRoot() . DIRECTORY_SEPARATOR . 'inside.txt', $path->resolve('/inside.txt'));
});

// ── Traversal / hostile input → null ─────────────────────────────────────────

test("resolve('../') escapes the jail and returns null", function () use ($evdirJail): void {
    $path = new EvdirPath($evdirJail);
    assert_null($path->resolve('../'));
});

test("resolve('../../etc/passwd') returns null", function () use ($evdirJail): void {
    $path = new EvdirPath($evdirJail);
    assert_null($path->resolve('../../etc/passwd'));
});

test("resolve('/etc/passwd') (absolute) returns null", function () use ($evdirJail): void {
    $path = new EvdirPath($evdirJail);
    assert_null($path->resolve('/etc/passwd'));
});

test("resolve('C:\\\\Windows') (Windows drive) returns null", function () use ($evdirJail): void {
    $path = new EvdirPath($evdirJail);
    assert_null($path->resolve('C:\\Windows'));
});

test('resolve() rejects a NUL byte in the path', function () use ($evdirJail): void {
    $path = new EvdirPath($evdirJail);
    assert_null($path->resolve("a\0b"));
});

test("resolve() rejects a scheme/wrapper ('phar://...') ", function () use ($evdirJail): void {
    $path = new EvdirPath($evdirJail);
    assert_null($path->resolve('phar://x/y'));
    assert_null($path->resolve('http://evil.example/x'));
});

// ── §3.2 documented behaviour: weird NON-EXISTENT names are contained, not
//    an escape. We assert CONTAINMENT (cannot escape) rather than null. ────────

test("resolve('....//') is treated as an in-jail name and cannot escape", function () use ($evdirJail): void {
    $path = new EvdirPath($evdirJail);
    $r = $path->resolve('....//');
    // §3.2 not-yet-existing branch: parent = root, leaf = '....' (a legal
    // name), so this is an IN-JAIL create target — provably contained.
    assert_not_null($r, "'....//' resolves to an in-jail create target under §3.2");
    assert_eq($path->jailRoot() . DIRECTORY_SEPARATOR . '....', $r);
    assert_true(
        str_starts_with($r, $path->jailRoot() . DIRECTORY_SEPARATOR),
        "'....//' must resolve strictly inside the jail",
    );
});

test("resolve('..%2f..%2f') (literal, un-decoded) is a contained name, not an escape", function () use ($evdirJail): void {
    $path = new EvdirPath($evdirJail);
    $r = $path->resolve('..%2f..%2f');
    // The caller decodes URLs, not EvdirPath. As a literal string this is one
    // path segment that does not exist -> an in-jail create target. It cannot
    // escape: the '%2f' is literal text, never a separator.
    assert_not_null($r, "literal '..%2f..%2f' resolves to an in-jail create target under §3.2");
    assert_true(
        str_starts_with($r, $path->jailRoot() . DIRECTORY_SEPARATOR),
        "literal '..%2f..%2f' must resolve strictly inside the jail",
    );
    // And it definitely does not reach the parent of the jail.
    assert_false(
        str_contains($r, dirname($path->jailRoot()) . DIRECTORY_SEPARATOR . 'outside.txt'),
        'must not reach an out-of-jail target',
    );
});

// ── Not-yet-existing targets (create-dir / upload destinations) ──────────────

test("resolve('newfile.txt') returns an in-jail path even though it doesn't exist", function () use ($evdirJail): void {
    $path = new EvdirPath($evdirJail);
    $r = $path->resolve('newfile.txt');
    assert_eq($path->jailRoot() . DIRECTORY_SEPARATOR . 'newfile.txt', $r);
    assert_false(file_exists($r), 'target must not exist — this is a create target');
});

test("resolve('sub/newfile.txt') returns the right in-jail path for a nested create target", function () use ($evdirJail): void {
    $path = new EvdirPath($evdirJail);
    $expected = $path->jailRoot() . DIRECTORY_SEPARATOR . 'sub' . DIRECTORY_SEPARATOR . 'newfile.txt';
    assert_eq($expected, $path->resolve('sub/newfile.txt'));
});

test("resolve('nope/newfile.txt') returns null (parent does not exist)", function () use ($evdirJail): void {
    $path = new EvdirPath($evdirJail);
    assert_null($path->resolve('nope/newfile.txt'));
});

test("resolve('../newfile.txt') returns null (parent escapes the jail)", function () use ($evdirJail): void {
    $path = new EvdirPath($evdirJail);
    assert_null($path->resolve('../newfile.txt'));
});

test("resolve('sub/..') canonicalises back to the jail root (existing-target branch)", function () use ($evdirJail): void {
    $path = new EvdirPath($evdirJail);
    // 'sub/..' is an EXISTING path that realpath() collapses to the root, so
    // it is accepted via the §3.2 5a branch and returns the root exactly.
    assert_eq($path->jailRoot(), $path->resolve('sub/..'));
});

// ── Symlink escape policy (guarded) ──────────────────────────────────────────

test('symlink escape cases (skipped if symlink() unsupported)', function () use ($evdirJail, $evdirSymlinks): void {
    if (!$evdirSymlinks) {
        // Not a failure: the platform/filesystem forbids symlink(). Record it.
        echo "  # SKIP symlink tests: symlink() unavailable on this filesystem\n";

        return;
    }

    $path = new EvdirPath($evdirJail);

    // 'escape' -> parent of jail; anything under it must be rejected.
    assert_null($path->resolve('escape/passwd-ish'));
    assert_null($path->resolve('escape'));

    // 'outfile' -> an out-of-jail real file; following it escapes -> null.
    assert_null($path->resolve('outfile'));

    // Policy sanity: an IN-JAIL symlink still resolves to its in-jail target.
    $inlink = $path->resolve('inlink');
    assert_not_null($inlink, 'in-jail symlink must resolve');
    assert_eq($path->jailRoot() . DIRECTORY_SEPARATOR . 'inside.txt', $inlink);
});

// ── relative() ───────────────────────────────────────────────────────────────

test("relative(resolve('sub/deep.txt')) round-trips to 'sub/deep.txt'", function () use ($evdirJail): void {
    $path = new EvdirPath($evdirJail);
    $abs = $path->resolve('sub/deep.txt');
    assert_not_null($abs);
    assert_eq('sub/deep.txt', $path->relative($abs));
});

test('relative(jailRoot) returns the empty string', function () use ($evdirJail): void {
    $path = new EvdirPath($evdirJail);
    assert_eq('', $path->relative($path->jailRoot()));
});

test('relative() always uses forward slashes for URL consistency', function () use ($evdirJail): void {
    $path = new EvdirPath($evdirJail);
    $abs = $path->resolve('sub/deep.txt');
    assert_not_null($abs);
    assert_false(str_contains($path->relative($abs), '\\'), 'relative() output must not contain a backslash');
});
