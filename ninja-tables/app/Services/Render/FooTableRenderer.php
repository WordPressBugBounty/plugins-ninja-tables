<?php

namespace NinjaTables\App\Services\Render;

if (!defined('ABSPATH')) {
    exit;
}

use NinjaTables\App\App;
use NinjaTables\App\Helper\Helper;
use NinjaTables\App\Helper\Pro;
use NinjaTables\App\Models\NinjaTableItem;
use NinjaTables\App\Modules\DataProviders\FluentFormProvider;
use NinjaTables\App\Modules\DataProviders\NinjaFooTable;
use NinjaTables\App\Services\Table\Engine;
use NinjaTables\App\Services\TranslationService;
use NinjaTables\App\Services\Vite;
use NinjaTables\Framework\Support\Arr;

/**
 * Frontend renderer for the FooTable engine.
 */
class FooTableRenderer extends AbstractTableRenderer
{
    // Bump when the cached-HTML rendering policy changes so older caches (e.g. built
    // before the shortcode trust fix) are rejected and regenerated instead of served.
    const CACHE_POLICY_VERSION = 4;

    public function render(array $tableArray)
    {
        global $ninja_table_current_rendering_table;

        $instanceName = 'ninja_table_instance_' . count(NinjaFooTable::$tableInstances);
        if (InlineScript::printNow()) {
            // Each Elementor editor render is a separate request whose counter restarts at 0.
            $instanceName .= '_' . wp_rand();
        }
        NinjaFooTable::$tableInstances[] = $instanceName;

        $tableArray['uniqueID']            = 'ninja_table_unique_id_' . wp_rand() . '_' . $tableArray['table_id'];
        $ninja_table_current_rendering_table = $tableArray;

        NinjaFooTable::enqueuePublicCss();

        $tableArray['table_instance_name'] = $instanceName;
        $tableArray                        = $this->prepare($tableArray, 'ninja_table_unique_id_');

        $this->enqueueAssets();
        $this->renderTable($tableArray);
    }

    public function enqueueAssets()
    {
        $assets = App::getInstance()['url.assets'];

        wp_enqueue_script('footable', $assets . 'libs/footable/js/footable.min.js', ['jquery'], '3.1.5', true);
        Vite::enqueueScript('footable_init', 'js/ninja-tables-footable.js', ['footable']);
        // Theme accent colour for filter controls and the date picker (CSS variables on :root).
        ThemeAccent::enqueue();

        $localizeData = [
            'ajax_url'                 => admin_url('admin-ajax.php'),
            'tables'                   => [],
            'ninja_version'            => NINJA_TABLES_VERSION,
            'i18n'                     => TranslationService::getSumoSelectI18n() + TranslationService::getPublicUiI18n(),
            'ninja_table_public_nonce' => wp_create_nonce('ninja_table_public_nonce'),
            'site_url'                 => site_url(),
            'delay'                    => apply_filters('ninja_tables_footable_init_delay', 0),
        ];

        if (Pro::version()) {
            $localizeData['pro_version'] = Pro::version();
        }

        wp_localize_script('footable_init', 'ninja_footables', $localizeData);

        // Pro's bundle extends FooTable (e.g. the "~min:max" range filter), so it must load after FooTable.
        // Only done here so DataTables pages (where 'footable' is never enqueued) don't drop the Pro bundle.
        if (wp_script_is('ninja-tables-pro', 'registered')) {
            $proScript = wp_scripts()->registered['ninja-tables-pro'];
            if (!in_array('footable', $proScript->deps, true)) {
                $proScript->deps[] = 'footable';
            }
        }
    }

    protected function renderTable(array $tableArray)
    {
        $columns  = Arr::get($tableArray, 'columns', []);
        $settings = Arr::get($tableArray, 'settings', []);
        $table    = Arr::get($tableArray, 'table');
        $table_id = Arr::get($tableArray, 'table_id');

        if (!count($columns)) {
            return;
        }

        $renderType        = Arr::get($settings, 'render_type', 'ajax_table');
        $default_filter    = Arr::get($tableArray, 'default_filter');
        $instanceName      = $tableArray['table_instance_name'];
        $customCss         = [];

        $formatted_columns = ColumnFormatter::format($columns, $settings, $tableArray, function ($fc, $column, $index) use (&$customCss) {
            $cssColumnName             = 'ninja_column_' . $index;
            $customCss[$cssColumnName] = [];
            if ($columnWidth = Arr::get($column, 'width')) {
                $customCss[$cssColumnName]['width'] = $columnWidth . Arr::get($column, 'maxWidthUnit', 'px');
            }

            return $fc;
        });
        $formatted_columns = RowDetails::clientColumns($formatted_columns, $table_id);

        $pagingSettings = RenderConfig::paging($settings);

        // The filter shortcode filters in the browser, so a row limit cannot be applied while
        // fetching; the rows are fetched unlimited and the limit becomes the page size instead.
        $limitRows     = intval(Arr::get($settings, 'limit_rows', 0));
        $deferRowLimit = $limitRows && !empty($default_filter);

        if ($deferRowLimit) {
            $pagingSettings         = $limitRows;
            $settings['show_pager'] = false;
            $settings['limit_rows'] = 0;
            $settings['skip_rows']  = 0;
        }

        $enableSearch = Arr::get($settings, 'enable_search', false);

        $configSettings = [
            'filtering'             => $enableSearch,
            'togglePosition'        => Arr::get($settings, 'togglePosition', 'first'),
            'paging'                => $pagingSettings,
            'pager'                 => (bool)Arr::get($settings, 'show_pager'),
            'page_sizes'            => explode(',', Arr::get($settings, 'paze_sizes', '10,20,50,100')),
            'sorting'               => true,
            'default_sorting'       => RenderConfig::defaultSorting($settings),
            'defualt_filter'        => isset($default_filter) ? $default_filter : false,
            'defualt_filter_column' => Arr::get($settings, 'filter_column'),
            'expandFirst'           => Arr::get($settings, 'expand_type') == 'expandFirst',
            'expandAll'             => Arr::get($settings, 'expand_type') == 'expandAll',
            'i18n'                  => RenderConfig::i18n($settings),
            'shouldNotCache'        => isset($settings['shouldNotCache']) ? $settings['shouldNotCache'] : false,
            'skip_rows'             => Arr::get($settings, 'skip_rows', 0),
            'limit_rows'            => Arr::get($settings, 'limit_rows', 0),
            'use_parent_width'      => Arr::get($settings, 'use_parent_width', false),
            'info'                  => Arr::get($tableArray, 'shortCodeData.info', ''),
            'enable_html_cache'     => Arr::get($settings, 'enable_html_cache'),
            'html_caching_minutes'  => Arr::get($settings, 'html_caching_minutes'),
            'show_row_data_modal'   => Arr::get($settings, 'show_row_data_modal', 'no'),
        ];

        // Pagination Style "Load More": a button replaces the pager and the page-size menu.
        // Absent on existing tables, which keep page numbers. Not with a deferred row limit,
        // where the page size is the row limit rather than a page.
        $loadMore = $pagingSettings !== false && !$deferRowLimit && Arr::get($settings, 'pagination_style') === 'load_more';
        if ($loadMore) {
            $loadMoreText = trim(sanitize_text_field((string) Arr::get($settings, 'load_more_text', '')));

            $configSettings['pager']            = false;
            $configSettings['pagination_style'] = 'load_more';
            $configSettings['load_more_text']   = $loadMoreText !== '' ? $loadMoreText : __('Load More', 'ninja-tables');

            // Optional button colours; empty or invalid keeps the theme's colour.
            foreach (['load_more_bg_color', 'load_more_text_color'] as $colorKey) {
                $color = $this->loadMoreColor(Arr::get($settings, $colorKey));
                if ($color !== '') {
                    $configSettings[$colorKey] = $color;
                }
            }
        }

        $settings['info'] = Arr::get($tableArray, 'shortCodeData.info', '');

        // "Showing 1 to 20 of 500 entries", as on DataTables; unset on existing tables = shown.
        // A shortcode `info` count is settled in the browser, where the page count is known.
        // A deferred row limit would count rows past the limit.
        $showInfo = (bool) $pagingSettings && !$deferRowLimit
            && (string) Arr::get($settings, 'show_entries_info', '1') !== '0';
        if ($showInfo) {
            $dtLanguage = TranslationService::getDataTablesLanguage();

            $configSettings['show_info'] = true;
            $configSettings['info_text'] = [
                'info'           => $dtLanguage['info'],
                'info_load_more' => TranslationService::loadMoreInfo(),
                'empty'          => $dtLanguage['infoEmpty'],
                'filtered'       => $dtLanguage['infoFiltered'],
            ];
        }

        [$table_classes, $tableHasColor, $configSettings] = $this->classes($settings, $table_id, $configSettings);

        if ($loadMore) {
            $table_classes .= ' nt-ft-load-more';
        }

        RenderConfig::applyProConfig($configSettings, $settings);
        if ($stack = RenderConfig::stackConfig($settings)) {
            $configSettings['stack_config'] = $stack;
        }

        $configSettings['has_formula'] = Arr::get($settings, 'formula_support', 'no');

        // Row Grouping (Pro): the column rows are grouped by ("Details only" columns never group).
        if ($groupBy = DataTablesRenderer::groupingConfig($settings, RowDetails::publicColumns($columns, $table_id))) {
            $configSettings['row_group'] = $groupBy;
            // "Show Row Count" off: headings show the value only. Unset = shown.
            if (Arr::get($settings, 'group_count') === 'no') {
                $configSettings['row_group_count'] = false;
            }
        }

        // Totals Row (Pro): column key => sum|avg|min|max|count, Number columns the visitor sees.
        if ($totals = DataTablesRenderer::totalsConfig($settings, RowDetails::publicColumns($columns, $table_id))) {
            $configSettings['totals'] = $totals;
        }

        $tableCaption = get_post_meta($table_id, '_ninja_table_caption', true);

        if (Helper::isProviderActiveAndMatches($tableArray, 'wp_fct')) {
            $configSettings['appearance_settings'] = Arr::get(get_post_meta($table_id, '_ninja_table_fct_appearance_settings', false), 0, []);
        } elseif (Helper::isProviderActiveAndMatches($tableArray, 'wp_woo')) {
            $configSettings['appearance_settings'] = Arr::get(get_post_meta($table_id, '_ninja_table_woo_appearance_settings', false), 0, []);
        }

        $table_vars = [
            'table_id'         => $table_id,
            'title'            => $table->post_title,
            'caption'          => $tableCaption,
            'columns'          => $formatted_columns,
            'original_columns' => $columns,
            'settings'         => $configSettings,
            'render_type'      => $renderType,
            'defer_row_limit'  => $deferRowLimit,
            'custom_css'       => $customCss,
            'instance_name'    => $instanceName,
            'table_version'    => NINJA_TABLES_VERSION,
            'provider'         => $tableArray['provider'],
            'uniqueID'         => $tableArray['uniqueID'],
            'render_engine'    => Arr::get($tableArray, 'settings.library'),
        ];

        $table_vars = apply_filters('ninja_table_rendering_table_vars', $table_vars, $table_id, $tableArray);

        if (Helper::isProviderActiveAndMatches($tableArray, 'wp_woo')) {
            $table_vars['wc_ajax_url'] = add_query_arg(['wc-ajax' => 'add_to_cart', 'ninja_table' => $table_id], home_url('/', 'relative'));
        }

        if ($renderType == 'ajax_table') {
            $totalSize = $this->totalSize($tableArray, $table_vars);
            $perChunk  = ninjaTablePerChunk($table_id);

            // A shortcode row window (skip/limit) is loaded in chunks of its own rows: the feed
            // serves chunk n of the window only with the window's signature (PR #368,
            // B-77F06B39 / B-0BD0AC7D). Without a window, chunks cover the whole table.
            $skipRows  = intval(Arr::get($table_vars, 'settings.skip_rows', 0));
            $limitRows = intval(Arr::get($table_vars, 'settings.limit_rows', 0));
            $rows      = $totalSize;

            if ($skipRows || $limitRows) {
                // The window's length as the feed counts it: its limit, else the row cap.
                $length = $limitRows > 0 ? $limitRows : PublicRowWindow::cap($table_id);
                $rows   = max(0, $totalSize - max(0, $skipRows));
                if ($length > 0) {
                    $rows = min($rows, $length);
                }
            }

            if ($rows > $perChunk) {
                $table_vars['chunks'] = ceil($rows / $perChunk) - 1;
                if ($skipRows || $limitRows) {
                    // The same signature the feed URL carries, for the chunk requests.
                    $table_vars['row_window_sig'] = PublicRowWindow::sign($table_id, $skipRows, $limitRows);
                }
            }
        }

        $table_vars['init_config'] = $this->initConfig($table_vars);

        // A public embed of a table that also has a logged_in_only embed: the feed needs this grant.
        $publicGrant = LoggedInOnly::grantFor($table_id, Arr::get($tableArray, 'shortCodeData', []));
        if ($publicGrant !== '' && !empty($table_vars['init_config']['data_request_url'])) {
            $table_vars['public_embed_grant']              = $publicGrant;
            $table_vars['init_config']['data_request_url'] = add_query_arg(
                LoggedInOnly::GRANT_PARAM,
                $publicGrant,
                $table_vars['init_config']['data_request_url']
            );
        }

        // Review tables: sign the shortcode's sf_* filter into the feed request. Pro applies
        // sf_* only while the page renders, so without this the feed ignores it.
        if ($tableArray['provider'] === 'wp_woo_reviews' && !empty($table_vars['init_config']['data_request_url'])) {
            $locked     = DataTablesRowFormatter::buildLockedFilters($tableArray);
            $lockedJson = $locked ? wp_json_encode($locked) : '';

            $table_vars['init_config']['data_request_url'] = add_query_arg([
                'ninja_locked_filters' => rawurlencode($lockedJson),
                'ninja_rows_sig'       => rawurlencode(DataTablesRowFormatter::signProviderRows($table_id, $lockedJson)),
            ], $table_vars['init_config']['data_request_url']);
        }

        InlineScript::window($instanceName, $table_vars);

        $this->cssOnce($table_id, 'ninja_table_custom_css_' . $table_id, function () use ($tableArray, $columns) {
            return CssGenerator::footable($tableArray, NinjaFooTable::getColumnsCss($tableArray['table_id'], $columns));
        });

        do_action('ninja_table_before_render_table_source', $table, $table_vars, $tableArray);

        $this->includeView('public/ninja-footable', [
            'table'                => $table,
            'table_id'             => $table_id,
            'settings'             => $settings,
            'tableArray'           => $tableArray,
            'tableHasColor'        => $tableHasColor,
            'table_classes'        => $table_classes,
            'table_vars'           => $table_vars,
            'table_instance_name'  => $instanceName,
            'foo_table_attributes' => $this->attributes($table_vars),
            'tableCaption'         => $tableCaption,
            'formatted_columns'    => $formatted_columns,
        ]);
    }

    /**
     * @return array [classes string, colored_table flag, config with extra_css_class]
     */
    protected function classes(array $settings, $tableId, array $configSettings)
    {
        $classes = [
            $this->libraryClass(Arr::get($settings, 'css_lib')),
            Arr::get($settings, 'extra_css_class', ''),
        ];

        if ($lightbox = TableClasses::lightbox($settings)) {
            $classes = array_merge($classes, $lightbox);
        } elseif (in_array('nt_has_lightbox', $classes)) {
            do_action('ninja_tables_load_lightbox', $settings);
        }

        if (Arr::get($settings, 'info')) {
            $classes[] = 'ninja_has_count_format';
        }
        if ($color = TableClasses::color($settings)) {
            $classes[] = $color;
        }
        if (Arr::get($settings, 'hide_responsive_labels')) {
            $classes[] = 'nt_hide_breakpoint_labels';
        }

        $classes = array_merge($classes, TableClasses::shared($settings), (array) Arr::get($settings, 'css_classes', []));

        $tableHasColor                     = '';
        $configSettings['extra_css_class'] = '';

        if (TableClasses::color($settings) !== null) {
            $tableHasColor                     = 'colored_table';
            $configSettings['extra_css_class'] = 'inverted';
        }
        if (Arr::get($settings, 'table_color_type') == 'custom_color') {
            $tableHasColor                     = 'colored_table';
            $classes[]                         = 'ninja_custom_color';
            $configSettings['extra_css_class'] = 'inverted';
        }
        $classes[] = $configSettings['extra_css_class'];
        $classes[] = 'footable-paging-' . (Arr::get($settings, 'pagination_position') ?: 'right');
        $classes   = array_merge($classes, TableClasses::stack($settings, true));

        // Bar look only with a Pro that skips its classic controls for it; else Classic.
        $customFilterClasses = TableClasses::customFilter(
            $tableId,
            (bool) apply_filters('ninja_tables_footable_filter_bar_supported', false)
        );
        if ($customFilterClasses) {
            $classes = array_merge($classes, $customFilterClasses);
        } elseif ($configSettings['defualt_filter']) {
            $classes[] = 'ninja_has_filter';
        }

        return [TableClasses::toString($classes), $tableHasColor, $configSettings];
    }

    protected function libraryClass($lib)
    {
        switch ($lib) {
            case 'bootstrap3':
            case 'bootstrap4':
                return 'table';
            case 'semantic_ui':
                return 'ui table';
            default:
                return '';
        }
    }

    /**
     * Row count used to split ajax loading into chunks.
     */
    protected function totalSize(array $tableArray, array $table_vars)
    {
        $tableId  = $tableArray['table_id'];
        $provider = $tableArray['provider'];

        if (Helper::isProviderActiveAndMatches($tableArray, 'fluent-form')) {
            return (new FluentFormProvider())->getEntryCount($tableId);
        }
        if (in_array($provider, ['google-csv', 'csv']) && Pro::active()) {
            return count($this->proProviderRows('CsvProvider', $tableId));
        }
        if (Helper::isProviderActiveAndMatches($tableArray, 'wp_woo')) {
            return count($this->proProviderRows('WoocommercePostsProvider', $tableId));
        }
        if ($provider == 'wp-posts') {
            return count($this->proProviderRows('WPPostsProvider', $tableId));
        }

        // Other providers (e.g. Pro's Ninja Forms entries) report their own row count
        $size = apply_filters('ninja_tables_provider_total_size', null, $tableId, $provider);
        if ($size !== null) {
            return (int) $size;
        }

        $query = NinjaTableItem::where('table_id', $tableId);
        $query = apply_filters('ninja_tables_total_size_query', $query, $table_vars);

        return $query->count();
    }

    /**
     * Rows from a Ninja Tables Pro data provider, without a hard dependency on Pro.
     */
    protected function proProviderRows($provider, $tableId)
    {
        $class = 'NinjaTablesPro\\App\\Modules\\DataProviders\\' . $provider;

        if (!class_exists($class)) {
            return [];
        }

        return (array) (new $class())->data([], $tableId, false);
    }

    protected function attributes(array $tableVars)
    {
        $tableId = $tableVars['table_id'];
        $atts    = [
            'data-footable_id'  => $tableId,
            'data-filter-delay' => apply_filters('ninja_table_search_time_delay', 1000, $tableId),
        ];

        if ($tableVars['title'] && !$tableVars['caption']) {
            $atts['aria-label'] = $tableVars['title'];
        }

        $atts   = apply_filters('ninja_table_attributes', $atts, $tableId);
        $string = '';
        foreach ((array) $atts as $name => $value) {
            $string .= $name . '="' . esc_attr($value) . '" ';
        }

        return $string;
    }

    /**
     * FooTable.js init configuration.
     */
    public function initConfig(array $tableConfig)
    {
        $tableId       = $tableConfig['table_id'];
        $tableSettings = $tableConfig['settings'];

        $initConfig = [
            'toggleColumn'   => Arr::get($tableSettings, 'togglePosition'),
            'cascade'        => true,
            'useParentWidth' => (bool)Arr::get($tableSettings, 'use_parent_width'),
            'columns'        => Arr::get($tableConfig, 'columns'),
            'expandFirst'    => Arr::get($tableSettings, 'expandFirst'),
            'expandAll'      => Arr::get($tableSettings, 'expandAll'),
            'empty'          => Arr::get($tableSettings, 'i18n.no_result_text'),
            'sorting'        => ['enabled' => (bool)Arr::get($tableSettings, 'sorting')],
        ];

        if (Arr::get($tableConfig, 'render_type') !== 'legacy_table') {
            $params = [
                'action'                   => 'wp_ajax_ninja_tables_public_action',
                'table_id'                 => $tableId,
                'target_action'            => 'get-all-data',
                'default_sorting'          => Arr::get($tableSettings, 'default_sorting'),
                'skip_rows'                => Arr::get($tableSettings, 'skip_rows'),
                'limit_rows'               => Arr::get($tableSettings, 'limit_rows'),
                'ninja_table_public_nonce' => wp_create_nonce('ninja_table_public_nonce'),
            ];

            if (Arr::get($tableConfig, 'editing.check_editing') == 'yes' && Arr::get($tableConfig, 'editing.own_data_only') == 'yes') {
                $params['own_only'] = 'yes';
            }
            if (Arr::get($tableConfig, 'chunks', 0) > 0) {
                $params['chunk_number'] = 0;
            }

            $skipRows  = intval(Arr::get($tableSettings, 'skip_rows'));
            $limitRows = intval(Arr::get($tableSettings, 'limit_rows'));
            if ($skipRows || $limitRows) {
                $params[PublicRowWindow::SIGNATURE_PARAM] = PublicRowWindow::sign($tableId, $skipRows, $limitRows);
            }

            $initConfig['data_request_url'] = add_query_arg($params, admin_url('admin-ajax.php'));
        }

        $defaultFilter = Arr::get($tableSettings, 'defualt_filter');

        $initConfig['filtering'] = [
            'enabled'       => (bool)Arr::get($tableSettings, 'filtering') || (bool) $defaultFilter,
            'delay'         => 1,
            'dropdownTitle' => Arr::get($tableSettings, 'i18n.search_in'),
            'placeholder'   => Arr::get($tableSettings, 'i18n.search'),
            'connectors'    => false,
            'ignoreCase'    => true,
        ];

        if ($defaultFilter) {
            if ($defaultFilter == "'0'") {
                $defaultFilter = '0';
            }
            $filterColumns = Arr::get($tableSettings, 'defualt_filter_column');
            $validColumns  = [];
            if ($filterColumns && count($filterColumns)) {
                foreach ($tableConfig['columns'] as $column) {
                    if (in_array(Arr::get($column, 'name'), $filterColumns)) {
                        $validColumns[] = Arr::get($column, 'name');
                    }
                }
            }
            $initConfig['filtering']['filters'] = [[
                'name'    => 'ninja_table_default_filter',
                'hidden'  => Arr::get($tableSettings, 'hide_default_filter') == 'yes',
                'query'   => $defaultFilter,
                'columns' => $validColumns,
            ]];
        }

        $pageSize = Arr::get($tableSettings, 'paging');

        $initConfig['paging'] = [
            'enabled'     => (bool)$pageSize,
            'position'    => 'right',
            'size'        => $pageSize,
            'container'   => '#footable_parent_' . $tableId . ' .paging-ui-container',
            'countFormat' => Arr::get($tableSettings, 'info', ' '),
        ];

        $config = apply_filters('ninja_tables_js_init_config', $initConfig, $tableConfig, $tableId);

        return apply_filters('ninja_tables_js_init_config_' . $tableId, $config, $tableConfig, $tableId);
    }

    /**
     * Legacy (server-rendered) table body, with optional HTML caching.
     */
    public function legacyHtml($table, array $table_vars)
    {
        if ($table_vars['render_type'] != 'legacy_table') {
            return;
        }

        $tableId   = $table->ID;
        $limitRows = Arr::get($table_vars, 'settings.limit_rows', false);
        $skipRows  = Arr::get($table_vars, 'settings.skip_rows', false);
        $ownOnly   = Arr::get($table_vars, 'editing.own_data_only') == 'yes';

        $isHtmlCacheEnabled = Arr::get($table_vars, 'settings.enable_html_cache', true) == 'yes'
                              && Arr::get($table_vars, 'settings.shouldNotCache', true) != 'yes';

        // The one cached copy is shared by logged-out visitors only: logged-in rows can depend on the
        // viewer in ways the cache can't see (private posts, own rows, user placeholders...).
        $useCache   = $isHtmlCacheEnabled && !is_user_logged_in();
        $sharedRows = $useCache && !$ownOnly && !$this->shortcodeFilterVaries()
                      && !Engine::rowsVaryByViewer($tableId) && !Engine::rowsVaryByPage($tableId);
        $cacheScope = $sharedRows ? $this->htmlCacheScope($tableId, $table_vars) : '';

        if ($sharedRows && ($cached = $this->cachedHtml($tableId, $table_vars, $cacheScope))) {
            ninjaTablesPrintSafeVar($cached);

            return;
        }

        // With a client-side (shortcode) filter the rows are fetched unlimited; see renderTable().
        $clientSideLimit = (bool) Arr::get($table_vars, 'defer_row_limit');

        $rows = ninjaTablesGetTablesDataByID(
            $tableId,
            $table_vars['columns'],
            $table_vars['settings']['default_sorting'],
            false,
            $clientSideLimit ? 0 : $limitRows,
            $clientSideLimit ? 0 : $skipRows,
            $ownOnly
        );
        $rows = apply_filters('ninja_tables_get_public_data', $rows, $table->ID);
        $rows = DataTablesProviderRows::escapeFooTableRows($tableId, $rows, Arr::get($table_vars, 'original_columns'));
        $rows = RowDetails::applyToRows($rows, RowDetails::context($tableId, ninja_table_get_table_columns($tableId, 'public')));

        $html = $this->loadView('public/table-inner-html', [
            'table_columns'      => $table_vars['columns'],
            'table_rows'         => $rows,
            'execute_shortcodes' => ninja_tables_provider_executes_shortcodes($tableId),
        ]);

        if ($sharedRows) {
            update_post_meta($tableId, '__last_ninja_table_last_cached_time', time());
            // The scope travels inside the cached value, so the copy and what it was built for are saved in one write.
            update_post_meta($tableId, '__ninja_cached_table_html', wp_slash(self::scopeMarker($cacheScope) . $html));
            update_post_meta($tableId, '__ninja_cached_table_html_policy', self::CACHE_POLICY_VERSION);
            update_post_meta($tableId, '__ninja_cached_table_html_row_details', RowDetails::fingerprint($tableId));
        } elseif ($useCache && get_post_meta($tableId, '__ninja_cached_table_html', true)) {
            // These rows differ per visitor or page; a copy stored before this check holds one visitor's rows.
            delete_post_meta($tableId, '__ninja_cached_table_html');
        }

        ninjaTablesPrintSafeVar($html);
    }

    private static function scopeMarker($cacheScope)
    {
        return '<!--nt_cache_scope:' . $cacheScope . '-->';
    }

    /**
     * What the cached HTML was built from besides the stored rows: the visible columns, the
     * row window, the shortcode options (columns, limit, skip, post_tax...) and the row details
     * config, so one embed's HTML is never served to another embed of the same table.
     */
    protected function htmlCacheScope($tableId, array $table_vars)
    {
        global $ninja_table_current_rendering_table;

        return md5((string) wp_json_encode([
            'row_details'     => RowDetails::fingerprint($tableId),
            'columns'         => Arr::get($table_vars, 'columns', []),
            'limit'           => Arr::get($table_vars, 'settings.limit_rows'),
            'skip'            => Arr::get($table_vars, 'settings.skip_rows'),
            'defer_limit'     => Arr::get($table_vars, 'defer_row_limit'),
            'default_sorting' => Arr::get($table_vars, 'settings.default_sorting'),
            'shortcode'       => Arr::get((array) $ninja_table_current_rendering_table, 'shortCodeData', []),
        ]));
    }

    /**
     * A shortcode sf_filter with a placeholder ({user:ID}, {current_post_id}...) filters the rows
     * per visitor or page, while the shortcode text stays the same.
     */
    protected function shortcodeFilterVaries()
    {
        global $ninja_table_current_rendering_table;

        $filter = Arr::get((array) $ninja_table_current_rendering_table, 'shortCodeData.sf_filter', '');

        return is_string($filter) && strpos($filter, '{') !== false;
    }

    protected function cachedHtml($tableId, array $table_vars, $cacheScope = '')
    {
        // Reject caches built under an older rendering policy so a payload cached before
        // the shortcode trust fix is regenerated rather than served.
        $cachePolicy = intval(get_post_meta($tableId, '__ninja_cached_table_html_policy', true));
        if ($cachePolicy !== self::CACHE_POLICY_VERSION) {
            return false;
        }

        // Row details decide which values the HTML may hold and the row URLs it carries.
        if ((string) get_post_meta($tableId, '__ninja_cached_table_html_row_details', true) !== RowDetails::fingerprint($tableId)) {
            return false;
        }

        $lastCachedTime = intval(get_post_meta($tableId, '__last_ninja_table_last_cached_time', true));
        $minutes        = floatval(Arr::get($table_vars, 'settings.html_caching_minutes', true));

        if (time() >= $lastCachedTime + ($minutes * 60)) {
            return false;
        }

        $html   = (string) get_post_meta($tableId, '__ninja_cached_table_html', true);
        $marker = self::scopeMarker($cacheScope);

        // Built for another embed (other columns, row window, shortcode options), or before scopes existed.
        if ($cacheScope === '' || strpos($html, $marker) !== 0) {
            return false;
        }

        $html = substr($html, strlen($marker));

        return strpos($html, 'ninja_tobody_rendering_done') ? $html . '<!--ninja_cached_data-->' : false;
    }

    /**
     * A Load More button colour, or '' when it is not a plain #hex or numeric rgb()/rgba() value.
     * The value is set as a CSS variable on the button, so nothing else may pass.
     * Same rule as DataTablesRenderer::loadMoreColor().
     *
     * @param mixed $color
     * @return string
     */
    private function loadMoreColor($color)
    {
        if (!is_string($color)) {
            return '';
        }

        $color = trim($color);

        if (preg_match('/^#(?:[0-9a-fA-F]{3,4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/', $color)) {
            return $color;
        }

        $num = '\s*\d{1,3}(?:\.\d+)?%?\s*';
        if (preg_match('/^rgba?\(' . $num . ',' . $num . ',' . $num . '(?:,\s*(?:\d+(?:\.\d+)?|\.\d+)%?\s*)?\)$/i', $color)) {
            return $color;
        }

        return '';
    }
}
