-- install_sites: deprecated NEXT_VERSION and always empty. Plugin events carry no site
-- address any more, so no install is linked to a site and plugin events never reach
-- site-keyed data (R1). The view and its typed columns are kept only so the daily
-- report keeps compiling; drop it once the report no longer reads it.
CREATE OR REPLACE VIEW `{{PROJECT}}.plume_product.install_sites` AS
SELECT
  CAST(NULL AS STRING) AS install_id,
  CAST(NULL AS STRING) AS site_key,
  CAST(NULL AS INT64) AS site_keys_reported,
  CAST(NULL AS TIMESTAMP) AS first_linked_at,
  CAST(NULL AS TIMESTAMP) AS last_heartbeat_at
LIMIT 0
