<?php

namespace NinjaTables\App\Hooks\Handlers;

defined('ABSPATH') || exit;

/**
 * One-time backfill: give every table without its own `_ninja_table_settings` a copy of
 * the current global defaults.
 *
 * Such a table reads the live Global Appearance defaults (TableSettings::getTableSettings),
 * so changing those defaults restyled it, while they are meant for new tables only. The
 * copy is exactly what the table shows today, so nothing changes visually.
 *
 * Runs on admin_init (updates from wordpress.org never fire activation), in batches so a
 * large site never stalls one request, until none are left; then a flag stops it.
 */
class SettingsBackfillHandler
{
    const DONE_OPTION = '_ninja_tables_settings_snapshot_backfilled';

    const BATCH = 200;

    public function register()
    {
        add_action('admin_init', [$this, 'maybeBackfill']);
        add_filter('pre_update_option__ninja_table_default_appearance_settings', [$this, 'finishBeforeDefaultsChange']);
    }

    public function maybeBackfill()
    {
        if (get_option(self::DONE_OPTION)) {
            return;
        }

        $this->backfill(self::BATCH);
    }

    /**
     * Runs just before the global defaults are saved, while the option still holds the
     * old ones: finish the backfill first, so tables still waiting keep the look they
     * show now instead of picking up the new defaults. Saving is never blocked.
     *
     * @param mixed $value the new defaults, returned unchanged
     * @return mixed
     */
    public function finishBeforeDefaultsChange($value)
    {
        // Bounded: each pass writes up to BATCH tables, so this ends even on huge sites
        for ($i = 0; $i < 10000 && !get_option(self::DONE_OPTION); $i++) {
            if (!$this->backfill(self::BATCH)) {
                break;
            }
        }

        return $value;
    }

    /**
     * Back-fill up to $limit tables; sets the done flag once none are left.
     *
     * @param int $limit
     * @return int tables updated in this call
     */
    public function backfill($limit)
    {
        $tableIds = $this->tablesWithoutSettings($limit);

        if (!$tableIds) {
            update_option(self::DONE_OPTION, time(), false);
            return 0;
        }

        // The same values those tables read today
        $defaults = ninjaTablesGetDefaultSettings();
        foreach ($tableIds as $tableId) {
            // add, not update: never overwrite a copy written meanwhile
            add_post_meta($tableId, '_ninja_table_settings', $defaults, true);
        }

        return count($tableIds);
    }

    /**
     * Tables with no settings copy. D&D builder tables keep their own design and never
     * read these settings, so they are left out.
     *
     * @param int $limit
     * @return int[]
     */
    protected function tablesWithoutSettings($limit)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time backfill
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = '_ninja_table_settings'
             LEFT JOIN {$wpdb->postmeta} d ON d.post_id = p.ID AND d.meta_key = '_ninja_tables_data_provider'
             WHERE p.post_type = 'ninja-table'
               AND s.meta_id IS NULL
               AND (d.meta_value IS NULL OR d.meta_value <> 'drag_and_drop')
             ORDER BY p.ID ASC
             LIMIT %d",
            (int) $limit
        ));

        return array_map('intval', (array) $ids);
    }
}
