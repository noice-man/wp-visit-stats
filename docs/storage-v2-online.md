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

If init fails or you need to stop, run `wp wpvs online-lab abort --isolated-copy` to remove the lab's capture triggers; shadow tables and state remain for inspection, no automatic destructive reset. DDL initialization is not atomic. A queue of zero does not establish a safe cutover; final verification with writers quiesced is still required. Daily rollup rebuild is not enabled in online mode: dirty-day markers are for the future incremental worker. No raw-data retention or direct compact writes switched yet.
