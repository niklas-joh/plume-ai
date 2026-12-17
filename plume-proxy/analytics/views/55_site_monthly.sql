-- site_monthly: one row per site_key and month from managed-service statistics only.
-- Plugin events carry no site address since NEXT_VERSION and are never joined per site
-- (R1), so the plugin columns are deprecated NULLs with their old types (installs is
-- INT64; the request and click sums were weighted by the FLOAT64 _sample_interval),
-- has_plugin_statistics is FALSE, and they are kept only so the daily report keeps
-- compiling.
-- Sites that turned off managed-service statistics (#1076) are absent; register-only
-- sites are not counted as managed.
-- Counts are SUM(_sample_interval) and sums are weighted (R3).
-- Background lane rows (lane = 'background') are left out of every managed column, so
-- credits, tokens and errors keep meaning the interactive allowance; read them from
-- plume_product.proxy_requests by lane.
-- Phase 3 adds revenue here (and a paid stage to funnel_daily).
-- requires: plume_product.proxy_requests
CREATE OR REPLACE VIEW `{{PROJECT}}.plume_product.site_monthly` AS
WITH managed AS (
  SELECT
    site_key,
    DATE_TRUNC(request_date, MONTH) AS month,
    SUM(_sample_interval) AS managed_requests,
    SUM(IF(outcome != 'ok', _sample_interval, 0)) AS managed_errors,
    SUM(IFNULL(credits_charged, 0) * _sample_interval) AS credits_charged,
    SUM((IFNULL(input_tokens, 0) + IFNULL(output_tokens, 0)) * _sample_interval) AS managed_tokens
  FROM `{{PROJECT}}.plume_product.proxy_requests`
  WHERE site_key IS NOT NULL
    AND event = 'chat'
    AND IFNULL(lane, '') = ''
  GROUP BY 1, 2
)
SELECT
  site_key,
  month,
  CAST(NULL AS INT64) AS installs,
  CAST(NULL AS FLOAT64) AS plugin_ai_requests,
  CAST(NULL AS FLOAT64) AS byok_requests,
  CAST(NULL AS FLOAT64) AS byok_failures,
  CAST(NULL AS FLOAT64) AS ollama_requests,
  CAST(NULL AS FLOAT64) AS upgrade_clicks,
  CAST(NULL AS STRING) AS latest_tier,
  managed_requests,
  managed_errors,
  credits_charged,
  managed_tokens,
  FALSE AS has_plugin_statistics,
  TRUE AS has_managed_statistics,
  -- Phase 3: replace with a LEFT JOIN on plume_product.revenue (Freemius webhook, keyed by site_key).
  CAST(NULL AS NUMERIC) AS revenue,
  CAST(NULL AS STRING) AS revenue_currency,
  CAST(NULL AS INT64) AS orders
FROM managed
