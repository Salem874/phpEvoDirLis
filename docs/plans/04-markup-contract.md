# phpEvoDirLis v6 — Markup Contract (Chunk 7b → Chunk 8)

This is the **binding contract** between the hand-written CSS design system
(`src/assets/css/*.css`) + the vanilla interaction layer (`src/assets/app.js`)
and the accessible template the next chunk builds (`src/template/page.php`,
rendered by `EvdirView`). The template MUST emit exactly the class names,
structural elements, `data-*` hooks and ARIA attributes documented here, or the
CSS reflow / the JS enhancements will silently fail to bind.

Design authority: `docs/plans/03-design.md` (§1 IA, §2 layout, §3 a11y, §5 JS).
Security authority: `docs/plans/02-security.md` §3.7 (escaping) / §3.8 (CSP).

---

## 0. Hard rules (non-negotiable)

1. **Nonce on every inline asset.** Every `<style>` and every `<script>` tag —
   the pre-paint theme snippet in `<head>`, the single `<style>` (assembled
   CSS), and the single `<script>` (app.js) — MUST carry
   `nonce="<?= Html::attr($nonce) ?>"`. CSP is `style-src 'nonce-…'` /
   `script-src 'nonce-…'` with **no `'unsafe-inline'`** (security §3.8).
2. **ZERO inline `style=""` attributes.** Anywhere. In the template and in the
   JS. Inline style attributes are NOT covered by a `style-src` nonce and would
   need `'unsafe-inline'`, which is forbidden. Dynamic visual state is done via
   classes / attributes (`hidden`, `aria-*`, `is-*`) or via CSS custom
   properties set by the nonce'd script (`element.style.setProperty('--ev-…')`).
3. **Every dynamic value goes through `Html::*`.** `Html::esc` for text nodes,
   `Html::attr` for attribute values, `Html::url` per URL path segment,
   `Html::attrUrl` for a full `href`/`src`. No raw `<?=` that is not immediately
   an `Html::` call. Never echo `$_SERVER['PHP_SELF']`.
4. **No server value is ever interpolated into `<script>`.** app.js reads every
   dynamic string it needs from a `data-*` attribute at runtime; those
   attributes are `Html::attr`-escaped server-side.
5. **Icons are decorative.** Every file badge is
   `<span class="ficon ficon-<slug>" aria-hidden="true"></span>` where `<slug>`
   comes from `EvdirIconRegistry::iconSlug()` (a whitelist), NEVER a raw
   extension. File type is conveyed non-visually by the **Type column**.

---

## 1. Custom-property namespace + CSS layers

- All design-system custom properties are `--ev-*` (e.g. `--ev-accent`,
  `--ev-text-muted`, `--ev-progress`, `--ev-fi-l`/`--ev-fi-d`). The template
  never needs to declare these — they live in the assembled `<style>`.
- The assembled stylesheet opens with, exactly:
  `@layer reset, tokens, base, components, utilities;`
  Partial rules live in: reset(01) · tokens(02) · base(03,04) ·
  components(05,06,07-icons,08,09) · utilities(10-print).

---

## 2. Pre-paint theme snippet (inline in `<head>`, nonce'd)

To prevent a flash-of-wrong-theme (design §2.3), the template MUST inline this
**exact** script as the FIRST thing in `<head>` (before the `<style>`), with a
nonce. It reads the persisted choice and stamps `data-theme` + `color-scheme`
on `<html>` before first paint. Baseline without JS = auto via `light-dark()`.

```html
<script nonce="<?= Html::attr($nonce) ?>">
(function(){try{var t=localStorage.getItem('evdir-theme');if(t==='light'||t==='dark'){document.documentElement.setAttribute('data-theme',t);document.documentElement.style.colorScheme=t;}}catch(e){}})();
</script>
```

- localStorage key: **`evdir-theme`**, values `"light"` | `"dark"`.
- app.js writes the same key from the theme toggle; the two agree by contract.

---

## 3. Page shell + landmarks

```html
<html lang="<?= … ?>" <?php /* NO data-theme here server-side; the snippet sets it */ ?>>
<head>
  … pre-paint snippet …
  <style nonce="…"> … assembled CSS … </style>
</head>
<body>
  <?php /* view-appropriate skip text: "Skip to file list" on the listing view;
           "Skip to main content" on the login view (there is no list there) — WCAG 2.4.6 */ ?>
  <a class="skip-link" href="#main">Skip to file list</a>

  <div class="page">
    <header class="masthead"> … §4 … </header>
    <nav class="crumb" aria-label="Breadcrumb"> … §5 … </nav>
    <main class="main container" id="main">
      <?php /* the toolbar is a plain grouping, NOT a search landmark; role="search"
              lives only on the filter FORM (§6), and only when the filter is shown */ ?>
      <div role="group" aria-label="File actions" class="toolbar"> … §6 … </div>
      <div class="flash" id="flash" role="status" aria-live="polite" aria-atomic="true"> … </div>
      <div class="alert" id="alert" role="alert"> … </div>
      … listing (§7) OR empty-state (§8) …
    </main>
    <footer class="footer"> … §9 … </footer>
  </div>

  … shared dialogs (§11, §12) …
  <script nonce="…"> … app.js … </script>
</body>
```

- `.page` is the CSS grid shell (rows: header / breadcrumb / main / footer).
- `.container` centres + width-caps + gutter-pads any band.
- Viewport meta MUST be `width=device-width, initial-scale=1` — **no**
  `maximum-scale` / `user-scalable=no` (design §3.1, WCAG 1.4.4).
- The `<meta viewport>` and the assembled `<style>` are the only `<head>` chrome
  besides the pre-paint snippet.

---

## 4. Header / masthead

```html
<header class="masthead">
  <div class="masthead__inner container">
    <h1 class="masthead__title"><?= Html::esc($currentPath) ?></h1>
    <div class="masthead__utility">
      <button type="button" class="btn btn--ghost" data-role="theme-toggle"
              aria-pressed="false" hidden>
        <span class="ficon" aria-hidden="true"></span>
        <span class="visually-hidden">Toggle dark theme</span>
        Theme
      </button>
      <?php /* logout only when authenticated — a POST form, never a GET link */ ?>
      <form method="post" action="" class="masthead__logout">
        <?= /* CSRF hidden field via Html:: */ '' ?>
        <button type="submit" name="logout" value="1" class="btn btn--ghost">Log out</button>
      </form>
    </div>
  </div>
</header>
```

- **`[data-role="theme-toggle"]`** — REQUIRED. Rendered with the **`hidden`**
  attribute (it is dead with JS off — the OS drives the theme via `light-dark()`,
  so exposing an inert control would be a WCAG 2.2 dead-control snag). app.js
  removes `hidden` on init, then toggles theme + flips `aria-pressed`. Keep it in
  the same position across login + listing views (Consistent Help/Identification,
  design §3.2.6/§3.2.4).

---

## 5. Breadcrumb

```html
<nav class="crumb" aria-label="Breadcrumb">
  <ol class="crumb__list" role="list">
    <li class="crumb__item"><a class="crumb__link" href="<?= Html::attrUrl($url) ?>">Home</a></li>
    <li class="crumb__item"><a class="crumb__link" href="…">sub</a></li>
    <li class="crumb__item"><span class="crumb__current" aria-current="page"><?= Html::esc($name) ?></span></li>
  </ol>
</nav>
```

- Last crumb is a non-linked `.crumb__current` with `aria-current="page"`.
- Separators are drawn by CSS (`.crumb__item + .crumb__item::before`); do NOT
  add separator text in the DOM.

---

## 6. Toolbar (filter / sort mirror / new-folder / upload)

```html
<!-- role="group" (a labelled grouping), NOT role="search": the toolbar also
     holds the new-folder POST form + sort, so it is not one search widget. -->
<div role="group" aria-label="File actions" class="toolbar">
  <!-- filter: GET form so server-side filtering works with JS off. role="search"
       is the ONE search landmark, and only rendered when the filter is enabled. -->
  <form method="get" action="" class="toolbar__search field" role="search" aria-label="Filter items">
    <label class="field__label" for="filter">Filter items</label>
    <input class="input" type="text" id="filter" name="filter"
           data-role="filter" value="<?= Html::attr($filterBy) ?>"
           inputmode="search" autocapitalize="off" autocomplete="off"
           placeholder="Filter by name…">
    <button type="button" class="btn btn--sm" data-role="clear-filter" hidden>Clear</button>
    <span class="visually-hidden" data-role="filter-status" id="filter-status"
          role="status" aria-live="polite"></span>
  </form>

  <div class="toolbar__group">
    <!-- narrow/card-mode sort mirror; same GET params as the header sort -->
    <form method="get" action="" class="field">
      <label class="field__label" for="sort">Sort by</label>
      <select class="select" id="sort" name="sort" data-role="sort"> … </select>
    </form>

    <!-- new folder: inline form is the no-JS baseline; JS swaps to the dialog -->
    <form method="post" action="" class="new-folder__inline" data-role="new-folder-inline">
      <?= /* CSRF */ '' ?>
      <label class="field__label" for="folder-inline">Folder name</label>
      <input class="input" type="text" id="folder-inline" name="directory"
             pattern="[A-Za-z0-9._-]+" required>
      <button type="submit" class="btn">Create folder</button>
    </form>
    <button type="button" class="btn" data-role="new-folder-open" hidden>New folder</button>

    <!-- upload button/label lives in the dropzone (§10); rendered only when
         uploads are enabled — absent from the DOM otherwise (design §1.4) -->
  </div>
</div>
```

Hooks:
- **`[data-role="filter"]`** — the live filter input (app.js). Its `form` still
  submits GET for the no-JS path; app.js `preventDefault`s the submit.
- **`[data-role="filter-status"]`** — `role="status" aria-live="polite"`; app.js
  writes "N of M items shown." / 'No items match "…".'
- **`[data-role="clear-filter"]`** — rendered with **`hidden`** (it is inert with
  JS off); app.js reveals it, then it clears + re-applies the filter.
- **`[data-role="new-folder-inline"]`** — visible by default; app.js hides it.
- **`[data-role="new-folder-open"]`** — `hidden` by default; app.js un-hides it
  and wires it to `dialog.showModal()`.

---

## 7. The listing table (ONE table; folders first, then files)

The wrapper `.listing[data-role="listing"]` is the **container-query container**
(`container-type: inline-size; container-name: listing`). Below ~640px of its
own width the table reflows to stacked cards — so **every `<td>` MUST carry a
`data-label`** or the card view loses its field labels.

The card reflow changes `display` on the table elements, which strips the
implicit table/row/cell roles in some engines (Safari + VoiceOver, WCAG 1.3.1).
So EXPLICIT ARIA roles are pinned on the structure: `role="table"` on the
`<table>`, `role="row"` on every `<tr>`, `role="columnheader"` on each
`<th scope="col">`, `role="rowheader"` on the name `<th scope="row">`, and
`role="cell"` on every `<td>`.

```html
<div class="listing" data-role="listing">
  <table class="listing__table" role="table">
    <caption class="visually-hidden">Contents of <?= Html::esc($path) ?></caption>
    <thead class="listing__head">
      <tr role="row">
        <th scope="col" role="columnheader" aria-sort="ascending">
          <button type="submit" class="listing__sort" name="sort" value="name"
                  aria-label="Name, sorted ascending. Activate to sort descending.">
            Name <span class="listing__sort-glyph" aria-hidden="true"></span>
          </button>
        </th>
        <th scope="col" role="columnheader" aria-sort="none"> <button class="listing__sort" …>Size …</button> </th>
        <th scope="col" role="columnheader" aria-sort="none"> <button class="listing__sort" …>Modified …</button> </th>
        <th scope="col" role="columnheader">Type</th>
        <th scope="col" role="columnheader"><span class="visually-hidden">Actions</span></th>
      </tr>
    </thead>
    <tbody class="listing__body">
      … directory rows, then file rows …
    </tbody>
  </table>
</div>
```

In the card view the whole `.listing__head` row is `display:none` (06-listing.css)
— the `data-label` pseudo-elements replace the column headers and the toolbar
Sort control remains, so the three sort `<button>`s must NOT linger invisibly in
the tab order (WCAG 2.4.7 / 2.4.11).

Header rules (design §3.2):
- Sortable `<th>` carry **`aria-sort`** = `ascending` | `descending` | `none`;
  **exactly one** is non-`none` per render. Set `aria-sort` AND the button's
  `aria-label` together, server-side, from `SortField`/`SortOrder`.
- The direction glyph is CSS-only + `aria-hidden` (state is in `aria-sort`).
- Sort is server-authoritative (GET); the buttons submit a wrapping GET form.

### 7a. Directory row

```html
<tr class="listing__row" role="row" data-role="row" data-name="<?= Html::attr(strtolower($dir['name'])) ?>">
  <th scope="row" role="rowheader" class="listing__cell listing__cell--name">
    <span class="listing__name">
      <span class="ficon ficon-folder" aria-hidden="true"></span>
      <a class="listing__name-link" data-role="row-name" href="<?= Html::attrUrl($dir['url']) ?>"><?= Html::esc($dir['name']) ?></a>
    </span>
  </th>
  <td class="listing__cell listing__cell--size" role="cell" data-label="Size">—</td>
  <td class="listing__cell listing__cell--modified" role="cell" data-label="Modified">
    <time datetime="<?= Html::attr($iso) ?>"><?= Html::esc($human) ?></time>
  </td>
  <td class="listing__cell listing__cell--type" role="cell" data-label="Type">Folder</td>
  <td class="listing__cell listing__cell--actions" role="cell" data-label="Actions">
    <!-- per-row delete: POST form (§11) -->
  </td>
</tr>
```

### 7b. File row

```html
<tr class="listing__row" role="row" data-role="row" data-name="<?= Html::attr(strtolower($file['name'])) ?>">
  <th scope="row" role="rowheader" class="listing__cell listing__cell--name">
    <span class="listing__name">
      <span class="ficon ficon-<?= Html::attr($file['iconSlug']) ?>" aria-hidden="true"></span>
      <a class="listing__name-link" data-role="row-name" href="<?= Html::attrUrl($file['url']) ?>"><?= Html::esc($file['name']) ?></a>
    </span>
  </th>
  <td class="listing__cell listing__cell--size" role="cell" data-label="Size"><?= Html::esc($file['sizeHuman']) ?></td>
  <td class="listing__cell listing__cell--modified" role="cell" data-label="Modified"><time datetime="…"><?= Html::esc($human) ?></time></td>
  <td class="listing__cell listing__cell--type" role="cell" data-label="Type"><?= Html::esc($file['typeLabel']) ?></td>
  <td class="listing__cell listing__cell--actions" role="cell" data-label="Actions"> … delete form (§11) … </td>
</tr>
```

Row rules:
- **`[data-role="row"]`** on every `<tr>` — the filter iterates these.
- **`data-name`** = the lowercased file/dir name (`Html::attr`-escaped) — the
  filter matches against it. If omitted, app.js falls back to the text of
  `[data-role="row-name"]`; provide `data-name` for correctness with markup.
- **`[data-role="row-name"]`** on the name `<a>` (filter fallback source).
- **`.ficon.ficon-<slug>`** decorative span, `aria-hidden="true"`, slug from the
  registry whitelist. `--slug` values include `folder` (directories) and
  `generic` (unmatched).
- **Type column** carries `EvdirIconRegistry::label($category)` (e.g. "PDF
  document", "Folder") — this is the non-visual conveyance of the icon.
- Every `<td>` MUST have a `data-label` (Name is the `<th scope="row">` and
  spans the card; it does not need one).

---

## 8. Empty / flash / alert states

```html
<!-- empty directory -->
<div class="empty-state">
  <span class="ficon ficon-folder empty-state__glyph" aria-hidden="true"></span>
  <p class="empty-state__title">This folder is empty.</p>
  … optional Upload CTA (only when uploads enabled & authed) …
</div>

<!-- filter no-match is announced through #filter-status (§6); optionally render
     a row/region "No items match." -->

<!-- flash (post-PRG success/info) + alert (errors) -->
<div class="flash flash--success" id="flash" role="status" aria-live="polite" aria-atomic="true"><?= Html::esc($msg) ?></div>
<div class="alert" id="alert" role="alert"><?= Html::esc($err) ?></div>
```

- `.flash` variants: `.flash--success` · `.flash--info` · `.flash--error`.
- `.flash:empty` / `.alert:empty` render no chrome (safe to always emit the
  container so the live region exists for async announcements).

---

## 9. Footer

```html
<footer class="footer">
  <div class="footer__inner container">
    <span><?= Html::esc($countSummary) ?></span>   <!-- "12 folders, 40 files" -->
    <span class="badge"><?= Html::esc($version) ?></span>
  </div>
</footer>
```

---

## 10. Upload form + dropzone + `<progress>`

Rendered only when uploads are enabled (absent from the DOM otherwise, design
§1.4). The `<label>`-as-dropzone is fully keyboard operable with JS off; DnD and
the progress bar are enhancements.

```html
<form class="upload" method="post" action="" enctype="multipart/form-data"
      data-role="upload-form">
  <?= /* CSRF hidden field */ '' ?>
  <label class="dropzone" data-role="dropzone" for="file-input">
    <span class="ficon" aria-hidden="true"></span>
    <span>Drag files here, or <strong>choose files</strong></span>
    <input class="dropzone__input" id="file-input" data-role="file-input"
           type="file" name="files[]" multiple>
    <span class="dropzone__preview" data-role="file-preview"></span>
  </label>

  <div class="upload__progress-wrap" data-role="progress-wrap" hidden>
    <progress class="upload__progress" data-role="progress" value="0" max="100"
              aria-label="Upload progress">0%</progress>
    <span class="visually-hidden" data-role="progress-status" role="status" aria-live="polite"></span>
  </div>

  <button type="submit" class="btn btn--primary">Upload</button>
</form>
```

Hooks + behaviour:
- **`[data-role="upload-form"]`** — when `fetch`+`FormData` exist, app.js submits
  via `fetch(action, {method:'POST', body:FormData, redirect:'manual'})` and then
  does a REAL browser navigation to the outcome. `redirect:'manual'` means fetch
  does NOT follow the PRG 303, so the one-shot session flash survives; the
  followed GET of the navigation consumes it and renders the TRUE server outcome
  (success OR error). app.js announces only a neutral in-progress status — it
  MUST NOT hardcode an "Upload complete." success (WCAG 3.3.1 / 4.1.3). Fallback
  (no `fetch`/`FormData`) is a plain multipart POST (PRG), unchanged.
- **`[data-role="dropzone"]`** — drag target; app.js toggles the `.is-dragover`
  **class** (never an inline style) on dragover, respecting reduced-motion.
- **`[data-role="file-input"]`** — native `<input type="file" multiple>`; the
  jQuery clone hack is gone. app.js assigns dropped files here.
- **`[data-role="file-preview"]`** — app.js writes "N files selected (size)".
- **`[data-role="progress-wrap"]`** — `hidden` until an upload starts; app.js
  un-hides it while the `fetch` is in flight. (`fetch` cannot stream upload-byte
  progress, so there is no fabricated percentage; the `--ev-progress` custom
  property / `.upload__bar-fill` fallback bar remains available for a future
  progress source but is no longer driven.)
- **`[data-role="progress"]`** — native `<progress>`; app.js drops its `value`
  attribute for the duration so it renders in its INDETERMINATE (busy) state —
  an honest "working" indicator. Themed via `accent-color`.
- **`[data-role="progress-status"]`** — visually-hidden `role="status"` live
  region for coarse milestone announcements.

---

## 11. Delete-confirm `<dialog>` (shared, one per page)

Each per-row Delete is a **`<form method="post">`** (works with JS off →
server-rendered confirm page). app.js intercepts the submit and opens the shared
native `<dialog>` instead. NO `onclick="confirm()"`.

```html
<!-- per-row (in the Actions cell). The button keeps the visible "Delete" text
     (2.5.3 Label in Name) AND appends the file name in a visually-hidden span so
     the otherwise-identical buttons get a UNIQUE accessible name ("Delete
     report.pdf"). The name MUST go through Html::esc. -->
<form method="post" action="" data-confirm="<?= Html::attr($file['name']) ?>">
  <?= /* CSRF hidden field */ '' ?>
  <input type="hidden" name="deleteFile" value="<?= Html::attr($file['relativePath']) ?>">
  <button type="submit" class="btn btn--danger btn--sm">Delete<span class="visually-hidden"> <?= Html::esc($file['name']) ?></span></button>
</form>

<!-- shared dialog, once near the end of <body> -->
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
```

Hooks + behaviour (design §3.3):
- **`form[data-confirm]`** — the trigger; `data-confirm` = the item name (shown
  in the dialog). app.js `preventDefault`s the submit and opens the dialog.
- **`[data-role="confirm-dialog"]`** — the shared `<dialog>`.
- **`[data-role="confirm-name"]`** — app.js sets its `textContent` to the target.
- **`[data-role="confirm-cancel"]`** — closes; focus returns to the trigger.
- **`[data-role="confirm-accept"]`** — closes then `form.submit()`s the real POST
  (native submit bypasses the interceptor). On open, focus lands on **Cancel**
  (safer default). Escape + backdrop click both cancel and restore focus.
- Fallback: no `HTMLDialogElement` → the form posts to the server confirm page.

---

## 12. New-folder `<dialog>` (enhancement over the inline form)

The inline `[data-role="new-folder-inline"]` form (§6) is the baseline. When JS
+ `<dialog>` are present, app.js hides it, reveals
`[data-role="new-folder-open"]`, and opens this dialog:

```html
<dialog class="dialog" id="new-folder-dialog" data-role="new-folder-dialog">
  <h2 class="dialog__title">New folder</h2>
  <form method="post" action="">
    <?= /* CSRF hidden field */ '' ?>
    <div class="dialog__field">
      <label class="field__label" for="folder-name">Folder name</label>
      <input class="input" type="text" id="folder-name" name="directory"
             data-role="new-folder-input" pattern="[A-Za-z0-9._-]+" required
             autocapitalize="off">
    </div>
    <div class="dialog__actions">
      <button type="button" class="btn" data-role="new-folder-cancel">Cancel</button>
      <button type="submit" class="btn btn--primary">Create folder</button>
    </div>
  </form>
</dialog>
```

Hooks:
- **`[data-role="new-folder-dialog"]`**, **`[data-role="new-folder-input"]`**
  (focused on open), **`[data-role="new-folder-cancel"]`** (closes). Backdrop
  click cancels.

---

## 13. `data-*` / ARIA hook index (quick reference)

| Hook | Where | Consumed by |
|---|---|---|
| `data-theme` (on `<html>`) | set by the pre-paint snippet + app.js | CSS tokens + 07-icons.css theme swap |
| `[data-role="theme-toggle"]` (`hidden`) | header button | app.js un-hides + toggles theme |
| `[data-role="filter"]` | toolbar input | app.js live filter |
| `[data-role="filter-status"]` + `aria-live="polite"` | toolbar span | app.js filter announcements |
| `[data-role="clear-filter"]` (`hidden`) | toolbar button | app.js un-hides + clears filter |
| `[data-role="sort"]` | toolbar select (card mode) | server GET |
| `aria-sort` | sortable `<th>` | CSS glyph + AT |
| `[data-role="listing"]` | table wrapper | app.js + CSS container query |
| `[data-role="row"]` + `data-name` | each `<tr>` | app.js filter |
| `[data-role="row-name"]` | name `<a>` | app.js filter fallback |
| `data-label` | every `<td>` | CSS card reflow |
| `role=table/row/columnheader/rowheader/cell` | listing table structure | AT (survive the card `display` change, 1.3.1) |
| `.ficon .ficon-<slug>` + `aria-hidden` | icon span | CSS icon badge |
| `[data-role="dropzone"]` | upload `<label>` | app.js drag & drop |
| `[data-role="file-input"]` | file input | app.js |
| `[data-role="file-preview"]` | span | app.js file-count preview |
| `[data-role="upload-form"]` | upload form | app.js `fetch` (redirect:manual) + real nav |
| `[data-role="progress-wrap"]` (`hidden`) | progress container | app.js un-hides while fetch in flight |
| `[data-role="progress"]` | `<progress>` | app.js -> indeterminate (busy) |
| `[data-role="progress-status"]` + `aria-live="polite"` | span | app.js announcements |
| `form[data-confirm]` | per-row delete form | app.js delete dialog |
| `[data-role="confirm-dialog"]` / `-name` / `-cancel` / `-accept` | shared `<dialog>` | app.js |
| `[data-role="new-folder-inline"]` / `-open` / `-dialog` / `-input` / `-cancel` | new-folder | app.js |
| `#flash` `role="status" aria-live="polite"`, `#alert` `role="alert"` | live regions | server + AT |
```
