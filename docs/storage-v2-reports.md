# Compact read layer — frozen clone only

The compact reporting service reads shadow tables. It does not change the production dashboard, write path, cleanup or imports.

After copying and full verification of both event types on an isolated, frozen clone:

```sh
wp wpvs storage-lab benchmark --frozen-copy --from=2026-10-11 --to=2026-12-03
```

The command compares summary, daily, pages, raw goals, traffic, recent, four breakdowns, each configured virtual goal (total, daily, matching names) and each saved funnel. Both sides use deterministic tie ordering and a binary-min representative for collation-equivalent labels; the original dashboard did not specify all ties. Raw reports preserve COALESCE(key,hash), virtual reports preserve COALESCE(NULLIF(key,''),hash). Compact reports compare binary identities, not dictionary pair IDs. Virtual name predicates are evaluated in the name dictionary. Attribution uses the first recorded hit in the selected range, by UTC timestamp then original ID.

The benchmark reports equality and separate query wall times, not raw data. It is not a full integrity verification or a reliable performance SLA: repeat with multiple date ranges and note cache warmth. It requires the legacy schema for text collation metadata and the verified shadow data. Do not use on a live or concurrently modified source.

Still pending: precomputed rollups, exact unique sets at arbitrary date ranges, production writer/import/retention, online migration catch-up, cutover/rollback and full-scale MySQL benchmarking.
