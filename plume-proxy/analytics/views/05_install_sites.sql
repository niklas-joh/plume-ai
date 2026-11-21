-- install_sites: one row per linked install, with the site key of its latest
-- schema-2 heartbeat. This is the ONLY way plugin events reach site-keyed data
-- (proxy_requests, later revenue) (R1). The schema filter only guards against stray
-- rows from before schema 2; production holds none.
-- Several installs can map to one site (reinstall, or consent turned off and on
-- again, which makes a new install ID), so site-level views group by site_key.
-- site_keys_reported above 1 means a domain change or a spoofed heartbeat: the events
-- endpoint has no authentication, so the mapping trusts what the heartbeat says (F11).
-- requires: plume_product.events_unique
CREATE OR REPLACE VIEW `{{PROJECT}}.plume_product.install_sites` AS
SELECT
  install_id,
  ARRAY_AGG(site_key ORDER BY event_at DESC, received_at DESC LIMIT 1)[OFFSET(0)] AS site_key,
  COUNT(DISTINCT site_key) AS site_keys_reported,
  MIN(event_at) AS first_linked_at,
  MAX(event_at) AS last_heartbeat_at
FROM `{{PROJECT}}.plume_product.events_unique`
WHERE event = 'heartbeat'
  AND schema_version >= 2
  AND site_key IS NOT NULL
GROUP BY install_id
