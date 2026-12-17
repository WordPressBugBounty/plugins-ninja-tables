<?php

namespace NinjaTables\App\Modules\DataTables\Handlers;

defined('ABSPATH') || exit;

use NinjaTables\App\Modules\DataTables\Database\DynamicTableManager;
use NinjaTables\App\Modules\DataTables\Models\DynamicRow;
use NinjaTables\App\Services\Render\DataTablesProviderRows;
use NinjaTables\App\Services\Render\DataTablesRenderer;
use NinjaTables\App\Services\Render\DataTablesRowFormatter;
use NinjaTables\App\Services\Render\LoggedInOnly;
use NinjaTables\App\Services\Render\PublicRowWindow;
use NinjaTables\App\Services\Render\RowDetails;
use NinjaTables\App\Services\Table\Engine;
use NinjaTables\Framework\Support\Arr;

/**
 * Public (logged-in and anonymous) AJAX endpoints backing server-side DataTables.
 */
class AjaxHandler
{
    public function register()
    {
        add_action('wp_ajax_ninja_tables_dt_public', [$this, 'handleAjax']);
        add_action('wp_ajax_nopriv_ninja_tables_dt_public', [$this, 'handleAjax']);
        add_action('wp_ajax_ninja_tables_dt_filter_options', [$this, 'handleFilterOptions']);
        add_action('wp_ajax_nopriv_ninja_tables_dt_filter_options', [$this, 'handleFilterOptions']);
        add_action('wp_ajax_ninja_tables_dt_provider_rows', [$this, 'handleProviderRows']);
        add_action('wp_ajax_nopriv_ninja_tables_dt_provider_rows', [$this, 'handleProviderRows']);
    }

    /**
     * AJAX: the full row set of a provider-backed (Fluent Forms, …) DataTables table,
     * paged/searched/sorted in the browser. Same public-read policy as handleAjax().
     */
    public function handleProviderRows()
    {
        $request = ninjaTablesRequest();
        $tableId = intval(Arr::get($request, 'table_id', 0));

        $post = $tableId ? get_post($tableId) : null;
        if (!$post || $post->post_type !== 'ninja-table' || $post->post_status !== 'publish') {
            wp_send_json([]);
        }

        if (LoggedInOnly::blocks($request, $tableId)) {
            wp_send_json([]);
        }

        // Default tables are served by handleAjax(); only allow-listed providers here.
        if (!Engine::rendersFromProvider($tableId)) {
            wp_send_json([]);
        }

        try {
            $settings = ninja_table_get_table_settings($tableId, 'public');
            $settings = is_array($settings) ? $settings : [];

            $lockedFilters = DataTablesRowFormatter::getVerifiedLockedFilters($request);

            // Review tables: FooTable ones render their rows into the page with the shortcode
            // sf_* filter applied and never use this feed. DataTables ones get rows only with
            // the renderer's table-bound signature, so the sf_* filter can't be dropped or swapped.
            if (ninja_table_get_data_provider($tableId) === 'wp_woo_reviews') {
                $lockedFilters = Arr::get($settings, 'library') === Engine::DATATABLES
                    ? DataTablesRowFormatter::getSignedProviderRowsFilters($request, $tableId)
                    : null;
                if ($lockedFilters === null) {
                    wp_send_json([]);
                }
            }

            // The shortcode's skip/limit window is trusted only with the renderer's signature.
            $skip  = intval(Arr::get($request, 'skip_rows', 0));
            $limit = intval(Arr::get($request, 'limit_rows', 0));
            if (($skip || $limit) && PublicRowWindow::isSigned($request, $tableId, $skip, $limit)) {
                $settings['skip_rows']  = max(0, $skip);
                $settings['limit_rows'] = $limit;
            }

            $rows = DataTablesProviderRows::get(
                $tableId,
                $settings,
                $lockedFilters,
                DataTablesRowFormatter::getVerifiedProviderScope($request, $tableId)
            );

            wp_send_json($rows);
        } catch (\Throwable $e) {
            wp_send_json([]);
        }
    }

    public function handleAjax()
    {
        $request = ninjaTablesRequest();

        $tableId = intval(Arr::get($request, 'table_id', 0));
        $draw    = intval(Arr::get($request, 'draw', 1));

        $emptyResponse = [
            'draw'            => $draw,
            'recordsTotal'    => 0,
            'recordsFiltered' => 0,
            'data'            => [],
        ];

        if (!$tableId) {
            wp_send_json($emptyResponse);
        }

        $post = get_post($tableId);
        if (!$post || $post->post_type !== 'ninja-table' || $post->post_status !== 'publish') {
            wp_send_json($emptyResponse);
        }

        if (LoggedInOnly::blocks($request, $tableId)) {
            wp_send_json($emptyResponse);
        }

        try {
            $start  = max(0, intval(Arr::get($request, 'start', 0)));
            $length = intval(Arr::get($request, 'length', 20));
            $maxAll = apply_filters('ninja_tables_dt_max_length_all', 10000);

            // DataTables sends length=-1 when paging is disabled (meaning "all rows")
            if ($length < 1) {
                $length = $maxAll;
            } elseif ($length > $maxAll) {
                $length = min($length, $this->maxLength($tableId, $maxAll));
            }

            $search = substr(sanitize_text_field(Arr::get($request, 'search.value', '')), 0, 200);

            $customFilters = [];
            $ninjaFilters  = Arr::get($request, 'ninja_filters', '');
            if (!empty($ninjaFilters)) {
                $rawFilters = json_decode(wp_unslash($ninjaFilters), true);
                if (is_array($rawFilters)) {
                    $customFilters = $rawFilters;
                }
            }

            // Shortcode-locked sf_* filter: verified from its signature, never trusted
            // raw from the client. Restricts the whole dataset, so it also drives
            // recordsTotal (the "unfiltered" universe for this shortcode instance).
            $lockedFilters = DataTablesRowFormatter::getVerifiedLockedFilters($request);

            $orderDirRaw = strtoupper(sanitize_text_field(Arr::get($request, 'order.0.dir', 'asc')));
            $orderDir    = ($orderDirRaw === 'DESC') ? 'DESC' : 'ASC';

            $tableColumns = ninja_table_get_table_columns($tableId, 'public');
            if (!$tableColumns) {
                wp_send_json($emptyResponse);
            }

            $rowDetails = RowDetails::context($tableId, $tableColumns);

            // Same columns as the browser, so order indexes match.
            $visibleColumns = array_values(array_filter(RowDetails::publicColumns($tableColumns, $tableId), function ($col) {
                return Arr::get($col, 'breakpoints') !== 'hidden';
            }));

            $orderByColumn = self::orderColumn($request, 0, $visibleColumns, 0) ?: DynamicTableManager::COL_POSITION;

            // Row Grouping sends the group column first and the visitor's sort second.
            $thenByColumn = null;
            $thenDir      = 'ASC';
            $groupBy      = self::requestedGroup($request, $tableId, RowDetails::publicColumns($tableColumns, $tableId));
            if ($groupBy !== '') {
                // The group column always comes first, even when visitors can't sort by it.
                $orderByColumn = $groupBy;
                $orderDir      = 'ASC';
                $thenByColumn  = self::orderColumn($request, 1, $visibleColumns);
                $thenDir      = strtoupper(sanitize_text_field(Arr::get($request, 'order.1.dir', 'asc'))) === 'DESC' ? 'DESC' : 'ASC';
                if (!$thenByColumn) {
                    // No sort of its own (manual order): rows keep the table's order within a group.
                    $thenByColumn = DynamicTableManager::COL_POSITION;
                    $thenDir      = 'ASC';
                }
            }

            $dynamicRow = new DynamicRow($tableId);

            if (!$dynamicRow->tableExists()) {
                wp_send_json($emptyResponse);
            }

            // "Details only" values stay out of the visitor's search and filters.
            $dynamicRow->hideColumns(RowDetails::detailsOnlyKeys($tableId, $tableColumns))
                ->allowFilterColumns(array_column($tableColumns, 'key'));
            $customFilters = $dynamicRow->withoutHiddenColumns($customFilters);
            $allFilters    = array_merge($lockedFilters, $customFilters);

            // "Search in" picker: column keys the visitor ticked. Only matched against the
            // table's own filterable columns inside DynamicRow; anything else is ignored.
            $searchIn = Arr::get($request, 'search_in', '');
            if (is_string($searchIn) && $searchIn !== '') {
                $searchInKeys = array_slice(array_filter(array_map('sanitize_text_field', explode(',', $searchIn))), 0, 100);
                $dynamicRow->setSearchColumns($searchInKeys);
            }

            // A table set to "own data only" must scope the public feed to the
            // viewer's rows; the DataTables client never sends own_only, so the
            // decision is made entirely server-side (Pro answers the filter).
            // Scopes the counts as well so the pager stays consistent.
            if ((bool) apply_filters('ninja_tables_public_force_own_only', false, $tableId)) {
                $viewerId = get_current_user_id();
                $dynamicRow->restrictToOwner($viewerId > 0 ? $viewerId : -1);
            }

            $recordsTotal    = !empty($lockedFilters)
                ? $dynamicRow->count(null, $lockedFilters)
                : $dynamicRow->count();
            // recordsTotal already reflects the locked filters, so only run a second
            // count when the user narrowed further via search or a custom filter.
            $recordsFiltered = ($search || !empty($customFilters))
                ? $dynamicRow->count($search, $allFilters)
                : $recordsTotal;

            $page    = ($start / max($length, 1)) + 1;
            $orderBy = $dynamicRow->getTableManager()->sanitizeColumnName($orderByColumn);
            $thenBy  = $thenByColumn ? $dynamicRow->getTableManager()->sanitizeColumnName($thenByColumn) : null;
            $rows    = $dynamicRow->getAll($length, $page, $orderBy, $orderDir, $search ?: null, $allFilters, $thenBy, $thenDir);

            // Row Grouping: each row's group and how many matching rows (on any page) it holds.
            $groups = ['keys' => [], 'counts' => []];
            if ($groupBy !== '') {
                $rowIds = array_map(function ($row) {
                    return $row->{DynamicTableManager::COL_ID};
                }, $rows);
                $groups = $dynamicRow->groupsOf($groupBy, $rowIds, $search ?: null, $allFilters);
            }

            $columnTypeMap = DataTablesRowFormatter::buildColumnTypeMap($tableColumns);

            $data            = [];
            $counter         = $start;
            $executeShortcodes = ninja_tables_provider_executes_shortcodes($tableId);
            foreach ($rows as $row) {
                $mapped  = $dynamicRow->mapRowToUserKeys($row);
                $rowData = Arr::get($mapped, 'values', []);

                $shortcodesRendered = false;
                if ($executeShortcodes) {
                    $rowData = DataTablesRowFormatter::renderShortcodesInRowValues($rowData, $columnTypeMap);
                    $shortcodesRendered = true;
                }

                $rowData = DataTablesRowFormatter::escapeRowValues($rowData, $columnTypeMap, $shortcodesRendered);

                $colId = DynamicTableManager::COL_ID;
                $rowData = RowDetails::applyToRow($rowData, $row->{$colId}, $rowDetails, Arr::get($mapped, 'values', []));
                $rowData['DT_RowClass'] = 'ninja_table_row_' . $counter . ' nt_row_id_' . $row->{$colId};

                if (!empty(Arr::get($mapped, 'settings', []))) {
                    $rowData['___row_settings___'] = Arr::get($mapped, 'settings', []);
                }

                if ($groupBy !== '') {
                    $rowData['___group_key___'] = (string) Arr::get($groups['keys'], (int) $row->{$colId}, '');
                }

                $data[] = $rowData;
                $counter++;
            }

            $response = [
                'draw'            => $draw,
                'recordsTotal'    => $recordsTotal,
                'recordsFiltered' => $recordsFiltered,
                'data'            => $data,
            ];

            if ($groupBy !== '') {
                $response['nt_group_counts'] = (object) $groups['counts'];
            }

            // Totals Row: totals over every matching row, not just this page.
            $totals = self::requestedTotals($request, $tableId, RowDetails::publicColumns($tableColumns, $tableId));
            if ($totals) {
                $aggregate = $dynamicRow->aggregate($totals, $search ?: null, $allFilters);
                $response['nt_totals']          = $aggregate['totals'];
                $response['nt_totals_decimals'] = $aggregate['decimals'];
            }

            wp_send_json($response);
        } catch (\Throwable $e) {
            wp_send_json($emptyResponse);
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
    }

    /**
     * The totals for this request: the saved Totals Row settings. A table admin's request
     * may carry its own choice (nt_totals) so the editor preview shows unsaved changes;
     * either way totalsConfig() keeps only Numeric, visible columns, known functions, and Pro.
     *
     * @param array $request
     * @param int   $tableId
     * @param array $columns the table's public columns
     * @return array column key => function
     */
    public static function requestedTotals($request, $tableId, $columns)
    {
        $settings = ninja_table_get_table_settings($tableId, 'public');
        $settings = is_array($settings) ? $settings : [];

        $sent = Arr::get($request, 'nt_totals');
        if (is_string($sent) && $sent !== '' && ninja_table_admin_role()) {
            $choice = json_decode(wp_unslash($sent), true);
            if (is_array($choice)) {
                $settings['totals_row']     = 'yes';
                $settings['totals_columns'] = $choice;
            }
        }

        return DataTablesRenderer::totalsConfig($settings, $columns);
    }

    /**
     * The column key the request orders by at position $i (DataTables' order[$i]), when it is a
     * visible, sortable column of the table; null otherwise.
     *
     * @param array $request
     * @param int   $i
     * @param array $visibleColumns the columns the browser shows, in the same order
     * @param int|null $default     the column index used when the request sends no order[$i]
     * @return string|null
     */
    protected static function orderColumn($request, $i, $visibleColumns, $default = null)
    {
        $idx = Arr::get($request, "order.{$i}.column", $default);
        if ($idx === null || $idx === '') {
            return null;
        }
        $idx  = intval($idx);
        $name = sanitize_text_field(Arr::get($request, "columns.{$idx}.name", ''));

        if ($name) {
            if ($name === '____editing____' || $name === '____responsive_toggle____') {
                return null;
            }
            foreach ($visibleColumns as $col) {
                if (Arr::get($col, 'key') === $name) {
                    return Arr::get($col, 'unsortable') !== 'yes' ? $name : null;
                }
            }

            return null;
        }

        if (isset($visibleColumns[$idx]) && Arr::get($visibleColumns[$idx], 'unsortable') !== 'yes') {
            return Arr::get($visibleColumns[$idx], 'key');
        }

        return null;
    }

    /**
     * The column this request groups rows by: the saved Row Grouping settings. A table admin's
     * request may carry its own choice (nt_group, '' for off) so the editor preview shows unsaved changes;
     * either way groupingConfig() keeps only a visible column of the table, and Pro.
     *
     * @param array $request
     * @param int   $tableId
     * @param array $columns the table's public columns
     * @return string the column key, or '' when rows are not grouped
     */
    public static function requestedGroup($request, $tableId, $columns)
    {
        $settings = ninja_table_get_table_settings($tableId, 'public');
        $settings = is_array($settings) ? $settings : [];

        $sent = Arr::get($request, 'nt_group');
        if (is_string($sent) && ninja_table_admin_role()) {
            $settings['row_grouping'] = $sent !== '' ? 'yes' : 'no';
            $settings['group_by']     = sanitize_text_field(wp_unslash($sent));
        }

        return DataTablesRenderer::groupingConfig($settings, $columns);
    }

    /**
     * AJAX: distinct values for the requested dynamic-data filter columns, narrowed by
     * the active custom filters. Lets server-side (ajax_table) tables build full
     * dynamic-select option lists that the client cannot derive from a single page.
     */
    public function handleFilterOptions()
    {
        $request = ninjaTablesRequest();
        $tableId = intval(Arr::get($request, 'table_id', 0));

        if (!$tableId) {
            wp_send_json(['options' => []]);
        }

        $post = get_post($tableId);
        if (!$post || $post->post_type !== 'ninja-table' || $post->post_status !== 'publish') {
            wp_send_json(['options' => []]);
        }

        if (LoggedInOnly::blocks($request, $tableId)) {
            wp_send_json(['options' => []]);
        }

        try {
            $columns = Arr::get($request, 'columns', []);
            if (is_string($columns)) {
                $columns = json_decode(wp_unslash($columns), true);
            }
            $columns = is_array($columns) ? array_slice(array_values(array_filter($columns)), 0, 20) : [];

            // Only serve columns actually configured as dynamic-data select filters for this table.
            $allowedColumns = [];
            $savedFilters   = get_post_meta($tableId, '_ninja_table_custom_filters', true);
            if (is_array($savedFilters)) {
                foreach ($savedFilters as $savedFilter) {
                    if (
                        is_array($savedFilter)
                        && Arr::get($savedFilter, 'type') === 'select'
                        && Arr::get($savedFilter, 'select_value_type') === 'dynamic_data'
                        && Arr::get($savedFilter, 'dynamic_select_column')
                    ) {
                        $allowedColumns[] = Arr::get($savedFilter, 'dynamic_select_column');
                    }
                }
            }
            // "Details only" values stay out of the options, the search and the visitor's filters.
            $publicColumns  = ninja_table_get_table_columns($tableId, 'public');
            $hiddenColumns  = RowDetails::detailsOnlyKeys($tableId, $publicColumns);
            $allowedColumns = array_diff($allowedColumns, $hiddenColumns);
            $dynamicRow     = (new DynamicRow($tableId))->hideColumns($hiddenColumns)
                ->allowFilterColumns(array_column((array) $publicColumns, 'key'));

            // Deduplicate so a request repeating one column can't force repeated
            // identical DISTINCT scans (and can't vary the cache key by ordering).
            $columns = array_values(array_unique(array_intersect($columns, $allowedColumns)));

            $search = substr(sanitize_text_field(Arr::get($request, 'search', '')), 0, 200);

            $customFilters = [];
            $ninjaFilters  = Arr::get($request, 'ninja_filters', '');
            if (!empty($ninjaFilters)) {
                $decoded = json_decode(wp_unslash($ninjaFilters), true);
                if (is_array($decoded)) {
                    $customFilters = $dynamicRow->withoutHiddenColumns($decoded);
                }
            }

            // Whether the caller supplied filters of their own (before we add the
            // server-derived locked filter) decides cacheability below.
            $hasUserFilters = !empty($customFilters);

            // Keep option lists inside the shortcode-locked (sf_*) subset.
            $lockedFilters = DataTablesRowFormatter::getVerifiedLockedFilters($request);
            if (!empty($lockedFilters)) {
                $customFilters = array_merge($lockedFilters, $customFilters);
            }

            // Cache ONLY the canonical, high-reuse state — empty search and no
            // user-supplied filters (the initial/reset set every visitor requests) —
            // so an unauthenticated caller can't force unbounded transient writes by
            // varying search/ninja_filters. Columns are sorted so equivalent sets share
            // one key. Short, filterable TTL; set the filter to 0 to disable caching.
            sort($columns);
            $cacheTtl    = (int) apply_filters('ninja_tables_dt_filter_options_cache_ttl', 5 * MINUTE_IN_SECONDS, $tableId);
            $isCanonical = ($search === '' && !$hasUserFilters);
            // The version is bumped by ninjaTablesClearTableDataCache() on every
            // mutation, so a row edit changes the key and the stale options list
            // is never re-read (FIX-PLAN #6).
            $cacheVersion = (int) get_post_meta($tableId, '_nt_dt_fopts_version', true);
            // "Own data only" tables must scope options to the viewer's rows, the same
            // as handleAjax(). Their options differ per viewer, so they are never cached.
            $ownOnly     = (bool) apply_filters('ninja_tables_public_force_own_only', false, $tableId);
            $cacheKey    = ($cacheTtl > 0 && $isCanonical && !$ownOnly)
                ? 'nt_dt_fopts_' . md5($tableId . '|' . $cacheVersion . '|' . wp_json_encode($lockedFilters) . '|' . implode(',', $columns))
                : '';
            if ($cacheKey) {
                $cached = get_transient($cacheKey);
                if (is_array($cached)) {
                    wp_send_json(['options' => $cached]);
                }
            }

            if (!$dynamicRow->tableExists()) {
                wp_send_json(['options' => []]);
            }

            if ($ownOnly) {
                $viewerId = get_current_user_id();
                $dynamicRow->restrictToOwner($viewerId > 0 ? $viewerId : -1);
            }

            $options = [];
            foreach ($columns as $col) {
                $col = sanitize_text_field($col);
                $options[$col] = $dynamicRow->getDistinctValues($col, $search ?: null, $customFilters);
            }

            if ($cacheKey) {
                set_transient($cacheKey, $options, $cacheTtl);
            }

            wp_send_json(['options' => $options]);
        } catch (\Throwable $e) {
            wp_send_json(['options' => []]);
        }
    }

    /**
     * Largest page a visitor may request: the "all rows" bound, or a size the table's
     * length menu offers when that is larger (same sizes as DataTablesRenderer::pageSizes()).
     */
    protected function maxLength($tableId, $maxAll)
    {
        $settings = ninja_table_get_table_settings($tableId, 'public');
        $raw      = Arr::get($settings, 'paze_sizes', '');
        $sizes    = is_string($raw) && $raw !== '' ? array_filter(array_map('intval', explode(',', $raw))) : [];

        if (!$sizes) {
            $sizes = [10, 20, 50, 100];
        }

        $sizes[] = intval(Arr::get($settings, 'perPage', 20));
        $sizes[] = intval($maxAll);

        return max($sizes);
    }
}
