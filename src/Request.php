<?php

declare(strict_types=1);

/**
 * EvdirRequest — the single funnel for superglobal reads (docs/plans/01-
 * architecture.md §1.2 item 20; docs/plans/02-security.md Boundary A).
 *
 * This is the ONLY class in the application that reads request state, and it
 * reads only the four arrays injected into its constructor — never the live
 * `$_GET`/`$_POST`/`$_FILES`/`$_SERVER` superglobals directly. That makes it
 * fully unit-testable (construct with fake arrays, assert on the typed
 * accessors) and gives the rest of the codebase a single, typed boundary
 * between "hostile client input" and everything else.
 *
 * Every accessor is null-safe: missing keys never trigger a notice/warning
 * (all lookups use `??`), and every value handed back is typed. Values are
 * still UNTRUSTED beyond their PHP type — e.g. dir() is a raw string that the
 * filesystem jail (EvdirPath) must still sanitise; this class deliberately
 * does no semantic validation, only safe extraction.
 *
 * ── The PHP_SELF fix (V13) ────────────────────────────────────────────────
 * selfUrl() is the one accessor with a security-critical implementation
 * detail: it is built from `$_SERVER['REQUEST_URI']` (path only, query
 * stripped via strtok), and NEVER from `$_SERVER['PHP_SELF']`. The legacy
 * code echoed PHP_SELF directly into a form `action="..."` attribute
 * (index.php line 3697), which is reflected XSS: PHP_SELF includes any extra
 * PATH_INFO segments the client appends after the script name
 * (`/index.php/"><script>...`) and Apache/PHP do not sanitise that segment.
 * See docs/plans/02-security.md §3.7.
 *
 * ── Why classification isn't here ────────────────────────────────────────
 * This class is a pure typed reader. Deciding WHAT to do with a request
 * (e.g. "this is an upload request, dispatch to EvdirUpload") is the
 * dispatcher's job (Chunk 8), not this class's.
 */
final class EvdirRequest
{
    /**
     * @param array $get    Raw `$_GET`-shaped array.
     * @param array $post   Raw `$_POST`-shaped array.
     * @param array $files  Raw `$_FILES`-shaped array.
     * @param array $server Raw `$_SERVER`-shaped array.
     */
    public function __construct(
        private readonly array $get,
        private readonly array $post,
        private readonly array $files,
        private readonly array $server,
    ) {
    }

    /**
     * Construct from the real superglobals. The dispatcher (and only the
     * dispatcher) calls this at the request boundary; tests always use the
     * injecting constructor directly with fake arrays instead.
     */
    public static function fromGlobals(): self
    {
        return new self($_GET, $_POST, $_FILES, $_SERVER);
    }

    /**
     * The requested directory, relative to the jail root. Raw and still
     * untrusted — EvdirPath::resolve() performs the actual containment
     * check; this accessor only casts to string, it does not sanitise.
     */
    public function dir(): string
    {
        return (string) ($this->get['dir'] ?? '');
    }

    /**
     * True if a directory-delete was requested (`?delete` present and
     * truthy), alongside dir(). Whether deletion is actually permitted is
     * an authorization/config decision made elsewhere.
     */
    public function wantsDelete(): bool
    {
        return isset($this->get['delete']) && (bool) $this->get['delete'];
    }

    /**
     * The filename targeted for single-file deletion, or null if none was
     * requested.
     */
    public function deleteFileTarget(): ?string
    {
        return isset($this->get['deleteFile']) ? (string) $this->get['deleteFile'] : null;
    }

    /**
     * The filename targeted for thumbnail/preview generation, or null if
     * none was requested.
     */
    public function previewTarget(): ?string
    {
        return isset($this->get['preview']) ? (string) $this->get['preview'] : null;
    }

    /**
     * The requested sort field, safely defaulted via SortField::fromRequest.
     */
    public function sortField(): SortField
    {
        return SortField::fromRequest(isset($this->get['order']) ? (string) $this->get['order'] : null);
    }

    /**
     * The requested sort order, safely defaulted via SortOrder::fromRequest.
     */
    public function sortOrder(): SortOrder
    {
        return SortOrder::fromRequest(isset($this->get['sort']) ? (string) $this->get['sort'] : null);
    }

    /**
     * The raw filter/search string, or null if none was supplied. Not
     * escaped here — escaping happens once, at output, via Html::esc().
     */
    public function filter(): ?string
    {
        return isset($this->get['filter']) ? (string) $this->get['filter'] : null;
    }

    /**
     * The submitted login password, or null if none was posted. Returned
     * completely verbatim — no trimming, no htmlspecialchars(), no
     * normalisation — so EvdirAuth can hash_equals() it exactly as typed.
     */
    public function password(): ?string
    {
        return isset($this->post['password']) ? (string) $this->post['password'] : null;
    }

    /**
     * The name for a to-be-created directory, or null if none was posted.
     */
    public function directoryName(): ?string
    {
        return isset($this->post['directory']) ? (string) $this->post['directory'] : null;
    }

    /**
     * The submitted CSRF token, or null if none was posted.
     */
    public function csrfToken(): ?string
    {
        return isset($this->post['csrf']) ? (string) $this->post['csrf'] : null;
    }

    /**
     * The jail-relative file targeted for deletion via a POST form, or null.
     *
     * Destructive actions are POST-only in v6 (docs/plans/02-security.md §3.4,
     * V10 / V6): the per-row Delete control is a `<form method="post">` carrying
     * a hidden `deleteFile` field, never a `?deleteFile=` GET link. This is the
     * accessor the dispatcher gates behind auth + CSRF before touching the FS.
     * (The legacy GET accessor deleteFileTarget() is retained only for tests /
     * back-compat and is NOT used for mutation.)
     */
    public function postDeleteFileTarget(): ?string
    {
        return isset($this->post['deleteFile']) ? (string) $this->post['deleteFile'] : null;
    }

    /**
     * The jail-relative directory targeted for deletion via a POST form, or null.
     * POST-only, gated exactly like postDeleteFileTarget().
     */
    public function postDeleteDirTarget(): ?string
    {
        return isset($this->post['deleteDir']) ? (string) $this->post['deleteDir'] : null;
    }

    /**
     * True if a logout was requested (the masthead `<button name="logout">`
     * POST form). Logout is a POST so it is CSRF-protected and cannot be
     * triggered by a cross-site GET.
     */
    public function wantsLogout(): bool
    {
        return isset($this->post['logout']);
    }

    /**
     * The raw `$_FILES['upload']` structure, or `[]` if no upload field was
     * present. Normalising this PHP-native (parallel-array-per-field) shape
     * into one row per uploaded file is EvdirUpload's job, not this class's
     * — here we only expose it safely.
     */
    public function uploadedFiles(): array
    {
        return $this->files['upload'] ?? [];
    }

    /**
     * True if an `upload` file field is present AND at least one of the
     * submitted files has a non-empty name (i.e. the browser actually
     * attached something, rather than submitting an empty file input).
     */
    public function hasUpload(): bool
    {
        $upload = $this->uploadedFiles();
        if ($upload === []) {
            return false;
        }

        $names = $upload['name'] ?? null;
        if ($names === null) {
            return false;
        }

        foreach ((array) $names as $name) {
            if (is_array($name)) {
                // Nested (multi-dimensional) $_FILES shape; flatten one level.
                foreach ($name as $n) {
                    if (is_string($n) && $n !== '') {
                        return true;
                    }
                }
                continue;
            }

            if (is_string($name) && $name !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * The client's direct connection address, or null if unavailable.
     * Deliberately REMOTE_ADDR only — see docs/plans/02-security.md §1.2:
     * this code must never read X-Forwarded-For or similar, since those are
     * trivially spoofable unless a trusted proxy is guaranteed to set them.
     */
    public function remoteAddr(): ?string
    {
        return isset($this->server['REMOTE_ADDR']) ? (string) $this->server['REMOTE_ADDR'] : null;
    }

    /**
     * True if the current request arrived over HTTPS, judged only from
     * direct server variables (`HTTPS` != 'off', or `SERVER_PORT` == 443) —
     * never from X-Forwarded-Proto or similar client-influenceable headers.
     */
    public function isHttps(): bool
    {
        $https = $this->server['HTTPS'] ?? null;
        if ($https !== null && $https !== '' && $https !== 'off') {
            return true;
        }

        $port = $this->server['SERVER_PORT'] ?? null;
        if ($port !== null && (string) $port === '443') {
            return true;
        }

        return false;
    }

    /**
     * The safe form-action / self-URL target: the request path with the
     * query string stripped, taken from REQUEST_URI. NEVER PHP_SELF — see
     * the class-level doc comment and docs/plans/02-security.md §3.7. This
     * is the fix for the reflected-XSS PHP_SELF sink (V13).
     *
     * @return string The path portion of REQUEST_URI, or '' if REQUEST_URI
     *                 is missing.
     */
    public function selfUrl(): string
    {
        $uri = $this->server['REQUEST_URI'] ?? '';
        if (!is_string($uri) || $uri === '') {
            return '';
        }

        $stripped = strtok($uri, '?');

        return $stripped === false ? '' : $stripped;
    }

    /**
     * The HTTP request method, defaulting to 'GET' when unknown (e.g. CLI).
     */
    public function method(): string
    {
        return isset($this->server['REQUEST_METHOD']) ? (string) $this->server['REQUEST_METHOD'] : 'GET';
    }

    /**
     * True if this is a POST request.
     */
    public function isPost(): bool
    {
        return $this->method() === 'POST';
    }
}
