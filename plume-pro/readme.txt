=== Plume Pro ===
Contributors: niklasjohansson
Tags: ai, writing, seo, content
Requires at least: 6.9
Tested up to: 7.1
Stable tag: 2.4.0
Requires PHP: 8.1
Requires Plugins: plume
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A larger monthly allowance and larger models for Plume AI, on the Plume managed service. Needs Plume AI to be installed and active.

== Description ==

Plume Pro is built to give your site more room on the Plume managed service: a larger monthly allowance for Chat, the Post generator and AI SEO, and access to the larger, more capable models, with no API key to find or look after.

Plume Pro is an optional paid add-on. It needs Plume AI to be installed and active, and everything in Plume AI stays free and fully working without it.

= What Plume Pro gives you =

* **A larger monthly allowance**: more credits each month for Chat, the Post generator and AI SEO. Plume Pro passes your licence to the Plume managed service for you, which applies the larger allowance once licence linking is switched on.
* **Larger, more capable models**: choose from the bigger models that the managed service offers on paid plans, for the writing that deserves them.
* **Licences in one place**: activate your licence, add sites, renew and manage downloads from the Account page under the Plume AI menu.
* **Updates in your dashboard**: Plume Pro updates itself like any other plugin, once your licence is active.

= Good to know =

* Every Plume AI feature works on every plan. Plume Pro raises the limits on the managed service, and nothing in Plume AI is locked behind it.
* Your own API key is free in Plume AI, on any plan, and removes the credit limit. You do not need Plume Pro to use one.
* AI images use your own OpenAI or Gemini key, or an AI provider connected in WordPress 7.0 and later, on any plan. Plume does not meter them, and Plume Pro does not change that.

= Getting Plume Pro =

Choose **Get Plume Pro** on the Upgrade screen in Plume AI. After you buy, your licence and the download arrive by email. Install the Plume Pro zip next to Plume AI, activate it and enter your licence.

You can read more about Plume Pro at [wpaimind.com/pro](https://wpaimind.com/pro/). Current prices, credit amounts and available models are listed at [wpaimind.com](https://wpaimind.com/).

[Terms of Service](https://wpaimind.com/terms-of-service.html).

== External services ==

**Freemius** (`api.freemius.com`, `wp.freemius.com`): activates your Plume Pro licence and delivers updates. When you activate a licence, Plume Pro sends Freemius the first name, last name and email address of the WordPress user who activates it (this may be someone other than the buyer, for example an agency), a random site identifier, your site address, whether the site looks like a local or staging site, and the Plume Pro and Freemius software versions. Afterwards it reports whether Plume Pro is active, deactivated or uninstalled. This lets you manage where the licence is used and makes sure updates only go to sites you authorise. "Diagnostic info" (WordPress and PHP versions, site title and language) and the list of plugins and themes are off by default and only sent if you turn them on. Plume Pro does not sign you up for Freemius newsletters. [Terms](https://freemius.com/terms/), [Privacy policy](https://freemius.com/privacy/).

**Plume managed service** (`plume-proxy.plumewp.workers.dev`): after activation, Plume Pro sends the site's Plume token with the Freemius install and licence numbers, so the service can confirm the licence with Freemius and apply the Pro allowance. It checks again once a day and whenever the licence changes. If the site is not yet registered with the service, it is registered first (see the Plume AI readme). [Terms](https://wpaimind.com/terms-of-service.html), [Privacy policy](https://wpaimind.com/privacy-policy.html).

== Frequently Asked Questions ==

= Does Plume Pro work without Plume AI? =

No. Plume Pro adds to Plume AI and needs it to be installed and active.

= Is anything in Plume AI locked without Plume Pro? =

No. Every feature in Plume AI works on every plan. Plume Pro gives you a larger monthly allowance and larger models on the Plume managed service.

= Do I need Plume Pro to use my own API key? =

No. Using your own Anthropic, OpenAI, Google Gemini or Ollama setup is free in Plume AI on any plan, and it has no credit limit. You pay your provider directly.

= How does my licence reach the managed service? =

When you activate your licence, Plume Pro tells the Plume managed service which licence your site uses. The service checks it with Freemius, and applies the larger allowance once licence linking is switched on. Plume Pro checks again once a day and whenever your licence changes. The details are under External services below.

= Where do I manage my licence? =

On the Account page under the Plume AI menu, or in your Freemius customer dashboard.

= Why does Plume Pro share its version number with Plume AI? =

The two plugins are released together, so they carry the same version number. Plume AI updates come from WordPress.org and Plume Pro updates come through your Freemius licence.

== Changelog ==

= NEXT_VERSION =

**New features**

* Link your Plume Pro licence to the Plume managed service automatically, so the larger allowance can follow your licence with no extra steps.

= 2.4.0 =

First release of Plume Pro.

* Activate your Plume Pro licence and receive updates in your dashboard.
* Manage your licence, sites and renewals from the Account page under the Plume AI menu.
