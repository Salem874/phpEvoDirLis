<?php

declare(strict_types=1);

/**
 * EvdirFileOps — the jailed file/directory mutation engine.
 *
 * Split out of EvdirListing (which is read-only) so the mutating surface —
 * delete file, delete directory, create directory — lives in one small,
 * auditable class. Replaces the legacy deleteFile / deleteDirectory /
 * createDirectory (index.php ~lines 348-440). See
 * docs/plans/01-architecture.md §1.2 and docs/plans/02-security.md
 * §3.2/§3.10 and V6/V7/V17.
 *
 * Every path passed in is caller-supplied and hostile; every filesystem
 * operation is performed on a path produced by EvdirPath::resolve(). This is
 * defence in depth: the dispatcher already gates mutations behind auth + CSRF
 * (docs/plans/02-security.md §3.4), but these methods still refuse anything
 * that does not resolve strictly inside the jail, and refuse to delete the jail
 * root itself. The class also honours the config enable-flags as a second
 * guard, mirroring the legacy createDirectory's own enableDirectoryCreation
 * check.
 *
 * Failure is always a plain `false` with no reason surfaced — callers must not
 * distinguish "outside jail" from "not found" (path-oracle avoidance,
 * docs/plans/02-security.md §3.10).
 */
final class EvdirFileOps
{
    public function __construct(
        private readonly EvdirConfig $config,
        private readonly EvdirPath $path,
    ) {
    }

    /**
     * Delete a single file inside the jail.
     *
     * @param string $relFile Jail-relative path to the file.
     *
     * @return bool True on success; false if deletion is disabled, the path
     *              does not resolve into the jail, resolves to the jail root,
     *              or is not a regular file.
     */
    public function deleteFile(string $relFile): bool
    {
        if (!$this->config->enableFileDeletion) {
            return false;
        }

        $abs = $this->path->resolve($relFile);
        if ($abs === null) {
            return false;
        }
        if ($abs === $this->path->jailRoot()) {
            return false;
        }
        if (!is_file($abs)) {
            return false;
        }

        return @unlink($abs);
    }

    /**
     * Recursively delete a directory (and everything under it) inside the jail.
     *
     * Fixes the legacy check/act desync (V7): the legacy code checked
     * `__DIR__.'/'.$dir` but iterated/rmdir'd the *raw* `$dir`, so the
     * containment check and the deletion acted on different strings. Here a
     * SINGLE resolved absolute path ($abs) is used for the is-dir check, for
     * seeding the recursive iterator, AND for the final rmdir; every child is
     * additionally re-checked with realpath() containment before it is touched,
     * and symlinks are unlinked (never followed) so a symlinked directory can
     * never lead the delete out of the jail.
     *
     * @param string $relDir Jail-relative path to the directory.
     *
     * @return bool True on success; false if deletion is disabled, the path
     *              does not resolve into the jail, resolves to the jail root
     *              itself (which must never be deleted), or is not a directory.
     */
    public function deleteDirectory(string $relDir): bool
    {
        if (!$this->config->enableDirectoryDeletion) {
            return false;
        }

        $abs = $this->path->resolve($relDir);
        if ($abs === null) {
            return false;
        }
        // Never delete the jail root itself.
        if ($abs === $this->path->jailRoot()) {
            return false;
        }
        if (!is_dir($abs)) {
            return false;
        }

        $root = $this->path->jailRoot();
        $prefix = $root . DIRECTORY_SEPARATOR;

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($abs, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
        } catch (\Throwable) {
            return false;
        }

        foreach ($iterator as $item) {
            /** @var \SplFileInfo $item */
            $childPath = $item->getPathname();

            // A symlink is removed as a link — never followed, never rmdir'd
            // against its target. (RecursiveDirectoryIterator does not descend
            // into symlinked directories by default, so this only ever unlinks
            // the link node itself.)
            if ($item->isLink()) {
                if (!@unlink($childPath)) {
                    return false;
                }
                continue;
            }

            // Defence in depth: canonicalise and refuse anything that does not
            // sit strictly inside the jail before acting on it.
            $realChild = realpath($childPath);
            if ($realChild === false
                || ($realChild !== $root && !str_starts_with($realChild, $prefix))
            ) {
                return false;
            }

            $ok = $item->isDir() ? @rmdir($realChild) : @unlink($realChild);
            if (!$ok) {
                return false;
            }
        }

        return @rmdir($abs);
    }

    /**
     * Create a directory under a jailed parent.
     *
     * The leaf name is validated AFTER normalisation (spaces → underscores,
     * then lowercased, matching the legacy behaviour): empty, '.' and '..' are
     * rejected, and only `^[A-Za-z0-9._-]{1,255}$` is allowed. The PARENT is
     * jailed via EvdirPath::resolve (fixing V17: the legacy code jailed only
     * the leaf, leaving the parent on a blacklist-only path).
     *
     * Space policy: a single space becomes a single underscore, so
     * createDirectory($p, 'ok name') creates `ok_name`.
     *
     * @param string $relParentDir Jail-relative parent directory.
     * @param string $rawName      Caller-supplied leaf name (hostile).
     *
     * @return bool True on success; false if creation is disabled, the name is
     *              invalid, the parent does not resolve into the jail, the
     *              target does not resolve into the jail, or it already exists.
     */
    public function createDirectory(string $relParentDir, string $rawName): bool
    {
        if (!$this->config->enableDirectoryCreation) {
            return false;
        }

        $name = $this->sanitiseLeafName($rawName);
        if ($name === null) {
            return false;
        }

        // Jail the parent first: it must resolve to a real in-jail directory.
        $parentAbs = $this->path->resolve($relParentDir);
        if ($parentAbs === null || !is_dir($parentAbs)) {
            return false;
        }

        $parentRel = $this->path->relative($parentAbs);
        $targetRel = $parentRel === '' ? $name : $parentRel . '/' . $name;

        // Resolve the (not-yet-existing) target through the jail; its parent is
        // re-verified in-jail by EvdirPath::resolve's not-yet-exists branch.
        $targetAbs = $this->path->resolve($targetRel);
        if ($targetAbs === null) {
            return false;
        }
        if (file_exists($targetAbs)) {
            return false;
        }

        return @mkdir($targetAbs, 0755);
    }

    /**
     * Normalise and validate a directory leaf name.
     *
     * @return string|null The sanitised name, or null if it is not a legal
     *                     single-segment directory name.
     */
    private function sanitiseLeafName(string $rawName): ?string
    {
        // Spaces to underscores first (legacy), then lowercase (legacy).
        $name = str_replace(' ', '_', $rawName);
        $name = strtolower($name);

        // Reject the dangerous names BEFORE the charset check (they would
        // otherwise pass the character class).
        if ($name === '' || $name === '.' || $name === '..') {
            return null;
        }

        if (preg_match('/^[A-Za-z0-9._-]{1,255}$/', $name) !== 1) {
            return null;
        }

        return $name;
    }
}
