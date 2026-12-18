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

A larger monthly allowance for Plume AI, on the Plume managed service. Needs Plume AI to be installed and active.

== Description ==

Write more, with nothing to set up. Plume Pro gives your site a larger monthly allowance on the Plume managed service for Chat, the Post generator and AI SEO.

Plume Pro is an add-on for Plume AI, so it needs Plume AI to be installed and active.

= Why choose Plume Pro =

* **Room to keep writing**: a larger monthly allowance, so a busy month of drafts, rewrites and SEO suggestions has more room to run. Plume Pro passes your licence to the Plume managed service for you, which applies the larger allowance that comes with it.
* **Plan my week**: switch it on and, every Sunday evening, or soon after, Plume looks at the coming week of your calendar, finds the free days and writes a post for each one, from one to four a week. Every post waits in your review inbox, so nothing is scheduled or published until you approve it.
* **Nothing to set up**: no provider account, no API key and no separate bill. Activate your licence and carry on writing.

= Getting Plume Pro =

Choose **Get Plume Pro** on the Upgrade screen in Plume AI. After you buy, your licence and the download arrive by email. Install the Plume Pro zip next to Plume AI, activate it and enter your licence.

You can read more about Plume Pro at [wpaimind.com/pro](https://wpaimind.com/pro/). Current prices and credit amounts are listed at [wpaimind.com](https://wpaimind.com/).

[Terms of Service](https://wpaimind.com/terms-of-service.html).

== External services ==

**Freemius** (`api.freemius.com`, `wp.freemius.com`): activates your Plume Pro licence and delivers updates. When you activate a licence, Plume Pro sends Freemius the first name, last name and email address of the WordPress user who activates it (this may be someone other than the buyer, for example an agency), a random site identifier, your site address, whether the site looks like a local or staging site, and the Plume Pro and Freemius software versions. Afterwards it reports whether Plume Pro is active, deactivated or uninstalled. This lets you manage where the licence is used and makes sure updates only go to sites you authorise. "Diagnostic info" (WordPress and PHP versions, site title and language) and the list of plugins and themes are off by default and only sent if you turn them on. Plume Pro does not sign you up for Freemius newsletters. [Terms](https://freemius.com/terms/), [Privacy policy](https://freemius.com/privacy/).

**Plume managed service** (`plume-proxy.plumewp.workers.dev`): after activation, Plume Pro sends the site's Plume token with the Freemius install and licence numbers, so the service can confirm the licence with Freemius and apply the Pro allowance. It checks again once a day and whenever the licence changes. If the site is not yet registered with the service, it is registered first (see the Plume AI readme). [Terms](https://wpaimind.com/terms-of-service.html), [Privacy policy](https://wpaimind.com/privacy-policy.html).

**Your text provider** (the Plume managed service above, an API key you added, or a provider connected in WordPress): if you switch on Plan my week, Plume Pro asks Plume AI once a week, and when you press Plan now, to suggest and write posts. Plume AI sends your category names, recent post titles and writing voice settings, then each chosen title, to the provider your site already uses, exactly as it does when you write a post yourself. Plume Pro keeps only its own settings on your site, and every post waits as a proposal until you approve it.

== Frequently Asked Questions ==

= Does Plume Pro work without Plume AI? =

No. Plume Pro adds to Plume AI and needs it to be installed and active.

= What does Plume Pro change? =

It gives you more room to work: a larger monthly allowance on the Plume managed service, with your licence handled for you.

= Can I use my own API key with Plume Pro? =

Yes. Plume AI still works with your own Anthropic, OpenAI, Google Gemini or Ollama setup. Plume Pro is for sites that would rather not manage keys, provider accounts and separate bills, and let Plume look after that instead.

= How does my licence reach the managed service? =

When you activate your licence, Plume Pro tells the Plume managed service which licence your site uses. The service checks it with Freemius and applies the larger allowance that comes with it. Plume Pro checks again once a day and whenever your licence changes. The details are under External services below.

= How does Plan my week work? =

Open Plan my week under the Plume AI menu and switch it on. Every Sunday evening by your site's clock, or soon after, Plume finds the free days in the coming week of your calendar and writes a post for each one, up to the number you choose (one to four). The posts appear in your review inbox, where you can approve, edit or reject them. Nothing is scheduled or published until you say so. You can also press Plan now at any time.

= Where do I manage my licence? =

On the Account page under the Plume AI menu, or in your Freemius customer dashboard.

= Why does Plume Pro share its version number with Plume AI? =

The two plugins are released together, so they carry the same version number. Plume AI updates come from WordPress.org and Plume Pro updates come through your Freemius licence.

== Changelog ==

= NEXT_VERSION =

**New features**

* Plan a week of posts: Plume drafts a post for each free day on your calendar and leaves it in your review inbox to approve.
* Link your Plume Pro licence to the Plume managed service automatically, so the larger allowance can follow your licence with no extra steps.

= 2.4.0 =

First release of Plume Pro.

**New features**

* Activate your Plume Pro licence and receive updates in your dashboard.
* Manage your licence, sites and renewals from the Account page under the Plume AI menu.
