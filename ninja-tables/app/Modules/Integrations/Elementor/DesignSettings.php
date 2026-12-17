<?php

namespace NinjaTables\App\Modules\Integrations\Elementor;

if (!defined('ABSPATH')) {
    exit;
}

use NinjaTables\App\Helper\Pro;
use NinjaTables\App\Helper\TableCssHelper;
use NinjaTables\App\Services\Render\RowDetails;
use NinjaTables\App\Services\Table\TableSettingsWriter;
use NinjaTables\App\Support\TableSettings;
use NinjaTables\Framework\Support\Arr;

/**
 * The table design settings the Elementor widget edits: the same ones the Gutenberg block
 * shows. They are the table's own settings, not per-page copies:
 *
 * - the editor asks ajaxValues() for the table's current values when the widget panel opens,
 * - the editor preview renders with the unsaved values (previewSettings()),
 * - on save, changed values are written back to the table and every nt_* value is removed
 *   from the page data (onDocumentSave()), so an old page can never undo later changes.
 *
 * Kept free of Elementor classes so the lab can test it without Elementor.
 */
class DesignSettings
{
    const PREFIX = 'nt_';

    // Hidden controls: the editor fills them in, onDocumentSave() removes them.
    const STATE   = 'nt_state';   // '' loading, 'ready', 'denied', 'builder'
    const SEEDED  = 'nt_seeded';  // table ID the values were loaded for
    const LIBRARY = 'nt_library'; // footable | datatables
    const LOADED  = 'nt_loaded';  // JSON of the control values loaded into the panel
    const NUMBERS = 'nt_numbers'; // 'yes' when the table shows a Numeric column to total
    const GROUPABLE = 'nt_groupable'; // 'yes' when the table shows two columns (one is grouped)

    const AJAX_ACTION = 'ninja_tables_elementor_design';

    /**
     * Engine => [css libraries => style classes, colour presets], as in resources/admin/data/data.js.
     */
    public static function libraries()
    {
        $colors = [
            'ninja_no_color_table' => __('Default', 'ninja-tables'),
            'white'  => __('White', 'ninja-tables'),
            'red'    => __('Red', 'ninja-tables'),
            'orange' => __('Orange', 'ninja-tables'),
            'yellow' => __('Yellow', 'ninja-tables'),
            'olive'  => __('Olive', 'ninja-tables'),
            'green'  => __('Green', 'ninja-tables'),
            'teal'   => __('Teal', 'ninja-tables'),
            'blue'   => __('Blue', 'ninja-tables'),
            'violet' => __('Violet', 'ninja-tables'),
            'purple' => __('Purple', 'ninja-tables'),
            'pink'   => __('Pink', 'ninja-tables'),
            'grey'   => __('Grey', 'ninja-tables'),
            'black'  => __('Black', 'ninja-tables'),
        ];

        $bootstrapStyles = function ($compactKey, $compactTitle) {
            return [
                'table-striped'          => __('Striped Rows', 'ninja-tables'),
                'table-bordered'         => __('Bordered Table', 'ninja-tables'),
                'hide_horizonal_borders' => __('Hide Horizontal Borders', 'ninja-tables'),
                'hide_vertical_borders'  => __('Hide Vertical Borders', 'ninja-tables'),
                'table-hover'            => __('Hover Rows', 'ninja-tables'),
                $compactKey              => $compactTitle,
                'vertical_centered'      => __('Vertically Centered Table Cell Contents', 'ninja-tables'),
            ];
        };

        return [
            'footable'   => [
                'css_libs' => [
                    'semantic_ui' => [
                        'title'  => 'Semantic UI',
                        'styles' => [
                            'single line'            => __('Single Line Cells', 'ninja-tables'),
                            'fixed'                  => __('Fixed Layout', 'ninja-tables'),
                            'selectable'             => __('Hover Rows', 'ninja-tables'),
                            'celled'                 => __('Bordered Table', 'ninja-tables'),
                            'hide_horizonal_borders' => __('Hide Horizontal Borders', 'ninja-tables'),
                            'hide_vertical_borders'  => __('Hide Vertical Borders', 'ninja-tables'),
                            'striped'                => __('Striped Rows', 'ninja-tables'),
                            'compact'                => __('Compact Table', 'ninja-tables'),
                            'vertical_centered'      => __('Vertically Centered Table Cell Contents', 'ninja-tables'),
                        ],
                    ],
                    'bootstrap4'  => [
                        'title'  => 'Bootstrap 4',
                        'styles' => $bootstrapStyles('table-sm', __('Small Table', 'ninja-tables')),
                    ],
                    'bootstrap3'  => [
                        'title'  => 'Bootstrap 3',
                        'styles' => $bootstrapStyles('table-condensed', __('Condensed Table', 'ninja-tables')),
                    ],
                ],
                'colors'   => $colors,
            ],
            'datatables' => [
                'css_libs' => [
                    'default' => [
                        'title'  => __('Default', 'ninja-tables'),
                        'styles' => [
                            'dt_hover'                   => __('Hover Rows', 'ninja-tables'),
                            'dt_striped'                 => __('Striped Rows', 'ninja-tables'),
                            'dt_bordered'                => __('Bordered Table', 'ninja-tables'),
                            'dt_hide_horizontal_borders' => __('Hide Horizontal Borders', 'ninja-tables'),
                            'dt_hide_vertical_borders'   => __('Hide Vertical Borders', 'ninja-tables'),
                            'dt_hide_all_borders'        => __('Hide All Borders', 'ninja-tables'),
                            'dt_compact'                 => __('Compact Table', 'ninja-tables'),
                            'dt_vertical_centered'       => __('Vertically Centered Table Cell Contents', 'ninja-tables'),
                        ],
                    ],
                ],
                'colors'   => $colors,
            ],
        ];
    }

    /**
     * Sections, in panel order. tab: content | style.
     */
    public static function sections()
    {
        return [
            'features'   => ['tab' => 'content', 'label' => __('Table Features', 'ninja-tables')],
            'pagination' => ['tab' => 'content', 'label' => __('Pagination', 'ninja-tables')],
            'search'     => ['tab' => 'content', 'label' => __('Search', 'ninja-tables')],
            'sorting'    => ['tab' => 'content', 'label' => __('Sorting', 'ninja-tables')],
            'totals'     => ['tab' => 'content', 'label' => __('Totals & Grouping', 'ninja-tables')],
            'sticky'     => ['tab' => 'content', 'label' => __('Sticky & Row Details', 'ninja-tables')],
            'library'    => ['tab' => 'style', 'label' => __('Styling Library', 'ninja-tables')],
            // One panel for both engines: DataTables can stack or flip, FooTable stacks.
            'stackable'  => ['tab' => 'style', 'label' => __('Small-Screen Layout', 'ninja-tables')],
            'colors'     => ['tab' => 'style', 'label' => __('Colors', 'ninja-tables')],
            'font'       => ['tab' => 'style', 'label' => __('Font & Custom Class', 'ninja-tables')],
        ];
    }

    /**
     * Every plain (one key, one control) setting, the same list and saved formats as the block.
     *
     * format: bool (true/false), yesno ('yes'/'no'), onezero ('1'/'0'), text, select, multi,
     * color, px (slider, saved as an int). pro: shown only with Pro, like the block's locked rows.
     * condition: Elementor condition on other controls (control names).
     */
    public static function fields()
    {
        $positions = [
            'left'   => __('Left', 'ninja-tables'),
            'center' => __('Center', 'ninja-tables'),
            'right'  => __('Right', 'ninja-tables'),
        ];

        $colorRows = function ($heading, array $keys, array $condition) {
            $rows = [];
            foreach ($keys as $key => $label) {
                $rows[$key] = ['section' => 'colors', 'format' => 'color', 'label' => $heading . ' ' . $label, 'pro' => true, 'condition' => $condition];
            }
            return $rows;
        };

        $custom  = ['nt_table_color_type' => 'custom_color'];
        $altRows = ['nt_table_color_type' => 'custom_color', 'nt_alternate_color_status' => 'yes'];

        return static::withTableDefault(array_merge([
            // Table Features
            'show_title'             => ['section' => 'features', 'format' => 'bool', 'label' => __('Show Table Title', 'ninja-tables')],
            'show_description'       => ['section' => 'features', 'format' => 'bool', 'label' => __('Show Table Description', 'ninja-tables')],
            'enable_search'          => ['section' => 'features', 'format' => 'bool', 'label' => __('Enable the visitor to filter or search the table', 'ninja-tables')],
            'column_sorting'         => ['section' => 'features', 'format' => 'bool', 'label' => __('Enable sorting of the table by the visitor', 'ninja-tables'), 'pro' => true],
            'hide_header_row'        => ['section' => 'features', 'format' => 'bool', 'label' => __('Hide Header Row', 'ninja-tables')],
            'show_row_data_modal'    => ['section' => 'features', 'format' => 'yesno', 'label' => __('Enable Row Details Modal', 'ninja-tables')],
            'hide_all_borders'       => ['section' => 'features', 'format' => 'bool', 'label' => __('Hide All Borders', 'ninja-tables')],
            'hide_on_empty'          => ['section' => 'features', 'format' => 'bool', 'label' => __('Hide empty items on responsive breakdown', 'ninja-tables'), 'pro' => true],
            'hide_responsive_labels' => ['section' => 'features', 'format' => 'bool', 'label' => __('Hide Labels on responsive breakdown', 'ninja-tables'), 'pro' => true],

            // Pagination
            'show_all'            => ['section' => 'pagination', 'format' => 'onezero', 'label' => __('Hide Pagination (Show all data at once)', 'ninja-tables')],
            'perPage'             => ['section' => 'pagination', 'format' => 'text', 'control' => 'number', 'label' => __('Pagination Items Per Page', 'ninja-tables'), 'default' => '20', 'condition' => ['nt_show_all!' => 'yes']],
            'pagination_position' => ['section' => 'pagination', 'format' => 'select', 'label' => __('Pagination Position', 'ninja-tables'), 'options' => $positions, 'default' => 'right', 'condition' => ['nt_show_all!' => 'yes']],
            'paginate_to_top'     => ['section' => 'pagination', 'format' => 'bool', 'label' => __('Scroll to table top for pagination change', 'ninja-tables'), 'pro' => true, 'condition' => ['nt_show_all!' => 'yes']],
            'show_pager'          => ['section' => 'pagination', 'format' => 'bool', 'label' => __('Show page size changer', 'ninja-tables'), 'pro' => true, 'condition' => ['nt_show_all!' => 'yes']],
            'paze_sizes'          => ['section' => 'pagination', 'format' => 'text', 'label' => __('Page Sizes (Comma-separated)', 'ninja-tables'), 'default' => '10,20,50,100', 'pro' => true, 'condition' => ['nt_show_all!' => 'yes', 'nt_show_pager' => 'yes']],

            // Search
            'search_position'      => ['section' => 'search', 'format' => 'select', 'label' => __('Search Bar Position', 'ninja-tables'), 'options' => ['' => __('Default', 'ninja-tables')] + $positions, 'default' => '', 'pro' => true],
            'nt_search_full_width' => ['section' => 'search', 'format' => 'bool', 'label' => __('Full-width Search Input', 'ninja-tables'), 'pro' => true],

            // Sorting (the editor narrows sorting_type and fills sorting_column per table).
            // Defaults below are what the renderers use when a table never saved the key.
            'sorting_type'      => ['section' => 'sorting', 'format' => 'select', 'label' => __('Sorting', 'ninja-tables'), 'options' => [
                'by_created_at' => __('Created at', 'ninja-tables'),
                'by_column'     => __('By Column', 'ninja-tables'),
                'manual_sort'   => __('Manual Sort', 'ninja-tables'),
            ]],
            'default_sorting'   => ['section' => 'sorting', 'format' => 'select', 'label' => __('Sort Type', 'ninja-tables'), 'options' => [
                'new_first' => __('Newest First', 'ninja-tables'),
                'old_first' => __('Oldest First', 'ninja-tables'),
            ], 'condition' => ['nt_sorting_type' => ['', 'by_created_at']]],
            'sorting_column'    => ['section' => 'sorting', 'format' => 'select', 'label' => __('Column', 'ninja-tables'), 'options' => [], 'default' => '', 'condition' => ['nt_sorting_type' => 'by_column']],
            'sorting_column_by' => ['section' => 'sorting', 'format' => 'select', 'label' => __('Sort Order', 'ninja-tables'), 'options' => [
                'ASC'  => __('Ascending', 'ninja-tables'),
                'DESC' => __('Descending', 'ninja-tables'),
            ], 'default' => 'ASC', 'condition' => ['nt_sorting_type' => 'by_column']],

            // Totals & Grouping (the editor fills the column lists per table, see editorPayload()).
            'totals_row'     => ['section' => 'totals', 'format' => 'yesno', 'label' => __('Totals Row', 'ninja-tables'), 'pro' => true],
            'totals_columns' => ['section' => 'totals', 'format' => 'totals', 'label' => __('Column Totals', 'ninja-tables'), 'description' => __('Calculated from all rows matching the search and filters, across all pages. Only Numeric columns can have a total.', 'ninja-tables'), 'pro' => true, 'condition' => ['nt_totals_row' => 'yes', self::NUMBERS => 'yes']],
            'row_grouping'   => ['section' => 'totals', 'format' => 'yesno', 'label' => __('Row Grouping', 'ninja-tables'), 'pro' => true],
            'group_by'       => ['section' => 'totals', 'format' => 'select', 'label' => __('Group by', 'ninja-tables'), 'options' => [], 'default' => '', 'description' => __('Rows with the same value sit under one heading. The column itself is hidden.', 'ninja-tables'), 'pro' => true, 'condition' => ['nt_row_grouping' => 'yes', self::GROUPABLE => 'yes']],
            // A table that never saved it shows the count (the renderers hide it only on 'no').
            'group_count'    => ['section' => 'totals', 'format' => 'yesno', 'label' => __('Show Row Count', 'ninja-tables'), 'default' => 'yes', 'pro' => true, 'condition' => ['nt_row_grouping' => 'yes', self::GROUPABLE => 'yes']],

            // Sticky & Row Details
            'expand_type'              => ['section' => 'sticky', 'format' => 'select', 'label' => __('Row Details (Responsive Drawer)', 'ninja-tables'), 'options' => [
                'default'     => __('Default', 'ninja-tables'),
                'expandFirst' => __('Expand First', 'ninja-tables'),
                'expandAll'   => __('Expand All', 'ninja-tables'),
            ], 'default' => 'default', 'pro' => true],
            'togglePosition'           => ['section' => 'sticky', 'format' => 'select', 'label' => __('Toggle Button Position', 'ninja-tables'), 'options' => [
                'first' => __('First Column', 'ninja-tables'),
                'last'  => __('Last Column', 'ninja-tables'),
            ], 'default' => 'first'],
            'sticky_first_column'      => ['section' => 'sticky', 'format' => 'yesno', 'label' => __('Sticky First Column', 'ninja-tables'), 'pro' => true],
            'sticky_header'            => ['section' => 'sticky', 'format' => 'yesno', 'label' => __('Sticky Header', 'ninja-tables'), 'pro' => true],
            'sticky_header_offset'     => ['section' => 'sticky', 'format' => 'text', 'label' => __('Sticky Offset', 'ninja-tables'), 'description' => __('Offset in px or jQuery selector for sticky header', 'ninja-tables'), 'default' => '0', 'pro' => true, 'condition' => ['nt_sticky_header' => 'yes']],
            'disable_sticky_on_mobile' => ['section' => 'sticky', 'format' => 'yesno', 'label' => __('Disable Sticky on Mobile', 'ninja-tables'), 'pro' => true, 'condition' => ['nt_sticky_header' => 'yes']],

            // Stackable
            // Control key stays nt_stackable so widgets saved before keep their value.
            'stackable'          => ['section' => 'stackable', 'format' => 'yesno', 'label' => __('Enable Small-Screen Layout', 'ninja-tables')],
            // Both engines. No "Table default" choice: a missing stack_mode is Stack (see withTableDefault).
            'stack_mode'         => ['section' => 'stackable', 'format' => 'select', 'label' => __('Layout', 'ninja-tables'), 'options' => [
                'card' => __('Stack', 'ninja-tables'),
                'flip' => __('Flip', 'ninja-tables'),
            ], 'default' => 'card', 'condition' => ['nt_stackable' => 'yes']],
            'stacks_devices'     => ['section' => 'stackable', 'format' => 'multi', 'label' => __('Target Devices', 'ninja-tables'), 'options' => [
                'xs' => __('Mobile', 'ninja-tables'),
                'sm' => __('Tablet', 'ninja-tables'),
                'md' => __('Laptop', 'ninja-tables'),
                'lg' => __('Large Devices (iMac)', 'ninja-tables'),
            ], 'condition' => ['nt_stackable' => 'yes']],
            'stacks_appearances' => ['section' => 'stackable', 'format' => 'multi', 'label' => __('Stacked Appearance', 'ninja-tables'), 'options' => [
                'hide_stacked_th'              => __('Hide column headings', 'ninja-tables'),
                'ninja_stacked_no_cell_border' => __('Hide internal borders', 'ninja-tables'),
            ], 'condition' => ['nt_stackable' => 'yes', 'nt_stack_mode!' => 'flip']],

            // Colors (the preset list is per engine, see engineFields())
            'table_color_type' => ['section' => 'colors', 'format' => 'select', 'label' => __('Color Scheme', 'ninja-tables'), 'options' => [
                'pre_defined_color' => __('Pre Defined Scheme', 'ninja-tables'),
                'custom_color'      => __('Custom Scheme', 'ninja-tables'),
            ], 'default' => 'pre_defined_color'],
        ],
            $colorRows(__('Search Bar', 'ninja-tables'), [
                'table_search_color_primary'   => __('Background', 'ninja-tables'),
                'table_search_color_secondary' => __('Icon', 'ninja-tables'),
                'table_search_color_border'    => __('Border', 'ninja-tables'),
            ], $custom),
            $colorRows(__('Header', 'ninja-tables'), [
                'table_header_color_primary'   => __('Background', 'ninja-tables'),
                'table_color_header_secondary' => __('Text', 'ninja-tables'),
                'table_color_header_border'    => __('Border', 'ninja-tables'),
            ], $custom),
            $colorRows(__('Body', 'ninja-tables'), [
                'table_color_primary'         => __('Background', 'ninja-tables'),
                'table_color_secondary'       => __('Text', 'ninja-tables'),
                'table_color_border'          => __('Border', 'ninja-tables'),
                'table_color_primary_hover'   => __('Hover Background', 'ninja-tables'),
                'table_color_secondary_hover' => __('Hover Text', 'ninja-tables'),
                'table_color_border_hover'    => __('Hover Border', 'ninja-tables'),
            ], $custom),
            [
                'alternate_color_status' => ['section' => 'colors', 'format' => 'yesno', 'label' => __('Use Alternate Color Schema for Table Rows', 'ninja-tables'), 'pro' => true, 'condition' => $custom],
            ],
            $colorRows(__('Odd Row', 'ninja-tables'), [
                'table_alt_2_color_primary'   => __('Background', 'ninja-tables'),
                'table_alt_2_color_secondary' => __('Text', 'ninja-tables'),
                'table_alt_2_color_hover'     => __('Hover Background', 'ninja-tables'),
            ], $altRows),
            $colorRows(__('Even Row', 'ninja-tables'), [
                'table_alt_color_primary'   => __('Background', 'ninja-tables'),
                'table_alt_color_secondary' => __('Text', 'ninja-tables'),
                'table_alt_color_hover'     => __('Hover Background', 'ninja-tables'),
            ], $altRows),
            $colorRows(__('Footer', 'ninja-tables'), [
                'table_footer_bg'     => __('Background', 'ninja-tables'),
                'table_footer_active' => __('Active', 'ninja-tables'),
                'table_footer_border' => __('Border', 'ninja-tables'),
            ], $custom),
            [
                // Font & Custom Class
                'extra_css_class'   => ['section' => 'font', 'format' => 'text', 'label' => __('Extra CSS Class for Table', 'ninja-tables'), 'default' => ''],
                'table_font_family' => ['section' => 'font', 'format' => 'select', 'label' => __('Font Family', 'ninja-tables'), 'options' => [
                    'inherit'       => __('Theme font', 'ninja-tables'),
                    'cursive'       => 'cursive',
                    'fantasy'       => 'fantasy',
                    'monospace'     => 'monospace',
                    'sans-serif'    => 'sans-serif',
                    'serif'         => 'serif',
                    'system-ui'     => 'system-ui',
                    'ui-monospace'  => 'ui-monospace',
                    'ui-rounded'    => 'ui-rounded',
                    'ui-sans-serif' => 'ui-sans-serif',
                    'ui-serif'      => 'ui-serif',
                ], 'default' => 'inherit'],
                'table_font_size'   => ['section' => 'font', 'format' => 'px', 'label' => __('Font Size', 'ninja-tables'), 'default' => ''],
            ]
        ));
    }

    /**
     * Dropdowns get a "Table default" choice, shown when the table never saved the setting.
     * What a missing setting does differs by engine and data source (e.g. row order), so the
     * panel never guesses; leaving "Table default" writes nothing, any real choice is saved.
     */
    protected static function withTableDefault(array $fields)
    {
        foreach ($fields as $key => $field) {
            // Colour type has one rule for a missing value (TableCssHelper::normalizeColorType);
            // so has stack_mode (missing = card, RenderConfig::stackable). A missing group_by
            // groups nothing, and the editor gives it the table's own column list.
            if ($field['format'] !== 'select' || array_key_exists('', $field['options']) || in_array($key, ['table_color_type', 'stack_mode', 'group_by'], true)) {
                continue;
            }
            $fields[$key]['options'] = ['' => __('Table default', 'ninja-tables')] + $field['options'];
            $fields[$key]['default'] = '';
            $fields[$key]['tableDefault'] = true;
        }

        return $fields;
    }

    /**
     * Totals Row choices, as in the Appearance tab. 'none' is never saved.
     */
    public static function totalFunctions()
    {
        return [
            'sum'   => __('Sum', 'ninja-tables'),
            'avg'   => __('Average', 'ninja-tables'),
            'min'   => __('Lowest', 'ninja-tables'),
            'max'   => __('Highest', 'ninja-tables'),
            'count' => __('Count', 'ninja-tables'),
        ];
    }

    /**
     * Fields that exist once per engine (styling library, styles, colour preset).
     * Control names: nt_css_lib__{engine}, nt_styles__{engine}__{lib}, nt_table_color__{engine}.
     */
    public static function engineFields()
    {
        $fields = [];

        foreach (static::libraries() as $engine => $library) {
            $engineCondition = [static::LIBRARY => $engine];

            $libOptions = [];
            foreach ($library['css_libs'] as $libKey => $lib) {
                $libOptions[$libKey] = $lib['title'];
            }

            $fields["nt_css_lib__{$engine}"] = [
                'section'   => 'library',
                'label'     => __('Styling Library', 'ninja-tables'),
                'control'   => 'select',
                'options'   => $libOptions,
                'default'   => (string) key($libOptions),
                'condition' => $engineCondition,
            ];

            foreach ($library['css_libs'] as $libKey => $lib) {
                $fields["nt_styles__{$engine}__{$libKey}"] = [
                    'section'   => 'library',
                    'label'     => __('Styles', 'ninja-tables'),
                    'control'   => 'multi',
                    'options'   => $lib['styles'],
                    'condition' => $engineCondition + ["nt_css_lib__{$engine}" => $libKey],
                ];
            }

            $fields["nt_table_color__{$engine}"] = [
                'section'   => 'colors',
                'label'     => __('Preset', 'ninja-tables'),
                'control'   => 'select',
                'options'   => $library['colors'],
                'default'   => 'ninja_no_color_table',
                'condition' => $engineCondition + ['nt_table_color_type' => 'pre_defined_color'],
            ];
        }

        return $fields;
    }

    /**
     * Plain fields this site can edit: Pro-only ones need Pro, as in the block.
     */
    public static function editableFields()
    {
        $hasPro = Pro::active();

        return array_filter(static::fields(), function ($field) use ($hasPro) {
            return $hasPro || empty($field['pro']);
        });
    }

    /**
     * The default an Elementor control gets for a field. TableWidget registers controls with
     * it, and withDefaults() puts it back: Elementor leaves default values out of saved data.
     *
     * @param array  $field
     * @param string $type format, or the engine field's control
     * @return mixed
     */
    public static function controlDefault(array $field, $type)
    {
        switch ($type) {
            case 'bool':
            case 'yesno':
            case 'onezero':
                return '';
            case 'multi':
            case 'totals':
                return [];
            case 'px':
                return ['unit' => 'px', 'size' => ''];
            default:
                return isset($field['default']) ? $field['default'] : '';
        }
    }

    /**
     * A widget's saved settings with every design control Elementor left out (because it held
     * its default) filled back in, so "switched off" and "back to default" are written too.
     */
    public static function withDefaults(array $controls)
    {
        foreach (static::editableFields() as $key => $field) {
            $name = static::PREFIX . $key;
            if (!array_key_exists($name, $controls)) {
                $controls[$name] = static::controlDefault($field, $field['format']);
            }
        }

        foreach (static::engineFields() as $name => $field) {
            if (!array_key_exists($name, $controls)) {
                $controls[$name] = static::controlDefault($field, $field['control']);
            }
        }

        return $controls;
    }

    /**
     * Table settings → control values (what the editor puts in the panel).
     *
     * @param array $settings The table's admin-scope settings.
     * @return array control name => value
     */
    public static function toControls(array $settings)
    {
        $values = [];

        // A missing colour type resolves the way the renderers resolve it.
        if (empty($settings['table_color_type'])) {
            TableCssHelper::normalizeColorType($settings);
        }

        foreach (static::editableFields() as $key => $field) {
            $value = array_key_exists($key, $settings) ? $settings[$key] : Arr::get($field, 'default', '');
            $values[static::PREFIX . $key] = static::toControlValue($field['format'], $value, $field);
        }

        $engine = static::engine($settings);

        // Anything but 'flip' renders as Stack (both engines), so the panel says so.
        if (array_key_exists(static::PREFIX . 'stack_mode', $values)) {
            $values[static::PREFIX . 'stack_mode'] = static::stackMode(Arr::get($settings, 'stack_mode'));
        }
        $library = static::libraries()[$engine];
        $cssLib = isset($library['css_libs'][Arr::get($settings, 'css_lib')]) ? $settings['css_lib'] : (string) key($library['css_libs']);
        $classes = static::currentClasses($settings);

        $values[static::LIBRARY] = $engine;
        $values["nt_css_lib__{$engine}"] = $cssLib;
        foreach ($library['css_libs'] as $libKey => $lib) {
            $values["nt_styles__{$engine}__{$libKey}"] = array_values(array_intersect($classes, array_keys($lib['styles'])));
        }
        $color = Arr::get($settings, 'table_color');
        $values["nt_table_color__{$engine}"] = isset($library['colors'][$color]) ? $color : 'ninja_no_color_table';

        return $values;
    }

    /**
     * Control values → table settings. Only for a widget whose values were loaded for $tableId.
     *
     * @param array $controls widget settings
     * @param array $current  the table's current admin-scope settings (for css_classes)
     * @return array table settings to write
     */
    public static function fromControls(array $controls, array $current)
    {
        $settings = [];

        foreach (static::editableFields() as $key => $field) {
            $name = static::PREFIX . $key;
            if (!array_key_exists($name, $controls)) {
                continue;
            }
            if (!empty($field['tableDefault']) && (string) $controls[$name] === '') {
                // "Table default": no saved value. Written (as a removal) only when the user
                // picked it for a setting the table had saved; editedKeys() decides that.
                $settings[$key] = null;
                continue;
            }
            $settings[$key] = static::fromControlValue($field['format'], $controls[$name]);
        }

        // Only the two layouts the renderers know are ever saved.
        if (array_key_exists('stack_mode', $settings)) {
            $settings['stack_mode'] = static::stackMode($settings['stack_mode']);
        }

        $engine = static::engine($current);
        $library = static::libraries()[$engine];

        $cssLib = Arr::get($controls, "nt_css_lib__{$engine}");
        if (isset($library['css_libs'][$cssLib])) {
            $settings['css_lib'] = $cssLib;

            $stylesName = "nt_styles__{$engine}__{$cssLib}";
            if (array_key_exists($stylesName, $controls)) {
                // Swap only this library's style classes; any other class the table carries stays.
                $styleKeys = array_keys($library['css_libs'][$cssLib]['styles']);
                $chosen = array_values(array_intersect((array) $controls[$stylesName], $styleKeys));
                $kept = array_values(array_diff(static::currentClasses($current), $styleKeys));
                $settings['css_classes'] = array_values(array_unique(array_merge($kept, $chosen)));
            }
        }

        $color = Arr::get($controls, "nt_table_color__{$engine}");
        if (isset($library['colors'][$color])) {
            $settings['table_color'] = $color;
        }

        return $settings;
    }

    /**
     * The keys of $wanted the user actually changed in the panel.
     *
     * Compared with what the untouched panel would save for $current, not with $current
     * itself: the panel shows defaults for keys a table never stored and the engine's own
     * library for an old css_lib, and an untouched save must write none of those.
     */
    public static function changed(array $wanted, array $current)
    {
        $baseline = static::fromControls(static::toControls($current), $current);
        $fields = static::fields();
        $changed = [];

        foreach ($wanted as $key => $value) {
            if ($value === null) {
                if (array_key_exists($key, $current)) {
                    $changed[$key] = null; // remove the saved setting
                }
                continue;
            }
            if (!array_key_exists($key, $baseline) || $baseline[$key] === null) {
                $changed[$key] = $value;
                continue;
            }

            $format = isset($fields[$key]) ? $fields[$key]['format'] : '';
            if (in_array($format, ['bool', 'yesno', 'onezero'], true)) {
                $same = static::isOn($baseline[$key]) === static::isOn($value);
            } elseif ($format === 'totals') {
                // column => function: the pairs matter, not their order.
                $same = static::totalsKey($baseline[$key]) === static::totalsKey($value);
            } elseif (is_array($value) || is_array($baseline[$key])) {
                // Lists (styles, devices) are sets: order does not matter.
                $a = static::normalize((array) $baseline[$key]);
                $b = static::normalize((array) $value);
                sort($a);
                sort($b);
                $same = $a === $b;
            } else {
                $same = static::normalize($baseline[$key]) === static::normalize($value);
            }

            if (!$same) {
                $changed[$key] = $value;
            }
        }

        return $changed;
    }

    /**
     * Whether a widget's settings hold values loaded for its current table.
     */
    public static function isLoaded(array $controls)
    {
        $tableId = absint(Arr::get($controls, 'table_id'));

        return $tableId
            && Arr::get($controls, static::STATE) === 'ready'
            && is_string(Arr::get($controls, static::LOADED))
            && hash_equals(static::marker($tableId, $controls[static::LOADED]), (string) Arr::get($controls, static::SEEDED));
    }

    /**
     * The load marker the editor gets with a table's values: "<table id>:<signature>".
     * Signed for this site, user, table and the exact values loaded, so values that did not
     * come from this user's panel (an imported template, a widget pasted from elsewhere,
     * hand-made data) never write to a table or change its preview.
     *
     * @param int    $tableId
     * @param string $loaded the nt_loaded JSON the panel was given
     */
    public static function marker($tableId, $loaded)
    {
        $tableId = absint($tableId);

        return $tableId . ':' . wp_hash('ninja_tables_elementor_design|' . get_current_user_id() . '|' . $tableId . '|' . md5((string) $loaded));
    }

    /**
     * Unsaved panel values merged over the table's settings, for the editor preview.
     */
    public static function previewSettings(array $controls, array $tableSettings)
    {
        if (!static::isLoaded($controls)) {
            return $tableSettings;
        }

        // Only what the user changed in the panel: untouched controls may show "Table default"
        // or a value the table never stored, and must not change how it renders.
        $edited = array_flip(static::editedKeys(static::withDefaults($controls), $tableSettings));

        $preview = array_merge($tableSettings, static::withEditedTotals(array_intersect_key(static::fromControls($controls, $tableSettings), $edited), $controls, $tableSettings));

        return array_filter($preview, function ($value) {
            return $value !== null;
        });
    }

    /**
     * elementor/document/save/data: write each loaded widget's changes back to its table,
     * then drop every nt_* value from the saved page.
     *
     * @param array $data       the document data Elementor is about to save
     * @param bool  $isAutosave autosaves never write to the table
     * @return array
     */
    public static function onDocumentSave(array $data, $isAutosave = false)
    {
        if (empty($data['elements']) || !is_array($data['elements'])) {
            return $data;
        }

        $data['elements'] = static::walk($data['elements'], $isAutosave);

        return $data;
    }

    protected static function walk(array $elements, $isAutosave)
    {
        foreach ($elements as $index => $element) {
            if (!is_array($element)) {
                continue;
            }

            if (Arr::get($element, 'widgetType') === 'ninja-tables' && isset($element['settings']) && is_array($element['settings'])) {
                if (!$isAutosave && static::isLoaded($element['settings'])) {
                    static::writeBack(static::withDefaults($element['settings']));
                }
                $elements[$index]['settings'] = static::strip($element['settings']);
            }

            if (!empty($element['elements']) && is_array($element['elements'])) {
                $elements[$index]['elements'] = static::walk($element['elements'], $isAutosave);
            }
        }

        return $elements;
    }

    /**
     * Write one widget's changed values to its table. TableSettingsWriter checks the role.
     */
    public static function writeBack(array $controls)
    {
        $tableId = absint(Arr::get($controls, 'table_id'));
        if (!$tableId || ninja_table_get_data_provider($tableId) === 'drag_and_drop') {
            return false;
        }

        $current = ninja_table_get_table_settings($tableId, 'admin');
        $current = is_array($current) ? $current : [];

        // Only what the user changed since the panel loaded: anything else may have been
        // changed on the table since, and must not be put back to the loaded value.
        $keys = static::editedKeys($controls, $current);
        if (!$keys) {
            return false;
        }

        $wanted = static::withEditedTotals(array_intersect_key(static::fromControls($controls, $current), array_flip($keys)), $controls, $current);
        $changed = static::changed($wanted, $current);

        return $changed ? TableSettingsWriter::merge($tableId, $changed) : false;
    }

    /**
     * Column Totals edits applied column by column to the table's current totals: a column the
     * user did not change keeps whatever the table holds now, even if it changed elsewhere
     * after the panel loaded.
     */
    protected static function withEditedTotals(array $wanted, array $controls, array $current)
    {
        if (!array_key_exists('totals_columns', $wanted) || !is_array($wanted['totals_columns'])) {
            return $wanted;
        }

        $loadedValues = json_decode((string) Arr::get($controls, static::LOADED), true);
        $loaded = static::totalsFromRows(is_array($loadedValues) ? Arr::get($loadedValues, static::PREFIX . 'totals_columns', []) : []);
        $edited = $wanted['totals_columns'];
        $merged = static::cleanTotals(Arr::get($current, 'totals_columns', []));

        foreach (array_unique(array_merge(array_keys($loaded), array_keys($edited))) as $column) {
            $column = (string) $column;
            $was = isset($loaded[$column]) ? $loaded[$column] : null;
            $now = isset($edited[$column]) ? $edited[$column] : null;
            if ($was === $now) {
                continue;
            }
            if ($now === null) {
                unset($merged[$column]);
            } else {
                $merged[$column] = $now;
            }
        }

        $wanted['totals_columns'] = $merged;

        return $wanted;
    }

    /**
     * Table setting keys whose controls differ from the values loaded into the panel.
     */
    public static function editedKeys(array $controls, array $current)
    {
        $loaded = json_decode((string) Arr::get($controls, static::LOADED), true);
        if (!is_array($loaded)) {
            return [];
        }

        $keys = [];

        foreach (static::editableFields() as $key => $field) {
            $name = static::PREFIX . $key;
            if (static::controlChanged($controls, $loaded, $name, static::controlDefault($field, $field['format']))) {
                $keys[] = $key;
            }
        }

        $engine = static::engine($current);
        foreach (static::engineFields() as $name => $field) {
            if (strpos($name, '__' . $engine) === false
                || !static::controlChanged($controls, $loaded, $name, static::controlDefault($field, $field['control']))) {
                continue;
            }
            if (strpos($name, 'nt_css_lib__') === 0) {
                $keys[] = 'css_lib';
            } elseif (strpos($name, 'nt_styles__') === 0) {
                $keys[] = 'css_classes';
            } else {
                $keys[] = 'table_color';
            }
        }

        return array_values(array_unique($keys));
    }

    protected static function controlChanged(array $controls, array $loaded, $name, $default)
    {
        $now = array_key_exists($name, $controls) ? $controls[$name] : $default;
        $was = array_key_exists($name, $loaded) ? $loaded[$name] : $default;

        return static::controlKey($now) !== static::controlKey($was);
    }

    // Comparable form of a control value: lists as sets, sliders by size.
    protected static function controlKey($value)
    {
        if (is_array($value) && array_key_exists('size', $value)) {
            return 'px:' . (string) $value['size'];
        }
        // Repeater rows (Column Totals): compared by what they save, not by row IDs or order.
        if (is_array($value) && $value && is_array(reset($value))) {
            return 'totals:' . static::totalsKey(static::fromControlValue('totals', $value));
        }
        if (is_array($value)) {
            $list = array_map('strval', $value);
            sort($list);
            return 'list:' . implode('|', $list);
        }

        return 's:' . (string) $value;
    }

    /**
     * Widget settings without any design value: only table_id and Elementor's own keys stay.
     */
    public static function strip(array $settings)
    {
        foreach (array_keys($settings) as $key) {
            if (strpos((string) $key, static::PREFIX) === 0) {
                unset($settings[$key]);
            }
        }

        return $settings;
    }

    /**
     * What the editor gets when a widget panel opens or its table changes.
     *
     * @return array{state:string, values?:array, sortTypes?:array, sortColumns?:array, groupColumns?:array, totalColumns?:array}
     */
    public static function editorPayload($tableId)
    {
        // Role first: a non-manager learns nothing, not even whether the ID is a table.
        if (!current_user_can(ninja_table_admin_role())) {
            return ['state' => 'denied'];
        }

        $tableId = absint($tableId);
        $table = $tableId ? get_post($tableId) : null;

        if (!$table || $table->post_type !== 'ninja-table') {
            return ['state' => 'missing'];
        }

        if (ninja_table_get_data_provider($tableId) === 'drag_and_drop') {
            return ['state' => 'builder'];
        }

        $settings = ninja_table_get_table_settings($tableId, 'admin');
        $settings = is_array($settings) ? $settings : [];

        $columns = (array) ninja_table_get_table_columns($tableId, 'admin');

        // Same "Table default" choice the registered control has; this list replaces its options.
        $sortColumns = ['' => __('Table default', 'ninja-tables')];
        foreach ($columns as $column) {
            if (static::hasKey($column)) {
                // Elementor's select prints option labels as HTML.
                $sortColumns[$column['key']] = static::columnLabel($column);
            }
        }

        // Same rule as the block: created-at and manual sorting only where the table supports them.
        $provider = ninja_table_get_data_provider($tableId);
        $tableInfo = apply_filters('ninja_tables_get_table_' . $provider, $table);

        $sortTypes = ['' => __('Table default', 'ninja-tables')];
        if (!empty($tableInfo->isCreatedSortable) || Arr::get($settings, 'sorting_type') === 'by_created_at') {
            $sortTypes['by_created_at'] = __('Created at', 'ninja-tables');
        }
        $sortTypes['by_column'] = __('By Column', 'ninja-tables');
        if (!empty($tableInfo->isSortable)) {
            $sortTypes['manual_sort'] = __('Manual Sort', 'ninja-tables');
        }

        // Totals and grouping use the columns visitors see in the table, as the Appearance tab
        // and the renderers do: not hidden, not "Details only". Totals: Numeric ones only.
        $groupColumns = ['' => __('Select a column', 'ninja-tables')];
        $totalColumns = ['' => __('Select a column', 'ninja-tables')];
        foreach ((array) RowDetails::publicColumns($columns, $tableId) as $column) {
            if (!static::hasKey($column) || Arr::get($column, 'breakpoints') === 'hidden') {
                continue;
            }
            $label = static::columnLabel($column);
            $groupColumns[$column['key']] = $label;
            if (Arr::get($column, 'data_type') === 'number') {
                $totalColumns[$column['key']] = $label;
            }
        }

        $values = static::toControls($settings);
        $loaded = wp_json_encode($values);

        return [
            'state'       => 'ready',
            'values'      => $values + static::columnFlags($totalColumns, $groupColumns) + [
                static::STATE   => 'ready',
                static::LOADED  => $loaded,
                static::SEEDED => static::marker($tableId, $loaded),
            ],
            'sortTypes'    => $sortTypes,
            'sortColumns'  => $sortColumns,
            'groupColumns' => $groupColumns,
            'totalColumns' => $totalColumns,
            // The editor refreshes these (with the lists) when a loaded widget reopens.
            'flags'        => static::columnFlags($totalColumns, $groupColumns),
        ];
    }

    /**
     * Which notes the Totals & Grouping section shows. Each list starts with its placeholder.
     * Grouping hides the grouped column, so the renderers need another visible one
     * (DataTablesRenderer::groupingConfig).
     */
    protected static function columnFlags(array $totalColumns, array $groupColumns)
    {
        return [
            static::NUMBERS   => count($totalColumns) > 1 ? 'yes' : '',
            static::GROUPABLE => count($groupColumns) > 2 ? 'yes' : '',
        ];
    }

    // A column key may be "0" (a CSV header), so only a missing or empty key is skipped.
    protected static function hasKey($column)
    {
        return is_array($column) && isset($column['key']) && is_scalar($column['key']) && (string) $column['key'] !== '';
    }

    protected static function columnLabel(array $column)
    {
        $name = isset($column['name']) && is_scalar($column['name']) ? (string) $column['name'] : '';

        return esc_html($name !== '' ? $name : (string) $column['key']);
    }

    protected static function engine(array $settings)
    {
        return Arr::get($settings, 'library') === 'datatables' ? 'datatables' : 'footable';
    }

    /**
     * Small-screen layout: 'flip' or 'card', the same rule as RenderConfig (missing = card).
     */
    protected static function stackMode($value)
    {
        return $value === 'flip' ? 'flip' : 'card';
    }

    /**
     * The table's style classes as its engine renders them: DataTables maps legacy FooTable
     * classes (selectable → dt_hover …) and drops the rest, as the renderer and admin save do.
     */
    protected static function currentClasses(array $settings)
    {
        if (static::engine($settings) === 'datatables') {
            $settings = TableSettings::normalizeDataTablesCssClasses($settings);
        }

        return static::classList(Arr::get($settings, 'css_classes', []));
    }

    protected static function classList($classes)
    {
        if (is_string($classes)) {
            $classes = preg_split('/\s*,\s*/', $classes);
        }

        return array_values(array_filter(array_map('strval', (array) $classes), function ($class) {
            return $class !== '';
        }));
    }

    protected static function isOn($value)
    {
        return $value === true || $value === 1 || in_array($value, ['true', '1', 'yes'], true);
    }

    protected static function toControlValue($format, $value, array $field)
    {
        switch ($format) {
            case 'bool':
            case 'yesno':
            case 'onezero':
                return static::isOn($value) ? 'yes' : '';
            case 'multi':
                return static::classList($value);
            case 'totals':
                return static::totalsToRows($value);
            case 'px':
                // No size saved means the table prints none; the slider stays empty.
                $size = intval($value);
                return ['unit' => 'px', 'size' => $size > 0 ? $size : ''];
            default:
                return is_scalar($value) ? (string) $value : (string) Arr::get($field, 'default', '');
        }
    }

    protected static function fromControlValue($format, $value)
    {
        switch ($format) {
            case 'bool':
                return $value === 'yes';
            case 'yesno':
                return $value === 'yes' ? 'yes' : 'no';
            case 'onezero':
                return $value === 'yes' ? '1' : '0';
            case 'multi':
                return static::classList($value);
            case 'totals':
                return static::totalsFromRows($value);
            case 'px':
                $size = intval(is_array($value) ? Arr::get($value, 'size', '') : $value);
                return $size > 0 ? min(50, $size) : '';
            default:
                return is_scalar($value) ? (string) $value : '';
        }
    }

    /**
     * Saved totals_columns (column key => function) as repeater rows. Each row's _id comes
     * from its column, so loading the same table twice gives the same rows.
     */
    protected static function totalsToRows($map)
    {
        $rows = [];
        foreach (static::cleanTotals($map) as $column => $fn) {
            $rows[] = ['_id' => 'nt' . substr(md5($column), 0, 7), 'column' => $column, 'fn' => $fn];
        }

        return $rows;
    }

    /**
     * Repeater rows → totals_columns. Rows without a column or with an unknown function are
     * dropped; a column picked twice keeps its last row, as a map can hold it once.
     */
    protected static function totalsFromRows($rows)
    {
        $map = [];
        foreach ((array) $rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $column = Arr::get($row, 'column');
            // Elementor leaves a row's default (Sum) out of the saved data.
            $fn = array_key_exists('fn', $row) ? $row['fn'] : 'sum';
            if (is_scalar($column) && (string) $column !== '' && is_string($fn) && isset(static::totalFunctions()[$fn])) {
                $map[(string) $column] = $fn;
            }
        }

        return $map;
    }

    protected static function cleanTotals($map)
    {
        $clean = [];
        foreach ((is_array($map) ? $map : []) as $column => $fn) {
            if ((string) $column !== '' && is_string($fn) && isset(static::totalFunctions()[$fn])) {
                $clean[(string) $column] = $fn;
            }
        }

        return $clean;
    }

    protected static function totalsKey($map)
    {
        $map = static::cleanTotals($map);
        ksort($map, SORT_STRING);

        return wp_json_encode($map);
    }

    protected static function normalize($value)
    {
        if (is_bool($value)) {
            return $value ? '1' : '';
        }

        if (is_array($value)) {
            return array_map([static::class, 'normalize'], $value);
        }

        return (string) $value;
    }
}
