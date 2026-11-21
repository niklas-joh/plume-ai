-- acquisition: wpaimind.com per day, website traffic (GA4) next to Google Search
-- results (Search Console, web search only, wpaimind.com property only). Two
-- aggregates of website data joined on the date; no plugin events (R1 not involved).
-- Skipped automatically until Search Console writes its first table.
-- avg_position is 1-based (Search Console's sum_top_position is 0-based).
-- Follow-up (not built): a search_pages view over searchdata_url_impression.
-- requires: analytics_534483561.events_*
-- requires: searchconsole.searchdata_site_impression
CREATE OR REPLACE VIEW `{{PROJECT}}.plume_product.acquisition` AS
WITH web_daily AS (
  SELECT
    PARSE_DATE('%Y%m%d', event_date) AS date,
    COUNT(DISTINCT user_pseudo_id) AS users,
    COUNT(DISTINCT CONCAT(user_pseudo_id, '.', CAST((SELECT value.int_value FROM UNNEST(event_params) WHERE key = 'ga_session_id') AS STRING))) AS sessions,
    COUNTIF(event_name = 'page_view') AS page_views,
    COUNTIF(event_name = 'click' AND (SELECT value.string_value FROM UNNEST(event_params) WHERE key = 'link_url') LIKE '%wordpress.org/plugins/%') AS wporg_clicks,
    COUNT(DISTINCT IF(
      session_traffic_source_last_click.cross_channel_campaign.source = 'plugin',
      CONCAT(user_pseudo_id, '.', CAST((SELECT value.int_value FROM UNNEST(event_params) WHERE key = 'ga_session_id') AS STRING)),
      NULL)) AS plugin_sessions
  FROM `{{PROJECT}}.analytics_534483561.events_*`
  WHERE REGEXP_CONTAINS(_TABLE_SUFFIX, r'^\d{8}$')
    AND device.web_info.hostname IN ('wpaimind.com', 'www.wpaimind.com')
  GROUP BY 1
),
search_daily AS (
  SELECT
    data_date AS date,
    SUM(impressions) AS impressions,
    SUM(clicks) AS clicks,
    SAFE_DIVIDE(SUM(sum_top_position), SUM(impressions)) + 1 AS avg_position
  FROM `{{PROJECT}}.searchconsole.searchdata_site_impression`
  WHERE search_type = 'WEB'
    AND REGEXP_CONTAINS(site_url, r'^(sc-domain:|https?://(www\.)?)wpaimind\.com/?$')
  GROUP BY 1
)
SELECT
  date,
  web_daily.users,
  web_daily.sessions,
  web_daily.page_views,
  web_daily.wporg_clicks,
  web_daily.plugin_sessions,
  search_daily.impressions,
  search_daily.clicks,
  search_daily.avg_position
FROM web_daily
FULL OUTER JOIN search_daily USING (date)
