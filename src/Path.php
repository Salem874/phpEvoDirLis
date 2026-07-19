<?php

declare(strict_types=1);

/**
 * EvdirPath — the filesystem jail (security keystone).
 *
 * This class is the single, canonical place where an untrusted, caller-
 * supplied relative path is turned into a trusted absolute path that is
 * *proven* to live inside the jail root. It replaces every legacy blacklist
 * idiom (`str_replace('..','')`, `ltrim('/')`, `strstr($dir,'../')`), all of
 * which are provably incomplete against overlap (`....//` → `../`),
 * encodings, and check/act desynchronisation. See docs/plans/02-security.md
 * §3.2 and defects V4/V6/V7/V17.
 *
 * The only correct containment is: *canonicalise, then verify the canonical
 * result is under the canonical root.* We do that with realpath() on both the
 * root (once, at construction) and each candidate (per resolve() call), then a
 * strict prefix check on the canonical strings.
 *
 * ── Symlink policy (deliberate, no opt-out) ──────────────────────────────
 * Because resolve() canonicalises the candidate with realpath(), a symlink
 * that lives *inside* the jail but points *outside* it resolves to its
 * out-of-jail target and is therefore REJECTED by the prefix check. This is
 * the correct, safe default: a listed directory that happens to contain a
 * symlink to /etc must never let a caller read /etc. Symlinks that resolve
 * to a target still inside the jail work normally. There is intentionally no
 * "follow symlinks out of the jail" option — offering one would re-open the
 * escape this class exists to close.
 *
 * ── Why the jail root is special-cased ───────────────────────────────────
 * The listing's home directory is the jail root itself (startDirectory, i.e.
 * `resolve('')`). For the root, `str_starts_with($root, $root . SEP)` is
 * false (a string is never a strict prefix of itself plus a separator), so
 * the `$real === $this->root` branch is required or the home directory would
 * be wrongly rejected as an escape.
 *
 * Callers MUST treat a null return as "refuse / 403", never as an empty
 * string (which would silently act on the current working directory).
 */
final class EvdirPath
{
    /**
     * The absolute, symlink-resolved jail root. Every resolved path is
     * guaranteed to be either exactly this value or a descendant of it.
     */
    private readonly string $root;

    /**
     * @param string $startDirectory The directory to jail to, resolved with
     *                               realpath() so it is absolute and free of
     *                               symlinks/`.`/`..` components.
     *
     * @throws \RuntimeException if $startDirectory does not resolve to an
     *         existing directory. We throw (rather than die()) so the class
     *         stays unit-testable; the dispatcher translates this into a
     *         generic 500 at the request boundary.
     */
    public function __construct(string $startDirectory)
    {
        $root = realpath($startDirectory);

        if ($root === false || !is_dir($root)) {
            throw new \RuntimeException('EvdirPath: start directory does not resolve to an existing directory.');
        }

        $this->root = $root;
    }

    /**
     * Resolve a caller-supplied, jail-relative path to a trusted absolute
     * path inside the jail, or null if it cannot be contained.
     *
     * Implements docs/plans/02-security.md §3.2 exactly, including the
     * not-yet-existing-target branch (used by create-directory and upload
     * destinations, where the leaf does not exist on disk yet).
     *
     * @param string $relative Untrusted path relative to the jail root.
     *
     * @return string|null Absolute in-jail path, or null if the input is
     *                     hostile, escapes the jail (including via a symlink),
     *                     or names a non-existent target under a non-existent
     *                     or out-of-jail parent.
     */
    public function resolve(string $relative): ?string
    {
        // 1. A NUL byte is poison for every downstream filesystem call
        //    (C string truncation). Reject outright.
        if (str_contains($relative, "\0")) {
            return null;
        }

        // 2. Treat the input as jail-relative ALWAYS: strip any leading
        //    slashes/backslashes so an absolute-looking path is re-anchored
        //    to the jail root rather than the filesystem root.
        $relative = ltrim($relative, "/\\");

        // 3. Reject Windows-drive-absolute ("C:\...") and scheme/wrapper
        //    ("phar://", "file://", "http://") shapes outright — realpath
        //    would not sanitise a stream wrapper.
        if (preg_match('#^[A-Za-z]:#', $relative) === 1 || str_contains($relative, '://')) {
            return null;
        }

        // 4. Lexically join to the root, then canonicalise the whole path.
        $candidate = $this->root . DIRECTORY_SEPARATOR . $relative;
        $real = realpath($candidate);

        // 5a. Target exists: verify containment on the CANONICAL path, so any
        //     symlink in the chain has already been resolved to its real
        //     target. This is what rejects in-jail symlinks that escape.
        if ($real !== false) {
            if ($real === $this->root) {
                return $real;
            }
            if (str_starts_with($real, $this->root . DIRECTORY_SEPARATOR)) {
                return $real;
            }

            return null; // escaped the jail (possibly via symlink)
        }

        // 5b. Target does not exist yet (create-dir / upload destination):
        //     canonicalise the PARENT, verify the parent is in-jail, then
        //     re-attach the leaf. The parent must exist and be contained; the
        //     leaf must be a real name (not '', '.' or '..').
        $parent = realpath(dirname($candidate));
        if ($parent === false) {
            return null;
        }
        if ($parent !== $this->root && !str_starts_with($parent, $this->root . DIRECTORY_SEPARATOR)) {
            return null;
        }

        $leaf = basename($candidate);
        if ($leaf === '' || $leaf === '.' || $leaf === '..') {
            return null;
        }

        return $parent . DIRECTORY_SEPARATOR . $leaf;
    }

    /**
     * Convert an already-resolved, in-jail absolute path back into the
     * jail-root-relative string used for display and URL building.
     *
     * The returned string always uses forward slashes regardless of platform
     * so URLs are consistent cross-platform; callers still pass it through
     * Html::url()/Html::attr() before it reaches HTML.
     *
     * @param string $absolute An absolute path previously returned by
     *                         resolve() (assumed already in-jail).
     *
     * @return string '' for the jail root itself, otherwise the relative path
     *                (forward-slash separated) with no leading separator.
     */
    public function relative(string $absolute): string
    {
        if ($absolute === $this->root) {
            return '';
        }

        $rel = ltrim(substr($absolute, strlen($this->root)), DIRECTORY_SEPARATOR);

        // Normalise to forward slashes for consistent URLs cross-platform.
        if (DIRECTORY_SEPARATOR !== '/') {
            $rel = str_replace(DIRECTORY_SEPARATOR, '/', $rel);
        }

        return $rel;
    }

    /**
     * The absolute, symlink-resolved jail root.
     */
    public function jailRoot(): string
    {
        return $this->root;
    }
}
