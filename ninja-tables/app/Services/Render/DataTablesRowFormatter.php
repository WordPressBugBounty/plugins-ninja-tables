<?php

namespace NinjaTables\App\Services\Render;

if (!defined('ABSPATH')) {
    exit;
}

use NinjaTables\Framework\Support\Arr;

/**
 * Row/column shaping shared by the DataTables page renderer and its AJAX endpoints:
 * shortcode rendering, output escaping, column type map and the signed shortcode-locked filter.
 */
class DataTablesRowFormatter
{
    public static function renderShortcodesInRowValues(array $rowData, array $columnTypeMap = []): array
    {
        foreach ($rowData as $key => &$value) {
            if (!is_string($value)) {
                continue;
            }

            $type = Arr::get($columnTypeMap, $key, 'text');

            if ($type === 'text' || $type === 'html') {
                $value = do_shortcode($value);
            }
        }
        unset($value);

        return $rowData;
    }

    public static function escapeRowValues(array $rowData, array $columnTypeMap, bool $shortcodesRendered = false): array
    {
        // Every key is source data: callers add DT_RowClass / ___row_settings___ after escaping.
        foreach ($rowData as $key => &$value) {
            $type = Arr::get($columnTypeMap, $key, 'text');

            // URLs and alt text stay data (no HTML entities): every renderer attribute-escapes them on output.
            if ($type === 'image' && is_array($value)) {
                foreach (['permalink', 'image_thumb', 'image_full'] as $urlKey) {
                    if (isset($value[$urlKey])) {
                        $value[$urlKey] = is_string($value[$urlKey]) ? esc_url_raw($value[$urlKey]) : '';
                    }
                }
                if (isset($value['alt_text'])) {
                    $value['alt_text'] = is_string($value['alt_text']) ? wp_strip_all_tags($value['alt_text']) : '';
                }
                // Other keys reach the page too (joined into the cell without Pro).
                foreach (array_diff_key($value, array_flip(['permalink', 'image_thumb', 'image_full', 'alt_text'])) as $imageKey => $extra) {
                    $value[$imageKey] = static::escapeHtmlDeep($extra);
                }
                continue;
            }

            if ($type === 'button' && is_string($value)) {
                $value = static::sanitizeLinkData($value);
                continue;
            }

            // When shortcodes have been rendered, trust their output (matches FooTable behavior).
            // Shortcode handlers are responsible for their own escaping.
            if ($shortcodesRendered) {
                continue;
            }

            if (is_string($value)) {
                $value = wp_kses_post(static::escapeNonTagOpeners($value));
            } elseif (is_array($value)) {
                // List cells (checkbox entries, multi-selects) are joined and rendered as HTML too.
                $value = static::escapeHtmlDeep($value);
            }
        }
        unset($value);

        return $rowData;
    }

    /**
     * Helper::sanitizeLinkValue() in data form: esc_url_raw() instead of esc_url(), so "&"
     * is not sent as "&#038;" for renderers to escape again. A scheme-less value skips the
     * URL filter; encode what could leave an href or form a tag.
     */
    protected static function sanitizeLinkData(string $value): string
    {
        $trimmed = trim($value);

        if ($trimmed === '') {
            return $value;
        }

        if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $trimmed) || strpos($trimmed, '//') === 0) {
            $trimmed = esc_url_raw($trimmed);
        } else {
            $trimmed = wp_kses_bad_protocol($trimmed, wp_allowed_protocols());
        }

        return str_replace(['"', "'", '<', '>'], ['%22', '%27', '%3C', '%3E'], $trimmed);
    }

    /**
     * Same cell filter as escapeRowValues(), applied to every string in a nested value.
     */
    public static function escapeHtmlDeep($value)
    {
        return map_deep($value, function ($item) {
            return is_string($item) ? wp_kses_post(static::escapeNonTagOpeners($item)) : $item;
        });
    }

    /**
     * wp_kses_post() accepts whitespace after "<" and rebuilds "< table ...>" as a real
     * <table>. sanitize_text_field() (Fluent Forms and others) keeps that string, because
     * it is not a tag, and a browser also reads it as text. Encode every "<" that a browser
     * would not start a tag with, so kses cannot create markup the stored data never had.
     * Kept: "<" + letter, "</" + letter, "<!" (comments).
     *
     * Runs before kses on purpose: kses removes null bytes and "\0", which would turn
     * "<\0table" into "<table" if those were removed first.
     */
    protected static function escapeNonTagOpeners(string $value): string
    {
        if (strpos($value, '<') === false) {
            return $value;
        }

        return preg_replace('~<(?![a-zA-Z!]|/[a-zA-Z])~', '&lt;', $value);
    }

    public static function buildColumnTypeMap(array $columns): array
    {
        $map = [];
        foreach ($columns as $col) {
            $key  = Arr::get($col, 'key', '');
            $type = Arr::get($col, 'data_type', 'text');

            // The header HTML toggle must not take URL cells out of URL sanitizing.
            if (Arr::get($col, 'enable_html_content') == 'true' && !in_array($type, ['image', 'button'], true)) {
                $type = 'html';
            }

            $map[$key] = $type;
        }

        return $map;
    }

    /**
     * Translate the static sf_* shortcode attributes into DynamicRow filter
     * entries. Returns [] when the table/shortcode has no static filter (the
     * free build, which never registers sf_*, always lands here).
     */
    public static function buildLockedFilters($tableArray)
    {
        $shortCodeData = Arr::get($tableArray, 'shortCodeData', []);
        $sfColumn      = trim((string) Arr::get($shortCodeData, 'sf_column', ''));
        $sfFilter      = Arr::get($shortCodeData, 'sf_filter', '');
        $sfMatch       = Arr::get($shortCodeData, 'sf_match', 'equal');

        if ($sfColumn === '' || $sfFilter === '' || $sfFilter === false) {
            return [];
        }

        // Dynamic placeholders (current user, date, …). No-op without Pro.
        $sfFilter = apply_filters('ninja_parse_placeholder', $sfFilter);

        $operatorMap = [
            'equal'      => 'exact',
            'contains'   => 'like',
            'startswith' => 'starts_with',
            'lt'         => 'lt',
            'gt'         => 'gt',
        ];

        return [[
            'column'   => $sfColumn,
            'operator' => Arr::get($operatorMap, $sfMatch, 'exact'),
            'value'    => (string) $sfFilter,
        ]];
    }

    /**
     * Read the signed locked-filter payload off the AJAX request and return it
     * only when its signature matches. Fails closed (returns []) on any mismatch
     * so a tampered payload can never widen the visible dataset.
     */
    public static function getVerifiedLockedFilters($request)
    {
        $raw = static::signedPayload($request, 'ninja_locked_filters');
        $sig = Arr::get($request, 'ninja_locked_filters_sig', '');

        // Guard against array/non-string input (e.g. ninja_locked_filters[]=x),
        // which would otherwise trip a TypeError inside wp_hash() on PHP 8.
        if (!is_string($raw) || !is_string($sig) || $raw === '' || $sig === '') {
            return [];
        }

        if (!hash_equals(wp_hash($raw), $sig)) {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Shortcode attributes that change which rows a provider queries (Pro's WP Posts
     * post_tax / post_tax_field). [] when none are set.
     */
    public static function buildProviderScope($tableArray)
    {
        $shortCodeData = Arr::get($tableArray, 'shortCodeData', []);
        $postTax       = trim((string) Arr::get($shortCodeData, 'post_tax', ''));

        if ($postTax === '') {
            return [];
        }

        return [
            'post_tax'       => $postTax,
            'post_tax_field' => sanitize_key((string) Arr::get($shortCodeData, 'post_tax_field', 'slug')) ?: 'slug',
        ];
    }

    /**
     * Signed separately from locked filters (prefixed hash) so one payload can't be
     * replayed as the other, and bound to the table so a scope issued for one table
     * can't be replayed on another. post_tax replaces the table's own taxonomy
     * condition, so an unsigned or foreign value would let a visitor widen the rows.
     */
    public static function signProviderScope($scopeJson, $tableId)
    {
        return wp_hash('provider_scope|' . intval($tableId) . '|' . $scopeJson);
    }

    /**
     * Table-bound signature over a provider feed's locked filters ('' when none).
     * getVerifiedLockedFilters() treats a missing payload as "no restriction"; feeds
     * that require this signature (review tables) reject an omitted or swapped one.
     */
    public static function signProviderRows($tableId, $lockedJson)
    {
        return wp_hash('provider_rows|' . intval($tableId) . '|' . (string) $lockedJson);
    }

    /**
     * The locked filters of a request signed by signProviderRows(), or null when the
     * signature is missing, invalid or issued for another table.
     */
    public static function getSignedProviderRowsFilters($request, $tableId)
    {
        $raw = static::signedPayload($request, 'ninja_locked_filters');
        $sig = Arr::get($request, 'ninja_rows_sig', '');

        if (!is_string($raw) || !is_string($sig) || $sig === '') {
            return null;
        }

        if (!hash_equals(static::signProviderRows($tableId, $raw), $sig)) {
            return null;
        }

        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * A signed payload exactly as the renderer signed it. The framework request is built
     * before WordPress slashes the superglobals, yet strips slashes anyway, so it eats real
     * backslashes such as the \u00e9 and \/ escapes wp_json_encode writes. Read the
     * superglobal WordPress slashed and unslash it once instead.
     */
    protected static function signedPayload($request, $key)
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public feed; the payload is verified by its signature
        if (isset($_REQUEST[$key])) {
            return wp_unslash($_REQUEST[$key]); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Recommended -- hashed and compared, never output
        }

        return Arr::get($request, $key, '');
    }

    public static function getVerifiedProviderScope($request, $tableId)
    {
        $raw = static::signedPayload($request, 'ninja_provider_scope');
        $sig = Arr::get($request, 'ninja_provider_scope_sig', '');

        if (!is_string($raw) || !is_string($sig) || $raw === '' || $sig === '') {
            return [];
        }

        if (!hash_equals(static::signProviderScope($raw, $tableId), $sig)) {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }
}
