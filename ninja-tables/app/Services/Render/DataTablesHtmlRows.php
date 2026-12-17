<?php

namespace NinjaTables\App\Services\Render;

if (!defined('ABSPATH')) {
    exit;
}

use NinjaTables\Framework\Support\Arr;

/**
 * Server HTML for DataTables Legacy rows (support #182459).
 *
 * Legacy tables used to print an empty <tbody> and build every row in JavaScript, so
 * crawlers that don't run JavaScript saw an empty table. These rows go into the page
 * source; the script removes them and DataTables still starts from `legacy_rows`.
 *
 * Cells follow the display branch of _dtCellRenderers.js on the same, already
 * escaped row values, with WordPress escaping on top.
 */
class DataTablesHtmlRows
{
    const ROW_CLASS = 'nt-dt-html-row';

    const DEFAULT_LIMIT = 2000;

    const SAFE_PROTOCOLS = ['http', 'https', 'mailto', 'tel'];

    /**
     * @param array $rows              legacy_rows, as sent to the script
     * @param array $formattedColumns  DataTablesRenderer::formatColumns() output
     * @param int   $tableId
     * @return string
     */
    public static function render(array $rows, array $formattedColumns, $tableId)
    {
        $limit = intval(apply_filters('ninja_tables_dt_html_rows_limit', self::DEFAULT_LIMIT, $tableId));
        if ($limit <= 0 || !$rows) {
            return '';
        }

        $columns = array_values(array_filter($formattedColumns, function ($col) {
            return Arr::get($col, 'visible', true);
        }));
        if (!$columns) {
            return '';
        }

        $html = '';
        foreach (array_slice($rows, 0, $limit) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $classes = trim(self::ROW_CLASS . ' ' . Arr::get($row, 'DT_RowClass', ''));
            $html   .= '<tr class="' . esc_attr($classes) . '">';
            foreach ($columns as $col) {
                $key   = (string) Arr::get($col, 'key', '');
                $html .= '<td>' . self::cell(array_key_exists($key, $row) ? $row[$key] : null, $col) . '</td>';
            }
            $html .= '</tr>';
        }

        return $html;
    }

    /**
     * One cell's HTML, the display branch of buildColumnRenderer().
     *
     * @param mixed $value
     * @param array $col
     * @return string
     */
    public static function cell($value, array $col)
    {
        // FluentCart bulk compare: the cell is a checkbox
        if (Arr::get($col, 'key') === 'nt_product_compare') {
            return '<input type="checkbox" class="ninja-compare-checkbox"/>';
        }

        // #colspan# markers render empty; the script merges the cells
        if (is_string($value) && strpos($value, '#colspan#') !== false && trim(wp_strip_all_tags($value)) === '#colspan#') {
            return '';
        }

        // Selection / multiselect lists
        if (is_array($value) && self::isList($value)) {
            return esc_html(implode(', ', array_map('strval', array_filter($value, 'is_scalar'))));
        }

        $dataType = Arr::get($col, 'data_type');

        if ($dataType === 'image' || Arr::get($col, 'type') === 'image') {
            return self::image($value, $col);
        }

        if ($dataType === 'button') {
            return self::button($value, $col);
        }

        if (is_array($value) || is_object($value) || $value === null || is_bool($value)) {
            return '';
        }

        $value = (string) $value;

        // HTML columns and text holding markup (shortcode output) go out as HTML
        if (!empty($col['enable_html_content']) || $dataType === 'html' || strpos($value, '<') !== false) {
            return self::html($value);
        }

        // Plain text: escaped on the server already; without "<" it cannot open a tag
        return $value;
    }

    protected static function image($value, array $col)
    {
        if (!is_array($value)) {
            return is_scalar($value) ? self::html((string) $value) : '';
        }

        $permalink = self::url(Arr::get($value, 'permalink', ''));
        $imageFull = self::url(Arr::get($value, 'image_full', ''));
        $linkType  = Arr::get($col, 'link_type', '');

        if ($linkType === 'file_download') {
            return '<a target="' . esc_attr(Arr::get($col, 'link_target') ?: '_blank') . '" href="' . esc_attr($permalink) . '">'
                   . self::html((string) Arr::get($col, 'download_button', '')) . '</a>';
        }

        $prefix = '';
        $suffix = '';
        if ($linkType === 'hyperlinked') {
            $prefix = '<a href="' . esc_attr($permalink) . '" target="' . esc_attr(Arr::get($col, 'link_target') ?: '_self') . '">';
            $suffix = '</a>';
        } elseif ($linkType === 'image_light_box') {
            $prefix = '<a class="nt_lightbox" href="' . esc_attr($imageFull) . '">';
            $suffix = '</a>';
        } elseif ($linkType === 'iframe_ligtbox') {
            $prefix = '<a class="nt_lightbox" href="' . esc_attr($permalink) . '">';
            $suffix = '</a>';
        }

        $thumb = Arr::get($value, 'image_thumb', '');
        if (!$thumb) {
            return '';
        }

        return $prefix . '<img alt="' . esc_attr((string) Arr::get($value, 'alt_text', '')) . '" src="' . esc_attr(self::url($thumb)) . '" />' . $suffix;
    }

    protected static function button($value, array $col)
    {
        if (!$value || !is_scalar($value)) {
            return '';
        }

        $styles = '';
        foreach (['btn_text_color' => 'color', 'btn_bg_color' => 'background-color', 'btn_border_color' => 'border-color'] as $key => $property) {
            if ($color = Arr::get($col, $key)) {
                $styles .= $property . ': ' . $color . ';';
            }
        }

        $rel = Arr::get($col, 'relAttributes', '');
        $rel = is_array($rel) ? implode(' ', $rel) : (string) $rel;

        $target   = Arr::get($col, 'link_target') ? ' target="' . esc_attr(Arr::get($col, 'link_target')) . '"' : '';
        $download = Arr::get($col, 'force_download') ? ' download' : '';

        return '<a' . $target . $download . ' class="' . esc_attr(trim('nt_btn ' . Arr::get($col, 'btn_extra_class', ''))) . '"'
               . ' style="' . esc_attr($styles) . '" rel="' . esc_attr($rel) . '" href="' . esc_attr(self::url((string) $value)) . '">'
               . self::html((string) Arr::get($col, 'button_text', '')) . '</a>';
    }

    /**
     * Cell HTML as a self-contained fragment: kses, then balanced, so stray closing tags
     * (</td></table>...) can't end the printed row or table and leak onto the page.
     */
    protected static function html($value)
    {
        return force_balance_tags(wp_kses_post((string) $value));
    }

    /**
     * isSafeUrl(): only http(s), mailto and tel schemes; anything else becomes "#".
     */
    protected static function url($url)
    {
        $url = is_scalar($url) ? (string) $url : '';
        if ($url === '') {
            return '';
        }
        $cleaned = preg_replace('/[\x00-\x20]+/', '', html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $cleaned, $m) && !in_array(strtolower($m[1]), self::SAFE_PROTOCOLS, true)) {
            return '#';
        }

        return $url;
    }

    protected static function isList(array $value)
    {
        return $value === [] || array_keys($value) === range(0, count($value) - 1);
    }
}
