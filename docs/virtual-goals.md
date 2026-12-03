# Virtual goals — 1.2 development branch

Virtual goals are saved predicates over the existing wpvs_goals rows, not new goal events. The original reports and transfer formats are unchanged. Configure them under Statistics → Virtual goals.

Examples:
* Start: contains `start`.
* Success: contains `succes` (includes both `succes` and `success`; intentionally broad).
* Download: contains `download`.
* More specific start: suffix `_start` AND not_contains `home_`.
* Case sensitive; underscores and dots in literal rules are not wildcards.

Up to six name predicates, joined with ALL/ANY. Optional source, counter and exact path restrictions are always AND-ed. One raw row is counted once per group. Distinct identities are computed over the matching union for each requested period. A raw event can match multiple virtual goals; the groups are not additive. Deleting a rule never removes events. Rules apply retrospectively to retained events.

This branch does not yet include regex, analytical ZIP export, sequence funnels, schema normalization, or backup/restore of rule definitions. Those remain part of the 1.2 plan. No schema changes and no release version bump.

Manual acceptance: create Start, select a date range with events, compare totals to a direct query with literal contains start and compare distinct visitors/sessions across both tools. Test overlap with ANY(contains start, suffix _start), filters, editing/deleting, and permissions/nonces. Test literal underscore and case sensitivity.
