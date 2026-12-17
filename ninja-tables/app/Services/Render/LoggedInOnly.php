<?php

namespace NinjaTables\App\Services\Render;

if (!defined('ABSPATH')) {
    exit;
}

use NinjaTables\Framework\Support\Arr;

/**
 * Tables embedded with the Pro shortcode attribute logged_in_only. The attribute hides the
 * page HTML only, while the public row feeds are requested by table ID alone, so a table
 * seen in such an embed is marked and its feeds then serve logged-out visitors only with a
 * public embed's signed grant.
 *
 * Every public embed carries the grant, so a table marked later never empties a page that
 * was rendered earlier. Feeds of unmarked tables ignore it.
 */
class LoggedInOnly
{
    const META = '_ninja_table_logged_in_only';

    const GRANT_PARAM = 'ninja_public_embed';

    /**
     * Same test as Pro's render filter, so the feeds follow what the page shows.
     */
    public static function requiredBy($shortCodeData)
    {
        return is_array($shortCodeData) && !empty($shortCodeData['logged_in_only']);
    }

    public static function mark($tableId)
    {
        $tableId = intval($tableId);

        if (!$tableId || static::isMarked($tableId) || get_post_type($tableId) !== 'ninja-table') {
            return;
        }

        add_post_meta($tableId, static::META, time(), true);
    }

    public static function isMarked($tableId)
    {
        return (bool) get_post_meta(intval($tableId), static::META, true);
    }

    /**
     * Whether a feed must refuse this request: a marked table, a logged-out visitor, and no
     * valid grant from a public embed of the table.
     */
    public static function blocks($request, $tableId)
    {
        if (!static::isMarked($tableId) || is_user_logged_in()) {
            return false;
        }

        $grant = Arr::get((array) $request, static::GRANT_PARAM, '');

        return !is_string($grant) || $grant === '' || !hash_equals(static::grant($tableId), $grant);
    }

    /**
     * The grant a public embed adds to its feed requests; '' for a logged_in_only embed.
     */
    public static function grantFor($tableId, $shortCodeData)
    {
        return static::requiredBy($shortCodeData) ? '' : static::grant($tableId);
    }

    public static function addGrant($url, $tableId, $shortCodeData)
    {
        $grant = static::grantFor($tableId, $shortCodeData);

        return $grant === '' ? $url : add_query_arg(static::GRANT_PARAM, $grant, $url);
    }

    /**
     * Mark every table that $content embeds with logged_in_only. Reads slashed (page builder
     * JSON) and unslashed content alike; escaped [[shortcodes]] are text, not embeds.
     */
    public static function markFromContent($content)
    {
        if (!is_string($content) || strpos($content, 'logged_in_only') === false) {
            return;
        }

        if (!preg_match_all('/' . get_shortcode_regex([static::shortcodeBase()]) . '/', stripslashes($content), $matches, PREG_SET_ORDER)) {
            return;
        }

        foreach ($matches as $match) {
            if ($match[1] === '[' && $match[6] === ']') {
                continue;
            }

            $atts = shortcode_parse_atts($match[3]);
            if (is_array($atts) && static::requiredBy($atts) && !empty($atts['id'])) {
                static::mark(intval($atts['id']));
            }
        }
    }

    /**
     * The registered table shortcode, as PublicDataHandler registers it.
     */
    public static function shortcodeBase()
    {
        return (string) apply_filters('ninja_tables_shortcode_base', 'ninja_tables');
    }

    protected static function grant($tableId)
    {
        return wp_hash('public_embed|' . intval($tableId));
    }
}
