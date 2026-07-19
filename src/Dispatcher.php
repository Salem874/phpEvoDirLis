<?php

declare(strict_types=1);

/**
 * EvdirDispatcher — the single front controller and the ONLY entry to any
 * action. It enforces the fixed authorisation gate order from
 * docs/plans/02-security.md §3.4 so V1 (auth bypass on mutations) cannot recur,
 * emits the full response header set + nonce CSP (§3.8) before any output,
 * gates preview reads (§3.9, V5), keeps destructive actions POST + CSRF +
 * PRG-redirected (§3.4, V6/V10), and leaks no IP / debug (§3.10, V14).
 *
 * Gate order in run():
 *   1. build EvdirRequest, EvdirAuth::boot(isHttps)  (session + error policy)
 *   2. config is injected (the single-file build hands in the 00-header config)
 *   3. mint per-request nonce, emit ALL security headers + nonce CSP
 *   4. Auth::enforceIpWhitelist(remoteAddr) → generic 403 (no IP echo) if blocked
 *   5. classify the action via match(true)
 *   6. preview → requireAuth, then jailed EvdirThumbnail::stream()
 *   7. mutating (upload|createDir|deleteFile|deleteDir) → requireAuth BEFORE any
 *      FS call, then Csrf::validate() → 403 on failure, then the jailed service
 *   8. success on a POST → PRG: 303 + one-shot session flash + Location back to
 *      the current dir; a GET refresh then cannot resubmit
 *   9. otherwise render the listing (login view when passwordProtect + !authed)
 *
 * The dispatcher owns the flash-message state that used to be the legacy
 * $successMsg / $errorMsg globals; it stores a one-shot flash in the session on
 * a PRG redirect and reads-and-clears it on the following GET.
 */
final class EvdirDispatcher
{
    public function __construct(
        private readonly EvdirConfig $config,
        private readonly string $css,
        private readonly string $js,
    ) {
    }

    /**
     * The single request entry point. Never returns meaningfully — it writes a
     * response and lets the script end (or exits early for redirects / streams
     * / rejections).
     */
    public function run(): void
    {
        // 1. Request boundary + session/error-policy boot (derive isHttps from
        //    the raw request first, per §3.4 step 1).
        $request = EvdirRequest::fromGlobals();
        EvdirAuth::boot($request->isHttps());

        $auth = new EvdirAuth($this->config);
        $csrf = new EvdirCsrf();

        // 3. Per-request nonce + the FULL header set (before ANY output, §3.8).
        $nonce = base64_encode(random_bytes(16));
        $this->sendSecurityHeaders($nonce, $request->isHttps());

        // 4. IP allowlist — generic 403, NEVER echo the client IP (§3.10, V14).
        if (!$auth->enforceIpWhitelist($request->remoteAddr())) {
            $this->reject403();
        }

        // Build the jail once; a broken startDirectory is a generic 500.
        try {
            $path = new EvdirPath($this->config->startDirectory);
        } catch (\Throwable) {
            http_response_code(500);
            header('Content-Type: text/html; charset=utf-8');
            echo "<!doctype html><title>500</title><p>Internal server error.</p>\n";
            return;
        }

        $view = new EvdirView($this->config, $this->css, $this->js, $nonce);

        // 5. Classify (match(true); order matters — auth actions first).
        $action = $this->classify($request);

        // 6/7. Gate + execute.
        switch ($action) {
            case 'logout':
                $this->handleLogout($request, $auth, $csrf);
                return;

            case 'login':
                $this->handleLogin($request, $auth, $csrf, $view);
                return;

            case 'preview':
                // Preview reads files → gate it like a mutation's auth check (V5).
                if (!$auth->requireAuth()) {
                    echo $view->renderLogin($request, $csrf);
                    return;
                }
                $this->handlePreview($request, $path);
                return;

            case 'upload':
            case 'createDir':
            case 'deleteFile':
            case 'deleteDir':
                $this->handleMutation($action, $request, $auth, $csrf, $path, $view);
                return;

            case 'filter':
            case 'list':
            default:
                $this->renderListing($request, $auth, $csrf, $path, $view);
                return;
        }
    }

    /**
     * Classify the request into exactly one action. Mutating actions require
     * POST; preview/filter/list are GET. Auth actions (logout/login) win first.
     */
    private function classify(EvdirRequest $request): string
    {
        $post = $request->isPost();

        return match (true) {
            $post && $request->wantsLogout()                    => 'logout',
            $post && $request->password() !== null              => 'login',
            $post && $request->hasUpload()                      => 'upload',
            $post && $request->directoryName() !== null         => 'createDir',
            $post && $request->postDeleteFileTarget() !== null  => 'deleteFile',
            $post && $request->postDeleteDirTarget() !== null   => 'deleteDir',
            $request->previewTarget() !== null                  => 'preview',
            $request->filter() !== null && $request->filter() !== '' => 'filter',
            default                                             => 'list',
        };
    }

    // ───────────────────────────── Auth actions ──────────────────────────────

    private function handleLogout(EvdirRequest $request, EvdirAuth $auth, EvdirCsrf $csrf): void
    {
        // Logout is a POST form carrying the CSRF token; validate it anyway so
        // a cross-site GET/POST cannot force a logout.
        if ($csrf->validate($request->csrfToken())) {
            $auth->logout();
        }
        $this->redirectToDir($request);
    }

    private function handleLogin(EvdirRequest $request, EvdirAuth $auth, EvdirCsrf $csrf, EvdirView $view): void
    {
        if (!$csrf->validate($request->csrfToken())) {
            echo $view->renderLogin($request, $csrf, 'Your session expired. Please try again.');
            return;
        }

        if ($auth->isLockedOut()) {
            echo $view->renderLogin($request, $csrf, 'Too many attempts. Please wait and try again.');
            return;
        }

        if ($auth->attempt($request->password())) {
            // Success → PRG so a refresh does not re-post the password.
            $this->setFlash('success', 'Signed in.');
            $this->redirectToDir($request);
            return;
        }

        // Failure: re-render login with a generic error; never re-populate the
        // password field (recognised 3.3.7 security exception).
        echo $view->renderLogin($request, $csrf, 'Incorrect password.');
    }

    // ───────────────────────────── Preview (read) ────────────────────────────

    private function handlePreview(EvdirRequest $request, EvdirPath $path): void
    {
        $target = (string) $request->previewTarget();
        $abs = $path->resolve($target);
        if ($abs === null || !is_file($abs)) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo "Not found\n";
            return;
        }

        // EvdirThumbnail::stream() sets its own Content-Type and exits.
        (new EvdirThumbnail($this->config))->stream($abs);
    }

    // ───────────────────────────── Mutations ─────────────────────────────────

    /**
     * Gate + execute a mutating action. Order per §3.4 step 6/7: requireAuth
     * BEFORE any filesystem call, then CSRF, then the jailed service, then PRG.
     */
    private function handleMutation(string $action, EvdirRequest $request, EvdirAuth $auth, EvdirCsrf $csrf, EvdirPath $path, EvdirView $view): void
    {
        if (!$auth->requireAuth()) {
            echo $view->renderLogin($request, $csrf);
            return;
        }

        if (!$csrf->validate($request->csrfToken())) {
            $this->reject403();
        }

        $relDir = $request->dir();

        [$type, $message] = match ($action) {
            'upload'     => $this->doUpload($request, $path, $relDir),
            'createDir'  => $this->doCreateDir($request, $path, $relDir),
            'deleteFile' => $this->doDeleteFile($request, $path),
            'deleteDir'  => $this->doDeleteDir($request, $path),
            default      => ['error', 'Unknown action.'],
        };

        $this->setFlash($type, $message);
        $this->redirectToDir($request);
    }

    /**
     * @return array{0:string,1:string} [flashType, message]
     */
    private function doUpload(EvdirRequest $request, EvdirPath $path, string $relDir): array
    {
        $upload = new EvdirUpload($this->config, $path);
        $results = $upload->handle($request->uploadedFiles(), $relDir);

        $ok = 0;
        $failed = 0;
        $firstFailure = null;
        foreach ($results as $result) {
            if ($result->isSuccess()) {
                $ok++;
            } else {
                $failed++;
                $firstFailure ??= $result;
            }
        }

        if ($failed === 0 && $ok > 0) {
            return ['success', $ok === 1 ? 'File uploaded successfully.' : "{$ok} files uploaded successfully."];
        }
        if ($ok > 0 && $firstFailure !== null) {
            return ['error', "{$ok} uploaded; {$failed} failed. " . $firstFailure->message()];
        }

        return ['error', $firstFailure?->message() ?? 'The upload failed. Please try again.'];
    }

    /**
     * @return array{0:string,1:string}
     */
    private function doCreateDir(EvdirRequest $request, EvdirPath $path, string $relDir): array
    {
        $ops = new EvdirFileOps($this->config, $path);
        $name = (string) $request->directoryName();

        return $ops->createDirectory($relDir, $name)
            ? ['success', 'Folder created.']
            : ['error', 'Could not create that folder.'];
    }

    /**
     * @return array{0:string,1:string}
     */
    private function doDeleteFile(EvdirRequest $request, EvdirPath $path): array
    {
        $ops = new EvdirFileOps($this->config, $path);
        $target = (string) $request->postDeleteFileTarget();

        return $ops->deleteFile($target)
            ? ['success', 'File deleted.']
            : ['error', 'Could not delete that file.'];
    }

    /**
     * @return array{0:string,1:string}
     */
    private function doDeleteDir(EvdirRequest $request, EvdirPath $path): array
    {
        $ops = new EvdirFileOps($this->config, $path);
        $target = (string) $request->postDeleteDirTarget();

        return $ops->deleteDirectory($target)
            ? ['success', 'Folder deleted.']
            : ['error', 'Could not delete that folder.'];
    }

    // ───────────────────────────── Listing render ────────────────────────────

    private function renderListing(EvdirRequest $request, EvdirAuth $auth, EvdirCsrf $csrf, EvdirPath $path, EvdirView $view): void
    {
        // requireAuth gates rendering too when passwordProtect (§3.4 step 10).
        if (!$auth->requireAuth()) {
            echo $view->renderLogin($request, $csrf);
            return;
        }

        $listing = new EvdirListing($this->config, $path);
        $data = $listing->list(
            $request->dir(),
            $request->sortField(),
            $request->sortOrder(),
            $request->filter(),
        );

        $flash = $this->takeFlash();

        header('Content-Type: text/html; charset=utf-8');
        echo $view->render($data, $flash, $request, $csrf, $auth->isAuthenticated());
    }

    // ───────────────────────────── Flash (PRG) ───────────────────────────────

    private function setFlash(string $type, string $message): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['evdir_flash'] = ['type' => $type, 'message' => $message];
        }
    }

    /**
     * Read and CLEAR the one-shot flash left by the previous PRG redirect.
     *
     * @return array{type:string,message:string}|null
     */
    private function takeFlash(): ?array
    {
        $flash = $_SESSION['evdir_flash'] ?? null;
        unset($_SESSION['evdir_flash']);

        if (!is_array($flash) || !isset($flash['type'], $flash['message'])) {
            return null;
        }

        return ['type' => (string) $flash['type'], 'message' => (string) $flash['message']];
    }

    // ───────────────────────────── HTTP helpers ──────────────────────────────

    /**
     * Post-Redirect-Get: 303 back to the current directory listing so a browser
     * refresh cannot resubmit the POST (kills refresh-resubmit and any GET
     * destructive link). Location is same-origin (path + ?dir=).
     */
    private function redirectToDir(EvdirRequest $request): void
    {
        $self = $request->selfUrl();
        if ($self === '') {
            $self = '/';
        }

        $dir = $request->dir();
        $location = $self;
        if ($dir !== '') {
            $encoded = implode('/', array_map('rawurlencode', explode('/', $dir)));
            $location = $self . '?dir=' . $encoded;
        }

        http_response_code(303);
        header('Location: ' . $location);
    }

    /**
     * Generic 403 with NO client IP and NO reason echoed (§3.10, V14).
     */
    private function reject403(): never
    {
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        echo "<!doctype html><title>403 Forbidden</title><p>Forbidden.</p>\n";
        exit;
    }

    /**
     * Emit the full response-header set + the nonce CSP (§3.8). No
     * 'unsafe-inline'; style-src / script-src are nonce-only; img-src allows
     * 'self' (thumbnails) + data: (embedded SVG icons). HSTS only over HTTPS.
     */
    private function sendSecurityHeaders(string $nonce, bool $isHttps): void
    {
        if (headers_sent()) {
            return;
        }

        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        header('Cross-Origin-Opener-Policy: same-origin');
        header('Cross-Origin-Resource-Policy: same-origin');
        header('Permissions-Policy: geolocation=(), microphone=(), camera=(), interest-cohort=()');

        if ($isHttps) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }

        $csp = "default-src 'none'; "
            . "base-uri 'none'; "
            . "form-action 'self'; "
            . "frame-ancestors 'none'; "
            . "img-src 'self' data:; "
            . "style-src 'nonce-{$nonce}'; "
            . "script-src 'nonce-{$nonce}'; "
            . "font-src 'self' data:; "
            . "connect-src 'none'; "
            . "object-src 'none'";
        header('Content-Security-Policy: ' . $csp);
    }
}
