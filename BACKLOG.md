# a_dbcleaner — function backlog

Tasks the cleaner could take on later. Current scope (v1.0.0): retention purge of
`connections_source` / `connections_page` / `connections` / orphan `guest` rows +
periodic `OPTIMIZE TABLE`.

## Candidates, roughly by value

### 1. `statssearch` — aggregate then purge
One row per FO search query. Aggregate rows older than retention into a small
summary table (`date`, `keyword`, `searches`, `avg_results`) with
`INSERT … SELECT … GROUP BY DATE(date_add), keyword`, then batch-delete the raw
rows. Keeps "best search keywords" trends forever at negligible size.

### 2. `ps_customer_session` / `ps_employee_session` (PS 8)
Never auto-pruned by core. Delete rows older than the session lifetime
(PS_COOKIE_LIFETIME_FO / _BO, in hours). Low risk — expired sessions are dead weight.

### 3. `ps_pagenotfound`
404 log, one row per hit, grows with bot noise. Same retention window as
connections is fine. (Optionally aggregate top-N URLs per month first.)

### 4. `ps_log`
BO PrestaShopLogger rows. Retention 180d, or respect the severity setting
(keep errors longer than debug/info).

### 5. Abandoned carts — `ps_cart` + `ps_cart_product`
Delete carts older than ~12 months that have NO order
(`id_cart NOT IN (SELECT id_cart FROM ps_orders)`) and belong to no customer
(id_customer = 0), children (`cart_product`, `cart_cart_rule`) first.
CAUTION: orders reference their cart forever — the no-order guard is mandatory.
Doing this BEFORE the guest purge would let more orphan guests qualify.

### 6. `ps_ts_guest_source` orphan prune — DONE (2026-07-18)
Implemented in the cleaner as generic referential-integrity GC: rows whose
guest no longer exists are unreachable (attribution always resolves a live
guest id), so no attribution semantics were needed. Guarded by table-existence
check — no-ops without trafficsources, survives its KEEP_DATA uninstall.

### 7. `ps_mail`
Sent-mail log (only if PS_LOG_EMAILS enabled). Simple date retention.

### 8. Old stats date-ranges — `ps_page_viewed` / `ps_date_range`
Already aggregated by core; grows slowly. Only worth trimming beyond N years.
Low priority.

### 9. Expired `ps_specific_price`
Rows with `to < NOW()` and `to != '0000-00-00 00:00:00'`. Purely expired promos.
Verify no module reads history first.

### 10. Extend OPTIMIZE to other tables
Currently only the four purged tables. Could add cart/statssearch etc. once
those purges exist.

## Infrastructure ideas
- E-mail alert on failed/partial runs (SafeLogger v1.2.0 alert path).
- BO tab with run-history table (one row per run, JSON report) instead of the
  single LAST_REPORT config value.
- Per-task enable/disable switches in config once more than ~3 tasks exist.
- Dry-run mode: report row counts that WOULD be deleted, delete nothing.
