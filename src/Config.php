<?php

declare(strict_types=1);

/**
 * Immutable application configuration.
 *
 * Every setting from the legacy DirectoryListing config block (index.php,
 * historically lines ~30-156) lives here as a typed, readonly,
 * constructor-promoted property. Pure data, no behaviour — see
 * docs/plans/01-architecture.md §1.2.
 *
 * Deliberate deviations from the legacy defaults (see docs/plans/02-security.md):
 *  - `password` (plaintext) is replaced by `passwordHash` (empty by default;
 *    an empty hash with passwordProtect=true must fail closed at boot).
 *  - `allowedUploadExtensions` is a new, explicit extension allowlist of
 *    inert types (no php/phtml/phar/html/etc).
 *  - `maxUploadBytes` is a new hard cap (50 MiB default).
 *  - `allowedUploadMimeTypes` drops `text/plain` and `text/html` from the
 *    legacy default list (V2 — these permitted PHP-as-text-plain uploads).
 */
final class EvdirConfig
{
    public function __construct(
        // ----- General -----
        /** The top-level directory this script is jailed to, relative to this file. */
        public readonly string $startDirectory = '.',
        /** Shown in the browser title bar and page heading. Null to leave blank. */
        public readonly ?string $pageTitle = 'Evoluted Directory Listing Script',
        /** Whether to build absolute URLs from $directoryUrl instead of detecting them. */
        public readonly bool $includeUrl = false,
        /** Base URL to use when $includeUrl is true, trailing slash included. */
        public readonly string $directoryUrl = 'http://yoursite.com/main-directory-name-here/',

        // ----- Listing behaviour -----
        public readonly bool $showSubDirectories = true,
        public readonly bool $openLinksInNewTab = true,
        public readonly bool $showThumbnails = true,
        public readonly bool $enableFilterForm = true,

        // ----- Directory operations -----
        public readonly bool $enableDirectoryCreation = true,
        public readonly bool $enableDirectoryDeletion = true,

        // ----- File operations -----
        public readonly bool $enableFileDeletion = true,

        // ----- Uploads -----
        public readonly bool $enableUploads = true,
        public readonly bool $enableMultiFileUploads = true,
        public readonly bool $overwriteOnUpload = false,
        /**
         * Allowed MIME types for uploads, matched against a finfo content
         * sniff. Kept for defence-in-depth alongside the extension
         * allowlist; text/plain and text/html are intentionally absent.
         *
         * @var list<string>
         */
        public readonly array $allowedUploadMimeTypes = [
            'image/jpeg',
            'image/gif',
            'image/png',
            'image/bmp',
            'image/webp',
            'image/avif',
            // NOTE: image/svg+xml is deliberately NOT allowed — an uploaded SVG
            // is served statically as image/svg+xml WITHOUT this app's CSP, so
            // its embedded <script> would run in the site origin (stored XSS,
            // same class as text/html). See issue #17 / docs/plans/02-security.md.
            'audio/mpeg',
            'audio/mp3',
            'audio/mp4',
            'audio/x-aac',
            'audio/x-aiff',
            'audio/x-ms-wma',
            'audio/midi',
            'audio/ogg',
            'audio/flac',
            'video/ogg',
            'video/webm',
            'video/quicktime',
            'video/x-msvideo',
            'video/x-flv',
            'video/h261',
            'video/h263',
            'video/h264',
            'video/jpeg',
            'video/mp4',
            'text/css',
            'text/csv',
            'text/markdown',
            'text/calendar',
            // text/plain and the wav audio types are required so the txt/md/csv
            // and wav extensions on allowedUploadExtensions actually have a
            // reachable MIME pairing (issue #18). This does NOT weaken the RCE
            // defence: the executable-extension denylist in EvdirUpload runs
            // BEFORE the MIME check and rejects php/phtml/etc. regardless of the
            // sniffed type. text/html stays excluded — it executes in-origin.
            'text/plain',
            'audio/x-wav',
            'audio/wav',
            'audio/wave',
            'audio/vnd.wave',
            'application/pdf',
            'application/x-pdf',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/msword',
            'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.ms-powerpoint',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'application/vnd.oasis.opendocument.text',
            'application/vnd.oasis.opendocument.spreadsheet',
            'application/vnd.oasis.opendocument.presentation',
            'application/zip',
            'application/x-tar',
            'application/gzip',
        ],
        /**
         * Allowed file extensions for uploads (lowercase, no leading dot).
         * A safe allowlist of inert types only — no php/phtml/phar/html/etc.
         * This is checked in addition to, and independently of, the MIME
         * allowlist (see docs/plans/02-security.md §3.5).
         *
         * @var list<string>
         */
        public readonly array $allowedUploadExtensions = [
            // svg intentionally omitted — see the image/svg+xml note above (#17).
            'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp',
            'pdf', 'txt', 'csv', 'md',
            'zip', 'tar', 'gz',
            'mp3', 'mp4', 'webm', 'ogg', 'flac', 'wav',
            'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp',
        ],
        /** Hard cap on a single uploaded file's size, in bytes. Default 50 MiB. */
        public readonly int $maxUploadBytes = 52428800,

        // ----- Archive handling -----
        public readonly bool $enableUnzipping = true,
        public readonly bool $deleteZipAfterUploading = false,

        // ----- Theming -----
        public readonly bool $enableTheme = true,

        // ----- Authentication -----
        public readonly bool $passwordProtect = false,
        /**
         * A password_hash() output (e.g. PASSWORD_DEFAULT). Empty string
         * means "no password configured" — if passwordProtect is true and
         * this is empty, EvdirAuth must fail closed rather than silently
         * allow access. Never store a plaintext password here.
         */
        public readonly string $passwordHash = '',

        // ----- IP allowlisting -----
        public readonly bool $enableIpWhitelist = false,
        /** @var list<string> */
        public readonly array $ipWhitelist = ['127.0.0.1'],

        // ----- Visibility filters -----
        /** @var list<string> */
        public readonly array $ignoredFileExtensions = ['php', 'ini'],
        /** @var list<string> */
        public readonly array $ignoredFileNames = ['.htaccess', '.DS_Store', 'Thumbs.db'],
        /** @var list<string> */
        public readonly array $ignoredDirectories = [],
        public readonly bool $ignoreDotFiles = true,
        public readonly bool $ignoreDotDirectories = true,
    ) {
    }

    /**
     * The all-defaults configuration. The user-editable literal that
     * operators actually customise lives in src/00-header.php.
     */
    public static function fromDefaults(): self
    {
        return new self();
    }
}
