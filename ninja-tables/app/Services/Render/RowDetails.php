<?php

namespace NinjaTables\App\Services\Render;

if (!defined('ABSPATH')) {
    exit;
}

use NinjaTables\Framework\Support\Arr;

/**
 * Public table rows: drops "Details only" values and adds the row details URL.
 *
 * Both apply only while Pro reports row details as active for the table, so turning
 * the feature off shows "Details only" columns in the table again. Without Pro (or with
 * an older Pro that does not answer the filter) a table with row details on fails closed:
 * its "Details only" columns stay hidden, as Pro may keep them from logged-out visitors.
 */
class RowDetails
{
    const DISPLAY_KEY = 'details_display';
    const URL_KEY     = '___details_url___';

    private static $configs = [];

    private static $failClosed = [];

    public static function isDetailsOnly($column)
    {
        return is_array($column) && Arr::get($column, self::DISPLAY_KEY) === 'details';
    }

    /**
     * Pro config for the table, or null when row details are off.
     */
    public static function config($tableId)
    {
        $tableId = (int) $tableId;
        if (!array_key_exists($tableId, self::$configs)) {
            $config = apply_filters('ninja_tables_row_details_public_config', null, $tableId);
            self::$configs[$tableId] = is_array($config) ? $config : null;
        }

        return self::$configs[$tableId];
    }

    /**
     * Changes whenever the row details config of the table changes (Pro on/off, settings, page URL).
     */
    public static function fingerprint($tableId)
    {
        return md5((string) wp_json_encode([static::config($tableId), static::failsClosed($tableId)]));
    }

    /**
     * Row details are on for the table but nothing answers the Pro filter (Pro missing or
     * older). A null answer from Pro means row details are off, so that does not count.
     */
    protected static function failsClosed($tableId)
    {
        $tableId = (int) $tableId;
        if (!array_key_exists($tableId, self::$failClosed)) {
            $settings = $tableId ? ninja_table_get_table_settings($tableId, 'public') : null;

            self::$failClosed[$tableId] = !has_filter('ninja_tables_row_details_public_config')
                && is_array($settings) && Arr::get($settings, 'show_row_data_modal') === 'yes'
                && ninja_table_get_data_provider($tableId) === 'default';
        }

        return self::$failClosed[$tableId];
    }

    // "Details only" columns are kept out of the table: row details are on, or fail closed.
    protected static function hidesDetailsOnly($tableId)
    {
        return static::config($tableId) || static::failsClosed($tableId);
    }

    public static function publicColumns($columns, $tableId)
    {
        if (!is_array($columns) || !static::hidesDetailsOnly($tableId)) {
            return $columns;
        }

        return array_values(array_filter($columns, function ($column) {
            return !static::isDetailsOnly($column);
        }));
    }

    // Keys of the "Details only" columns while row details are on; empty otherwise.
    public static function detailsOnlyKeys($tableId, $columns)
    {
        if (!is_array($columns) || !static::hidesDetailsOnly($tableId)) {
            return [];
        }

        $keys = [];
        foreach ($columns as $column) {
            if (static::isDetailsOnly($column) && isset($column['key'])) {
                $keys[] = (string) $column['key'];
            }
        }

        return $keys;
    }

    // The "Show in" option reaches the browser only while row details are on.
    public static function clientColumns($columns, $tableId)
    {
        if (!is_array($columns) || static::config($tableId)) {
            return $columns;
        }

        return array_map(function ($column) {
            if (is_array($column)) {
                unset($column[self::DISPLAY_KEY]);
            }

            return $column;
        }, $columns);
    }

    public static function context($tableId, $columns)
    {
        $config = static::config($tableId);
        if (!$config && !static::failsClosed($tableId)) {
            return null;
        }

        $hidden = [];
        foreach ((array) $columns as $column) {
            if (static::isDetailsOnly($column) && isset($column['key'])) {
                $hidden[$column['key']] = true;
            }
        }

        $link = !empty($config['link_column']) && !empty($config['url_template']) ? $config : null;

        if (!$hidden && !$link) {
            return null;
        }

        return [
            'hidden' => $hidden,
            'link'   => $link,
        ];
    }

    /**
     * @param array|null $source Row values before shortcodes ran, for the slug
     */
    public static function applyToRow(array $row, $rowId, $context, $source = null)
    {
        if (!$context) {
            return $row;
        }

        $link  = $context['link'];
        $rowId = absint($rowId);

        // Before "Details only" values are dropped: the slug column may be one of them.
        if ($link && $rowId) {
            $slug = static::slug(is_array($source) ? $source : $row, Arr::get($link, 'slug_column'));

            $row[self::URL_KEY] = esc_url_raw(str_replace(['{slug}', '{row_id}'], [$slug, (string) $rowId], $link['url_template']));
        }

        if ($context['hidden']) {
            $row = array_diff_key($row, $context['hidden']);
        }

        return $row;
    }

    // URL slug from a column value, with a trailing dash; empty when there is none.
    protected static function slug(array $row, $column)
    {
        if (!$column || !isset($row[$column]) || !is_scalar($row[$column])) {
            return '';
        }

        $slug = sanitize_title(wp_strip_all_tags(html_entity_decode((string) $row[$column], ENT_QUOTES)));

        return $slug !== '' ? $slug . '-' : '';
    }

    public static function applyToRows(array $rows, $context, $idKey = '___id___')
    {
        if (!$context) {
            return $rows;
        }

        foreach ($rows as $index => $row) {
            if (is_array($row)) {
                $rows[$index] = static::applyToRow($row, Arr::get($row, $idKey), $context);
            }
        }

        return $rows;
    }
}
