<?php

namespace NinjaTables\App\Http\Controllers;

use NinjaTables\Framework\Http\Request\Request;
use  NinjaTables\App\Modules\DataProviders\FluentFormProvider;
use NinjaTables\Framework\Support\Arr;


class FluentFormsController extends Controller
{
    public function index(Request $request)
    {
        if ( ! current_user_can(ninja_table_admin_role())) {
            return;
        }

        if (function_exists('wpFluentForm')) {
            $forms = wpFluent()->table('fluentform_forms')->select(array('id', 'title'))->get();

            return $this->sendSuccess([
                'data' => $forms
            ], 200);
        }
    }

    public function getFormsFields(Request $request, $id)
    {
        $id = intval($id);

        if ( ! current_user_can(ninja_table_admin_role())) {
            return;
        }

        if ( ! FluentFormProvider::canViewEntries($id)) {
            return $this->sendError([
                'data' => [
                    'message' => __('You do not have permission to view this form\'s entries.', 'ninja-tables'),
                    'code'    => 'form_entries_forbidden'
                ]
            ], 403);
        }

        $labels = (new FluentFormProvider())->getFields($id);

        return $this->sendSuccess([
            'data' => $labels
        ], 200);
    }

    public function store(Request $request)
    {
        if ( ! current_user_can(ninja_table_admin_role())) {
            return;
        }

        $messages = array();
        $tableId  = intval(Arr::get($request->all(), 'table_Id'));
        $formId   = intval(Arr::get($request->form, 'id'));

        if ($tableId && get_post_type($tableId) !== 'ninja-table') {
            return $this->sendError([
                'data' => ['message' => __('Invalid table.', 'ninja-tables')]
            ], 423);
        }

        if ( ! FluentFormProvider::canViewEntries($formId)) {
            return $this->sendError([
                'data' => ['message' => ['form' => __('You do not have permission to view this form\'s entries.', 'ninja-tables')]]
            ], 403);
        }

        if ( ! $tableId) {
            // Validate Title
            if (empty(Arr::get($request->all(), 'post_title'))) {
                $messages['title'] = __('The title field is required.', 'ninja-tables');
            }
        }

        // Validate Columns
        $fields = ninja_tables_sanitize_array(Arr::get($request->form, 'fields', array()));

        if ( ! $fields) {
            $messages['fields'] = __('No fields were selected.', 'ninja-tables');
        }

        // If Validation failed
        if (array_filter($messages)) {
            return $this->sendError([
                'data' => [
                    'message' => $messages
                ]
            ], 422);
        }

        $form       = Arr::get($request->all(), 'form');
        $isNewTable = !$tableId;

        $tableId = (new FluentFormProvider())->saveTable($form, $fields, $tableId, $formId);

        // Copy the global defaults into every new table, whatever the engine, like the other
        // sources. Without its own copy a table keeps reading the live defaults, so a later
        // Global Appearance change would restyle it.
        if ($isNewTable && $tableId) {
            do_action('ninja_tables/update_table_settings', $tableId, [
                'request_data' => ['rendering_engine' => sanitize_key(Arr::get($request->all(), 'rendering_engine'))],
            ]);
        }

        return $this->sendSuccess([
            'data' => [
                'table_id' => $tableId,
                'form_id'  => $formId
            ]
        ], 200);
    }

}
