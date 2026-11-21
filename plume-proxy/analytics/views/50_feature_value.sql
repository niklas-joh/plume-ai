-- feature_value: product-level value per month and feature, from two separate
-- aggregates stacked with UNION ALL and told apart by the source column. It covers all
-- installs, including those without a heartbeat yet, so it deliberately does not go
-- through install_sites and contains no join. Per-site value is site_monthly.
-- NEVER add the two sources together: a managed-service request appears in both (the
-- plugin's ai_request with route = proxy, and the proxy's own chat row). Plugin token
-- totals therefore overlap the managed-service totals.
-- Managed-service figures leave out sites that turned statistics off (#1076), so
-- requests and credits there are a lower bound.
-- Counts are SUM(_sample_interval) and sums are weighted (R3).
-- requires: plume_product.events_unique
-- requires: plume_product.proxy_requests
CREATE OR REPLACE VIEW `{{PROJECT}}.plume_product.feature_value` AS
SELECT
  DATE_TRUNC(event_date, MONTH) AS month,
  'plugin_events' AS source,
  IFNULL(feature, 'unknown') AS feature,
  SUM(_sample_interval) AS requests,
  SUM(IF(outcome = 'ok', _sample_interval, 0)) AS ok_requests,
  COUNT(DISTINCT install_id) AS installs_or_sites,
  COUNT(DISTINCT turn_id) AS turns,
  SUM((IFNULL(input_tokens, 0) + IFNULL(output_tokens, 0)) * _sample_interval) AS tokens,
  CAST(NULL AS FLOAT64) AS credits_charged,
  CAST(NULL AS NUMERIC) AS revenue  -- phase 3 (Lemon Squeezy)
FROM `{{PROJECT}}.plume_product.events_unique`
WHERE event = 'ai_request'
GROUP BY 1, 2, 3
UNION ALL
SELECT
  DATE_TRUNC(request_date, MONTH),
  'managed_service',
  IFNULL(feature, 'unknown'),
  SUM(_sample_interval),
  SUM(IF(outcome = 'ok', _sample_interval, 0)),
  COUNT(DISTINCT site_key),
  CAST(NULL AS INT64),
  SUM((IFNULL(input_tokens, 0) + IFNULL(output_tokens, 0)) * _sample_interval),
  SUM(IFNULL(credits_charged, 0) * _sample_interval),
  CAST(NULL AS NUMERIC)
FROM `{{PROJECT}}.plume_product.proxy_requests`
WHERE event = 'chat'
GROUP BY 1, 2, 3
