<?php

declare(strict_types=1);

/**
 * EvdirUpload — the hardened upload pipeline (RCE-critical).
 *
 * Replaces the legacy DirectoryListing::upload / __formatUploadArray /
 * __processUpload (index.php ~lines 253-341), which sniffed only the MIME type
 * (allowing PHP-as-text/plain), did no extension check, and wrote straight into
 * the web-served jail. See docs/plans/02-security.md §3.5 and findings V2/V16.
 *
 * The class implements the ORDERED validation chain from §3.5 and rejects on the
 * first failure. It is designed to be unit-testable in CLI:
 *
 *  - validate($row, $relDir) runs the content-dependent checks (steps 1,2,4-8)
 *    WITHOUT is_uploaded_file()/move_uploaded_file(), so a test can feed a
 *    normalised row whose tmp_name points at a real temp file and get a real
 *    finfo MIME sniff plus a real UploadResult.
 *  - is_uploaded_file() and move_uploaded_file() (which only succeed for genuine
 *    HTTP uploads) are reached through injected callables that default to the
 *    real functions; a test passes stand-ins so the move/is-uploaded steps can
 *    be exercised without a live upload.
 *
 * The extension denylist+allowlist logic (extensionAllowed()) is a public static
 * helper shared verbatim with EvdirArchive, so a zip cannot smuggle in a `.php`.
 */
final class EvdirUpload
{
    /**
     * Absolute extension denylist (lowercase, no leading dot). Wins over the
     * allowlist. Every dot-separated EXTENSION segment (i.e. every component
     * after the filename stem) of an upload/entry name is checked against this;
     * a single match rejects the file. This is the double-extension defence
     * (shell.php.jpg → rejected on `php`) and closes the server-executable /
     * interpretable / active-content classes.
     *
     * @var list<string>
     */
    public const EXTENSION_DENYLIST = [
        // PHP family
        'php', 'php2', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8',
        'phps', 'phpt', 'pht', 'phtm', 'phtml', 'phar', 'pgif',
        // Server-side includes / server config
        'shtm', 'shtml', 'htaccess', 'htpasswd',
        // HTML/XHTML (runs in the jail's origin — V16)
        'htm', 'html', 'xhtml', 'xht',
        // CGI / scripting languages
        'cgi', 'pl', 'pm', 'perl', 'py', 'pyc', 'pyo', 'rb',
        'sh', 'bash', 'ksh', 'csh', 'zsh',
        // Java / .NET / classic ASP / JSP
        'asp', 'aspx', 'asa', 'asax', 'cer', 'jsp', 'jspx', 'jsw', 'jsv',
        'jhtml', 'jar', 'war', 'ear', 'class',
        // Native executables / Windows scripting
        'exe', 'dll', 'so', 'com', 'bat', 'cmd', 'scr', 'msi', 'msp',
        'hta', 'vbs', 'vbe', 'ps1', 'wsf', 'wsh',
        // Misc dangerous
        'inc',
    ];

    /**
     * Fixed extension ↔ finfo-MIME equivalence map (§3.5 step 7c). The detected
     * MIME must appear in the list for the file's final extension, so PHP bytes
     * named `.jpg`, or a PNG renamed `.jpg`, are rejected as a mismatch even if
     * the detected type is itself allowlisted.
     *
     * Where finfo is unreliable, a conservative, documented equivalence set is
     * used: the OOXML/ODF office formats are ZIP containers and libmagic often
     * reports them as application/zip; the legacy OLE office formats (doc/xls/
     * ppt) sniff as an OLE/CDFV2 storage. Those alternates are accepted, but
     * crucially auto-extraction (§3.5 step 10) only triggers when the FINAL
     * extension is literally `zip`, so a `.docx` that sniffs as application/zip
     * is never unzipped.
     *
     * @var array<string, list<string>>
     */
    private const EXTENSION_MIME_MAP = [
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'gif'  => ['image/gif'],
        'webp' => ['image/webp'],
        'avif' => ['image/avif'],
        'bmp'  => ['image/bmp', 'image/x-ms-bmp', 'image/x-bmp'],
        // svg intentionally has no mapping — SVG upload is disallowed (stored
        // XSS: served statically without the app CSP, its script runs
        // in-origin). See issue #17 and EvdirConfig::$allowedUploadExtensions.
        'pdf'  => ['application/pdf', 'application/x-pdf'],
        'txt'  => ['text/plain'],
        'csv'  => ['text/csv', 'text/plain'],
        'md'   => ['text/markdown', 'text/x-markdown', 'text/plain'],
        'zip'  => ['application/zip', 'application/x-zip', 'application/x-zip-compressed'],
        'tar'  => ['application/x-tar', 'application/tar'],
        'gz'   => ['application/gzip', 'application/x-gzip'],
        'mp3'  => ['audio/mpeg', 'audio/mp3', 'audio/x-mpeg'],
        'mp4'  => ['video/mp4', 'audio/mp4', 'application/mp4'],
        'webm' => ['video/webm', 'audio/webm'],
        'ogg'  => ['audio/ogg', 'video/ogg', 'application/ogg'],
        'flac' => ['audio/flac', 'audio/x-flac'],
        'wav'  => ['audio/x-wav', 'audio/wav', 'audio/wave', 'audio/vnd.wave'],
        'doc'  => ['application/msword', 'application/x-ole-storage', 'application/vnd.ms-office', 'application/CDFV2'],
        'xls'  => ['application/vnd.ms-excel', 'application/x-ole-storage', 'application/vnd.ms-office', 'application/CDFV2'],
        'ppt'  => ['application/vnd.ms-powerpoint', 'application/x-ole-storage', 'application/vnd.ms-office', 'application/CDFV2'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/x-zip'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/x-zip'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/x-zip'],
        'odt'  => ['application/vnd.oasis.opendocument.text', 'application/zip', 'application/x-zip'],
        'ods'  => ['application/vnd.oasis.opendocument.spreadsheet', 'application/zip', 'application/x-zip'],
        'odp'  => ['application/vnd.oasis.opendocument.presentation', 'application/zip', 'application/x-zip'],
    ];

    /** Real (or injected) is_uploaded_file() — an anti-tmp-path-spoof gate. */
    private readonly \Closure $isUploadedFile;

    /** Real (or injected) move_uploaded_file() — the only sanctioned mover. */
    private readonly \Closure $moveUploaded;

    /**
     * @param EvdirConfig   $config
     * @param EvdirPath     $path            The jail; every destination is resolved through it.
     * @param callable|null $isUploadedFile  Test hook: callable(string $tmp): bool. Defaults to is_uploaded_file().
     * @param callable|null $moveUploaded    Test hook: callable(string $tmp, string $dest): bool. Defaults to move_uploaded_file().
     */
    public function __construct(
        private readonly EvdirConfig $config,
        private readonly EvdirPath $path,
        ?callable $isUploadedFile = null,
        ?callable $moveUploaded = null,
    ) {
        $this->isUploadedFile = $isUploadedFile !== null
            ? $isUploadedFile(...)
            : is_uploaded_file(...);
        $this->moveUploaded = $moveUploaded !== null
            ? $moveUploaded(...)
            : move_uploaded_file(...);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Shared extension helper (used by EvdirUpload AND EvdirArchive)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * True if the file may be accepted on extension grounds: no EXTENSION
     * segment is on the denylist AND the final extension is on the supplied
     * allowlist. This single method is the identical extension gate used by
     * both the upload pipeline (§3.5 step 6) and per zip entry (§3.6), so a
     * zip cannot smuggle a type the direct-upload path would reject.
     *
     * @param string       $filename          A basename (path components ignored).
     * @param list<string> $allowedExtensions  Lowercase allowlist (config.allowedUploadExtensions).
     */
    public static function extensionAllowed(string $filename, array $allowedExtensions): bool
    {
        if (self::extensionSegmentsDenied($filename)) {
            return false;
        }

        $ext = self::finalExtension($filename);
        if ($ext === '') {
            return false;
        }

        foreach ($allowedExtensions as $allowed) {
            if (strtolower((string) $allowed) === $ext) {
                return true;
            }
        }

        return false;
    }

    /**
     * True if ANY dot-separated extension segment (every component after the
     * filename stem) is on the absolute denylist. The stem itself is not
     * checked, so a legitimate file whose *name* happens to be a denied token
     * (e.g. `sh.png`, `so.jpg`) is not falsely rejected, while any real
     * double-extension (`x.php.gif`, `evil.phtml`) is caught.
     */
    public static function extensionSegmentsDenied(string $filename): bool
    {
        $base = strtolower(rtrim(basename($filename), " ."));
        $segments = explode('.', $base);
        // Drop the stem; only the extension chain matters for the denylist.
        $extSegments = array_slice($segments, 1);

        foreach ($extSegments as $seg) {
            if ($seg !== '' && in_array($seg, self::EXTENSION_DENYLIST, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The lowercased final extension of a basename, or '' if there is none or
     * the name is a leading-dot "hidden" name (`.htaccess` → '').
     */
    public static function finalExtension(string $filename): string
    {
        $base = rtrim(basename($filename), " .");
        $dot = strrpos($base, '.');
        if ($dot === false || $dot === 0) {
            return '';
        }

        return strtolower(substr($base, $dot + 1));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Normalisation (was __formatUploadArray)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Turn PHP's $_FILES['upload'] (parallel name/tmp_name/size/error arrays)
     * into a flat list of per-file rows. Handles both the multi shape (`name`
     * is an array) and the single shape (`name` is a string). Everything is
     * coerced to the expected scalar type and missing pieces default to a
     * "no file" row so malformed input can never fatally error.
     *
     * @param array<string, mixed> $filesUploadArray
     * @return list<array{name: string, tmp_name: string, size: int, error: int}>
     */
    public function normalize(array $filesUploadArray): array
    {
        if (!isset($filesUploadArray['name'])) {
            return [];
        }

        $rows = [];

        if (is_array($filesUploadArray['name'])) {
            $names = $filesUploadArray['name'];
            $tmps  = is_array($filesUploadArray['tmp_name'] ?? null) ? $filesUploadArray['tmp_name'] : [];
            $sizes = is_array($filesUploadArray['size'] ?? null) ? $filesUploadArray['size'] : [];
            $errs  = is_array($filesUploadArray['error'] ?? null) ? $filesUploadArray['error'] : [];

            $count = count($names);
            for ($i = 0; $i < $count; $i++) {
                $rows[] = [
                    'name'     => (string) ($names[$i] ?? ''),
                    'tmp_name' => (string) ($tmps[$i] ?? ''),
                    'size'     => (int) ($sizes[$i] ?? 0),
                    'error'    => (int) ($errs[$i] ?? UPLOAD_ERR_NO_FILE),
                ];
            }

            return $rows;
        }

        $rows[] = [
            'name'     => (string) $filesUploadArray['name'],
            'tmp_name' => (string) ($filesUploadArray['tmp_name'] ?? ''),
            'size'     => (int) ($filesUploadArray['size'] ?? 0),
            'error'    => (int) ($filesUploadArray['error'] ?? UPLOAD_ERR_NO_FILE),
        ];

        return $rows;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Public entry points
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Normalise $_FILES['upload'] and run the full pipeline for each file.
     *
     * @param array<string, mixed> $filesUploadArray
     * @param string               $relDir The jail-relative destination directory.
     * @return list<UploadResult>          One result per file (or [Disabled]/[Empty]).
     */
    public function handle(array $filesUploadArray, string $relDir): array
    {
        if (!$this->config->enableUploads) {
            return [UploadResult::Disabled];
        }

        $rows = $this->normalize($filesUploadArray);

        // Honour the single-file config (mirrors the legacy behaviour).
        if (!$this->config->enableMultiFileUploads && count($rows) > 1) {
            $rows = [$rows[0]];
        }

        if ($rows === []) {
            return [UploadResult::Empty];
        }

        $results = [];
        foreach ($rows as $row) {
            $results[] = $this->process($row, $relDir);
        }

        return $results;
    }

    /**
     * PURE validation: steps 1,2,4-8 of §3.5 (everything except the
     * is_uploaded_file / move_uploaded_file filesystem hooks). Callable in CLI
     * with a hand-built row whose tmp_name is a real file.
     *
     * @param array{name?: string, tmp_name?: string, size?: int|string, error?: int|string} $row
     */
    public function validate(array $row, string $relDir): UploadResult
    {
        if (!$this->config->enableUploads) {
            return UploadResult::Disabled;                       // step 1
        }

        $mapped = $this->mapUploadError((int) ($row['error'] ?? UPLOAD_ERR_NO_FILE));
        if ($mapped !== null) {
            return $mapped;                                       // step 2
        }

        return $this->inspect($row, $relDir)['result'];          // steps 4-8
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Pipeline internals
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * The full per-row pipeline including the filesystem-effecting steps.
     *
     * @param array{name?: string, tmp_name?: string, size?: int|string, error?: int|string} $row
     */
    private function process(array $row, string $relDir): UploadResult
    {
        // step 2 — upload error code
        $mapped = $this->mapUploadError((int) ($row['error'] ?? UPLOAD_ERR_NO_FILE));
        if ($mapped !== null) {
            return $mapped;
        }

        // step 3 — anti-spoof: the tmp path must be a genuine uploaded file
        $tmp = (string) ($row['tmp_name'] ?? '');
        if ($tmp === '' || ($this->isUploadedFile)($tmp) !== true) {
            return UploadResult::Failed;
        }

        // steps 4-8 — size, name, extension, MIME agreement, destination
        $c = $this->inspect($row, $relDir);
        if ($c['result'] !== UploadResult::Ok) {
            return $c['result'];
        }

        /** @var string $dest */
        $dest = $c['dest'];
        /** @var string $ext */
        $ext = $c['ext'];

        // step 9 — the ONLY sanctioned mover
        if (($this->moveUploaded)($tmp, $dest) !== true) {
            return UploadResult::Failed;
        }

        // step 11 — never leave an executable bit
        @chmod($dest, 0644);

        // step 10 — staged, zip-slip-safe extraction (delegated, never inlined)
        if ($ext === 'zip'
            && $this->config->enableUnzipping
            && class_exists('ZipArchive')
            && class_exists('EvdirArchive')
        ) {
            $archive = new EvdirArchive($this->config, $this->path);
            if ($archive->extract($dest, $relDir) !== true) {
                // A hostile/oversized archive: remove the uploaded zip so it
                // cannot linger in the served jail.
                @unlink($dest);

                return UploadResult::Failed;
            }

            if ($this->config->deleteZipAfterUploading) {
                @unlink($dest);
            }
        }

        return UploadResult::Ok;
    }

    /**
     * Steps 4-8: content-dependent checks that need no upload-only functions.
     *
     * @param array{name?: string, tmp_name?: string, size?: int|string, error?: int|string} $row
     * @return array{result: UploadResult, name: ?string, ext: ?string, dest: ?string}
     */
    private function inspect(array $row, string $relDir): array
    {
        $fail = static fn (UploadResult $r): array => ['result' => $r, 'name' => null, 'ext' => null, 'dest' => null];

        // step 4 — size bounds
        $size = (int) ($row['size'] ?? 0);
        if ($size <= 0) {
            return $fail(UploadResult::Empty);
        }
        if ($size > $this->config->maxUploadBytes) {
            return $fail(UploadResult::TooLarge);
        }

        // step 5 — filename sanitisation & normalisation
        $name = $this->sanitiseFilename((string) ($row['name'] ?? ''));
        if ($name === null) {
            return $fail(UploadResult::BlockedType);
        }

        // step 6 — extension denylist + allowlist
        if (!self::extensionAllowed($name, $this->config->allowedUploadExtensions)) {
            return $fail(UploadResult::BlockedType);
        }
        $ext = self::finalExtension($name);

        // step 7 — MIME sniff must be allowlisted AND agree with the extension
        $tmp = (string) ($row['tmp_name'] ?? '');
        if ($tmp === '' || !is_file($tmp)) {
            return $fail(UploadResult::Failed);
        }
        if (!$this->mimeAgrees($tmp, $ext)) {
            return $fail(UploadResult::BlockedType);
        }

        // step 8 — destination inside the jail
        $relPath = ($relDir === '' ? '' : $relDir) . '/' . $name;
        $dest = $this->path->resolve($relPath);
        if ($dest === null) {
            return $fail(UploadResult::Failed);
        }
        if (file_exists($dest) && !$this->config->overwriteOnUpload) {
            return ['result' => UploadResult::Exists, 'name' => $name, 'ext' => $ext, 'dest' => $dest];
        }

        return ['result' => UploadResult::Ok, 'name' => $name, 'ext' => $ext, 'dest' => $dest];
    }

    /**
     * §3.5 step 5: basename → NFC-normalise (if intl present) → reject control
     * chars/NUL → trim trailing dots and spaces → reject empty → enforce the
     * strict name charset (leading dot rejected, so hidden files are refused).
     *
     * @return string|null The sanitised name, or null if it is unacceptable.
     */
    private function sanitiseFilename(string $raw): ?string
    {
        // a. strip any path components
        $name = basename($raw);

        // b. NFC normalise, only if the intl extension is available
        if (function_exists('normalizer_normalize')) {
            $normalised = normalizer_normalize($name, \Normalizer::FORM_C);
            if (is_string($normalised)) {
                $name = $normalised;
            }
        }

        // c. reject control characters (0x00-0x1F, 0x7F) including NUL
        if (preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            return null;
        }

        // d. trim TRAILING dots and spaces ("shell.php." / "shell.php ")
        $name = rtrim($name, " .");

        // e. reject an empty result
        if ($name === '') {
            return null;
        }

        // f. strict charset; first char must be alnum (no leading-dot hidden name)
        if (preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9._ -]{0,254})$/', $name) !== 1) {
            return null;
        }

        return $name;
    }

    /**
     * §3.5 step 7: the finfo content sniff must be in the config MIME allowlist
     * AND be consistent with the file's final extension.
     */
    private function mimeAgrees(string $tmp, string $ext): bool
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detected = $finfo->file($tmp);
        if (!is_string($detected) || $detected === '') {
            return false;
        }

        // 7b — must be an allowlisted type at all
        if (!in_array($detected, $this->config->allowedUploadMimeTypes, true)) {
            return false;
        }

        // 7c — must match the extension's fixed equivalence set
        $allowedForExt = self::EXTENSION_MIME_MAP[$ext] ?? null;
        if ($allowedForExt === null) {
            return false;
        }

        return in_array($detected, $allowedForExt, true);
    }

    /**
     * §3.5 step 2: map a PHP upload error code to an UploadResult, or null when
     * the code is UPLOAD_ERR_OK (proceed).
     */
    private function mapUploadError(int $error): ?UploadResult
    {
        return match ($error) {
            UPLOAD_ERR_OK      => null,
            UPLOAD_ERR_NO_FILE => UploadResult::Empty,
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => UploadResult::TooLarge,
            default            => UploadResult::Failed,
        };
    }
}
