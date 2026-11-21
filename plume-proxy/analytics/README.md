# Analytics export

Daily copy of the production Analytics Engine datasets `plume_metrics` and `plume_events` into BigQuery (`plume_product`, EU), plus the reporting views in `views/`. Run by `.github/workflows/analytics-export.yml`; plain Node, no dependencies, Google side through the `bq` CLI.
`columns.mjs` is the slot mapping; it must match `src/metrics.ts` and `src/events.ts` (checked by `test/analytics/columns-contract.test.mjs`), and columns are append-only.
Tests: `npm test` in `plume-proxy/` (suites in `test/analytics/`). The SQL itself is checked with `node plume-proxy/analytics/load.mjs views --dry-run` in Cloud Shell or the workflow's `dry_run` input.
Setup, first run, Looker Studio and erasure requests: [`docs/analytics-setup.md`](../../docs/analytics-setup.md).
Nothing here is bundled into the Worker or the plugin zip.
