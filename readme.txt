=== Plume AI - Write and Design ===
Contributors: niklasjohansson
Tags: ai, writing, content, images, chatbot
Requires at least: 6.9
Tested up to: 7.2
Stable tag: 2.4.0
Requires PHP: 8.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI-powered writing, image generation, and content design tools for WordPress. Plume writes in your site's language by default.

== Description ==

Plume AI brings an AI writing and design assistant into your WordPress dashboard and block editor. Draft posts, polish copy, write SEO metadata and create featured images without leaving WordPress or copying text between tabs.

Chat, the Post generator and AI SEO work out of the box with no API key. Or connect your own Anthropic, OpenAI, Google Gemini or self-hosted Ollama account. AI images use your own OpenAI or Google Gemini key, or an AI provider connected in WordPress 7.0 and later.

By default, Plume writes drafts, chat replies, SEO details and image alt text in your site language, the one chosen under Settings → General.

= What you can do =

* **Chat assistant**: brainstorm, research and rewrite in a conversation that can read your posts and search your content.
* **Post generator**: describe a post, pick a tone and length, and get a full draft ready to edit.
* **Editor sidebar and block toolbar**: chat about the post you are editing, check a quick SEO checklist, and ask Plume to rewrite, shorten or expand a paragraph, heading or list from the block toolbar, with a before-and-after preview to accept or reject.
* **AI SEO**: generate meta titles, meta descriptions, excerpts and image alt text from one overview of all your posts.
* **AI images**: create a featured image from a text prompt and set it in one click (uses your own OpenAI or Gemini API key, or an AI provider connected in WordPress 7.0 and later).
* **Usage dashboard**: see how many credits you have used this month.

= Plans =

Plume AI is free to install and use. Chat, the Post generator, AI SEO and AI images are included, and you can use your own API key at no charge. Plume Pro is an optional paid add-on for sites that want a larger monthly allowance on the Plume managed service.

Credits are the monthly allowance on the Plume managed service. Requests that go straight to your own provider, with your own API key or with an AI provider connected in WordPress 7.0 and later, do not use credits. AI images use your own OpenAI or Gemini key, or an AI provider connected in WordPress 7.0 and later, and Plume does not meter them.

* **Free**: a monthly allowance of credits on Claude Sonnet.
* **Plume Pro** (optional paid add-on): a separate plugin you install next to Plume AI, bought from the Upgrade screen in Plume AI. It gives your site a larger monthly allowance of credits on the Plume managed service.
* **Your own API key** (free): requests go straight to your provider with no credit limit. You pay your provider directly. Ollama runs on your own server at no cost.

Current prices and credit amounts are listed at [wpaimind.com](https://wpaimind.com/).

= Privacy first =

* Your own API keys are stored encrypted (AES-256-CBC) and only ever sent to the provider that issued them.
* Chat history stays in your WordPress database.
* No tracking unless you turn on usage sharing: you are asked once, during setup or on the Plume dashboard, it is off until you say yes, and you can change it under Settings → Features. Usage statistics do not include your site address or content. No cookies. Links from the plugin to wpaimind.com carry "utm_source=plugin" so the website can tell which screen they came from. If you use the Plume managed service, it records usage statistics for that service (see External services). You can turn these statistics off with "Share managed-service request statistics" in Plume AI → Settings → Features; this applies from the moment you turn it off, and credit counting continues.

= Bundled software =

* [Action Scheduler](https://actionscheduler.org/) by WooCommerce, licensed GPL-3.0-or-later, will run Plume's background jobs as features that need them arrive. It is a library for plugins, the same one WooCommerce uses.
* [league/commonmark](https://commonmark.thephpleague.com/), licensed BSD-3-Clause, turns the assistant's Markdown into post content.

== External services ==

Plume AI connects to the following services. Nothing is sent until you use an AI feature, finish the setup wizard or turn on usage sharing.

**Plume managed service** (`plume-proxy.plumewp.workers.dev`). Used for Chat, the Post generator and AI SEO when no API key of your own is set, except that the Post generator and AI SEO use an AI provider connected in WordPress 7.0 or later instead when there is one (see below). The first time you use one of these (or finish the setup wizard with the managed option), it receives your site URL to register the site and assign its plan. With each request, it receives your prompt and the content you send (including a small copy of the post's featured image when AI SEO writes its alt text), forwards it to the AI provider for the model you chose and returns the response. Message content is not stored beyond the request. For each request and registration attempt, the service also records usage statistics: your site's domain (including any path in the site URL, recorded only for successful registrations and for requests from registered sites), your plan, the feature used and the plugin screen it was used from (for example the editor sidebar or the Chat screen), the AI provider and model, token counts, credits used, response time, and whether the request succeeded or failed. Registration attempts that fail (an invalid challenge, too many attempts, a failed verification or a site the service declines) record no domain. A failed verification, or a registration from a site the service declines, records only a short hashed reference derived from the site URL (the first 12 characters of its SHA-256 hash, called `site_ref`) and the failure reason or the outcome. Prompts, responses, API keys and user details are never part of these statistics. Your IP address, and the network it belongs to, is processed by Cloudflare to deliver each request and to limit abuse, and may appear in Cloudflare's short-lived request logs, but neither is recorded in the usage statistics. The statistics are used to operate and bill the service (credit limits), monitor reliability and speed, and understand usage to improve the product. They are kept with Cloudflare for up to 90 days and copied daily to Plume's Google Cloud project in the EU, where they are kept for up to 2 years. You can turn these statistics off with "Share managed-service request statistics" in Plume AI → Settings → Features. The setting applies to requests and registrations from the moment you turn it off; statistics already recorded (for example from the site's first registration) are kept as described above. Credit counting continues, because the service still needs it to apply your plan's limits. Site records needed to run the service are kept while the site stays registered. When an add-on that runs background tasks, such as Plume Pro, is switched on and the site has no API key of its own and no AI provider connected in WordPress, the service does that work from a separate monthly allowance for background work. Those requests carry one extra item, a number that identifies the run and nothing else. To apply the allowance, the service keeps a monthly total for your site and, for the last three months, a short list of those run numbers with what each used, plus a short marker while a request is running. It keeps no prompt, no response and no post content for this, and the usage statistics mark these requests as background. [Terms](https://wpaimind.com/terms-of-service.html), [Privacy policy](https://wpaimind.com/privacy-policy.html).

**Plume usage statistics (optional)** (`plume-proxy.plumewp.workers.dev/v1/events`). Only when you choose "Share statistics" during setup or on the Plume dashboard, or turn on "Share usage statistics with Plume" in Plume AI → Settings → Features.

The plugin then sends, about once an hour in the background, statistics with a random install ID and without your site address:

* plugin, WordPress and PHP versions, site language and plan;
* which AI provider types are set up (never keys);
* which setup steps were viewed or completed;
* clicks on upgrade links (where in the plugin);
* clicks on suggested next steps, the dashboard content summary and Plume commands (which step, and where in the plugin);
* a daily check-in, and deactivation;
* for each AI request: the time, feature and the plugin screen it was used from, provider, a known model name (custom and Ollama models are sent as "custom"), whether it used the managed service, your own key or Ollama, success or a fixed error category, HTTP status, response time, retry count, token or image counts, and a random ID per request group. Token counts for managed-service requests are left out while "Share managed-service request statistics" is off.

Prompts, content, post titles, API keys, user names, email addresses and error messages are never sent. **The statistics do not include your site address, and Plume does not combine them with the managed service's records for your site.** The managed service itself still receives your site address to register the site and provide the service (see above). Your IP address, and the network it belongs to, is processed by Cloudflare to deliver each request and to limit abuse, and may appear in Cloudflare's short-lived request logs, but neither is recorded in the usage statistics.

The statistics are used to find where setup or AI requests fail, which features are used and how installs use Plume over time. They are kept with Cloudflare for up to 90 days and copied daily to Plume's Google Cloud project in the EU, where they are kept for up to 2 years. Turning sharing off stops sending immediately and deletes the install ID and any statistics not yet sent; statistics already sent are kept. [Privacy policy](https://wpaimind.com/privacy-policy).

**Anthropic (Claude)**: receives your prompts and content when you use a Claude model, directly with your own key or through the managed service. When Claude is the default AI provider, AI SEO also sends a small copy of the post's featured image so the alt text describes the picture. [Terms](https://www.anthropic.com/legal/commercial-terms), [Privacy policy](https://www.anthropic.com/legal/privacy).

**OpenAI**: receives your prompts and content when you use an OpenAI model, and your image prompts when OpenAI is your image provider (sent directly with your own key). When OpenAI is the default AI provider or the image provider, AI SEO also sends a small copy of the post's featured image so the alt text describes the picture, directly with your own key or through the managed service. [Terms](https://openai.com/policies/terms-of-use), [Privacy policy](https://openai.com/policies/privacy-policy).

**Google Gemini**: receives your prompts and content when you use a Gemini model, and your image prompts when Gemini is your image provider (sent directly with your own key). When Gemini is the default AI provider or the image provider, AI SEO also sends a small copy of the post's featured image so the alt text describes the picture, directly with your own key or through the managed service. [Terms](https://ai.google.dev/gemini-api/terms), [Privacy policy](https://policies.google.com/privacy).

**The AI provider connected in WordPress**: when you choose Automatic for the image provider and WordPress 7.0 or later has an AI provider set up under Settings → Connectors, Plume asks WordPress to generate images and WordPress sends your image prompt to that provider, using the credentials WordPress holds. Plume never sees or stores those credentials, and the request does not go through the Plume managed service. To decide whether this is possible, Plume asks WordPress whether a provider can make images, and WordPress may then ask that provider for its list of models; no content of yours is part of that request, and Plume keeps the answer for five minutes. If your site has no API key of its own, the text Plume writes for you (posts, SEO text and image prompt ideas) goes to that provider in the same way instead of through the Plume managed service, and does not use your Plume credits. Plume asks WordPress whether a provider can write text; chat does not use it. Ask your developer to set the option plume_text_route to native to switch this off. The provider's own terms and privacy policy apply, and they depend on which provider you connected. Plume installs no plugin and adds no provider. If you want to set one up, Plume's Images and Settings screens link to the Connectors screen, which offers providers from WordPress.org and installs one only when you ask.

**Freemius** (`checkout.freemius.com`, `customers.freemius.com` and `dashboard.freemius.com`): handles the checkout, the customer portal and licence recovery for the separate Plume Pro add-on. You only reach them by following a link on the Upgrade screen (Get Plume Pro) or the Plan & Usage screen (manage your subscription, downloads and invoices, or get your licence key by email), and Plume sends nothing about your site or your account with any of these links. Payment is handled by Freemius, and the plugin never stores payment details. [Terms](https://freemius.com/terms/), [Privacy policy](https://freemius.com/privacy/).

**Ollama** runs on infrastructure you control (default `http://localhost:11434`). No data leaves your network unless you point it at a remote server.

== Installation ==

1. In your WordPress admin, go to **Plugins → Add New Plugin** and search for **Plume AI**.
2. Click **Install Now**, then **Activate**.
3. Open **Plume AI** in the admin menu and start with Chat, the Post generator or SEO. No API key needed.
4. Optional: under **Plume AI → Settings**, add your own Anthropic, OpenAI or Gemini API key, or your Ollama server URL. AI images need an OpenAI or Gemini key, or on WordPress 7.0 and later an AI provider set up under Settings → Connectors, with Automatic chosen as the Image Provider.

To install manually, upload the `plume` folder to `/wp-content/plugins/` and activate it from the **Plugins** screen.

== Frequently Asked Questions ==

= Do I need an API key? =

Not for Chat, the Post generator or AI SEO. Without a key, Chat goes through the Plume managed service using your plan's monthly credits, and so do the Post generator and AI SEO unless an AI provider is connected in WordPress 7.0 or later, in which case they use that provider and none of your credits. AI images need your own OpenAI or Gemini key, or an AI provider connected in WordPress 7.0 and later. Adding your own key is free and removes the credit limit.

= What is a credit? =

Each request to the managed service (a chat reply, a generated draft or an SEO suggestion) uses a small number of credits. Larger models use more. Credits reset every month. With your own API key, there is no credit limit.

= Which AI providers are supported? =

Anthropic Claude, OpenAI, Google Gemini and Ollama (self-hosted). You can configure several and switch between them in the settings or per conversation.

= Does Plume write in my language? =

By default, Plume writes drafts, chat replies, SEO details and image alt text in your site language, which you choose under Settings → General → Site Language. It does not translate your existing posts automatically.

= Are my API keys stored securely? =

Yes. Keys are encrypted (AES-256-CBC) in your WordPress database and only sent to the provider that issued them, never to the Plume managed service or anyone else.

= Is Plume AI GDPR-compliant? =

Content you submit is sent to the AI provider you choose, and, if you have no API key, through the Plume managed service (see External services). If you choose Automatic for images and WordPress has an AI provider connected, your image prompts go to that provider through WordPress instead. If your site has no API key of its own and WordPress has an AI provider connected, the text Plume writes for you (posts, SEO text and image prompt ideas) is sent to that provider through WordPress instead of the Plume managed service, in the same way; chat is not. To keep writing on Plume's own providers, ask your developer to set the option plume_text_route to native. You are responsible for making sure this suits your data protection obligations. Consider listing the Plume privacy policy and your provider's data processing terms in your own privacy documentation. Ollama keeps everything on your own server. Usage sharing is optional, off until you say yes, does not include your site address or content, and can be turned off at any time with "Share usage statistics with Plume" under Settings → Features; Plume adds suggested text to Settings → Privacy for your privacy policy.

= Who can use the AI features? =

Users who can edit posts (Contributors and above) can use Chat, the Post generator and SEO. AI images also need permission to upload files (Authors and above). Only Administrators can change plugin settings.

= Where is the source code? =

All source code, including the uncompiled React files, is at [github.com/niklas-joh/plume-ai](https://github.com/niklas-joh/plume-ai). To rebuild the compiled assets, install Node.js 18+ and run `npm install && npm run build`.

== Screenshots ==

1. The dashboard: quick starts for writing, editing, images and chat, plus your monthly credit usage.
2. The chat assistant with quick actions and model selection.
3. The post generator: describe your post, choose tone and length, get a full draft.
4. AI SEO: see which posts are missing metadata and generate it in one click.
5. AI images: create a featured image from a text prompt with your own OpenAI or Gemini key, or an AI provider connected in WordPress.
6. Settings: choose your default AI and image providers, or add your own API keys.

== Changelog ==

= NEXT_VERSION =
Release Date: NEXT_DATE

* **Chat**: *New*: Give every post a final read before it goes live: see it in full beside the chat, then adjust the title, text or publish date right there.
* **Chat**: *New*: Pick how Plume handles SEO: tell it to ask before it writes titles and descriptions, then read and edit each one on a card before it goes live.
* **Chat**: *Fix*: See the posts Plume writes in the review panel, with a clear message when a change needs another attempt.
* **Post Generator**: *New*: Watch your post appear word by word as Plume writes it, and press Stop at any point to save what you have as a draft.
* **Post Generator**: *Fix*: Keep your credits for genuine results: when the AI returns no text, Plume creates no post and does not count it against your monthly allowance.
* **Dashboard**: *New*: Discover a Plume home screen built around your next step: ask for what you need, follow set-up steps that mark themselves done, and reach your favourite tools in a click.
* **AI services**: *New*: Create posts, SEO text and ideas through any AI provider you have already connected in WordPress, and save your Plume credits for other work.
* **AI services**: *Fix*: See clearly that writing through your connected WordPress AI provider does not use your Plume credits, shown on the Calendar, the Generator and the home screen.
* **AI services**: *Fix*: Chat and create posts using your own Gemini key.
* **AI services**: *Fix*: Ask Plume to edit a post and see its proposed changes ready for your review.
* **Settings**: *New*: Bring all your AI connections into one view: see which providers WordPress already has set up right beside your API keys in Settings.
* **Settings**: *New*: Take full control of what Plume does on your site: set each kind of change to Never, Always ask or Approve all, and grant permission right on the approval card.
* **Settings**: *Fix*: See what Plume may do on your site in a clear table, with Settings content organised under its tabs.
* **Plume Pro**: *New*: Manage your Plume Pro subscription from one place: find or update your licence key, and handle your billing from the Plan and Usage screen.
* **General**: *New*: Get every draft, chat reply, SEO detail and image description in your site's language, with your chosen voice still leading the tone.
* **General**: *New*: See a clear message and an option to use your own API key when your hosting region is not covered by the managed service.
* **General**: *New*: Take charge of your schedule: drag posts to a new day on the calendar, adjust a date and time, send a post back to drafts, or publish a missed post right away.
* **General**: *New*: See all your posts on a calendar by day, spot any that missed their publish time, and start a new post for any free day.
* **General**: *Fix*: See what Plume Pro adds on the Upgrade screen and in the setup wizard, including a larger monthly allowance.
* **General**: *Fix*: See exactly what Plume Pro adds: a larger monthly allowance and access to the larger models on the Plume managed service.

= 2.4.0 =

**New features**

* Choose when your AI-written posts go live by scheduling them from the Post Generator or the chat.
* Ask Plume to rewrite, shorten or expand a paragraph, heading or list from the block toolbar.
* See the proposed changes marked up, refine them with a comment, and accept or reject them without leaving the editor.
* Choose a style for your site's images, such as watercolour or line art, and every new image follows it in your theme's colours.
* Preview how an image will look when shared on social media and how your theme crops it, before you add it to a post.
* Browse your posts as cards on the Images screen, with posts that still need an image shown first.
* Create images with the AI service connected in WordPress 7.0 or later, and set one up from the Images or Settings screen.
* See Chat replies appear word by word as they are written, and stop them at any point.
* Pick up your conversation in the editor sidebar where you left off for each post.
* See Chat offer to write an SEO title or meta description as a starter suggestion when a post still needs one.
* Get sharper Chat replies on the free plan with Claude Sonnet, which uses more of your monthly credits per message.
* See your original SEO title and description alongside the generated suggestions when comparing options.
* Buy Plume Pro from the Upgrade screen and receive your licence and download by email.
* See a summary of what Plume has produced for you this month on the dashboard widget and Upgrade page.
* Generate alt text from your featured image, and see a clear message for any SEO field that could not be saved.
* Remove a saved API key from Settings at any time.
* Choose whether to share usage statistics from a prompt on your dashboard, without your site address or your content.
* Write an image prompt from your post with one click, and keep generated drafts out of the media library until you choose one.

**Bug fixes**

* Keep your site safe when Plume turns AI text into posts, with recent security updates included.
* See a clear message when the managed service cannot serve your site.
* Get a clear message when an image service becomes unavailable.
* Keep your chosen AI model in Chat when you reload the page.
* Create images using the latest OpenAI and Gemini models.

= 2.3.0 =

**New features**

* Suggest next steps after Chat changes a post
* Add Plume to the WordPress command palette
* Count posts that need SEO fields or a featured image
* Show when credits reset and warn before the limit
* Brief the site's content gaps with a next step
* End every result with a next step
* End setup with a first result on the user's own posts
* Let site owners turn off managed-service usage statistics
* Shared header on the Upgrade page and a scoped editor sidebar
* Show what each month produced, per feature

**Bug fixes**

* Gate the Upgrade screen and honour the SEO and Images toggles
* Stop Chat shifting under iOS Safari and make SEO fields readable
* Replace retired OpenAI models
* Drop stale seo_status object cache in get_seo_status
* Show the site-wide credit total the Worker enforces

= 2.2.0 =

**New features**

* Make Plume usable on phones
* Smoother composing, waiting, retry and copy in Chat
* One page header and layout across Plume screens
* Page header on dashboard and chat, 14px base text
* Show human model and plan names instead of ids

**Bug fixes**

* Give the block-editor sidebar clear feedback
* Show real error messages, credit notices and API key problems
* Give long drafts time to finish
* Translate the admin and editor screens
* Register the Usage screen so it can be opened
* Apply the site voice saved in Settings

= 2.1.0 =

**New features**

* Show only enabled managed providers from the Worker config

= 2.0.0 =
First release on WordPress.org.

* Chat assistant, Post generator, AI SEO and AI images, all available on every plan.
* Usage is measured in monthly credits: Free includes 100, Pro Managed 500. Your own API key removes the limit on any plan.
* Choose your provider and model on every plan: Anthropic Claude, OpenAI, Google Gemini or self-hosted Ollama.
* Removed the 30-day trial and the front-end `[plume_chat]` shortcode. Admin and editor tools are unaffected.

Earlier development history: [CHANGELOG.md on GitHub](https://github.com/niklas-joh/plume-ai/blob/main/CHANGELOG.md).

== Upgrade Notice ==

= 2.0.0 =
First WordPress.org release. Usage now uses monthly credits, all features are available on every plan, and the [plume_chat] shortcode has been removed.
