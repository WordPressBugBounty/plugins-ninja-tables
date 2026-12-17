<?php

namespace NinjaTables\App\Models;

use NinjaTables\Framework\Foundation\App;
use NinjaTables\Framework\Support\Arr;
use NinjaTables\App\Modules\DataTables\Database\DynamicTableManager;
use NinjaTables\App\Services\Table\Engine;
use NinjaTables\App\Support\TableSettings;

class Post extends Model
{
    private static $cptName = 'ninja-table';
    protected $table = 'posts';

    // Tabs on the Tables list. "connected" is every live data provider.
    const SOURCE_FILTERS = ['default', 'connected', 'drag_and_drop'];
    const ENGINE_FILTERS = ['footable', 'datatables'];

    public static function getPosts($args)
    {
        // The list can be sorted by when a table was made, not only by id
        // and title. The allowlist is what keeps this safe from the query.
        $orderByes = ['ID', 'post_title', 'post_date'];
        $orderBy   = Arr::get($args, 'orderby', 'ID');
        $postStatus = Arr::get($args, 'post_status', 'publish');
        $orderBy   = in_array($orderBy, $orderByes) ? $orderBy : 'ID';

        $posts = Post::where('post_type', self::$cptName)
                     ->where('post_status', $postStatus)
                     ->where(function ($query) use ($args) {
                         $search = isset($args['s']) ? trim((string) $args['s']) : '';
                         if ($search === '') {
                             return;
                         }
                         $tableId = self::searchedTableId($search);
                         // "#12" and a pasted shortcode name one table; a bare 12 may also be in a title
                         if ($tableId && !ctype_digit($search)) {
                             $query->where('ID', $tableId);
                             return;
                         }
                         if ($tableId) {
                             $query->orWhere('ID', $tableId);
                         }
                         $query->orWhere('post_title', 'like', '%' . $search . '%')
                               ->orWhere('post_content', 'like', '%' . $search . '%');
                     });

        $source = Arr::get($args, 'source');
        if ($source === 'drag_and_drop') {
            $posts->whereIn('ID', self::idsOrNone(self::providerIds(['drag_and_drop'])));
        } elseif ($source === 'connected') {
            $posts->whereIn('ID', self::idsOrNone(self::providerIds(['default', 'drag_and_drop'], true)));
        } elseif ($source === 'default') {
            // No provider meta at all also means a default table
            $other = self::providerIds(['default'], true);
            if ($other) {
                $posts->whereNotIn('ID', $other);
            }
        }

        $engine = Arr::get($args, 'engine');
        if (in_array($engine, self::ENGINE_FILTERS, true)) {
            $dataTables = self::dataTablesIds();
            if ($engine === 'datatables') {
                $posts->whereIn('ID', self::idsOrNone($dataTables));
            } elseif ($dataTables) {
                $posts->whereNotIn('ID', $dataTables);
            }
        }

        $total = $posts->count();
        $orderByType = Arr::get($args, 'order');
        $orderByType = in_array(strtoupper($orderByType), ['ASC', 'DESC']) ? $orderByType : 'DESC';

        $posts = $posts->orderBy($orderBy, $orderByType)
                       ->skip($args['offset'])
                       ->take($args['posts_per_page'])
                       ->get();

        return [
            'total' => $total,
            'data'  => $posts,
        ];
    }

    /**
     * Table counts per source tab for one post status, plus the trash count,
     * for the Tables list header. Independent of search and engine filters.
     */
    public static function sourceCounts($postStatus = 'publish')
    {
        global $wpdb;

        $rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery
            $wpdb->prepare(
                "SELECT pm.meta_value AS provider, COUNT(DISTINCT p.ID) AS total
                 FROM {$wpdb->posts} p
                 LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
                 WHERE p.post_type = %s AND p.post_status = %s
                 GROUP BY pm.meta_value",
                '_ninja_tables_data_provider',
                self::$cptName,
                $postStatus
            )
        );

        $counts = ['all' => 0, 'default' => 0, 'connected' => 0, 'drag_and_drop' => 0];
        foreach ((array)$rows as $row) {
            $total = (int)$row->total;
            $counts['all'] += $total;
            if (!$row->provider || $row->provider === 'default') {
                $counts['default'] += $total;
            } elseif ($row->provider === 'drag_and_drop') {
                $counts['drag_and_drop'] += $total;
            } else {
                $counts['connected'] += $total;
            }
        }

        $statusCounts = wp_count_posts(self::$cptName);
        $counts['trash'] = isset($statusCounts->trash) ? (int)$statusCounts->trash : 0;

        return $counts;
    }

    /**
     * Ids of tables whose data provider is (or, with $exclude, is not) one of $providers.
     */
    private static function providerIds(array $providers, $exclude = false)
    {
        global $wpdb;

        $placeholders = implode(', ', array_fill(0, count($providers), '%s'));
        $operator     = $exclude ? 'NOT IN' : 'IN';

        // $placeholders and $operator are built from constants above, never from input
        return array_map('intval', $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery
            $wpdb->prepare(
                "SELECT DISTINCT post_id FROM {$wpdb->postmeta}
                 WHERE meta_key = %s AND meta_value <> '' AND meta_value {$operator} ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                array_merge(['_ninja_tables_data_provider'], $providers)
            )
        ));
    }

    /**
     * Ids of tables rendered with DataTables. Anything else renders with
     * FooTable (the default when the setting is missing).
     */
    private static function dataTablesIds()
    {
        global $wpdb;

        return array_map('intval', $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery
            $wpdb->prepare(
                "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s",
                '_ninja_table_settings',
                '%' . $wpdb->esc_like('s:7:"library";s:10:"datatables";') . '%'
            )
        ));
    }

    // whereIn() with an empty list must still match nothing
    private static function idsOrNone(array $ids)
    {
        return $ids ? $ids : [0];
    }

    public static function getTables($perPage, $currentPage, $tables, $total = 0)
    {
        // Resolved once for the whole page of tables, not once per row.
        $usageMap = \NinjaTables\App\Services\TableUsage::map();

        foreach ($tables as $table) {
            $usedOn = isset($usageMap[$table->ID]) ? $usageMap[$table->ID] : [];
            $table->used_on       = $usedOn;
            $table->used_on_count = count($usedOn);

            $provider = get_post_meta($table->ID, '_ninja_tables_data_provider', true);
            if ($provider === 'drag_and_drop') {
                $table->preview_url = site_url('?ninjatable_builder_preview=' . $table->ID);
            } else {
                $table->preview_url = site_url('?ninjatable_preview=' . $table->ID);
            }
            $dataSourceType        = ninja_table_get_data_provider($table->ID);
            $table->dataSourceType = $dataSourceType;
            $tableSettings         = ninja_table_get_table_settings($table->ID, 'admin');
            $table->tableType      = Arr::get($tableSettings, 'library', 'footable');
            if ($dataSourceType == 'fluent-form') {
                $fluentFormFormId = get_post_meta($table->ID, '_ninja_tables_data_provider_ff_form_id', true);
                if ($fluentFormFormId) {
                    $table->fluentfrom_url = admin_url(
                        'admin.php?page=fluent_forms&route=entries&form_id=' . $fluentFormFormId
                    );
                }
            } elseif ($dataSourceType == 'csv' || $dataSourceType == 'google-csv') {
                $table->remoteURL = get_post_meta($table->ID, '_ninja_tables_data_provider_url', true);
            }
        }

        $lastPage = ceil($total / $perPage);

        return [
            'total'        => intval($total),
            'per_page'     => $perPage,
            'current_page' => $currentPage,
            'last_page'    => ($lastPage) ? $lastPage : 1,
            'data'         => $tables,
        ];
    }

    public static function saveTable($attributes, $postId = null)
    {
        if ( ! $postId) {
            $postId = wp_insert_post($attributes);
        } else {
            $attributes['ID'] = $postId;
            wp_update_post($attributes);
        }
        update_post_meta($postId, '_last_edited_by', get_current_user_id());
        update_post_meta($postId, '_last_edited_time', gmdate('Y-m-d H:i:s'));

        return $postId;
    }

    public static function destroyTable($tableId)
    {
        wp_delete_post($tableId, true);

        NinjaTableItem::where('table_id', $tableId)->delete();
    }

    public static function makeDuplicate($oldPostId, $newPostId)
    {
        global $wpdb;
        $oldPostId = (int)$oldPostId;
        $newPostId = (int)$newPostId;

        // Duplicate table settings. Caches belong to the source table (same list the
        // exporter skips); the copy builds its own on first render.
        $cacheMetaKeys = [
            '_ninja_table_cache_object',
            '_ninja_table_cache_html',
            '_external_cached_data',
            '_last_external_cached_time',
            '__ninja_cached_table_html',
            '__ninja_cached_table_html_policy',
            '__last_ninja_table_last_cached_time',
            // Set by the source table's logged_in_only embeds; the copy is marked by its own.
            \NinjaTables\App\Services\Render\LoggedInOnly::META,
        ];
        $postMetas = get_post_meta($oldPostId);

        foreach ($postMetas as $metaKey => $metaValue) {
            if (in_array($metaKey, $cacheMetaKeys, true)) {
                continue;
            }
            update_post_meta($newPostId, $metaKey, maybe_unserialize($metaValue[0]));
        }

        // DataTables keeps its rows in a per-table table, not in ninja_table_items.
        if (Engine::isDataTables($oldPostId)) {
            static::duplicateDynamicRows($oldPostId, $newPostId);
        }

        // Duplicate table rows.
        $itemsTable = $wpdb->prefix . esc_sql(ninja_tables_db_table_name());

        // Only the table name is interpolated (prefix + fixed name, esc_sql'd); %i needs WP 6.2.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $copied = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery
            $wpdb->prepare(
                "INSERT INTO {$itemsTable} (`position`, `table_id`, `owner_id`, `settings`, `attribute`, `value`, `created_at`, `updated_at`)
                 SELECT `position`, %d, `owner_id`, `settings`, `attribute`, `value`, `created_at`, `updated_at` FROM {$itemsTable}
                 WHERE `table_id` = %d",
                $newPostId,
                $oldPostId
            )
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ($copied === false) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal; the controller replies with its own message
            throw new \RuntimeException('Could not copy the table rows: ' . $wpdb->last_error);
        }
    }

    /**
     * Copy a DataTables table's own row table (same columns and indexes) with all rows.
     * Nothing to copy when the source never got one (columns not saved yet).
     */
    protected static function duplicateDynamicRows($oldPostId, $newPostId)
    {
        global $wpdb;

        $source = new DynamicTableManager($oldPostId);
        if (!$source->tableExists()) {
            return;
        }
        $target = new DynamicTableManager($newPostId);
        $from   = $source->getTableName();
        $to     = $target->getTableName();

        // Both names are the prefix + a fixed name + an int id; %i needs WP 6.2.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
        // Each step is checked: DDL can't be rolled back, so the caller removes the copy on failure.
        if (!$target->tableExists() && $wpdb->query("CREATE TABLE `{$to}` LIKE `{$from}`") === false) {
            $failed = 'Could not create the row table for the copy: ' . $wpdb->last_error;
        } elseif ($wpdb->query("INSERT INTO `{$to}` SELECT * FROM `{$from}`") === false) {
            $failed = 'Could not copy the table rows: ' . $wpdb->last_error;
        }
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

        if (isset($failed)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal; the controller replies with its own message
            throw new \RuntimeException($failed);
        }
    }

    /**
     * The table ID a Tables list search names: "#12", a shortcode such as
     * [ninja_tables id="12"] or [ninja_table_builder id="12"], or a bare 12. 0 if none.
     */
    private static function searchedTableId($search)
    {
        if (preg_match('/^#\s*(\d+)$/', $search, $match)) {
            return (int) $match[1];
        }
        // Only the table shortcodes the list shows, and only their own id attribute
        $tags = [apply_filters('ninja_tables_shortcode_base', 'ninja_tables'), 'ninja_table_builder'];
        if (preg_match('/^\[([a-z_]+)(\s[^\]]*)?\]?$/i', $search, $match)) {
            if (!in_array(strtolower($match[1]), $tags, true)) {
                return 0;
            }
            // Quotes may arrive slashed
            $atts = shortcode_parse_atts(trim(stripslashes(isset($match[2]) ? $match[2] : '')));
            $id   = is_array($atts) && isset($atts['id']) ? (string) $atts['id'] : '';
            return ctype_digit($id) ? (int) $id : 0;
        }
        return ctype_digit($search) ? (int) $search : 0;
    }

    /**
     * Row Details column layout: sets details_display on a column list (stored or about to be saved).
     * Unknown keys and values are ignored. A layout that leaves no shown column in the table is refused:
     * visitors open row details from the table.
     *
     * @param array $columns
     * @param mixed $modes column key => '' | 'table' | 'details'
     * @return array [columns, changed, error message or null]
     */
    public static function applyColumnDisplay(array $columns, $modes)
    {
        if (!is_array($modes) || !$modes) {
            return [$columns, false, null];
        }

        $changed = false;
        foreach ($columns as $index => $column) {
            $key = is_array($column) && isset($column['key']) ? (string) $column['key'] : '';
            if ($key === '' || !array_key_exists($key, $modes) || !in_array($modes[$key], ['', 'table', 'details'], true)) {
                continue;
            }
            $columns[$index]['details_display'] = $modes[$key];
            $changed = true;
        }

        if (!$changed) {
            return [$columns, false, null];
        }

        $shown = $inTable = 0;
        foreach ($columns as $column) {
            if (!is_array($column) || Arr::get($column, 'breakpoints') === 'hidden') {
                continue;
            }
            $shown++;
            if (Arr::get($column, 'details_display') !== 'details') {
                $inTable++;
            }
        }
        if ($shown && !$inTable) {
            return [$columns, true, __('Keep at least one column in the table.', 'ninja-tables')];
        }

        return [$columns, true, null];
    }

    /**
     * Row Details column layout on the stored columns: only details_display changes, so a layout
     * change never resaves other column settings or runs the column update hooks.
     *
     * @param mixed $modes column key => '' | 'table' | 'details'
     * @return string|null Error message, or null when saved (or nothing applied)
     */
    public static function updateColumnDisplay($tableId, $modes)
    {
        $columns = get_post_meta($tableId, '_ninja_table_columns', true);
        if (!is_array($columns) || ninja_table_get_data_provider($tableId) !== 'default') {
            return null;
        }

        list($columns, $changed, $error) = static::applyColumnDisplay($columns, $modes);
        if ($error || !$changed) {
            return $error;
        }

        // update_post_meta() unslashes; the columns were read unslashed, so a stored backslash must survive.
        update_post_meta($tableId, '_ninja_table_columns', wp_slash($columns));

        return null;
    }

    public static function updatedSettings($tableId, $rawColumns, $tablePreference)
    {
        $tableColumns             = array();
        $formattedTablePreference = array();
        $provider                 = ninja_table_get_data_provider($tableId);

        if (is_array($rawColumns) && empty($rawColumns) && ! $tablePreference) {
                update_post_meta($tableId, '_ninja_table_columns', $tableColumns);
                if ($provider === 'default') {
                    NinjaTableItem::where('table_id', $tableId)->delete();
                }
        } elseif (is_array($rawColumns) && ! empty($rawColumns)) {
            foreach ($rawColumns as $column) {
                if ($provider === 'google-csv' && is_array($column)) {
                    // Sync matches sheet headers by text, so undo wp_kses's "&" -> "&amp;". Decoding
                    // more would turn a saved "&lt;img ...&gt;" into markup. Nested arrays stay as they are.
                    $column = array_map(function ($value) {
                        return is_string($value) ? str_replace('&amp;', '&', $value) : $value;
                    }, $column);
                }
                $tableColumns[] = $column;
            }
            $tableColumns = apply_filters(
                'ninja_table_update_columns_' . ninja_table_get_data_provider($tableId),
                $tableColumns,
                $rawColumns,
                $tableId
            );
            do_action(
                'ninja_table_before_update_columns_' . ninja_table_get_data_provider($tableId),
                $tableColumns,
                $rawColumns,
                $tableId
            );
            do_action('ninja_table_before_update_columns', $tableColumns, $rawColumns, $tableId);
            update_post_meta($tableId, '_ninja_table_columns', $tableColumns);
        }

        if ($tablePreference && is_array($tablePreference)) {
            $tablePreference          = TableSettings::guardShortcodeOptIn($tablePreference, $tableId);
            $formattedTablePreference = ninjaTableNormalize($tablePreference);
            // update_post_meta() unslashes its value; slash it so backslashes are stored as typed
            update_post_meta($tableId, '_ninja_table_settings', wp_slash($formattedTablePreference));
            $formattedTablePreference = get_post_meta($tableId, '_ninja_table_settings', true);
        }

        ninjaTablesClearTableDataCache($tableId);

        update_post_meta($tableId, '_last_edited_by', get_current_user_id());
        update_post_meta($tableId, '_last_edited_time', gmdate('Y-m-d H:i:s'));

        return [
            'message'  => __('Successfully updated configuration.', 'ninja-tables'),
            'columns'  => $tableColumns,
            'settings' => $formattedTablePreference,
        ];
    }
}
