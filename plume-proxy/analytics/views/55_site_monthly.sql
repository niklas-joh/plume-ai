-- site_monthly: one row per site_key and month, joining plugin statistics (linked
-- installs only, through install_sites, R1) with managed-service statistics. Both
-- sides are aggregated first and then combined with a FULL OUTER JOIN on
-- (site_key, month), so neither side multiplies the other's rows.
-- Sites that turned off managed-service statistics (#1076) have plugin rows only;
-- installs without a heartbeat yet are absent; register-only sites are not counted as
-- managed. latest_tier counts pro_byok as a paid plan.
-- Counts are SUM(_sample_interval) and sums are weighted (R3).
-- Phase 3 adds revenue here (and a paid stage to funnel_daily).
-- requires: plume_product.events_unique
-- requires: plume_product.install_sites
-- requires: plume_product.proxy_requests
CREATE OR REPLACE VIEW `{{PROJECT}}.plume_product.site_monthly` AS
WITH plugin AS (
  SELECT
    s.site_key,
    DATE_TRUNC(e.event_date, MONTH) AS month,
    TRUE AS in_plugin,
    COUNT(DISTINCT e.install_id) AS installs,
    SUM(IF(e.event = 'ai_request', e._sample_interval, 0)) AS plugin_ai_requests,
    SUM(IF(e.event = 'ai_request' AND e.route = 'byok', e._sample_interval, 0)) AS byok_requests,
    SUM(IF(e.event = 'ai_request' AND e.route = 'byok' AND e.outcome = 'error', e._sample_interval, 0)) AS byok_failures,
    SUM(IF(e.event = 'ai_request' AND e.route = 'ollama', e._sample_interval, 0)) AS ollama_requests,
    SUM(IF(e.event = 'upgrade_click', e._sample_interval, 0)) AS upgrade_clicks,
    ARRAY_AGG(IF(e.event = 'heartbeat', e.tier, NULL) IGNORE NULLS ORDER BY e.event_at DESC LIMIT 1)[SAFE_OFFSET(0)] AS latest_tier
  FROM `{{PROJECT}}.plume_product.events_unique` AS e
  JOIN `{{PROJECT}}.plume_product.install_sites` AS s USING (install_id)
  WHERE e.schema_version >= 2
  GROUP BY 1, 2
),
managed AS (
  SELECT
    site_key,
    DATE_TRUNC(request_date, MONTH) AS month,
    TRUE AS in_managed,
    SUM(_sample_interval) AS managed_requests,
    SUM(IF(outcome != 'ok', _sample_interval, 0)) AS managed_errors,
    SUM(IFNULL(credits_charged, 0) * _sample_interval) AS credits_charged,
    SUM((IFNULL(input_tokens, 0) + IFNULL(output_tokens, 0)) * _sample_interval) AS managed_tokens
  FROM `{{PROJECT}}.plume_product.proxy_requests`
  WHERE site_key IS NOT NULL
    AND event = 'chat'
  GROUP BY 1, 2
)
SELECT
  site_key,
  month,
  p.installs,
  p.plugin_ai_requests,
  p.byok_requests,
  p.byok_failures,
  p.ollama_requests,
  p.upgrade_clicks,
  p.latest_tier,
  m.managed_requests,
  m.managed_errors,
  m.credits_charged,
  m.managed_tokens,
  IFNULL(p.in_plugin, FALSE) AS has_plugin_statistics,
  IFNULL(m.in_managed, FALSE) AS has_managed_statistics,
  -- Phase 3: replace with a LEFT JOIN on plume_product.revenue (Lemon Squeezy webhook, keyed by site_key).
  CAST(NULL AS NUMERIC) AS revenue,
  CAST(NULL AS STRING) AS revenue_currency,
  CAST(NULL AS INT64) AS orders
FROM plugin AS p
FULL OUTER JOIN managed AS m USING (site_key, month)
