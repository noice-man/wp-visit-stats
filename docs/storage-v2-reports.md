# Compact read layer — frozen clone only

The compact reporting service reads shadow tables. It does not change the production dashboard, write path, cleanup or imports.

After copying and full verification of both event types on an isolated, frozen clone:

```sh
wp wpvs storage-lab benchmark --frozen-copy --from=2026-10-11 --to=2026-12-03
```

The command compares summary, daily, pages, raw goals, traffic, recent, four breakdowns, each configured virtual goal (total, daily, matching names) and each saved funnel. Both sides use deterministic tie ordering and a binary-min representative for collation-equivalent labels; the original dashboard did not specify all ties. Raw reports preserve COALESCE(key,hash), virtual reports preserve COALESCE(NULLIF(key,''),hash). Compact reports compare binary identities, not dictionary pair IDs. Virtual name predicates are evaluated in the name dictionary. Attribution uses the first recorded hit in the selected range, by UTC timestamp then original ID.

The benchmark reports equality and separate query wall times, not raw data. It is not a full integrity verification or a reliable performance SLA: repeat with multiple date ranges and note cache warmth. It requires the legacy schema for text collation metadata and the verified shadow data. Do not use on a live or concurrently modified source.

Still pending: precomputed rollups, exact unique sets at arbitrary date ranges, production writer/import/retention, online migration catch-up, cutover/rollback and full-scale MySQL benchmarking.

## Prepared daily facts

After verifying a frozen clone, run `wp wpvs storage-lab rollup --frozen-copy --from=2026-10-11 --to=2026-12-03 --limit-days=7`. Repeat with the returned `next_from` until `done=true`. Each day is transactionally replaced. Summary includes explicit zero-activity coverage markers; partial coverage falls back to raw compact queries. The benchmark adds rollup timings and equality checks when every requested day is ready. Daily facts accelerate daily trends, goal ranking, device/browser/referrer/UTM breakdowns, and first-hit traffic attribution. Overall distincts, goal distincts, and virtual/funnel reports still query compact event rows. The daily session facts keep effective identity and first timestamp/ID, not just counts, so cross-day deduplication remains exact. Live invalidation and refresh are not implemented. Do not use this on a changing dataset.

## Empty dates and snapshot reuse

Missing day_summary rows no longer invalidate a range if indexed distinct-date checks prove that neither event nor goal facts exist on uncovered dates. Dirty-day and online queue guards remain unchanged; a missing populated or goal-only day still forces raw fallback. A missing single empty day returns exact zero. Within one adapter snapshot the reader (including collation metadata and range coverage) is reused; discarded on commit/rollback. Do not retain readers outside their snapshot. No additional persistent tables.
