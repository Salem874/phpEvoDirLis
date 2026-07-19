<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/View.php';

test('Html::esc neutralises a script tag', function (): void {
    $out = Html::esc('<script>alert(1)</script>');
    assert_false(str_contains($out, '<'), 'escaped output must not contain a raw <');
    assert_true(str_contains($out, '&lt;script&gt;'), 'expected &lt;script&gt; in escaped output');
});

test('Html::attr escapes embedded quotes to prevent attribute breakout', function (): void {
    $out = Html::attr('" onmouseover="x');
    assert_false(str_contains($out, '"'), 'escaped attribute must not contain a raw double quote');
    assert_true(str_contains($out, '&quot;'), 'expected &quot; in escaped attribute');
});

test('Html::esc preserves UTF-8 content', function (): void {
    assert_eq('café', Html::esc('café'));
});

test('Html::esc fully escapes the weird-payload baseline', function (): void {
    $out = Html::esc('weird \'"<script>.txt');
    assert_false(str_contains($out, '<script'), 'raw <script must not survive escaping');
    assert_false(str_contains($out, '"'), 'raw double quote must not survive escaping');
    assert_true(str_contains($out, '&lt;script&gt;'), 'expected the tag to be escaped');
});

test('Html::attrUrl rejects javascript: URLs', function (): void {
    assert_eq('#', Html::attrUrl('javascript:alert(1)'));
});

test('Html::attrUrl rejects vbscript: and data: URLs', function (): void {
    assert_eq('#', Html::attrUrl('vbscript:msgbox(1)'));
    assert_eq('#', Html::attrUrl('data:text/html,<script>alert(1)</script>'));
});

test('Html::attrUrl allows relative and http(s) URLs through (escaped)', function (): void {
    assert_eq('?dir=foo', Html::attrUrl('?dir=foo'));
    assert_eq('https://example.com/', Html::attrUrl('https://example.com/'));
});

test('Html::url percent-encodes a path component', function (): void {
    assert_eq('a%20b%2Fc', Html::url('a b/c'));
});
