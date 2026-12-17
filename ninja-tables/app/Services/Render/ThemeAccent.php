<?php

namespace NinjaTables\App\Services\Render;

/**
 * The site theme's accent colour for front-end filter controls and the date picker
 * (focus ring, ticks, picked date). Printed once as CSS variables on :root, because the
 * date picker popup lives outside the table:
 *   --nt-accent       the colour
 *   --nt-accent-text  white or dark text, whichever reads better on it
 * The stylesheets fall back to #2271b1 when the variables are missing.
 */
class ThemeAccent
{
    const FALLBACK = '#2271b1';

    const HANDLE = 'ninja-tables-accent';

    /** theme.json palette slugs themes use for their main colour, in order of preference. */
    const PALETTE_SLUGS = ['primary', 'accent', 'accent-1', 'brand'];

    private static $color = null;

    public static function color()
    {
        if (self::$color === null) {
            self::$color = self::resolve();
        }

        return self::$color;
    }

    /**
     * First match wins: the ninja_tables_accent_color filter, the theme.json palette,
     * a few popular classic themes' Customizer colours, then the fallback blue.
     */
    public static function resolve()
    {
        $filtered = self::sanitize(apply_filters('ninja_tables_accent_color', ''));
        if ($filtered) {
            return $filtered;
        }

        if (function_exists('wp_get_global_settings')) {
            $palette = wp_get_global_settings(['color', 'palette', 'theme']);
            if (is_array($palette)) {
                foreach (self::PALETTE_SLUGS as $slug) {
                    foreach ($palette as $entry) {
                        if (is_array($entry) && isset($entry['slug']) && $entry['slug'] === $slug) {
                            $color = self::sanitize(isset($entry['color']) ? $entry['color'] : '');
                            if ($color) {
                                return $color;
                            }
                        }
                    }
                }
            }
        }

        $classic = '';
        switch (get_template()) {
            case 'storefront':
                $classic = get_theme_mod('storefront_accent_color');
                break;
            case 'astra':
                $settings = get_option('astra-settings');
                $classic  = is_array($settings) && isset($settings['theme-color']) ? $settings['theme-color'] : '';
                break;
            case 'oceanwp':
                $classic = get_theme_mod('ocean_primary_color');
                break;
        }

        $classic = self::sanitize($classic);

        return $classic ? $classic : self::FALLBACK;
    }

    /**
     * Only a hex colour is ever printed; anything else (CSS variables, rgb(), junk) is ignored.
     */
    public static function sanitize($color)
    {
        if (!is_string($color)) {
            return '';
        }

        $color = strtolower(trim($color));
        if (!preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/', $color)) {
            return '';
        }

        if (strlen($color) === 4) {
            $color = '#' . $color[1] . $color[1] . $color[2] . $color[2] . $color[3] . $color[3];
        }

        return $color;
    }

    /**
     * White or dark text for the given background, whichever has the higher contrast (WCAG).
     */
    public static function textOn($hex)
    {
        $hex = self::sanitize($hex);
        if (!$hex) {
            return '#ffffff';
        }

        $lum = self::luminance($hex);
        $onWhite = 1.05 / ($lum + 0.05);
        $onDark  = ($lum + 0.05) / (self::luminance('#1f2328') + 0.05);

        return $onWhite >= $onDark ? '#ffffff' : '#1f2328';
    }

    private static function luminance($hex)
    {
        $channels = [];
        foreach ([1, 3, 5] as $offset) {
            $c = hexdec(substr($hex, $offset, 2)) / 255;
            $channels[] = $c <= 0.03928 ? $c / 12.92 : pow(($c + 0.055) / 1.055, 2.4);
        }

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }

    public static function css()
    {
        $color = self::color();

        return ':root{--nt-accent:' . $color . ';--nt-accent-text:' . self::textOn($color) . ';}';
    }

    /**
     * Prints the variables once per page, from whichever engine renders first. An inline-only
     * style handle, so it works whether the stylesheets come from the build or the dev server.
     */
    public static function enqueue()
    {
        if (wp_style_is(self::HANDLE, 'enqueued')) {
            return;
        }

        wp_register_style(self::HANDLE, false, [], NINJA_TABLES_VERSION);
        wp_enqueue_style(self::HANDLE);
        wp_add_inline_style(self::HANDLE, self::css());
    }
}
