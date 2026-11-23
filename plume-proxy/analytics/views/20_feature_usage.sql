-- feature_usage: AI requests per day, feature, provider, route, model, plugin version
-- and surface.
-- Counts are SUM(_sample_interval) and sums are weighted (R3). p95_latency_ms is not
-- weighted (BigQuery has no weighted quantile); sampling is not expected at Plume's
-- volumes and the export warns when it appears.
-- Tokens: own-key and Ollama requests report real tokens; proxy-route tokens are real
-- too since schema 2, except for sites that turned off managed-service statistics.
-- surface: the plugin screen the request came from (admin_chat, editor_block, ...).
-- ai_request rows store it in the shared origin column, which other events use for
-- something else, so it is only read under event = 'ai_request'. NULL for plugin
-- versions that did not report it. Editor use is STARTS_WITH(surface, 'editor_').
-- requires: plume_product.events_unique
CREATE OR REPLACE VIEW `{{PROJECT}}.plume_product.feature_usage` AS
SELECT
  event_date,
  feature,
  provider,
  route,
  model,
  plugin_version,
  origin AS surface,
  SUM(_sample_interval) AS requests,
  SUM(IF(outcome = 'ok', _sample_interval, 0)) AS ok_requests,
  SUM(IF(outcome = 'error', _sample_interval, 0)) AS error_requests,
  COUNT(DISTINCT turn_id) AS turns,
  COUNT(DISTINCT install_id) AS installs,
  SUM(IFNULL(input_tokens, 0) * _sample_interval) AS input_tokens,
  SUM(IFNULL(output_tokens, 0) * _sample_interval) AS output_tokens,
  SUM(IFNULL(image_count, 0) * _sample_interval) AS images,
  SAFE_DIVIDE(SUM(latency_ms * _sample_interval), SUM(IF(latency_ms IS NULL, 0, _sample_interval))) AS avg_latency_ms,
  APPROX_QUANTILES(latency_ms, 100)[SAFE_OFFSET(95)] AS p95_latency_ms
FROM `{{PROJECT}}.plume_product.events_unique`
WHERE event = 'ai_request'
GROUP BY 1, 2, 3, 4, 5, 6, 7
