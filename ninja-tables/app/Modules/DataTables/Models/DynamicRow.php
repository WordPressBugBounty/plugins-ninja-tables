<?php

namespace NinjaTables\App\Modules\DataTables\Models;

use NinjaTables\App\Models\Model;
use NinjaTables\App\Modules\DataTables\Database\DynamicTableManager;
use NinjaTables\App\Modules\DataTables\Query\NumericFilter;
use NinjaTables\App\Support\DateSort;
use NinjaTables\Framework\Support\Arr;

class DynamicRow
{
    // Most decimals a Totals Row total shows (_dtTotals.mjs MAX_DECIMALS).
    const TOTAL_MAX_DECIMALS = 10;

    private $restrictOwnerId = null;
    protected $tableId;

    protected $tableManager;

    protected $columns;

    /**
     * Rows the last batchInsert() could not store: [['index' => int, 'error' => string], ...].
     * 'index' is the row's 0-based position in the $rows passed in.
     *
     * @var array
     */
    protected $failedRows = [];

    /**
     * Column keys the visitor's search is limited to ("Search in" picker), or null for all.
     *
     * @var array|null
     */
    protected $searchInKeys = null;

    /**
     * Lowercased, sanitized names of columns visitors may not search, filter or list.
     *
     * @var array
     */
    protected $hiddenColumns = [];

    /**
     * Lowercased, sanitized names of the only columns visitor filters may target, or null for no limit.
     *
     * @var array|null
     */
    protected $filterColumns = null;

    public function __construct($tableId)
    {
        $this->tableId      = intval($tableId);
        $this->tableManager = new DynamicTableManager($tableId);
        $this->columns      = get_post_meta($tableId, '_ninja_table_columns', true) ?: [];
    }

    /**
     * When set to an owner id, getAll() and count() return only that owner's
     * rows. Used to enforce a table's "own data only" setting on the public
     * feed; pass -1 for an anonymous viewer so nothing matches.
     *
     * @param int|null $ownerId
     * @return $this
     */
    public function restrictToOwner($ownerId)
    {
        $this->restrictOwnerId = ($ownerId === null) ? null : (int) $ownerId;

        return $this;
    }

    /**
     * Limit the global search to these column keys (the front-end "Search in" picker).
     * Keys are only ever compared with the table's own columns, never used in SQL as given.
     * An empty list, or one matching no column, means every searchable column (the default).
     *
     * @param array|null $keys
     * @return $this
     */
    public function setSearchColumns($keys)
    {
        $this->searchInKeys = (is_array($keys) && $keys) ? array_values(array_map('strval', $keys)) : null;

        return $this;
    }

    /**
     * Keep these column keys ("Details only" while row details are on) out of the
     * search, the visitor's filters (withoutHiddenColumns()) and getDistinctValues().
     *
     * @param array $keys
     * @return $this
     */
    public function hideColumns($keys)
    {
        $this->hiddenColumns = [];
        foreach ((array) $keys as $key) {
            if (is_scalar($key) && (string) $key !== '') {
                $this->hiddenColumns[] = strtolower($this->tableManager->sanitizeColumnName((string) $key));
            }
        }

        return $this;
    }

    /**
     * Limit the visitor's filters (withoutHiddenColumns()) to these column keys. Deleted
     * columns stay in the database table and system columns are always there, so a filter
     * on them would let a visitor test their values through the row counts.
     *
     * @param array $keys
     * @return $this
     */
    public function allowFilterColumns($keys)
    {
        $this->filterColumns = [];
        foreach ((array) $keys as $key) {
            if (is_scalar($key) && (string) $key !== '') {
                $this->filterColumns[] = strtolower($this->tableManager->sanitizeColumnName((string) $key));
            }
        }

        return $this;
    }

    protected function isHiddenColumn($key)
    {
        return $this->hiddenColumns
            && in_array(strtolower($this->tableManager->sanitizeColumnName((string) $key)), $this->hiddenColumns, true);
    }

    protected function isFilterableByVisitor($key)
    {
        return is_scalar($key)
            && !$this->isHiddenColumn($key)
            && ($this->filterColumns === null
                || in_array(strtolower($this->tableManager->sanitizeColumnName((string) $key)), $this->filterColumns, true));
    }

    /**
     * The visitor's filters without hidden columns; a filter left with no column is dropped.
     * Shortcode-locked filters are not passed here, so they keep restricting the rows.
     *
     * @param array $filters
     * @return array
     */
    public function withoutHiddenColumns($filters)
    {
        if ((!$this->hiddenColumns && $this->filterColumns === null) || !is_array($filters)) {
            return $filters;
        }

        $visible = [];
        foreach ($filters as $index => $filter) {
            if (!is_array($filter)) {
                continue;
            }

            // Same column choice as applyCustomFilters(): "columns" when given, else "column".
            $columns = Arr::get($filter, 'columns', []);
            if (!empty($columns) && is_array($columns)) {
                $filter['columns'] = array_values(array_filter($columns, function ($column) {
                    return $this->isFilterableByVisitor($column);
                }));
                if (!$filter['columns']) {
                    continue;
                }
            } else {
                $column = Arr::get($filter, 'column');
                if ($column !== null && $column !== '' && !$this->isFilterableByVisitor($column)) {
                    continue;
                }
            }

            $visible[$index] = $filter;
        }

        return $visible;
    }

    private function applyOwnerScope($query)
    {
        if ($this->restrictOwnerId !== null) {
            $query->where(DynamicTableManager::COL_OWNER_ID, $this->restrictOwnerId);
        }

        return $query;
    }

    public function getTableManager()
    {
        return $this->tableManager;
    }

    public function newQuery()
    {
        return Model::resolveConnection()->table('ninja_tables_dt_' . $this->tableId);
    }

    public function tableExists()
    {
        return $this->tableManager->tableExists();
    }

    public function insert($values, $settings = [], $position = null, $ownerId = null)
    {
        if (!$this->tableExists()) {
            return false;
        }

        if ($position === null) {
            $position = $this->getNextPosition();
        }

        $data = [
            DynamicTableManager::COL_POSITION => $position,
            DynamicTableManager::COL_OWNER_ID => $ownerId ?: get_current_user_id(),
            DynamicTableManager::COL_SETTINGS => !empty($settings) ? maybe_serialize($settings) : null,
        ];

        $existingColumns = $this->tableManager->getExistingColumns();
        $systemColumns   = DynamicTableManager::getSystemColumns();
        foreach ($this->columns as $column) {
            $key          = Arr::get($column, 'key', '');
            $sanitizedKey = $this->tableManager->sanitizeColumnName($key);

            if (in_array($sanitizedKey, $systemColumns)) {
                continue;
            }

            if (in_array($sanitizedKey, $existingColumns) && isset($values[$key])) {
                $data[$sanitizedKey] = is_array($values[$key]) ? json_encode($values[$key]) : $values[$key];
            }
        }

        return $this->newQuery()->insertGetId($data);
    }

    public function update($rowId, $values, $settings = null)
    {
        if (!$this->tableExists()) {
            return false;
        }

        $data = [];

        if ($settings !== null) {
            $data[DynamicTableManager::COL_SETTINGS] = !empty($settings) ? maybe_serialize($settings) : null;
        }

        $existingColumns = $this->tableManager->getExistingColumns();
        foreach ($this->columns as $column) {
            $key          = Arr::get($column, 'key', '');
            $sanitizedKey = $this->tableManager->sanitizeColumnName($key);

            if (in_array($sanitizedKey, $existingColumns) && array_key_exists($key, $values)) {
                $data[$sanitizedKey] = is_array($values[$key]) ? json_encode($values[$key]) : $values[$key];
            }
        }

        if (empty($data)) {
            return true;
        }

        return $this->newQuery()->where(DynamicTableManager::COL_ID, $rowId)->update($data) !== false;
    }

    public function delete($rowId)
    {
        if (!$this->tableExists()) {
            return false;
        }

        return $this->newQuery()->where(DynamicTableManager::COL_ID, $rowId)->delete() !== false;
    }

    public function deleteMany($rowIds)
    {
        if (!$this->tableExists() || empty($rowIds)) {
            return false;
        }

        $ids = array_map('intval', $rowIds);

        return $this->newQuery()->whereIn(DynamicTableManager::COL_ID, $ids)->delete() !== false;
    }

    public function find($rowId)
    {
        if (!$this->tableExists()) {
            return null;
        }

        $query = $this->newQuery()->where(DynamicTableManager::COL_ID, $rowId);
        $this->applyOwnerScope($query);

        return $query->first();
    }

    /**
     * @param string|null $thenBy    a second column to order by (Row Grouping: the group
     *                               column comes first, the visitor's sort within it)
     * @param string      $thenOrder ASC|DESC for $thenBy
     */
    public function getAll($perPage = 20, $page = 1, $orderBy = null, $order = 'ASC', $search = null, $customFilters = [], $thenBy = null, $thenOrder = 'ASC')
    {
        if (!$this->tableExists()) {
            return [];
        }

        if ($orderBy === null) {
            $orderBy = DynamicTableManager::COL_POSITION;
        }

        $offset = ($page - 1) * $perPage;

        $allowedOrderBy = array_merge(
            [DynamicTableManager::COL_ID, DynamicTableManager::COL_POSITION, DynamicTableManager::COL_CREATED_AT, DynamicTableManager::COL_UPDATED_AT],
            $this->getColumnKeys()
        );
        $orderBy = in_array($orderBy, $allowedOrderBy) ? $orderBy : DynamicTableManager::COL_POSITION;

        $query = $this->newQuery();

        $this->applySearchConditions($query, $search);
        $this->applyCustomFilters($query, $customFilters);
        $this->applyOwnerScope($query);

        if ($thenBy !== null) {
            $this->applyGroupOrder($query, $orderBy, $order);
            if ($thenBy !== $orderBy && in_array($thenBy, $allowedOrderBy, true)) {
                $this->applyOrder($query, $thenBy, $thenOrder);
            }
        } else {
            $this->applyOrder($query, $orderBy, $order);
        }

        // Stable tie-breaker so offset paging can't drop/duplicate rows that
        // share the ordering value (e.g. duplicate __position).
        if ($orderBy !== DynamicTableManager::COL_ID) {
            $query->orderBy(DynamicTableManager::COL_ID, 'ASC');
        }

        $results = $query->offset($offset)
                        ->limit($perPage)
                        ->get();

        return is_array($results) ? $results : $results->toArray();
    }

    // Order by one (allow-listed, sanitized) column. Cells are stored as text, so date and
    // number columns need their own ordering.
    private function applyOrder($query, $orderBy, $order)
    {
        $order  = strtoupper((string) $order) === 'DESC' ? 'DESC' : 'ASC';
        $column = Arr::first($this->columns, function ($column) use ($orderBy) {
            return $this->tableManager->sanitizeColumnName(Arr::get($column, 'key', '')) === $orderBy;
        });

        $type   = Arr::get($column, 'data_type');
        $sorted = $type === 'date' && DateSort::orderBy($query, "`{$orderBy}`", [], $order, $column);
        if (!$sorted && $type === 'number') {
            // Non-numeric text casts to 0; the raw value keeps those in text order
            $query->orderByRaw(NumericFilter::castExpression($orderBy, $column) . " {$order}")
                  ->orderBy($orderBy, $order);
            $sorted = true;
        }
        if (!$sorted) {
            $query->orderBy($orderBy, $order);
        }
    }

    /**
     * Row Grouping: order by the group column so each group's rows sit together, as groupsOf()
     * groups them: every clause reads the cell with NULL as empty, so the empty group's rows tie
     * (the visitor's sort then orders them) and sit after the others; the column itself comes
     * last, so a date or number ordering that ties different texts ("1", "1.0") keeps each together.
     */
    private function applyGroupOrder($query, $orderBy, $order)
    {
        $order  = strtoupper((string) $order) === 'DESC' ? 'DESC' : 'ASC';
        $column = Arr::first($this->columns, function ($column) use ($orderBy) {
            return $this->tableManager->sanitizeColumnName(Arr::get($column, 'key', '')) === $orderBy;
        });
        // $orderBy is allow-listed and sanitized by getAll().
        $value = "COALESCE(`{$orderBy}`, '')";

        $query->orderByRaw("({$value} = '') ASC");

        $type = Arr::get($column, 'data_type');
        if ($type === 'date') {
            DateSort::orderBy($query, $value, [], $order, $column);
        } elseif ($type === 'number') {
            $query->orderByRaw(str_replace("`{$orderBy}`", $value, NumericFilter::castExpression($orderBy, $column)) . " {$order}");
        }

        $query->orderByRaw("{$value} {$order}");
    }

    /**
     * Row Grouping: the group of each given row and how many rows matching the search and
     * filters (the same scope as count()) each of those groups holds.
     *
     * The database decides what "the same value" is (the column's collation, as for the
     * ORDER BY that keeps a group's rows together), so a row's group and its count always
     * agree: "Apple" and "apple" are one group wherever the collation says so. An empty cell
     * and NULL are one group. Each group is named by its lowest value.
     *
     * @param string $columnKey the column's key
     * @param array  $rowIds    the ids of the rows on the page
     * @return array ['keys' => row id => group name, 'counts' => group name => int]
     */
    public function groupsOf($columnKey, $rowIds, $search = null, $customFilters = [])
    {
        $empty = ['keys' => [], 'counts' => []];
        if (!$this->tableExists() || !is_array($rowIds) || !$rowIds) {
            return $empty;
        }

        $colName = $this->tableManager->sanitizeColumnName($columnKey);
        if (!in_array($colName, $this->tableManager->getExistingColumns(), true) || $this->isHiddenColumn($columnKey)) {
            return $empty;
        }

        $rowIds = array_values(array_unique(array_map('intval', $rowIds)));
        // $colName is sanitized and checked against the real columns; values go in as bindings.
        $value = "COALESCE(`{$colName}`, '')";

        $pageValues = [];
        foreach ($this->newQuery()->whereIn(DynamicTableManager::COL_ID, $rowIds)->selectRaw("{$value} AS nt_value")->get() as $row) {
            $pageValues[] = (string) Arr::get((array) $row, 'nt_value', '');
        }
        $pageValues = array_values(array_unique($pageValues));
        if (!$pageValues) {
            return $empty;
        }

        // The page's groups over every matching row (an IN on the column matches like GROUP BY).
        $placeholders = implode(', ', array_fill(0, count($pageValues), '?'));
        $groups       = $this->scopedQuery($search, $customFilters)
            ->whereRaw("{$value} IN ({$placeholders})", $pageValues)
            ->selectRaw("MIN({$value}) AS nt_group, COUNT(*) AS nt_count")
            ->groupByRaw($value)
            ->get();

        $names  = [];
        $counts = [];
        foreach ($groups as $group) {
            $group           = (array) $group;
            $name            = (string) Arr::get($group, 'nt_group', '');
            $names[]         = $name;
            $counts[$name]   = (int) Arr::get($group, 'nt_count', 0);
        }
        if (!$names) {
            return $empty;
        }

        // Each page row's group, compared by the database exactly as it grouped them.
        $cases    = [];
        $bindings = [];
        foreach ($names as $i => $name) {
            $cases[]    = "WHEN {$value} = ? THEN ?";
            $bindings[] = $name;
            $bindings[] = $i;
        }
        $keys = [];
        $rows = $this->newQuery()
            ->whereIn(DynamicTableManager::COL_ID, $rowIds)
            ->select(DynamicTableManager::COL_ID)
            ->selectRaw('CASE ' . implode(' ', $cases) . ' END AS nt_group_index', $bindings)
            ->get();
        foreach ($rows as $row) {
            $row   = (array) $row;
            $index = Arr::get($row, 'nt_group_index');
            if ($index !== null && isset($names[(int) $index])) {
                $keys[(int) Arr::get($row, DynamicTableManager::COL_ID)] = $names[(int) $index];
            }
        }

        return ['keys' => $keys, 'counts' => $counts];
    }

    public function count($search = null, $customFilters = [])
    {
        if (!$this->tableExists()) {
            return 0;
        }

        $query = $this->newQuery();

        $this->applySearchConditions($query, $search);
        $this->applyCustomFilters($query, $customFilters);
        $this->applyOwnerScope($query);

        return (int) $query->count();
    }

    /**
     * Totals Row: one total per column over every row the search and filters match
     * (the same scope as count()). A cell is read like the browser reads it
     * (_dtTotals.mjs toNumber): tags and <del> prices dropped, then everything but
     * digits . , -, then the column's separators; a cell that is not one number is skipped.
     *
     * @param array $totals column key => sum|avg|min|max|count
     * @return array ['totals' => key => float|int|null, 'decimals' => key => int (most decimals in a cell, max TOTAL_MAX_DECIMALS)]
     */
    public function aggregate($totals, $search = null, $customFilters = [])
    {
        $empty = ['totals' => [], 'decimals' => []];
        if (!$this->tableExists() || !is_array($totals) || !$totals) {
            return $empty;
        }

        $existing = $this->tableManager->getExistingColumns();
        $picked   = [];
        foreach ($totals as $key => $fn) {
            if (!in_array($fn, ['sum', 'avg', 'min', 'max', 'count'], true)) {
                continue;
            }
            $colName = $this->tableManager->sanitizeColumnName($key);
            if (in_array($colName, $existing, true)) {
                $column   = $this->getColumnBySanitizedName($colName);
                $picked[] = [
                    'key'   => (string) $key,
                    'fn'    => $fn,
                    'col'   => $colName,
                    'comma' => $column && Arr::get($column, 'decimalSeparator') === ',',
                ];
            }
        }
        if (!$picked) {
            return $empty;
        }

        return $this->useSqlTotals()
            ? $this->aggregateInSql($picked, $search, $customFilters)
            : $this->aggregateInPhp($picked, $search, $customFilters);
    }

    /**
     * Whether the database can read cells itself (REGEXP_REPLACE: MySQL 8.0.4+, MariaDB 10.0.5+).
     * Older servers total in PHP instead.
     */
    protected function useSqlTotals()
    {
        static $supported = null;
        if ($supported === null) {
            global $wpdb;
            $info = (string) $wpdb->db_server_info();
            if (stripos($info, 'mariadb') !== false) {
                // e.g. "5.5.5-10.6.12-MariaDB": the MariaDB version follows the 5.5.5- prefix.
                $version   = preg_match('/(\d+\.\d+\.\d+)-MariaDB/i', $info, $m) ? $m[1] : '0';
                $supported = version_compare($version, '10.0.5', '>=');
            } else {
                $supported = version_compare((string) $wpdb->db_version(), '8.0.4', '>=');
            }
        }

        return $supported;
    }

    private function aggregateInSql($picked, $search, $customFilters)
    {
        $sqlFns = ['sum' => 'SUM', 'avg' => 'AVG', 'min' => 'MIN', 'max' => 'MAX', 'count' => 'COUNT'];
        // The patterns go in as bindings: the query builder reads any "?" in raw SQL as a placeholder.
        $tagsPattern  = '<del>.*?</del>|<[^>]*>';
        $otherPattern = '[^0-9.,-]';
        // One number, as JavaScript's Number() takes it: "1.", ".5", "-7"; not "1-2" or "1.2.3".
        $onePattern = '^-?([0-9]+[.]?[0-9]*|[.][0-9]+)$';

        $selects  = [];
        $bindings = [];
        foreach ($picked as $i => $p) {
            // $p['col'] is sanitized and checked against the real columns; the rest is static SQL.
            $clean = "REGEXP_REPLACE(REGEXP_REPLACE(`{$p['col']}`, ?, ''), ?, '')";
            $clean = $p['comma']
                ? "REPLACE(REPLACE({$clean}, '.', ''), ',', '.')"
                : "REPLACE({$clean}, ',', '')";
            $cleanBindings = [$tagsPattern, $otherPattern];

            // 12 decimals while totalling so rounding each cell never adds up; display keeps at most 10.
            $selects[] = $sqlFns[$p['fn']] . "(CASE WHEN {$clean} REGEXP ? THEN CAST({$clean} AS DECIMAL(38,12)) END) AS `nt_total_{$i}`";
            $bindings  = array_merge($bindings, $cleanBindings, [$onePattern], $cleanBindings);

            $decimals  = "IF(LOCATE('.', {$clean}) = 0, 0, CHAR_LENGTH(TRIM(TRAILING '0' FROM {$clean})) - LOCATE('.', {$clean}))";
            $selects[] = "MAX(CASE WHEN {$clean} REGEXP ? THEN {$decimals} END) AS `nt_dec_{$i}`";
            $bindings  = array_merge($bindings, $cleanBindings, [$onePattern], $cleanBindings, $cleanBindings, $cleanBindings);
        }

        $query = $this->scopedQuery($search, $customFilters);
        $row   = (array) $query->selectRaw(implode(', ', $selects), $bindings)->first();

        $out = ['totals' => [], 'decimals' => []];
        foreach ($picked as $i => $p) {
            $value = Arr::get($row, "nt_total_{$i}");
            if ($p['fn'] === 'count') {
                $out['totals'][$p['key']] = (int) $value;
            } else {
                $out['totals'][$p['key']] = $value === null ? null : (float) $value;
            }
            $out['decimals'][$p['key']] = min(self::TOTAL_MAX_DECIMALS, (int) Arr::get($row, "nt_dec_{$i}", 0));
        }

        return $out;
    }

    // Older databases: read the matching cells in batches and total them here.
    private function aggregateInPhp($picked, $search, $customFilters)
    {
        $numbers  = array_fill(0, count($picked), []);
        $decimals = array_fill(0, count($picked), 0);
        $cols     = array_values(array_unique(array_column($picked, 'col')));
        $lastId   = 0;
        $batch    = 5000;

        do {
            $rows = $this->scopedQuery($search, $customFilters)
                ->select(array_merge([DynamicTableManager::COL_ID], $cols))
                ->where(DynamicTableManager::COL_ID, '>', $lastId)
                ->orderBy(DynamicTableManager::COL_ID, 'ASC')
                ->limit($batch)
                ->get();
            $rows = is_array($rows) ? $rows : $rows->toArray();

            foreach ($rows as $row) {
                $row    = (array) $row;
                $lastId = (int) $row[DynamicTableManager::COL_ID];
                foreach ($picked as $i => $p) {
                    $number = self::readTotalNumber(Arr::get($row, $p['col']), $p['comma']);
                    if ($number !== null) {
                        $numbers[$i][] = $number[0];
                        $decimals[$i]  = max($decimals[$i], $number[1]);
                    }
                }
            }
        } while (count($rows) === $batch);

        $out = ['totals' => [], 'decimals' => []];
        foreach ($picked as $i => $p) {
            $list = $numbers[$i];
            if ($p['fn'] === 'count') {
                $value = count($list);
            } elseif (!$list) {
                $value = null;
            } elseif ($p['fn'] === 'sum') {
                $value = (float) array_sum($list);
            } elseif ($p['fn'] === 'avg') {
                $value = array_sum($list) / count($list);
            } else {
                $value = (float) ($p['fn'] === 'min' ? min($list) : max($list));
            }
            $out['totals'][$p['key']]   = $value;
            $out['decimals'][$p['key']] = min(self::TOTAL_MAX_DECIMALS, $decimals[$i]);
        }

        return $out;
    }

    /**
     * A cell as [number, decimals] or null, the same way the browser reads it (_dtTotals.mjs toNumber).
     *
     * @param mixed $value
     * @param bool  $comma the column uses ',' as its decimal separator
     * @return array|null
     */
    public static function readTotalNumber($value, $comma = false)
    {
        if ($value === null || $value === '' || is_array($value) || is_object($value)) {
            return null;
        }
        $text = preg_replace('/<del>.*?<\/del>|<[^>]*>/', '', (string) $value);
        $text = preg_replace('/[^0-9.,-]+/', '', (string) $text);
        $text = $comma ? str_replace(',', '.', str_replace('.', '', $text)) : str_replace(',', '', $text);
        if (!preg_match('/^-?(\d+\.?\d*|\.\d+)$/', $text)) {
            return null;
        }
        $dot      = strpos($text, '.');
        $decimals = $dot === false ? 0 : strlen(rtrim(substr($text, $dot + 1), '0'));

        return [(float) $text, $decimals];
    }

    // The rows count() would count: search, custom filters, owner scope.
    private function scopedQuery($search, $customFilters)
    {
        $query = $this->newQuery();
        $this->applySearchConditions($query, $search);
        $this->applyCustomFilters($query, $customFilters);
        $this->applyOwnerScope($query);

        return $query;
    }

    public function getDistinctValues($columnKey, $search = null, $customFilters = [])
    {
        if (!$this->tableExists()) {
            return [];
        }

        $colName = $this->tableManager->sanitizeColumnName($columnKey);
        if (!in_array($colName, $this->tableManager->getExistingColumns(), true) || $this->isHiddenColumn($columnKey)) {
            return [];
        }

        $query = $this->newQuery();

        $this->applySearchConditions($query, $search);
        $this->applyCustomFilters($query, $customFilters);
        $this->applyOwnerScope($query);

        $cap     = apply_filters('ninja_tables_dt_max_filter_options', 2000);
        $results = $query->select($colName)->distinct()->limit($cap)->get();

        $values = [];
        foreach ($results as $row) {
            $val = is_object($row)
                ? (isset($row->{$colName}) ? $row->{$colName} : null)
                : Arr::get((array) $row, $colName);
            if ($val !== null && $val !== '') {
                $values[] = $val;
            }
        }

        return array_values(array_unique($values));
    }

    public function getNextPosition()
    {
        if (!$this->tableExists()) {
            return 0;
        }

        $maxPosition = $this->newQuery()->max(DynamicTableManager::COL_POSITION);

        return ($maxPosition !== null) ? $maxPosition + 1 : 0;
    }

    public function updatePosition($rowId, $newPosition)
    {
        if (!$this->tableExists()) {
            return false;
        }

        return $this->newQuery()->where(DynamicTableManager::COL_ID, $rowId)->update([DynamicTableManager::COL_POSITION => $newPosition]) !== false;
    }

    public function mapRowToUserKeys($row)
    {
        $values = [];

        $colId        = DynamicTableManager::COL_ID;
        $colPosition  = DynamicTableManager::COL_POSITION;
        $colOwnerId   = DynamicTableManager::COL_OWNER_ID;
        $colSettings  = DynamicTableManager::COL_SETTINGS;
        $colCreatedAt = DynamicTableManager::COL_CREATED_AT;
        $colUpdatedAt = DynamicTableManager::COL_UPDATED_AT;

        foreach ($this->columns as $column) {
            $key          = Arr::get($column, 'key', '');
            $sanitizedKey = $this->tableManager->sanitizeColumnName($key);

            if (isset($row->{$sanitizedKey})) {
                $raw = $row->{$sanitizedKey};

                if (is_string($raw) && strlen($raw) > 1) {
                    $firstChar = $raw[0];
                    if ($firstChar === '[' || $firstChar === '{') {
                        $decoded = json_decode($raw, true);
                        if (json_last_error() === JSON_ERROR_NONE) {
                            $raw = $decoded;
                        }
                    }
                }

                $values[$key] = $raw;
            } else {
                $values[$key] = '';
            }
        }

        $settings = [];
        if (!empty($row->{$colSettings})) {
            if (is_serialized($row->{$colSettings})) {
                $settings = unserialize($row->{$colSettings}, ['allowed_classes' => false]);
            } else {
                $settings = $row->{$colSettings};
            }
            if (!is_array($settings)) {
                $settings = [];
            }
        }

        return [
            'id'         => $row->{$colId},
            'position'   => $row->{$colPosition},
            'values'     => $values,
            'settings'   => $settings,
            'owner_id'   => $row->{$colOwnerId},
            'created_at' => $row->{$colCreatedAt},
            'updated_at' => $row->{$colUpdatedAt},
        ];
    }

    protected function getColumnKeys()
    {
        $keys = [];
        foreach ($this->columns as $column) {
            $keys[] = $this->tableManager->sanitizeColumnName(Arr::get($column, 'key', ''));
        }

        return $keys;
    }

    protected function applySearchConditions($query, $search)
    {
        if (!$search) {
            return;
        }

        $existingColumns = $this->tableManager->getExistingColumns();
        $searchColumns   = [];

        $allSearchable = [];
        $picked        = [];
        foreach ($this->columns as $column) {
            if (Arr::get($column, 'unfilterable') === 'yes' || $this->isHiddenColumn(Arr::get($column, 'key', ''))) {
                continue;
            }

            $sanitizedKey = $this->tableManager->sanitizeColumnName(Arr::get($column, 'key', ''));
            if (in_array($sanitizedKey, $existingColumns)) {
                $allSearchable[] = $sanitizedKey;
                if ($this->searchInKeys !== null && in_array((string) Arr::get($column, 'key', ''), $this->searchInKeys, true)) {
                    $picked[] = $sanitizedKey;
                }
            }
        }

        // "Search in" picker: only the picked columns; none valid picked -> all, as before.
        $searchColumns = $picked ? $picked : $allSearchable;

        if (empty($searchColumns)) {
            return;
        }

        global $wpdb;
        $escapedSearch = $wpdb->esc_like($search);
        $query->where(function ($q) use ($searchColumns, $escapedSearch) {
            foreach ($searchColumns as $col) {
                $q->orWhere($col, 'LIKE', '%' . $escapedSearch . '%');
            }
        });
    }

    /**
     * Each filter may target multiple columns (OR'd within the filter).
     * Different filters are AND'd together.
     */
    protected function applyCustomFilters($query, $filters)
    {
        if (empty($filters) || !is_array($filters)) {
            return;
        }

        // Limit the number of filters to prevent abuse
        $filters = array_slice($filters, 0, 20);

        $existingColumns = $this->tableManager->getExistingColumns();
        $allowedOperators = ['like', 'exact', 'starts_with', 'not_equal', 'gte', 'lte', 'gt', 'lt', 'range', 'multi_or'];

        foreach ($filters as $filter) {
            if (!is_array($filter)) {
                continue;
            }

            $targetColumns = [];
            $filterColumns = Arr::get($filter, 'columns', []);
            if (!empty($filterColumns) && is_array($filterColumns)) {
                foreach ($filterColumns as $col) {
                    $sanitized = $this->tableManager->sanitizeColumnName($col);
                    if (in_array($sanitized, $existingColumns)) {
                        $targetColumns[] = $sanitized;
                    }
                }
            } elseif (is_scalar(Arr::get($filter, 'column')) && (string) Arr::get($filter, 'column') !== '') {
                // A column may be keyed "0", so test for an empty key, not a falsy one.
                $sanitized = $this->tableManager->sanitizeColumnName((string) Arr::get($filter, 'column'));
                if (in_array($sanitized, $existingColumns)) {
                    $targetColumns[] = $sanitized;
                }
            }

            if (empty($targetColumns)) {
                continue;
            }

            $operator = Arr::get($filter, 'operator', 'like');
            if (!in_array($operator, $allowedOperators, true)) {
                continue;
            }

            $query->where(function ($q) use ($targetColumns, $operator, $filter, $query) {
                foreach ($targetColumns as $colName) {
                    $q->orWhere(function ($inner) use ($colName, $operator, $filter, $query) {
                        $this->applyOperatorCondition($inner, $colName, $operator, $filter, $query);
                    });
                }
            });
        }
    }

    protected function applyOperatorCondition($query, $colName, $operator, $filter, $parentQuery)
    {
        switch ($operator) {
            case 'like':
                global $wpdb;
                $val = Arr::get($filter, 'value', '');
                $query->where($colName, 'LIKE', '%' . $wpdb->esc_like($val) . '%');
                break;

            case 'exact':
                $val = Arr::get($filter, 'value', '');
                $query->where($colName, '=', $val);
                break;

            case 'starts_with':
                global $wpdb;
                $val = Arr::get($filter, 'value', '');
                $query->where($colName, 'LIKE', $wpdb->esc_like($val) . '%');
                break;

            case 'not_equal':
                $val = Arr::get($filter, 'value', '');
                $query->where($colName, '!=', $val);
                break;

            case 'gte':
                $column   = $this->getColumnBySanitizedName($colName);
                $val      = $this->normalizeNumericBound(Arr::get($filter, 'value', 0), $column);
                $castExpr = $parentQuery->raw($this->numericCastExpression($colName, $column));
                $query->where($castExpr, '>=', $val);
                break;

            case 'lte':
                $column   = $this->getColumnBySanitizedName($colName);
                $val      = $this->normalizeNumericBound(Arr::get($filter, 'value', 0), $column);
                $castExpr = $parentQuery->raw($this->numericCastExpression($colName, $column));
                $query->where($castExpr, '<=', $val);
                break;

            // Strict comparisons (used by the sf_match=gt|lt static shortcode filter).
            case 'gt':
                $column   = $this->getColumnBySanitizedName($colName);
                $val      = $this->normalizeNumericBound(Arr::get($filter, 'value', 0), $column);
                $castExpr = $parentQuery->raw($this->numericCastExpression($colName, $column));
                $query->where($castExpr, '>', $val);
                break;

            case 'lt':
                $column   = $this->getColumnBySanitizedName($colName);
                $val      = $this->normalizeNumericBound(Arr::get($filter, 'value', 0), $column);
                $castExpr = $parentQuery->raw($this->numericCastExpression($colName, $column));
                $query->where($castExpr, '<', $val);
                break;

            case 'range':
                $column   = $this->getColumnBySanitizedName($colName);
                $from     = $this->normalizeNumericBound(Arr::get($filter, 'value_from', 0), $column);
                $to       = $this->normalizeNumericBound(Arr::get($filter, 'value_to', 0), $column);
                $castExpr = $parentQuery->raw($this->numericCastExpression($colName, $column));
                $query->where($castExpr, '>=', $from);
                $query->where($castExpr, '<=', $to);
                break;

            case 'multi_or':
                $values      = Arr::get($filter, 'values', []);
                $values      = is_array($values) ? $values : [];
                $values      = array_map('sanitize_text_field', array_slice($values, 0, 100));
                $subOperator = Arr::get($filter, 'sub_operator', 'exact');

                if (empty($values)) {
                    break;
                }

                if ($subOperator === 'like') {
                    global $wpdb;
                    $query->where(function ($q) use ($colName, $values, $wpdb) {
                        foreach ($values as $v) {
                            $q->orWhere($colName, 'LIKE', '%' . $wpdb->esc_like($v) . '%');
                        }
                    });
                } else {
                    $query->whereIn($colName, $values);
                }
                break;

            default:
                break;
        }
    }

    /**
     * Resolve a column definition from its sanitized (DB) column name.
     *
     * @param string $colName
     * @return array|null
     */
    protected function getColumnBySanitizedName($colName)
    {
        foreach ($this->columns as $column) {
            $key = $this->tableManager->sanitizeColumnName(Arr::get($column, 'key', ''));
            if ($key === $colName) {
                return $column;
            }
        }

        return null;
    }

    /**
     * Normalize a numeric filter bound to a float.
     *
     * The client sends canonical dot-decimal bounds (see canonicalNumber in
     * _dtCustomFilters.js). As a defensive fallback for any caller that still
     * passes a European display value, a lone decimal comma is honoured when
     * the column is configured that way before parsing.
     *
     * @param mixed      $value
     * @param array|null $column
     * @return float
     */
protected function normalizeNumericBound($value, $column)
    {
        return NumericFilter::normalizeBound($value, $column);
    }

    /**
     * Build a CAST expression that normalizes the stored cell value before the
     * numeric comparison, honouring the column's decimalSeparator so a stored
     * "1.234,56" casts to 1234.56 rather than 1.234.
     *
     * $colName is already sanitized by sanitizeColumnName(); the REPLACE
     * arguments are static literals, so the expression is safe to embed.
     *
     * @param string     $colName
     * @param array|null $column
     * @return string
     */
protected function numericCastExpression($colName, $column)
    {
        return NumericFilter::castExpression($colName, $column);
    }

    /**
     * Batch insert multiple rows into the dynamic table.
     *
     * @param array $rows Array of associative arrays [key => value]
     * @param int   $startPosition Starting position index
     * @param int   $chunkSize Number of rows per INSERT query
     *
     * A multi-row INSERT fails as a whole when one row is bad (a value MySQL or the
     * table charset rejects), so a failed block is retried row by row: only the rows
     * that really fail are lost, and they are listed in getFailedRows().
     *
     * @return int Number of rows inserted
     */
    public function batchInsert($rows, $startPosition = 0, $chunkSize = 1000)
    {
        $this->failedRows = [];

        if (!$this->tableExists() || empty($rows)) {
            return 0;
        }

        global $wpdb;

        $tableName      = $this->tableManager->getTableName();
        $existingColumns = $this->tableManager->getExistingColumns();
        $systemColumns   = DynamicTableManager::getSystemColumns();
        $ownerId         = get_current_user_id();

        // Build column key mapping: user key => sanitized DB column name
        $columnMap = [];
        foreach ($this->columns as $column) {
            $key          = Arr::get($column, 'key', '');
            $sanitizedKey = $this->tableManager->sanitizeColumnName($key);

            if (in_array($sanitizedKey, $systemColumns)) {
                continue;
            }

            if (in_array($sanitizedKey, $existingColumns)) {
                $columnMap[$key] = $sanitizedKey;
            }
        }

        // Build all prepared row data, keyed by the row's position in $rows
        $preparedRows = [];
        $index        = -1;
        foreach ($rows as $rowValues) {
            $index++;
            $data = [
                DynamicTableManager::COL_POSITION => $startPosition + $index,
                DynamicTableManager::COL_OWNER_ID => $ownerId,
                DynamicTableManager::COL_SETTINGS => null,
            ];

            foreach ($columnMap as $userKey => $dbKey) {
                if (isset($rowValues[$userKey])) {
                    $data[$dbKey] = is_array($rowValues[$userKey])
                        ? json_encode($rowValues[$userKey])
                        : self::repairUtf8($rowValues[$userKey]);
                } else {
                    $data[$dbKey] = null;
                }
            }

            $preparedRows[$index] = $data;
        }

        if (empty($preparedRows)) {
            return 0;
        }

        $inserted = 0;

        // A refused row is recorded in getFailedRows(); printing wpdb's HTML error would
        // corrupt the JSON response of the import that called us (WP_DEBUG_DISPLAY sites).
        $suppressed = $wpdb->suppress_errors(true);

        foreach (array_chunk($preparedRows, $chunkSize, true) as $chunk) {
            $result = $this->insertBlock($tableName, $chunk);
            if ($result !== false) {
                $inserted += $result;
                continue;
            }

            // One bad row fails the whole block: retry row by row so only that row is lost
            foreach ($chunk as $index => $row) {
                $result = count($chunk) === 1 ? false : $this->insertBlock($tableName, [$index => $row]);
                if ($result === false) {
                    $this->failedRows[] = ['index' => $index, 'error' => (string) $wpdb->last_error];
                } else {
                    $inserted += $result;
                }
            }
        }

        $wpdb->suppress_errors($suppressed);

        return $inserted;
    }

    /**
     * Rows the last batchInsert() could not store.
     *
     * @return array [['index' => int, 'error' => string], ...]
     */
    public function getFailedRows()
    {
        return $this->failedRows;
    }

    /**
     * One multi-row INSERT for $rows (prepared column => value arrays).
     *
     * @return int|false Rows inserted, or false when MySQL rejected the statement
     */
    private function insertBlock($tableName, array $rows)
    {
        global $wpdb;

        $columns = array_keys(reset($rows));
        sort($columns);
        $columnList = '`' . implode('`, `', $columns) . '`';

        $placeholders = [];
        $values       = [];

        foreach ($rows as $row) {
            ksort($row);
            $rowPlaceholders = [];
            foreach ($row as $value) {
                if ($value === null) {
                    $rowPlaceholders[] = 'NULL';
                } else {
                    $values[]          = $value;
                    $rowPlaceholders[] = '%s';
                }
            }
            $placeholders[] = '(' . implode(', ', $rowPlaceholders) . ')';
        }

        $sql = "INSERT INTO `{$tableName}` ({$columnList}) VALUES\n" . implode(",\n", $placeholders);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        return $wpdb->query($wpdb->prepare($sql, $values));
    }

    /**
     * Excel's plain "CSV (Comma delimited)" writes Windows-1252, so a mostly-UTF-8 file can
     * carry a stray byte (0xA3 "£", 0xE9 "é"). MySQL rejects the whole INSERT for one such
     * byte, so convert only the bytes that are not valid UTF-8 and leave the rest as is.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function repairUtf8($value)
    {
        if (!is_string($value) || $value === '' || preg_match('//u', $value)) {
            return $value;
        }

        // Valid UTF-8 sequences pass through; any other single byte is read as Windows-1252
        return preg_replace_callback(
            '/[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}|(.)/s',
            function ($match) {
                return isset($match[1]) ? self::windows1252ToUtf8(ord($match[1])) : $match[0];
            },
            $value
        );
    }

    private static function windows1252ToUtf8($byte)
    {
        // 0x80-0x9F differ from Latin-1; the five bytes Windows-1252 leaves undefined become U+FFFD
        static $high = [
            0x80 => 0x20AC, 0x82 => 0x201A, 0x83 => 0x0192, 0x84 => 0x201E, 0x85 => 0x2026, 0x86 => 0x2020,
            0x87 => 0x2021, 0x88 => 0x02C6, 0x89 => 0x2030, 0x8A => 0x0160, 0x8B => 0x2039, 0x8C => 0x0152,
            0x8E => 0x017D, 0x91 => 0x2018, 0x92 => 0x2019, 0x93 => 0x201C, 0x94 => 0x201D, 0x95 => 0x2022,
            0x96 => 0x2013, 0x97 => 0x2014, 0x98 => 0x02DC, 0x99 => 0x2122, 0x9A => 0x0161, 0x9B => 0x203A,
            0x9C => 0x0153, 0x9E => 0x017E, 0x9F => 0x0178,
        ];

        $code = $byte >= 0xA0 ? $byte : ($high[$byte] ?? 0xFFFD);

        if ($code < 0x800) {
            return chr(0xC0 | ($code >> 6)) . chr(0x80 | ($code & 0x3F));
        }

        return chr(0xE0 | ($code >> 12)) . chr(0x80 | (($code >> 6) & 0x3F)) . chr(0x80 | ($code & 0x3F));
    }

    public function duplicate($rowId)
    {
        $row = $this->find($rowId);
        if (!$row) {
            return false;
        }

        $mapped = $this->mapRowToUserKeys($row);

        return $this->insert(
            $mapped['values'],
            $mapped['settings'],
            null,
            get_current_user_id()
        );
    }
}
