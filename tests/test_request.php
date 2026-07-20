<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Enums.php';
require_once __DIR__ . '/../src/Request.php';

/*
 * Tests for EvdirRequest — the single funnel for superglobal reads. See
 * docs/plans/01-architecture.md §1.2 and docs/plans/02-security.md §3.7.
 *
 * EvdirRequest never reads the live superglobals itself; every test here
 * constructs it with fake $get/$post/$files/$server arrays and asserts on
 * the typed accessors, per the injecting constructor contract.
 */

test('EvdirRequest defaults when every superglobal array is empty', function (): void {
    $req = new EvdirRequest([], [], [], []);

    assert_eq('', $req->dir(), 'dir() defaults to empty string');
    assert_eq(SortField::Name, $req->sortField(), 'sortField() defaults to Name');
    assert_eq(SortOrder::Asc, $req->sortOrder(), 'sortOrder() defaults to Asc');
    assert_null($req->filter(), 'filter() defaults to null');
    assert_null($req->password(), 'password() defaults to null');
    assert_null($req->csrfToken(), 'csrfToken() defaults to null');
    assert_eq([], $req->uploadedFiles(), 'uploadedFiles() defaults to []');
    assert_false($req->hasUpload(), 'hasUpload() defaults to false');
    assert_false($req->wantsDelete(), 'wantsDelete() defaults to false');
    assert_null($req->deleteFileTarget(), 'deleteFileTarget() defaults to null');
    assert_null($req->previewTarget(), 'previewTarget() defaults to null');
    assert_null($req->directoryName(), 'directoryName() defaults to null');
    assert_null($req->remoteAddr(), 'remoteAddr() defaults to null');
    assert_eq('GET', $req->method(), "method() defaults to 'GET'");
    assert_false($req->isPost(), 'isPost() defaults to false');
    assert_false($req->isHttps(), 'isHttps() defaults to false');
    assert_eq('', $req->selfUrl(), 'selfUrl() defaults to empty string');
});

test('EvdirRequest populated GET values pass through correctly', function (): void {
    $req = new EvdirRequest(
        get: [
            'dir' => 'sub/folder',
            'filter' => 'report',
            'order' => 'size',
            'sort' => 'desc',
            'deleteFile' => 'notes.txt',
            'preview' => 'image.png',
        ],
        post: [],
        files: [],
        server: [],
    );

    assert_eq('sub/folder', $req->dir(), 'dir() passes through');
    assert_eq('report', $req->filter(), 'filter() passes through');
    assert_eq(SortField::Size, $req->sortField(), "order=size maps to SortField::Size");
    assert_eq(SortOrder::Desc, $req->sortOrder(), "sort=desc maps to SortOrder::Desc");
    assert_eq('notes.txt', $req->deleteFileTarget(), 'deleteFileTarget() passes through');
    assert_eq('image.png', $req->previewTarget(), 'previewTarget() passes through');
});

test('EvdirRequest populated POST values pass through correctly, including special chars', function (): void {
    $rawPassword = 'p&<>"\'ssw0rd';
    $req = new EvdirRequest(
        get: [],
        post: [
            'password' => $rawPassword,
            'directory' => 'New Folder',
            'csrf' => 'abc123token',
        ],
        files: [],
        server: [],
    );

    assert_eq($rawPassword, $req->password(), 'password() preserved verbatim, including & < > " \'');
    assert_eq('New Folder', $req->directoryName(), 'directoryName() passes through');
    assert_eq('abc123token', $req->csrfToken(), 'csrfToken() passes through');
});

test('EvdirRequest::wantsDelete is true only when delete is present and truthy', function (): void {
    assert_true((new EvdirRequest(['delete' => '1'], [], [], []))->wantsDelete(), "delete='1' is truthy");
    assert_true((new EvdirRequest(['delete' => 'yes'], [], [], []))->wantsDelete(), "delete='yes' is truthy");
    assert_false((new EvdirRequest([], [], [], []))->wantsDelete(), 'absent delete key is false');
    assert_false((new EvdirRequest(['delete' => ''], [], [], []))->wantsDelete(), "delete='' is falsy");
    assert_false((new EvdirRequest(['delete' => '0'], [], [], []))->wantsDelete(), "delete='0' is falsy");
});

test('EvdirRequest::hasUpload/uploadedFiles with a fake multi-file $_FILES[upload] structure', function (): void {
    $filesEmpty = ['upload' => [
        'name' => ['', ''],
        'type' => ['', ''],
        'tmp_name' => ['', ''],
        'error' => [4, 4],
        'size' => [0, 0],
    ]];
    $reqEmpty = new EvdirRequest([], [], $filesEmpty, []);
    assert_false($reqEmpty->hasUpload(), 'all-empty names means no real upload');
    assert_eq($filesEmpty['upload'], $reqEmpty->uploadedFiles(), 'uploadedFiles() returns the raw structure');

    $filesReal = ['upload' => [
        'name' => ['a.txt', 'b.jpg', ''],
        'type' => ['text/plain', 'image/jpeg', ''],
        'tmp_name' => ['/tmp/phpAAA', '/tmp/phpBBB', ''],
        'error' => [0, 0, 4],
        'size' => [10, 2048, 0],
    ]];
    $reqReal = new EvdirRequest([], [], $filesReal, []);
    assert_true($reqReal->hasUpload(), 'at least one non-empty name means a real upload');
    assert_eq($filesReal['upload'], $reqReal->uploadedFiles(), 'uploadedFiles() returns the raw structure verbatim');

    $reqNone = new EvdirRequest([], [], [], []);
    assert_false($reqNone->hasUpload(), 'no upload field at all means no upload');
    assert_eq([], $reqNone->uploadedFiles(), 'uploadedFiles() is [] when absent');
});

test('EvdirRequest::isHttps decides from direct server vars only', function (): void {
    assert_false((new EvdirRequest([], [], [], []))->isHttps(), 'absent HTTPS/SERVER_PORT -> false');
    assert_false((new EvdirRequest([], [], [], ['HTTPS' => 'off']))->isHttps(), "HTTPS='off' -> false");
    assert_true((new EvdirRequest([], [], [], ['HTTPS' => 'on']))->isHttps(), "HTTPS='on' -> true");
    assert_true((new EvdirRequest([], [], [], ['SERVER_PORT' => '443']))->isHttps(), "SERVER_PORT='443' -> true");
    assert_true((new EvdirRequest([], [], [], ['SERVER_PORT' => 443]))->isHttps(), 'SERVER_PORT as int 443 -> true');
    assert_false((new EvdirRequest([], [], [], ['SERVER_PORT' => '80']))->isHttps(), "SERVER_PORT='80' -> false");
});

test('EvdirRequest::selfUrl strips the query string from REQUEST_URI', function (): void {
    $req = new EvdirRequest([], [], [], ['REQUEST_URI' => '/dir/index.php?dir=x&order=size']);
    assert_eq('/dir/index.php', $req->selfUrl(), 'query string must be stripped');
});

test('EvdirRequest::selfUrl is missing-safe: no REQUEST_URI -> empty string', function (): void {
    $req = new EvdirRequest([], [], [], []);
    assert_eq('', $req->selfUrl(), 'missing REQUEST_URI -> empty string, never a notice/warning');
});

test('EvdirRequest::selfUrl NEVER reflects PHP_SELF (V13 reflected-XSS fix)', function (): void {
    // The legacy code echoed $_SERVER['PHP_SELF'] into a form action, which
    // is reflected XSS: PHP_SELF includes any PATH_INFO the client appends
    // after the script name, e.g. /index.php/"><script>alert(1)</script>.
    // selfUrl() must be built from REQUEST_URI only and must never surface
    // that payload, even when PHP_SELF is present in $_SERVER alongside it.
    $payload = '/index.php/"><script>alert(1)</script>';
    $server = [
        'PHP_SELF' => $payload,
        'REQUEST_URI' => '/index.php?dir=safe',
    ];
    $req = new EvdirRequest([], [], [], $server);

    $self = $req->selfUrl();
    assert_eq('/index.php', $self, 'selfUrl() must derive from REQUEST_URI, not PHP_SELF');
    assert_false(str_contains($self, '<script>'), 'the PHP_SELF script payload must not appear in selfUrl()');
    assert_false(str_contains($self, $payload), 'selfUrl() must never equal/contain the raw PHP_SELF value');

    // Even with no REQUEST_URI at all (so nothing to fall back to), a
    // hostile PHP_SELF alone must never leak through as the self URL.
    $reqNoUri = new EvdirRequest([], [], [], ['PHP_SELF' => $payload]);
    $selfNoUri = $reqNoUri->selfUrl();
    assert_eq('', $selfNoUri, 'with no REQUEST_URI, selfUrl() is empty rather than falling back to PHP_SELF');
    assert_false(str_contains($selfNoUri, 'script'), 'PHP_SELF payload must not leak through when REQUEST_URI is absent');
});

test('EvdirRequest::remoteAddr/method/isPost read the expected server keys', function (): void {
    $req = new EvdirRequest([], [], [], [
        'REMOTE_ADDR' => '203.0.113.7',
        'REQUEST_METHOD' => 'POST',
    ]);

    assert_eq('203.0.113.7', $req->remoteAddr(), 'remoteAddr() passes through');
    assert_eq('POST', $req->method(), 'method() passes through');
    assert_true($req->isPost(), 'isPost() true for POST');

    $getReq = new EvdirRequest([], [], [], ['REQUEST_METHOD' => 'GET']);
    assert_false($getReq->isPost(), 'isPost() false for GET');
});

test('EvdirRequest::fromGlobals constructs from the real superglobals', function (): void {
    $savedGet = $_GET;
    $savedPost = $_POST;
    $savedFiles = $_FILES;
    $savedServer = $_SERVER;

    $_GET = ['dir' => 'from-globals'];
    $_POST = [];
    $_FILES = [];
    $_SERVER = ['REQUEST_URI' => '/index.php'];

    $req = EvdirRequest::fromGlobals();
    assert_eq('from-globals', $req->dir(), 'fromGlobals() reads the live $_GET');
    assert_eq('/index.php', $req->selfUrl(), 'fromGlobals() reads the live $_SERVER');

    $_GET = $savedGet;
    $_POST = $savedPost;
    $_FILES = $savedFiles;
    $_SERVER = $savedServer;
});
