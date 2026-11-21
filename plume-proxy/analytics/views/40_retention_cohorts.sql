-- retention_cohorts: weekly cohorts (weeks start on Monday) and how many installs are
-- still active N weeks later. The cohort is the activation week (from the heartbeat's
-- days_since_activation, which is -1 when unknown) or, without it, the first week the
-- install sent anything (cohort_basis tells which).
-- active_installs: sent anything that week (a heartbeat counts: still installed).
-- ai_active_installs: had at least one successful AI request that week.
-- Installs activated before they consented have early weeks missing (left-censored);
-- for clean cohorts, filter cohort_week on or after the week of ANALYTICS_EARLIEST_DATE
-- or use cohort_basis. Joins here are within plugin events only (R1 holds).
-- requires: plume_product.events_unique
CREATE OR REPLACE VIEW `{{PROJECT}}.plume_product.retention_cohorts` AS
WITH per_install AS (
  SELECT
    install_id,
    MIN(IF(event = 'heartbeat' AND days_since_activation >= 0,
           DATE_SUB(event_date, INTERVAL days_since_activation DAY), NULL)) AS activation_date,
    MIN(event_date) AS first_seen_date
  FROM `{{PROJECT}}.plume_product.events_unique`
  GROUP BY install_id
),
cohorts AS (
  SELECT
    install_id,
    DATE_TRUNC(IFNULL(activation_date, first_seen_date), WEEK(MONDAY)) AS cohort_week,
    IF(activation_date IS NULL, 'first_seen', 'activation') AS cohort_basis
  FROM per_install
),
cohort_sizes AS (
  SELECT cohort_week, cohort_basis, COUNT(DISTINCT install_id) AS cohort_installs
  FROM cohorts
  GROUP BY 1, 2
),
weekly AS (
  SELECT
    install_id,
    DATE_TRUNC(event_date, WEEK(MONDAY)) AS activity_week,
    LOGICAL_OR(event = 'ai_request' AND outcome = 'ok') AS used_ai
  FROM `{{PROJECT}}.plume_product.events_unique`
  WHERE event != 'deactivated'
  GROUP BY 1, 2
)
SELECT
  c.cohort_week,
  c.cohort_basis,
  DATE_DIFF(w.activity_week, c.cohort_week, WEEK(MONDAY)) AS week_number,
  COUNT(DISTINCT c.install_id) AS active_installs,
  COUNT(DISTINCT IF(w.used_ai, c.install_id, NULL)) AS ai_active_installs,
  ANY_VALUE(s.cohort_installs) AS cohort_installs
FROM cohorts AS c
JOIN weekly AS w ON w.install_id = c.install_id AND w.activity_week >= c.cohort_week
JOIN cohort_sizes AS s ON s.cohort_week = c.cohort_week AND s.cohort_basis = c.cohort_basis
GROUP BY 1, 2, 3
