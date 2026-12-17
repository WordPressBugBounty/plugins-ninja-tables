<?php

namespace NinjaTables\App\Services\Render;

if (!defined('ABSPATH')) {
    exit;
}

use NinjaTables\Framework\Support\Arr;

/**
 * The skip/limit window a public feed may read. A provider row cap (a Fluent Forms
 * table's entry limit) bounds every request; the shortcode's own window is trusted
 * only when it carries the renderer's signature.
 */
class PublicRowWindow
{
    const SIGNATURE_PARAM = 'ninja_row_window_sig';

    /**
     * Bound to the table, so a window issued for one table can't be replayed on another.
     * The skip is floored at 0, as the feed reads it.
     */
    public static function sign($tableId, $skip, $limit)
    {
        return wp_hash('row_window|' . intval($tableId) . '|' . max(0, intval($skip)) . '|' . intval($limit));
    }

    public static function isSigned($request, $tableId, $skip, $limit)
    {
        $sig = Arr::get($request, static::SIGNATURE_PARAM, '');

        if (!is_string($sig) || $sig === '') {
            return false;
        }

        return hash_equals(static::sign($tableId, $skip, $limit), $sig);
    }

    /**
     * Most rows a public feed may serve for the table; 0 means no cap.
     */
    public static function cap($tableId)
    {
        return max(0, intval(apply_filters('ninja_tables_public_row_cap', 0, $tableId)));
    }

    /**
     * [skip, limit] of chunk $chunkNumber of a SIGNED window, or null past its end. Call it only
     * after isSigned(): the window itself is fixed by the signature, the caller only picks a
     * chunk inside it. The window runs from its skip for its limit, else for the row cap (as a
     * signed window does in resolve()), else to the end of the table. Rows before the skip and
     * past the limit or cap are never served. (PR #368, B-0BD0AC7D: large windows in chunks.)
     */
    public static function signedChunk($tableId, $skip, $limit, $chunkNumber, $perChunk)
    {
        $skip        = max(0, intval($skip));
        $limit       = intval($limit);
        $perChunk    = max(1, intval($perChunk));
        $chunkNumber = max(0, intval($chunkNumber));

        // An offset no table reaches (or that overflows an int) is past the end.
        if ((float) $chunkNumber * $perChunk + $skip >= PHP_INT_MAX) {
            return null;
        }

        $offset = $chunkNumber * $perChunk;
        $length = $limit > 0 ? $limit : static::cap($tableId);
        $take   = $perChunk;

        if ($length > 0) {
            $remaining = $length - $offset;

            if ($remaining <= 0) {
                return null;
            }

            $take = min($perChunk, $remaining);
        }

        return [$skip + $offset, $take];
    }

    /**
     * [skip, limit] to fetch, or null when the window is empty. $limit 0 means "no limit
     * asked". A trusted window starts at its own skip, as the server render does; any
     * other never leaves [0, cap).
     */
    public static function resolve($tableId, $skip, $limit, $trusted, $maxRows)
    {
        $skip  = max(0, intval($skip));
        $limit = intval($limit);
        $cap   = static::cap($tableId);

        if ($cap && $trusted) {
            $limit = $limit > 0 ? $limit : $cap;
        } elseif ($cap) {
            $remaining = $cap - $skip;

            if ($remaining <= 0) {
                return null;
            }

            $limit = $limit > 0 ? min($limit, $remaining) : $remaining;
        }

        if ($limit <= 0 || $limit > $maxRows) {
            $limit = $maxRows;
        }

        return [$skip, $limit];
    }
}
