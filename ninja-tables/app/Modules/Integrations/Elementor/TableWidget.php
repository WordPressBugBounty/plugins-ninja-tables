<?php

namespace NinjaTables\App\Modules\Integrations\Elementor;

if (!defined('ABSPATH')) {
    exit;
}

use Elementor\Controls_Manager;
use Elementor\Plugin;
use Elementor\Repeater;
use Elementor\Widget_Base;
use NinjaTables\App\Helper\Pro;

/**
 * Elementor widget that shows one Ninja Table. It renders the same shortcode a
 * page would use, so the table looks and behaves exactly as it does elsewhere.
 * Loaded only from ElementorIntegration::registerWidget().
 */
class TableWidget extends Widget_Base
{
    public function get_name()
    {
        return 'ninja-tables';
    }

    public function get_title()
    {
        return __('Ninja Tables', 'ninja-tables');
    }

    public function get_icon()
    {
        return 'eicon-table';
    }

    public function get_categories()
    {
        return ['general'];
    }

    public function get_keywords()
    {
        return ['ninja', 'table', 'tables', 'data table', 'datatable', 'pricing table', 'comparison'];
    }

    // Table rows change outside Elementor, so Elementor must never cache this widget's HTML.
    protected function is_dynamic_content(): bool
    {
        return true;
    }

    protected function register_controls()
    {
        $this->start_controls_section('section_table', [
            'label' => __('Table', 'ninja-tables'),
        ]);

        $tables = $this->getTables();

        $this->add_control('table_id', [
            'label'          => __('Select a Table', 'ninja-tables'),
            'type'           => Controls_Manager::SELECT2,
            'label_block'    => true,
            'options'        => $tables,
            'default'        => '',
            'select2options' => [
                'placeholder' => __('Search tables by name or ID', 'ninja-tables'),
            ],
        ]);

        $tablesUrl = admin_url('admin.php?page=ninja_tables#/');
        $createUrl = admin_url('admin.php?page=ninja_tables#/create');

        $this->add_control('table_links', [
            'type'            => Controls_Manager::RAW_HTML,
            'raw'             => $tables
                ? sprintf(
                    '<a href="%1$s" target="_blank" rel="noopener">%2$s</a> &middot; <a href="%3$s" target="_blank" rel="noopener">%4$s</a>',
                    esc_url($tablesUrl),
                    esc_html__('All Tables', 'ninja-tables'),
                    esc_url($createUrl),
                    esc_html__('Create a Table', 'ninja-tables')
                )
                : sprintf(
                    '%1$s <a href="%2$s" target="_blank" rel="noopener">%3$s</a>',
                    esc_html__('No Tables found.', 'ninja-tables'),
                    esc_url($createUrl),
                    esc_html__('Create a Table', 'ninja-tables')
                ),
            'content_classes' => 'elementor-descriptor',
        ]);

        $this->registerDesignState();

        $this->end_controls_section();

        $this->registerDesignControls();
    }

    /**
     * Hidden state the editor script fills in, plus a note for each state.
     */
    private function registerDesignState()
    {
        foreach ([DesignSettings::STATE, DesignSettings::SEEDED, DesignSettings::LIBRARY, DesignSettings::LOADED, DesignSettings::NUMBERS, DesignSettings::GROUPABLE] as $name) {
            $this->add_control($name, ['type' => Controls_Manager::HIDDEN, 'default' => '']);
        }

        $notes = [
            'ready'   => __('Design changes below are saved to the table itself, so they show everywhere this table is used.', 'ninja-tables'),
            'builder' => __('Drag-and-drop tables are designed in the table builder.', 'ninja-tables'),
            'denied'  => __('Only Ninja Tables managers can change this table’s design here.', 'ninja-tables'),
            ''        => __('Loading table settings…', 'ninja-tables'),
        ];

        foreach ($notes as $state => $note) {
            $this->add_control('nt_note_' . ($state ?: 'loading'), [
                'type'            => Controls_Manager::RAW_HTML,
                'raw'             => esc_html($note),
                'content_classes' => 'elementor-descriptor',
                'condition'       => [DesignSettings::STATE => $state, 'table_id!' => ''],
            ]);
        }
    }

    /**
     * The table's design settings, the same set the Gutenberg block shows. Shown only once
     * the editor has loaded this table's values (nt_state = ready).
     */
    private function registerDesignControls()
    {
        $fields = DesignSettings::editableFields();
        $engineFields = DesignSettings::engineFields();
        $hasPro = Pro::active();

        foreach (DesignSettings::sections() as $section => $info) {
            $this->start_controls_section('nt_section_' . $section, [
                'label'     => $info['label'],
                'tab'       => $info['tab'] === 'style' ? Controls_Manager::TAB_STYLE : Controls_Manager::TAB_CONTENT,
                'condition' => [DesignSettings::STATE => 'ready'],
            ]);

            foreach ($engineFields as $name => $field) {
                if ($field['section'] === $section && $section !== 'colors') {
                    $this->add_control($name, $this->controlArgs($field, $field['control']));
                }
            }

            foreach ($fields as $key => $field) {
                if ($field['section'] !== $section) {
                    continue;
                }

                $this->add_control(DesignSettings::PREFIX . $key, $this->controlArgs($field, $field['format']));

                if ($key === 'totals_columns') {
                    $this->add_control('nt_no_numbers', [
                        'type'            => Controls_Manager::RAW_HTML,
                        'raw'             => esc_html__('This table has no visible Numeric columns. A total needs a Numeric column that shows in the table.', 'ninja-tables'),
                        'content_classes' => 'elementor-panel-alert elementor-panel-alert-info',
                        'condition'       => ['nt_totals_row' => 'yes', DesignSettings::NUMBERS => ''],
                    ]);
                }

                if ($key === 'row_grouping') {
                    $this->add_control('nt_no_grouping', [
                        'type'            => Controls_Manager::RAW_HTML,
                        'raw'             => esc_html__('Grouping needs at least two visible columns: the grouped column is hidden.', 'ninja-tables'),
                        'content_classes' => 'elementor-panel-alert elementor-panel-alert-info',
                        'condition'       => ['nt_row_grouping' => 'yes', DesignSettings::GROUPABLE => ''],
                    ]);
                }

                // The preset list sits right under the scheme switch.
                if ($key === 'table_color_type') {
                    foreach ($engineFields as $name => $engineField) {
                        if ($engineField['section'] === 'colors') {
                            $this->add_control($name, $this->controlArgs($engineField, $engineField['control']));
                        }
                    }
                }
            }

            if (!$hasPro && in_array($section, ['features', 'pagination', 'search', 'totals', 'sticky', 'colors'], true)) {
                $this->add_control('nt_pro_' . $section, [
                    'type'            => Controls_Manager::RAW_HTML,
                    'raw'             => sprintf(
                        '%1$s <a href="%2$s" target="_blank" rel="noopener">%3$s</a>',
                        esc_html__('More options in this section come with Ninja Tables Pro.', 'ninja-tables'),
                        esc_url(Pro::upgradeUrl('elementor_widget_' . $section)),
                        esc_html__('Get Pro', 'ninja-tables')
                    ),
                    'content_classes' => 'elementor-descriptor',
                ]);
            }

            $this->end_controls_section();
        }
    }

    /**
     * Elementor control arguments for one schema field.
     */
    private function controlArgs(array $field, $type)
    {
        $args = [
            'label'       => $field['label'],
            'label_block' => in_array($type, ['multi', 'text', 'select', 'totals'], true),
        ];

        switch ($type) {
            case 'bool':
            case 'yesno':
            case 'onezero':
                $args['type'] = Controls_Manager::SWITCHER;
                $args['return_value'] = 'yes';
                $args['label_block'] = false;
                break;
            case 'multi':
                $args['type'] = Controls_Manager::SELECT2;
                $args['multiple'] = true;
                $args['options'] = $field['options'];
                break;
            case 'select':
                $args['type'] = Controls_Manager::SELECT;
                $args['options'] = $field['options'];
                break;
            case 'color':
                $args['type'] = Controls_Manager::COLOR;
                $args['label_block'] = false;
                break;
            case 'totals':
                $args['type'] = Controls_Manager::REPEATER;
                $args['fields'] = $this->totalsRowFields();
                $args['prevent_empty'] = false;
                $args['title_field'] = '{{{ (window.ninjaTablesElementorColumns || {})[column] || column }}}';
                break;
            case 'px':
                $args['type'] = Controls_Manager::SLIDER;
                $args['size_units'] = ['px'];
                $args['range'] = ['px' => ['min' => 1, 'max' => 50]];
                break;
            default:
                $args['type'] = isset($field['control']) && $field['control'] === 'number' ? Controls_Manager::NUMBER : Controls_Manager::TEXT;
                if ($args['type'] === Controls_Manager::NUMBER) {
                    $args['min'] = 1;
                    $args['label_block'] = false;
                }
        }

        $args['default'] = DesignSettings::controlDefault($field, $type);

        if (!empty($field['description'])) {
            $args['description'] = $field['description'];
        }

        if (!empty($field['condition'])) {
            $args['condition'] = $field['condition'];
        }

        return $args;
    }

    /**
     * One Column Totals row: a column (options filled per table by the editor) and its total.
     */
    private function totalsRowFields()
    {
        $repeater = new Repeater();

        $repeater->add_control('column', [
            'label'   => __('Column', 'ninja-tables'),
            'type'    => Controls_Manager::SELECT,
            'options' => [],
            'default' => '',
        ]);

        $repeater->add_control('fn', [
            'label'   => __('Total', 'ninja-tables'),
            'type'    => Controls_Manager::SELECT,
            'options' => DesignSettings::totalFunctions(),
            'default' => 'sum',
        ]);

        return $repeater->get_controls();
    }

    protected function render()
    {
        $tableId = absint($this->get_settings_for_display('table_id'));

        // The table prints its own "Edit Table" link for admins, so nothing extra here.
        if (!$tableId) {
            if ($this->isEditMode()) {
                echo '<div class="elementor-alert elementor-alert-info">'
                    . esc_html__('Select a table in the widget settings.', 'ninja-tables')
                    . '</div>';
            }
            return;
        }

        // In the editor, show the panel's unsaved design values (they are saved to the table on Update).
        $preview = null;
        if ($this->isEditMode() && DesignSettings::isLoaded($controls = (array) $this->get_settings_for_display())) {
            $preview = function ($tableSettings, $shortCodeData, $table) use ($controls, $tableId) {
                return (int) $table->ID === $tableId && is_array($tableSettings)
                    ? DesignSettings::previewSettings($controls, $tableSettings)
                    : $tableSettings;
            };
            add_filter('ninja_tables_rendering_table_settings', $preview, 20, 3);
        }

        echo do_shortcode(ElementorIntegration::shortcodeFor($tableId)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the shortcode escapes its own output

        if ($preview) {
            remove_filter('ninja_tables_rendering_table_settings', $preview, 20);
        }
    }

    /**
     * Elementor saves this into post_content. The shortcode (not the table HTML) lets the
     * tables list find where a table is used, and shows the live table if Elementor is off.
     */
    public function render_plain_content()
    {
        $tableId = absint($this->get_settings('table_id'));

        if ($tableId) {
            echo ElementorIntegration::shortcodeFor($tableId); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- absint ID; escaping would break the shortcode's quotes
        }
    }

    /**
     * Published tables as [id => title], fetched once per request.
     */
    private function getTables()
    {
        static $tables = null;

        if ($tables !== null) {
            return $tables;
        }

        $tables = [];

        // Same rule as the Gutenberg block: only people who can write posts get the list.
        if (!current_user_can('edit_posts')) {
            return $tables;
        }

        $posts = get_posts([
            'posts_per_page' => -1,
            'orderby'        => 'date',
            'order'          => 'DESC',
            'post_type'      => 'ninja-table',
            'post_status'    => 'publish',
        ]);

        foreach ($posts as $post) {
            /* translators: %d: table ID */
            $title = $post->post_title !== '' ? $post->post_title : sprintf(__('Table #%d', 'ninja-tables'), $post->ID);
            $tables[(string) $post->ID] = $title . ' (#' . $post->ID . ')';
        }

        return $tables;
    }

    private function isEditMode()
    {
        $plugin = Plugin::$instance;

        return ($plugin->editor && $plugin->editor->is_edit_mode())
            || ($plugin->preview && $plugin->preview->is_preview_mode());
    }
}
