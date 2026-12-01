-- events_unique: plugin usage events with resent batches removed.
-- The plugin's queue can send the same batch again (phase 1 M3), possibly on a later
-- day, so de-duplication runs here, across partitions, not in the loader. A resend is
-- byte-identical, so the key is every payload column; the earliest copy wins.
-- Trade-off: two genuinely identical events in the same second collapse into one (F4).
-- event_at / event_date are the event time (client_ts); received_at is when Plume got it.
-- Every other view over plugin events reads this view, never the raw table (R2).
-- site_key is always NULL here: plugin events carry no site address since NEXT_VERSION,
-- and stored values from older plugins never reach a view. It stays in the dedupe key
-- because the key is every payload column of events.
-- requires: plume_product.events
CREATE OR REPLACE VIEW `{{PROJECT}}.plume_product.events_unique` AS
SELECT
  * EXCEPT (received_at, received_date, loaded_at, site_key),
  CAST(NULL AS STRING) AS site_key,
  received_at,
  TIMESTAMP_SECONDS(client_ts) AS event_at,
  DATE(TIMESTAMP_SECONDS(client_ts)) AS event_date
FROM `{{PROJECT}}.plume_product.events`
WHERE TRUE
QUALIFY ROW_NUMBER() OVER (
  PARTITION BY FARM_FINGERPRINT(TO_JSON_STRING(STRUCT(
    -- dedupe-key:start
    install_id, event, plugin_version, feature, provider, model, route, outcome, error_code,
    first_error_code, turn_id, origin, detail, plan, tier, providers, wp_version, php_version, locale,
    site_key, client_ts, schema_version, http_status, latency_ms, input_tokens, output_tokens, image_count,
    attempts, days_since_activation, days_since_last_ai
    -- dedupe-key:end
  )))
  ORDER BY received_at
) = 1
