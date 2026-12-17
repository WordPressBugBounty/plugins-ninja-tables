<?php

namespace NinjaTables\App\Hooks\Handlers;

use NinjaTables\App\Services\Render\DataTablesProviderRows;
use NinjaTables\App\Services\Render\DataTablesRowFormatter;
use NinjaTables\App\Services\Render\LoggedInOnly;
use NinjaTables\App\Services\Render\PublicRowWindow;
use NinjaTables\App\Services\Render\RowDetails;
use NinjaTables\App\Services\Table\Engine;
use NinjaTables\Framework\Support\Arr;

class AjaxHandler
{
    public function register()
    {
        add_action('wp_ajax_wp_ajax_ninja_tables_public_action', [$this, 'registerAjaxRoutes'], 100);
        add_action('wp_ajax_nopriv_wp_ajax_ninja_tables_public_action', [$this, 'registerAjaxRoutes'], 100);
    }

    public function registerAjaxRoutes()
    {
        $validRoutes = array(
            'get-all-data' => 'getAllData',
        );

        $requestedRoute = sanitize_key(Arr::get($_REQUEST, 'target_action')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

        if (isset($validRoutes[$requestedRoute])) {
            $this->{$validRoutes[$requestedRoute]}();
        }

        wp_die();
    }

    public function getAllData()
    {
        $request = ninjaTablesRequest();

        $tableId = intval(Arr::get($request, 'table_id'));
        $table = get_post($tableId);
        if (!$table || $table->post_type !== 'ninja-table' || $table->post_status !== 'publish') {
            wp_send_json([], 200);
        }

        if (LoggedInOnly::blocks($request, $tableId)) {
            wp_send_json([], 200);
        }

        do_action('ninja_table_doing_ajax_table_data', $tableId);
        $defaultSorting = sanitize_text_field(Arr::get($request, 'default_sorting'));
        $tableSettings  = ninja_table_get_table_settings($tableId, 'public');
        $is_ajax_table  = true;

        if (Arr::get($tableSettings, 'render_type') == 'legacy_table') {
            $is_ajax_table = false;
        }

        $is_ajax_table = apply_filters('ninja_table_is_public_ajax_table', $is_ajax_table, $tableId);

        if (!$tableSettings || !$is_ajax_table) {
            wp_send_json_success([], 200);
        }

        // Review tables: DataTables ones load rows only from their own signed feed.
        // FooTable pages sign the shortcode's sf_* filter into this request, bound to the
        // table, so a signed request gets only the filtered rows and a forged one gets none.
        // A request with no signature (a page cached before the update) still gets every
        // row, as before, so cached pages don't go empty; strict blocking comes later.
        // Tables that list pending reviews require the signature now: those aren't public.
        $lockedFilters = [];
        if (ninja_table_get_data_provider($tableId) === 'wp_woo_reviews') {
            if (Arr::get($tableSettings, 'library') === Engine::DATATABLES) {
                wp_send_json([], 200);
            }

            if (Arr::get($request, 'ninja_rows_sig', '') !== '' || $this->listsPendingReviews($tableId)) {
                $lockedFilters = DataTablesRowFormatter::getSignedProviderRowsFilters($request, $tableId);
                if ($lockedFilters === null) {
                    wp_send_json([], 200);
                }
            }
        }

        $maxRows = intval(apply_filters('ninja_tables_public_max_rows', 3000));

        $skip  = intval(Arr::get($request, 'skip_rows', 0));
        $limit = intval(Arr::get($request, 'limit_rows', 0));

        if ($skip < 0) {
            $skip = 0;
        }

        if (!$limit && !$skip && Arr::get($request, 'chunk_number') !== null) {
            $chunkNumber = max(0, intval(Arr::get($request, 'chunk_number', 0)));
            $perChunk    = ninjaTablePerChunk($tableId);
            $window      = PublicRowWindow::resolve($tableId, $chunkNumber * $perChunk, $perChunk, false, $perChunk);
        } else {
            // The shortcode's skip/limit window is trusted only with the renderer's signature.
            $signed = PublicRowWindow::isSigned($request, $tableId, $skip, $limit);

            if ($signed && Arr::get($request, 'chunk_number') !== null) {
                // A signed window too large for one request comes in chunks; the chunk number
                // only moves inside the signed window. Unsigned requests never get here.
                $window = PublicRowWindow::signedChunk($tableId, $skip, $limit, Arr::get($request, 'chunk_number'), ninjaTablePerChunk($tableId));
            } else {
                $window = PublicRowWindow::resolve($tableId, $skip, $limit, $signed, $maxRows);
            }
        }

        if (!$window) {
            wp_send_json([], 200);
        }

        list($skip, $limit) = $window;

        $ownOnly = sanitize_text_field(Arr::get($request, 'own_only', '')) == 'yes';

        // A table configured "users see only their own rows" must be enforced on
        // the server: a crafted request that omits own_only must not receive every
        // row. Pro answers this from the table's front-end-editing settings; with
        // Pro absent there is no own-data table and $ownOnly is unchanged.
        $ownOnly = (bool) apply_filters('ninja_tables_public_force_own_only', $ownOnly, $tableId);

        $tableColumns   = ninja_table_get_table_columns($tableId);
        $formatted_data = ninjaTablesGetTablesDataByID(
            $tableId,
            $tableColumns,
            $defaultSorting,
            false,
            $limit,
            $skip,
            $ownOnly
        );

        $formatted_data = apply_filters('ninja_tables_get_public_data', $formatted_data, $tableId);
        $formatted_data = DataTablesProviderRows::applyLockedFilters((array) $formatted_data, $lockedFilters);
        $formatted_data = DataTablesProviderRows::escapeFooTableRows($tableId, $formatted_data, $tableColumns);
        $formatted_data = RowDetails::applyToRows($formatted_data, RowDetails::context($tableId, $tableColumns));

        if (ninja_tables_provider_executes_shortcodes($tableId)) {
            $newStyledData = [];
            $counter       = $skip;
            foreach ($formatted_data as $index => $datum) {
                $datum           = array_map(function ($value) {
                    if (is_string($value)) {
                        return do_shortcode($value);
                    }

                    return $value;
                }, $datum);
                $newStyledData[] = [
                    'options' => [
                        'classes' => (isset($datum['___id___'])) ? 'ninja_table_row_' . $counter . ' nt_row_id_' . $datum['___id___'] : 'ninja_table_row_' . $counter,
                    ],
                    'value'   => $datum
                ];
                $counter         = $counter + 1;
            }
            $formatted_data = $newStyledData;
        }

        wp_send_json($formatted_data, 200);

        wp_die();
    }

    /**
     * Whether a review table lists pending (unapproved) reviews: Pro's query status
     * "unapproved" or "all". Unset or "approved" means approved reviews only.
     */
    private function listsPendingReviews($tableId)
    {
        $conditions = get_post_meta($tableId, '_ninja_table_woo_reviews_query_conditions', true);
        $status     = is_array($conditions) ? Arr::get($conditions, 'status', '') : '';

        return is_string($status) && $status !== '' && $status !== 'approved';
    }
}
