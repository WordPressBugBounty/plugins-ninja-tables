<?php

namespace NinjaTables\App\Modules\Integrations\Elementor;

if (!defined('ABSPATH')) {
    exit;
}

use NinjaTables\App\Modules\Integrations\BaseIntegration;
use NinjaTables\App\Services\Vite;
use NinjaTables\Framework\Support\Arr;

/**
 * Native "Ninja Tables" widget for Elementor.
 */
class ElementorIntegration extends BaseIntegration
{
    public function register()
    {
        // These hooks fire only when Elementor is active, so nothing here runs without it.
        add_action('elementor/widgets/register', [$this, 'registerWidget']);
        add_action('elementor/editor/after_enqueue_scripts', [$this, 'enqueueEditorScript']);
        add_filter('elementor/document/save/data', [$this, 'onDocumentSave'], 10, 2);
        add_action('wp_ajax_' . DesignSettings::AJAX_ACTION, [$this, 'ajaxDesignValues']);
    }

    public function registerWidget($widgetsManager)
    {
        // TableWidget extends an Elementor class, so it may only load from this hook.
        if (!class_exists('\Elementor\Widget_Base')) {
            return;
        }

        $widgetsManager->register(new TableWidget());
    }

    /**
     * Loads each widget's design values into the panel when it opens (editor only).
     */
    public function enqueueEditorScript()
    {
        Vite::enqueueScript('ninja-tables-elementor-editor', 'js/ninja-tables-elementor-editor.js', ['jquery']);

        wp_localize_script('ninja-tables-elementor-editor', 'ninjaTablesElementor', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'action'  => DesignSettings::AJAX_ACTION,
            'nonce'   => wp_create_nonce(DesignSettings::AJAX_ACTION),
        ]);
    }

    /**
     * Writes changed design values back to their tables and keeps them out of the page.
     *
     * @param array $data
     * @param object|null $document Elementor's Document
     * @return array
     */
    public function onDocumentSave($data, $document = null)
    {
        if (!is_array($data)) {
            return $data;
        }

        $isAutosave = Arr::get($data, 'settings.post_status') === 'autosave'
            || ($document && method_exists($document, 'is_autosave') && $document->is_autosave());

        // Elementor refuses the save right after this filter when the user cannot edit the page.
        if ($document && method_exists($document, 'is_editable_by_current_user') && !$document->is_editable_by_current_user()) {
            $isAutosave = true;
        }

        return DesignSettings::onDocumentSave($data, $isAutosave);
    }

    public function ajaxDesignValues()
    {
        check_ajax_referer(DesignSettings::AJAX_ACTION, 'nonce');

        $tableId = isset($_POST['table_id']) ? absint(wp_unslash($_POST['table_id'])) : 0;

        wp_send_json_success(DesignSettings::editorPayload($tableId));
    }

    /**
     * The shortcode the widget renders for a table. Drag-and-drop tables have their
     * own shortcode, as in the Gutenberg block. Kept here, outside the widget class,
     * so it can be tested without Elementor.
     *
     * @param int $tableId
     * @return string
     */
    public static function shortcodeFor($tableId)
    {
        $tableId = absint($tableId);

        if (ninja_table_get_data_provider($tableId) === 'drag_and_drop') {
            return sprintf('[ninja_table_builder id="%d"]', $tableId);
        }

        return sprintf('[%s id="%d"]', apply_filters('ninja_tables_shortcode_base', 'ninja_tables'), $tableId);
    }
}
