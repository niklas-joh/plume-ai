=== Plume Pro ===
Contributors: niklasjohansson
Tags: ai, writing, seo, content
Requires at least: 6.9
Tested up to: 7.1
Stable tag: 2.3.0
Requires PHP: 8.1
Requires Plugins: plume
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Adds Plume Pro features and the larger managed allowance to Plume AI - Write and Design.

== Description ==

Plume Pro is an add-on for Plume AI - Write and Design. It needs Plume AI to be installed and active.

Plume Pro adds a larger monthly allowance on the Plume managed service, larger managed models, and features for working on many posts at once. Everything in Plume AI stays free and fully working without it.

You get Plume Pro from [wpaimind.com/pro](https://wpaimind.com/pro/). After buying, install the Plume Pro zip from your purchase email and activate your licence. Plume Pro then updates itself, and its Account page under the Plume AI menu handles renewals, more sites and licence management.

[Terms of Service](https://wpaimind.com/terms-of-service.html).

== External services ==

**Freemius** (`api.freemius.com`, `wp.freemius.com`): activates your Plume Pro licence and delivers updates. When you activate a licence, Plume Pro sends Freemius the first name, last name and email address of the WordPress user who activates it (this may be someone other than the buyer, for example an agency), a random site identifier, your site address, whether the site looks like a local or staging site, and the Plume Pro and Freemius software versions. Afterwards it reports whether Plume Pro is active, deactivated or uninstalled. This lets you manage where the licence is used and makes sure updates only go to sites you authorise. "Diagnostic info" (WordPress and PHP versions, site title and language) and the list of plugins and themes are off by default and only sent if you turn them on. Plume Pro does not sign you up for Freemius newsletters. [Terms](https://freemius.com/terms/), [Privacy policy](https://freemius.com/privacy/).

**Plume managed service** (`plume-proxy.plumewp.workers.dev`): after activation, Plume Pro sends the site's Plume token with the Freemius install and licence numbers, so the service can confirm the licence with Freemius and apply the Pro allowance. It checks again once a day and whenever the licence changes. If the site is not yet registered with the service, it is registered first (see the Plume AI readme). [Terms](https://wpaimind.com/terms-of-service.html), [Privacy policy](https://wpaimind.com/privacy-policy.html).

== Frequently Asked Questions ==

= Does Plume Pro work without Plume AI? =

No. Plume Pro adds to Plume AI and needs it to be installed and active.

= Where do I manage my licence? =

On the Account page under the Plume AI menu, or in your Freemius customer dashboard.

== Changelog ==

= NEXT_VERSION =
* First version of the Plume Pro add-on: licence activation through Freemius.
