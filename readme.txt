=== Plume AI - AI Writing, Pages and SEO ===
Contributors: niklasjohansson
Tags: ai, ai writer, content generator, seo, gutenberg
Requires at least: 6.9
Tested up to: 7.2
Stable tag: 2.7.0
Requires PHP: 8.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI writer for WordPress: ask for a page in your theme's look or a blog post, review it before it is saved, and write SEO titles and descriptions.

== Description ==

Write posts and pages, sort out SEO and create images without leaving WordPress. Ask in plain words, check the result, then save it. Plume writes in your site's language.

Start free with Plume credits: chat, post drafts, SEO and images need no API key. On WordPress 7.0 and later, you can use your own Claude API account for writing instead.

= What you can do =

* **Chat** that knows your site and can search your content.
* **Write a post** from a topic or your notes, and review it before it is saved.
* **Create a page** in your theme's look, ready in the WordPress editor.
* **Change a page by asking**: new wording, opening hours, a button or a new order, with Undo. For the WordPress editor, plus smaller changes to Elementor 3.31+ pages from Plume's chat. Not for Divi or other page builders.
* **Edit beside your post**: rewrite, shorten or expand any part.
* **SEO**: titles, descriptions, excerpts and image alt text, from one overview of your posts.
* **Images**: create a featured image with Plume credits, your own OpenAI or Gemini key, or an AI connected in WordPress 7.0 and later.

= Free and Pro =

Plume AI is free, with a monthly allowance of credits. Or use your own Claude, OpenAI or Gemini API key for no credit limit, and pay the provider directly.

Plume Pro is an optional paid add-on: a post calendar, Plan my week (drafts posts for your free days), more page layouts, guided site set-up, updating your contact details across your site, a monthly check for dead links and missing search descriptions, and more monthly credits. Its page tools are built for the WordPress editor rather than page builders. See [wpaimind.com](https://wpaimind.com/) for details and prices.

= Your privacy =

* Nothing is sent to Plume unless you choose Plume credits or turn on usage sharing.
* With Plume credits, request statistics, including your domain, are recorded. You can turn them off in Settings.
* Your content goes to the AI you choose. Chat history stays in your WordPress database, and your own API keys are stored encrypted.
* Plume adds suggested wording for your privacy policy under Settings → Privacy.

== Installation ==

1. Go to **Plugins → Add New Plugin**, search for **Plume AI**, then install and activate it.
2. Open **Plume AI** in the admin menu and choose how to connect.

== Frequently Asked Questions ==

= Do I need an API key? =

Not with Plume credits: they cover chat, post drafts, SEO and images, with a daily limit on images. On WordPress 7.0 and later, you can write with your Claude API account instead, under Settings → Connectors. Images then need an OpenAI or Gemini key, or an image AI connected in WordPress 7.0 and later.

= What is a credit? =

Each request to Plume's service uses a few credits, more for larger models. They reset every month. Your own AI account uses none.

= Which AI providers are supported? =

Claude, OpenAI and Google Gemini. Ollama works on sites that already use it, and can be added on WordPress 6.9.

= I use my own Claude key or Ollama. What changes? =

Nothing in this version. Version 3.0, planned for the end of January 2027, is still to come. From then on Plume will need WordPress 7.0, and saved Claude keys and Ollama will stop working. To get ready, set up Claude under Settings → Connectors. OpenAI and Gemini keys are not affected. Sites on WordPress 6.9 keep their current version but get no further updates.

= Who can use the AI features? =

Anyone who can edit posts (images also need permission to upload files). Administrators can limit this in Settings.

= Where is the source code? =

At [github.com/niklas-joh/plume-ai](https://github.com/niklas-joh/plume-ai). To build the assets, run `npm install && npm run build` (Node.js 18+).

== Screenshots ==

1. Chat: ask in plain words. Plume shows you a post or page before saving it.
2. SEO, written for you: see which posts are missing titles and descriptions, then write them on the same screen.
3. AI that knows your site: Plume reads your site's topics and latest posts and pages before it answers.
4. Create a page: ask for a page and preview it in your theme's look before it is saved.
5. Your choice of AI: choose Claude, OpenAI or Google Gemini.
6. Edit right in WordPress: ask Plume to rewrite a paragraph and compare before and after in the editor.

== Changelog ==

= 2.7.0 - 2026-12-25 =

Connect Claude through your WordPress AI connector, get more chat for your Plume credits, and enjoy refinements across chat, SEO and settings.

* **Chat**: *New*: Pick the Claude model that writes your new chats when you use your own Claude account in WordPress.
* **Chat**: *New*: Get image descriptions written straight from the picture itself when you use your own Claude account connected in WordPress.
* **Chat**: *New*: Bring your own Claude account to Plume and chat your way, keeping Plume credits as an option, and switch between them whenever you like.
* **Chat**: *New*: Create posts and SEO details using newer AI models through the provider you connect in WordPress, billed at that provider's own rates.
* **Chat**: *Fix*: Keep all of your text when you create or change posts and pages from chat.
* **Chat**: *Fix*: See when a reply stops early because it reached the length limit, with clear guidance on what to ask next.
* **Chat**: *Fix*: Choose what Chat can read under Post Type Access, including media and products, and have its searches, summaries and post picker follow your choice.
* **Chat**: *Fix*: See post titles exactly as you wrote them when you add a post to Chat.
* **Chat**: *Fix*: Know straight away when one of your changes needs requesting again.
* **Chat**: *Fix*: Carry on chatting in a tab you left open, even overnight.
* **Chat**: *Fix*: Work comfortably in right-to-left languages, with mirrored screens and arrows that point the right way.
* **Chat**: *Fix*: Keep your page layouts safe, as Chat points you to the right editor for designed pages and saves a revision before making any change.
* **Chat**: *Fix*: Keep special characters just as you typed them when you reopen a chat.
* **Editor**: *Fix*: Read Ask Plume's suggested changes comfortably on a phone and in high contrast mode.
* **SEO**: *Fix*: Keep the location of your photos private when Plume writes alt text from your pictures.
* **SEO**: *Fix*: Improve your SEO and images from a phone, and give Authors the ability to work on their own posts.
* **SEO**: *Fix*: Ask Chat to write your SEO titles, descriptions and featured image alt text on any plan, then save them to your post or review them before they go live.
* **Dashboard**: *Fix*: See your monthly credits in the same clear bar on every screen.
* **Settings**: *New*: Keep using your saved Claude key or Ollama server for now, and get ready for the upcoming version 3.0 whenever it suits you, straight from the new notice.
* **Settings**: *New*: You can now use your WordPress AI connector for Claude in Plume, instead of managing multiple keys for different plugins (WordPress 7.0 or later).
* **Settings**: *New*: Stay in charge of where your text goes: if you remove the key or Ollama server Plume writes with, it asks an administrator to pick the new connection.
* **Settings**: *Fix*: Change several settings at once and save them all with one button.
* **Settings**: *Fix*: Choose your features from a shorter, clearer list in Settings.
* **General**: *Fix*: Get more from your credits in longer chats, as reused text counts for half as much when you write with Claude Sonnet 5.5.
* **General**: Start a chat for fewer Plume credits, even after a short break.

= 2.6.0 - 2026-12-23 =

Write whole posts from chat, which Plume now opens straight into, with free monthly credits and clearer reviews of every change.

* **Chat**: *New*: Write a full post from chat with the AI provider you have already connected in WordPress, without spending a single Plume credit on the draft.
* **Chat**: *New*: Find the post form right in chat, shape the tone and length to suit your site, and read through the draft before anything is saved, including from a day on your Calendar.
* **Chat**: *New*: Draft a complete post from chat for a set credit price, and read it through before Plume saves a thing.
* **Chat**: *New*: Discover ideas for writing, improving and checking your posts in one tap: Plume opens straight into chat, ready the moment you arrive.
* **Chat**: *New*: Enjoy free monthly credits from day one: connect to Plume when you are ready, with no API key to set up.
* **Chat**: *New*: Pick your chat model and provider once in Settings, and find your choice there whenever you need to check or update it.
* **Chat**: *New*: Bring your plan, credits and licence together on one page, with everything about your Plume account in one clear place.
* **Chat**: *New*: See each step Plume takes on your site as it works, and bring the full list back up under any reply.
* **Chat**: *Fix*: Keep every backslash in your saved posts, SEO details and image text, with the assistant touching only the post types you have chosen.
* **Chat**: *Fix*: Pick your next step from clear buttons after a chat changes a post.
* **Chat**: *Fix*: See each field change once in the review, with only the fields you are allowed to edit being saved.
* **Chat**: *Fix*: See what Plume has already saved if the AI service stops part of the way through.
* **Chat**: *Fix*: Review proposed changes one at a time, with a clear note on what to ask for next.
* **Chat**: *Fix*: See link, image and formatting changes clearly marked when you review an update, alongside every paragraph added or removed.
* **Chat**: *Fix*: See the title, status and extra fields an edit will change before you approve it, on pages as well as posts.
* **Chat**: *Fix*: Ask about your latest post and Plume picks the most recent one by date.
* **Chat**: *Fix*: Get chat answers based on your own site, read fresh at every message, so replies draw on your real posts, pages and details and say so when your site does not hold the answer.
* **Chat**: *Fix*: Ask for a new post in German or Swedish and get a draft ready to review.
* **Editor**: *Fix*: Review and approve Plume's suggested changes to a post right in the editor sidebar.
* **SEO**: *Fix*: Get SEO titles and descriptions sized to fit search results.
* **AI services**: *Fix*: Write with your connected AI provider, with the confidence that each paid request is sent just once.
* **Plume Pro**: *New*: Find the Calendar in Plume Pro, the paid add-on, while scheduling a post as you review it stays free and all your scheduled posts keep their dates.
* **General**: *Fix*: Keep your Plume Pro settings when you remove and reinstall Plume AI.
* **General**: *Fix*: Delete Plume AI from a multisite network and its settings and chats are removed from every site.
* **General**: *Fix*: See the credits you have left as the Plume service counts them.
* **General**: *Fix*: Keep your paid plan active straight away when you complete plan setup.
* **General**: *Fix*: Open the SEO and Images screens faster, and serve every page of your site with less server work.
* **General**: *Fix*: Update to keep your site safe, with the latest security improvement in how Plume AI turns drafts into blocks.

Earlier development history: [CHANGELOG.md on GitHub](https://github.com/niklas-joh/plume-ai/blob/main/CHANGELOG.md).

== External services ==

Plume AI connects to these services only when you use an AI feature, choose Plume credits or turn on usage sharing. More detail is in the [Plume privacy policy](https://wpaimind.com/privacy-policy.html).

= Plume managed service =

Runs AI requests when you choose Plume credits (`plume-proxy.plumewp.workers.dev`).

* **Sent:** your site address when you register. With each request, your prompt and the content it needs, such as the post or page you are working on (including unsaved changes), your site's name, tagline and address, recent post and page titles, contact form names, and images or their details. Plume Pro tools also send text from your posts and pages, which can include drafts and private ones. Content is passed to the AI provider and not stored by the service.
* **Recorded:** your domain (and any folder in your site address), country, plan, feature, screen, AI model, token and credit counts, timings and outcome, never prompts or replies. Kept by Cloudflare for up to 90 days, then in Google Cloud (EU) for up to 2 years. Cloudflare also processes your IP address to deliver requests and limit abuse. You can turn the statistics off under Plume AI → Settings → Features.
* [Terms](https://wpaimind.com/terms-of-service.html), [Privacy policy](https://wpaimind.com/privacy-policy.html)

= Usage statistics (optional) =

Sent about once an hour to the same service, only if you agree when first opening Plume or in Settings: a random install ID, versions, language, plan, types of AI set up, features and setup steps used, upgrade link clicks, deactivation, and the model, outcome, timing and token counts of AI requests. Never your site address, content, keys, names or email addresses. Kept as above. Turning it off stops sending at once. [Terms](https://wpaimind.com/terms-of-service.html), [Privacy policy](https://wpaimind.com/privacy-policy.html)

= Anthropic, OpenAI and Google Gemini =

Claude writes through your key, WordPress or Plume. OpenAI and Gemini write with your key, and make images with your key or through WordPress. Each receives your prompt and the content listed above, including a small copy of the image when alt text is written.

* Anthropic: [Terms](https://www.anthropic.com/legal/commercial-terms), [Privacy policy](https://www.anthropic.com/legal/privacy)
* OpenAI: [Terms](https://openai.com/policies/terms-of-use), [Privacy policy](https://openai.com/policies/privacy-policy)
* Google Gemini: [Terms](https://ai.google.dev/gemini-api/terms), [Privacy policy](https://policies.google.com/privacy)

= Cloudflare Workers AI =

Where Plume offers pictures with Plume credits, your description, chosen look and shape go to Cloudflare, which checks and makes the picture. Neither Plume nor Cloudflare keeps them afterwards, unless the law requires it. [Terms](https://www.cloudflare.com/terms/), [Privacy policy](https://www.cloudflare.com/privacypolicy/), [data handling](https://developers.cloudflare.com/workers-ai/platform/data-usage/)

= AI connected in WordPress =

If you choose Claude through WordPress, or an image AI connected there, WordPress sends the content above to that provider under its terms and privacy policy. Plume never copies your credentials.

= Freemius =

Handles Plume Pro checkout and accounts, only if you follow those links in Settings. Plume sends nothing about your site with them. [Terms](https://freemius.com/terms/), [Privacy policy](https://freemius.com/privacy/)

= Ollama =

Runs on your own server, so nothing leaves your network unless you point it elsewhere.
