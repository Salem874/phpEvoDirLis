<?php

declare(strict_types=1);

/**
 * EvdirListing — the directory-listing engine.
 *
 * Replaces the legacy god-class methods __loadDirectory / __cleanFileList /
 * __scanDir / __getFileType / __supportsPreviews / __setSorting /
 * __getDirectoryTree / __formatSize (index.php ~lines 560-977). It reads a
 * jail-relative directory, applies the configured ignore rules, filters and
 * sorts the entries, and returns a plain associative-array DTO the View chunk
 * consumes. See docs/plans/01-architecture.md §1.2.
 *
 * This class NEVER touches superglobals: the dispatcher passes already-parsed
 * values (a jail-relative directory string, a SortField, a SortOrder and an
 * optional filter). Every filesystem path is produced through EvdirPath, so a
 * hostile `$relDir` (or a symlink inside the jail that escapes it) can only ever
 * resolve to null and is treated as "fall back to the jail root / skip", never
 * as an escape. See docs/plans/02-security.md V4/V5.
 *
 * ── DTO shape returned by list() ─────────────────────────────────────────────
 * [
 *   'currentPath' => string,     // jail-relative dir, normalised; '' at the root
 *   'breadcrumb'  => list<array{label: string, relPath: string}>,
 *                                 // ordered root->current; first entry is
 *                                 // ['label' => 'Index', 'relPath' => ''].
 *   'directories' => list<array{name: string, relPath: string}>,
 *                                 // relPath feeds `?dir=` links; empty when
 *                                 // showSubDirectories is false.
 *   'files'       => list<array{
 *       name:         string,     // display name (from scandir)
 *       extension:    ?string,    // lowercased, or null when the name has none
 *       iconCategory: ?string,    // === extension for now; the IconRegistry
 *                                 //   chunk maps this later (do NOT hard-depend
 *                                 //   on EvdirIconRegistry existing yet)
 *       relPath:      string,     // jail-relative path for the file link
 *       size:         string,     // human-readable, e.g. "1.5 KB"
 *       sizeBytes:    int,        // raw byte size (used for size sorting)
 *       modified:     int,        // unix mtime (used for modified sorting)
 *       mime:         string,     // finfo MIME type
 *       preview:      bool,       // true only when showThumbnails AND the mime
 *                                 //   is a GD-previewable image
 *   }>,
 * ]
 */
final class EvdirListing
{
    /**
     * MIME types eligible for an inline GD thumbnail preview. Deliberately
     * narrower than the upload allowlist: only the raster formats the
     * EvdirThumbnail chunk can decode and re-encode. (Legacy previews were
     * jpeg/png/gif; webp is added here because GD supports it where present.)
     *
     * @var list<string>
     */
    private const PREVIEWABLE_MIME = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
    ];

    public function __construct(
        private readonly EvdirConfig $config,
        private readonly EvdirPath $path,
    ) {
    }

    /**
     * List a jail-relative directory into the DTO documented on this class.
     *
     * @param string     $relDir Jail-relative directory to list. Resolved
     *                           through EvdirPath; if it does not resolve to an
     *                           in-jail directory the jail root is listed
     *                           instead (never an out-of-jail path).
     * @param SortField  $sort   Field to sort files by.
     * @param SortOrder  $order  Direction to sort files in.
     * @param string|null $filter Case-insensitive substring applied to file
     *                            names; null/empty means "no filter".
     *
     * @return array{
     *     currentPath: string,
     *     breadcrumb: list<array{label: string, relPath: string}>,
     *     directories: list<array{name: string, relPath: string}>,
     *     files: list<array{name: string, extension: ?string, iconCategory: ?string, relPath: string, size: string, sizeBytes: int, modified: int, mime: string, preview: bool}>
     * }
     */
    public function list(string $relDir, SortField $sort, SortOrder $order, ?string $filter): array
    {
        // Resolve the requested directory. Anything that fails to resolve to an
        // in-jail directory falls back to the jail root — we never operate on
        // an unresolved (potentially out-of-jail) path.
        $absDir = $this->path->resolve($relDir);
        if ($absDir === null || !is_dir($absDir)) {
            $absDir = $this->path->jailRoot();
        }

        $currentPath = $this->path->relative($absDir);

        $directories = [];
        $files = [];

        $entries = scandir($absDir);
        if ($entries === false) {
            $entries = [];
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);

        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            // Logical jail-relative path (drives URLs/links) …
            $relEntry = $currentPath === '' ? $name : $currentPath . '/' . $name;
            // … resolved to a trusted absolute path for stat/mime. A null here
            // means the entry escapes the jail (e.g. a symlink pointing out) —
            // skip it entirely (defence in depth).
            $absEntry = $this->path->resolve($relEntry);
            if ($absEntry === null || !file_exists($absEntry)) {
                continue;
            }

            if (is_dir($absEntry)) {
                if ($this->isIgnoredDirectory($name)) {
                    continue;
                }
                $directories[] = [
                    'name' => $name,
                    'relPath' => $relEntry,
                ];
                continue;
            }

            if ($this->isIgnoredFile($name)) {
                continue;
            }

            // Case-insensitive substring filter, applied to file names only.
            if ($filter !== null && $filter !== ''
                && !str_contains(strtolower($name), strtolower($filter))
            ) {
                continue;
            }

            $files[] = $this->buildFileEntry($name, $relEntry, $absEntry, $finfo);
        }

        if (!$this->config->showSubDirectories) {
            $directories = [];
        }

        // Directories: natural, case-insensitive name order (legacy behaviour).
        usort(
            $directories,
            static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']),
        );

        $files = $this->sortFiles($files, $sort, $order);

        return [
            'currentPath' => $currentPath,
            'breadcrumb' => $this->buildBreadcrumb($currentPath),
            'directories' => $directories,
            'files' => $files,
        ];
    }

    /**
     * Assemble a single file entry for the DTO.
     *
     * @return array{name: string, extension: ?string, iconCategory: ?string, relPath: string, size: string, sizeBytes: int, modified: int, mime: string, preview: bool}
     */
    private function buildFileEntry(string $name, string $relPath, string $absPath, finfo $finfo): array
    {
        $extension = $this->extensionOf($name);

        $mime = $finfo->file($absPath);
        if ($mime === false) {
            $mime = 'application/octet-stream';
        }

        $sizeBytes = filesize($absPath);
        if ($sizeBytes === false) {
            $sizeBytes = 0;
        }

        $modified = filemtime($absPath);
        if ($modified === false) {
            $modified = 0;
        }

        return [
            'name' => $name,
            'extension' => $extension,
            // Icon hook: the IconRegistry chunk maps this to an SVG family.
            // For now it simply mirrors the raw lowercased extension (or null).
            'iconCategory' => $extension,
            'relPath' => $relPath,
            'size' => $this->formatSize($sizeBytes),
            'sizeBytes' => $sizeBytes,
            'modified' => $modified,
            'mime' => $mime,
            'preview' => $this->isPreviewable($mime),
        ];
    }

    /**
     * Sort the file list by the chosen field, then reverse for descending.
     *
     * Name uses human-natural, case-insensitive ordering (so "file2" precedes
     * "file10"); size and modified compare their numeric values directly.
     *
     * @param  list<array{name: string, extension: ?string, iconCategory: ?string, relPath: string, size: string, sizeBytes: int, modified: int, mime: string, preview: bool}> $files
     * @return list<array{name: string, extension: ?string, iconCategory: ?string, relPath: string, size: string, sizeBytes: int, modified: int, mime: string, preview: bool}>
     */
    private function sortFiles(array $files, SortField $sort, SortOrder $order): array
    {
        $comparator = match ($sort) {
            SortField::Name => static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']),
            SortField::Size => static fn (array $a, array $b): int => $a['sizeBytes'] <=> $b['sizeBytes'],
            SortField::Modified => static fn (array $a, array $b): int => $a['modified'] <=> $b['modified'],
        };

        usort($files, $comparator);

        if ($order === SortOrder::Desc) {
            $files = array_reverse($files);
        }

        return $files;
    }

    /**
     * Build the breadcrumb/tree from root to the current directory.
     *
     * @return list<array{label: string, relPath: string}>
     */
    private function buildBreadcrumb(string $currentPath): array
    {
        $crumbs = [['label' => 'Index', 'relPath' => '']];

        if ($currentPath === '') {
            return $crumbs;
        }

        $segments = array_filter(
            explode('/', $currentPath),
            static fn (string $s): bool => $s !== '' && $s !== '.' && $s !== '..',
        );

        $accum = '';
        foreach ($segments as $segment) {
            $accum = $accum === '' ? $segment : $accum . '/' . $segment;
            $crumbs[] = ['label' => $segment, 'relPath' => $accum];
        }

        return $crumbs;
    }

    /**
     * Whether a directory entry should be hidden from the listing.
     */
    private function isIgnoredDirectory(string $name): bool
    {
        if ($this->config->ignoreDotDirectories && str_starts_with($name, '.')) {
            return true;
        }

        return in_array($name, $this->config->ignoredDirectories, true);
    }

    /**
     * Whether a file entry should be hidden from the listing.
     */
    private function isIgnoredFile(string $name): bool
    {
        if ($this->config->ignoreDotFiles && str_starts_with($name, '.')) {
            return true;
        }

        if (in_array($name, $this->config->ignoredFileNames, true)) {
            return true;
        }

        $extension = $this->extensionOf($name);
        if ($extension !== null) {
            $ignored = array_map(
                static fn (string $e): string => strtolower($e),
                $this->config->ignoredFileExtensions,
            );
            if (in_array($extension, $ignored, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The lowercased extension of a name, or null when it has none.
     */
    private function extensionOf(string $name): ?string
    {
        $info = pathinfo($name);
        if (!isset($info['extension']) || $info['extension'] === '') {
            return null;
        }

        return strtolower($info['extension']);
    }

    /**
     * True only when thumbnails are enabled and the mime is GD-previewable.
     */
    private function isPreviewable(string $mime): bool
    {
        if (!$this->config->showThumbnails) {
            return false;
        }

        return in_array($mime, self::PREVIEWABLE_MIME, true);
    }

    /**
     * Human-readable size formatting — a faithful port of the legacy
     * __formatSize (B/KB/MB/GB/TB, rounded to 2 decimals).
     */
    private function formatSize(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];

        $bytes = max($bytes, 0);
        $pow = (int) floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);

        $value = $bytes / (1024 ** $pow);

        return round($value, 2) . ' ' . $units[$pow];
    }
}
