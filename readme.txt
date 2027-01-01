=== Plume AI Agent - Writing, Pages and SEO ===
Contributors: niklasjohansson
Tags: ai, ai writer, content generator, seo, gutenberg
Requires at least: 6.9
Tested up to: 7.2
Stable tag: 2.7.0
Requires PHP: 8.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI agent for WordPress: ask for a page in your theme's look or a blog post, review it before it is saved, and write SEO titles and descriptions.

== Description ==

Write posts and pages, sort out SEO and create images without leaving WordPress. Ask in plain words, check the result, then save it. Plume writes in your site's language.

Start free with Plume credits: chat, post drafts, SEO and images need no API key. On WordPress 7.0 and later, you can use your own Claude API account for writing instead.

= What you can do =

* **Chat** that knows your site and can search your content.
* **Write a post** from a topic or your notes, and review it before it is saved.
* **Create a page** in your theme's look, ready in the WordPress editor. Choose one of six ready-made designs, or let Plume design the page for you on WordPress 7.0 and later. Or give the address of a page on your old website, and Plume writes a new one from its words.
* **Change a page by asking**: new wording, opening hours, a button or a new order, with Undo. For the WordPress editor, plus smaller changes to Elementor 3.31+ pages from Plume's chat. Not for Divi or other page builders.
* **Edit beside your post**: rewrite, shorten or expand any part.
* **SEO**: titles, descriptions, excerpts and image alt text, from one overview of your posts.
* **Images**: create a featured image with Plume credits, your own OpenAI or Gemini key, or an AI connected in WordPress 7.0 and later, and remove the background from a photo in your Media Library.

= Free and Pro =

Plume AI is free, with a monthly allowance of credits. Or use your own Claude, OpenAI or Gemini API key for no credit limit, and pay the provider directly.

Plume Pro is an optional paid add-on: a post calendar, Plan my week (drafts posts for your free days), more page layouts, guided site set-up, updating your contact details across your site, a monthly check for dead links and missing search descriptions, and more monthly credits. Its page tools are built for the WordPress editor rather than page builders. See [wpaimind.com](https://wpaimind.com/) for details and prices.

= Your privacy =

* Nothing is sent to Plume unless you choose Plume credits, turn on usage sharing or connect to remove photo backgrounds.
* Removing a photo's background sends the photo through Plume's service to Cloudflare, whichever AI you write with.
* With Plume credits, request statistics, including your domain, are recorded. You can turn them off in Settings.
* Your content goes to the AI you choose. Chat history stays in your WordPress database, and your own API keys are stored encrypted.

== Screenshots ==

1. Chat: ask in plain words. Plume shows you a post or page before saving it.
2. SEO, written for you: see which posts are missing titles and descriptions, then write them on the same screen.
3. AI that knows your site: Plume reads your site's topics and latest posts and pages before it answers.
4. Create a page: ask for a page and preview it in your theme's look before it is saved.
5. Your choice of AI: choose Claude, OpenAI or Google Gemini.
6. Edit right in WordPress: ask Plume to rewrite a paragraph and compare before and after in the editor.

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

= Can other AI apps work on my site? =

Yes, once you switch it on under Plume AI, Settings, Features. It works through WordPress's own MCP plugin. An app can read your content and suggest changes, which you approve in Plume. Some apps can also show a suggested post inside the conversation, with a button to publish it or save it as a draft. That is off until an administrator allows their own app in the same place, and once it is on, anything holding that app's password can approve its suggestions, so allow only apps you trust. Page changes are still approved on your site. Ask the app to adjust a suggestion that still waits, or to check what became of it. If you share usage statistics with Plume, approved suggestions are counted. What an app reads, including drafts you can see, goes to that app's AI company. Apps on your computer that sign in with a WordPress application password can connect, such as Claude Code, Cursor, VS Code, and Claude Desktop with a small helper program. The Claude and ChatGPT web and phone apps cannot yet. That password opens the whole WordPress account, so use an account with only the rights you want the app to have.

= Where is the source code? =

At [github.com/niklas-joh/plume-ai](https://github.com/niklas-joh/plume-ai). To build the assets, run `npm install && npm run build` (Node.js 18+). The fonts in `assets/samples/fonts/` are Latin subsets of fonts from [github.com/google/fonts](https://github.com/google/fonts), under the SIL Open Font License.

== Changelog ==

= NEXT_VERSION =

Have Plume design pages in the layout and look you choose, create pictures with your Plume credits, and use AI apps like Claude Desktop on your site.

* **Chat**: *New*: See every page change in your own theme right beside the chat, then apply it from there without leaving Plume.
* **Chat**: *New*: Check a proposed post change in the panel beside the chat while keeping the conversation going.
* **Chat**: *New*: Find chat on your site, even if you had switched it off, and choose who can use Plume under Settings, Features.
* **Chat**: *New*: Build your Elementor pages by asking: move sections, remove what does not fit, or add cards and questions that match the ones already there.
* **Chat**: *New*: Ask Plume to change words, links and pictures on any Elementor page, see the result beside the chat, and publish it when you are ready.
* **Chat**: *New*: Enjoy each new post in your own theme beside the chat, with the latest change clearly outlined.
* **Chat**: *New*: Come back to any new draft for up to a week, then save, schedule or publish it straight from where you read it.
* **Chat**: *New*: See exactly what changed in a post, straight from the chat where you gave the go-ahead.
* **Chat**: *New*: Discover the next step for each post, whether SEO details, a featured image or links, suggested right beneath the chat reply.
* **Chat**: *New*: Know how long a post is now and how long it will be after a rewrite, before you approve it.
* **Chat**: *New*: See when text inside shortcodes was left out of a new version of a page.
* **Chat**: *Fix*: Open a proposed post change in the editor and find it already applied, ready to finish and publish.
* **Chat**: *Fix*: Preview every block and picture a chat-proposed change would add, such as a post list or news feed, before giving your approval.
* **Chat**: *Fix*: Ask chat to edit a post and keep links and images in the parts you leave unchanged.
* **Chat**: *Fix*: Ask chat to change a page and check it on that same page, while posts continue to open beside the chat.
* **Chat**: *Fix*: Ask for another change before approving and Plume builds on what you are already reviewing.
* **Chat**: *Fix*: Ask for changes to a new post draft and Plume works from the version in front of you.
* **Chat**: *Fix*: Save a post from chat and keep all quotes, code, links and special characters just as written.
* **Chat**: *Fix*: See a post from chat exactly as it will be saved, before you approve it.
* **Chat**: *Fix*: Get your chat reply even if your connection drops while Plume is writing, it appears as soon as it is ready.
* **Chat**: *Fix*: See on the chat screen which changes need your approval and which are saved straight away.
* **Chat**: Use fewer credits on everyday chat messages, while making a new page takes more.
* **Editor**: *New*: Ask for page changes in the chat beside your editor, pick a section to focus on just that part, and undo with one click, with each request counted as a chat message.
* **Editor**: *New*: Ask Plume to change your whole post or just the paragraph you have selected, and see the edit made in place with one Undo to go back.
* **Editor**: *New*: Chat with Plume beside your post and pick up the same conversation in the editor or on Plume's own screen whenever it suits you.
* **Editor**: *Fix*: Keep your conversation when you open a page or post in the editor, whether you are on a computer or a phone.
* **Images**: *New*: Make featured images with your Plume credits, no key to set up, and see the credit cost before you press the button.
* **Images**: *New*: Remove the background from a photo in your Media Library with one button, free on every plan.
* **Images**: *New*: Pick the AI that makes your pictures, with Google Gemini as the recommended choice, and check or change your selection in Settings.
* **Images**: *Fix*: Keep picture making in check on busy sites, with a shared limit of 100 pictures an hour for an AI connected in WordPress.
* **Images**: *Fix*: Get pictures in the shape you have chosen when using your own OpenAI key.
* **Images**: *Fix*: Use your theme colours with the Duotone, Risograph and Line art looks, each of which keeps its distinctive style.
* **SEO**: *New*: Write SEO details one field at a time and accept or decline each suggestion on its own, so your choices are always yours.
* **SEO**: *Fix*: Write SEO titles and descriptions with Plume and see them applied on your pages when using Slim SEO, SmartCrawl, Squirrly or Jetpack.
* **SEO**: *Fix*: See the SEO titles and descriptions you have saved with All in One SEO, SEOPress, The SEO Framework or no plugin, ready to apply on the SEO screen.
* **SEO**: *Fix*: Generate SEO details with the AI you connected in WordPress and receive a complete reply every time.
* **AI services**: *New*: Publish or save a suggested post from inside some AI apps, once you allow the app in Settings.
* **AI services**: *New*: Ask your AI app to refine its suggestion, and to let you know whether you have approved it.
* **AI services**: *New*: Open your site to AI apps such as Claude Desktop or Cursor, so they can read your content and suggest changes.
* **AI services**: *Fix*: See clearly when the AI connected in WordPress cannot answer, with a pointer to where you can check it.
* **Settings**: *New*: Find Plume straight from the Plugins screen, alongside the rest of your site's tools.
* **Settings**: *New*: See when version 3.0 is planned, at the end of January 2027, and start getting ready at your own pace.
* **General**: *New*: Let Plume design a new page for you on WordPress 7.0 and up: pick one of six layouts and one of eight looks, such as Professional, Playful or Painted, or ask for a surprise.
* **General**: *New*: Choose new fonts, or a page without your header and footer, when Plume designs it for you.
* **General**: *New*: Give chat the address of a page on your old website, or paste its words, and get a new page written from them.
* **General**: *New*: Choose from six ready-made page designs, each with its own layout: Clear, Magazine, Mosaic, Showcase with pictures from edge to edge, Sidebar with a coloured rail beside your words, and Poster with very large type.
* **General**: *New*: Find Plume AI under its new name, Plume AI Agent, your assistant that writes posts, builds pages and handles SEO when you ask.
* **General**: *New*: Decide who on your site can use Plume, from every contributor to administrators only.
* **General**: *New*: Review a change on its card before it is saved when Plume has opened another person's post, even with Approve all turned on.
* **General**: *New*: Include Plume chats in any data export or erasure you run through WordPress, to keep your records complete.
* **General**: *New*: Create more posts with your monthly credits, as each new draft now uses fewer.
* **General**: *New*: Give any page Plume made a new design straight from the editor, while keeping every word, link and picture you have changed.
* **General**: *New*: Adjust a page design's colours, corners, spacing and headings, then save your version to use again.
* **General**: *New*: Pick the design for your next page straight from the chat, with a preview shown in your own theme.
* **General**: *New*: Add a section to a page or swap one layout for another just by asking Plume.
* **General**: *New*: Ask for a new version of a page and get it as a separate draft, leaving your original untouched.
* **General**: *New*: Ask for a page change from the Plume home screen, check what will be different, and apply it in the editor.
* **General**: *New*: Find your way faster in a streamlined Plume menu, with your plan, credits and licence gathered in one Settings screen.
* **General**: *New*: Change any page by asking for new wording, different hours, a new button or a reordered layout, for the whole page or just one section.
* **General**: *New*: Enjoy a warm, clear new look across all your Plume screens.
* **General**: *New*: Ask Plume for a page, see it styled in your theme, then open it in the WordPress editor to finish and publish.
* **General**: *New*: Check a new page at a glance, with the gaps still to fill in and each link shown so you can follow them.
* **General**: *Fix*: Get pages with an opening heading that builds on the page title, so visitors read something useful from the first line.
* **General**: *Fix*: Ask Plume to sort out a title that shows twice on a page it made, and see which of the two comes from your theme.
* **General**: *Fix*: Get times written in digits, such as 8:00, in the pages Plume writes and changes.
* **General**: *Fix*: Ask Plume for a light page from the chat and get one, even when your site's theme is dark.
* **General**: *Fix*: Spot links at a glance in the pages Plume builds, with a clear underline in coloured sections and tables.
* **General**: *Fix*: See a clear button to all your chats on the Plume home screen.
* **General**: *Fix*: Use Write from post on the Images screen for 1 credit when paying with Plume credits.
* **General**: *Fix*: Change a page design and see every quote update with it, including those followed by a line with a comma.
* **General**: *Fix*: See Plume's icons as clear outlines in the WordPress command palette.
* **General**: *Fix*: Keep words and links easy to read on the coloured sections Plume adds to your pages when using the Kubio, Twenty Twenty-One, Go, Twenty Seventeen, Storefront, OceanWP and ColorMag themes.
* **General**: *Fix*: See new pages with a single title, full-width sections and contact forms that fit a phone, on more popular themes.
* **General**: *Fix*: Keep your site connected to Plume, which reconnects by itself when its connection expires.
* **General**: *Fix*: Work in a cleaner Plume, with screens that show your controls and only the notes that matter.
* **General**: *Fix*: See what a suggested edit removes, and receive a warning before a rewrite drops special formatting.
* **General**: *Fix*: Choose which AI writes for you: SEO details, post drafts and picture descriptions all come from the one you pick in Plume.
* **General**: Keep your public pages light for every visitor.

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

Plume AI contacts these services only when you use an AI feature, remove a photo's background, have a page designed with new fonts, give chat the address of a page to write from, choose Plume credits, turn on usage sharing or follow a Plume Pro link.

* **Plume managed service** (`plume-proxy.plumewp.workers.dev`): when you choose Plume credits, it receives your site address and the content each request needs, which can include unsaved, draft or private text, to run the AI, and it records usage statistics including your domain, never prompts or replies. [Terms](https://wpaimind.com/terms-of-service.html), [Privacy policy](https://wpaimind.com/privacy-policy.html)
* **Background removal** (Plume managed service and Cloudflare Images): when you remove a photo's background, whichever AI you write with, Plume's service receives a copy of the photo without its hidden details, and Cloudflare removes the background. Connecting a site for this sends its address. Plume keeps neither the photo nor the result, and records usage statistics including your domain unless you turn them off. Plume: [Terms](https://wpaimind.com/terms-of-service.html), [Privacy policy](https://wpaimind.com/privacy-policy.html). Cloudflare: [Terms](https://www.cloudflare.com/terms/), [Privacy policy](https://www.cloudflare.com/privacypolicy/)
* **New fonts for a designed page** (WordPress.org and Google Fonts): if you ask Plume to design a page and do not keep your theme's fonts, or pick a look with its own fonts, your site's server reads WordPress's font list from `s.w.org` and downloads the chosen font files from `fonts.gstatic.com`, as WordPress's own Font Library does. The requests carry your server's IP address and, like other requests WordPress makes, your site's address. The files are kept on your site, so visitors do not contact Google for these fonts. WordPress.org: [Privacy policy](https://wordpress.org/about/privacy/). Google Fonts: [Terms](https://developers.google.com/fonts/terms), [Privacy and data collection](https://developers.google.com/fonts/faq/privacy)
* **A website you name**: when you give chat a page's address and ask for a new page from it, your site's server opens that one page. That website receives your server's IP address and a request naming Plume and its version, not your site's address. The page's words are then sent to the AI you write with.
* **Usage sharing** (optional, same service): if you agree, it receives details of your setup, feature use and AI request results under a random ID, never your site address or content, so that Plume can be fixed and improved. [Terms](https://wpaimind.com/terms-of-service.html), [Privacy policy](https://wpaimind.com/privacy-policy.html)
* **Anthropic**: receives your prompt and the content it needs when you write with Claude through your key, WordPress or Plume. [Terms](https://www.anthropic.com/legal/commercial-terms), [Privacy policy](https://www.anthropic.com/legal/privacy)
* **OpenAI**: receives your prompt and the content it needs when you write with your own key, or make images with your key or through WordPress. [Terms](https://openai.com/policies/terms-of-use), [Privacy policy](https://openai.com/policies/privacy-policy)
* **Google Gemini**: receives your prompt and the content it needs when you write with your own key, or make images with your key or through WordPress. [Terms](https://ai.google.dev/gemini-api/terms), [Privacy policy](https://policies.google.com/privacy)
* **Cloudflare Workers AI**: when you make an image with Plume credits, it receives the description, look and shape to check and make the image, and neither Plume nor Cloudflare keeps them afterwards unless the law requires it. [Terms](https://www.cloudflare.com/terms/), [Privacy policy](https://www.cloudflare.com/privacypolicy/)
* **Other AI connected in WordPress**: if you choose it for images, WordPress sends it your image description under that provider's own terms and privacy policy.
* **Freemius**: handles Plume Pro checkout and accounts when you follow those links, and Plume sends it nothing about your site with them. [Terms](https://freemius.com/terms/), [Privacy policy](https://freemius.com/privacy/)
* **Ollama**: runs on your own server, so nothing leaves your network unless you point it elsewhere.
