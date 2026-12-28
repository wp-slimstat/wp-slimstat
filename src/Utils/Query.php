<?php

namespace SlimStat\Utils;

use InvalidArgumentException;

class Query
{
    private $queries = [];

    /** Set by probeVar(): true when that probe could not run, as opposed to finding nothing. */
    private $lastProbeFailed = false;
    private $lastQueryFailed = false;

    private $operation;

    private $table;

    private $fields = '*';

    private $orderClause;

    private $groupByClause;

    private $havingClauses = [];

    private $limitClause;

    private $whereRelation = 'AND';

    private $setClauses = [];

    private $setValuesToPrepare = [];

    private $joinClauses = [];

    private $joinValuesToPrepare = [];

    private $whereClauses = [];

    private $rawWhereClause = [];

    private $valuesToPrepare = [];

    private $insertValues = [];

    private $insertHexColumns = [];

    private $ignore = false;

    public const LIVE_CACHE_TTL = 60;

    public const LIVE_CACHE_GROUP = 'slimstat_live';

    /** Minimum slim_stats primary-key span before lossless id-range pruning activates. */
    public const ID_PRUNE_MIN_TABLE_SPAN = 50000;

    /** Skip id-range pruning when the requested window spans more than 45% of the table. */
    public const ID_PRUNE_MAX_FRACTION = 0.45;

    /** @var array<string, array{min_id:int, max_id:int, min_dt:int, max_dt:int, scattered:bool}|false> */
    private static $statsTableMetaCache = [];

    /** @var array<string, array{min_id:int, max_id:int|null}|false> */
    private static $statsIdRangeCache = [];

    /** Un-pruned SQL used for cache keys when execution SQL adds a lossless id bound. */
    private $cacheSqlOverride = '';

    private $allowCaching = false;

    private $allowHistoricalCaching = false;

    private $cacheExpiration = 3600;

    private $cacheResultType = 'all';

    /** End timestamp of a live date range set via canUseCacheForDateRange() for object-cache key bucketing. */
    private $liveRangeEnd = 0;

    private static $bypassLiveCache = false;

    protected $db;

    private $_isLiveQuery = false;

    private static $processingTimestamp = null;

    /**
     * Constructor.
     *
     * Initializes the query with the global $wpdb instance.
     */
    public function __construct()
    {
        $this->db = \wp_slimstat::$wpdb ?? $GLOBALS['wpdb'];
    }

    /**
     * Initializes a new query instance for a select operation on a table.
     *
     * @param string|array $fields The fields to select. If an array is provided, the fields are
     *                             concatenated with a comma separator and the resulting string
     *                             is used as the SELECT clause.
     *
     * @return static A new Query instance configured for a select operation.
     */
    public static function select($fields = '*')
    {
        $instance            = new self();
        $instance->operation = 'select';
        $instance->fields    = is_array($fields) ? implode(', ', $fields) : $fields;
        return $instance;
    }

    /**
     * Initializes a new query instance for an update operation on the specified table.
     *
     * @param string $table The name of the table to update.
     *
     * @return static A new Query instance configured for an update operation.
     */
    public static function update($table)
    {
        $instance            = new self();
        $instance->operation = 'update';
        $instance->table     = $table;
        return $instance;
    }

    /**
     * Initializes a new query instance for a delete operation on the specified table.
     *
     * @param string $table The name of the table to delete from.
     *
     * @return static
     */
    public static function delete($table)
    {
        $instance            = new self();
        $instance->operation = 'delete';
        $instance->table     = $table;
        return $instance;
    }

    /**
     * Initializes a new query instance for an insert operation on the specified table.
     *
     * @param string $table The name of the table to insert data into.
     *
     * @return self A new Query instance configured for an insert operation.
     */
    public static function insert($table)
    {
        $instance            = new self();
        $instance->operation = 'insert';
        $instance->table     = $table;
        return $instance;
    }

    /**
     * Adds IGNORE to the query.
     *
     * @param bool $ignore
     * @return $this
     */
    public function ignore($ignore = true)
    {
        $this->ignore = $ignore;
        return $this;
    }

    /**
     * Combines multiple query instances into a single UNION query.
     *
     * @param array $queries An array of Query instances to be united.
     *
     * @return self A new Query instance representing the UNION of the provided queries.
     */
    public static function union($queries)
    {
        $instance            = new self();
        $instance->operation = 'union';
        $instance->queries   = $queries;
        return $instance;
    }

    /**
     * Run this query on a SPECIFIC connection instead of the analytics one.
     *
     * The constructor binds `\wp_slimstat::$wpdb` — the analytics handle, which under the
     * custom-DB add-on is a DIFFERENT database, possibly a different server. That is
     * correct for `slim_` tables and WRONG for core tables: a `COUNT(*)` on `wp_posts`
     * issued on the analytics connection hits a database that has no `wp_posts` (F6/C44).
     * `get_your_blog()` did exactly that for six of its seven metrics, so on every
     * external-DB install its post/page/comment counts read zero or errored silently.
     *
     * @param \wpdb $db The connection to run on.
     * @return $this
     */
    public function on(\wpdb $db)
    {
        $this->db = $db;
        return $this;
    }

    /**
     * Run this query on the WORDPRESS (core) connection — where the core tables live.
     *
     * A named shorthand for `->on($GLOBALS['wpdb'])`, because "this queries a core table,
     * not an analytics one" is the decision a reader needs to see, not the handle plumbing.
     * Expressed as delegation, not a parallel assignment, so `on()` is the one place that
     * binds a handle and is exercised on every `local()` call.
     *
     * @return $this
     */
    public function local()
    {
        return $this->on($GLOBALS['wpdb']);
    }

    /**
     * Specifies the table to be used in the query.
     *
     * @param string $table The name of the table to use.
     *
     * @return $this
     */
    public function from($table)
    {
        $this->table = $table;
        return $this;
    }

    /**
     * Sets insert values; named hex-encoded binary columns use bound UNHEX(%s).
     *
     * @return $this
     */
    public function values(array $values, array $hexColumns = [])
    {
        if ($values === []) {
            return $this;
        }

        $this->insertHexColumns = $hexColumns;

        // Check if it's an array of arrays for bulk insert
        if (isset($values[0]) && is_array($values[0])) {
            // Bulk insert
            $this->insertValues = $values;
        } else {
            // Single row insert
            $this->insertValues[] = $values;
        }

        return $this;
    }

    /**
     * Sets the values for the columns in the current query.
     *
     * This function prepares the column assignments for an SQL update operation.
     * It supports string, numeric, and null values, and automatically escapes
     * field names to prevent SQL injection.
     *
     * @param array $values An associative array of column-value pairs to set.
     *                      The array key is the column name, and the value is
     *                      the value to assign to the column.
     *
     * @return $this
     */
    public function set($values)
    {
        if (empty($values)) {
            return $this;
        }

        foreach ($values as $field => $value) {
            $column = '`' . str_replace('`', '``', $field) . '`';
            if (is_string($value)) {
                $this->setClauses[]           = sprintf('%s = %%s', $column);
                $this->setValuesToPrepare[]   = $value;
            } elseif (is_numeric($value)) {
                $this->setClauses[]           = sprintf('%s = %%s', $column);
                $this->setValuesToPrepare[]   = $value;
            } elseif (is_null($value)) {
                $this->setClauses[] = $column . ' = NULL';
            }
        }

        return $this;
    }

    /**
     * Sets a raw value for a column, allowing for SQL expressions.
     *
     * @param string $column
     * @param string $expression
     * @param array $params
     * @return $this
     */
    public function setRaw($column, $expression, $params = [])
    {
        $this->setClauses[] = sprintf('`%s` = %s', str_replace('`', '``', $column), $expression);
        if (!empty($params)) {
            $this->setValuesToPrepare = array_merge($this->setValuesToPrepare, $params);
        }

        return $this;
    }

    /**
     * Add a WHERE clause to the query.
     *
     * @param string $field    The field to filter on.
     * @param string $operator The operator to use. Supported operators: =, !=, >, >=, <, <=, LIKE, NOT LIKE, IN, NOT IN, BETWEEN.
     * @param mixed  $value    The value to filter on. Can be a string, int, array or null.
     *
     * @return $this
     *
     * @throws InvalidArgumentException If the operator is not supported.
     */
    public function where($field, $operator, $value)
    {
        if ('BETWEEN' === strtoupper($operator) && is_array($value) && 2 === count($value) && (null !== $value[0] && null !== $value[1])) {
            $condition = $this->generateCondition($field, $operator, $value);
            if (!empty($condition)) {
                $this->whereClauses[]  = $condition['condition'];
                $this->valuesToPrepare = array_merge($this->valuesToPrepare, $condition['values']);
            }

            return $this;
        }

        if (is_array($value)) {
            $value = array_values(array_filter($value, static function ($item) {
                return null !== $item && '' !== $item && false !== $item;
            }));
        }

        $nullComparison = null === $value && in_array($operator, ['IS', 'IS NOT'], true);
        if (!$nullComparison && !is_numeric($value) && empty($value)) {
            return $this;
        }

        $condition = $this->generateCondition($field, $operator, $value);
        if (!empty($condition)) {
            $this->whereClauses[]  = $condition['condition'];
            $this->valuesToPrepare = array_merge($this->valuesToPrepare, $condition['values']);
        }

        return $this;
    }

    /**
     * Add a raw WHERE clause to the query. If values are provided, they will be
     * escaped and inserted into the query.
     *
     * @param string $condition The raw WHERE condition.
     * @param array  $values    Values to be inserted into the condition.
     *
     * @return $this
     */
    public function whereRaw($condition, $values = [])
    {
        $this->rawWhereClause[] = empty($values) ? $condition : $this->prepareQuery($condition, $values);

        return $this;
    }

    /**
     * Add a raw HAVING clause to the query. If values are provided, they will be
     * escaped and inserted into the clause. Any leading "HAVING" keyword is stripped
     * to ensure correct placement in the final query.
     *
     * @param string $condition The raw HAVING condition.
     * @param array  $values    Values to be inserted into the condition.
     *
     * @return $this
     */
    public function havingRaw($condition, $values = [])
    {
        // Strip an optional leading HAVING keyword to avoid duplication
        $condition = preg_replace('/^\s*HAVING\s+/i', '', $condition);
        $this->havingClauses[] = empty($values) ? $condition : $this->prepareQuery($condition, $values);

        return $this;
    }

    /**
     * Sets the GROUP BY clause for the query.
     *
     * @param string|array $fields The fields to group by. Can be a comma-separated string or an array of fields.
     *
     * @return $this
     */
    public function groupBy($fields)
    {
        if (is_array($fields)) {
            $fields = implode(', ', $fields);
        }

        if (!empty($fields)) {
            $this->groupByClause = 'GROUP BY ' . $fields;
        }

        return $this;
    }

    /**
     * Sets the ORDER BY clause for the query.
     *
     * @param string|array $fields The fields to order by. Can be a comma-separated string or an array of fields.
     * @param string       $order  The order direction, either 'ASC' or 'DESC'. Defaults to 'DESC'.
     *
     * @return $this
     */
    public function orderBy($fields, $order = 'DESC')
    {
        if (empty($fields)) {
            return $this;
        }

        if (is_string($fields)) {
            if (preg_match('/\b(ASC|DESC)\b/i', $fields)) {
                $this->orderClause = 'ORDER BY ' . $fields;
                return $this;
            }

            $fields = explode(',', $fields);
            $fields = array_map('trim', $fields);
        }

        if (is_array($fields)) {
            $order = strtoupper($order);
            if (!in_array($order, ['ASC', 'DESC'])) {
                $order = 'DESC';
            }

            $orderParts = [];
            foreach ($fields as $field) {
                $orderParts[] = sprintf('%s %s', $field, $order);
            }

            $this->orderClause = 'ORDER BY ' . implode(', ', $orderParts);
        }

        return $this;
    }

    /**
     * Sets the LIMIT clause for the query, with an optional OFFSET.
     *
     * @param int $limit  The maximum number of results to return.
     * @param int $offset The number of rows to skip. Defaults to 0.
     *
     * @return $this
     */
    public function limit($limit, $offset = 0)
    {
        $limit  = intval($limit);
        $offset = intval($offset);
        if ($offset > 0) {
            $this->limitClause = sprintf('LIMIT %d OFFSET %d', $limit, $offset);
        } else {
            $this->limitClause = 'LIMIT ' . $limit;
        }
        return $this;
    }

    /**
     * Sets the LIMIT and OFFSET clauses for pagination.
     *
     * @param int $page    The page number. Defaults to 1.
     * @param int $perPage The number of results to show per page. Defaults to 10.
     *
     * @return $this
     */
    public function perPage($page = 1, $perPage = 10)
    {
        $page    = intval($page);
        $perPage = intval($perPage);
        if ($page > 0 && $perPage > 0) {
            $offset            = ($page - 1) * $perPage;
            $this->limitClause = sprintf('LIMIT %d OFFSET %d', $perPage, $offset);
        }

        return $this;
    }

    /**
     * Join another table.
     *
     * @param string       $table      The table to join.
     * @param string|array $on         The join condition. Can be an array with two fields to join on, or a string with a condition.
     * @param array|string $conditions Extra conditions to AND into the join, each a
     *                                 [field, operator, value] triple. For backward
     *                                 compatibility this may instead be a STRING: the
     *                                 right-hand field of a two-string `$on = $conditions`
     *                                 join. Both report queries in
     *                                 admin/view/wp-slimstat-db.php use the string form,
     *                                 so the branch at the bottom of this method is live —
     *                                 do not "simplify" it away as unreachable.
     * @param string       $joinType   The type of join. Can be INNER, LEFT, or RIGHT. Defaults to INNER.
     *
     * @return $this
     *
     * @throws InvalidArgumentException If the join condition is invalid.
     */
    public function join($table, $on, $conditions = [], $joinType = 'INNER')
    {
        $joinType = strtoupper($joinType);
        if (is_array($on) && 2 == count($on)) {
            $joinClause = sprintf('%s JOIN %s ON %s = %s', $joinType, $table, $on[0], $on[1]);
            if (!empty($conditions)) {
                foreach ($conditions as $condition) {
                    $field    = $condition[0];
                    $operator = $condition[1];
                    $value    = $condition[2];
                    $cond     = $this->generateCondition($field, $operator, $value);
                    if (!empty($cond)) {
                        $joinClause .= ' AND ' . $cond['condition'];
                        $this->joinValuesToPrepare = array_merge($this->joinValuesToPrepare, $cond['values']);
                    }
                }
            }

            $this->joinClauses[] = $joinClause;
            return $this;
        }

        // Backward compatibility: allow two string fields passed separately
        if (is_string($on) && is_string($conditions) && '' !== $on && '' !== $conditions) {
            $this->joinClauses[] = sprintf('%s JOIN %s ON %s = %s', $joinType, $table, $on, $conditions);
            return $this;
        }

        // Allow raw ON condition string
        if (is_string($on) && '' !== $on && (empty($conditions) || (is_array($conditions) && empty($conditions)))) {
            $this->joinClauses[] = sprintf('%s JOIN %s ON %s', $joinType, $table, $on);
            return $this;
        }

        throw new InvalidArgumentException('Invalid join clause');
    }

    /** Bypass reading the 60s persistent-object-cache live layer (e.g. manual widget refresh). */
    public static function bypassLiveCache(bool $bypass = true): void
    {
        self::$bypassLiveCache = $bypass;
    }

    public static function isLiveCacheBypassed(): bool
    {
        return self::$bypassLiveCache;
    }

    /**
     * Set the caching flag and expiration time.
     *
     * @param bool $flag       Whether to allow caching.
     * @param int  $expiration The cache expiration time in seconds.
     *
     * @return $this
     */
    public function allowCaching($flag = true, $expiration = 3600)
    {
        $this->allowCaching           = $flag;
        $this->allowHistoricalCaching = $flag;
        $this->cacheExpiration        = $expiration;
        $this->liveRangeEnd           = 0;
        return $this;
    }

    /**
     * Set the caching flag depending on whether the given date range overlaps with today.
     *
     * If the given date range is entirely in the past, caching is allowed. Otherwise, transient
     * caching is disabled (avoiding wp_options churn on shared hosts) while persistent object
     * caches (Redis/Memcached) can serve a short 60-second live cache keyed on the bucketed end.
     *
     * @param int|string $to The end date of the range (Y-m-d or Y-m-d H:i:s or timestamp)
     *
     * @return $this
     */
    public function canUseCacheForDateRange($to)
    {
        $today = $this->getTodayDate();
        $toTs  = is_numeric($to) ? intval($to) : strtotime($to);

        if ($toTs < $today) {
            $this->allowCaching(true, $this->cacheExpiration);
        } else {
            $this->allowCaching(false);
            $this->allowHistoricalCaching = true;
            $this->liveRangeEnd           = $toTs;
        }
    }

    /**
     * Set the processing timestamp context for caching decisions.
     * This should be set to the timestamp of the event being processed (e.g., $stat['dt'])
     * to ensure caching decisions are based on the event time, not the current server time.
     *
     * @param int|null $timestamp Unix timestamp of the event being processed, or null to use current time.
     * @return void
     */
    public static function setProcessingTimestamp($timestamp)
    {
        self::$processingTimestamp = $timestamp;
    }

    /**
     * Get the timestamp for the start of today.
     * If a processing timestamp has been set, calculates "today" based on that timestamp.
     * Otherwise, uses the site wall-clock timestamp stored in dt.
     *
     * @return int The timestamp for the start of today (midnight).
     */
    protected function getTodayDate()
    {
        $timestamp = self::$processingTimestamp ?? \wp_slimstat::now();
        // dt has the WP offset already applied; PHP's timezone must not add another.
        return intdiv((int) $timestamp, 86400) * 86400;
    }

    // Removed: getCacheKey() / getCachedResult() / setCachedResult().
    //
    // A second, unused caching mechanism keyed on `wp_slimstat_cache_<hash>`, with a
    // date-normalising step that would have collapsed a window's time-of-day into its date.
    // Nothing in free or Pro ever called it — every live cache path goes through the
    // *ForQuery() variants, which key on `wp_slimstat_query_<hash>`.
    //
    // It was not harmless. The upgrade routine's stale-cache sweep was written against THIS
    // prefix, so it matched zero rows on every upgrade while the real cache accumulated
    // untouched: measured at 0 matched against 2,146 present. Deleting the dead half is
    // what makes the surviving prefix unambiguous.

    /**
     * Analyzes the WHERE clauses to detect date ranges that overlap with today.
     *
     * This function iterates through the WHERE clauses to find any clause that specifies
     * a date range (using "BETWEEN %s AND %s") and determines if this range overlaps
     * with today. It extracts the timestamps for the start and end of the historical
     * period (up to the start of today) and the live period (starting today).
     *
     * @return array<int|bool|null> An array containing:
     *                              - boolean: whether a split range was found
     *                              - int|null: historical start timestamp
     *                              - int|null: historical end timestamp (inclusive)
     *                              - int|null: live start timestamp (inclusive)
     *                              - int|null: live end timestamp
     */
    protected function getSplitDateRanges2()
    {
        $dtField    = 'dt';
        $todayStart = $this->getTodayDate();
        foreach ($this->whereClauses as $idx => $clause) {
            if (preg_match('/' . $dtField . ' BETWEEN %s AND %s/', $clause)) {
                $from  = null;
                $to    = null;
                $dtIdx = 0;
                foreach ($this->whereClauses as $i => $c) {
                    if ($i == $idx) {
                        break;
                    }

                    if (preg_match('/%s/', $c)) {
                        $dtIdx += substr_count($c, '%s');
                    }
                }

                $from   = $this->valuesToPrepare[$dtIdx] ?? null;
                $to     = $this->valuesToPrepare[$dtIdx + 1] ?? null;
                $fromTs = is_numeric($from) ? intval($from) : strtotime($from);
                $toTs   = is_numeric($to) ? intval($to) : strtotime($to);
                if (null !== $fromTs && null !== $toTs && $fromTs < $todayStart && $toTs >= $todayStart) {
                    return [true, $fromTs, $todayStart - 1, $todayStart, $toTs];
                }
            }
        }

        return [false, null, null, null, null];
    }

    /**
     * Helper: Generate a SQL condition based on the given field, operator and value.
     *
     * Supported operators: =, !=, >, >=, <, <=, LIKE, NOT LIKE, IN, NOT IN, BETWEEN
     *
     * @param string $field    Field name
     * @param string $operator SQL operator
     * @param mixed  $value    Value to be used in the condition. Can be a string, int, array or null.
     *
     * @return array|false Array with keys 'condition' and 'values', or false if the condition could not be generated.
     *
     * @throws InvalidArgumentException If the operator is not supported.
     */
    protected function generateCondition($field, $operator, $value)
    {
        $condition = '';
        $values    = [];
        switch ($operator) {
            case '=':
            case '!=':
            case '>':
            case '>=':
            case '<':
            case '<=':
            case 'LIKE':
            case 'NOT LIKE':
                $condition = sprintf('%s %s %%s', $field, $operator);
                $values[]  = $value;
                break;
            case 'IS':
            case 'IS NOT':
                if (is_null($value)) {
                    $condition = sprintf('%s %s NULL', $field, $operator);
                }

                break;
            case 'IN':
            case 'NOT IN':
                if (is_string($value)) {
                    $value = explode(',', $value);
                }

                if (!empty($value) && is_array($value) && 1 == count($value)) {
                    $operator = ('IN' === $operator) ? '=' : '!=';
                    return $this->generateCondition($field, $operator, reset($value));
                }

                if (!empty($value) && is_array($value)) {
                    $placeholders = implode(', ', array_fill(0, count($value), '%s'));
                    $condition    = sprintf('%s %s (%s)', $field, $operator, $placeholders);
                    $values       = $value;
                }

                break;
            case 'BETWEEN':
                if (is_array($value) && 2 === count($value)) {
                    $condition = sprintf('%s BETWEEN %%s AND %%s', $field);
                    $values    = $value;
                }

                break;
            default:
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain exception diagnostics, not HTML output; presentation layers escape or JSON-encode caught messages.
                throw new InvalidArgumentException('Unsupported operator: ' . $operator);
                // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        if ('' === $condition || '0' === $condition) {
            return null;
        }

        return [
            'condition' => $condition,
            'values'    => $values,
        ];
    }

    /**
     * Builds and returns an SQL query string based on the current operation and clauses.
     *
     * This function constructs a SQL query by assembling various parts such as the
     * operation type (select, update, delete, insert, union), join clauses, where
     * clauses, group by, order by, and limit clauses. It supports conditional logic
     * to append appropriate SQL syntax based on the operation and provided clauses.
     *
     * @return string The constructed SQL query string.
     *
     * @throws InvalidArgumentException If the operation type is unknown.
     */
    protected function buildQuery(bool $prepare = false)
    {
        $query        = '';
        $allValues    = [];
        $insertValues = [];

        // Precompute whether outer prepareQuery() will run so raw SQL fragments (fields,
        // derived FROM subqueries, whereRaw, groupBy, having, orderBy) escape literal `%`
        // before a single whole-query prepare(). Prefer wpdb::placeholder_escape() so
        // pre-escaped `%%s`/`%%d` in callers never trip wpdb::prepare()'s regex.
        $hasBoundValues = $prepare && (
            !empty($this->setValuesToPrepare)
            || !empty($this->joinValuesToPrepare)
            || !empty($this->valuesToPrepare)
            || ('insert' === $this->operation && !empty($this->insertValues))
        );
        $escapeToken = ($hasBoundValues && method_exists($this->db, 'placeholder_escape'))
            ? (string) $this->db->placeholder_escape()
            : '%%';
        $escapeRaw = static function (string $fragment) use ($hasBoundValues, $escapeToken): string {
            return $hasBoundValues ? str_replace('%', $escapeToken, $fragment) : $fragment;
        };

        switch ($this->operation) {
            case 'select':
                $query = sprintf('SELECT %s FROM %s', $escapeRaw((string) $this->fields), $escapeRaw((string) $this->table));
                break;
            case 'update':
                $operation = $this->ignore ? 'UPDATE IGNORE' : 'UPDATE';
                $query     = sprintf('%s %s SET ', $operation, $this->table) . implode(', ', $this->setClauses);
                if ($prepare && !empty($this->setValuesToPrepare)) {
                    $allValues = array_merge($allValues, $this->setValuesToPrepare);
                }
                break;
            case 'delete':
                $query = 'DELETE FROM ' . $this->table;
                break;
            case 'insert':
                if (empty($this->insertValues)) {
                    return '';
                }

                $operation = $this->ignore ? 'INSERT IGNORE INTO' : 'INSERT INTO';
                $sampleRow = $this->insertValues[0];
                $keys      = array_keys($sampleRow);
                $query     = sprintf('%s %s (`%s`) VALUES ', $operation, $this->table, implode('`, `', $keys));

                $valueSets = [];
                foreach ($this->insertValues as $row) {
                    $placeholders = [];
                    foreach ($row as $column => $value) {
                        $placeholders[] = in_array($column, $this->insertHexColumns, true) ? 'UNHEX(%s)' : '%s';
                        if ($prepare) {
                            $insertValues[] = $value;
                        } else {
                            $this->valuesToPrepare[] = $value;
                        }
                    }
                    $valueSets[] = '(' . implode(', ', $placeholders) . ')';
                }

                $query .= implode(', ', $valueSets);
                if ($prepare && !empty($insertValues)) {
                    $allValues = array_merge($allValues, $insertValues);
                }
                break;
            case 'union':
                $query = implode(' UNION ', $this->queries);
                break;
            default:
                throw new InvalidArgumentException('Unknown operation');
        }

        if (!empty($this->joinClauses)) {
            $query .= ' ' . implode(' ', $this->joinClauses);
            if ($prepare && !empty($this->joinValuesToPrepare)) {
                $allValues = array_merge($allValues, $this->joinValuesToPrepare);
            }
        }

        if (!empty($this->whereClauses)) {
            $query .= ' WHERE ' . implode(sprintf(' %s ', $this->whereRelation), $this->whereClauses);
            if ($prepare && !empty($this->valuesToPrepare)) {
                $allValues = array_merge($allValues, $this->valuesToPrepare);
            }
        }

        if (!empty($this->rawWhereClause)) {
            $wrappedClauses = array_map(static fn($clause) => '(' . $escapeRaw((string) $clause) . ')', $this->rawWhereClause);
            if (!empty($this->whereClauses)) {
                $query .= ' AND ' . implode(' AND ', $wrappedClauses);
            } else {
                $query .= ' WHERE ' . implode(' AND ', $wrappedClauses);
            }
        }

        if (!empty($this->groupByClause)) {
            $query .= ' ' . $escapeRaw((string) $this->groupByClause);
        }

        if (!empty($this->havingClauses)) {
            $escapedHaving = array_map(static fn($clause) => $escapeRaw((string) $clause), $this->havingClauses);
            $query        .= ' HAVING ' . implode(' AND ', $escapedHaving);
        }

        if (!empty($this->orderClause)) {
            $query .= ' ' . $escapeRaw((string) $this->orderClause);
        }

        if (!empty($this->limitClause)) {
            $query .= ' ' . $this->limitClause;
        }

        if ($prepare && !empty($allValues)) {
            $query = $this->prepareQuery($query, $allValues);
        }

        return $query;
    }

    /**
     * Prepares a query for execution by replacing placeholders with actual values.
     * Supported placeholders are %i, %s, %f, and %d.
     * If the query contains more than one placeholder, the $args parameter should be an array with the same number of elements.
     * If the query contains only one placeholder, the $args parameter can be either an array or a single value.
     * If the query contains no placeholders, the $args parameter is ignored.
     *
     * @param string $query
     * @param array  $args
     *
     * @return string The prepared query
     */
    protected function prepareQuery($query, $args = [])
    {
        $unquoted = str_replace('%%', '', (string) $query);
        if (preg_match('/%[isfd]/', $unquoted)) {
            $placeholder_count = preg_match_all('/%[isfd]/', $unquoted, $matches);
            $args_count        = is_array($args) ? count($args) : (empty($args) ? 0 : 1);
            if (1 === $placeholder_count) {
                $query = is_array($args) ? $this->db->prepare($query, reset($args)) : $this->db->prepare($query, $args);
            } elseif (is_array($args) && $args_count === $placeholder_count) {
                $query = $this->db->prepare($query, $args);
            } else {
                return $query;
            }
        }

        return $query;
    }

    /**
     * Generates a cache key for a given query and its arguments.
     *
     * This method serializes the query and arguments into a data array,
     * creates an MD5 hash of the serialized data, and returns a truncated
     * hash as a unique cache key prefixed with 'wp_slimstat_query_'.
     *
     * @param string $query The SQL query.
     * @param array  $args  The query arguments.
     *
     * @return string The generated cache key.
     */
    protected function getCacheKeyForQuery($query, $args = [])
    {
        // The same SQL can return a scalar, object, column or row list.
        return 'wp_slimstat_query_' . substr(self::cacheHash($this->db, $query, $args), 0, 16) . '_' . $this->cacheResultType;
    }

    /** Cache SQL as wpdb executes it, scoped to its analytics connection. */
    public static function cacheHash($db, string $sql, array $args = []): string
    {
        if (method_exists($db, 'remove_placeholder_escape')) {
            $sql = $db->remove_placeholder_escape($sql);
            $args = array_map(static function ($value) use ($db) {
                return is_string($value) ? $db->remove_placeholder_escape($value) : $value;
            }, $args);
        }
        return md5(serialize([(string) ($db->dbhost ?? ''), (string) ($db->dbname ?? ''), $sql, $args, get_option('slimstat_data_ver', '0')]));
    }

    /**
     * Retrieves the cached result for the given query and args
     *
     * @param string $query The SQL query
     * @param array  $args  The query arguments
     *
     * @return mixed The query result, or false if there is no cached result
     */
    protected function getCachedResultForQuery($query, $args = [])
    {
        $cacheKey = $this->getCacheKeyForQuery($query, $args);
        $data     = get_transient($cacheKey);
        if (false === $data) {
            return false;
        }

        if (is_array($data) && isset($data['chunks']) && isset($data['size'])) {
            $chunks = [];
            for ($i = 0; $i < $data['chunks']; $i++) {
                $chunk = get_transient($cacheKey . '_' . $i);
                if (false === $chunk) {
                    return false;
                }

                $chunks[] = $chunk;
            }

            $data = implode('', $chunks);
        } elseif (is_array($data)) {
            // Data is already an array (from transient), return directly
            return $data;
        }

        if (function_exists('gzuncompress') && is_string($data)) {
            $first2 = substr($data, 0, 2);
            if ("\x1f\x8b" === $first2 || "\x78\x9c" === $first2 || "\x78\xda" === $first2) {
                $data = @gzuncompress($data);
            }
        }

        // Use JSON decode instead of unserialize for security
        $decoded = json_decode($data, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $decoded;
        }

        // Return false if JSON decode failed (corrupted or legacy data)
        return false;
    }

    /**
     * Sets the transient cache for the given query and args
     *
     * @param string $query      The SQL query
     * @param array  $args       The query arguments
     * @param mixed  $result     The query result
     * @param int    $expiration The cache expiration time, in seconds
     *
     * @return bool True if cache was successfully set, false otherwise
     */
    protected function setCachedResultForQuery($query, $args, $result, $expiration = 300)
    {
        if ('' !== $this->cacheSqlOverride) {
            $query = $this->cacheSqlOverride;
        }
        if ($this->extractDateRangesFromWhere()) {
            $now = self::$processingTimestamp ?? \wp_slimstat::now();
            $graceRemaining = $this->getTodayDate() + 1800 - $now;
            if ($graceRemaining > 0) {
                $expiration = min($expiration, $graceRemaining);
            }
        }
        $cacheKey = $this->getCacheKeyForQuery($query, $args);
        // Use JSON encode instead of serialize for security
        $data     = wp_json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (false === $data) {
            return false;
        }

        $max_chunk_size = 900 * 1024; // 900KB
        $old_meta       = get_transient($cacheKey);
        if (is_array($old_meta) && isset($old_meta['chunks'])) {
            for ($i = 0; $i < $old_meta['chunks']; $i++) {
                delete_transient($cacheKey . '_' . $i);
            }
        }

        if (strlen($data) > $max_chunk_size) {
            $chunks = str_split($data, $max_chunk_size);
            $meta   = [
                'chunks' => count($chunks),
                'size'   => strlen($data),
            ];
            if (strlen(wp_json_encode($meta)) > $max_chunk_size) {
                return false;
            }

            set_transient($cacheKey, $meta, $expiration);
            foreach ($chunks as $i => $chunk) {
                set_transient($cacheKey . '_' . $i, $chunk, $expiration);
            }
        } else {
            set_transient($cacheKey, $data, $expiration);
        }

        return true;
    }

    /**
     * Effective TTL for live-range caching in a persistent external object cache (Redis/Memcached).
     * Returns 0 on standard WordPress installs without an external object cache so zero wp_options
     * writes are added on shared hosts.
     */
    private function liveCacheTtl(): int
    {
        if (
            !$this->allowHistoricalCaching
            || $this->_isLiveQuery
            || $this->liveRangeEnd <= 0
            || NetworkMerge::isMerging()
            || !function_exists('wp_using_ext_object_cache')
            || !wp_using_ext_object_cache()
            || !function_exists('wp_cache_get')
            || !function_exists('wp_cache_set')
        ) {
            return 0;
        }

        $ttl = function_exists('apply_filters')
            ? (int) apply_filters('slimstat_live_cache_ttl', self::LIVE_CACHE_TTL)
            : self::LIVE_CACHE_TTL;

        return $ttl > 0 ? $ttl : 0;
    }

    /**
     * Quantize only the live window's end timestamp inside the object-cache key so consecutive
     * requests within the same TTL bucket hit the same key while cache-miss SQL stays exact.
     */
    private function liveCacheKey(string $sql, int $ttl): string
    {
        $bucket     = intdiv($this->liveRangeEnd, $ttl) * $ttl;
        $endStr     = (string) $this->liveRangeEnd;
        $normalized = preg_replace(
            '/\bdt\s+BETWEEN\s+([\'"]?\d+[\'"]?)\s+AND\s+([\'"]?)' . preg_quote($endStr, '/') . '\2/i',
            'dt BETWEEN $1 AND $2' . $bucket . '$2',
            $sql
        );
        if (!is_string($normalized)) {
            $normalized = $sql;
        }

        return 'live_' . substr(self::cacheHash($this->db, $normalized), 0, 20) . '_' . $this->cacheResultType;
    }

    /** @return mixed */
    private function getLiveCached(string $sql, bool &$found)
    {
        $found = false;
        if (self::$bypassLiveCache) {
            return null;
        }
        $ttl = $this->liveCacheTtl();
        if ($ttl <= 0) {
            return null;
        }
        // Envelope ['v' => $value] unambiguously distinguishes cached null/false/[]
        // from a miss without relying on the 4th &$found parameter across drop-ins.
        $raw = wp_cache_get($this->liveCacheKey($sql, $ttl), self::LIVE_CACHE_GROUP);
        if (is_array($raw) && array_key_exists('v', $raw)) {
            $found = true;
            self::recordSqlDebug($sql, '', true);
            return $raw['v'];
        }
        return null;
    }

    /** @param mixed $value */
    private function setLiveCached(string $sql, $value): void
    {
        $ttl = $this->liveCacheTtl();
        if ($ttl <= 0) {
            return;
        }
        wp_cache_set($this->liveCacheKey($sql, $ttl), ['v' => $value], self::LIVE_CACHE_GROUP, $ttl);
    }

    /** Clear per-request slim_stats id-range pruning memos (for tests and table resets). */
    public static function resetIdRangeCache(): void
    {
        self::$statsTableMetaCache = [];
        self::$statsIdRangeCache   = [];
        self::$statsIndexCache     = [];
    }

    /**
     * Only run O(1) metadata and index-only id-range probes against a connected wpdb
     * (or delegating EXPLAIN wrapper), never against bare unit-test mock doubles.
     *
     * @param mixed $db
     */
    private static function canProbeStatsTable($db): bool
    {
        if (!is_object($db) || !method_exists($db, 'get_row')) {
            return false;
        }
        if ($db instanceof \wpdb) {
            return (bool) $db->ready;
        }

        return isset($db->ready) && true === $db->ready;
    }

    /**
     * Read wpdb->last_error cleanly without PHPStan narrowing across sequential queries.
     *
     * @phpstan-impure
     */
    private static function dbHasError(object $db): bool
    {
        return '' !== (string) ($db->last_error ?? '');
    }

    /**
     * Resolve lossless primary-key bounds covering every row in `$table` with
     * `dt BETWEEN $start AND $end`, memoized per request.
     *
     * Returns null when the table is small (<50k rows), non-chronological (scattered),
     * NetworkMerge is active, or the window covers >45% of the table. For live ranges
     * (`$end >= $todayStart`), `max_id` is null so callers emit open-ended `id >= min_id`
     * and never miss concurrent inserts.
     *
     * @param mixed $db
     * @return array{min_id:int, max_id:int|null}|null
     */
    public static function resolveStatsIdRange($db, string $table, int $start, int $end, int $todayStart, string $idColumn = 'id'): ?array
    {
        if (
            $start <= 0
            || $end < $start
            || !self::canProbeStatsTable($db)
            || (class_exists(NetworkMerge::class) && NetworkMerge::isMerging())
            || !preg_match('/\A[a-zA-Z0-9_]+\z/', $table)
            || !preg_match('/\A[a-zA-Z0-9_]+\z/', $idColumn)
        ) {
            return null;
        }

        $extCache = function_exists('wp_using_ext_object_cache')
            && wp_using_ext_object_cache()
            && function_exists('wp_cache_get')
            && function_exists('wp_cache_set');

        $dataVer  = function_exists('get_option') ? (string) get_option('slimstat_data_ver', '0') : '0';
        $tableKey = (string) ($db->dbhost ?? '') . '|' . (string) ($db->dbname ?? '') . '|' . $table . ('id' === $idColumn ? '' : '|' . $idColumn) . '|v' . $dataVer;
        $extMetaKey = $extCache ? 'idmeta_' . substr(md5($tableKey), 0, 16) : '';
        if (!array_key_exists($tableKey, self::$statsTableMetaCache)) {
            if ('' !== $extMetaKey) {
                $cachedMeta = wp_cache_get($extMetaKey, self::LIVE_CACHE_GROUP);
                if (is_array($cachedMeta) && isset($cachedMeta['min_id'], $cachedMeta['max_id'], $cachedMeta['min_dt'], $cachedMeta['max_dt'])) {
                    self::$statsTableMetaCache[$tableKey] = $cachedMeta;
                }
            }
        }
        if (!array_key_exists($tableKey, self::$statsTableMetaCache)) {
            $idRow = $db->get_row(sprintf('SELECT MIN(%1$s) AS min_id, MAX(%1$s) AS max_id FROM `%2$s`', $idColumn, $table));
            if (self::dbHasError($db) || !is_object($idRow) || null === ($idRow->min_id ?? null) || null === ($idRow->max_id ?? null)) {
                self::$statsTableMetaCache[$tableKey] = false;
                return null;
            }
            $minId     = (int) $idRow->min_id;
            $maxId     = (int) $idRow->max_id;
            $tableSpan = $maxId - $minId + 1;
            if ($tableSpan < self::ID_PRUNE_MIN_TABLE_SPAN) {
                self::$statsTableMetaCache[$tableKey] = false;
                return null;
            }

            $dtRow = $db->get_row(sprintf('SELECT MIN(dt) AS min_dt, MAX(dt) AS max_dt FROM `%s`', $table));
            if (self::dbHasError($db) || !is_object($dtRow) || null === ($dtRow->min_dt ?? null) || null === ($dtRow->max_dt ?? null)) {
                self::$statsTableMetaCache[$tableKey] = false;
                return null;
            }
            $minDt = (int) $dtRow->min_dt;
            $maxDt = (int) $dtRow->max_dt;
            if ($maxDt <= $minDt) {
                self::$statsTableMetaCache[$tableKey] = false;
                return null;
            }

            self::$statsTableMetaCache[$tableKey] = [
                'min_id'    => $minId,
                'max_id'    => $maxId,
                'min_dt'    => $minDt,
                'max_dt'    => $maxDt,
                'scattered' => false,
            ];
            if ($extCache) {
                wp_cache_set($extMetaKey, self::$statsTableMetaCache[$tableKey], self::LIVE_CACHE_GROUP, 60);
            }
        }

        $meta = self::$statsTableMetaCache[$tableKey];
        if (false === $meta || $meta['scattered']) {
            return null;
        }

        $clampedStart = max($start, $meta['min_dt']);
        $clampedEnd   = min($end, $meta['max_dt']);
        if ($clampedEnd < $clampedStart) {
            return null;
        }

        $timeSpan     = max(1, $meta['max_dt'] - $meta['min_dt'] + 1);
        $timeFraction = ($clampedEnd - $clampedStart + 1) / $timeSpan;
        if ($timeFraction > self::ID_PRUNE_MAX_FRACTION) {
            return null;
        }

        $isLive   = ($end >= $todayStart);
        $rangeKey = $tableKey . '|' . $start . '|' . ($isLive ? 'live' : (string) $end);

        if (!array_key_exists($rangeKey, self::$statsIdRangeCache) && $extCache) {
            $cachedRange = wp_cache_get('idrng_' . substr(md5($rangeKey), 0, 16), self::LIVE_CACHE_GROUP);
            if (is_array($cachedRange) && array_key_exists('min_id', $cachedRange) && array_key_exists('max_id', $cachedRange)) {
                self::$statsIdRangeCache[$rangeKey] = $cachedRange;
            }
        }

        if (!array_key_exists($rangeKey, self::$statsIdRangeCache)) {
            $probeSql = $isLive
                ? sprintf('SELECT MIN(%1$s) AS min_id FROM `%2$s` WHERE dt >= %3$d', $idColumn, $table, $start)
                : sprintf('SELECT MIN(%1$s) AS min_id, MAX(%1$s) AS max_id FROM `%2$s` WHERE dt BETWEEN %3$d AND %4$d', $idColumn, $table, $start, $end);

            $row = $db->get_row($probeSql);
            if (self::dbHasError($db) || !is_object($row) || null === ($row->min_id ?? null)) {
                self::$statsIdRangeCache[$rangeKey] = false;
                return null;
            }

            $rangeMin = (int) $row->min_id;
            $rangeMax = $isLive ? null : (isset($row->max_id) ? (int) $row->max_id : null);
            if (!$isLive && (null === $rangeMax || $rangeMax < $rangeMin)) {
                self::$statsIdRangeCache[$rangeKey] = false;
                return null;
            }

            $tableSpan  = max(1, $meta['max_id'] - $meta['min_id'] + 1);
            $idSpan     = ($isLive ? max($meta['max_id'], $rangeMin) : (int) $rangeMax) - $rangeMin + 1;
            $idFraction = $idSpan / $tableSpan;

            if ($idFraction > self::ID_PRUNE_MAX_FRACTION) {
                if ($timeFraction <= 0.25 && $idFraction >= 0.80) {
                    self::$statsTableMetaCache[$tableKey]['scattered'] = true;
                    if ($extCache) {
                        wp_cache_set($extMetaKey, self::$statsTableMetaCache[$tableKey], self::LIVE_CACHE_GROUP, 60);
                    }
                }
                self::$statsIdRangeCache[$rangeKey] = false;
                return null;
            }

            self::$statsIdRangeCache[$rangeKey] = [
                'min_id' => $rangeMin,
                'max_id' => $rangeMax,
            ];
            if ($extCache) {
                wp_cache_set('idrng_' . substr(md5($rangeKey), 0, 16), self::$statsIdRangeCache[$rangeKey], self::LIVE_CACHE_GROUP, $isLive ? 60 : 300);
            }
        }

        $resolved = self::$statsIdRangeCache[$rangeKey];
        return false === $resolved ? null : $resolved;
    }

    /**
     * Replace the interior of single- and double-quoted SQL string literals with spaces
     * while preserving exact byte offsets and keeping backtick-quoted identifiers intact.
     * Returns null if a quote or identifier is unclosed so callers skip rewriting.
     */
    private static function maskSqlStringLiterals(string $sql): ?string
    {
        $len   = strlen($sql);
        $out   = $sql;
        $quote = '';

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];

            if ('' === $quote) {
                if ('`' === $ch) {
                    // Skip backtick-quoted identifiers verbatim (handling doubled ``).
                    for ($i++; $i < $len; $i++) {
                        if ('`' === $sql[$i]) {
                            if ($i + 1 < $len && '`' === $sql[$i + 1]) {
                                $i++;
                                continue;
                            }
                            break;
                        }
                    }
                    if ($i >= $len) {
                        return null;
                    }
                } elseif ("'" === $ch || '"' === $ch) {
                    $quote = $ch;
                }
                continue;
            }

            if ('\\' === $ch && $i + 1 < $len) {
                $out[$i]     = ' ';
                $out[$i + 1] = ' ';
                $i++;
                continue;
            }

            if ($ch === $quote) {
                if ($i + 1 < $len && $sql[$i + 1] === $quote) {
                    $out[$i]     = ' ';
                    $out[$i + 1] = ' ';
                    $i++;
                    continue;
                }
                $quote = '';
                continue;
            }

            $out[$i] = ' ';
        }

        return '' === $quote ? $out : null;
    }

    /**
     * Memoized per-connection index map for covering-index checks in pruneStatsIdRange().
     *
     * @var array<string,array<string,bool>|null>
     */
    private static $statsIndexCache = [];

    /**
     * True when a flat single-table slim_stats query is 100% covered by an existing
     * (dt, ...) secondary index so injecting `id >= ...` would degrade a tiny `Using index`
     * B-tree scan into a clustered PRIMARY table scan.
     *
     * @param string[] $tables
     */
    private function isCoveredByStatsSecondaryIndex(string $maskedSql, array $tables, string $prefix): bool
    {
        if (
            1 !== count($tables)
            || !($this->db instanceof \wpdb)
            || empty($this->db->ready)
            || preg_match('/\b(?:OR|JOIN|HAVING)\b|\|\||\(\s*SELECT\b/i', $maskedSql)
            || preg_match('/\bORDER\s+BY\s+[^;]*\bid\b/i', $maskedSql)
        ) {
            return false;
        }

        // Bare `*` (outside COUNT(*)) selects every column and can never be index-covered.
        $withoutCountStar = (string) preg_replace('/\bCOUNT\s*\(\s*\*\s*\)/i', '', $maskedSql);
        if (false !== strpos($withoutCountStar, '*')) {
            return false;
        }

        if (!preg_match_all('/\b[a-z_][a-z0-9_]*\b/i', $maskedSql, $tokenMatches)) {
            return false;
        }

        static $knownColumns = null;
        if (null === $knownColumns) {
            $knownColumns = array_fill_keys(array_keys(\SlimStat\Schema\Schema::columns('slim_stats')), true);
        }

        $referenced = [];
        foreach ($tokenMatches[0] as $token) {
            $lower = strtolower($token);
            if (isset($knownColumns[$lower])) {
                $referenced[$lower] = true;
            }
        }
        if ([] === $referenced || !isset($referenced['dt'])) {
            return false;
        }

        // InnoDB implicitly includes PRIMARY KEY (id) in every secondary index leaf.
        // Filter candidate covering indexes in memory FIRST so non-covered queries
        // (resource, ip, referer, etc.) incur zero SHOW INDEX metadata probes.
        $coveringSets = [
            'idx_dt_country'                           => ['dt' => true, 'country' => true, 'id' => true],
            'idx_dt_platform'                          => ['dt' => true, 'platform' => true, 'id' => true],
            'idx_dt_screen_width_screen_height'        => ['dt' => true, 'screen_width' => true, 'screen_height' => true, 'id' => true],
            'idx_dt_browser_type'                      => ['dt' => true, 'browser_type' => true, 'browser' => true, 'browser_version' => true, 'id' => true],
            'idx_dt_browser_browser_version'           => ['dt' => true, 'browser' => true, 'browser_version' => true, 'id' => true],
            strtolower($prefix . 'stats_dt_visit_idx') => ['dt' => true, 'visit_id' => true, 'id' => true],
        ];

        $candidates = [];
        foreach ($coveringSets as $indexName => $cols) {
            if ([] === array_diff_key($referenced, $cols)) {
                $candidates[] = $indexName;
            }
        }
        if ([] === $candidates) {
            return false;
        }

        $cacheKey = self::statsIndexCacheKey($this->db, $prefix);
        if (!array_key_exists($cacheKey, self::$statsIndexCache)) {
            self::$statsIndexCache[$cacheKey] = \SlimStat\Schema\Schema::existingIndexNames($this->db, 'slim_stats', $prefix);
        }
        $existing = self::$statsIndexCache[$cacheKey];
        if (!is_array($existing) || [] === $existing) {
            return false;
        }

        foreach ($candidates as $indexName) {
            if (isset($existing[$indexName])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Connection-scoped key for $statsIndexCache (reads wpdb::__get() on protected host/name).
     *
     * @param mixed $db
     */
    private static function statsIndexCacheKey($db, string $prefix): string
    {
        $host = is_object($db) ? (string) ($db->dbhost ?? '') : '';
        $name = is_object($db) ? (string) ($db->dbname ?? '') : '';
        return (is_object($db) ? spl_object_id($db) : 0) . '|' . $host . '|' . $name . '|' . $prefix;
    }

    /**
     * Rewrite a single-table slim_stats `WHERE ... dt BETWEEN ...` predicate into its
     * logically equivalent `(dt BETWEEN ... AND id ...)` form so InnoDB uses a bounded
     * PRIMARY KEY range scan instead of a full-table scan or random secondary-index reads.
     */
    protected function pruneStatsIdRange(string $sql): string
    {
        if (
            'select' !== $this->operation
            || (class_exists(NetworkMerge::class) && NetworkMerge::isMerging())
        ) {
            return $sql;
        }

        $prefix = (string) ($GLOBALS['wpdb']->prefix ?? '');
        if ('' === $prefix) {
            return $sql;
        }
        $statsTable = $prefix . 'slim_stats';
        if (false === stripos($sql, $statsTable)) {
            return $sql;
        }

        // Mask quoted string literals with equal-length spaces so filter values containing
        // SQL keywords or `dt BETWEEN ...` can never be matched or rewritten.
        $maskedSql = self::maskSqlStringLiterals($sql);
        if (
            null === $maskedSql
            || false === stripos($maskedSql, $statsTable)
            || preg_match('/\bUNION\b/i', $maskedSql)
        ) {
            return $sql;
        }

        // Only prune queries whose physical FROM/JOIN tables are exclusively slim_stats.
        // Strip SQL string/date functions that use the FROM keyword (e.g. TRIM(TRAILING "/" FROM resource)).
        $sqlForTableScan = (string) preg_replace('/\b(?:TRIM|SUBSTRING|EXTRACT)\s*\([^()]*\bFROM\b[^()]*\)/i', '', $maskedSql);
        if (!preg_match_all('/\b(?:FROM|JOIN)\s+(?!\()`?([a-zA-Z0-9_]+)`?/i', $sqlForTableScan, $tableMatches)) {
            return $sql;
        }
        foreach ($tableMatches[1] as $referencedTable) {
            if (0 !== strcasecmp($referencedTable, $statsTable)) {
                return $sql;
            }
        }

        // Locate `FROM slim_stats [AS alias] WHERE ` scope so `id` (or `alias.id`) is unambiguous
        // and `SELECT ... CASE WHEN dt BETWEEN ...` expressions are never touched.
        $quoted = preg_quote($statsTable, '/');
        if (!preg_match('/\bFROM\s+`?' . $quoted . '`?(?:\s+(?:AS\s+)?(?!(?:WHERE|GROUP|ORDER|HAVING|LIMIT|UNION|INNER|LEFT|RIGHT|CROSS|JOIN)\b)([a-zA-Z_][a-zA-Z0-9_]*))?\s+WHERE\s+/i', $maskedSql, $fromWhere, PREG_OFFSET_CAPTURE)) {
            return $sql;
        }

        $tableAlias = isset($fromWhere[1][0]) && '' !== $fromWhere[1][0] ? (string) $fromWhere[1][0] : '';
        $colPrefix  = '' !== $tableAlias ? $tableAlias . '.' : '';
        $dtLeadRe   = '' !== $tableAlias
            ? '(?:(?:' . preg_quote($tableAlias, '/') . '\.)|(?<!\.))\b'
            : '(?<!\.)\b';
        $idLeadRe   = '' !== $tableAlias
            ? '(?:(?:' . preg_quote($tableAlias, '/') . '\.)|(?<!\.))\b'
            : '\b';

        $whereStart = (int) $fromWhere[0][1] + strlen($fromWhere[0][0]);
        $maskedTail = substr($maskedSql, $whereStart);
        $segmentLen = strlen($maskedTail);
        // Stop at the first unbalanced closing paren (end of an enclosing derived subquery)
        // so balanced parens inside WHERE — e.g. WHERE (a = 1) AND (dt BETWEEN ...) — stay intact.
        $pDepth = 0;
        for ($p = 0; $p < $segmentLen; $p++) {
            if ('(' === $maskedTail[$p]) {
                $pDepth++;
            } elseif (')' === $maskedTail[$p]) {
                if (0 === $pDepth) {
                    $segmentLen = $p;
                    break;
                }
                $pDepth--;
            }
        }
        $maskedTailScope = substr($maskedTail, 0, $segmentLen);
        if (preg_match('/\b(?:GROUP\s+BY|ORDER\s+BY|HAVING|LIMIT|INNER\s+JOIN|LEFT\s+JOIN|RIGHT\s+JOIN|CROSS\s+JOIN|JOIN)\b/i', $maskedTailScope, $endMatch, PREG_OFFSET_CAPTURE)) {
            $segmentLen = (int) $endMatch[0][1];
        }
        $maskedWhereSegment = substr($maskedTail, 0, $segmentLen);

        // Mask nested parenthesized subqueries `(SELECT ...)` inside the WHERE segment with
        // spaces of equal length (preserving byte offsets) so outer table aliases are never
        // injected into inner subqueries while parenthesized boolean groups `(dt BETWEEN ...)`
        // remain visible.
        $parenStack = [];
        $segBytes   = strlen($maskedWhereSegment);
        for ($i = 0; $i < $segBytes; $i++) {
            if ('(' === $maskedWhereSegment[$i]) {
                $parenStack[] = $i;
            } elseif (')' === $maskedWhereSegment[$i] && [] !== $parenStack) {
                $openIdx = array_pop($parenStack);
                $inner   = substr($maskedWhereSegment, $openIdx, $i - $openIdx + 1);
                if (preg_match('/\bSELECT\b/i', $inner)) {
                    $maskedWhereSegment = substr($maskedWhereSegment, 0, $openIdx)
                        . str_repeat(' ', $i - $openIdx + 1)
                        . substr($maskedWhereSegment, $i + 1);
                }
            }
        }

        // Skip if an explicit id predicate is already present in this WHERE clause.
        if (preg_match('/' . $idLeadRe . 'id\s*(?:BETWEEN|>=|<=|>|<|=|IN\b)/i', $maskedWhereSegment)) {
            return $sql;
        }

        // Match `dt BETWEEN A AND B` OR `dt >= A AND dt <=|< B` against the literal-masked
        // WHERE clause BEFORE checking secondary indexes so hot-path tracking queries incur
        // zero metadata probes.
        $matchedPredicate = null;
        $matchOffset      = 0;
        $start            = 0;
        $end              = 0;
        if (preg_match_all('/' . $dtLeadRe . 'dt\s+BETWEEN\s+(?:\'\s+\'|"\s+"|\d+)\s+AND\s+(?:\'\s+\'|"\s+"|\d+)/i', $maskedWhereSegment, $dtMatches, PREG_OFFSET_CAPTURE)) {
            foreach ($dtMatches[0] as $candidate) {
                $candidateOffset = $whereStart + (int) $candidate[1];
                $candidateSql    = substr($sql, $candidateOffset, strlen($candidate[0]));
                if (preg_match('/\A(?:' . preg_quote($colPrefix, '/') . ')?dt\s+BETWEEN\s+([\'"]?)(\d+)\1\s+AND\s+([\'"]?)(\d+)\3\z/i', $candidateSql, $parsed)) {
                    $matchedPredicate = $candidateSql;
                    $matchOffset      = $candidateOffset;
                    $start            = (int) $parsed[2];
                    $end              = (int) $parsed[4];
                    break;
                }
            }
        }
        if (null === $matchedPredicate && preg_match_all('/' . $dtLeadRe . 'dt\s*>=\s*(?:\'\s+\'|"\s+"|\d+)\s+AND\s+' . $dtLeadRe . 'dt\s*<=?\s*(?:\'\s+\'|"\s+"|\d+)/i', $maskedWhereSegment, $gteMatches, PREG_OFFSET_CAPTURE)) {
            foreach ($gteMatches[0] as $candidate) {
                $candidateOffset = $whereStart + (int) $candidate[1];
                $candidateSql    = substr($sql, $candidateOffset, strlen($candidate[0]));
                if (preg_match('/\A(?:' . preg_quote($colPrefix, '/') . ')?dt\s*>=\s*([\'"]?)(\d+)\1\s+AND\s+(?:' . preg_quote($colPrefix, '/') . ')?dt\s*(<=?)\s*([\'"]?)(\d+)\4\z/i', $candidateSql, $parsed)) {
                    $matchedPredicate = $candidateSql;
                    $matchOffset      = $candidateOffset;
                    $start            = (int) $parsed[2];
                    $end              = '<' === $parsed[3] ? max(0, (int) $parsed[5] - 1) : (int) $parsed[5];
                    break;
                }
            }
        }
        if (null === $matchedPredicate) {
            return $sql;
        }

        // Evaluate covering secondary index against the enclosing SELECT ... FROM slim_stats
        // derived subquery (if any) so subqueries like get_top_aggr/count_records_having stay
        // covered by wp_stats_dt_visit_idx, while ignoring balanced scalar subqueries in SELECT.
        $scopeSql    = $maskedSql;
        $scopeTables = $tableMatches[1];
        $fromPos     = (int) $fromWhere[0][1];
        $enclosingOpen = null;
        $backDepth     = 0;
        for ($p = $fromPos - 1; $p >= 0; $p--) {
            if (')' === $maskedSql[$p]) {
                $backDepth++;
            } elseif ('(' === $maskedSql[$p]) {
                if (0 === $backDepth) {
                    $enclosingOpen = $p;
                    break;
                }
                $backDepth--;
            }
        }
        if (null !== $enclosingOpen && preg_match('/\A\s*SELECT\b/i', substr($maskedSql, $enclosingOpen + 1, $fromPos - $enclosingOpen - 1))) {
            $depth  = 0;
            $endPos = strlen($maskedSql);
            for ($p = $enclosingOpen; $p < $endPos; $p++) {
                if ('(' === $maskedSql[$p]) {
                    $depth++;
                } elseif (')' === $maskedSql[$p]) {
                    $depth--;
                    if (0 === $depth) {
                        if ($p > $fromPos) {
                            $scopeSql    = substr($maskedSql, $enclosingOpen + 1, $p - $enclosingOpen - 1);
                            $scopeTables = [$statsTable];
                        }
                        break;
                    }
                }
            }
        }

        if ($this->isCoveredByStatsSecondaryIndex($scopeSql, $scopeTables, $prefix)) {
            return $sql;
        }

        $range = self::resolveStatsIdRange($this->db, $statsTable, $start, $end, $this->getTodayDate());
        if (null === $range) {
            return $sql;
        }

        $idBound     = null === $range['max_id']
            ? sprintf('%sid >= %d', $colPrefix, $range['min_id'])
            : sprintf('%sid BETWEEN %d AND %d', $colPrefix, $range['min_id'], $range['max_id']);
        $replacement = sprintf('(%s AND %s)', $matchedPredicate, $idBound);

        return substr($sql, 0, $matchOffset) . $replacement . substr($sql, $matchOffset + strlen($matchedPredicate));
    }

    /**
     * Extracts a date range from the WHERE clause where the range overlaps with today.
     * Returns an array with the following elements:
     * - boolean: whether a split range was found
     * - int: historical start timestamp
     * - int: historical end timestamp (inclusive)
     * - int: live start timestamp (inclusive)
     * - int: live end timestamp
     * - int: index of the date field in the WHERE clause
     * - int: index of the WHERE clause with the date range
     *
     * @return array<int, int, int, int, int, int, int>
     */
    protected function getSplitDateRanges()
    {
        $dtField    = 'dt';
        $todayStart = $this->getTodayDate();
        foreach ($this->whereClauses as $idx => $clause) {
            if (preg_match('/' . $dtField . ' BETWEEN %s AND %s/', $clause)) {
                $dtIdx = 0;
                foreach ($this->whereClauses as $i => $c) {
                    if ($i == $idx) {
                        break;
                    }

                    if (preg_match('/%s/', $c)) {
                        $dtIdx += substr_count($c, '%s');
                    }
                }

                $from   = $this->valuesToPrepare[$dtIdx] ?? null;
                $to     = $this->valuesToPrepare[$dtIdx + 1] ?? null;
                $fromTs = is_numeric($from) ? intval($from) : strtotime($from);
                $toTs   = is_numeric($to) ? intval($to) : strtotime($to);
                if (null !== $fromTs && null !== $toTs && $fromTs < $todayStart && $toTs >= $todayStart) {
                    return [true, $fromTs, $todayStart - 1, $todayStart, $toTs, $dtIdx, $idx];
                }
            }
        }

        return [false, null, null, null, null, null, null];
    }

    /**
     * Merges two arrays of result rows from the historical and live parts of a query.
     * If $groupKey is set, the function will group the results by this key and sum the
     * values in $sumFields for each group. Otherwise, the function will return the
     * array merge of the two arrays.
     *
     * @param array  $historical The result rows from the historical part of the query
     * @param array  $live       The result rows from the live part of the query
     * @param string $groupKey   The key to group the results by
     * @param array  $sumFields  The fields to sum for each group
     *
     * @return array The merged and grouped result rows
     */
    protected function mergeGroupResults($historical, $live, $groupKey = null, $sumFields = ['counthits'])
    {
        $historical = is_array($historical) ? $historical : [];
        $live       = is_array($live) ? $live : [];

        // Rows are identified by EVERY non-aggregate column they carry, not by one guessed
        // column. The old merge keyed on "the first column that isn't counthits", so a
        // report grouping on (browser, browser_version) was re-keyed on browser alone and
        // every version collapsed onto whichever one the live half listed first. (D5)
        //
        // The key is read from the ROW rather than parsed out of the GROUP BY clause, and
        // that is the safety property. In a grouped result set every non-aggregate column
        // is functionally dependent on the group key, so keying on all of them is always at
        // least as fine-grained as the real grouping and can never fuse two groups that
        // belong apart. Parsing the GROUP BY instead would have to survive qualified names,
        // backticks, aliases and expressions containing commas — and each of those fails on
        // the wrong side: a partly-wrong key silently fabricates rows, where an
        // over-specific key merely leaves one unmerged, which is visible.
        $rules   = $this->aggregateRules($sumFields);
        $keyCols = null !== $groupKey ? (array) $groupKey : null;

        $keyOf = static function (array $row) use ($rules, $keyCols) {
            $parts = [];
            foreach ($row as $col => $value) {
                $isKey = null !== $keyCols ? in_array($col, $keyCols, true) : !isset($rules[$col]);
                if (!$isKey) {
                    continue;
                }
                // NULL and '' are different groups in SQL and must not collapse into one.
                // The previous merge went further and dropped NULL-keyed groups entirely,
                // because isset() is false for null — one country group, 175 rows, on the
                // reference dataset.
                $parts[] = null === $value ? "\0NULL" : (string) $value;
            }

            return [] === $parts ? null : implode("\0", $parts);
        };

        $result = [];
        foreach ([$historical, $live] as $partition) {
            foreach ($partition as $row) {
                if (!is_array($row)) {
                    continue;
                }

                $key = $keyOf($row);
                if (null === $key) {
                    // Every column is an aggregate, so nothing identifies this row. Keep it
                    // rather than throw it away.
                    $result[] = $row;
                    continue;
                }

                if (!isset($result[$key])) {
                    $result[$key] = $row;
                    continue;
                }

                foreach ($row as $col => $value) {
                    $result[$key][$col] = self::combineValue(
                        isset($rules[$col]) ? $rules[$col] : null,
                        array_key_exists($col, $result[$key]) ? $result[$key][$col] : null,
                        $value
                    );
                }
            }
        }

        return array_values($result);
    }

    /**
     * Which columns identify a row, and how to combine the rest, for a split query.
     *
     * Derived from the SELECT list and GROUP BY, both of which are still intact and
     * unparsed at merge time. An aggregate can only be merged from partition results when
     * its per-partition output is a sufficient statistic: COUNT and SUM add, MAX and MIN
     * take the extremum, GROUP_CONCAT unions. AVG needs the per-partition counts to weight
     * it and COUNT(DISTINCT) is not recoverable at all — neither reaches this path today,
     * and both keep the historical behaviour of taking the first value seen rather than
     * inventing a number.
     *
     * @param string[] $sumFields Columns the caller declares additive whatever the SQL says.
     * @return array<string, array{0: string, 1: string|null}> alias => [operation, argument]
     */
    private function aggregateRules(array $sumFields)
    {
        $rules = [];

        foreach ($this->splitTopLevelCommas((string) $this->fields) as $expr) {
            $alias = $expr;
            if (preg_match('/^(.*?)\s+AS\s+([`\'"]?)([A-Za-z0-9_]+)\2\s*$/is', $expr, $m)) {
                $alias = $m[3];
                $expr  = trim($m[1]);
            }
            $alias = trim($alias, " `'\"");

            // COUNT(DISTINCT x) wears COUNT's clothes but is not additive: a value present
            // in both halves would be counted once per half.
            if (preg_match('/^\s*COUNT\s*\(\s*DISTINCT/i', $expr)) {
                $rules[$alias] = ['FIRST', null];
                continue;
            }

            if (preg_match('/^\s*(COUNT|SUM|MAX|MIN|AVG|GROUP_CONCAT)\s*\(/i', $expr, $fn)) {
                $op  = strtoupper($fn[1]);
                $sep = null;
                if ('GROUP_CONCAT' === $op) {
                    $sep = preg_match('/SEPARATOR\s+([\'"])(.*?)\1/is', $expr, $m) ? $m[2] : ',';
                }
                $rules[$alias] = [$op, $sep];
            }
        }

        foreach ($sumFields as $field) {
            $rules[$field] = ['SUM', null];
        }

        return $rules;
    }

    /**
     * Combine one column's value across the two halves of a split range.
     *
     * @param array{0: string, 1: string|null}|null $rule
     * @param mixed                                 $a
     * @param mixed                                 $b
     * @return mixed
     */
    private static function combineValue($rule, $a, $b)
    {
        if (null === $rule) {
            // Part of the group key: both halves carry the same value by construction.
            return $a;
        }

        list($op, $arg) = $rule;

        switch ($op) {
            case 'COUNT':
            case 'SUM':
                return $a + $b;
            case 'MAX':
                return (null === $a || (null !== $b && $b > $a)) ? $b : $a;
            case 'MIN':
                return (null === $a || (null !== $b && $b < $a)) ? $b : $a;
            case 'GROUP_CONCAT':
                $parts = array_merge(
                    '' === (string) $a ? [] : explode($arg, (string) $a),
                    '' === (string) $b ? [] : explode($arg, (string) $b)
                );
                return implode($arg, array_unique(array_filter($parts, static function ($v) {
                    return '' !== $v;
                })));
            default:
                // AVG, COUNT(DISTINCT) and anything unrecognised: keep what we have rather
                // than fabricate a value the two halves cannot support.
                return $a;
        }
    }

    /**
     * Split a clause on its top-level commas, ignoring those nested in parentheses.
     *
     * Parentheses only: a comma or bracket inside a string literal would confuse the depth
     * counter. No clause this plugin generates contains one.
     *
     * @param string $fields
     * @return string[]
     */
    private function splitTopLevelCommas($fields)
    {
        $out   = [];
        $depth = 0;
        $buf   = '';

        for ($i = 0, $len = strlen($fields); $i < $len; $i++) {
            $c = $fields[$i];
            if ('(' === $c) {
                $depth++;
            } elseif (')' === $c) {
                $depth--;
            }

            if (',' === $c && 0 === $depth) {
                $out[] = $buf;
                $buf   = '';
                continue;
            }

            $buf .= $c;
        }

        $out[] = $buf;

        return array_values(array_filter(array_map('trim', $out), static function ($v) {
            return '' !== $v;
        }));
    }

    /**
     * Re-sort merged results to honour the original ORDER BY clause.
     *
     * After mergeGroupResults() sums counts from historical + live partitions,
     * the relative ordering may no longer match the SQL ORDER BY (e.g. a row
     * whose counthits grew after summing should move up).  This method parses
     * the stored orderClause and applies an equivalent PHP usort().
     *
     * Only fields that exist as keys in the result rows are used for sorting;
     * SQL expressions (MAX(dt), REPLACE(…), etc.) are silently skipped because
     * they don't appear as array keys after $wpdb->get_results().
     *
     * @param array $results Merged result rows (associative arrays).
     *
     * @return array Re-sorted rows.
     */
    protected function sortMergedResults(array $results): array
    {
        if (empty($this->orderClause) || empty($results)) {
            return $results;
        }

        // Strip "ORDER BY " prefix → "counthits DESC, resource ASC"
        $orderStr = preg_replace('/^ORDER\s+BY\s+/i', '', $this->orderClause);
        $parts    = array_map('trim', explode(',', $orderStr));

        // Determine which fields actually exist in the result rows.
        $availableKeys = array_keys($results[0]);

        $sortFields = [];
        foreach ($parts as $part) {
            if (preg_match('/^(.+?)\s+(ASC|DESC)$/i', $part, $m)) {
                $field = $m[1];
                $dir   = strtoupper($m[2]);

                // Resolve SQL aggregate functions to their result-set alias.
                // e.g. MAX(dt) → dt (from "MAX(dt) AS dt" in the SELECT).
                $resolvedField = $field;
                if (!in_array($field, $availableKeys, true) && preg_match('/^(?:MAX|MIN|COUNT|SUM|AVG)\((\w+)\)$/i', $field, $aggMatch)) {
                    $resolvedField = $aggMatch[1];
                }

                if (in_array($resolvedField, $availableKeys, true)) {
                    $sortFields[] = ['field' => $resolvedField, 'dir' => $dir];
                }
            }
        }

        if (empty($sortFields)) {
            return $results;
        }

        usort($results, static function ($a, $b) use ($sortFields) {
            foreach ($sortFields as $sf) {
                $field = $sf['field'];
                $valA  = $a[$field] ?? null;
                $valB  = $b[$field] ?? null;

                // NULLs sort last regardless of direction.
                if (null === $valA && null === $valB) {
                    continue;
                }
                if (null === $valA) {
                    return 1;
                }
                if (null === $valB) {
                    return -1;
                }

                if (is_numeric($valA) && is_numeric($valB)) {
                    $cmp = ((float) $valA <=> (float) $valB);
                } else {
                    $cmp = strcmp((string) $valA, (string) $valB);
                }

                if (0 !== $cmp) {
                    return ('DESC' === $sf['dir']) ? -$cmp : $cmp;
                }
            }

            return 0;
        });

        return $results;
    }

    /**
     * Helper: Extract date ranges from WHERE clauses
     *
     * @return array Array of extracted date ranges with keys from, to, clauseIdx, and valueIdx
     */
    protected function extractDateRangesFromWhere()
    {
        $dtField = 'dt';
        $ranges  = [];
        $dtIdx   = 0;
        foreach ($this->whereClauses as $idx => $clause) {
            if (preg_match('/' . $dtField . ' BETWEEN %s AND %s/', $clause)) {
                $from     = $this->valuesToPrepare[$dtIdx] ?? null;
                $to       = $this->valuesToPrepare[$dtIdx + 1] ?? null;
                $ranges[] = [
                    'from'      => $from,
                    'to'        => $to,
                    'clauseIdx' => $idx,
                    'valueIdx'  => $dtIdx,
                ];
            }

            if (preg_match_all('/%s/', $clause, $m)) {
                $dtIdx += count($m[0]);
            }
        }

        return $ranges;
    }

    /**
     * Helper: Process a date range query, splitting it into historical and live parts as needed.
     *
     * @param int|string $from                Start date (Y-m-d or Y-m-d H:i:s or timestamp)
     * @param int|string $to                  End date (Y-m-d or Y-m-d H:i:s or timestamp)
     * @param array      $baseWhereClauses    where clauses to use for the query
     * @param array      $baseValuesToPrepare values to prepare for the query
     *
     * @return array result set
     */
    protected function processDateRange($from, $to, $baseWhereClauses, $baseValuesToPrepare)
    {
        $todayStart = $this->getTodayDate();
        $fromTs     = is_numeric($from) ? intval($from) : strtotime($from);
        $toTs       = is_numeric($to) ? intval($to) : strtotime($to);

        if ($fromTs >= $todayStart) {
            $liveQuery                  = clone $this;
            $liveQuery->whereClauses    = $baseWhereClauses;
            $liveQuery->valuesToPrepare = $baseValuesToPrepare;
            $liveQuery->whereDate('dt', ['from' => $fromTs, 'to' => $toTs], true);
            $liveQuery->allowCaching(false, 0);
            return $liveQuery->getAll();
        }

        if ($toTs < $todayStart) {
            $cacheQuery                  = clone $this;
            $cacheQuery->whereClauses    = $baseWhereClauses;
            $cacheQuery->valuesToPrepare = $baseValuesToPrepare;
            $cacheQuery->whereDate('dt', ['from' => $fromTs, 'to' => $toTs]);
            $cacheQuery->allowCaching(true, $this->cacheExpiration);
            return $cacheQuery->getAll();
        }

        $histQuery                  = clone $this;
        $histQuery->whereClauses    = $baseWhereClauses;
        $histQuery->valuesToPrepare = $baseValuesToPrepare;
        $histQuery->whereDate('dt', ['from' => $fromTs, 'to' => $todayStart - 1]);
        $histQuery->allowCaching(true, $this->cacheExpiration);

        $historical = $histQuery->getAll();

        $liveQuery                  = clone $this;
        $liveQuery->whereClauses    = $baseWhereClauses;
        $liveQuery->valuesToPrepare = $baseValuesToPrepare;
        $liveQuery->whereDate('dt', ['from' => $todayStart, 'to' => $toTs], true);
        $liveQuery->allowCaching(false, 0);

        $live = $liveQuery->getAll();

        if ($toTs == $todayStart) {
            return $historical;
        }

        if ($todayStart - 1 < $fromTs) {
            return $live;
        }

        return array_merge($historical, $live);
    }

    /**
     * Whether the query matches at least one row.
     *
     * Bounded to a single row, so the cost does not grow with the number of matches.
     * Given its own terminal because the shape people reach for instead is
     * `COUNT(...) > 0`, which has to visit every match before it can answer — the
     * defect this exists to make hard to reintroduce. (D43)
     *
     * @return bool
     */
    public function exists(): bool
    {
        return null !== $this->limit(1)->getVar();
    }

    /**
     * Execute the query and return a single value from the first row
     *
     * This is a shortcut for `getAll()[0][0]`
     *
     * @return mixed The value, or false/null if no rows are returned
     */
    /**
     * Execute the query and return a single scalar.
     *
     * @param string $networkAggregate The OUTER aggregate that recombines a network-wide UNION,
     *                                 from NetworkMerge::outerAggregate(). Empty — the default —
     *                                 means this query is not eligible for merging and stays on
     *                                 the current blog. D22 / M1.
     */
    public function getVar(string $networkAggregate = '')
    {
        $this->cacheResultType  = 'var';
        $this->cacheSqlOverride = '';
        $this->lastQueryFailed  = false;
        $liveSql               = '';
        if ('' === $networkAggregate && $this->liveCacheTtl() > 0) {
            $liveSql    = $this->buildQuery(true);
            $liveFound  = false;
            $liveCached = $this->getLiveCached($liveSql, $liveFound);
            if ($liveFound) {
                return $liveCached;
            }
        }

        $splitHandled = false;
        $splitResult  = $this->trySplitCountVar($networkAggregate, $splitHandled);
        if ($splitHandled) {
            if (!$this->lastQueryFailed && '' !== $liveSql) {
                $this->setLiveCached($liveSql, $splitResult);
            }
            return $splitResult;
        }
        // When caching is enabled and the date range includes today, skip cache
        // to stay consistent with getAll() which always fetches fresh live data.
        // Without this, cached scalar values (e.g. $pageviews) become stale while
        // getAll() returns fresh grouped data, causing percentage calculations >100%.
        $useCache = $this->allowCaching && !$this->_isLiveQuery;
        if ($useCache) {
            [$split] = $this->getSplitDateRanges();
            if ($split) {
                $useCache = false;
            }
        }

        $query = $this->buildQuery(true);

        // D22 — where the network scoping happens, and it happens HERE because here is where the
        // SQL is finished. `admin/view/wp-slimstat-db.php` applied this filter around its legacy
        // string-SQL path only, so every report that had been migrated to this builder silently
        // left the Network View behind: get_top, get_recent, get_group_by, the charts, goals and
        // funnels. Scoping the denominator without them is the ~2.7x understatement PITFALLS 23
        // records.
        //
        // The caller's aggregate is what makes this safe. Without one the filter is not applied
        // at all, so a query nobody has declared a merge for cannot be silently summed — and a
        // silent SUM over COUNT(DISTINCT ip) is exactly the 7-where-the-answer-is-6 defect M1
        // was ratified to prevent.
        if ('' !== $networkAggregate) {
            $query    = (string) apply_filters('slimstat_get_var_sql', $query, $networkAggregate);
            $useCache = false; // the union spans blogs; the per-blog cache key does not.
        }

        if ($useCache) {
            $cachedResult = $this->getCachedResultForQuery($query, $this->valuesToPrepare);
            if (false !== $cachedResult) {
                self::recordSqlDebug($query, '', true);
                return $cachedResult;
            }
        }

        if ('' === $networkAggregate) {
            $this->cacheSqlOverride = $query;
            $query                  = $this->pruneStatsIdRange($query);
        }

        $result = $this->db->get_var($query);
        self::recordSqlDebug($query, $this->db->last_error ?? '');
        $this->lastQueryFailed = $this->queryFailed();
        if ($useCache && !$this->lastQueryFailed) {
            $this->setCachedResultForQuery($query, $this->valuesToPrepare, $result, $this->cacheExpiration);
        }

        $this->cacheSqlOverride = '';

        if (!$useCache && !$this->lastQueryFailed && '' !== $liveSql) {
            $this->setLiveCached($liveSql, $result);
        }

        return $result;
    }

    /** @phpstan-impure */
    private function trySplitCountVar(string $networkAggregate, bool &$handled)
    {
        $handled = false;
        // Pageview IDs and their insertion dates are immutable. Filtered counts and SUMs
        // can change on a late heartbeat, so they must stay as fresh as grouped reports.
        $canSplit = $this->allowHistoricalCaching && !$this->_isLiveQuery
            && '' === $networkAggregate && !NetworkMerge::isMerging()
            && $this->table === $GLOBALS['wpdb']->prefix . 'slim_stats'
            && count($this->whereClauses) === 1 && !$this->rawWhereClause && !$this->joinClauses
            && !$this->groupByClause && !$this->havingClauses && !$this->limitClause
            && preg_match('/^COUNT\s*\(\s*(?:\*|id)\s*\)(?:\s+(?:AS\s+)?[a-zA-Z_][a-zA-Z0-9_]*)?$/i', trim($this->fields));
        if ($canSplit) {
            [$split, $histFrom, $histTo, $liveFrom, $liveTo, $dtIdx] = $this->getSplitDateRanges();
            $now = self::$processingTimestamp ?? \wp_slimstat::now();
            if ($split && $now >= $this->getTodayDate() + 1800) {
                $history = clone $this;
                $history->valuesToPrepare[$dtIdx] = $histFrom;
                $history->valuesToPrepare[$dtIdx + 1] = $histTo;
                $history->allowCaching(true, $this->cacheExpiration);
                $live = clone $this;
                $live->valuesToPrepare[$dtIdx] = $liveFrom;
                $live->valuesToPrepare[$dtIdx + 1] = $liveTo;
                $live->_isLiveQuery = true;
                $live->allowCaching(false);
                $handled = true;
                $h = $history->getVar();
                $l = $live->getVar();
                if (!$history->lastQueryFailed && !$live->lastQueryFailed
                    && ctype_digit((string) $h) && ctype_digit((string) $l)
                    && (float) $h <= min(PHP_INT_MAX / 2, 4503599627370495)
                    && (float) $l <= min(PHP_INT_MAX / 2, 4503599627370495)) {
                    return (string) ((int) $h + (int) $l);
                }
                // One failed half or an unsafe integer must never become a partial/rounded total.
                $full = clone $this;
                $full->_isLiveQuery = true;
                $full->allowCaching(false);
                $result = $full->getVar();
                $this->lastQueryFailed = $full->lastQueryFailed;
                return $result;
            }
        }
        return null;
    }

    /**
     * getVar() as a QUESTION rather than an answer: null means "nothing", not "it broke".
     *
     * `get_var()` returns null both for "the query found no rows" and for "the query failed",
     * and every caller that reads the second as the first is one schema state away from a
     * silent behaviour change. The tracker's anonymous-session lookup was exactly that: before
     * the vid_hash migration runs, the column does not exist, the SELECT errors, null comes
     * back, and the caller reads it as "no previous hit from this visitor" — so every anonymous
     * pageview minted a fresh visit_id and visits inflated to roughly pageviews for the whole
     * pre-migration window. Nothing was recorded anywhere.
     *
     * Errors are suppressed because this is a question: an install mid-migration should get a
     * recorded degradation, not wpdb printing a red error block into a front-end page. The same
     * suppress-run-read-restore shape is PurgeArchive::probeForCollision() and
     * Schema::columnState(); AbstractMigration::probeFailed() is only its read half.
     *
     * @return mixed|null The scalar, or null for BOTH "nothing" and "could not ask" — call
     *                    probeFailed() immediately afterwards to tell them apart.
     */
    public function probeVar(string $networkAggregate = '')
    {
        // Cleared first, the way wpdb::query() clears it via flush(). Without this a stale
        // error from an unrelated earlier query would be read as this probe's failure — and
        // a cached hit returns without querying at all, so nothing else would clear it.
        //
        // flush(), not `last_error = ''`: assigning the literal lets PHPStan narrow the property
        // and read the comparison below as provably dead. It is also wpdb's own reset, and what
        // query() calls at its start. It additionally clears last_result, last_query,
        // rows_affected, num_rows and col_info — nothing reads any of those across this probe —
        // while insert_id, which VisitIdGenerator does read across statements, survives.
        $this->db->flush();

        // finally, because suppression is GLOBAL state on the shared wpdb handle. With a
        // non-empty $networkAggregate getVar() runs an apply_filters(), and third-party filter
        // code can throw — leaking suppression would silently swallow every wpdb error for the
        // rest of the request.
        // Set BEFORE the attempt: a throw is "could not ask", and leaving the previous
        // value standing would answer the next probeFailed() with a stale verdict.
        $this->lastProbeFailed = true;

        $suppressed = $this->db->suppress_errors(true);

        try {
            $result                = $this->getVar($networkAggregate);
            $this->lastProbeFailed = '' !== (string) $this->db->last_error;
        } finally {
            $this->db->suppress_errors($suppressed);
        }

        return $result;
    }

    /**
     * Whether the last probeVar() on this builder could not run.
     *
     * Only meaningful immediately after probeVar(); it answers false before the first one.
     */
    public function probeFailed(): bool
    {
        return $this->lastProbeFailed;
    }

    /** Whether the last query executed by this builder failed. */
    public function failed(): bool
    {
        return $this->lastQueryFailed;
    }

    /**
     * Whether the statement this builder just ran failed.
     *
     * wpdb reports a failure as last_error plus an EMPTY result — null from get_var(), [] from
     * get_results() — which is exactly what "no rows" looks like. The cache writers ask this
     * and not the result, or one lost connection becomes "0 visits" for the next hour. (C-1)
     */
    private function queryFailed(): bool
    {
        return '' !== (string) ($this->db->last_error ?? '');
    }

    /**
     * Execute the query and return a single row
     *
     * @return \stdClass|null The row object, or null when no row is returned.
     */
    public function getRow()
    {
        $this->cacheResultType  = 'row';
        $this->cacheSqlOverride = '';
        $useCache = $this->allowCaching;
        if ($useCache) {
            [$split] = $this->getSplitDateRanges();
            if ($split) {
                $useCache = false;
            }
        }

        $this->lastQueryFailed = false;
        $query = $this->buildQuery(true);
        if ($useCache) {
            $cachedResult = $this->getCachedResultForQuery($query, $this->valuesToPrepare);
            if (false !== $cachedResult) {
                self::recordSqlDebug($query, '', true);
                return null === $cachedResult ? null : (object) $cachedResult;
            }
        }

        if (!$useCache) {
            $liveFound  = false;
            $liveCached = $this->getLiveCached($query, $liveFound);
            if ($liveFound) {
                return null === $liveCached ? null : (is_object($liveCached) ? $liveCached : (object) $liveCached);
            }
        }

        $cacheQuery             = $query;
        $this->cacheSqlOverride = $cacheQuery;
        $query                  = $this->pruneStatsIdRange($query);

        $result = $this->db->get_row($query);
        self::recordSqlDebug($query, $this->db->last_error ?? '');
        $this->lastQueryFailed = $this->queryFailed();
        if (!$this->lastQueryFailed) {
            if ($useCache) {
                $this->setCachedResultForQuery($query, $this->valuesToPrepare, $result, $this->cacheExpiration);
            } else {
                $this->setLiveCached($cacheQuery, $result);
            }
        }
        $this->cacheSqlOverride = '';

        return $result;
    }

    /**
     * Execute the query and return a single column
     *
     * This is a shortcut for `getAll()`
     *
     * @return array The column, or false/null if no columns are returned
     */
    public function getCol()
    {
        $this->cacheResultType  = 'col';
        $this->cacheSqlOverride = '';
        $useCache = $this->allowCaching;
        if ($useCache) {
            [$split] = $this->getSplitDateRanges();
            if ($split) {
                $useCache = false;
            }
        }

        $this->lastQueryFailed = false;
        $query = $this->buildQuery(true);
        if ($useCache) {
            $cachedResult = $this->getCachedResultForQuery($query, $this->valuesToPrepare);
            if (false !== $cachedResult) {
                self::recordSqlDebug($query, '', true);
                return $cachedResult;
            }
        } else {
            $liveFound  = false;
            $liveCached = $this->getLiveCached($query, $liveFound);
            if ($liveFound) {
                return $liveCached;
            }
        }

        $cacheQuery             = $query;
        $this->cacheSqlOverride = $cacheQuery;
        $query                  = $this->pruneStatsIdRange($query);

        $result = $this->db->get_col($query);
        self::recordSqlDebug($query, $this->db->last_error ?? '');
        $this->lastQueryFailed = $this->queryFailed();
        if (!$this->lastQueryFailed) {
            if ($useCache) {
                $this->setCachedResultForQuery($query, $this->valuesToPrepare, $result, $this->cacheExpiration);
            } else {
                $this->setLiveCached($cacheQuery, $result);
            }
        }
        $this->cacheSqlOverride = '';

        return $result;
    }

    /**
     * Check if a where clause for a field/operator exists (e.g. 'dt BETWEEN').
     *
     * @param string      $field
     * @param string|null $operator
     *
     * @return bool
     */
    public function hasWhereClause(string $field, ?string $operator = null)
    {
        foreach ($this->whereClauses as $clause) {
            if ($operator) {
                if (false !== stripos($clause, sprintf('%s %s', $field, $operator))) {
                    return true;
                }
            } elseif (false !== stripos($clause, $field)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Add a date range condition and enable cache if possible.
     *
     * @param string       $field
     * @param array|string $date
     *
     * @return $this
     */
    public function whereDate($field, $date, $isLiveQuery = false)
    {
        if (empty($date)) {
            return $this;
        }

        if (is_array($date)) {
            $from = $date['from'] ?? '';
            $to   = $date['to'] ?? '';
        } elseif (is_string($date)) {
            $from = $date;
            $to   = $date;
        } else {
            return $this;
        }

        if ('dt' === $field) {
            if (!empty($from) && !empty($to)) {
                $fromTs = is_numeric($from) ? intval($from) : strtotime($from);
                $toTs   = is_numeric($to) ? intval($to) : strtotime($to);

                $this->whereClauses[]    = sprintf('%s BETWEEN %%s AND %%s', $field);
                $this->valuesToPrepare[] = $fromTs;
                $this->valuesToPrepare[] = $toTs;
                $this->canUseCacheForDateRange($toTs);
                if ($isLiveQuery) {
                    $this->_isLiveQuery = true;
                }
            }
        } elseif (!empty($from) && !empty($to)) {
            if (10 === strlen($from)) {
                $from .= ' 00:00:00';
            }

            if (10 === strlen($to)) {
                $to .= ' 23:59:59';
            }

            $this->whereClauses[]    = sprintf('%s BETWEEN %%s AND %%s', $field);
            $this->valuesToPrepare[] = $from;
            $this->valuesToPrepare[] = $to;
            $this->canUseCacheForDateRange($to);
            if ($isLiveQuery) {
                $this->_isLiveQuery = true;
            }
        }

        return $this;
    }

    /**
     * Executes a query for operations like INSERT, UPDATE, DELETE.
     *
     * @return int|bool Number of affected rows, or false on error. For INSERT, returns the insert ID.
     * @throws \Exception
     */
    public function execute()
    {
        if ('select' === $this->operation) {
            throw new \Exception('execute() cannot be used for SELECT queries. Use getAll(), getVar(), getRow(), or getCol().');
        }

        $prepared_query = $this->buildQuery(true);

        if (empty($prepared_query)) {
            return false;
        }

        $result = $this->db->query($prepared_query);

        if ('insert' === $this->operation) {
            return $this->db->insert_id ?: $result;
        }

        return $result;
    }

    /** Append report-only diagnostics without changing SQL, result caching or wpdb state. */
    public static function recordSqlDebug($sql, $error = '', $cached = false)
    {
        if ('on' !== (\wp_slimstat::$settings['show_sql_debug'] ?? '') || !class_exists('wp_slimstat_db', false)) {
            return;
        }
        $message = (string) $sql;
        if ($cached) {
            $message .= "\n" . __('Cached result', 'wp-slimstat');
        } elseif ('' !== (string) $error) {
            $message .= "\n" . $error;
        }
        \wp_slimstat_db::$debug_message .= "<p class='debug'>" . esc_html($message) . '</p>';
    }

    public function getSqlQuery()
    {
        return $this->buildQuery(true);
    }

    /**
     * Get all results from a query.
     * If this is a live query (i.e. the query has a live date range), this function will
     * split the query into two parts: a historical part that can be safely cached, and a live
     * part that should not be cached.
     * If this is not a live query, the function will simply return the result of the query.
     *
     * @param string $networkIntent      A NetworkMerge intent, or '' for "not eligible" (the
     *                                   default). Only NetworkMerge::SUM is accepted here: a
     *                                   grouped report's `counthits` is COUNT(*), which is
     *                                   additive; anything else must not be silently summed.
     * @param string $selectNoAggregate  The non-aggregate select list, re-selected outside the
     *                                   union.
     * @param string $groupBy            The group key, re-applied outside the union.
     * @param string $orderBy            The sort, re-applied outside the union.
     *
     * @return array The result of the query
     */
    public function getAll(string $networkIntent = '', string $selectNoAggregate = '', string $groupBy = '', string $orderBy = '', string $extraAggregate = '', int $outerLimit = 0)
    {
        $this->cacheResultType = 'all';
        // D22 — a network-wide read is ONE query over a union of blogs, and it takes this path
        // instead of the live/historical partitioning below.
        //
        // Not an optimisation skipped for convenience: that partitioning splits the query by
        // date range and merges the halves in PHP, and wrapping each half in its own union would
        // union N blogs twice and then merge two already-merged sets. The partitioning exists to
        // make results cacheable, and a cross-blog result is not cacheable under a per-blog key
        // anyway — so the two mechanisms have nothing to trade.
        if (NetworkMerge::SUM === $networkIntent && NetworkMerge::isMerging()) {
            $this->lastQueryFailed = false;
            $query = $this->buildQuery(true);

            // The outer aggregates: the merge itself, plus whatever aggregate the caller adds
            // (`MAX(dt) AS dt` on the "Recent …" reports). Both belong outside the union — an
            // aggregate computed per arm and never re-computed is a per-blog answer wearing a
            // network-wide label.
            $aggregates = 'SUM(counthits) AS counthits'
                . ('' === $extraAggregate ? '' : ', ' . $extraAggregate);

            $sql = (string) apply_filters(
                'slimstat_get_results_sql',
                $query,
                $selectNoAggregate,
                $orderBy,
                $groupBy,
                $aggregates
            );

            // The bound the callers deliberately left OFF the inner query (a LIMIT inside a
            // union arm loses each blog's rank-N+1 rows), re-applied OUTSIDE the union: the
            // rewriter's output ends `… GROUP BY … ORDER BY …`, and the caller's ORDER BY
            // carries full tie-breakers, so the cut equals the callers' own array_slice —
            // but MySQL top-Ns the outer sort and the wire carries `limit` rows instead of
            // one row per (blog, group) across the whole network.
            if ($outerLimit > 0) {
                $sql .= ' LIMIT ' . $outerLimit;
            }

            $result = (array) $this->db->get_results($sql, ARRAY_A);
            self::recordSqlDebug($sql, $this->db->last_error ?? '');
            $this->lastQueryFailed = $this->queryFailed();
            return $result;
        }

        if (null !== $this->_isLiveQuery && $this->_isLiveQuery) {
            $this->cacheSqlOverride = '';
            $query                  = $this->buildQuery(true);
            $query                  = $this->pruneStatsIdRange($query);
            $result                 = $this->db->get_results($query, ARRAY_A);
            self::recordSqlDebug($query, $this->db->last_error ?? '');
            $this->lastQueryFailed = $this->queryFailed();
            return $result;
        }

        $this->cacheSqlOverride = '';
        $liveSql                = '';
        if ($this->liveCacheTtl() > 0) {
            $liveSql    = $this->buildQuery(true);
            $liveFound  = false;
            $liveCached = $this->getLiveCached($liveSql, $liveFound);
            if ($liveFound) {
                return is_array($liveCached) ? $liveCached : [];
            }
        }

        $ranges = $this->extractDateRangesFromWhere();
        if (count($ranges) > 1) {
            // Multiple predicates describe one SQL intersection. Splitting each in turn
            // duplicates rows and can recursively reprocess the other date predicate.
            $full = clone $this;
            $full->_isLiveQuery = true;
            $result = $full->getAll();
            $this->lastQueryFailed = $full->lastQueryFailed;
            if (!$this->lastQueryFailed && '' !== $liveSql) {
                $this->setLiveCached($liveSql, $result);
            }
            return $result;
        }

        // Only split into cached historical + live halves when the caller opted into
        // caching. Callers that explicitly disabled caching (e.g. get_recent()) must
        // execute once without writing historical transients.
        [$split, $histFrom, $histTo, $liveFrom, $liveTo, $dtIdx, $dtClauseIdx] = $this->allowHistoricalCaching
            ? $this->getSplitDateRanges()
            : [false, null, null, null, null, null, null];

        // HAVING cannot survive the split. It filters groups AFTER aggregation, so running
        // it against each half independently asks a different question of each: "Top Bounce
        // Pages" (HAVING COUNT(visit_id) = 1) lets a page with one visit before midnight and
        // one after pass in BOTH halves, then merges them into a page with two visits — the
        // exact opposite of what the report is for. No merge can undo that, because the rows
        // that should have been excluded were already selected. Run one query instead and
        // give up only the historical half's cache entry. (D5)
        //
        // DISTINCT and AVG cannot survive it either: a visitor seen before and after midnight
        // is one visitor but one per half, and the mean of two means is not the mean. The
        // merge has no rule that undoes either, so it kept the first half's value. (C-2)
        //
        // A refused split is a full range that reaches today, so it is not cached — the same
        // rule as the live half.
        // A grouped split cannot preserve SQL collation, and a top-K threshold read in
        // separate statements can miss a winner inserted between those reads. Keep native
        // grouping, ranking and pagination in one full-range statement (C-4).
        $splitRefused = $split && (!empty($this->groupByClause) || !empty($this->havingClauses) || preg_match('/\bDISTINCT\b|\bAVG\s*\(/i', (string) $this->fields));
        if ($splitRefused) {
            $split = false;
        }

        if ($split) {
            $baseWhereClauses    = $this->whereClauses;
            $baseValuesToPrepare = $this->valuesToPrepare;
            array_splice($baseWhereClauses, $dtClauseIdx, 1);
            $baseValues = $baseValuesToPrepare;
            array_splice($baseValues, $dtIdx, 2);

            // Remove OFFSET from sub-queries: each partition is smaller
            // than the full date range, so applying the original OFFSET to
            // each one independently can skip past all rows in that
            // partition.  Instead, fetch without OFFSET and apply it after
            // merging.
            $parsedOffset = 0;
            $parsedLimit  = 0;
            // Cast: a query with no LIMIT leaves this null, and passing null to preg_match
            // is deprecated from PHP 8.1 — it was emitting two notices per split query, i.e.
            // on the default dashboard view of every install.
            $limitClause  = (string) $this->limitClause;
            if (preg_match('/LIMIT\s+(\d+)\s+OFFSET\s+(\d+)/i', $limitClause, $m)) {
                $parsedLimit  = intval($m[1]);
                $parsedOffset = intval($m[2]);
            } elseif (preg_match('/LIMIT\s+(\d+)/i', $limitClause, $m)) {
                $parsedLimit = intval($m[1]);
            }
            // Sub-queries fetch up to offset+limit rows (no OFFSET) so we
            // have enough data to slice after merging.
            $subLimit = $parsedOffset + $parsedLimit;

            // Clone for historical
            $histQuery                  = clone $this;
            $histQuery->whereClauses    = $baseWhereClauses;
            $histQuery->valuesToPrepare = $baseValues;
            $histQuery->whereDate('dt', ['from' => $histFrom, 'to' => $histTo]);
            $histQuery->allowCaching(true, $this->cacheExpiration);
            if ($subLimit > 0) {
                $histQuery->limit($subLimit);
            }
            $histFailed = true;
            try {
                $historical = $histQuery->getAll();
                $histFailed = $histQuery->lastQueryFailed;
            } catch (\Throwable $e) {
                $historical = [];
                $histFailed = true;
            }

            // Clone for live
            $liveQuery                  = clone $this;
            $liveQuery->whereClauses    = $baseWhereClauses;
            $liveQuery->valuesToPrepare = $baseValues;
            $liveQuery->whereDate('dt', ['from' => $liveFrom, 'to' => $liveTo], true);
            $liveQuery->allowCaching(false, 0);
            if ($subLimit > 0) {
                $liveQuery->limit($subLimit);
            }
            $liveFailed = true;
            try {
                $live       = $liveQuery->getAll();
                $liveFailed = $liveQuery->lastQueryFailed;
            } catch (\Throwable $e) {
                $live = [];
                $liveFailed = true;
            }

            // A failed half is an empty array, and merging it would hand the caller the other
            // half as the whole answer (a today-only "top pages" after a lost connection). Ask
            // once over the full range instead — uncached, as any range reaching today is. (C-1)
            if ($histFailed || $liveFailed) {
                $full               = clone $this;
                $full->_isLiveQuery = true;

                return $full->getAll();
            }

            if (is_array($live)) {
                $dtList = array_map(fn ($row) => $row['dt'] ?? null, $live);
            }

            // Only group-merge when the query has GROUP BY (aggregate queries).
            // Raw SELECT queries (e.g. get_recent) must preserve duplicate rows.
            if (!empty($this->groupByClause)) {
                $merged = $this->mergeGroupResults($live, $historical);
            } else {
                $merged = array_merge($live, $historical);
            }

            // Re-sort merged results to honour the original ORDER BY.
            // mergeGroupResults() sums counthits but loses sort order.
            $merged = $this->sortMergedResults($merged);

            if (is_array($merged)) {
                $dtList = array_map(fn ($row) => $row['dt'] ?? null, $merged);
            }

            // Apply the original OFFSET+LIMIT after merging.
            // Check $parsedLimit (not $parsedOffset) so "top" reports
            // (which use LIMIT without OFFSET) also get capped after the
            // two partitions are merged and re-sorted.
            if ($parsedLimit > 0 && is_array($merged)) {
                $merged = array_slice($merged, $parsedOffset, $parsedLimit);
            }

            if ('' !== $liveSql) {
                $this->setLiveCached($liveSql, $merged);
            }

            return $merged;
        }

        $this->lastQueryFailed = false;
        $useCache              = $this->allowCaching && !$splitRefused;
        $query                 = $this->buildQuery(true);
        if ($useCache) {
            try {
                $cachedResult = $this->getCachedResultForQuery($query, $this->valuesToPrepare);
            } catch (\Throwable $e) {
                $cachedResult = false;
            }

            if (false !== $cachedResult) {
                self::recordSqlDebug($query, '', true);
                return $cachedResult;
            }
        }

        $this->cacheSqlOverride = $query;
        $query                  = $this->pruneStatsIdRange($query);

        try {
            $result                = $this->db->get_results($query, ARRAY_A);
            self::recordSqlDebug($query, $this->db->last_error ?? '');
            $this->lastQueryFailed = $this->queryFailed();
        } catch (\Throwable $exception) {
            $result                = [];
            $this->lastQueryFailed = true;
        }

        if ($useCache && !$this->lastQueryFailed) {
            try {
                $this->setCachedResultForQuery($query, $this->valuesToPrepare, $result, $this->cacheExpiration);
            } catch (\Throwable $exception) {
                // ignore
            }
        } elseif (!$this->lastQueryFailed && '' !== $liveSql) {
            $this->setLiveCached($liveSql, $result);
        }

        $this->cacheSqlOverride = '';

        return $result;
    }
}
