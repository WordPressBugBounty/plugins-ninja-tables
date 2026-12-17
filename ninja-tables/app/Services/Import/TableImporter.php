<?php

namespace NinjaTables\App\Services\Import;

if (!defined('ABSPATH')) {
    exit;
}

use NinjaTables\App\Helper\ColumnHelper;
use NinjaTables\App\Http\Controllers\TableBuilderController;
use NinjaTables\App\Support\Csv;
use NinjaTables\App\Support\Sanitize;
use NinjaTables\App\Support\TableSettings;
use NinjaTables\App\Modules\DataTables\Database\DynamicTableManager;
use NinjaTables\App\Services\Table\Engine;
use NinjaTables\App\Services\Table\RowWriter;
use NinjaTables\App\Traits\WpPostTrait;
use NinjaTables\Framework\Support\Arr;
use NinjaTables\Framework\Support\Sanitizer;

/**
 * Whole-file imports (CSV, JSON, Ninja Tables JSON) and CSV append into an existing table.
 * Errors are thrown as ImportException carrying the response the controller should send.
 */
class TableImporter
{
    use WpPostTrait;

    const CPT = 'ninja-table';

    const CSV_MIMES = [
        'text/csv', 'text/plain', 'application/csv', 'text/comma-separated-values', 'application/excel',
        'application/vnd.ms-excel', 'application/vnd.msexcel', 'text/anytext', 'application/octet-stream', 'application/txt',
    ];

    /**
     * @return array{message: string, tableId: int}
     */
    public function fromCsv($doUnicode, $renderEngine = 'footable')
    {
        $fileType = Sanitizer::sanitizeTextField(Arr::get($_FILES, 'file.type')); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        if (!in_array($fileType, self::CSV_MIMES)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is JSON payload for the Vue app, not HTML output
            throw new ImportException(['data' => ['errors' => [], 'message' => __('Please upload valid CSV', 'ninja-tables')]], 423);
        }

        $fileName = Sanitizer::sanitizeTextField(Arr::get($_FILES, 'file.name')); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $rows     = $this->readUploadedCsv($doUnicode === 'yes');

        if (empty($rows)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is JSON payload for the Vue app, not HTML output
            throw new ImportException(['data' => ['message' => __('The uploaded CSV appears to be empty.', 'ninja-tables')]], 423);
        }

        $header = array_shift($rows);
        if (empty($header) || !is_array($header)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is JSON payload for the Vue app, not HTML output
            throw new ImportException(['data' => ['message' => __('Unable to read CSV header row.', 'ninja-tables')]], 423);
        }

        $header  = ninja_table_format_header($header);
        $tableId = $this->createTable(['post_title' => $fileName, 'post_content' => '', 'post_type' => self::CPT, 'post_status' => 'publish']);

        $this->storeTableConfigWhenImporting($tableId, $header, $renderEngine);
        $this->writeIndexedRows($tableId, $renderEngine, array_keys($header), $rows);

        return $this->created($tableId);
    }

    public function fromJson($renderEngine = 'footable')
    {
        $tableId = $this->createTable();
        $content = json_decode(file_get_contents($this->uploadedFilePath()), true);

        // Every key any object carries is a column, so objects with different fields lose nothing.
        $names = [];
        foreach ($content as $row) {
            foreach (is_array($row) ? array_keys($row) : [] as $name) {
                $names[(string)$name] = $name;
            }
        }
        // Raw JSON keys can hold markup; slug them like CSV headers and keep the text as the name.
        $header    = ninja_table_format_header(array_values($names));
        $keyByName = array_combine(array_keys($names), array_keys($header));

        $rows = [];
        foreach ($content as $row) {
            if (!is_array($row) || !$row) {
                continue;
            }
            $mapped = array_fill_keys(array_keys($header), null);
            foreach ($row as $name => $value) {
                $mapped[$keyByName[(string)$name]] = $value;
            }
            $rows[] = $mapped;
        }

        $this->storeTableConfigWhenImporting($tableId, $header, $renderEngine);
        // Already keyed: writeIndexedRows() would read a numeric first key as a positional row.
        (new RowWriter($tableId, $renderEngine === 'datatables' ? Engine::DATATABLES : Engine::FOOTABLE))->insert($rows);

        return $this->created($tableId);
    }

    public function fromNinjaJson($renderEngine = 'footable')
    {
        $raw     = file_get_contents($this->uploadedFilePath());
        $content = json_decode($raw, true);

        if (json_last_error()) {
            // Strip control characters and a BOM, then retry.
            for ($i = 0; $i <= 31; ++$i) {
                $raw = str_replace(chr($i), '', $raw);
            }
            $raw = str_replace(chr(127), '', $raw);
            if (0 === strpos(bin2hex($raw), 'efbbbf')) {
                $raw = substr($raw, 3);
            }
            $content = json_decode($raw, true);
        }

        if (!Arr::get($content, 'post') || !Arr::get($content, 'columns') || !Arr::get($content, 'settings')) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is JSON payload for the Vue app, not HTML output
            throw new ImportException(['message' => __('Please upload a JSON file exported from Ninja Tables', 'ninja-tables')], 423, true);
        }

        $isDataTables = $renderEngine === 'datatables';

        if ($isDataTables && ($provider = Arr::get($content, 'data_provider', 'default')) !== 'default') {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is JSON payload for the Vue app, not HTML output
            throw new ImportException(['message' => sprintf(
                // translators: %s is the data provider name
                __('This table uses the "%s" data provider which is not supported by the DataTables engine. Only tables with the "default" provider can be imported as DataTables.', 'ninja-tables'),
                $provider
            )], 422, true);
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        if ($this->setsUpRawSql((array) Arr::get($content, 'metas', [])) && !$this->canUseRawSql()) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is JSON payload for the Vue app, not HTML output
            throw new ImportException(['message' => __('This file contains a Custom SQL table. You do not have permission to import it.', 'ninja-tables')], 403, true);
        }

        // A raw-SQL table's query runs verbatim on every data fetch, anonymous ones included, so the
        // file must never carry a non-SELECT. Pro validates it (filter below) before anything is stored;
        // checked before createTable so a refused import leaves no post. With no validator hooked (Pro
        // older than 5.5.4), a site administrator keeps the query as before; anyone else is refused.
        $rawSqlMetas = [];
        $fileMetas   = (array) Arr::get($content, 'metas', []);
        if ($this->setsUpRawSql($fileMetas)) {
            $sqlKeys = array_flip(['_ninja_table_raw_sql_query', '_ninja_tables_sql_connection_type', '_ninja_tables_sql_connection_details']);
            // MySQL matches meta keys case-insensitively: take these keys out under any casing.
            $sqlInput = [];
            foreach ($fileMetas as $metaKey => $metaValue) {
                $lowerKey = strtolower((string) $metaKey);
                if (isset($sqlKeys[$lowerKey])) {
                    $sqlInput[$lowerKey] = $metaValue;
                    unset($fileMetas[$metaKey]);
                }
            }
            $content['metas'] = $fileMetas;

            $validated = apply_filters('ninja_tables_import_raw_sql_metas', null, $sqlInput);
            if (is_wp_error($validated)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is JSON payload for the Vue app, not HTML output
                throw new ImportException(['message' => $validated->get_error_message()], 422, true);
            }
            if (is_array($validated)) {
                $rawSqlMetas = array_intersect_key($validated, $sqlKeys);
            } elseif (current_user_can('manage_options')) {
                $rawSqlMetas = $sqlInput;
            } else {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is JSON payload for the Vue app, not HTML output
                throw new ImportException(['message' => __('This file contains a Custom SQL table. Importing it needs Ninja Tables Pro 5.5.4 or newer. Update Ninja Tables Pro, or ask a site administrator to import it.', 'ninja-tables')], 422, true);
            }
        }

        // A form table publishes that form's entries: only admins may set one up from a file.
        foreach ((array) Arr::get($content, 'metas', []) as $metaKey => $metaValue) {
            if (strtolower((string) $metaKey) === '_ninja_tables_data_provider' && is_string($metaValue)
                && in_array(strtolower(trim(wp_unslash($metaValue))), ['fluent-form', 'gravity-form', 'ninja-form', 'wp-forms'], true)
                && !current_user_can('manage_options')) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is JSON payload for the Vue app, not HTML output
                throw new ImportException(['message' => __('This file contains a form entries table. You do not have permission to import it.', 'ninja-tables')], 403, true);
            }

            // A WP Posts table's query can publish drafts, hidden post types and protected meta.
            if (strtolower((string) $metaKey) === '_ninja_tables_data_provider' && is_string($metaValue)
                && strtolower(trim(wp_unslash($metaValue))) === 'wp-posts'
                && !current_user_can('manage_options')) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is JSON payload for the Vue app, not HTML output
                throw new ImportException(['message' => __('This file contains a WP Posts table. You do not have permission to import it. Ask a site administrator to import it.', 'ninja-tables')], 403, true);
            }
        }

        $tableId = $this->createTable([
            'post_title'   => Sanitizer::ksesPost($content['post']['post_title']),
            'post_content' => wp_kses_post($content['post']['post_content']),
            'post_type'    => self::CPT,
            'post_status'  => 'publish',
        ]);

        update_post_meta($tableId, '_ninja_table_columns', ninja_tables_sanitize_array($content['columns']));

        // Caches and edit history belong to the site that wrote them: from a file they could plant rendered output.
        $notImportable = [
            '_ninja_table_columns', // stored sanitised above
            '_ninja_table_settings', // written from $content['settings'] below, through the shortcode opt-in guard
            '_ninja_table_cache_object',
            '_ninja_table_cache_html',
            '_external_cached_data',
            '_last_external_cached_time',
            '_last_edited_by',
            '_last_edited_time',
            '__ninja_cached_table_html',
            '__ninja_cached_table_html_policy',
            '__last_ninja_table_last_cached_time',
            \NinjaTables\App\Services\Render\LoggedInOnly::META,
        ];

        foreach ($content['metas'] as $metaKey => $metaValue) {
            // update_post_meta() unslashes the key and MySQL ignores case, accents and trailing
            // spaces when matching it, so only a plain key can be compared reliably.
            if (!preg_match('/^[A-Za-z0-9_.:-]+$/D', (string) $metaKey) || in_array(strtolower($metaKey), $notImportable, true)) {
                continue;
            }
            if (strtolower($metaKey) === '_ninja_table_builder_table_html') {
                if (!is_string($metaValue)) {
                    continue;
                }
                $metaValue = $this->filterBuilderHtml($metaValue);
            }
            if (strtolower($metaKey) === '_ninja_tables_custom_js' && !ninjaTablesCanUnfilteredHTML()) {
                continue;
            }
            if (strtolower($metaKey) === '_ninja_table_builder_table_settings') {
                $metaValue = $this->keepStoredCustomJs($tableId, $metaValue);
            }
            if (strtolower($metaKey) === '_ninja_table_frontedit_pref' && !ninjaTablesCanUnfilteredHTML() && is_array($metaValue)) {
                // Judge what will be stored: update_post_meta() unslashes, so clean the unslashed prefs
                // against the stored columns (a file's "h\tml" is stored as "html"), then slash again.
                $storedColumns = (array) get_post_meta($tableId, '_ninja_table_columns', true);
                $metaValue     = wp_slash($this->cleanFrontEditPref(wp_unslash($metaValue), $storedColumns));
            }
            if (in_array(strtolower($metaKey), ['_ninja_custom_table_buttons', '_ninja_table_custom_filters'], true) && !ninjaTablesCanUnfilteredHTML()) {
                // Button labels and filter placeholders are inserted as HTML: clean them like their
                // editor saves do. Same unslash/slash round trip as the front-edit prefs above.
                $metaValue = wp_slash($this->cleanButtonsOrFilters(strtolower($metaKey), wp_unslash($metaValue)));
            }
            update_post_meta($tableId, $metaKey, $metaValue);
        }

        // Stored only after Pro validated them as read-only SELECT; the generic loop skipped these keys.
        foreach ($rawSqlMetas as $metaKey => $metaValue) {
            update_post_meta($tableId, $metaKey, $metaValue);
        }

        $settings            = $content['settings'];
        $settings['library'] = $renderEngine;
        // An imported file can't switch on shortcode execution for a user who couldn't do it in the editor
        $settings            = TableSettings::guardShortcodeOptIn($settings, $tableId);
        $settings            = ninja_tables_normalize_dt_css_classes($settings);
        update_post_meta($tableId, '_ninja_table_settings', $settings);

        $header = [];
        foreach ($content['columns'] as $column) {
            $header[$column['key']] = $column['name'];
        }

        $writer = new RowWriter($tableId, $isDataTables ? Engine::DATATABLES : Engine::FOOTABLE);

        if (!empty($content['rows'])) {
            $writer->insert($this->normalizeRows(array_keys($header), $content['rows']));
        } elseif (!empty($content['original_rows'])) {
            if ($isDataTables) {
                $values = array_column(array_filter($content['original_rows'], fn($r) => !empty($r['value']) && is_array($r['value'])), 'value');
                $writer->insert($values);
            } else {
                $this->restoreOriginalRows($tableId, $content['original_rows']);
            }
        }

        return $this->created($tableId);
    }

    /**
     * Append (or replace) rows of an existing table from an uploaded CSV whose header matches the table columns.
     */
    public function appendCsv(array $input)
    {
        $tableId = intval(Arr::get($input, 'table_id'));

        if (!$tableId || get_post_type($tableId) !== self::CPT) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is JSON payload for the Vue app, not HTML output
            throw new ImportException(['data' => ['message' => __('Invalid table.', 'ninja-tables')]], 423);
        }

        $rows      = $this->readUploadedCsv(Arr::get($input, 'do_unicode') === 'yes');
        $csvHeader = array_map('esc_attr', array_shift($rows));

        $config = get_post_meta($tableId, '_ninja_table_columns', true);
        if (!$config) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is JSON payload for the Vue app, not HTML output
            throw new ImportException(['message' => __('Please set table configuration first', 'ninja-tables')], 423, true);
        }

        $header = array_map(fn($item) => $item['key'], $config);

        if (count($header) != count($csvHeader)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is JSON payload for the Vue app, not HTML output
            throw new ImportException(['data' => ['message' => __('Please use the provided CSV header structure font face.', 'ninja-tables')]], 423);
        }

        $replace = Arr::get($input, 'replace') === 'true';
        $writer  = new RowWriter($tableId);

        if ($writer->engine() === Engine::DATATABLES) {
            $this->assertNoReservedKeys($header);
        }

        // Only rows with exactly the expected column count are imported (legacy behaviour).
        $rows    = array_values(array_filter($rows, fn($row) => is_array($row) && count($row) === count($header)));
        $rows    = array_map(fn($row) => array_combine($header, $row), $rows);
        $options = ['filter' => 'ninja_tables_import_table_data'];

        $inserted = $replace ? $writer->replace($rows, $options) : $writer->insert($rows, $options);

        ninjaTablesClearTableDataCache($tableId);

        if ($writer->engine() === Engine::DATATABLES) {
            return ['data' => ['message' => sprintf(
                /* translators: %d is the number of rows imported */
                __('Successfully imported %d rows.', 'ninja-tables'),
                $inserted
            )]];
        }

        return ['data' => ['message' => __('Successfully uploaded data.', 'ninja-tables')]];
    }

    public function createTable($data = null)
    {
        return wp_insert_post($data ?: [
            'post_title'   => __('Temporary table name', 'ninja-tables'),
            'post_content' => __('Temporary table description', 'ninja-tables'),
            'post_type'    => self::CPT,
            'post_status'  => 'publish',
        ]);
    }

    /**
     * Store columns + settings for a freshly imported table.
     *
     * @param array $header key => name
     */
    public function storeTableConfigWhenImporting($tableId, $header, $renderEngine = 'footable', $renderType = 'legacy_table')
    {
        $columns = [];
        foreach ($header as $key => $name) {
            // keep in sync with BaseAdapter::initTableConfiguration(); a missing
            // data_type leaves JS consumers with an undefined column type
            $columns[] = ['key' => $key, 'name' => ColumnHelper::safeName($name), 'breakpoints' => '', 'data_type' => 'text'];
        }

        if ($renderEngine === 'datatables') {
            $this->assertNoReservedKeys($columns);
        }

        update_post_meta($tableId, '_ninja_table_columns', $columns);

        $settings                = ninja_table_get_table_settings($tableId, 'admin');
        $settings['library']     = $renderEngine;
        $settings['render_type'] = $renderType;
        $settings                = ninja_tables_normalize_dt_css_classes($settings);
        update_post_meta($tableId, '_ninja_table_settings', $settings);

        ninjaTablesClearTableDataCache($tableId);
    }

    /**
     * Write CSV-style rows (indexed or already associative) into a table.
     */
    public function writeIndexedRows($tableId, $renderEngine, array $headerKeys, array $rows)
    {
        $writer = new RowWriter($tableId, $renderEngine === 'datatables' ? Engine::DATATABLES : Engine::FOOTABLE);

        return $writer->insert($this->normalizeRows($headerKeys, $rows));
    }

    protected function normalizeRows(array $headerKeys, array $rows)
    {
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !$row) {
                continue;
            }
            reset($row);
            $out[] = is_int(key($row)) ? RowWriter::combine($headerKeys, $row) : $row;
        }

        return $out;
    }

    /**
     * Ninja JSON exports carry the raw item rows; restore their timestamps, positions and owner.
     * The row id is never restored: the database assigns a new one.
     */
    protected function restoreOriginalRows($tableId, array $originalRows)
    {
        global $wpdb;
        $tableName = $wpdb->prefix . ninja_tables_db_table_name();

        // Same style allowlist as the row editor, so cleaned cells keep display/opacity/visibility.
        // Registered once here: each call adds another safe_style_css filter.
        if (!ninjaTablesCanUnfilteredHTML()) {
            ninja_tables_allowed_css_properties();
        }

        foreach ($originalRows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $restorable             = $this->restorableColumns($row);
            $restorable['table_id'] = $tableId;
            $wpdb->insert($tableName, $restorable, false); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        }
    }

    /**
     * The file is untrusted. $wpdb->insert() does not escape column names, so only
     * known columns may pass, and their values must be plain data.
     */
    private function restorableColumns(array $row)
    {
        $columns = array_intersect_key($row, array_flip(['position', 'owner_id', 'attribute', 'created_at', 'updated_at']));
        $columns = array_filter($columns, fn($value) => $value === null || is_scalar($value));

        $settings = $this->safeRowSettings(Arr::get($row, 'settings'));
        if ($settings !== null) {
            $columns['settings'] = $settings;
        }

        $value = Arr::get($row, 'value', []);
        // Cells are served as HTML: without unfiltered_html, clean them like the row editor does.
        if (!ninjaTablesCanUnfilteredHTML()) {
            $value = $this->cleanCellValue($value);
        }
        $columns['value'] = wp_json_encode($value, JSON_UNESCAPED_UNICODE);

        return $columns;
    }

    /**
     * wp_kses() on every string, at any depth. Unlike ninja_tables_sanitize_array() this keeps
     * null, numbers and booleans as they are, so a restored row keeps its exported types.
     */
    private function cleanCellValue($value)
    {
        if (is_array($value)) {
            return array_map([$this, 'cleanCellValue'], $value);
        }

        return is_string($value) ? wp_kses($value, ninja_tables_allowed_html_tags()) : $value;
    }

    /**
     * Front-end editing prefs from a file, cleaned like Pro's own save and render: button labels
     * are inserted as HTML, and HTML-column defaults load into the editor's TinyMCE. Plain
     * defaults are filled with .val() and stay as typed. Covers Pro versions that serve them raw.
     */
    private function cleanFrontEditPref(array $pref, array $columns)
    {
        if (isset($pref['appearance_settings'])) {
            $pref['appearance_settings'] = $this->cleanLabels($pref['appearance_settings']);
        }

        if (isset($pref['default_values']) && is_array($pref['default_values'])) {
            $types = [];
            foreach ($columns as $column) {
                if (is_array($column) && isset($column['key'])) {
                    $types[$column['key']] = isset($column['data_type']) ? $column['data_type'] : '';
                }
            }
            foreach ($pref['default_values'] as $key => $value) {
                if (!isset($types[$key]) || $types[$key] === 'html') {
                    $pref['default_values'][$key] = $this->cleanCellValue($value);
                }
            }
        }

        return $pref;
    }

    /**
     * Table buttons are cleaned like SettingsController::updateButtonSettings() (wp_kses with the
     * table tags and styles). Only strings change: numbers, booleans and nulls keep their type.
     * Of a custom filter only the placeholder is cleaned (sanitize_text_field, like Pro's filter
     * save): SumoSelect inserts it as HTML. Titles, option labels and values are inserted as text,
     * and values and titles are matched against rows and URLs, so they are kept as imported.
     */
    private function cleanButtonsOrFilters($metaKey, $value)
    {
        if ($metaKey === '_ninja_custom_table_buttons') {
            ninja_tables_allowed_css_properties();
            $allowedTags = ninja_tables_allowed_html_tags();

            return $this->mapStrings($value, function ($string) use ($allowedTags) {
                return wp_kses($string, $allowedTags);
            });
        }

        if (is_array($value)) {
            foreach ($value as $key => $filter) {
                if (is_array($filter) && isset($filter['placeholder']) && is_string($filter['placeholder'])) {
                    $value[$key]['placeholder'] = sanitize_text_field($filter['placeholder']);
                }
            }
        }

        return $value;
    }

    private function mapStrings($value, callable $clean)
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->mapStrings($item, $clean);
            }

            return $value;
        }

        return is_string($value) ? $clean($value) : $value;
    }

    private function cleanLabels($value)
    {
        if (is_array($value)) {
            return array_map([$this, 'cleanLabels'], $value);
        }

        return is_string($value) ? wp_kses_post($value) : $value;
    }

    /**
     * Row settings are later read with maybe_unserialize(), which instantiates any
     * class. Keep them only as a re-serialized array that holds no object.
     *
     * @return string|null
     */
    private function safeRowSettings($settings)
    {
        $settings = Sanitize::rowSettings($settings);

        return $settings === null ? null : serialize($settings); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- same format as the column's other writers
    }

    /**
     * A raw SQL table runs its stored query on every render, so setting one up needs the
     * same permission as creating one in Pro. Values and keys are read as they will be stored.
     */
    private function setsUpRawSql(array $metas)
    {
        $sqlMetas = ['_ninja_table_raw_sql_query', '_ninja_tables_sql_connection_type', '_ninja_tables_sql_connection_details'];

        foreach ($metas as $metaKey => $metaValue) {
            $metaKey = strtolower((string) $metaKey);
            if (in_array($metaKey, $sqlMetas, true)) {
                return true;
            }
            if ($metaKey === '_ninja_tables_data_provider' && is_string($metaValue) && strcasecmp(trim(wp_unslash($metaValue)), 'raw_sql') === 0) {
                return true;
            }
        }

        return false;
    }

    private function canUseRawSql()
    {
        return apply_filters('ninja_table_sql_permission', current_user_can('manage_options') ? 'yes' : 'no') === 'yes';
    }

    /**
     * The same filtering as a builder save (TableBuilderController::update()). The result
     * is slashed because update_post_meta() unslashes: a slash removed after filtering
     * could otherwise rebuild what the filter removed.
     */
    private function filterBuilderHtml($html)
    {
        $html = ninjaTablesEscapeScript(wp_unslash($html));

        if (!ninjaTablesCanUnfilteredHTML()) {
            ninja_tables_allowed_css_properties();
            $html = wp_kses((new TableBuilderController())->convertRGBtoHex($html), ninja_tables_allowed_html_tags());
        }

        return wp_slash($html);
    }

    protected function assertNoReservedKeys($columnsOrKeys)
    {
        $reserved = DynamicTableManager::getReservedKeys($columnsOrKeys);
        if ($reserved) {
            wp_send_json_error([
                'message' => sprintf(
                    // translators: %s is the reserved column name(s) that conflict
                    __('CSV header "%s" conflicts with a reserved system column. Please rename it.', 'ninja-tables'),
                    implode('", "', $reserved)
                ),
            ], 400);
        }
    }

    protected function uploadedFilePath()
    {
        $tmpName = Arr::get($_FILES, 'file.tmp_name'); // phpcs:ignore WordPress.Security.NonceVerification.Missing

        if (!$tmpName || !is_uploaded_file($tmpName)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is JSON payload for the Vue app, not HTML output
            throw new ImportException(['data' => ['message' => __('Invalid file upload.', 'ninja-tables')]], 423);
        }

        return $tmpName;
    }

    /**
     * @return array[] rows including the header row
     */
    protected function readUploadedCsv($convertFromLatin1)
    {
        $tmpName = $this->uploadedFilePath();

        try {
            if ($convertFromLatin1) {
                $data = mb_convert_encoding(file_get_contents($tmpName), 'UTF-8', 'ISO-8859-1');

                return Csv::readerFromString($data)->fetchAll();
            }

            return Csv::reader($tmpName)->fetchAll();
        } catch (\Throwable $exception) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages are JSON payload for the Vue app, not HTML output
            throw new ImportException(['data' => [
                'errors'  => __('Unable to parse the uploaded CSV file.', 'ninja-tables'),
                'message' => __('CSV parsing failed. Please verify delimiter/encoding and try again.', 'ninja-tables'),
            ]], 423);
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }
    }

    protected function created($tableId)
    {
        return ['message' => __('Successfully added a table.', 'ninja-tables'), 'tableId' => $tableId];
    }
}
