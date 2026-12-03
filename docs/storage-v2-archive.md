# Cold archive laboratory — non-destructive first stage

Explicit compact test mode, PHP zlib. Stop ALL writers (cron, imports, tracking, direct SQL) while making, comparing or restoring an archive. Use an existing chmod 0700 directory outside every served web root; operator must verify hosting aliases and protect backups. Gzip is compression, not encryption. It contains pseudonymous identifiers; do not send raw cold archives to AI.

wp wpvs archive-lab set-policy --mode=archive --days=90 --isolated-copy
wp wpvs archive-lab create --day=2026-11-01 --dir=/private/wpvs --isolated-copy --writers-stopped
wp wpvs archive-lab verify --file=/private/wpvs/ACTUAL_FILENAME.ndjson.gz --against-source --isolated-copy --writers-stopped
wp wpvs archive-lab restore --file=/private/wpvs/ACTUAL_FILENAME.ndjson.gz --isolated-copy --writers-stopped

Retention modes: rolling (7–3650 days, ordinary raw deletion, uses WordPress local day); keep (no automatic deletion); archive (no automatic deletion until explicit archival purge protocol is implemented). No setting means the previous cleanup behavior. These are isolated compact-mode options, not production settings. No automatic archive creation or raw removal after archive. Policy is explicit per test installation.

Each file stores header, exact daily summary (views/goals hits, visitors, sessions, with legacy COALESCE semantics), all original row fields and original row ID, then counts and SHA256 over exact header/record bytes. Read-back compares every row and summary to source, then publishes a private file. Integrity checksum detects damage, not malicious replacement; keep a separately trusted digest. Archives are not the standard NDJSON transfer format. Daily uniques are not additive across days. File summary is a point-in-time historical snapshot, not automatically joined into dashboard. Restore is additive by stable UID, with new local IDs; conflicts fail rather than overwrite, already committed rows stay, retry is idempotent. Noncanonical or null UID cannot be restored by direct writer, but raw archived fields are preserved. Restore requires a stable trusted file throughout; no concurrent edits. No cold-aware historical reporting implemented yet.

## Standalone direct-lab dictionary GC

Run with all writers stopped and pending identity links drained: `wp wpvs archive-lab gc --dictionary=visitors --cursor=0 --limit=100 --isolated-copy --writers-stopped`. Dry run by default; add `--delete` for actual deletion, repeat with returned cursor. Supported dictionaries: visitors, sessions, pages, sources, agents, names. Checks facts and materialized rollup references; refuses online or cutover state. Scans at most the selected number of dictionary IDs, but fact-reference queries without a leading FK index may still be expensive. Does not compact physical InnoDB files. Not scheduled or enabled on production.
