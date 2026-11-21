-- funnel_daily: onboarding and activation funnel, one row per first_seen_date and
-- onboarding_route, counted as distinct installs.
-- "Download" and "activate" stages are not in this data (no ping before consent, by
-- design); compare installs with WordPress.org active installs. Installs that
-- consented from Settings long after activation start at their consent date.
-- used_managed_service comes from the plugin's own ai_request events (route = proxy),
-- so it also counts installs without a heartbeat yet and sites that turned off
-- managed-service statistics. linked_installs counts installs with a site key (R1:
-- only through install_sites). on_paid_plan counts pro_managed and pro_byok as paid
-- (from the heartbeat tier) until phase 3 revenue replaces it.
-- Counts are COUNT(DISTINCT install_id) only (R3).
-- requires: plume_product.events_unique
-- requires: plume_product.install_sites
CREATE OR REPLACE VIEW `{{PROJECT}}.plume_product.funnel_daily` AS
WITH per_install AS (
  SELECT
    install_id,
    MIN(event_date) AS first_seen_date,
    ARRAY_AGG(IF(event = 'onboarding_done', route, NULL) IGNORE NULLS ORDER BY event_at LIMIT 1)[SAFE_OFFSET(0)] AS onboarding_route,
    LOGICAL_OR(event = 'onboarding_done') AS finished_onboarding,
    LOGICAL_OR(event = 'ai_request' AND outcome = 'ok') AS had_ai_success,
    LOGICAL_OR(event = 'ai_request' AND outcome = 'error') AS had_ai_error,
    LOGICAL_OR(event = 'ai_request' AND route = 'proxy') AS used_managed_service,
    COUNT(DISTINCT IF(event = 'ai_request' AND outcome = 'ok', event_date, NULL)) AS ai_success_days,
    LOGICAL_OR(event = 'upgrade_click') AS clicked_upgrade,
    LOGICAL_OR(event = 'heartbeat' AND tier IN ('pro_managed', 'pro_byok')) AS on_paid_plan,
    LOGICAL_OR(event = 'deactivated') AS deactivated
  FROM `{{PROJECT}}.plume_product.events_unique`
  GROUP BY install_id
),
per_install_linked AS (
  SELECT p.*, s.site_key
  FROM per_install AS p
  LEFT JOIN `{{PROJECT}}.plume_product.install_sites` AS s USING (install_id)
)
SELECT
  first_seen_date,
  IFNULL(onboarding_route, 'not_finished') AS onboarding_route,
  COUNT(DISTINCT install_id) AS installs,
  COUNT(DISTINCT IF(site_key IS NOT NULL, install_id, NULL)) AS linked_installs,
  COUNT(DISTINCT IF(used_managed_service, install_id, NULL)) AS used_managed_service,
  COUNT(DISTINCT IF(finished_onboarding, install_id, NULL)) AS finished_onboarding,
  COUNT(DISTINCT IF(had_ai_success, install_id, NULL)) AS first_ai_success,
  COUNT(DISTINCT IF(ai_success_days >= 2, install_id, NULL)) AS repeat_use,
  COUNT(DISTINCT IF(had_ai_error AND NOT had_ai_success, install_id, NULL)) AS only_ai_errors,
  COUNT(DISTINCT IF(clicked_upgrade, install_id, NULL)) AS clicked_upgrade,
  COUNT(DISTINCT IF(on_paid_plan, install_id, NULL)) AS on_paid_plan,
  COUNT(DISTINCT IF(deactivated, install_id, NULL)) AS deactivated
FROM per_install_linked
GROUP BY 1, 2
