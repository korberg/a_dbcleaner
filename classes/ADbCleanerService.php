<?php
/**
 * a_dbcleaner — stats-table retention service.
 *
 * Purges rows older than the retention window from the PrestaShop
 * visitor-stats tables that grow forever and are never cleaned by core:
 *
 *   ps_connections_source  (child of connections — deleted first)
 *   ps_connections_page    (legacy rows; writing is disabled shop-side)
 *   ps_connections         (parent, deleted by primary-key range)
 *   ps_guest               (only orphans: id_customer = 0, no connections,
 *                           no carts — a guest tied to a cart or customer
 *                           is never touched; order attribution is already
 *                           frozen into ps_order_source at order time)
 *
 * Deletes run in LIMIT-batches so a live shop never holds a long lock.
 * A wall-clock budget aborts cleanly ("partial") — rerun with force=1.
 *
 *  @author    Trilevik
 *  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class ADbCleanerService
{
    /** Rows per DELETE statement — keeps individual lock time short */
    const BATCH_SIZE = 10000;

    /** id_guest span scanned per orphan-guest query — bounds each statement's cost */
    const GUEST_ID_CHUNK = 50000;

    /** Newest guest ids skipped: a guest row is inserted moments before its
     *  first connection row, so the very top of the table is never touched */
    const GUEST_ID_SAFETY_MARGIN = 100;

    /** Wall-clock budget in seconds; when hit, the run stops and reports partial.
     *  Clamped down to PHP's max_execution_time when set_time_limit() is disabled. */
    const TIME_BUDGET_SECONDS = 240;

    /** Pause between delete batches (microseconds) — breathing room for live traffic */
    const BATCH_SLEEP_USEC = 20000;

    /** @var Db */
    private $db;

    /** @var float */
    private $startTime = 0.0;

    /** @var bool */
    private $partial = false;

    /** @var int effective wall-clock budget for this run (resolved in run()) */
    private $budget = self::TIME_BUDGET_SECONDS;

    /** @var callable|null fn(string $message, string $type) */
    private $logger;

    public function __construct(?callable $logger = null)
    {
        $this->db = Db::getInstance();
        $this->logger = $logger;
    }

    /**
     * Execute the retention purge (and optionally OPTIMIZE TABLE afterwards).
     *
     * @param int  $retentionDays rows older than this are removed (min 30 enforced by caller)
     * @param bool $runOptimize   rebuild the tables after purging (skipped on partial runs)
     *
     * @return array report: rows deleted per table, cutoff, partial flag, duration
     */
    public function run(int $retentionDays, bool $runOptimize): array
    {
        $this->startTime = microtime(true);
        $this->partial = false;

        // If the host lets us lift the PHP limit, use the full budget.
        // Otherwise stay inside max_execution_time with a safety margin so
        // we report "partial" instead of being killed mid-run with a 500.
        $this->budget = self::TIME_BUDGET_SECONDS;
        if (!@set_time_limit(0)) {
            $iniLimit = (int) ini_get('max_execution_time');
            if ($iniLimit > 0) {
                $this->budget = max(15, min($this->budget, $iniLimit - 15));
            }
        }

        $cutoff = date('Y-m-d H:i:s', time() - $retentionDays * 86400);
        $this->log('Run start — retention ' . $retentionDays . 'd, cutoff ' . $cutoff
            . ($runOptimize ? ', optimize due' : ''));

        $report = [
            'retention_days' => $retentionDays,
            'cutoff' => $cutoff,
            'connections_source' => 0,
            'connections_page' => 0,
            'connections' => 0,
            'guest' => 0,
            'ts_guest_source' => 0,
        ];

        // Anchor everything on the connections primary key: every child delete
        // below uses `id_connections <= N`, which is index-friendly regardless
        // of whether the child table has a date index.
        $cutoffId = (int) $this->db->getValue(
            'SELECT MAX(id_connections) FROM `' . _DB_PREFIX_ . 'connections`
             WHERE date_add < "' . pSQL($cutoff) . '"'
        );
        $report['cutoff_id_connections'] = $cutoffId;

        if ($cutoffId > 0) {
            // Children before parent.
            $report['connections_source'] = $this->batchedDelete(
                'DELETE FROM `' . _DB_PREFIX_ . 'connections_source`
                 WHERE id_connections <= ' . $cutoffId,
                'connections_source'
            );
            // Legacy rows from before page-view saving was disabled.
            $report['connections_page'] = $this->batchedDelete(
                'DELETE FROM `' . _DB_PREFIX_ . 'connections_page`
                 WHERE id_connections <= ' . $cutoffId,
                'connections_page'
            );
            $report['connections'] = $this->batchedDelete(
                'DELETE FROM `' . _DB_PREFIX_ . 'connections`
                 WHERE id_connections <= ' . $cutoffId,
                'connections'
            );
        } else {
            $this->log('No connections older than cutoff — nothing to purge');
        }

        // Guests have no date column; "older than the window" means: no
        // connection survived the purge above. Customers and cart-holders are
        // excluded — carts persist for their orders, so purchasing guests are
        // automatically safe.
        $report['guest'] = $this->purgeOrphanGuests();

        // trafficsources' per-guest attribution rows: GC right after the
        // guest purge, when the orphans are freshest. No-ops when the table
        // doesn't exist (trafficsources never installed).
        $report['ts_guest_source'] = $this->purgeOrphanTsGuestSource();

        $report['partial'] = $this->partial;

        if ($runOptimize) {
            if ($this->partial) {
                // A partial run means the budget is spent — don't stack a
                // table rebuild on top. It stays "due" for the next run.
                $report['optimize_skipped'] = true;
                $this->log('Optimize skipped — run was partial', 'warning');
            } else {
                $report['optimize'] = $this->optimizeTables();
            }
        }

        $report['duration_s'] = round(microtime(true) - $this->startTime, 1);
        $this->log('Run done in ' . $report['duration_s'] . 's — '
            . 'connections_source: ' . $report['connections_source']
            . ', connections_page: ' . $report['connections_page']
            . ', connections: ' . $report['connections']
            . ', guest: ' . $report['guest']
            . ($this->partial ? ' (PARTIAL — budget hit, rerun with force=1)' : ''));

        return $report;
    }

    /**
     * Run a DELETE in LIMIT-batches until no rows remain or the budget is hit.
     *
     * @param string $sql DELETE statement WITHOUT a LIMIT clause
     *
     * @return int total rows deleted
     */
    private function batchedDelete(string $sql, string $label): int
    {
        $total = 0;
        while (true) {
            if ($this->budgetExceeded()) {
                $this->partial = true;
                $this->log($label . ': time budget hit after ' . $total . ' rows', 'warning');
                break;
            }
            try {
                $ok = $this->db->execute($sql . ' LIMIT ' . self::BATCH_SIZE);
            } catch (\Throwable $e) {
                $this->partial = true;
                $this->log($label . ': DELETE threw — ' . $e->getMessage(), 'error');
                $this->tryReconnect();
                break;
            }
            if (!$ok) {
                $this->partial = true;
                $this->log($label . ': DELETE failed — ' . $this->db->getMsgError(), 'error');
                break;
            }
            $affected = (int) $this->db->Affected_Rows();
            $total += $affected;
            if ($affected < self::BATCH_SIZE) {
                break;
            }
            usleep(self::BATCH_SLEEP_USEC);
        }
        if ($total > 0) {
            $this->log($label . ': deleted ' . $total . ' rows');
        }
        return $total;
    }

    /**
     * Delete guest rows that are pure dead weight: not linked to a customer,
     * no surviving connection (i.e. last visit predates the retention window),
     * and no cart (which also shields every guest that ever placed an order).
     *
     * Scans the table in primary-key ranges: an unbounded anti-join over the
     * whole guest table runs for minutes on a large shop (id_customer = 0
     * matches nearly every row, so the index doesn't help) and gets the
     * request killed server-side. A BETWEEN range bounds every statement to
     * GUEST_ID_CHUNK rows, so the time budget is honoured between chunks.
     *
     * @return int rows deleted
     */
    private function purgeOrphanGuests(): int
    {
        // The chunk query is only cheap when the joined columns are indexed.
        // Core schema ships both indexes, but long-migrated DBs often lost
        // them — and without cart.id_guest each chunk degenerates into a
        // full cart-table scan (observed: minutes per chunk → host kills
        // the connection with "MySQL server has gone away").
        $this->ensureIndex('cart', 'id_guest');
        $this->ensureIndex('connections', 'id_guest');

        $maxId = (int) $this->db->getValue(
            'SELECT MAX(id_guest) FROM `' . _DB_PREFIX_ . 'guest`'
        );
        $maxId -= self::GUEST_ID_SAFETY_MARGIN;
        if ($maxId <= 0) {
            return 0;
        }

        $total = 0;
        $chunkNo = 0;
        for ($from = 1; $from <= $maxId; $from += self::GUEST_ID_CHUNK) {
            if ($this->budgetExceeded()) {
                $this->partial = true;
                $this->log('guest: time budget hit after ' . $total . ' rows (resumes next run)', 'warning');
                break;
            }

            $to = min($from + self::GUEST_ID_CHUNK - 1, $maxId);

            try {
                $rows = $this->db->executeS(
                    'SELECT g.id_guest
                     FROM `' . _DB_PREFIX_ . 'guest` g
                     LEFT JOIN `' . _DB_PREFIX_ . 'connections` c ON c.id_guest = g.id_guest
                     LEFT JOIN `' . _DB_PREFIX_ . 'cart` ct ON ct.id_guest = g.id_guest
                     WHERE g.id_guest BETWEEN ' . $from . ' AND ' . $to . '
                       AND g.id_customer = 0
                       AND c.id_connections IS NULL
                       AND ct.id_cart IS NULL'
                );
            } catch (\Throwable $e) {
                $this->partial = true;
                $this->log('guest: chunk ' . $from . '-' . $to . ' SELECT threw — ' . $e->getMessage(), 'error');
                $this->tryReconnect();
                break;
            }
            if ($rows === false) {
                $this->partial = true;
                $this->log('guest: chunk ' . $from . '-' . $to . ' SELECT failed — ' . $this->db->getMsgError(), 'error');
                break;
            }

            if (++$chunkNo % 10 === 0) {
                $this->log('guest: scanned up to id ' . $to . ' of ' . $maxId . ', orphans deleted so far: ' . $total);
            }

            if (empty($rows)) {
                continue;
            }

            $ids = array_map(static function ($r) {
                return (int) $r['id_guest'];
            }, $rows);

            foreach (array_chunk($ids, self::BATCH_SIZE) as $idChunk) {
                try {
                    $ok = $this->db->execute(
                        'DELETE FROM `' . _DB_PREFIX_ . 'guest`
                         WHERE id_guest IN (' . implode(',', $idChunk) . ')'
                    );
                } catch (\Throwable $e) {
                    $this->partial = true;
                    $this->log('guest: DELETE threw — ' . $e->getMessage(), 'error');
                    $this->tryReconnect();
                    break 2;
                }
                if (!$ok) {
                    $this->partial = true;
                    $this->log('guest: DELETE failed — ' . $this->db->getMsgError(), 'error');
                    break 2;
                }
                $total += (int) $this->db->Affected_Rows();
            }

            usleep(self::BATCH_SLEEP_USEC);
        }
        if ($total > 0) {
            $this->log('guest: deleted ' . $total . ' orphan rows');
        }
        return $total;
    }

    /**
     * GC for trafficsources' ps_ts_guest_source (one attribution row per
     * guest, keyed by id_guest). Rows whose guest no longer exists are
     * unreachable — order-time attribution always resolves a LIVE guest id —
     * so this is pure referential-integrity cleanup, no attribution logic.
     *
     * Deliberately NOT dependent on the trafficsources module being
     * installed or loaded: only the table's existence matters (it survives
     * uninstall when TRAFFICSOURCES_KEEP_DATA is on). If the table is
     * absent this is a silent no-op, and any failure is caught so the
     * cleaner run itself can never crash on it.
     *
     * @return int rows deleted
     */
    private function purgeOrphanTsGuestSource(): int
    {
        try {
            // executeS, not getValue — SHOW statements reject the LIMIT 1
            // that getValue blindly appends.
            $exists = $this->db->executeS(
                'SHOW TABLES LIKE "' . _DB_PREFIX_ . 'ts_guest_source"'
            );
        } catch (\Throwable $e) {
            $this->log('ts_guest_source: table check failed — ' . $e->getMessage(), 'warning');
            return 0;
        }
        if (empty($exists)) {
            return 0;
        }

        $total = 0;
        try {
            while (true) {
                if ($this->budgetExceeded()) {
                    $this->partial = true;
                    $this->log('ts_guest_source: time budget hit after ' . $total . ' rows', 'warning');
                    break;
                }

                $rows = $this->db->executeS(
                    'SELECT ts.id_guest
                     FROM `' . _DB_PREFIX_ . 'ts_guest_source` ts
                     LEFT JOIN `' . _DB_PREFIX_ . 'guest` g ON g.id_guest = ts.id_guest
                     WHERE g.id_guest IS NULL
                     LIMIT ' . self::BATCH_SIZE
                );
                if (empty($rows)) {
                    break;
                }

                $ids = array_map(static function ($r) {
                    return (int) $r['id_guest'];
                }, $rows);

                if (!$this->db->execute(
                    'DELETE FROM `' . _DB_PREFIX_ . 'ts_guest_source`
                     WHERE id_guest IN (' . implode(',', $ids) . ')'
                )) {
                    $this->partial = true;
                    $this->log('ts_guest_source: DELETE failed — ' . $this->db->getMsgError(), 'error');
                    break;
                }
                $total += (int) $this->db->Affected_Rows();

                if (count($rows) < self::BATCH_SIZE) {
                    break;
                }
                usleep(self::BATCH_SLEEP_USEC);
            }
        } catch (\Throwable $e) {
            // Never let another module's table take the cleaner down.
            $this->partial = true;
            $this->log('ts_guest_source: threw — ' . $e->getMessage(), 'error');
            $this->tryReconnect();
        }

        if ($total > 0) {
            $this->log('ts_guest_source: deleted ' . $total . ' orphan rows');
        }
        return $total;
    }

    /**
     * Verify an index exists on $table.$column; create it when missing.
     * One-time DDL — can take a while on a big table, but every future
     * run depends on it. SHOW INDEX must go through executeS (getValue
     * would append LIMIT 1 and break the statement).
     */
    private function ensureIndex(string $table, string $column): void
    {
        try {
            $rows = $this->db->executeS('SHOW INDEX FROM `' . _DB_PREFIX_ . bqSQL($table) . '`');
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    if (isset($row['Column_name']) && $row['Column_name'] === $column) {
                        return;
                    }
                }
            }
            $this->log($table . '.' . $column . ' has no index — creating one (one-time DDL)', 'warning');
            $this->db->execute(
                'ALTER TABLE `' . _DB_PREFIX_ . bqSQL($table) . '`
                 ADD INDEX `' . bqSQL($column) . '` (`' . bqSQL($column) . '`)'
            );
            $this->log($table . '.' . $column . ' index created');
        } catch (\Throwable $e) {
            $this->log('index check/create ' . $table . '.' . $column . ' failed: ' . $e->getMessage(), 'warning');
        }
    }

    /**
     * After "MySQL server has gone away" the PDO link is dead — try to
     * re-establish it once so the remaining phases and the config writes
     * in runCleaner() can still complete.
     */
    private function tryReconnect(): void
    {
        try {
            $this->db->connect();
            $this->log('DB connection re-established');
        } catch (\Throwable $e) {
            $this->log('DB reconnect failed: ' . $e->getMessage(), 'error');
        }
    }

    /**
     * OPTIMIZE TABLE on the purged tables to hand freed pages back to the
     * filesystem. On InnoDB this maps to "recreate + analyze" — the
     * "Table does not support optimize" note in the result is NORMAL.
     * Can take a while on big tables; only called when the optimize
     * interval is due and the purge finished within budget.
     *
     * @return array<string,string> table => result message
     */
    private function optimizeTables(): array
    {
        $results = [];

        $tables = [
            'connections_source',
            'connections_page',
            'connections',
            'guest',
        ];

        foreach ($tables as $table) {
            $fullTableName = _DB_PREFIX_ . $table;
            $sql = 'OPTIMIZE TABLE `' . bqSQL($fullTableName) . '`';

            try {
                $success = $this->db->execute($sql);

                if ($success) {
                    $results[$table] = 'optimized successfully';
                } else {
                    $error = $this->db->getMsgError();
                    $results[$table] = $error !== ''
                        ? 'failed: ' . $error
                        : 'optimization failed';
                }
            } catch (\Throwable $e) {
                $results[$table] = 'failed: ' . $e->getMessage();
                // A killed OPTIMIZE usually takes the connection with it —
                // restore the link so the remaining tables get their turn.
                $this->tryReconnect();
            }

            $this->log(
                sprintf('optimize %s: %s', $table, $results[$table])
            );
        }

        return $results;
    }

    private function budgetExceeded(): bool
    {
        return (microtime(true) - $this->startTime) > $this->budget;
    }

    private function log($message, string $type = 'debug'): void
    {
        if ($this->logger) {
            call_user_func($this->logger, '[cleaner] ' . $message, $type);
        }
    }
}
