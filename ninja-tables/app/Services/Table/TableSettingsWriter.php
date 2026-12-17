<?php

namespace NinjaTables\App\Services\Table;

if (!defined('ABSPATH')) {
    exit;
}

use NinjaTables\App\Models\Post;

/**
 * Writes table settings edited inside a page builder (the Gutenberg block, the Elementor
 * widget) back into the table itself, so every place the table is shown stays in step.
 */
class TableSettingsWriter
{
    /**
     * Merge $settings into the table's saved settings.
     *
     * @param int   $tableId
     * @param array $settings Only the keys the editor changed or shows; null removes a key.
     * @return bool Whether anything was written.
     */
    public static function merge($tableId, array $settings)
    {
        $tableId = intval($tableId);

        if (!$tableId || get_post_type($tableId) !== 'ninja-table') {
            return false;
        }

        if (!current_user_can(ninja_table_admin_role())) {
            return false;
        }

        // A null value removes that saved setting, so the table falls back to its default
        // (the Elementor widget's "Table default"). Taken out before sanitizing turns it into ''.
        $remove = array_keys(array_filter($settings, function ($value) {
            return $value === null;
        }));
        $settings = array_diff_key($settings, array_flip($remove));

        $tablePreference = $settings ? ninja_tables_sanitize_array($settings) : [];

        $existingTableSettings = ninja_table_get_table_settings($tableId, 'admin');
        if (!is_array($existingTableSettings)) {
            $existingTableSettings = [];
        }

        // Keep previously saved table settings for keys the editor did not send.
        // No merge with the Global Appearance defaults: those are for new tables only, and
        // filling an existing table's missing keys from them would restyle it on save.
        // A table with no saved settings already gets the defaults from the call above.
        $mergedSettings = wp_parse_args($tablePreference, $existingTableSettings);
        foreach ($remove as $key) {
            unset($mergedSettings[$key]);
        }

        if (!empty($mergedSettings['sorting_column_by'])) {
            $direction = strtoupper($mergedSettings['sorting_column_by']);
            if (!in_array($direction, ['ASC', 'DESC'], true)) {
                $mergedSettings['sorting_column_by'] = 'DESC';
            }
        }

        if (!empty($mergedSettings['sorting_column'])) {
            $mergedSettings['sorting_column'] = sanitize_key($mergedSettings['sorting_column']);
        }

        if ($mergedSettings === $existingTableSettings) {
            return false;
        }

        Post::updatedSettings($tableId, '', $mergedSettings);

        return true;
    }
}
