<?php

declare(strict_types=1);

/**
 * The single output-escaping funnel for the whole application.
 *
 * Every interpolation in template/page.php must go through one of these
 * static methods — see docs/plans/02-security.md §3.7 (V13, stored/reflected
 * XSS). Stateless by design so it needs no construction and can't drift.
 */
final class Html
{
    /**
     * Escape a value for an HTML text node (between tags).
     */
    public static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /**
     * Escape a value for a quoted HTML attribute value. Uses the same
     * encoding as esc() (ENT_QUOTES covers both ' and "), kept as a
     * separate method so call sites document their context and a future
     * divergence in encoding rules doesn't require touching every call
     * site.
     */
    public static function attr(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /**
     * Percent-encode a single path/query component for safe inclusion in a
     * URL (e.g. one segment of `?dir=...`). Not for a whole URL — see
     * attrUrl() for that.
     */
    public static function url(string $s): string
    {
        return rawurlencode($s);
    }

    /**
     * Escape a *complete* URL destined for an href/src attribute.
     *
     * Rejects dangerous pseudo-schemes (javascript:, vbscript:, data:) that
     * could execute script or smuggle content if echoed into an href/src,
     * returning '#' instead. Relative paths and http(s) URLs pass through
     * (still HTML-attribute-escaped).
     */
    public static function attrUrl(string $s): string
    {
        if (preg_match('#^\s*(javascript|vbscript|data):#i', $s) === 1) {
            return '#';
        }

        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}

/**
 * EvdirView — renders the listing DTO (and the login page) into the accessible
 * HTML page defined by docs/plans/04-markup-contract.md.
 *
 * By-construction escaping (security §3.7): the View turns the already-typed
 * listing DTO into a "view model" of pre-computed STRING fields, then hands it
 * to the template function evdir_render_page(). The template emits every
 * dynamic value through Html::* only — the View never passes raw HTML through.
 * Untrusted extensions never reach a CSS class raw: each file's icon class is
 * derived via EvdirIconRegistry::iconSlug() (a whitelist), so a hostile
 * `".txt"><img …"` extension can only ever map to a safe slug (or 'generic').
 *
 * The per-request nonce (security §3.8) is injected at construction and stamped
 * by the template onto the single <style>, the single <script>, and the
 * pre-paint theme snippet. The inlined CSS/JS strings are also injected (the
 * single-file build reads them from base64 constants and decodes once).
 */
final class EvdirView
{
    public function __construct(
        private readonly EvdirConfig $config,
        private readonly string $css,
        private readonly string $js,
        private readonly string $nonce,
    ) {
    }

    /**
     * Render the directory listing view.
     *
     * @param array               $listingData The EvdirListing::list() DTO.
     * @param array<string,mixed>|null $flash   One-shot flash: ['type'=>'success'|
     *                                          'info'|'error', 'message'=>string].
     */
    public function render(array $listingData, ?array $flash, EvdirRequest $request, EvdirCsrf $csrf, bool $authed): string
    {
        $currentPath = (string) ($listingData['currentPath'] ?? '');

        // Split the flash: success/info feed the polite #flash region; an error
        // feeds the assertive #alert region (design §3.6).
        $alertMessage = '';
        $flashOut = null;
        if (is_array($flash) && ($flash['message'] ?? '') !== '') {
            if (($flash['type'] ?? '') === 'error') {
                $alertMessage = (string) $flash['message'];
            } else {
                $flashOut = ['type' => (string) ($flash['type'] ?? 'info'), 'message' => (string) $flash['message']];
            }
        }

        $sortField = $request->sortField();
        $sortOrder = $request->sortOrder();

        $ctx = [
            'view'           => 'listing',
            'lang'           => 'en',
            'nonce'          => $this->nonce,
            'inlineCss'      => $this->css,
            'inlineJs'       => $this->js,
            'docTitle'       => $this->docTitle($currentPath),
            'headingTitle'   => $currentPath === '' ? (string) ($this->config->pageTitle ?? 'Index') : $currentPath,
            'currentDir'     => $currentPath,
            'authed'         => $authed,
            'config'         => $this->config,
            'csrfToken'      => $csrf->token(),
            'breadcrumb'     => $this->breadcrumbModel((array) ($listingData['breadcrumb'] ?? [])),
            'directories'    => $this->directoriesModel((array) ($listingData['directories'] ?? [])),
            'files'          => $this->filesModel((array) ($listingData['files'] ?? [])),
            'sort'           => $this->sortModel($sortField, $sortOrder),
            'sortFieldValue' => $sortField->value,
            'sortDirValue'   => $sortOrder->value,
            'filterValue'    => (string) ($request->filter() ?? ''),
            'flash'          => $flashOut,
            'alertMessage'   => $alertMessage,
            'loginError'     => '',
            'countSummary'   => $this->countSummary((array) ($listingData['directories'] ?? []), (array) ($listingData['files'] ?? [])),
            'version'        => $this->version(),
        ];

        return $this->renderTemplate($ctx);
    }

    /**
     * Render the password-required, not-authenticated login view.
     */
    public function renderLogin(EvdirRequest $request, EvdirCsrf $csrf, ?string $error = null): string
    {
        $ctx = [
            'view'          => 'login',
            'lang'          => 'en',
            'nonce'         => $this->nonce,
            'inlineCss'     => $this->css,
            'inlineJs'      => $this->js,
            'docTitle'      => 'Sign in — ' . (string) ($this->config->pageTitle ?? 'phpEvoDirLis'),
            'headingTitle'  => (string) ($this->config->pageTitle ?? 'phpEvoDirLis'),
            'currentDir'    => '',
            'authed'        => false,
            'config'        => $this->config,
            'csrfToken'     => $csrf->token(),
            'loginError'    => (string) ($error ?? ''),
            'version'       => $this->version(),
        ];

        return $this->renderTemplate($ctx);
    }

    /**
     * Call the template function, loading it from src/template/page.php in dev
     * if it is not already defined (the single-file build concatenates it, so
     * the require is skipped there). Eval-free; never includes request data.
     */
    private function renderTemplate(array $ctx): string
    {
        if (!function_exists('evdir_render_page')) {
            require __DIR__ . '/template/page.php';
        }

        return evdir_render_page($ctx);
    }

    private function docTitle(string $currentPath): string
    {
        $title = (string) ($this->config->pageTitle ?? 'phpEvoDirLis');
        $where = $currentPath === '' ? 'Index' : $currentPath;

        return $where . ' — ' . $title;
    }

    /**
     * @param  list<array{label:string,relPath:string}> $breadcrumb
     * @return list<array{label:string,url:string,isCurrent:bool}>
     */
    private function breadcrumbModel(array $breadcrumb): array
    {
        $out = [];
        $last = count($breadcrumb) - 1;
        foreach (array_values($breadcrumb) as $i => $crumb) {
            $rel = (string) ($crumb['relPath'] ?? '');
            $out[] = [
                'label'     => (string) ($crumb['label'] ?? ''),
                'url'       => $this->dirUrl($rel),
                'isCurrent' => $i === $last,
            ];
        }

        return $out;
    }

    /**
     * @param  list<array{name:string,relPath:string}> $directories
     * @return list<array{name:string,nameLower:string,relPath:string,url:string,canDelete:bool}>
     */
    private function directoriesModel(array $directories): array
    {
        $out = [];
        foreach ($directories as $dir) {
            $rel = (string) ($dir['relPath'] ?? '');
            $out[] = [
                'name'      => (string) ($dir['name'] ?? ''),
                'nameLower' => strtolower((string) ($dir['name'] ?? '')),
                'relPath'   => $rel,
                'url'       => $this->dirUrl($rel),
                'canDelete' => $this->config->enableDirectoryDeletion,
            ];
        }

        return $out;
    }

    /**
     * @param  list<array<string,mixed>> $files
     * @return list<array<string,mixed>>
     */
    private function filesModel(array $files): array
    {
        $out = [];
        foreach ($files as $file) {
            $name = (string) ($file['name'] ?? '');
            $rel = (string) ($file['relPath'] ?? '');
            $extension = $file['extension'] ?? null;
            $modified = (int) ($file['modified'] ?? 0);
            $category = EvdirIconRegistry::category(is_string($extension) ? $extension : null);

            $out[] = [
                'name'       => $name,
                'nameLower'  => strtolower($name),
                'relPath'    => $rel,
                'url'        => $this->fileUrl($rel),
                'sizeHuman'  => (string) ($file['size'] ?? ''),
                'iso'        => $modified > 0 ? date('c', $modified) : '',
                'human'      => $modified > 0 ? date('j M Y, H:i', $modified) : '—',
                'iconSlug'   => EvdirIconRegistry::iconSlug(is_string($extension) ? $extension : null),
                'typeLabel'  => EvdirIconRegistry::label($category),
                'canDelete'  => $this->config->enableFileDeletion,
                'openNewTab' => $this->config->openLinksInNewTab,
            ];
        }

        return $out;
    }

    /**
     * Build the per-column sort state: the aria-sort value, the accessible
     * button label (announcing current state + next action, design §3.2), and
     * the direction the button's GET form should request next. Exactly one
     * column is non-'none' per render.
     *
     * @return array<string, array{ariaSort:string,ariaLabel:string,nextDir:string}>
     */
    private function sortModel(SortField $field, SortOrder $order): array
    {
        $labels = [
            SortField::Name->value => 'Name',
            SortField::Size->value => 'Size',
            SortField::Modified->value => 'Modified',
        ];

        $out = [];
        foreach ($labels as $key => $label) {
            $isActive = $field->value === $key;
            if (!$isActive) {
                $out[$key] = [
                    'ariaSort'  => 'none',
                    'ariaLabel' => $label . ', not sorted. Activate to sort ascending.',
                    'nextDir'   => 'asc',
                ];
                continue;
            }

            if ($order === SortOrder::Asc) {
                $out[$key] = [
                    'ariaSort'  => 'ascending',
                    'ariaLabel' => $label . ', sorted ascending. Activate to sort descending.',
                    'nextDir'   => 'desc',
                ];
            } else {
                $out[$key] = [
                    'ariaSort'  => 'descending',
                    'ariaLabel' => $label . ', sorted descending. Activate to sort ascending.',
                    'nextDir'   => 'asc',
                ];
            }
        }

        return $out;
    }

    /**
     * Human count summary for the footer, e.g. "3 folders, 12 files".
     *
     * @param list<mixed> $directories
     * @param list<mixed> $files
     */
    private function countSummary(array $directories, array $files): string
    {
        $d = count($directories);
        $f = count($files);

        return sprintf(
            '%d %s, %d %s',
            $d,
            $d === 1 ? 'folder' : 'folders',
            $f,
            $f === 1 ? 'file' : 'files',
        );
    }

    private function version(): string
    {
        return 'phpEvoDirLis';
    }

    /**
     * A jail-relative directory link: `?dir=<percent-encoded path>` (or the
     * bare self-path for the root). Each path segment is rawurlencode'd; the
     * template still runs the assembled string through Html::attrUrl.
     */
    private function dirUrl(string $relPath): string
    {
        if ($relPath === '') {
            return './';
        }

        return '?dir=' . $this->encodePath($relPath);
    }

    /**
     * A jail-relative file link: the percent-encoded path, resolved by the
     * browser relative to the served root.
     */
    private function fileUrl(string $relPath): string
    {
        if ($relPath === '') {
            return '#';
        }

        return $this->encodePath($relPath);
    }

    /**
     * Percent-encode each `/`-separated segment of a jail-relative path,
     * preserving the separators.
     */
    private function encodePath(string $relPath): string
    {
        $segments = explode('/', $relPath);

        return implode('/', array_map('rawurlencode', $segments));
    }
}
