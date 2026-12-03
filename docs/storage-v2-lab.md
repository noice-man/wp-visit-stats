# Storage v2 laboratory — development only

Run **only on an isolated, frozen clone** of a WordPress database with the 1.1.2 schema. Stop tracking, imports, repair jobs, cleanup, and other writers on the clone first. Ensure space for both copies and take a backup. This is a staged experiment, not the production migration wizard. It never switches live reports or drops old data.

```sh
wp wpvs storage-lab init --frozen-copy
wp wpvs storage-lab copy events --frozen-copy --limit=2000
wp wpvs storage-lab copy goals --frozen-copy --limit=2000
wp wpvs storage-lab status --frozen-copy
```

Repeat each copy until done=true. Run only one command at a time. Then run verify for each kind with cursor=0 and advance to each returned cursor until done=true. The batch comparison checks every original field (including NULL versus empty keys), the original row ID and event UID, and rejects noncanonical hashes rather than silently changing them. Do not treat this as an online snapshot or allow writers on the clone. The max-id check cannot detect all concurrent changes. No public release/version bump. New tables are named wpvs_v2_*. If initialization fails, inspect the partial tables on the clone before trying again; no automatic destructive reset.

Next gates: run actual MariaDB/MySQL integration tests; compare report semantics including portable/legacy aliasing; benchmark index size and report queries; add online catchup, consistency checks, reversible cutover, retention and analytics export. Exact dictionary pair IDs are NOT canonical distinct identities, so reports must not count pair IDs directly as distinct visitors/sessions.
