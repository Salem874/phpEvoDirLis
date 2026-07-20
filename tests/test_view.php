<?php

declare(strict_types=1);

/**
 * tests/test_view.php — EvdirView / template output-escaping + CSP-nonce +
 * accessible-markup assertions (Chunk 8). Runs with NO live session and NO
 * EvdirAuth::boot(): $_SESSION is seeded as a plain array, matching the
 * testability contract of EvdirCsrf.
 *
 * The security bar these cases lock in (docs/plans/02-security.md §3.7/§3.8,
 * V13/V10/V15): a stored-XSS filename is escaped by construction, the per-
 * request nonce is stamped on the inline <style>/<script>, there is ZERO inline
 * style="" attribute, hostile file extensions can only ever map to a
 * whitelisted .ficon-<slug>, and destructive controls are POST forms carrying
 * the CSRF field (never a ?deleteFile= GET link, never an onclick=confirm).
 */

require_once __DIR__ . '/../src/Enums.php';
require_once __DIR__ . '/../src/Config.php';
require_once __DIR__ . '/../src/View.php';
require_once __DIR__ . '/../src/IconRegistry.php';
require_once __DIR__ . '/../src/Csrf.php';
require_once __DIR__ . '/../src/Request.php';

/**
 * Render a fixture listing DTO (with a stored-XSS payload in every name sink)
 * through EvdirView and return the HTML.
 */
function evdir_test_render_listing(): string
{
    $_SESSION = [];

    $config = EvdirConfig::fromDefaults();
    $view = new EvdirView($config, '.smoke{color:red}', 'window.__smoke=1;', 'testnonce123');

    $xssName = '"><img src=x onerror=alert(1)>.txt';

    $data = [
        'currentPath' => 'sub"><script>alert(2)</script>',
        'breadcrumb'  => [
            ['label' => 'Index', 'relPath' => ''],
            ['label' => 'sub"><script>alert(2)</script>', 'relPath' => 'sub"><script>alert(2)</script>'],
        ],
        'directories' => [
            ['name' => 'evil"><img>dir', 'relPath' => 'evil"><img>dir'],
        ],
        'files' => [
            [
                'name' => $xssName,
                'extension' => 'txt',
                'iconCategory' => 'txt',
                'relPath' => $xssName,
                'size' => '1.2 KB',
                'sizeBytes' => 1234,
                'modified' => 1700000000,
                'mime' => 'text/plain',
                'preview' => false,
            ],
            [
                // Hostile extension → must degrade to the 'generic' whitelist slug.
                'name' => 'weird.evilext',
                'extension' => 'ev"><b',
                'iconCategory' => 'ev"><b',
                'relPath' => 'weird.evilext',
                'size' => '0.5 KB',
                'sizeBytes' => 512,
                'modified' => 1700000001,
                'mime' => 'application/octet-stream',
                'preview' => false,
            ],
        ],
    ];

    $request = new EvdirRequest(['order' => 'name', 'sort' => 'asc'], [], [], []);
    $csrf = new EvdirCsrf();

    return $view->render($data, null, $request, $csrf, true);
}

test('EvdirView escapes a stored-XSS filename (no raw <img onerror>)', function (): void {
    $html = evdir_test_render_listing();
    assert_false(str_contains($html, '<img src=x onerror'), 'a raw <img src=x onerror payload must not survive');
    assert_true(str_contains($html, '&lt;img src=x onerror'), 'the payload must appear HTML-escaped');
});

test('EvdirView escapes breadcrumb + directory names (no raw <script>/<img>)', function (): void {
    $html = evdir_test_render_listing();
    assert_false(str_contains($html, '<script>alert(2)'), 'breadcrumb/caption XSS must be escaped');
    assert_true(str_contains($html, '&lt;script&gt;alert(2)'), 'expected the escaped breadcrumb payload');
    assert_false(str_contains($html, '"><img>dir'), 'directory-name breakout must be escaped');
});

test('The per-request nonce is stamped on <style> and <script>', function (): void {
    $html = evdir_test_render_listing();
    assert_true(str_contains($html, '<style nonce="testnonce123">'), 'the inline <style> must carry the nonce');
    // At least the pre-paint snippet + the app.js <script> both carry the nonce.
    assert_true(substr_count($html, '<script nonce="testnonce123">') >= 2, 'both <script> tags must carry the nonce');
});

test('The inlined CSS + JS are emitted verbatim inside the nonce\'d tags', function (): void {
    $html = evdir_test_render_listing();
    assert_true(str_contains($html, '.smoke{color:red}'), 'the assembled CSS must be inlined');
    assert_true(str_contains($html, 'window.__smoke=1;'), 'app.js must be inlined');
});

test('There is ZERO inline style="" attribute anywhere in the output', function (): void {
    $html = evdir_test_render_listing();
    assert_eq(0, preg_match('/\sstyle\s*=\s*"/i', $html), 'no element may carry an inline style="" attribute');
});

test('Icons use a whitelisted .ficon-<slug>; a hostile extension degrades to generic', function (): void {
    $html = evdir_test_render_listing();
    assert_true(str_contains($html, 'ficon-txt'), 'a known extension maps to its slug');
    assert_true(str_contains($html, 'ficon-generic'), 'a hostile/unknown extension must degrade to generic');
    // No .ficon- class may ever be followed by a non [a-z0-9] breakout char.
    assert_eq(0, preg_match('/ficon-[^a-z0-9 "\/]/', $html), 'a .ficon-<slug> must never contain a breakout character');
});

test('Delete controls are POST forms carrying the CSRF field (no GET delete, no onclick)', function (): void {
    $html = evdir_test_render_listing();
    assert_true(str_contains($html, 'name="deleteFile"'), 'file delete must be a POST field, not a GET link');
    assert_true(str_contains($html, 'name="deleteDir"'), 'directory delete must be a POST field');
    assert_true(str_contains($html, 'name="csrf"'), 'delete/mutation forms must carry the CSRF field');
    assert_false(str_contains($html, '?deleteFile='), 'there must be NO ?deleteFile= GET link');
    assert_false(str_contains($html, 'onclick'), 'there must be NO onclick=confirm() handler');
    // The delete form must be method="post".
    assert_true((bool) preg_match('/<form method="post"[^>]*>\s*<input type="hidden" name="csrf"[^>]*>\s*<input type="hidden" name="deleteFile"/', $html), 'the file-delete form must be a POST form with the CSRF field before the target');
});

test('The listing renders real table semantics (caption, th scope, aria-sort)', function (): void {
    $html = evdir_test_render_listing();
    assert_true(str_contains($html, '<caption class="visually-hidden">'), 'the table must have a caption');
    assert_true(str_contains($html, 'scope="col"'), 'column headers must use scope=col');
    assert_true(str_contains($html, 'scope="row"'), 'the name cell must be a row header');
    assert_true(str_contains($html, 'aria-sort="ascending"'), 'the active sort column must expose aria-sort');
    assert_true(str_contains($html, 'data-role="listing"'), 'the listing wrapper hook must be present');
});

test('The listing exposes explicit ARIA table roles that survive a card-view display change', function (): void {
    $html = evdir_test_render_listing();
    assert_true(str_contains($html, '<table class="listing__table" role="table">'), 'the table must carry an explicit role=table');
    assert_true(str_contains($html, 'role="columnheader"'), 'column headers must carry role=columnheader');
    assert_true(str_contains($html, 'role="rowheader"'), 'the name cell must carry role=rowheader');
    assert_true(str_contains($html, 'role="cell"'), 'data cells must carry role=cell');
    assert_true((bool) preg_match('/<tr class="listing__row" role="row"/', $html), 'body rows must carry an explicit role=row');
});

test('Each per-row Delete button carries a unique, escaped filename in its accessible name (2.5.3)', function (): void {
    $html = evdir_test_render_listing();
    // The visible "Delete" text is retained (Label in Name); the filename is
    // appended in a visually-hidden span so identical buttons differ for AT.
    assert_true((bool) preg_match('/>Delete<span class="visually-hidden"> [^<]/', $html), 'each delete button must append a visually-hidden filename after the visible "Delete"');
    // That filename is a stored-XSS payload in the fixture — it must be escaped.
    assert_false(str_contains($html, '<img src=x onerror'), 'the visually-hidden delete filename must be Html::esc-escaped');
});

test('Toolbar is a group; role=search sits only on the filter form; skip link is view-appropriate', function (): void {
    $html = evdir_test_render_listing();
    assert_true(str_contains($html, '<div role="group" aria-label="File actions" class="toolbar">'), 'the toolbar must be role=group, not role=search');
    assert_true(str_contains($html, 'class="toolbar__search field" role="search"'), 'role=search must sit on the filter form only');
    assert_true(str_contains($html, 'Skip to file list'), 'the listing view skip link targets the file list');
    // The theme toggle + Clear button ship hidden (dead with JS off; app.js reveals them).
    assert_true((bool) preg_match('/data-role="theme-toggle"[^>]*\shidden/', $html), 'the theme toggle must render with the hidden attribute');
    assert_true((bool) preg_match('/data-role="clear-filter"[^>]*\shidden/', $html), 'the Clear button must render with the hidden attribute');
});

test('EvdirView renders the login view with a CSRF-bearing password form', function (): void {
    $_SESSION = [];
    $config = EvdirConfig::fromDefaults();
    $view = new EvdirView($config, '.smoke{}', '/*js*/', 'nonceLOGIN');
    $request = new EvdirRequest([], [], [], []);
    $csrf = new EvdirCsrf();

    $html = $view->renderLogin($request, $csrf, 'Incorrect password.');

    assert_true(str_contains($html, 'type="password"'), 'the login view must have a password field');
    assert_true(str_contains($html, 'name="csrf"'), 'the login form must carry the CSRF field');
    assert_true(str_contains($html, 'Incorrect password.'), 'the login error must be surfaced');
    // The skip link must be view-appropriate: there is no file list on login.
    assert_true(str_contains($html, 'Skip to main content'), 'the login view skip link targets main content, not a file list');
    assert_false(str_contains($html, 'Skip to file list'), 'the login view must not claim a "file list"');
    assert_true(str_contains($html, '<style nonce="nonceLOGIN">'), 'the login view must also carry the nonce');
    assert_eq(0, preg_match('/\sstyle\s*=\s*"/i', $html), 'the login view must have no inline style attribute');
});
