# phpEvoDirLis v6 — UI, Responsiveness, Accessibility & Icon System Specification

Design-systems + accessibility lead deliverable. Consistent with the architecture plan (module layout, `EvdirView`/`Html`, `EvdirIconRegistry`, build-inlined `assets/app.css` + `assets/app.js`) and the security spec (nonce-based CSP `style-src 'nonce-…'` / `script-src 'nonce-…'`, `img-src 'self' data:`, no external hosts, `Html::esc/attr/url` funnel, POST+CSRF mutations, PRG flash). All numbers are prescriptive: real tokens, computed contrast ratios, real extension lists.

---

## 1. INFORMATION ARCHITECTURE

### 1.1 Page order (single listing view, top to bottom)

1. **Skip link** (visually hidden until focus) → `#main`.
2. **Header / masthead** (`<header>` landmark): app/page title (`<h1>`), and a top-right utility cluster: theme toggle, and (when authenticated) a "Log out" control. Auth state indicator lives here.
3. **Breadcrumb** (`<nav aria-label="Breadcrumb">` → ordered list): `Home / sub / dir`, last crumb is `aria-current="page"` and non-linked.
4. **Toolbar** (`<div role="toolbar" aria-label="Directory actionsard" aria-controls="listing">` — actually use a `<div class="toolbar">` grouping named regions rather than a single ARIA toolbar widget; see §3.4). Left-to-right, wraps on narrow: **Filter** (text input, live client filter) · **Sort** (the listing headers are the canonical sort control; toolbar carries a compact sort `<select>` mirror for narrow/card mode) · **New folder** (button → discloses a form/dialog) · **Upload** (button → discloses upload panel / is the drop target).
5. **Flash region** (`<div id="flash" role="status" aria-live="polite">`): success/info messages from the PRG redirect land here. Errors use `role="alert"` (assertive) — see §3.6.
6. **Main listing** (`<main id="main">` → the file/dir table, §1.3).
7. **Empty states** rendered inside the listing region (§1.4).
8. **Footer**: item count summary ("12 folders, 40 files"), version string, and the residual-risk-relevant note only if configured. `<footer>` landmark.

The **login view** is a *separate, minimal render path* (§1.5) shown instead of items 3–8 when `passwordProtect` and not authenticated.

### 1.2 Reconciliation: one unified listing, not two tables — DECISION

**Collapse the current "directories table + files table" into ONE table**, with **directories always grouped first**, then files, each group ordered by the active sort.

Justification:
- Every mainstream file manager (Finder, Windows Explorer, GNOME Files, Google Drive, Dropbox, the GitHub repo browser) presents **one list with folders floated to the top**. Users have a single, learned mental model; two tables is a legacy artifact of the original code, not a UX choice.
- Two tables mean **two sort states, two sets of column headers, two tab sequences, and two `aria-sort` scopes** — double the a11y surface and a confusing keyboard journey ("why did Tab jump to a second header row?").
- A single `<table>` gives one coherent `aria-rowcount`, one caption, one sort announcement, and one reflow rule for narrow screens.
- Folders-first is implemented as a **stable partition before the sort comparator runs** (partition by is-dir desc, then sort each partition by the chosen `SortField`/`SortOrder`). This keeps "navigate into things" visually clustered while honoring the sort within each partition. Do **not** let sort interleave files and folders — that regresses scannability.

Row model (columns), left → right:
1. **Icon + Name** (row header cell, `<th scope="row">`): icon (decorative), then the name as a link. Folders link to `?dir=…`; files link to the file URL (download/open). This is the primary column and the only one that must never be hidden.
2. **Size**: right-aligned, human formatted; folders show "—" (or item count if cheap; default "—" to avoid a recursive stat).
3. **Modified**: date-time, `<time datetime="ISO8601">` with a human label.
4. **Type**: short type label (e.g. "PNG image", "Folder", "PDF document") — this is the **non-visual conveyance of the icon's meaning** (§3.8).
5. **Actions**: per-row Delete (POST form button; §5). Preview link for image types opens the thumbnail.

### 1.3 The listing table (semantics summarized; full a11y in §3)

- `<table>` with `<caption class="visually-hidden">` = "Contents of <breadcrumb path>".
- `<thead>` one `<tr>` of `<th scope="col">`; sortable columns (Name, Size, Modified) are `<button>`-in-`<th>` with `aria-sort`.
- `<tbody>` rows; first cell `<th scope="row">` = the name.
- Empty filter result and empty directory are distinct empty states (§1.4).

### 1.4 Empty & edge states

| State | Trigger | Presentation |
|---|---|---|
| **Empty directory** | dir has no listable children | Centered illustration-free block: folder-open glyph (decorative), `<p>` "This folder is empty." + (if uploads enabled & authed) a "Upload files" CTA and a hint that drag-drop works. |
| **Filter no-match** | client filter hides all rows | A `<tr>` (or region) "No items match '<term>'." announced via `aria-live` on the filter status node; a "Clear filter" button. Must not be confused with empty-dir copy. |
| **Load/permission error** | dir resolves but unreadable | `role="alert"` "This folder can't be read." Generic, never leaks a path (per security §3.10). |
| **Uploads disabled** | `enableUploads=false` | Upload button absent from DOM entirely (not merely hidden), so keyboard/AT users don't tab to a dead control. |
| **Preview unsupported** | non-image file | No preview affordance rendered for that row. |

### 1.5 Login view

Rendered by `EvdirView` on its own path when auth required and not authenticated (returns 401/403 body per security spec). Contents:
- `<h1>` = page title, `<h2>` = "Sign in".
- Single `<form method="post">` with: hidden CSRF field, one `<label for="password">Password</label>` + `<input type="password" id="password" name="password" autocomplete="current-password" required>`, submit button "Sign in".
- Error on bad password: `role="alert"` above the field, field gets `aria-invalid="true"` and `aria-describedby` pointing to the error text (redundant-entry-safe; §3.9). Never reveal whether the throttle is engaged beyond a generic "Too many attempts, try again later." with `Retry-After` respected.
- No listing, no toolbar, no icons load — keeps the pre-auth surface minimal (also reduces pre-auth attack surface).

---

## 2. VISUAL / LAYOUT SYSTEM (hand-written CSS, zero Bootstrap)

### 2.1 Design tokens (CSS custom properties)

Declared once on `:root`. Semantic tokens are resolved with `light-dark()` (see §2.3); the raw ramp is theme-neutral.

**Spacing scale** (4px base, geometric-ish):
```
--space-0:0; --space-1:.25rem; --space-2:.5rem; --space-3:.75rem;
--space-4:1rem; --space-5:1.5rem; --space-6:2rem; --space-8:3rem; --space-12:4.5rem;
```

**Type scale** (fluid via `clamp()`, 1.20 minor-third-ish; base 16px, respects user zoom because everything is `rem`):
```
--font-sans: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
--font-mono: ui-monospace, "SFMono-Regular", "Cascadia Code", Consolas, monospace;
--text-xs:  .75rem;                                  /* 12px — meta only, never body */
--text-sm:  .875rem;                                 /* 14px */
--text-base: clamp(.9375rem, .9rem + .2vw, 1rem);    /* 15→16px */
--text-lg:  clamp(1.05rem, 1rem + .3vw, 1.2rem);
--text-xl:  clamp(1.3rem, 1.15rem + .8vw, 1.75rem);  /* h1 */
--leading-body:1.5; --leading-tight:1.25;
```
No text below 12px. Body text never rendered below `--text-sm`.

**Radii:**
```
--radius-1:4px; --radius-2:8px; --radius-3:12px; --radius-pill:999px;
```

**Shadows** (theme-aware alpha via `color-mix`):
```
--shadow-1: 0 1px 2px color-mix(in srgb, var(--shadow-color) 12%, transparent);
--shadow-2: 0 4px 12px color-mix(in srgb, var(--shadow-color) 18%, transparent);
--shadow-focus: 0 0 0 3px var(--focus-ring);
```

**Motion:**
```
--dur-fast:120ms; --dur-base:200ms; --ease-standard:cubic-bezier(.2,0,0,1);
```
All transitions gated by `prefers-reduced-motion` (§2.5).

**Layout:**
```
--container-max: 78rem; --gutter: clamp(var(--space-3), 3vw, var(--space-6));
--row-min-target: 2.75rem; /* 44px row hit height; ≥ 24px target minimum */
```

### 2.2 Color ramp + semantic tokens (with computed WCAG ratios)

Raw hex chosen so semantic pairings meet **AA (≥4.5:1 text, ≥3:1 UI/large)**. Ratios below are computed (relative-luminance / contrast formula), not estimated.

**Light theme semantics**
| Token | Value | Used for | Pairing | Ratio |
|---|---|---|---|---|
| `--bg` | `#ffffff` | page bg | — | — |
| `--surface` | `#f6f7f9` | cards, thead, toolbar | text-primary on it | 15.9:1 |
| `--border` | `#d6dae0` | 1px dividers | on `--bg` (UI) | 1.4:1* |
| `--text` | `#1a1d21` | primary text | on `--bg` | **16.9:1** |
| `--text-muted` | `#5b6570` | secondary/meta | on `--bg` | **5.93:1** |
| `--accent` | `#0f5bc4` | links, focus, primary btn bg | white text on accent | **6.34:1**; accent-as-link on `--bg` | **6.34:1** |
| `--danger` | `#c62828` | delete | white on danger | **5.62:1**; danger-text on `--bg` | **5.62:1** |
| `--focus-ring` | `#0f5bc4` | focus outline | on `--bg` (non-text UI) | 6.34:1 (≫3:1) |
| `--shadow-color` | `#1a1d21` | shadow tint | — | — |

*`--border` at 1.4:1 is a **decorative** divider, not a "meaningful UI component boundary" that must hit 3:1; wherever a border is the *only* thing conveying a control boundary (inputs, buttons in resting state) we use `--border-strong: #9098a1` (3.06:1 on `--bg`) instead. State this rule to build agents: any border that is the sole visual boundary of an interactive control uses `--border-strong`.

**Dark theme semantics**
| Token | Value | Used for | Pairing | Ratio |
|---|---|---|---|---|
| `--bg` | `#14171a` | page bg | — | — |
| `--surface` | `#1e2227` | cards, thead, toolbar | text on it | ~13.8:1 |
| `--border` | `#2c3238` | dividers | decorative | — |
| `--border-strong` | `#4a525b` | control boundaries | on `--bg` | ~3.1:1 |
| `--text` | `#e6e9ec` | primary text | on `--bg` | **14.77:1** |
| `--text-muted` | `#9aa4b0` | meta | on `--bg` | **7.12:1** |
| `--accent` | `#5aa0ff` | links, focus | on `--bg` | **6.78:1** |
| `--accent-btn-bg` | `#1c6fd6` | primary btn bg | white text | **4.89:1** |
| `--danger` | `#ff6b6b` | delete text | on `--bg` | ~5.9:1 (verify at build) |
| `--focus-ring` | `#7cb2ff` | focus outline | on `--bg` | ≫3:1 |
| `--shadow-color` | `#000000` | — | — | — |

Every interactive default/hover/active/disabled state must be re-checked against these; the build ships a tiny contrast self-test note in README, and the values above are the audited baseline. **Never** rely on color alone: links are underlined (or underline-on-focus/hover with a persistent weight/color distinction that itself passes 3:1 against surrounding text), sort direction has a glyph, folder vs file has an icon + the Type column.

### 2.3 `light-dark()` + explicit toggle that persists

- `:root { color-scheme: light dark; }` and semantic tokens defined as `--text: light-dark(#1a1d21, #e6e9ec);` etc. This makes `prefers-color-scheme` the automatic default with **one** declaration per token.
- **Explicit toggle** overrides the OS preference: the toggle sets `data-theme="light|dark"` on `<html>` and `document.documentElement.style.colorScheme`. To make `light-dark()` obey the manual choice, the toggle also flips `color-scheme` on the root: `:root[data-theme="light"]{color-scheme:light} :root[data-theme="dark"]{color-scheme:dark}`. `light-dark()` resolves against the *used* `color-scheme`, so this cleanly forces the palette without duplicating every token.
- **Persistence**: `localStorage['evdir-theme']`. A tiny inline (nonce'd) script in `<head>` reads it and stamps `data-theme` **before first paint** to avoid a flash-of-wrong-theme (FOWT). This is the one place server-side nonce discipline matters for a pre-body script (§6.3).
- **Fallback (Safari/Firefox −2):** `light-dark()` shipped in Safari 17.5 / Firefox 120 / Chrome 123. For older engines provide a `@supports not (color: light-dark(#000,#fff))` block that re-declares tokens under `@media (prefers-color-scheme: dark)` and under `:root[data-theme="dark"]`. Build agents generate this fallback block mechanically from the same token table (single source → two emitted forms).

### 2.4 Layout & responsive strategy (320px → ultrawide)

**Page shell:** `body` is a grid: `grid-template-rows: auto auto auto 1fr auto`. Content column centered with `max-inline-size: var(--container-max)` and `padding-inline: var(--gutter)`, `margin-inline: auto`. Use **logical properties throughout** (`margin-block`, `padding-inline`, `inset-inline-start`, `border-inline-end`) for RTL-readiness and cleaner code.

**Toolbar:** `display:flex; flex-wrap:wrap; gap:var(--space-3);` with the filter growing (`flex:1 1 12rem`) and action buttons `flex:0 0 auto`. Below a threshold the sort `<select>` mirror appears (see table reflow).

**`scrollbar-gutter: stable both-edges`** on the scroll container to prevent layout shift when scrollbars appear.

**The listing — critical reflow rule (NO horizontal scroll):**

- **Wide (≥ ~640px container):** true `<table>` layout — `display:table`, real columns, sticky `<thead>` (`position:sticky; inset-block-start:0`) with `--surface` bg. `content-visibility:auto` + `contain-intrinsic-size` on offscreen row groups for long listings (perf).
- **Narrow (< ~640px container):** the table **transforms into stacked cards**, one card per row, using a **container query** on the listing wrapper (`container-type:inline-size` on the wrapper; `@container (max-width: 640px){…}`). Container queries are correct here because the listing can be embedded at various widths and we care about *its* width, not the viewport's.

Card transformation mechanics (accessibility-preserving):
```
@container listing (max-width: 640px){
  table, thead, tbody, tr, th, td { display:block; }
  thead { position:absolute; width:1px; height:1px; overflow:hidden; clip-path:inset(50%); } /* visually hide header row; semantics stay via labels below */
  tr { display:grid; grid-template-columns:auto 1fr; gap:var(--space-1) var(--space-3);
       padding:var(--space-3); border:1px solid var(--border); border-radius:var(--radius-2);
       margin-block-end:var(--space-3); box-shadow:var(--shadow-1); }
  th[scope="row"]{ grid-column:1 / -1; font-size:var(--text-base); } /* name spans full width */
  td { display:grid; grid-template-columns:subgrid; } /* or use ::before labels */
  td::before{ content: attr(data-label); color:var(--text-muted); font-size:var(--text-xs); }
}
```
Each `<td>` carries `data-label="Size"` etc. so the card shows "Size 2.4 MB" without the header row. **This keeps `<table>` semantics intact** — screen readers still get the table model and `scope` associations; only the visual presentation becomes cards. A plain "let it scroll sideways" is explicitly rejected. Test at **320px**: name wraps (`overflow-wrap:anywhere`), no element forces overflow; long filenames use `overflow-wrap:anywhere` + `hyphens:auto`.

Use `:has()` to adapt the shell without JS, e.g. `main:has(.empty-state){ place-items:center }`, and `.toolbar:has(#filter:placeholder-shown) .clear-filter{ display:none }`. Provide non-`:has` fallback (Firefox got `:has` in 121; Safari 15.4; if targeting −2 include a JS/attribute fallback that toggles a class — but treat `:has` enhancements as progressive, never load-bearing for core function).

**Ultrawide:** content caps at `--container-max`; the table does not stretch to unreadable line lengths. Optionally on very wide viewports show a second content column? No — a file listing reads best as a single column; keep centered.

`accent-color: var(--accent)` on `:root` themes native checkboxes/radios/`<progress>`/range for the upload progress and any form controls, cheaply and consistently.

### 2.5 Motion & reduced-motion

- Transitions only on `background-color, border-color, box-shadow, transform, opacity`. Never animate `width/height/top/left` (layout thrash).
- `@media (prefers-reduced-motion: reduce){ *,*::before,*::after{ animation-duration:.01ms!important; animation-iteration-count:1!important; transition-duration:.01ms!important; scroll-behavior:auto!important } }`.
- Dialog open/close, upload progress bar, and any drag-drop hover pulse all respect this.

### 2.6 Modern CSS ledger (and fallbacks for Safari/FF current−2)

| Feature | Use | Fallback needed? |
|---|---|---|
| `light-dark()` | all semantic tokens | Yes — `@supports not` re-declaration (§2.3) |
| `:has()` | toolbar/shell enhancements | Enhancement only; core works without |
| Container queries | table→card reflow | Widely shipped (all evergreen since 2023); if −2 predates, add `@media` width fallback mirroring the breakpoint |
| logical properties | everywhere | None (broad support) |
| `clamp()` fluid type | type scale, gutters | None |
| `color-mix()` | shadows, hover tints, border alpha | Provide static hex fallback declared before the `color-mix` line (CSS cascade picks supported last) |
| `accent-color` | form controls | Degrades to UA default |
| `scrollbar-gutter` | scroll container | Degrades to normal scrollbar behavior |
| `:focus-visible` | all focus rings | Provide `:focus` fallback for −2 (see §3.5) |
| `content-visibility` | long lists perf | Progressive; no visual dependency |
| `<dialog>` + `::backdrop` | delete/new-folder | Feature-detect; JS fallback (§3.3) |
| `subgrid` (card `td`) | card label alignment | Use `::before` label technique as the baseline; subgrid as enhancement |

---

## 3. ACCESSIBILITY — WCAG 2.2 AA (concrete)

### 3.1 Structure, landmarks, headings, skip link

- One `<h1>` (page/dir title). Section headings descend without skipping: `<h2>` for "Sign in", for dialog titles. No heading-level jumps.
- Landmarks: `<header>`, `<nav aria-label="Breadcrumb">`, `<main id="main">`, `<footer>`. Toolbar is inside `<main>` preceding the table (or in a `<div role="search">`-labeled region for the filter part).
- **Skip link** first focusable element: `<a class="skip-link" href="#main">Skip to file list</a>`, positioned off-screen, becomes visible on `:focus` with a solid `--surface` chip and focus ring.
- Document `<title>` = "<current path> — <pageTitle>" (escaped via `Html::esc`).
- `lang` on `<html>`; correct `<meta viewport>` = `width=device-width, initial-scale=1` — **remove `maximum-scale`/`user-scalable=no`** (the current L1043 value violates 1.4.4 Resize Text / 1.4.10). Zoom to 200%+ must work; the `rem`-based type + fluid layout already support this.

### 3.2 Sortable table semantics

- `<table>`; `<caption class="visually-hidden">Contents of <path></caption>`.
- Column headers: `<th scope="col">`. Each **sortable** header contains a `<button type="submit">` (in a GET form, or a link) so sort is operable and gives a real target; the `<th>` carries `aria-sort="ascending|descending|none"`. Exactly one header has a non-`none` value at a time.
- The button's accessible name announces the next action *and* current state, e.g. Name column when sorted ascending: visible text "Name", plus `aria-label="Name, sorted ascending. Activate to sort descending."` Update `aria-label` and `aria-sort` together server-side per render (state comes from `SortField`/`SortOrder`).
- A visible sort indicator glyph (▲/▼) is `aria-hidden` (state already in `aria-sort`/label). Glyph via CSS (mask or Unicode), not color-only.
- Sort is **server-authoritative** (link/GET → new render). This means it works with JS off and the announcement is simply the freshly-rendered page with the updated `aria-sort` — no live-region gymnastics needed for sort.
- **Narrow/card mode:** because `<thead>` is visually hidden there, provide the toolbar sort `<select>` (`<label>Sort by</label>`) as the operable control; it submits the same GET params. `aria-sort` still lives on the (visually hidden) headers for AT that reads the table model.

### 3.3 Delete confirmation — replace `onclick=confirm()` with `<dialog>`

The current `onclick="return confirm(...)"` pattern is inaccessible (not stylable, inconsistent SR support, and here it also fronts an insecure GET). Replacement:

- Each row's Delete is a **`<form method="post" action="…">`** containing hidden CSRF + target fields and a `<button type="submit" class="btn-danger">` (native, keyboard-operable, works with JS off — submitting goes straight to a server-rendered confirmation page).
- **Progressive enhancement with `<dialog>`:** `app.js`, if present, intercepts the submit and opens a **native `<dialog>`** confirmation instead of navigating:
  - One shared `<dialog id="confirm-dialog">` in the DOM with `<h2>` title, a description naming the target (`Html::esc`’d server-side into `data-*` or set as text at open time), a "Cancel" button (`type="button"`), and a "Delete" button that submits the pending form.
  - **Focus management:** on open, `dialog.showModal()` (gives a focus trap + inert background for free). Move focus to the **Cancel** button (safer default than the destructive action — supports 3.2 predictability and avoids accidental deletion). Record the invoking element; on close, return focus to it (`opener.focus()`).
  - **Escape:** `showModal()` handles Escape → `cancel` event → close + restore focus. Don't preventDefault it.
  - **Focus trap:** native modal `<dialog>` traps focus automatically; no hand-rolled trap needed.
  - `::backdrop` dims the page; click on backdrop = cancel (mirrors Escape), but the destructive button is never the backdrop-default.
- **Fallback if `<dialog>` unsupported (−2 Safari/FF edge):** feature-detect `typeof HTMLDialogElement`; if absent, let the form submit normally to the server confirmation page. No dead ends.
- Same `<dialog>` pattern is reused for **New folder** (a form dialog with a labeled text input) as an enhancement over the inline form.

### 3.4 Keyboard operability (every action)

- Everything actionable is a real `<a>`, `<button>`, `<input>`, `<select>`, or `<summary>` — no `div`-with-onclick. Tab order follows DOM order (skip link → theme toggle → logout → breadcrumb → toolbar → sort headers → rows → per-row actions → footer).
- Drag-and-drop upload (§5) has a **keyboard-equivalent**: the file `<input type="file" multiple>` (label styled as the Upload button) is fully keyboard/AT usable; DnD is pure enhancement.
- The toolbar is a group of independent controls (search box, buttons) — do **not** wrap it in a single `role="toolbar"` roving-tabindex widget (overkill and fragile); each control is independently tabbable. Label the region with `aria-label="File actions"`.
- Filter clear button reachable by keyboard; Enter in filter does nothing destructive (filtering is live/incremental).

### 3.5 Focus-visible & target size (2.4.11, 2.5.8)

- Global: remove default outline only when replacing it: 
  ```
  :focus-visible{ outline:2px solid var(--focus-ring); outline-offset:2px; border-radius:inherit; }
  :focus:not(:focus-visible){ outline:none; } /* mouse users */
  ```
  Fallback for −2 without `:focus-visible`: also set a `:focus{ outline:2px solid var(--focus-ring) }` guarded so it doesn't double-apply where `:focus-visible` is supported (`@supports selector(:focus-visible)` wrapper).
- Focus ring must have ≥3:1 against adjacent colors — `--focus-ring` values above satisfy this on both themes. Never rely on the ring being the same hue as an unfocused border only.
- **Target size ≥ 24×24 CSS px (2.4.11 AA):** all buttons/links min `min-block-size:24px; min-inline-size:24px` with adequate padding; primary controls target 44px height (`--row-min-target`). Row action icons (delete) get `padding` to reach ≥24px even if the glyph is small; inline text links in dense listings that are <24px tall are spaced so the 24px exception (sufficient spacing) is met — but per-row Delete is a padded button, not a tiny icon, so it clears 24px outright.
- **2.4.11 Focus Not Obscured (AA):** sticky `<thead>` could cover a focused row when navigating. Mitigate with `scroll-margin-block-start` equal to the sticky header height on every focusable row/cell, so programmatic/keyboard focus scroll never parks the element under the sticky header. Sticky toolbar (if any) similarly accounted for. The `<dialog>` backdrop never obscures its own focused controls.

### 3.6 Live regions / async status

- **Flash messages (post-PRG):** container `<div id="flash" role="status" aria-live="polite" aria-atomic="true">`. Success/info injected here on load are announced. Errors get a separate `<div id="alert" role="alert">` (assertive).
- **Client filter status:** `<span id="filter-status" role="status" aria-live="polite">` updated by JS to "12 of 52 items shown" / "No items match." (debounced ~200ms so rapid typing doesn't spam the SR).
- **Upload progress:** the upload panel has `<progress>` (themed via `accent-color`) plus a visually-hidden `<span role="status" aria-live="polite">` announcing coarse milestones ("Uploading 3 files… 60%… Upload complete: 3 files added." / "Upload failed: report.php blocked."). Announce at 0/50/100% or per-file completion, not every byte. On XHR-less fallback (form POST) the server render + flash conveys the result.
- Never move focus on async success (that would be disruptive); rely on the live region. Do move focus to the error summary on validation failure (§3.9).

### 3.7 Icons decorative — how hidden from AT

- Every file-type icon is rendered as a CSS `background`/`mask` on a `<span class="ficon ficon-pdf" aria-hidden="true">` (empty, decorative) **or** as `<img alt="" role="presentation">` when an `<img>` is used. Either way: **empty `alt` / `aria-hidden="true"`** so AT ignores it.
- File type is conveyed **non-visually by the Type column** ("PDF document", "Folder", "WebP image") and by the file name/extension itself in the name link. So a screen-reader user hears "report.pdf, link. Size 2.4 MB. Modified 12 March 2026. Type PDF document." — full information without the glyph.

### 3.8 Type column source

`EvdirIconRegistry` maps extension → (category, human label). The label ("PDF document", "Zstandard archive", "TypeScript source") is emitted as **visible text** in the Type column *and* is what makes icons redundant for AT. Unknown extensions → "File" + generic glyph.

### 3.9 Forms: labels, errors, 2.2 criteria

- Every input has a programmatic `<label for>`. Upload input labeled "Choose files"; new-folder input labeled "Folder name"; filter labeled "Filter items" (may use visually-hidden label + placeholder, but the `<label>` exists).
- **Error identification (3.3.1/3.3.3):** on invalid submit, set `aria-invalid="true"`, `aria-describedby="<err-id>"` on the field, put the human error text in the referenced node, and render an **error summary** at top of the form (`role="alert"`, focusable, links to fields). Errors say what and how to fix ("Folder name may contain letters, numbers, dots, hyphens; no slashes.").
- **3.3.7 Redundant Entry (2.2):** never ask the user to re-enter data they already provided in the same flow. On a failed new-folder or filter submit, **re-populate** the field with the (escaped) prior value; on a failed login, keep any non-secret context (do not re-populate the password field — that's the recognized security exception). PRG flash carries messages so a refresh doesn't force re-entry.
- **3.2.6 Consistent Help (2.2):** if any help affordance exists (a "?" that links to README/usage), place it in the **same location** (header utility cluster) on both the login view and the listing view. Keep the theme toggle and logout in consistent positions across views.
- **3.2.3/3.2.4 Consistent Navigation/Identification:** breadcrumb, toolbar order, and control labels are identical structure across every directory render.
- `autocomplete="current-password"` on login; `inputmode`/`autocapitalize="off"` on filter and folder-name where helpful.

---

## 4. ICON SYSTEM (major deliverable)

### 4.1 Theming approach — DECISION: monochrome SVG glyphs via CSS `mask-image`, colored by CSS custom properties

The tension: base64 data-URI SVGs **cannot** read `var(--...)`; `currentColor` inside an SVG works only when the SVG is *inline in the DOM*, not when referenced as a `background-image`/`img src`. Options weighed:

- **(A) Bake two color variants per icon (light+dark) as `background-image`:** doubles payload, and still can't do arbitrary category tinting without a third+ variant; brittle.
- **(B) Fixed palette baked into each SVG, one variant:** simplest, but a fixed-color glyph that looks right on white looks muddy on `#14171a`, and vice-versa; fails the "must look intentional in both themes" bar.
- **(C) CSS `mask-image` with a monochrome (single-fill) SVG data URI; the visible color = `background-color: var(--icon-color)`.** The SVG carries only the *shape* (all `fill` = a solid black, which the mask uses as alpha). Color is applied entirely in CSS and therefore **fully theme-aware and per-category** via custom properties. **This is the choice.**

Why (C) wins:
- **Honors the user's constraint** — icons are still base64-encoded SVGs embedded in the file (as `mask-image:url("data:image/svg+xml;base64,…")`).
- **Perfect theming** — one glyph payload serves light, dark, high-contrast, and every category color, because `mask` shape is decoupled from paint. `--icon-color` is set per category and per theme via `light-dark()`.
- **Smallest payload** — monochrome single-path SVGs are tiny; one variant, not two.
- **CSP-safe** — masks live in the nonce'd stylesheet; `img-src 'self' data:` permits the data URI mask fetch. No inline SVG in the DOM (so no `<svg>` XSS surface), no external requests.
- **Accessible by construction** — mask backgrounds are inherently decorative; nothing to mislabel.

Tradeoff: glyphs are **single-color** (no two-tone document-and-fold shading). We recover richness with **per-category color** (a code file's glyph is accent-blue, an archive is amber, an image is green, etc.) rather than per-glyph shading. This reads as a clean, modern, coherent set (think a tinted-monochrome system) and scans faster than 200 fussy multicolor icons.

Mechanism:
```css
.ficon{
  inline-size:1.25rem; block-size:1.25rem; flex:0 0 auto;
  background-color: var(--icon-color, var(--text-muted));
  -webkit-mask: var(--icon-glyph) center / contain no-repeat;
          mask: var(--icon-glyph) center / contain no-repeat;
}
/* category color tokens, theme-aware */
:root{
  --cat-image:  light-dark(#1f9d55, #48c78e);
  --cat-video:  light-dark(#8b5cf6, #a78bfa);
  --cat-audio:  light-dark(#0e7490, #22d3ee);
  --cat-archive:light-dark(#b45309, #f59e0b);
  --cat-code:   light-dark(#0f5bc4, #5aa0ff);
  --cat-doc:    light-dark(#c62828, #ff6b6b);
  /* …one per category… */
}
.ficon-image  { --icon-color:var(--cat-image);  --icon-glyph:url("data:image/svg+xml;base64,…"); }
.ficon-code   { --icon-color:var(--cat-code);   --icon-glyph:url("data:image/svg+xml;base64,…"); }
/* folder is special-cased with its own accent */
.ficon-folder { --icon-color:var(--accent);     --icon-glyph:url("data:image/svg+xml;base64,…"); }
```
Every category color token is verified ≥3:1 against both `--surface` and `--bg` (icons are non-text UI → 3:1 threshold, 1.4.11). The values above are chosen to clear that on both themes; build agents run the same contrast check that produced §2.2.

`EvdirIconRegistry::dataUri()` / the emitted CSS: the registry maps extension → **category class** (not to a raw data URI per extension). The build injects **one data URI per category** into the stylesheet, and the registry's PHP just returns the category slug used to pick `.ficon-<category>`. So the template does `<span class="ficon ficon-<?= Html::attr($cat) ?>" aria-hidden="true"></span>` — and `$cat` comes from a **whitelist** (registry), never raw extension, closing the "extension into class attribute" XSS (security V13).

**Fallback for `mask` support:** `-webkit-mask` + `mask` covers Safari/Chrome/FF for years. For any engine lacking mask, `@supports not (mask-image:url(x))` falls back to a single generic `background-image` monochrome glyph in `--text-muted` — still visible, just uncolored. Acceptable degradation.

### 4.2 Category set (state the count) — 30 categories

One glyph per category. **30 glyphs total** (29 type categories + folder). Grouping is by *visual family*, and color reinforces the group.

| # | Category (slug) | Color token | Glyph motif |
|---|---|---|---|
| 1 | `folder` | accent | folder |
| 2 | `image` | image | mountain-in-frame |
| 3 | `image-vector` | image | pen-node / bezier |
| 4 | `image-raw` | image | aperture |
| 5 | `video` | video | play-in-rect |
| 6 | `audio` | audio | waveform |
| 7 | `archive` | archive | box / zipper |
| 8 | `code` | code | angle brackets `</>` |
| 9 | `web` | code | globe / `<>` on page |
| 10 | `data` | code | braces `{ }` |
| 11 | `config` | doc-muted | gear |
| 12 | `spreadsheet` | image(green) | grid/table |
| 13 | `document` | doc | doc-with-lines |
| 14 | `pdf` | doc | doc + "PDF" fold |
| 15 | `presentation` | archive(amber) | screen/bars |
| 16 | `text` | muted | doc-lines plain |
| 17 | `markup-doc` | code | doc + `#` (md) |
| 18 | `notebook` | video(purple) | doc + code cell |
| 19 | `ebook` | doc | open book |
| 20 | `font` | muted | "Aa" glyph |
| 21 | `design` | video(purple) | layers |
| 22 | `3d` | video(purple) | cube/wireframe |
| 23 | `cad` | code | ruler/compass |
| 24 | `database` | audio(teal) | cylinder stack |
| 25 | `disk-image` | archive | disc |
| 26 | `certificate` | doc | ribbon/seal |
| 27 | `key` | archive | key |
| 28 | `executable` | doc(red) | terminal/`>_` or gear-cog |
| 29 | `package` | archive | box-tied / cube |
| 30 | `generic` | muted | plain document + fold (fallback) |

### 4.3 Full extension → category mapping (prescriptive)

```
folder:        (directories — assigned by listing, not extension)

image:         jpg jpeg png gif bmp tiff tif webp avif heic heif jxl ico apng
image-vector:  svg eps
image-raw:     raw cr2 cr3 nef arw dng orf rw2 raf

video:         mp4 m4v mkv webm mov avi wmv flv mpg mpeg m2ts ts ogv 3gp
               (codec-named files) av1 hevc h264 h265
audio:         mp3 wav flac aac ogg oga opus m4a wma aiff aif alac mid midi amr

archive:       zip tar gz tgz bz2 tbz2 7z rar xz txz zst zstd br lz4 lz lzma
               cab arj z cpio pax
package:       deb rpm apk appimage snap flatpak pkg dmg msi msix nupkg whl jar
               war ear gem crate vsix xpi crx

code:          c h cpp cc cxx hpp cs java kt kts scala clj cljs cljc ex exs
               erl go rs rb py pyi pyc php phtml pl pm lua r jl dart swift
               zig nim hs ml fs fsx groovy gradle sh bash zsh fish ps1 bat cmd
               vb vbs asm s d cr v sol move
web:           html htm xhtml css scss sass less styl js mjs cjs jsx ts tsx
               vue svelte astro wasm coffee elm
data:          json jsonc json5 ndjson geojson xml yaml yml toml csv tsv
               parquet avro arrow orc proto graphql gql
config:        ini cfg conf env properties editorconfig gitignore gitattributes
               dockerignore npmrc babelrc eslintrc prettierrc lock
               dockerfile tf tfvars tfstate hcl nix nomad
               (k8s/helm yaml fall under data unless named *.helm)
spreadsheet:   xls xlsx xlsm xlsb ods numbers
document:      doc docx odt rtf pages wpd
pdf:           pdf
presentation:  ppt pptx pps ppsx odp key
text:          txt log text me nfo diff patch
markup-doc:    md mdx markdown rst adoc asciidoc org tex texi wiki
notebook:      ipynb rmd qmd
ebook:         epub mobi azw azw3 fb2 djvu cbz cbr
font:          woff woff2 ttf otf eot pfb pfa fon
design:        fig sketch xd ai psd psb indd afdesign afphoto xcf clip procreate
3d:            blend obj stl gltf glb fbx dae 3ds ply usd usdz 3mf abc
cad:           dwg dxf step stp iges igs sldprt sldasm f3d skp
database:      db sqlite sqlite3 db3 mdb accdb sql dump bak myd frm
disk-image:    iso img vhd vhdx vmdk qcow2 bin cue nrg toast
certificate:   pem crt cer der p7b p7c
key:           key pfx p12 gpg pgp asc kdbx keystore jks
executable:    exe dll so dylib com bin run out o a lib elf app wasm
generic:       *  (anything unmatched → generic)
```
Notes: `.ts` is ambiguous (TypeScript vs MPEG-TS) — default to **web/TypeScript** (far more common in this tool's context); document the tie-break. `.key` appears in both presentation (Keynote) and key material — the registry keys on a small ordered override table so security-sensitive extensions resolve to `key`/`certificate` when ambiguous only if content sniffing is available; by default `.key` → `key` (safer, more common as PEM key in dev dirs) — pick one and document it; I specify **`.key` → key**. `dockerfile`, `.gitignore` etc. are **extensionless or dotfile** names — the registry also matches on **full lowercased basename** for a known set (`dockerfile`, `makefile`, `.gitignore`, `.env`, `.editorconfig`, `license`, `readme`) before falling back to extension.

### 4.4 Visual language of the glyphs

- **Canvas:** 24×24 viewBox, `fill="currentColor"`... — no: since these are **masks**, author them as solid black shapes on transparent (`fill="#000"`), single compound path where possible. No strokes with `stroke` attributes that depend on color; convert strokes to filled outlines OR keep `stroke="#000"` (mask uses luminance/alpha — use `fill`/`stroke` in black; simplest is all-black fills).
- **Grid:** 24px artboard, **2px safe margin** (content within 20×20), so the glyph optically centers at render sizes 20–24px.
- **Stroke/weight:** designed as **filled** shapes with an effective 2px stroke feel at 24px; corner radius **2px** on the document body and outer forms for a soft-modern look.
- **Silhouette:** a consistent **document-with-folded-corner** base for document-family categories (document, pdf, text, markup-doc, notebook, ebook, certificate) so they read as "files"; **badge/standalone** silhouettes for functional families (folder, archive-box, key, cube-package, cylinder-database, waveform-audio) so they're instantly distinct. This dual system (doc-base vs standalone) gives fast category discrimination even in monochrome.
- **Legibility at 20–24px:** max ~2 internal detail elements per glyph (e.g. doc + `#`, doc + play-triangle). No text except where the letterform *is* the icon (`Aa` for fonts). Test each glyph rendered at 20px in both themes.
- **Color application:** color is not baked; it comes from `--icon-color` (§4.1). So the "category colour" is applied uniformly to the whole glyph. Folder uses `--accent` to tie navigation to the primary action color.
- Optical alignment: baseline-align the icon with the filename text (`align-items:center` in the name cell).

### 4.5 Generation approach (agents don't hand-write bytes)

1. Author **30 source SVGs** in `src/assets/icons/<category>.svg`, hand-drawn/optimized once (a human-scale task — 30, not 200). Each is a minimal black-fill 24×24. Draw from an existing permissively-licensed monochrome set (e.g. redraw in-house to avoid license issues) — but they must be **originals or clearly-licensed**; state provenance in a `src/assets/icons/LICENSE` note.
2. **Optimize** deterministically: run each through a tiny in-repo Node SVGO pass (node 22 available) with a **pinned config** (remove metadata/comments/`xmlns:*` cruft, collapse paths, fixed float precision = 2) so output is byte-stable. This is a dev-time step; output committed alongside sources.
3. `build.php` **globs `src/assets/icons/*.svg` in sorted order**, base64-encodes each, and **emits the category CSS block** (`.ficon-<slug>{--icon-glyph:url("data:image/svg+xml;base64,…")}`) plus injects the **extension→category PHP map** into the inlined `EvdirIconRegistry`. The extension map itself lives as a PHP array literal in `src/IconRegistry.php` (source of truth for extensions); the SVG files are the source of truth for glyphs. Build fails if a category referenced by the map has no SVG file (integrity check).
4. Deterministic ordering + pinned SVGO precision → **idempotent build** (byte-identical rebuilds, per architecture §2).

### 4.6 Byte budget

- Monochrome, optimized 24×24 single-path SVGs: target **≤ 500 bytes raw each**, most ~250–400 bytes. Base64 inflates ~33%.
- 30 glyphs × ~450 bytes raw ≈ **13.5 KB raw → ~18 KB base64**. Plus the category CSS wrapper (~30 rules × ~90 bytes) ≈ **2.7 KB**. **Total icon payload target: ≤ 22 KB** (hard ceiling 30 KB).
- Contrast with today: the current **77 base64 32×32 PNGs** occupy the bulk of lines 3763–3841 and are far heavier per icon (PNG at 32px ≈ 1–3 KB each → ~100–200 KB). **Net effect: the new system is smaller *and* covers ~300 extensions across 30 categories** with full theming. Expect the shipped `index.php` icon portion to **shrink by ~80 KB+** versus today, materially offsetting the hand-written CSS/JS added elsewhere. Overall single-file size should land **near or below the current 411 KB** despite far broader coverage (Bootstrap removal saves ~120–140 KB of inlined CSS on its own).

---

## 5. INTERACTION (vanilla JS surface) — every behaviour + graceful degradation

`assets/app.js`, no dependencies, no server-interpolated data (per security §3.7). Single nonce'd `<script>`. Feature-detect everything; core function works with **JS fully disabled**.

| Behaviour | JS role | No-JS fallback |
|---|---|---|
| **Theme toggle** | Reads/writes `localStorage['evdir-theme']`, flips `data-theme` + `color-scheme` on `<html>`; the pre-paint inline snippet prevents FOWT | Without JS the toggle button is **still rendered but** the page simply follows `prefers-color-scheme` via `light-dark()` (auto light/dark). Toggle is enhancement; auto theme is the baseline. |
| **Multi-file upload** | None required — use native `<input type="file" name="files[]" multiple>`. **The jQuery "add another file" clone hack is deleted.** JS only adds a live file-count/size preview and validates client-side (extension hint) before submit | Native multiple-select works with zero JS; form POSTs all files. |
| **Drag-and-drop upload** | `dragover/drop` on a labeled dropzone assigns dropped files to the `<input>` (or uses `DataTransfer`), shows hover state (respecting reduced-motion), then submits or previews | Dropzone is also the styled `<label for="file-input">`; clicking/keyboard opens the native picker. DnD is pure enhancement. |
| **Upload progress** | If `XMLHttpRequest`/`fetch` + `FormData` available, submit via `fetch` with progress events → `<progress>` + live-region announcements (§3.6); on complete, update listing (or reload) | Plain multipart form POST → server processes → PRG 303 redirect → flash message. Identical end result, no progress bar. |
| **Client-side filter** | Debounced (~200ms) input filters visible rows by name substring (case-insensitive, accent-tolerant if `Intl` present); updates `#filter-status` live region; toggles empty-filter state via a class | The filter input **also** submits as a GET param (`Enter`), and the **server** filters authoritatively (`filterBy`, escaped). So filtering works without JS via full page load; JS just makes it instant. Reconcile: JS `preventDefault` on input but leave the form submittable. |
| **Sort** | None needed | Server-side via header links/GET (§3.2). JS may optimistically reorder but is not required; keep it server-authoritative to avoid state divergence. |
| **Delete confirmation** | Intercept per-row delete form submit → open shared `<dialog>` (§3.3); Delete button submits the real POST form | Form submits to a **server-rendered confirmation page** ("Delete X? [Confirm] [Cancel]"), then a second POST performs it. Two-step, no JS, still CSRF-protected. |
| **New folder** | Enhance inline form into `<dialog>` with validation | Inline `<form method="post">` always present. |
| **Sticky header / focus scroll** | CSS-only (`position:sticky`, `scroll-margin`) | n/a |
| **Copy path / open preview** | Preview link opens thumbnail (`?preview=` → server streams, gated per security §3.9); optional JS lightbox as enhancement | Preview link is a normal `<a>`; opens the image URL. |

Rules for the build agents: **no server value is ever interpolated into `<script>`** (keeps CSP tight and eliminates a JS-injection sink). Any dynamic strings the JS needs (e.g. localized labels) come from `data-*` attributes on elements, read at runtime — and those attributes are `Html::attr()`-escaped server-side. `app.js` runs in a single `DOMContentLoaded` IIFE, no globals.

---

## 6. IMPLEMENTATION NOTES FOR BUILD AGENTS

### 6.1 CSS file organization under `src/assets/`

Author CSS in **layered, ordered partials** concatenated deterministically by `build.php` (explicit array order, not glob) into one `<style>`:
```
src/assets/css/
  01-reset.css        modern reset (box-sizing, margin:0, media defaults, form inheritance)
  02-tokens.css       :root custom properties: light-dark() semantics + @supports fallback block
  03-base.css         html/body, typography, links, focus-visible, skip-link, reduced-motion
  04-layout.css       page grid, container, header/footer, logical-property utilities
  05-toolbar.css      toolbar, filter, buttons, form controls (accent-color)
  06-listing.css      table (wide) + @container card reflow, sticky thead, content-visibility
  07-icons.css        .ficon base + category color tokens + injected .ficon-<slug> rules
  08-dialog.css       <dialog>, ::backdrop, confirm/new-folder
  09-states.css       empty states, flash/alert, progress, badges
  10-print.css        optional print stylesheet (hide toolbar/actions)
```
Use **CSS `@layer`** (`@layer reset, tokens, base, components, utilities;`) so specificity stays predictable regardless of concatenation order — declare the layer order once at top of the emitted `<style>`. The `.ficon-<slug>` rules and the token `@supports` fallback are the two build-**injected** sections (marked with sentinel comments `/* BUILD:ICONS */`, `/* BUILD:FALLBACK */`).

### 6.2 Naming convention

- **BEM-lite**: `.block`, `.block__element`, `.block--modifier`. Blocks: `toolbar`, `listing`, `crumb`, `ficon`, `btn`, `dialog`, `flash`, `dropzone`, `login`. Example: `.btn--danger`, `.listing__row`, `.crumb__item`.
- State via **attributes/`data-*`** not class soup where semantic: `aria-sort`, `aria-current`, `[data-theme]`, `[hidden]`, `aria-invalid`.
- Custom-property namespace `--evdir-`? Not needed inside the artifact-scoped style, but since this file may share a directory context with user pages served alongside, **prefix all custom properties `--ev-`** (e.g. `--ev-accent`) to avoid collision if the page is ever embedded — cheap insurance matching the `Evdir` class prefix decision.

### 6.3 CSP nonce/hash constraints (from security spec)

- The security spec mandates **`style-src 'nonce-<NONCE>'`** and **`script-src 'nonce-<NONCE>'`** with **no `'unsafe-inline'`**. Concretely for this UI:
  - There is exactly **one `<style nonce="<?= $nonce ?>">`** (the concatenated CSS) and **one `<script nonce="<?= $nonce ?>">`** (`app.js`) in `<body>`, plus the **pre-paint theme snippet `<script nonce>` in `<head>`** (§2.3). All three carry the request nonce. Build agents must ensure the template emits `nonce` on every `<style>`/`<script>` tag — grep the built file to assert no un-nonced inline style/script exists.
  - **No inline `style="…"` attributes** anywhere (CSP `style-src` nonce does *not* cover inline style attributes; those would need `'unsafe-inline'` which we forbid). Therefore: **zero `style=` attributes in the template and in `app.js`.** Dynamic visual state (progress width, hide/show, drag hover) is done via **classes/attributes toggled in CSS**, or via **CSS custom properties set through `element.style.setProperty('--ev-progress', …)`** — note the CSP nuance: `element.style` manipulation from a nonce-approved script *is* allowed (CSPOM style mutations by trusted script are not blocked by `style-src`); what's blocked is inline `style="…"` in the served HTML. So `<progress value>` (native attribute) or a nonce'd-script-set `--ev-progress` var driving `width:calc(var(--ev-progress)*1%)` in the stylesheet is the compliant pattern for the upload bar.
  - **Icons:** `mask-image:url("data:image/svg+xml;base64,…")` lives in the nonce'd stylesheet; the `data:` is permitted by `img-src 'self' data:`. No inline SVG in DOM → no `style-src`/`script-src` interaction, no SVG-borne script.
  - **`<dialog>`** needs no special CSP; `::backdrop` is styled in the stylesheet.
  - The nonce is minted per request (`base64(random_bytes(16))`) by the dispatcher/view boot and passed into the template as a single escaped local; it must **change every response** and never be cached.
- **Do not** switch to hash-based CSP: any CSS/JS byte change would require recomputing hashes at build time and pinning them; nonce is simpler and is what the security spec selected. Build agents therefore never compute SRI/CSP hashes for the inline assets.

### 6.4 Verification hooks the build/smoke suite should assert (UI/a11y-specific)

- Built `index.php` contains **no** `maxcdn`/`googleapis`/`http://`/`https://` asset refs (offline).
- Every `<style>`/`<script>` tag has a `nonce` attribute; **zero** `style="` attributes in output.
- Viewport meta has no `user-scalable=no`/`maximum-scale`.
- Every sortable `<th>` has `aria-sort`; the table has a `<caption>`; every `<td>` in listing has a `data-label`.
- Icons render as `.ficon` spans with `aria-hidden="true"` and a whitelisted `ficon-<slug>` class (never raw extension).
- Contrast: the token values in §2.2 and category colors §4.1 are the audited set; if any is changed, re-run the ratio check (document the formula in README).

---

### Files this spec governs (for the build agents; all absolute)
- `/home/admin/Lance Projects/Dev & Coding/GitHub/Salem874/phpEvoDirLis/` → `src/assets/css/*.css`, `src/assets/app.js`, `src/assets/icons/*.svg` (30 files), `src/IconRegistry.php` (extension→category map), `src/View.php` + `src/template/page.php` (semantics/escaping), consumed by `build.php` into the shipped `index.php`.

**Category count: 30. Icon payload target: ≤22 KB (ceiling 30 KB). Themes: light + dark via `light-dark()` + persisted toggle, all pairings AA-verified (primary text 16.9:1 light / 14.77:1 dark; muted 5.93:1 / 7.12:1; accent 6.34:1 / 6.78:1; danger 5.62:1 / ~5.9:1). Table→card reflow via container query; no horizontal scroll at 320px. Delete via native `<dialog>` with focus return + Escape; all mutations POST+CSRF. Icons decorative (mask-image, aria-hidden), type conveyed by a Type column.**