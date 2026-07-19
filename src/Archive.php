<?php

declare(strict_types=1);

/**
 * EvdirArchive — zip-slip-safe, zip-bomb-capped archive extraction.
 *
 * Replaces the legacy `$zip->extractTo(realpath($currentDirectory))`
 * (index.php ~lines 327-338), which extracted every entry verbatim — so a
 * crafted entry name like `../../shell.php` escaped the destination (arbitrary
 * write → RCE) and a 42 KB nested bomb could fill the disk. See
 * docs/plans/02-security.md §3.6 and findings V3/V11.
 *
 * Algorithm (never calls extractTo):
 *   PASS 1  Validate EVERY entry with no writes: reject empty/NUL/backslash,
 *           leading '/', drive letters, any '..' segment, symlink entries, any
 *           entry whose basename fails the SAME extension gate as EvdirUpload
 *           (so a zip cannot smuggle a `.php`), and any entry that breaks the
 *           zip-bomb caps (per-entry size, cumulative size, compression ratio,
 *           entry count).
 *   PASS 2  Extract to a private staging dir OUTSIDE the web root
 *           (sys_get_temp_dir), streaming each entry with a hard size cap.
 *   PASS 3  Move each validated file into the jail through EvdirPath::resolve
 *           (null → abort), creating intermediate dirs via resolved paths only.
 *
 * On ANY failure the whole extraction aborts: nothing partially written into
 * the jail is left behind (already-moved files are rolled back) and the staging
 * dir is always cleaned up. Returns true only when everything landed cleanly
 * inside the jail.
 */
final class EvdirArchive
{
    /** Maximum number of entries in an archive (entry-count DoS cap). */
    public const MAX_ENTRIES = 2048;

    /** Maximum uncompressed size of any single entry (100 MiB). */
    public const MAX_ENTRY_BYTES = 104857600;

    /** Maximum cumulative uncompressed size across all entries (512 MiB). */
    public const MAX_TOTAL_BYTES = 536870912;

    /** Maximum uncompressed:compressed ratio for any single entry. */
    public const MAX_RATIO = 100;

    /**
     * Caps are constructor parameters (defaulting to the class constants) so a
     * test can drive the reject paths with tiny archives instead of building a
     * 2049-entry / half-gigabyte fixture — the class stays `final`.
     */
    public function __construct(
        private readonly EvdirConfig $config,
        private readonly EvdirPath $path,
        private readonly int $maxEntries = self::MAX_ENTRIES,
        private readonly int $maxEntryBytes = self::MAX_ENTRY_BYTES,
        private readonly int $maxTotalBytes = self::MAX_TOTAL_BYTES,
        private readonly int $maxRatio = self::MAX_RATIO,
    ) {
    }

    /**
     * Extract $zipPath into the jail-relative directory $destRelDir.
     *
     * @return bool True only if every entry validated and landed inside the jail.
     */
    public function extract(string $zipPath, string $destRelDir): bool
    {
        if (!class_exists('ZipArchive')) {
            return false;
        }

        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CHECKCONS) !== true) {
            return false;
        }

        $num = $zip->numFiles;
        if ($num > $this->maxEntries) {
            $zip->close();

            return false;
        }
        if ($num <= 0) {
            // An empty (or unreadable-count) archive: nothing to do, no harm.
            $zip->close();

            return $num === 0;
        }

        // ── PASS 1: validate every entry, write nothing ──────────────────────
        /** @var list<array{name: string, isDir: bool}> $entries */
        $entries = [];
        $total = 0;

        for ($i = 0; $i < $num; $i++) {
            $st = $zip->statIndex($i);
            if ($st === false) {
                $zip->close();

                return false;
            }

            $name = (string) $st['name'];

            if (!$this->validEntryName($name)) {
                $zip->close();

                return false;
            }
            if ($this->isSymlinkEntry($zip, $i)) {
                $zip->close();

                return false;
            }

            $isDir = str_ends_with($name, '/');

            if (!$isDir) {
                // Per-entry extension gate — identical to EvdirUpload's.
                if (!EvdirUpload::extensionAllowed(basename($name), $this->config->allowedUploadExtensions)) {
                    $zip->close();

                    return false;
                }

                // Zip-bomb caps.
                $size = (int) $st['size'];
                $comp = (int) $st['comp_size'];

                if ($size > $this->maxEntryBytes) {
                    $zip->close();

                    return false;
                }

                $total += $size;
                if ($total > $this->maxTotalBytes) {
                    $zip->close();

                    return false;
                }

                if ($comp > 0 && ($size / $comp) > $this->maxRatio) {
                    $zip->close();

                    return false;
                }
            }

            $entries[] = ['name' => $name, 'isDir' => $isDir];
        }

        // ── PASS 2: extract to a private staging dir outside the web root ────
        $staging = $this->makeStagingDir();
        if ($staging === null) {
            $zip->close();

            return false;
        }

        foreach ($entries as $entry) {
            if ($entry['isDir']) {
                continue;
            }

            $stagePath = $staging . '/' . $entry['name'];
            if (!$this->mkdirsPlain(dirname($stagePath))) {
                $this->rrmdir($staging);
                $zip->close();

                return false;
            }

            $stream = $zip->getStream($entry['name']);
            if ($stream === false) {
                $this->rrmdir($staging);
                $zip->close();

                return false;
            }

            $ok = $this->copyCapped($stream, $stagePath, $this->maxEntryBytes);
            if (is_resource($stream)) {
                fclose($stream);
            }
            if (!$ok) {
                $this->rrmdir($staging);
                $zip->close();

                return false;
            }
        }

        $zip->close();

        // ── PASS 3: move validated files into the jail via resolve() ─────────
        /** @var list<string> $moved */
        $moved = [];

        foreach ($entries as $entry) {
            $rel = ($destRelDir === '' ? '' : $destRelDir) . '/' . $entry['name'];

            if ($entry['isDir']) {
                if ($this->mkdirsResolved(rtrim($rel, '/')) === null) {
                    return $this->abort($moved, $staging);
                }
                continue;
            }

            // Ensure the parent chain exists (jail-resolved), then resolve the leaf.
            if ($this->mkdirsResolved(dirname($rel)) === null) {
                return $this->abort($moved, $staging);
            }

            $target = $this->path->resolve($rel);
            if ($target === null) {
                return $this->abort($moved, $staging);
            }
            if (file_exists($target) && !$this->config->overwriteOnUpload) {
                return $this->abort($moved, $staging);
            }

            if (!$this->moveFile($staging . '/' . $entry['name'], $target)) {
                return $this->abort($moved, $staging);
            }

            @chmod($target, 0644);
            $moved[] = $target;
        }

        $this->rrmdir($staging);

        return true;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Validation helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * §3.6 step 1-2: reject empty/NUL/backslash names, absolute paths, drive
     * letters, and any `..` path segment.
     */
    private function validEntryName(string $name): bool
    {
        if ($name === '') {
            return false;
        }
        if (str_contains($name, "\0")) {
            return false;
        }
        if (str_contains($name, '\\')) {
            return false;
        }
        if (str_starts_with($name, '/')) {
            return false;
        }
        if (preg_match('#^[A-Za-z]:#', $name) === 1) {
            return false;
        }

        foreach (explode('/', $name) as $segment) {
            if ($segment === '..') {
                return false;
            }
        }

        return true;
    }

    /**
     * §3.6 step 3: detect a symlink entry via the unix mode stored in the
     * external attributes (S_IFLNK = 0xA000).
     */
    private function isSymlinkEntry(\ZipArchive $zip, int $index): bool
    {
        $opsys = 0;
        $attr = 0;
        if ($zip->getExternalAttributesIndex($index, $opsys, $attr) !== true) {
            return false;
        }
        if ($opsys !== \ZipArchive::OPSYS_UNIX) {
            return false;
        }

        $mode = ($attr >> 16) & 0xFFFF;

        return ($mode & 0xF000) === 0xA000;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Filesystem helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Create a private staging directory outside the web root.
     *
     * @return string|null Absolute staging path, or null on failure.
     */
    private function makeStagingDir(): ?string
    {
        try {
            $suffix = bin2hex(random_bytes(8));
        } catch (\Throwable) {
            $suffix = (string) mt_rand();
        }

        $dir = rtrim(sys_get_temp_dir(), '/\\') . '/evdir_zip_' . $suffix;

        if (is_dir($dir) || !@mkdir($dir, 0700) && !is_dir($dir)) {
            return null;
        }

        return $dir;
    }

    /**
     * Create a plain directory tree on the STAGING side. Safe because all entry
     * names have already passed validEntryName() (no `..`, no absolute paths),
     * so the join can never escape the staging root.
     */
    private function mkdirsPlain(string $dir): bool
    {
        if (is_dir($dir)) {
            return true;
        }

        return @mkdir($dir, 0700, true) || is_dir($dir);
    }

    /**
     * Create a nested directory INSIDE the jail, one level at a time, resolving
     * each level through EvdirPath so no step can escape. Existing levels are
     * left as-is.
     *
     * @return string|null The resolved absolute leaf dir, or null if any level
     *                     failed to resolve into the jail or could not be made.
     */
    private function mkdirsResolved(string $relDir): ?string
    {
        $relDir = trim(str_replace('\\', '/', $relDir), '/');
        if ($relDir === '' || $relDir === '.') {
            return $this->path->resolve('');
        }

        $current = '';
        $abs = null;
        foreach (explode('/', $relDir) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            $current = $current === '' ? $segment : $current . '/' . $segment;
            $abs = $this->path->resolve($current);
            if ($abs === null) {
                return null;
            }
            if (!is_dir($abs)) {
                if (!@mkdir($abs, 0755) && !is_dir($abs)) {
                    return null;
                }
            }
        }

        return $abs;
    }

    /**
     * Copy a stream to $dest, failing if more than $cap bytes are read (defence
     * against a lying central-directory size).
     */
    private function copyCapped(mixed $stream, string $dest, int $cap): bool
    {
        $out = @fopen($dest, 'wb');
        if ($out === false) {
            return false;
        }

        $written = 0;
        $ok = true;

        while (!feof($stream)) {
            $chunk = fread($stream, 8192);
            if ($chunk === false) {
                $ok = false;
                break;
            }
            if ($chunk === '') {
                continue;
            }

            $written += strlen($chunk);
            if ($written > $cap) {
                $ok = false;
                break;
            }

            if (fwrite($out, $chunk) === false) {
                $ok = false;
                break;
            }
        }

        fclose($out);

        return $ok;
    }

    /**
     * Move a staged file to its jail target: rename, else copy+unlink.
     */
    private function moveFile(string $src, string $dest): bool
    {
        if (@rename($src, $dest)) {
            return true;
        }
        if (@copy($src, $dest)) {
            @unlink($src);

            return true;
        }

        return false;
    }

    /**
     * Abort: roll back everything already moved into the jail, clean the
     * staging dir, and report failure.
     *
     * @param list<string> $moved
     */
    private function abort(array $moved, string $staging): bool
    {
        foreach ($moved as $file) {
            @unlink($file);
        }
        $this->rrmdir($staging);

        return false;
    }

    /**
     * Recursively remove a directory tree, unlinking symlinks without following.
     */
    private function rrmdir(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_link($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->rrmdir($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }
}
