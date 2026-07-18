# AK Database Cleaner (a_dbcleaner)

Scheduled retention cleanup for the PrestaShop stats tables that grow forever
and are never cleaned by core.

## What it does per run

1. Finds the highest `id_connections` older than the retention window
   (default **90 days**), then batch-deletes by primary-key range
   (10 000 rows per DELETE, short locks, safe on a live shop):
   - `ps_connections_source` (children first)
   - `ps_connections_page` (legacy rows — page-view saving is disabled shop-side)
   - `ps_connections`
2. Deletes **orphan** `ps_guest` rows: `id_customer = 0`, no remaining
   connection, no cart. Guests linked to a customer or any cart (⇒ every guest
   that ever ordered) are never touched — order attribution is already frozen
   into `ps_order_source` at order time.
3. GC of `ps_ts_guest_source` (trafficsources' per-guest attribution rows):
   deletes rows whose guest no longer exists — unreachable by attribution,
   which always resolves a live guest id. Guarded by a table-existence check,
   so it silently no-ops when trafficsources was never installed, and keeps
   working when trafficsources was uninstalled with KEEP_DATA on.
4. When the OPTIMIZE interval (default **90 days**) is due and the purge
   finished within its 240 s time budget: `OPTIMIZE TABLE` on the four tables
   to return freed pages to the filesystem. InnoDB answering
   "Table does not support optimize, doing recreate + analyze instead" is normal.

If the time budget is hit, the run stops cleanly, reports **PARTIAL**, and can
be finished immediately with `&force=1`.

## Setup

1. Install the module, open its configuration page.
2. Copy the cron URL / crontab line shown there. The module **self-throttles**
   to the configured frequency (default 30 days), so a daily or weekly server
   cron is also safe — early hits return "Skipped".
3. "Run cleanup now" button on the config page runs it immediately (bypasses
   the throttle).

## Config

| Key | Default | Notes |
|---|---|---|
| Retention days | 90 | Hard minimum 30. Keep **≥ 90 while trafficsources is installed** — its reports and order-time fallback read `connections_source` 90 days back. |
| Frequency days | 30 | Minimum days between effective runs. |
| Optimize days | 90 | 0 = never. |
| Logs on | off | SafeLogger toggle (`A_DBCLEANER_LOGS_ON`). |

Cron endpoint: `index.php?fc=module&module=a_dbcleaner&controller=cron&token=…[&force=1]`
(token generated at install, shown on the config page).

Future tasks: see [BACKLOG.md](BACKLOG.md).
