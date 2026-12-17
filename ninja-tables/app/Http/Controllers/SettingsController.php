<?php

namespace NinjaTables\App\Http\Controllers;

use NinjaTables\App\Helper\ColumnHelper;
use NinjaTables\App\Models\Post;
use NinjaTables\App\Services\Table\Engine;
use NinjaTables\Database\Migrations\NinjaTableItemsMigrator;
use NinjaTables\Framework\Http\Request\Request;
use NinjaTables\Framework\Support\Arr;
use NinjaTables\Framework\Support\Sanitizer;

class SettingsController extends Controller
{
    public function getTableSettings(Request $request, $id)
    {
        $tableID = intval($id);
        $table   = get_post($tableID);

        if (!$table || $table->post_type != self::TABLE_POST_TYPE) {
            return $this->sendError([
                'message' => __('No Table Found', 'ninja-tables'),
                'route'   => 'home',
            ], 423);
        }
        $provider = ninja_table_get_data_provider($table->ID);

        $table = $this->app->applyFilters('ninja_tables_get_table_' . $provider, $table);
        // Lets the admin switch engines for any allow-listed provider (incl. Pro's) without a per-provider flag.
        $table->supportsDataTables = !empty($table->supportsDataTables) || Engine::rendersFromProvider($tableID);
        $table->post_content  = wp_kses_post($table->post_content);
        $table->table_caption = get_post_meta($tableID, '_ninja_table_caption', true);

        $table->custom_css = get_post_meta($tableID, '_ninja_tables_custom_css', true);

        // Table Configuration's "Run shortcodes in cells" switch
        $table->data_provider       = $provider;
        $table->can_unfiltered_html = ninjaTablesCanUnfilteredHTML();

        NinjaTableItemsMigrator::checkDBMigrations();

        $this->json(array(
            'preview_url' => site_url('?ninjatable_preview=' . $tableID),
            'columns'     => ninja_table_get_table_columns($tableID, 'admin'),
            'settings'    => ninja_table_get_table_settings($tableID, 'admin'),
            'table'       => $table,
        ), 200);
    }

    public function updateTableSettings(Request $request, $id)
    {
        $tableId         = intval($id);

        if ($response = $this->assertNinjaTable($tableId, __('No Table Found', 'ninja-tables'), ['route' => 'home'])) {
            return $response;
        }

        // Row Details column layout. A request carrying column_display (even an empty map) is a layout
        // request: it never reaches the empty-payload branch of updatedSettings() that clears the table.
        $hasDisplay    = array_key_exists('column_display', (array) $request->all());
        $columnDisplay = Arr::get($request->all(), 'column_display');

        // A column list that isn't a list is refused; ignoring it could reach the branch that clears the table.
        $requestColumns = Arr::get($request->all(), 'columns', []);
        if ($requestColumns && !is_array($requestColumns)) {
            return $this->sendError(['message' => __('Invalid columns.', 'ninja-tables')], 422);
        }

        $rawColumns      = [];
        $tablePreference = '';

        if ($requestColumns) {
            $rawColumns = $this->sanitizeColumnData($request->columns, $id);

            // With a column list, the layout is applied to that list, so the column save can't undo it.
            if ($hasDisplay && ninja_table_get_data_provider($tableId) === 'default') {
                list($rawColumns, , $error) = Post::applyColumnDisplay($rawColumns, $columnDisplay);
                if ($error) {
                    return $this->sendError(['message' => $error], 422);
                }
            }

            $rawColumns = $this->app->applyFilters(
                'ninja_tables_before_update_settings',
                $rawColumns,
                $tableId // Pro's WP Posts guard reads the table id
            );
        } elseif ($hasDisplay) {
            if ($error = Post::updateColumnDisplay($tableId, $columnDisplay)) {
                return $this->sendError(['message' => $error], 422);
            }

            if (!Arr::get($request->all(), 'table_settings')) {
                ninjaTablesClearTableDataCache($tableId);

                return $this->json(['message' => __('Successfully updated configuration.', 'ninja-tables')], 200);
            }
        }

        if (Arr::get($request->all(), 'table_settings', [])) {
            $tablePreference = ninja_tables_normalize_dt_css_classes(
                ninja_tables_sanitize_array($request->table_settings)
            );
        }

        $data = Post::updatedSettings($tableId, $rawColumns, $tablePreference);

        $this->json($data, 200);
    }

    private function sanitizeColumnData($array, $tableId)
    {
        $tableSettings     = get_post_meta($tableId, '_ninja_table_settings', true);
        foreach ($array as $key => $value) {
            if (is_array($value)) {
                $array[$key] = $this->sanitizeColumnData($value, $tableId);
            } else {
                if ($key === 'name') {
                    $array[$key] = ColumnHelper::safeName($value);
                } elseif ($key === 'transformed_value') {
                    $hasFormulaSupport = Arr::get($tableSettings, 'formula_support', 'no') === 'yes';
                    $array[$key] = $this->sanitize_transform_value($value, $hasFormulaSupport);
                } else {
                    $array[$key] = wp_kses((string)$value, ninja_tables_allowed_html_tags());
                }
            }
        }

        return $array;
    }

    private function sanitize_transform_value($input, $allowFormulas = false)
    {
        if ( ! is_string($input) || empty($input)) {
            return '';
        }

        $input = wp_unslash($input);
        $input = html_entity_decode($input, ENT_QUOTES, 'UTF-8');

        $isFormula = ($input[0] ?? '') === '=';

        if ($isFormula && $allowFormulas) {
            return $this->sanitize_excel_formula($input);
        }

        return wp_kses($input, ninja_tables_allowed_html_tags());
    }

    private function sanitize_excel_formula($input)
    {
        $dangerous = [
            'javascript:', 'vbscript:', 'data:', 'file:', 'ftp:',
            '<script', '<iframe', '<object', '<embed', '<form',
            'onclick', 'onload', 'onerror', 'onmouseover', 'onfocus', 'onblur',
            'onchange', 'oninput', 'onkeydown', 'onkeyup', 'onmouseenter',
            'eval(', 'alert(', 'setTimeout', 'setInterval', 'Function(',
            'document.', 'window.', 'location.', 'navigator.',
            'exec(', 'system(', 'shell_exec', 'passthru(', 'fetch(',
            '<?php', '<?=', 'constructor', 'prototype'
        ];

        $input = preg_replace('/[\x00-\x1F\x7F]/', '', $input);

        $maxIterations = 10;
        $i = 0;
        do {
            $before = $input;
            $input = str_ireplace($dangerous, '', $input);
            $i++;
        } while ($input !== $before && $i < $maxIterations);

        return trim(substr($input, 0, 2000));
    }

    public function getButtonSettings(Request $request, $id)
    {
        $tableId             = absint($id);

        if ($response = $this->assertNinjaTable($tableId, __('No Table Found', 'ninja-tables'), ['route' => 'home'])) {
            return $response;
        }

        $tableButtonDefaults = array(
            // Frontend Copy button, DataTables tables only (rendered by Pro; offered in the
            // admin only when Pro reports support via ninja_tables_frontend_copy_button_supported).
            'copy'             => array(
                'status'         => 'no',
                'label'          => 'Copy',
                'all_rows'       => 'no',
                'include_header' => 'yes',
                'bg_color'       => 'rgb(0,0,0)',
                'text_color'     => 'rgb(255,255,255)'
            ),
            'csv'              => array(
                'status'     => 'no',
                'label'      => 'CSV',
                'all_rows'   => 'no',
                'bg_color'   => 'rgb(0,0,0)',
                'text_color' => 'rgb(255,255,255)'
            ),
            // Frontend Excel button (rendered by Pro; offered in the admin only when
            // Pro reports support via ninja_tables_frontend_xlsx_button_supported).
            'xlsx'             => array(
                'status'     => 'no',
                'label'      => 'Excel',
                'all_rows'   => 'no',
                'bg_color'   => 'rgb(0,0,0)',
                'text_color' => 'rgb(255,255,255)'
            ),
            'print'            => array(
                'status'           => 'no',
                'label'            => 'Print',
                'all_rows'         => 'no',
                'bg_color'         => 'rgb(0,0,0)',
                'text_color'       => 'rgb(255,255,255)',
                'header_each_page' => 'no',
                'footer_each_page' => 'no',
            ),
            'button_position'  => 'after_search_box',
            'button_alignment' => 'ninja_buttons_right',
            // "After search box" buttons share the search row (needs Pro support, see AdminMenuHandler).
            'button_same_row'  => 'yes',
            // 'separate' buttons, or one 'menu' button listing every enabled button.
            'button_style'     => 'separate',
            'button_menu'      => array(
                'label'      => __('Export', 'ninja-tables'),
                'bg_color'   => 'rgb(0,0,0)',
                'text_color' => 'rgb(255,255,255)'
            )
        );

        $tableButtons = get_post_meta($tableId, '_ninja_custom_table_buttons', true);
        if ( ! $tableButtons) {
            $tableButtons = array();
        } elseif ( ! isset($tableButtons['button_same_row'])) {
            // Saved before this setting existed: keep their own-row layout.
            $tableButtons['button_same_row'] = 'no';
        }

        $tableButtons = array_replace_recursive($tableButtonDefaults, $tableButtons);

        return $this->sendSuccess([
            'data' => [
                'button_settings' => $tableButtons
            ]
        ]);
    }

    public function updateButtonSettings(Request $request, $id)
    {
        ninja_tables_allowed_css_properties();
        $tableId        = absint($id);

        if ($response = $this->assertNinjaTable($tableId, __('No Table Found', 'ninja-tables'), ['route' => 'home'])) {
            return $response;
        }

        $buttonSettings = ninja_tables_sanitize_array(wp_unslash(Arr::get($request->all(), 'button_settings', [])));
        update_post_meta($tableId, '_ninja_custom_table_buttons', $buttonSettings);

        return $this->sendSuccess(array(
            'data' => array(
                'message' => __('Settings successfully updated', 'ninja-tables')
            )
        ), 200);
    }

    public function saveCustomCSSJS(Request $request, $id)
    {
        $tableId = intval($id);

        if ($response = $this->assertNinjaTable($tableId, __('No Table Found', 'ninja-tables'), ['route' => 'home'])) {
            return $response;
        }

        $css     = sanitize_textarea_field(wp_unslash($request->get('custom_css', '')));
        $css     = wp_strip_all_tags($css);
        update_post_meta($tableId, '_ninja_tables_custom_css', $css);

        if (Arr::get($request->all(), 'table_settings', [])) {
            $tablePreference = ninja_tables_normalize_dt_css_classes(
                ninja_tables_sanitize_array($request->table_settings)
            );
            Post::updatedSettings($tableId, [], $tablePreference);
        }

        // Custom JS prints raw to every visitor. Pro stores what this hook gets, slashed input included.
        $customCode             = $request->all();
        $customCode['table_id'] = $tableId;
        if (!ninjaTablesCanUnfilteredHTML()) {
            $customCode['custom_js'] = wp_slash((string) get_post_meta($tableId, '_ninja_tables_custom_js', true));
        }

        $this->app->doAction('ninja_tables_custom_code_before_save', $customCode);

        return $this->sendSuccess([
            'data' => [
                'message' => __('Code successfully saved', 'ninja-tables')
            ]
        ], 200);
    }

    public function getCustomCSSJS(Request $request, $id)
    {
        $tableId = intval($id);

        if ($response = $this->assertNinjaTable($tableId, __('No Table Found', 'ninja-tables'), ['route' => 'home'])) {
            return $response;
        }

        return $this->sendSuccess([
            'data' => [
                'custom_css' => get_post_meta($tableId, '_ninja_tables_custom_css', true),
                'custom_js'  => get_post_meta($tableId, '_ninja_tables_custom_js', true),
                'can_edit_custom_js' => ninjaTablesCanUnfilteredHTML()
            ]
        ], 200);
    }
}
