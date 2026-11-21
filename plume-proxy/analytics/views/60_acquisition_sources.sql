-- acquisition_sources: wpaimind.com website traffic per day and last-click source,
-- from the GA4 export. Aggregate only: no user_pseudo_id leaves this view.
-- Daily tables only: the events_* wildcard also matches events_intraday_*, which the
-- _TABLE_SUFFIX filter excludes. source = 'plugin' rows are clicks from inside the
-- plugin (UTM tags). Website data only; no plugin events are joined here.
-- requires: analytics_534483561.events_*
CREATE OR REPLACE VIEW `{{PROJECT}}.plume_product.acquisition_sources` AS
SELECT
  PARSE_DATE('%Y%m%d', event_date) AS date,
  IFNULL(session_traffic_source_last_click.cross_channel_campaign.default_channel_group, '(none)') AS channel_group,
  IFNULL(session_traffic_source_last_click.cross_channel_campaign.source, '(direct)') AS source,
  IFNULL(session_traffic_source_last_click.cross_channel_campaign.medium, '(none)') AS medium,
  IFNULL(session_traffic_source_last_click.cross_channel_campaign.campaign_name, '(none)') AS campaign,
  COUNT(DISTINCT user_pseudo_id) AS users,
  COUNT(DISTINCT CONCAT(user_pseudo_id, '.', CAST((SELECT value.int_value FROM UNNEST(event_params) WHERE key = 'ga_session_id') AS STRING))) AS sessions,
  COUNTIF(event_name = 'page_view') AS page_views,
  COUNTIF(event_name = 'click' AND (SELECT value.string_value FROM UNNEST(event_params) WHERE key = 'link_url') LIKE '%wordpress.org/plugins/%') AS wporg_clicks
FROM `{{PROJECT}}.analytics_534483561.events_*`
WHERE REGEXP_CONTAINS(_TABLE_SUFFIX, r'^\d{8}$')
  AND device.web_info.hostname IN ('wpaimind.com', 'www.wpaimind.com')
GROUP BY 1, 2, 3, 4, 5
