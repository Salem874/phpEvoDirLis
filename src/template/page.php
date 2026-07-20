<?php

declare(strict_types=1);

/**
 * page.php — the single accessible page template (WCAG 2.2 AA), rendered by
 * EvdirView. Follows docs/plans/04-markup-contract.md EXACTLY (class names,
 * data-* hooks, ARIA) so the Chunk-7b CSS and app.js bind, and
 * docs/plans/02-security.md §3.7 (every dynamic value through Html::*) / §3.8
 * (nonce'd inline <style>/<script>, ZERO inline style="" attributes).
 *
 * ── Why the template is a FUNCTION, not a bare include ────────────────────────
 * The single-file build (build/preview.php) concatenates every src/ file into
 * one shared `<?php` block. A bare template would emit its literal HTML at
 * include time (top-level inline HTML). Wrapped in a function, the inline HTML
 * between `?>` and `<?php` becomes statements INSIDE the function body and is
 * only emitted when evdir_render_page() is called — so the same file works
 * verbatim in dev (EvdirView require()s it) and in the concatenated build (it
 * is already defined). Eval-free, no temp files, and it never includes request
 * data. See build.php step 5 and the Chunk-8 report.
 *
 * ── Output-escaping invariant (audited by build.php) ─────────────────────────
 * EVERY `<?=` echo in this file begins with `Html::` — every dynamic value is
 * routed through the escaping funnel. The only exceptions are `$inlineCss` and
 * `$inlineJs`: build-trusted asset strings (NOT request data) emitted raw into
 * the nonce'd <style>/<script>. Conditional attributes/text use `<?php if ?>`
 * blocks emitting literal HTML, never a raw `<?= $var ?>`. build.php's template
 * audit fails the build if any `<?=` is not `Html::…` (or those two tokens),
 * or if a `style="`/`onclick`/`echo` appears.
 */
function evdir_render_page(array $ctx): string
{
    // --- Whitelisted locals (explicit; no extract() magic, no $this) ---------
    $view          = (string) $ctx['view'];              // 'listing' | 'login'
    $lang          = (string) $ctx['lang'];
    $nonce         = (string) $ctx['nonce'];
    $inlineCss     = (string) $ctx['inlineCss'];         // build-trusted, raw
    $inlineJs      = (string) $ctx['inlineJs'];          // build-trusted, raw
    $docTitle      = (string) $ctx['docTitle'];
    $headingTitle  = (string) $ctx['headingTitle'];
    $currentDir    = (string) $ctx['currentDir'];
    $authed        = (bool) $ctx['authed'];
    /** @var EvdirConfig $config */
    $config        = $ctx['config'];
    $csrfToken     = (string) $ctx['csrfToken'];
    $breadcrumb    = (array) ($ctx['breadcrumb'] ?? []);
    $directories   = (array) ($ctx['directories'] ?? []);
    $files         = (array) ($ctx['files'] ?? []);
    $sort          = (array) ($ctx['sort'] ?? []);
    $sortFieldVal  = (string) ($ctx['sortFieldValue'] ?? 'name');
    $sortDirVal    = (string) ($ctx['sortDirValue'] ?? 'asc');
    $filterValue   = (string) ($ctx['filterValue'] ?? '');
    $flash         = $ctx['flash'] ?? null;              // ['type','message']|null
    $alertMessage  = (string) ($ctx['alertMessage'] ?? '');
    $loginError    = (string) ($ctx['loginError'] ?? '');
    $countSummary  = (string) ($ctx['countSummary'] ?? '');
    $version       = (string) ($ctx['version'] ?? '');

    $flashType     = is_array($flash) ? (string) ($flash['type'] ?? 'info') : '';
    $flashMessage  = is_array($flash) ? (string) ($flash['message'] ?? '') : '';
    $sortLabels    = ['name' => 'Name', 'size' => 'Size', 'modified' => 'Modified'];
    $isListing     = $view !== 'login';
    $showConfirm   = $isListing && ($config->enableFileDeletion || $config->enableDirectoryDeletion);

    ob_start();
    ?>
<!doctype html>
<html lang="<?= Html::attr($lang) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= Html::esc($docTitle) ?></title>
<script nonce="<?= Html::attr($nonce) ?>">
(function(){try{var t=localStorage.getItem('evdir-theme');if(t==='light'||t==='dark'){document.documentElement.setAttribute('data-theme',t);document.documentElement.style.colorScheme=t;}}catch(e){}})();
</script>
<style nonce="<?= Html::attr($nonce) ?>"><?= $inlineCss ?></style>
</head>
<body>
<?php if ($isListing): ?>
<a class="skip-link" href="#main">Skip to file list</a>
<?php else: ?>
<a class="skip-link" href="#main">Skip to main content</a>
<?php endif; ?>

<div class="page">
  <header class="masthead">
    <div class="masthead__inner container">
      <h1 class="masthead__title"><?= Html::esc($headingTitle) ?></h1>
      <div class="masthead__utility">
        <button type="button" class="btn btn--ghost" data-role="theme-toggle" aria-pressed="false" hidden>
          <span class="ficon" aria-hidden="true"></span>
          <span class="visually-hidden">Toggle dark theme</span>
          Theme
        </button>
<?php if ($authed): ?>
        <form method="post" action="" class="masthead__logout">
          <input type="hidden" name="csrf" value="<?= Html::attr($csrfToken) ?>">
          <button type="submit" name="logout" value="1" class="btn btn--ghost">Log out</button>
        </form>
<?php endif; ?>
      </div>
    </div>
  </header>

<?php if (!$isListing): ?>
  <main class="main container" id="main">
    <h2>Sign in</h2>
<?php if ($loginError !== ''): ?>
    <div class="alert" id="alert" role="alert" tabindex="-1"><?= Html::esc($loginError) ?></div>
<?php endif; ?>
    <form method="post" action="" class="field">
      <input type="hidden" name="csrf" value="<?= Html::attr($csrfToken) ?>">
      <label class="field__label" for="password">Password</label>
<?php if ($loginError !== ''): ?>
      <input class="input" type="password" id="password" name="password" required autocomplete="current-password" aria-invalid="true" aria-describedby="alert">
<?php else: ?>
      <input class="input" type="password" id="password" name="password" required autocomplete="current-password">
<?php endif; ?>
      <button type="submit" class="btn btn--primary">Sign in</button>
    </form>
  </main>
<?php else: ?>
  <nav class="crumb" aria-label="Breadcrumb">
    <ol class="crumb__list" role="list">
<?php foreach ($breadcrumb as $crumb): ?>
<?php if (!empty($crumb['isCurrent'])): ?>
      <li class="crumb__item"><span class="crumb__current" aria-current="page"><?= Html::esc($crumb['label']) ?></span></li>
<?php else: ?>
      <li class="crumb__item"><a class="crumb__link" href="<?= Html::attrUrl($crumb['url']) ?>"><?= Html::esc($crumb['label']) ?></a></li>
<?php endif; ?>
<?php endforeach; ?>
    </ol>
  </nav>

  <main class="main container" id="main">
    <div role="group" aria-label="File actions" class="toolbar">
<?php if ($config->enableFilterForm): ?>
      <form method="get" action="" class="toolbar__search field" role="search" aria-label="Filter items">
        <input type="hidden" name="dir" value="<?= Html::attr($currentDir) ?>">
        <input type="hidden" name="order" value="<?= Html::attr($sortFieldVal) ?>">
        <input type="hidden" name="sort" value="<?= Html::attr($sortDirVal) ?>">
        <label class="field__label" for="filter">Filter items</label>
        <input class="input" type="text" id="filter" name="filter" data-role="filter"
               value="<?= Html::attr($filterValue) ?>" inputmode="search"
               autocapitalize="off" autocomplete="off" placeholder="Filter by name…">
        <button type="button" class="btn btn--sm" data-role="clear-filter" hidden>Clear</button>
        <span class="visually-hidden" data-role="filter-status" id="filter-status" role="status" aria-live="polite"></span>
      </form>
<?php endif; ?>

      <div class="toolbar__group">
        <form method="get" action="" class="field">
          <input type="hidden" name="dir" value="<?= Html::attr($currentDir) ?>">
          <input type="hidden" name="sort" value="<?= Html::attr($sortDirVal) ?>">
          <input type="hidden" name="filter" value="<?= Html::attr($filterValue) ?>">
          <label class="field__label" for="sort">Sort by</label>
          <select class="select" id="sort" name="order" data-role="sort">
<?php foreach ($sortLabels as $sfKey => $sfLabel): ?>
<?php if ($sfKey === $sortFieldVal): ?>
            <option value="<?= Html::attr($sfKey) ?>" selected><?= Html::esc($sfLabel) ?></option>
<?php else: ?>
            <option value="<?= Html::attr($sfKey) ?>"><?= Html::esc($sfLabel) ?></option>
<?php endif; ?>
<?php endforeach; ?>
          </select>
          <button type="submit" class="btn btn--sm">Sort</button>
        </form>

<?php if ($config->enableDirectoryCreation): ?>
        <form method="post" action="" class="new-folder__inline" data-role="new-folder-inline">
          <input type="hidden" name="csrf" value="<?= Html::attr($csrfToken) ?>">
          <label class="field__label" for="folder-inline">Folder name</label>
          <input class="input" type="text" id="folder-inline" name="directory" pattern="[A-Za-z0-9._-]+" required autocapitalize="off">
          <button type="submit" class="btn">Create folder</button>
        </form>
        <button type="button" class="btn" data-role="new-folder-open" hidden>New folder</button>
<?php endif; ?>
      </div>
    </div>

<?php if ($flashMessage !== ''): ?>
    <div class="flash flash--<?= Html::attr($flashType) ?>" id="flash" role="status" aria-live="polite" aria-atomic="true"><?= Html::esc($flashMessage) ?></div>
<?php else: ?>
    <div class="flash" id="flash" role="status" aria-live="polite" aria-atomic="true"></div>
<?php endif; ?>
<?php if ($alertMessage !== ''): ?>
    <div class="alert" id="alert" role="alert"><?= Html::esc($alertMessage) ?></div>
<?php else: ?>
    <div class="alert" id="alert" role="alert"></div>
<?php endif; ?>

<?php if ($directories === [] && $files === []): ?>
    <div class="empty-state">
      <span class="ficon ficon-folder empty-state__glyph" aria-hidden="true"></span>
      <p class="empty-state__title">This folder is empty.</p>
    </div>
<?php else: ?>
    <div class="listing" data-role="listing">
      <table class="listing__table" role="table">
        <caption class="visually-hidden">Contents of <?= Html::esc($currentDir === '' ? 'the index' : $currentDir) ?></caption>
        <thead class="listing__head">
          <tr role="row">
<?php foreach ($sortLabels as $sfKey => $sfLabel): $sc = $sort[$sfKey] ?? ['ariaSort' => 'none', 'ariaLabel' => $sfLabel, 'nextDir' => 'asc']; ?>
            <th scope="col" role="columnheader" aria-sort="<?= Html::attr($sc['ariaSort']) ?>">
              <form method="get" action="" class="listing__sortform">
                <input type="hidden" name="dir" value="<?= Html::attr($currentDir) ?>">
                <input type="hidden" name="sort" value="<?= Html::attr($sc['nextDir']) ?>">
                <input type="hidden" name="filter" value="<?= Html::attr($filterValue) ?>">
                <button type="submit" class="listing__sort" name="order" value="<?= Html::attr($sfKey) ?>" aria-label="<?= Html::attr($sc['ariaLabel']) ?>">
                  <?= Html::esc($sfLabel) ?> <span class="listing__sort-glyph" aria-hidden="true"></span>
                </button>
              </form>
            </th>
<?php endforeach; ?>
            <th scope="col" role="columnheader">Type</th>
            <th scope="col" role="columnheader"><span class="visually-hidden">Actions</span></th>
          </tr>
        </thead>
        <tbody class="listing__body">
<?php foreach ($directories as $dir): ?>
          <tr class="listing__row" role="row" data-role="row" data-name="<?= Html::attr($dir['nameLower']) ?>">
            <th scope="row" role="rowheader" class="listing__cell listing__cell--name">
              <span class="listing__name">
                <span class="ficon ficon-folder" aria-hidden="true"></span>
                <a class="listing__name-link" data-role="row-name" href="<?= Html::attrUrl($dir['url']) ?>"><?= Html::esc($dir['name']) ?></a>
              </span>
            </th>
            <td class="listing__cell listing__cell--size" role="cell" data-label="Size">—</td>
            <td class="listing__cell listing__cell--modified" role="cell" data-label="Modified">—</td>
            <td class="listing__cell listing__cell--type" role="cell" data-label="Type">Folder</td>
            <td class="listing__cell listing__cell--actions" role="cell" data-label="Actions">
<?php if (!empty($dir['canDelete'])): ?>
              <form method="post" action="" data-confirm="<?= Html::attr($dir['name']) ?>">
                <input type="hidden" name="csrf" value="<?= Html::attr($csrfToken) ?>">
                <input type="hidden" name="deleteDir" value="<?= Html::attr($dir['relPath']) ?>">
                <button type="submit" class="btn btn--danger btn--sm">Delete<span class="visually-hidden"> <?= Html::esc($dir['name']) ?></span></button>
              </form>
<?php endif; ?>
            </td>
          </tr>
<?php endforeach; ?>
<?php foreach ($files as $file): ?>
          <tr class="listing__row" role="row" data-role="row" data-name="<?= Html::attr($file['nameLower']) ?>">
            <th scope="row" role="rowheader" class="listing__cell listing__cell--name">
              <span class="listing__name">
                <span class="ficon ficon-<?= Html::attr($file['iconSlug']) ?>" aria-hidden="true"></span>
<?php if (!empty($file['openNewTab'])): ?>
                <a class="listing__name-link" data-role="row-name" href="<?= Html::attrUrl($file['url']) ?>" target="_blank" rel="noopener noreferrer"><?= Html::esc($file['name']) ?></a>
<?php else: ?>
                <a class="listing__name-link" data-role="row-name" href="<?= Html::attrUrl($file['url']) ?>"><?= Html::esc($file['name']) ?></a>
<?php endif; ?>
              </span>
            </th>
            <td class="listing__cell listing__cell--size" role="cell" data-label="Size"><?= Html::esc($file['sizeHuman']) ?></td>
            <td class="listing__cell listing__cell--modified" role="cell" data-label="Modified"><time datetime="<?= Html::attr($file['iso']) ?>"><?= Html::esc($file['human']) ?></time></td>
            <td class="listing__cell listing__cell--type" role="cell" data-label="Type"><?= Html::esc($file['typeLabel']) ?></td>
            <td class="listing__cell listing__cell--actions" role="cell" data-label="Actions">
<?php if (!empty($file['canDelete'])): ?>
              <form method="post" action="" data-confirm="<?= Html::attr($file['name']) ?>">
                <input type="hidden" name="csrf" value="<?= Html::attr($csrfToken) ?>">
                <input type="hidden" name="deleteFile" value="<?= Html::attr($file['relPath']) ?>">
                <button type="submit" class="btn btn--danger btn--sm">Delete<span class="visually-hidden"> <?= Html::esc($file['name']) ?></span></button>
              </form>
<?php endif; ?>
            </td>
          </tr>
<?php endforeach; ?>
        </tbody>
      </table>
    </div>
<?php endif; ?>

<?php if ($config->enableUploads): ?>
    <form class="upload" method="post" action="" enctype="multipart/form-data" data-role="upload-form">
      <input type="hidden" name="csrf" value="<?= Html::attr($csrfToken) ?>">
      <label class="dropzone" data-role="dropzone" for="file-input">
        <span class="ficon" aria-hidden="true"></span>
        <span>Drag files here, or <strong>choose files</strong></span>
<?php if ($config->enableMultiFileUploads): ?>
        <input class="dropzone__input" id="file-input" data-role="file-input" type="file" name="upload[]" multiple>
<?php else: ?>
        <input class="dropzone__input" id="file-input" data-role="file-input" type="file" name="upload[]">
<?php endif; ?>
        <span class="dropzone__preview" data-role="file-preview"></span>
      </label>
      <div class="upload__progress-wrap" data-role="progress-wrap" hidden>
        <progress class="upload__progress" data-role="progress" value="0" max="100" aria-label="Upload progress">0%</progress>
        <span class="visually-hidden" data-role="progress-status" role="status" aria-live="polite"></span>
      </div>
      <button type="submit" class="btn btn--primary">Upload</button>
    </form>
<?php endif; ?>
  </main>
<?php endif; ?>

  <footer class="footer">
    <div class="footer__inner container">
<?php if ($isListing): ?>
      <span><?= Html::esc($countSummary) ?></span>
<?php endif; ?>
      <span class="badge"><?= Html::esc($version) ?></span>
    </div>
  </footer>
</div>

<?php if ($showConfirm): ?>
<dialog class="dialog" id="confirm-dialog" data-role="confirm-dialog">
  <h2 class="dialog__title">Delete item?</h2>
  <p class="dialog__body">
    Delete <span class="dialog__target" data-role="confirm-name"></span>?
    This cannot be undone.
  </p>
  <div class="dialog__actions">
    <button type="button" class="btn" data-role="confirm-cancel">Cancel</button>
    <button type="button" class="btn btn--danger" data-role="confirm-accept">Delete</button>
  </div>
</dialog>
<?php endif; ?>

<?php if ($isListing && $config->enableDirectoryCreation): ?>
<dialog class="dialog" id="new-folder-dialog" data-role="new-folder-dialog">
  <h2 class="dialog__title">New folder</h2>
  <form method="post" action="">
    <input type="hidden" name="csrf" value="<?= Html::attr($csrfToken) ?>">
    <div class="dialog__field">
      <label class="field__label" for="folder-name">Folder name</label>
      <input class="input" type="text" id="folder-name" name="directory" data-role="new-folder-input" pattern="[A-Za-z0-9._-]+" required autocapitalize="off">
    </div>
    <div class="dialog__actions">
      <button type="button" class="btn" data-role="new-folder-cancel">Cancel</button>
      <button type="submit" class="btn btn--primary">Create folder</button>
    </div>
  </form>
</dialog>
<?php endif; ?>

<script nonce="<?= Html::attr($nonce) ?>"><?= $inlineJs ?></script>
</body>
</html>
<?php
    return (string) ob_get_clean();
}
