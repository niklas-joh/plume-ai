# Analytics export: owner setup and runbook

This sets up the daily copy of Plume's production usage statistics from Cloudflare
Analytics Engine (`plume_metrics` for the managed service, `plume_events` for opt-in plugin
usage) into BigQuery, in the dataset `plume_product` (EU) of the Google Cloud project
`gen-lang-client-0450123411`. A scheduled GitHub Actions workflow
(`.github/workflows/analytics-export.yml`) does the copy every day at 03:41 UTC and keeps the
reporting views up to date; Looker Studio reads those views. The dev datasets
(`plume_metrics_dev`, `plume_events_dev`) are never copied.

Code: `plume-proxy/analytics/`. Nothing here runs inside WordPress or the Worker.

## 1. What it stores and what it costs

- Each table is partitioned by the day Plume received the data. Partitions expire after
  **730 days (2 years)**, counted from that day, matching the readme. The workflow sets
  and checks this expiration on every run.
- Analytics Engine itself keeps data for about three months, so a day can only be copied
  (or copied again) within that window.
- Cost: BigQuery's free tier covers 10 GB of storage and 1 TB of queries a month, and load
  jobs are free. Plume's volumes are far below both. The project must still have billing
  enabled (step 0), because a project without billing (the BigQuery sandbox) deletes
  tables after 60 days and does not allow `DELETE`.

## 2. Google Cloud (run in Cloud Shell)

Open Cloud Shell from the Google Cloud console (the terminal icon, top right) and paste
these blocks in order. Each block can be run again safely, except where noted.

```bash
PROJECT_ID=gen-lang-client-0450123411
PROJECT_NUMBER=$(gcloud projects describe "$PROJECT_ID" --format='value(projectNumber)')
REPO=niklas-joh/plume-ai
REPO_ID=1191629925   # check: curl -s https://api.github.com/repos/niklas-joh/plume-ai | grep '"id"' | head -1
SA_NAME=plume-analytics-export
SA_EMAIL="$SA_NAME@$PROJECT_ID.iam.gserviceaccount.com"
gcloud config set project "$PROJECT_ID"
```

### Step 0: billing check

```bash
gcloud billing projects describe "$PROJECT_ID" --format='value(billingEnabled)'
```

This must print `True`. If it prints `False` or nothing, link a billing account to the
project first (Billing, Account management) and run it again. Do not continue until it
prints `True`.

### Step 1: APIs

```bash
gcloud services enable bigquery.googleapis.com iam.googleapis.com iamcredentials.googleapis.com sts.googleapis.com --project "$PROJECT_ID"
```

### Step 2: dataset (once)

```bash
bq --location=EU mk --dataset --max_time_travel_hours=48 \
  --description "Plume product analytics (daily copy from Cloudflare Analytics Engine)" \
  "$PROJECT_ID:plume_product"

# Must print nothing: the dataset must have no default table expiration.
bq show --format=prettyjson "$PROJECT_ID:plume_product" | grep -i defaultTableExpirationMs
```

48 hours is the shortest time travel window BigQuery allows, so deleted rows (section 8)
disappear sooner. The workflow creates the two tables itself on its first real run.

### Step 3: service account (once)

```bash
gcloud iam service-accounts create "$SA_NAME" --project "$PROJECT_ID" \
  --display-name "Plume analytics export (GitHub Actions)"
```

### Step 4: BigQuery roles

The service account may run jobs in the project, edit `plume_product`, and read the
metadata of the GA4 and Search Console datasets so that the acquisition views can be
created.

```bash
gcloud projects add-iam-policy-binding "$PROJECT_ID" --member "serviceAccount:$SA_EMAIL" --role roles/bigquery.jobUser --condition None
bq query --location=EU --use_legacy_sql=false "GRANT \`roles/bigquery.dataEditor\` ON SCHEMA \`$PROJECT_ID.plume_product\` TO 'serviceAccount:$SA_EMAIL'"
bq query --location=EU --use_legacy_sql=false "GRANT \`roles/bigquery.metadataViewer\` ON SCHEMA \`$PROJECT_ID.analytics_534483561\` TO 'serviceAccount:$SA_EMAIL'"
bq query --location=EU --use_legacy_sql=false "GRANT \`roles/bigquery.metadataViewer\` ON SCHEMA \`$PROJECT_ID.searchconsole\` TO 'serviceAccount:$SA_EMAIL'"
```

**Fallback:** if the first dry run (section 5) fails on `acquisition_sources` or
`acquisition` with a permission error, metadata access is not enough. Grant read access
instead:

```bash
bq query --location=EU --use_legacy_sql=false "GRANT \`roles/bigquery.dataViewer\` ON SCHEMA \`$PROJECT_ID.analytics_534483561\` TO 'serviceAccount:$SA_EMAIL'"
bq query --location=EU --use_legacy_sql=false "GRANT \`roles/bigquery.dataViewer\` ON SCHEMA \`$PROJECT_ID.searchconsole\` TO 'serviceAccount:$SA_EMAIL'"
```

### Step 5: Workload Identity pool and GitHub provider

GitHub signs in to Google without a stored key. The provider only accepts sign-in tokens
from this repository, its `main` branch, this one workflow file, the `analytics`
environment and a scheduled or manual run.

```bash
# Create the pool only if it does not exist yet.
gcloud iam workload-identity-pools describe github --location global --project "$PROJECT_ID" >/dev/null 2>&1 \
  || gcloud iam workload-identity-pools create github --location global --project "$PROJECT_ID" --display-name "GitHub Actions"

gcloud iam workload-identity-pools providers create-oidc plume-ai \
  --project "$PROJECT_ID" --location global --workload-identity-pool github \
  --display-name "plume-ai analytics export" \
  --issuer-uri "https://token.actions.githubusercontent.com" \
  --attribute-mapping "google.subject=assertion.sub,attribute.repository=assertion.repository,attribute.repository_id=assertion.repository_id,attribute.ref=assertion.ref,attribute.workflow_ref=assertion.workflow_ref" \
  --attribute-condition "assertion.repository_id == '$REPO_ID' && assertion.ref == 'refs/heads/main' && assertion.workflow_ref == '$REPO/.github/workflows/analytics-export.yml@refs/heads/main' && assertion.event_name in ['schedule', 'workflow_dispatch'] && assertion.environment == 'analytics'"
```

The provider `create-oidc` command fails if the provider already exists; that is fine.

Why these checks:

- `repository_id` is the numeric ID. It survives a rename and cannot be taken over by
  someone who later creates a repository with the same name.
- `workflow_ref` and `ref`: other workflows in this repository (including the Claude
  workflows) can also request GitHub sign-in tokens. This condition lets only the
  analytics workflow on `main` in.
- `event_name` and `environment`: only scheduled and manual runs, and only jobs that use
  the protected `analytics` environment.

If the repository or the workflow file is ever renamed, update the condition (same text,
new names):

```bash
gcloud iam workload-identity-pools providers update-oidc plume-ai --project "$PROJECT_ID" \
  --location global --workload-identity-pool github --attribute-condition "..."
```

### Step 6: let that identity act as the service account

```bash
gcloud iam service-accounts add-iam-policy-binding "$SA_EMAIL" --project "$PROJECT_ID" \
  --role roles/iam.workloadIdentityUser \
  --member "principalSet://iam.googleapis.com/projects/$PROJECT_NUMBER/locations/global/workloadIdentityPools/github/attribute.repository_id/$REPO_ID"
```

### Step 7: values for GitHub

```bash
echo "GCP_WORKLOAD_IDENTITY_PROVIDER = projects/$PROJECT_NUMBER/locations/global/workloadIdentityPools/github/providers/plume-ai"
echo "GCP_SERVICE_ACCOUNT = $SA_EMAIL"
```

Notes:

- Search Console: the `acquisition` view is skipped (with a warning) until Google writes
  the first `searchdata_site_impression` table, then starts working by itself.
- Looker Studio and your own queries need nothing extra: your own account already has
  access to all three datasets.

## 3. Cloudflare token (read only)

1. Cloudflare dashboard, your profile, **API Tokens**, **Create Token**, **Create Custom Token**.
2. Name: `plume analytics export (read only)`.
3. Permissions: **Account**, **Account Analytics**, **Read**. Nothing else. (Do not reuse
   the existing `CLOUDFLARE_API_TOKEN`, which can deploy the Worker.)
4. Account resources: Include, the Plume account only.
5. No IP filtering (GitHub runners have changing addresses). Optional expiry: if you set
   one, add a calendar reminder to renew it.
6. Create, and copy the token once.
7. Account ID: Workers and Pages overview page, right-hand side, **Account ID**.
8. Optional check, on your own computer:

   ```bash
   ACCOUNT_ID=...; TOKEN=...
   curl -s -X POST "https://api.cloudflare.com/client/v4/accounts/$ACCOUNT_ID/analytics_engine/sql" \
     -H "Authorization: Bearer $TOKEN" --data "SHOW TABLES"
   # should list plume_metrics and plume_events

   curl -s -X POST "https://api.cloudflare.com/client/v4/accounts/$ACCOUNT_ID/analytics_engine/sql" \
     -H "Authorization: Bearer $TOKEN" \
     --data "SELECT SUM(_sample_interval) AS n FROM plume_metrics WHERE timestamp >= toDateTime($(( $(date -u +%s) - 86400 ))) FORMAT JSONEachRow"
   # should print one line such as {"n":42}
   ```

   If the second command returns an error about `toDateTime`, the export must use the
   string time form: set the environment variable `ANALYTICS_AE_TIME_BOUNDS` to `string`
   (section 4).

## 4. GitHub

1. Settings, Environments, **New environment** `analytics`. Deployment branches and tags:
   **Selected branches and tags**, add `main`. No required reviewers (they would block the
   schedule).
2. In that environment:

   | Name | Kind | Value |
   |---|---|---|
   | `CLOUDFLARE_ANALYTICS_TOKEN` | Secret | The read-only token from section 3 |
   | `CLOUDFLARE_ACCOUNT_ID` | Variable | The Cloudflare account ID |
   | `GCP_WORKLOAD_IDENTITY_PROVIDER` | Variable | From step 7 |
   | `GCP_SERVICE_ACCOUNT` | Variable | From step 7 |
   | `ANALYTICS_EARLIEST_DATE` | Variable (**required**) | `YYYY-MM-DD`: the publication date of the plugin release that contains the "linked statistics, kept for up to 2 years" readme text. Days before it are never copied, so statistics collected under the older "up to 90 days" wording are not kept long term. Still valid: plugin events from releases after NEXT_VERSION carry no site address. |
   | `ANALYTICS_AE_TIME_BOUNDS` | Variable (optional) | `string` only if section 3 step 8 showed that the integer form fails |

   The provider and service account are variables, not secrets: they are not credentials
   (the attribute condition is the security boundary) and keeping them visible makes
   failed sign-in logs readable.
3. Settings, Secrets and variables, Actions, **Variables** tab (repository level, not the
   environment): `ANALYTICS_EXPORT_ENABLED` = `true`. Set this only after the release with
   the new readme text is published. Set it to `false` at any time to stop the copy (the
   data already in BigQuery stays).

## 5. First run and checks

1. Actions, **Analytics export**, **Run workflow** on `main` with **dry_run** ticked. On a
   fresh dataset this checks Google sign-in, the Cloudflare token and the SQL, and prints
   the row counts per day that a real run would copy. It creates nothing: the table check
   reports that the tables do not exist yet, and the views that read `plume_product` are
   skipped with a notice until the first real run (only `acquisition_sources` is
   validated now, and `acquisition` is skipped until Search Console data exists).
2. Run again without **dry_run**. The first real run creates the tables and copies
   everything from `ANALYTICS_EARLIEST_DATE` (at most 90 days back), then creates the
   views. If it fails half way, the next run still counts as a first run until a table
   holds rows.
3. In the BigQuery console, compare one day:

   ```sql
   SELECT request_date, SUM(_sample_interval) AS requests
   FROM `gen-lang-client-0450123411.plume_product.proxy_requests`
   GROUP BY 1 ORDER BY 1 DESC
   ```

   with the same day on the Cloudflare SQL API (section 3 step 8 style):
   `SELECT SUM(_sample_interval) FROM plume_metrics WHERE timestamp >= toDateTime(<day start>) AND timestamp < toDateTime(<day end>)`.
4. Re-run one day by dispatch (`date` = that day, `backfill_days` = `1`) and check the
   counts are unchanged. Each day is replaced as a whole, so re-running is safe.

Daily runs re-copy the last three complete days, so up to two missed runs need no action.
GitHub may pause scheduled workflows in a repository without activity for 60 days; if
that happens, re-enable the workflow on the Actions page and dispatch a backfill.

### When a run fails

A failed run is the alert: GitHub emails it to whoever last changed the schedule line.
The repository is public, so run logs are public too. They therefore show row counts
only, and a failed `bq` command shows only its target, exit code and job ID. To see the
error, open Cloud Shell and run `bq show -j <job id>`, or clone the repository and run
the same command with `ANALYTICS_BQ_VERBOSE=1`, for example:

```bash
git clone https://github.com/niklas-joh/plume-ai.git && cd plume-ai
GCP_PROJECT=gen-lang-client-0450123411 ANALYTICS_BQ_VERBOSE=1 node plume-proxy/analytics/load.mjs views --dry-run
```

Never set `ANALYTICS_BQ_VERBOSE` in the workflow: BigQuery errors can quote site addresses.

Note that the daily row counts in the public logs and step summaries show Plume's usage
volumes. If that is not acceptable, say so and the logs can be reduced to totals.

### Copying an older day again

A day older than 7 days is never replaced by a copy with fewer rows (this protects
history if Analytics Engine has already expired part of it). To replace it anyway, delete
the partition, then dispatch that day:

```bash
bq rm -f 'gen-lang-client-0450123411:plume_product.events$YYYYMMDD'          # or proxy_requests$YYYYMMDD
```

Then run the workflow with `date` = that day and `backfill_days` = `1`.

## 6. Looker Studio

1. lookerstudio.google.com, **Create**, **Report**, **BigQuery**, project
   `gen-lang-client-0450123411`, dataset `plume_product`, pick a view. Repeat
   **Add data** for each view you need.
2. Suggested pages:
   - Funnel: `funnel_daily`, table by `first_seen_date` and `onboarding_route`.
   - Retention: `retention_cohorts`, pivot table `cohort_week` by `week_number`, metric
     `active_installs`.
   - Own-key failures: `byok_failures`, bar chart by `error_code`, filter `route` = `byok`.
   - Features: `feature_usage`.
   - Value: `feature_value`, filter on `source`; never add the two sources together.
   - Sites: `site_monthly`, table by `site_key`. Managed-service figures only: plugin
     events carry no site address, so the plugin columns are empty (the revenue columns
     stay empty until Phase 3).
   - Acquisition: `acquisition` and `acquisition_sources`.
3. Put these caveats on the pages:
   - Recent days fill in over the following days (plugin events arrive late).
   - Install counts are not additive across days or rows.
   - Managed-service figures leave out sites that turned their statistics off.

## 7. Views

| View | Grain | Notes |
|---|---|---|
| `events_unique` | event | Plugin events with resent batches removed. All other plugin views read this. |
| `install_sites` | install | Deprecated and empty (0 rows, typed columns kept): plugin events carry no site address since NEXT_VERSION, so no install is linked to a site. To be dropped once the daily report no longer reads it. |
| `funnel_daily` | first seen day, onboarding route | Distinct installs per stage. |
| `feature_usage` | day, feature, provider, route, model, version, surface | Weighted request, token and latency figures. `surface` is the plugin screen (NULL for older plugins); editor use is `surface` starting with `editor_`. |
| `byok_failures` | day, route, provider, model, outcome, error | All own-key and Ollama requests, so rates have a denominator. |
| `retention_cohorts` | cohort week, week number | Active installs per week after activation. |
| `feature_value` | month, source, feature | Two sources stacked; never add them together. |
| `site_monthly` | site, month | Managed-service figures per site only; the plugin columns are NULL and `has_plugin_statistics` is FALSE. Revenue placeholder for Phase 3. |
| `acquisition_sources` | day, channel, source, medium, campaign | wpaimind.com traffic (GA4). |
| `acquisition` | day | Website traffic next to Google Search results. |

## 8. Deleting one site's statistics (erasure requests)

Plume honours deletion requests manually. Find the site key first (the normalised site
address as stored, for example `example.com` or `example.com/blog`):

```sql
SELECT DISTINCT site_key FROM `gen-lang-client-0450123411.plume_product.proxy_requests` WHERE site_key LIKE '%example%';
```

Then run this in the BigQuery console (location EU), with the site key replaced:

```sql
DECLARE k STRING DEFAULT 'example.com';
CREATE TEMP TABLE ids AS
  SELECT DISTINCT install_id FROM `gen-lang-client-0450123411.plume_product.events`
  WHERE event = 'heartbeat' AND site_key = k;
DELETE FROM `gen-lang-client-0450123411.plume_product.events` WHERE install_id IN (SELECT install_id FROM ids);
DELETE FROM `gen-lang-client-0450123411.plume_product.proxy_requests` WHERE site_key = k;
```

This removes every install that ever reported that site key, with all its events, and
all managed-service rows of the site. The heartbeat lookup only finds plugin rows from
before NEXT_VERSION: newer plugin events carry no site address and can only be found by
install ID (for example when the site owner sends it), then deleted with
`WHERE install_id = '<id>'`.

Caveats:

- Analytics Engine rows cannot be deleted; they expire there after about three months.
  Any copy of a day that Analytics Engine still holds puts that site's rows back: the
  daily three-day re-copy, and any manual backfill in the following three months (the
  never-shrink guard only stops a copy from making a day smaller, not larger). So run the
  statements again after three months, and do not dispatch backfills of earlier days in
  between.
- Deleted rows stay recoverable in BigQuery for the time travel window (48 hours on this
  dataset, set in step 2) plus 7 days of fail-safe, then they are gone for good.
- Anyone given access to `plume_product` sees site addresses. These now come only from
  `proxy_requests` (and plugin rows from before NEXT_VERSION). If the dataset is ever
  shared, share only aggregate views through authorised views.

## 9. Stopping

Set the repository variable `ANALYTICS_EXPORT_ENABLED` to `false`. Data already in
BigQuery stays until its partitions expire (730 days) or you delete the dataset. Nothing
in the plugin or the Worker depends on this workflow.
