-- byok_failures: every own-key and Ollama request, so failure rates have a denominator.
-- Filter outcome = 'error' (or use the failed column) for failures only.
-- recovered_after_retry: succeeded after a first attempt failed (first_error_code set).
-- Counts are SUM(_sample_interval) and averages are weighted (R3).
-- requires: plume_product.events_unique
CREATE OR REPLACE VIEW `{{PROJECT}}.plume_product.byok_failures` AS
SELECT
  event_date,
  route,
  provider,
  model,
  feature,
  plugin_version,
  outcome,
  error_code,
  first_error_code,
  http_status,
  SUM(_sample_interval) AS requests,
  SUM(IF(outcome = 'error', _sample_interval, 0)) AS failed,
  SUM(IF(outcome = 'ok' AND first_error_code IS NOT NULL, _sample_interval, 0)) AS recovered_after_retry,
  SAFE_DIVIDE(SUM(attempts * _sample_interval), SUM(IF(attempts IS NULL, 0, _sample_interval))) AS avg_attempts,
  COUNT(DISTINCT install_id) AS installs
FROM `{{PROJECT}}.plume_product.events_unique`
WHERE event = 'ai_request'
  AND route IN ('byok', 'ollama')
GROUP BY 1, 2, 3, 4, 5, 6, 7, 8, 9, 10
