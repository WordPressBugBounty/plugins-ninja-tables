<?php

namespace NinjaTables\App\Modules\Integrations\Gutenberg;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use NinjaTables\App\App;
use NinjaTables\App\Helper\Pro;
use NinjaTables\App\Modules\Integrations\BaseIntegration;
use NinjaTables\App\Services\Vite;
use NinjaTables\App\Services\Table\TableSettingsWriter;
use NinjaTables\Framework\Support\Arr;

class GutenbergIntegration extends BaseIntegration
{
    public function register()
    {
        add_action('enqueue_block_editor_assets', [$this, 'enqueueAssets']);
        add_action('pre_post_update', [$this, 'rememberPreviousContent'], 10, 1);
        add_action('save_post', [$this, 'updateTableConfig'], 10, 3);
    }

    /**
     * Post content just before an update, by post ID. The save compares against it so only
     * the block settings the user changed are written to the table.
     */
    private static $previousContent = [];

    public function rememberPreviousContent($postId)
    {
        $postId = intval($postId);
        if ($postId) {
            self::$previousContent[$postId] = (string) get_post_field('post_content', $postId, 'raw');
        }
    }

    public function enqueueAssets()
    {
        // Main block script
        Vite::enqueueScript(
            'ninja-tables-gutenberg-table-block',
            'blocks/table-block/block.js',
            array('wp-blocks', 'wp-i18n', 'wp-element', 'wp-components', 'wp-editor', 'wp-api-fetch', 'jquery')
        );

        $app    = App::getInstance();
        $assets = $app['url.assets'];
        wp_localize_script(
            'ninja-tables-gutenberg-table-block',
            'ninja_table_admin',
            [
                'availableTables'          => $this->getAvailableTables(),
                'rest'                     => $this->getRestInfo($app),
                'hasPro'                   => Pro::active(),
                'plugin_version'           => NINJA_TABLES_VERSION,
                'preview_required_scripts' => array(
                    $assets . "css/ninjatables-public.css",
                    $assets . "css/ninja-table-builder-public.css",
                    includes_url('/js/dist/vendor/moment.min.js'),
                    $assets . "libs/footable/js/footable.min.js",
                    $assets . "js/ninja-tables-footable.js",
                ),
                'dt_preview_required_scripts' => array(
                    $assets . "libs/datatables/datatables.min.css",
                    $assets . "libs/datatables/responsive.dataTables.min.css",
                    $assets . "css/ninjatables-datatables.css",
                    $assets . "libs/datatables/datatables.min.js",
                    $assets . "libs/datatables/dataTables.responsive.min.js",
                    $assets . "js/ninja-tables-datatables.js",
                ),
            ],
        );
    }

    protected function getRestInfo($app)
    {
        $ns  = $app->config->get('app.rest_namespace');
        $ver = $app->config->get('app.rest_version');

        return [
            'base_url'  => esc_url_raw(rest_url()),
            'url'       => rest_url($ns . '/' . $ver),
            'nonce'     => wp_create_nonce('wp_rest'),
            'namespace' => $ns,
            'version'   => $ver
        ];
    }

    private function getAvailableTables()
    {
        // Anyone who can write posts may insert a table, so they get the list of
        // published tables. Other users get only the placeholder entry. The block
        // checks every table ID before it builds a REST path, so the list is not
        // what keeps the editor safe.
        if (!current_user_can('edit_posts')) {
            return array(
                array(
                    'label' => __('Select a Table', 'ninja-tables'),
                    'value' => ''
                )
            );
        }

        $args = array(
            'posts_per_page' => -1,
            'orderby'        => 'date',
            'order'          => 'DESC',
            'post_type'      => 'ninja-table',
            'post_status'    => 'publish' // never list private, draft or trashed tables
        );

        $tables    = get_posts($args);
        $formatted = array();

        $title = __('Select a Table', 'ninja-tables');
        if (!$tables) {
            $title = __('No Tables found. Please add a table first', 'ninja-tables');
        }
        $formatted[] = array(
            'label' => $title,
            'value' => ''
        );

        foreach ($tables as $table) {
            $formatted[] = array(
                'label'       => esc_attr($table->post_title),
                'value'       => $table->ID,
                'data_source' => esc_attr(ninja_table_get_data_provider($table->ID))
            );
        }

        return $formatted;
    }

    public function updateTableConfig($postId, $post, $update)
    {
        if (wp_is_post_autosave($postId) || wp_is_post_revision($postId)) {
            return;
        }

        if (!current_user_can('edit_post', $postId)) {
            return;
        }

        $blocks = self::findTableBlocks(parse_blocks($post->post_content));
        if (!$blocks) {
            return;
        }

        // The settings each table's blocks held before this update, matched in order. A block
        // keeps a full copy of its table's settings from when the post was last opened in the
        // editor, so writing that whole copy on a save that did not change it (Quick Edit, a
        // scheduled publish, a plugin updating the post) would roll the table back.
        $before = null;
        if (array_key_exists($postId, self::$previousContent)) {
            $before = self::findTableBlocks(parse_blocks(self::$previousContent[$postId]));
            unset(self::$previousContent[$postId]);
        }

        $seen = [];
        foreach ($blocks as $attrs) {
            $tableId = intval(Arr::get($attrs, 'tableId', 0));
            if (!$tableId) {
                continue;
            }
            $settings = (array) Arr::get($attrs, 'tableSettings', []);
            $loaded = array_key_exists('loadedTotals', $attrs) ? $attrs['loadedTotals'] : null;

            $old = null;
            if ($before !== null) {
                $index = isset($seen[$tableId]) ? $seen[$tableId] : 0;
                $seen[$tableId] = $index + 1;
                $old = self::nthTableBlock($before, $tableId, $index);
            }
            $oldSettings = $old !== null ? (array) Arr::get($old, 'tableSettings', []) : [];

            // Column totals are compared with what the block loaded, not with the previous post
            // content: the table may have changed in between. A previous save from the same
            // editor load (same loadId) already gave the table its totals, so those are the
            // baseline: a second save, or a Quick Edit resave, then applies only new changes.
            $totals = null;
            if ($loaded !== null && array_key_exists('totals_columns', $settings)) {
                $baseline = $loaded;
                $loadId = (string) Arr::get($attrs, 'loadId', '');
                if ($old !== null && $loadId !== '' && (string) Arr::get($old, 'loadId', '') === $loadId) {
                    $baseline = Arr::get($oldSettings, 'totals_columns', []);
                }
                if (self::cleanTotals($baseline) != self::cleanTotals($settings['totals_columns'])) {
                    $totals = self::changedTotals($baseline, $settings['totals_columns'], $tableId);
                }
                unset($settings['totals_columns']);
            }

            if ($old !== null) {
                $settings = self::changedSettings($oldSettings, $settings);
                if (!$settings && $totals === null) {
                    continue;
                }
                if ($loaded === null && array_key_exists('totals_columns', $settings)) {
                    $settings['totals_columns'] = self::changedTotals(
                        Arr::get($oldSettings, 'totals_columns', []),
                        $settings['totals_columns'],
                        $tableId
                    );
                }
            }

            if ($totals !== null) {
                $settings['totals_columns'] = $totals;
            }
            if (!$settings) {
                continue;
            }

            $this->updateTableSettings(['tableId' => $tableId, 'tableSettings' => $settings]);
        }
    }

    /**
     * Attributes of every Ninja Tables block, in document order, including blocks nested in
     * Group, Columns and other container blocks.
     */
    public static function findTableBlocks($blocks)
    {
        $found = [];
        if (!is_array($blocks)) {
            return $found;
        }
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            if (Arr::get($block, 'blockName') === 'ninja-tables/guten-block' && is_array(Arr::get($block, 'attrs'))) {
                $found[] = $block['attrs'];
            }
            if (!empty($block['innerBlocks'])) {
                $found = array_merge($found, self::findTableBlocks($block['innerBlocks']));
            }
        }

        return $found;
    }

    private static function nthTableBlock(array $blocks, $tableId, $index)
    {
        foreach ($blocks as $attrs) {
            if (intval(Arr::get($attrs, 'tableId', 0)) === $tableId) {
                if ($index === 0) {
                    return $attrs;
                }
                $index--;
            }
        }

        return null;
    }

    // Keys whose value differs from the previous copy (or that are new).
    private static function changedSettings(array $old, array $new)
    {
        $changed = [];
        foreach ($new as $key => $value) {
            if (!array_key_exists($key, $old) || $old[$key] !== $value) {
                $changed[$key] = $value;
            }
        }

        return $changed;
    }

    /**
     * Totals Row: the columns whose total the block changed, applied to the table's current
     * totals. A column the block did not touch keeps what the table holds now, even if it was
     * changed elsewhere (Appearance tab, another page) after this post was opened.
     */
    private static function cleanTotals($map)
    {
        $totals = [];
        foreach ((is_array($map) ? $map : []) as $column => $fn) {
            if ((string) $column !== '' && is_string($fn) && in_array($fn, ['sum', 'avg', 'min', 'max', 'count'], true)) {
                $totals[(string) $column] = $fn;
            }
        }

        return $totals;
    }

    private static function changedTotals($old, $new, $tableId)
    {
        $old = self::cleanTotals($old);
        $new = self::cleanTotals($new);
        $current = ninja_table_get_table_settings($tableId, 'admin');
        $merged = self::cleanTotals(is_array($current) ? Arr::get($current, 'totals_columns', []) : []);

        foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $column) {
            $column = (string) $column;
            $was = isset($old[$column]) ? $old[$column] : null;
            $now = isset($new[$column]) ? $new[$column] : null;
            if ($was === $now) {
                continue;
            }
            if ($now === null) {
                unset($merged[$column]);
            } else {
                $merged[$column] = $now;
            }
        }

        return $merged;
    }

    public function updateTableSettings($data)
    {
        $tableId = intval(Arr::get($data, 'tableId', 0));

        if (!$tableId) {
            return;
        }

        TableSettingsWriter::merge($tableId, (array) Arr::get($data, 'tableSettings', []));
    }
}
