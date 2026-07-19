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

/*
 * EvdirView (the ListingResult renderer) lands in a later chunk — see
 * docs/plans/01-architecture.md §1.2 ("View.php — final class EvdirView +
 * Html"). Html above is complete and independently usable/testable now;
 * nothing in this chunk depends on EvdirView existing yet.
 */
