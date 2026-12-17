<?php

namespace NinjaTables\App\Services\Table;

if (!defined('ABSPATH')) {
    exit;
}

use NinjaTables\Framework\Support\Arr;

/**
 * Which storage/render engine a table uses. The one place that knows the rule
 * "default provider + library=datatables => dynamic table, otherwise the shared items table".
 */
class Engine
{
    const FOOTABLE   = 'footable';
    const DATATABLES = 'datatables';

    public static function of($tableId)
    {
        if (ninja_table_get_data_provider($tableId) !== 'default') {
            return self::FOOTABLE;
        }

        $settings = ninja_table_get_table_settings($tableId, 'public');

        return Arr::get($settings, 'library') === self::DATATABLES ? self::DATATABLES : self::FOOTABLE;
    }

    public static function isDataTables($tableId)
    {
        return self::of($tableId) === self::DATATABLES;
    }

    /**
     * Providers whose rows the DataTables engine can render. Unlike of(), this is
     * about rendering only: non-default providers keep their own storage.
     */
    public static function supportsDataTables($tableId)
    {
        // wp_woo rows come from Pro's provider filter. Listing it here (not behind Pro's
        // flag) keeps an existing DataTables Woo table rendering if Pro is downgraded;
        // the Create drawer only offers DataTables when Pro reports woocommerce_table_dt.
        // wp_woo_reviews rows come from the same kind of filter and need no Pro script,
        // so new review tables are created on DataTables; existing ones keep FooTable.
        $providers = (array) apply_filters('ninja_tables_dt_supported_providers', ['default', 'fluent-form', 'wp-posts', 'raw_sql', 'wp_fct', 'wp_woo', 'wp_woo_reviews']);

        return in_array(ninja_table_get_data_provider($tableId), $providers, true);
    }

    /**
     * DataTables rows come from the provider filter, not a dynamic table. Other
     * non-default providers (e.g. Pro's Google Sheet sync) keep their dynamic table.
     */
    public static function rendersFromProvider($tableId)
    {
        return ninja_table_get_data_provider($tableId) !== 'default' && self::supportsDataTables($tableId);
    }

    /**
     * Rows differ per visitor, so they must never reach HTML shared between visitors.
     */
    public static function rowsVaryByViewer($tableId)
    {
        $varies = get_post_meta($tableId, '_ninja_tables_ff_own_submission_only', true) === 'yes'
                  || (bool) apply_filters('ninja_tables_public_force_own_only', false, $tableId);

        // WP Posts "current user's posts only" (Pro query extra).
        if (!$varies && ninja_table_get_data_provider($tableId) === 'wp-posts') {
            $queryExtra = apply_filters('ninja_table_wp_posts_query_extra', get_post_meta($tableId, '_ninja_wp_posts_query_extra', true), $tableId);
            $varies     = is_array($queryExtra) && Arr::get($queryExtra, 'current_user_posts') === 'true';
        }

        // Custom SQL using viewer placeholders ({current_user_id}, {user:*}, {usermeta:*}, {current_user_role}).
        if (!$varies && ninja_table_get_data_provider($tableId) === 'raw_sql') {
            $sql    = (string) get_post_meta($tableId, '_ninja_table_raw_sql_query', true);
            $varies = (bool) preg_match('/\{(current_user_id|current_user_role|user:[^}]*|usermeta:[^}]*)\}/i', $sql);
        }

        return (bool) apply_filters('ninja_tables_dt_provider_rows_vary_by_viewer', $varies, $tableId);
    }

    /**
     * Rows differ per page (Custom SQL {current_post_id}, {current_post_title}). An Ajax feed
     * has no current post, so these tables are kept server-rendered but never cached.
     */
    public static function rowsVaryByPage($tableId)
    {
        if (ninja_table_get_data_provider($tableId) !== 'raw_sql') {
            return false;
        }

        $sql = (string) get_post_meta($tableId, '_ninja_table_raw_sql_query', true);

        return (bool) preg_match('/\{current_post_(id|title)\}/i', $sql);
    }
}
