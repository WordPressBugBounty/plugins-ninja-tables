<?php

namespace NinjaTables\App\Hooks\Handlers;

defined('ABSPATH') || exit;

use NinjaTables\App\Services\Render\LoggedInOnly;

/**
 * Marks tables embedded with logged_in_only as soon as the embed is saved (posts, post meta,
 * widgets), and once for embeds saved before this existed, so their feeds are closed before
 * the page is viewed. Rendering the embed marks the table too (PublicDataHandler::getTableArray).
 */
class LoggedInOnlyHandler
{
    const DONE_OPTION = '_ninja_tables_logged_in_only_scanned';

    const CURSOR_OPTION = '_ninja_tables_logged_in_only_scan';

    const LOCK_OPTION = '_ninja_tables_logged_in_only_scan_lock';

    const LOCK_TTL = 300;

    const BATCH = 200;

    public function register()
    {
        add_action('save_post', [$this, 'markFromPost'], 10, 2);
        // Page builders (Elementor's _elementor_data) save their content as post meta.
        add_action('added_post_meta', [$this, 'markFromMeta'], 10, 4);
        add_action('updated_post_meta', [$this, 'markFromMeta'], 10, 4);
        // Text, HTML and block widgets keep their content in widget_* options.
        add_action('added_option', [$this, 'markFromAddedOption'], 10, 2);
        add_action('updated_option', [$this, 'markFromUpdatedOption'], 10, 3);
        add_action('admin_init', [$this, 'maybeScan']);
    }

    public function markFromAddedOption($option, $value)
    {
        $this->markFromWidgets($option, $value);
    }

    public function markFromUpdatedOption($option, $oldValue, $value)
    {
        $this->markFromWidgets($option, $value);
    }

    private function markFromWidgets($option, $value)
    {
        if (is_string($option) && strpos($option, 'widget_') === 0) {
            LoggedInOnly::markFromContent(maybe_serialize($value));
        }
    }

    public function markFromPost($postId, $post)
    {
        if (!$post || wp_is_post_revision($postId) || $post->post_type === 'ninja-table') {
            return;
        }

        LoggedInOnly::markFromContent($post->post_content);
    }

    public function markFromMeta($metaId, $postId, $metaKey, $metaValue)
    {
        if (is_string($metaValue) && !wp_is_post_revision($postId)) {
            LoggedInOnly::markFromContent($metaValue);
        }
    }

    public function maybeScan()
    {
        if (get_option(self::DONE_OPTION)) {
            return;
        }

        // admin_init runs on every admin-ajax request; one request per site scans at a time.
        if (!add_option(self::LOCK_OPTION, time(), '', false)) {
            if (time() - (int) get_option(self::LOCK_OPTION) > self::LOCK_TTL) {
                delete_option(self::LOCK_OPTION);
            }
            return;
        }

        try {
            $this->scan(self::BATCH);
        } finally {
            delete_option(self::LOCK_OPTION);
        }
    }

    /**
     * Scan up to $limit posts and post meta rows past the saved cursor; sets the done flag
     * once both run short.
     *
     * @param int $limit
     * @return int rows read in this call
     */
    public function scan($limit)
    {
        global $wpdb;

        $cursor = get_option(self::CURSOR_OPTION);
        $cursor = is_array($cursor) ? $cursor : ['post' => 0, 'meta' => 0, 'widgets' => 0];
        $limit  = (int) $limit;
        $base   = LoggedInOnly::shortcodeBase();

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time scan
        $posts = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_content FROM {$wpdb->posts}
             WHERE ID > %d
               AND post_type NOT IN ('revision', 'ninja-table')
               AND post_status NOT IN ('trash', 'auto-draft', 'inherit')
               AND post_content LIKE %s
               AND post_content LIKE %s
             ORDER BY ID ASC
             LIMIT %d",
            (int) $cursor['post'],
            '%' . $wpdb->esc_like('logged_in_only') . '%',
            '%' . $wpdb->esc_like($base) . '%',
            $limit
        ));

        $metas = $wpdb->get_results($wpdb->prepare(
            "SELECT m.meta_id, m.meta_value FROM {$wpdb->postmeta} m
             INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
             WHERE m.meta_id > %d
               AND p.post_type NOT IN ('revision', 'ninja-table')
               AND p.post_status NOT IN ('trash', 'auto-draft', 'inherit')
               AND m.meta_value LIKE %s
               AND m.meta_value LIKE %s
             ORDER BY m.meta_id ASC
             LIMIT %d",
            (int) $cursor['meta'],
            '%' . $wpdb->esc_like('logged_in_only') . '%',
            '%' . $wpdb->esc_like($base) . '%',
            $limit
        ));

        // A site has a handful of widget options, so they are read once, in the first batch.
        $widgets = [];
        if (empty($cursor['widgets'])) {
            $widgets = $wpdb->get_col($wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options}
                 WHERE option_name LIKE %s
                   AND option_value LIKE %s
                   AND option_value LIKE %s",
                $wpdb->esc_like('widget_') . '%',
                '%' . $wpdb->esc_like('logged_in_only') . '%',
                '%' . $wpdb->esc_like($base) . '%'
            ));
            $cursor['widgets'] = 1;
        }
        // phpcs:enable

        foreach ((array) $widgets as $widgetOption) {
            LoggedInOnly::markFromContent($widgetOption);
        }

        foreach ((array) $posts as $post) {
            LoggedInOnly::markFromContent($post->post_content);
            $cursor['post'] = (int) $post->ID;
        }

        foreach ((array) $metas as $meta) {
            LoggedInOnly::markFromContent($meta->meta_value);
            $cursor['meta'] = (int) $meta->meta_id;
        }

        if (count((array) $posts) < $limit && count((array) $metas) < $limit) {
            update_option(self::DONE_OPTION, time(), true);
            delete_option(self::CURSOR_OPTION);
        } else {
            update_option(self::CURSOR_OPTION, $cursor, false);
        }

        return count((array) $posts) + count((array) $metas);
    }
}
