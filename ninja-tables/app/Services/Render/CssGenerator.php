<?php

namespace NinjaTables\App\Services\Render;

if (!defined('ABSPATH')) {
    exit;
}

use NinjaTables\App\Helper\TableCssHelper;
use NinjaTables\App\Support\TableSettings;
use NinjaTables\Framework\Support\Arr;

/**
 * Per-table custom CSS (colors, fonts, per-column/cell styles, user CSS) for both render engines,
 * plus the single place that prints it into the page.
 */
class CssGenerator
{
    /**
     * FooTable engine. Returns the CSS string or null when the table has nothing custom.
     *
     * @param array  $tableArray
     * @param string $extra_css
     * @return string|null
     */
    public static function footable($tableArray, $extra_css = '')
    {
        $tableId    = intval($tableArray['table_id']);
        $css_prefix = '#footable_' . $tableId;
        $columns    = Arr::get($tableArray, 'columns', []);
        $settings   = $tableArray['settings'];

        // Shared CSS utilities
        $cellStyles      = TableCssHelper::getCellStyles($tableId, 'footable');
        $customColumnCss = TableCssHelper::buildPerColumnColorCss($css_prefix, $columns);
        $fonts           = TableCssHelper::extractFontSettings($settings);
        $colors          = TableCssHelper::buildColorPalette($settings);
        $borderWidth     = TableCssHelper::extractBorderWidth($settings);

        // The custom body border colour must follow the "Bordered table" toggle: FooTable/Bootstrap
        // gives every cell a default border, so a lingering custom border-color would otherwise stay
        // visible after the toggle is switched off. (DataTables has no default cell borders, so it
        // self-corrects and needs no equivalent gate.)
        $borderedClasses  = ['celled', 'table-bordered'];
        $hasBorderedClass = (bool) array_intersect($borderedClasses, (array) Arr::get($settings, 'css_classes', []));

        $hasStackable = false;
        if (Arr::get($settings, 'stackable') == 'yes') {
            $hasStackable = true;
            $stackPrefix  = '#footable_' . $tableId . ' .footable-details';
        }

        $custom_css = str_replace('NT_ID', $tableId, get_post_meta($tableId, '_ninja_tables_custom_css', true));
        $custom_css .= $extra_css . $customColumnCss;

        if ( ! $fonts['table_font_size'] && ! $colors && ! $custom_css && ! $cellStyles && $borderWidth === 1) {
            return null;
        }
        ob_start();
        include NINJA_TABLES_DIR_PATH . 'app/Views/public/ninja-footable-css.php';

        return ob_get_clean();
    }

    /**
     * DataTables engine. Returns the CSS string or null when the table has nothing custom.
     *
     * @param array $tableArray
     * @param array $columns  Raw column definitions
     * @param array $settings Normalised settings (see TableCssHelper::normalizeColorType)
     * @return string|null
     */
    public static function datatables($tableArray, $columns, $settings)
    {
        $tableId          = intval(Arr::get($tableArray, 'table_id'));
        $cssPrefix        = '#ninja_dt_' . $tableId;
        $cssParentPrefix  = '#ninja_dt_parent_' . $tableId;

        $columnContentCss = TableCssHelper::buildColumnAlignmentCss($cssPrefix, $columns);
        $customColumnCss  = TableCssHelper::buildPerColumnColorCss($cssPrefix, $columns)
            . self::backgroundOnlyColumnHeaderCss($cssPrefix, $columns);
        $fonts            = TableCssHelper::extractFontSettings($settings);
        $colors           = TableCssHelper::buildColorPalette($settings);
        $borderWidth      = TableCssHelper::extractBorderWidth($settings);

        $custom_css = str_replace('NT_ID', $tableId, get_post_meta($tableId, '_ninja_tables_custom_css', true));
        $custom_css .= $columnContentCss . $customColumnCss;

        $cellStyles = TableCssHelper::getCellStyles($tableId, 'datatables');

        $hasStackable = Arr::get($settings, 'stackable') == 'yes';

        // DataTables' "Bordered table" class (legacy celled/table-bordered map to it); the custom
        // header border colour only applies with it.
        $dtClasses        = TableSettings::normalizeDataTablesCssClasses(array_merge((array) $settings, ['library' => 'datatables']));
        $hasBorderedClass = in_array('dt_bordered', (array) Arr::get($dtClasses, 'css_classes', []), true);

        if (!Arr::get($fonts, 'table_font_size') && !Arr::get($fonts, 'table_font_family') && !$colors && !$custom_css && !count($cellStyles) && $borderWidth === 1) {
            return null;
        }

        $css_prefix        = $cssPrefix;
        $css_parent_prefix = $cssParentPrefix;
        ob_start();
        include NINJA_TABLES_DIR_PATH . 'app/Views/public/datatables/ninja-datatable-css.php';
        $css = ob_get_clean();

        return $css ?: null;
    }

    /**
     * The DataTables stylesheet pairs a dark header text with its own light header background.
     * A column that replaces only the background must not keep that text colour, so its header
     * inherits the table's text colour, like its body cells do.
     *
     * @param string $cssPrefix
     * @param array  $columns
     * @return string
     */
    private static function backgroundOnlyColumnHeaderCss($cssPrefix, $columns)
    {
        $css = '';

        foreach ($columns as $index => $column) {
            $background = [$index => ['background_color' => Arr::get($column, 'background_color')]];
            $text       = [$index => ['text_color' => Arr::get($column, 'text_color')]];

            // The helper returns nothing for an empty or invalid colour, or without Pro.
            if (TableCssHelper::buildPerColumnColorCss($cssPrefix, $background)
                && !TableCssHelper::buildPerColumnColorCss($cssPrefix, $text)) {
                $css .= $cssPrefix . ' thead tr th.ninja_column_' . intval($index) . '{ color: inherit; }';
            }
        }

        return $css;
    }

    /**
     * Print a <style> block for the table on the given hook.
     */
    public static function inject($css, $styleId, $hook = 'wp_footer', $priority = 10)
    {
        if (!$css) {
            return;
        }

        $print = function () use ($css, $styleId) {
            ?>
            <style type="text/css" id="<?php echo esc_attr($styleId); ?>">
                <?php echo ninjaTablesEscCss($css); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
            </style>
            <?php
        };

        if (InlineScript::printNow()) {
            $print();
            return;
        }

        add_action($hook, $print, $priority);
    }
}
