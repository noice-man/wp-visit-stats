# Online shadow laboratory (development only)

Use a fresh isolated WordPress clone; do not install on production. Legacy tables stay authoritative for all reads and writes. Requires InnoDB, TRIGGER and DDL privileges; trigger installation/removal takes metadata locks. No source tables are altered or dropped. No automatic worker or live cutover.

```sh
wp wpvs online-lab init --isolated-copy
wp wpvs online-lab backfill events --isolated-copy --limit=250
wp wpvs online-lab backfill goals --isolated-copy --limit=250
wp wpvs online-lab drain events --isolated-copy --limit=250
wp wpvs online-lab drain goals --isolated-copy --limit=250
wp wpvs online-lab status --isolated-copy
```

Repeat backfill until both done and drain until queues empty (new writes may refill them). Six AFTER triggers transactionally enqueue affected primary keys; update of the PK enqueues old and new IDs. Reconciliation locks source rows and, when draining, journal rows, replaces the shadow records, compares all fields, records both old and new local days as dirty, and acknowledges the journal in the same transaction. Source deletes remove shadow rows. Multiple edits coalesce to current row state; this is a state mirror, not an audit log. Backfill never acknowledges journal rows. A single worker is enforced by a DB advisory lock; concurrent source transactions may deadlock with a worker, so failures require bounded retry/backoff and must never be treated as success. Queue writes add production overhead; benchmark before considering deployment. DDL/TRUNCATE and missing/modified triggers are not captured as ordinary DML. No concurrent schema updates, TRUNCATE, or trigger edits allowed.

If init fails or you need to stop, run `wp wpvs online-lab abort --isolated-copy` to remove the lab's capture triggers; shadow tables and state remain for inspection, no automatic destructive reset. DDL initialization is not atomic. A queue of zero does not establish a safe cutover; final verification with writers quiesced is still required. Daily rollups can be rebuilt in bounded batches under the same worker lock. This does not enable live reporting. No raw-data retention or direct compact writes switched yet.

## Incremental rollups and quiesced verification

Run `wp wpvs online-lab rollup --isolated-copy --limit-days=7` after both backfills are complete and the queue is empty. The day rebuild and removal of its dirty marker are atomic. A pending queue conservatively invalidates all online rollup coverage; after draining, only affected days remain dirty. Empty dates not materialized still fall back. The readiness check is not a live atomic report snapshot. Run `wp wpvs online-lab verify events --isolated-copy --writers-stopped --cursor=0 --limit=1000` and repeat with the returned cursor until done; repeat for goals. This scans the union of source and target IDs, including unexpected shadow-only rows. Stop all writers throughout verification. No cutover or automatic scheduling is enabled.
