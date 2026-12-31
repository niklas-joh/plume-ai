# Theme and plugin compatibility checks

These checks answer one question: does a change break Plume on a popular theme, or beside a popular
plugin?

Each theme or plugin is tried twice, on the base version and then on the changed one, with the same
download, the same content and a fresh copy of the test site's database. Only what is **new** with
the change fails. A fault a theme or plugin has on its own is there both times, so it does not fail
the pull request. The checks make no AI calls and need no keys.

The `Compatibility checks` workflow runs them on every pull request that is ready for review and
changes the plugin or these checks.

## What is looked at

**Themes** (with Contact Form 7 switched on): one page in each of Plume's designs and one ordinary
page, on a laptop and a phone.

- The page title is not printed above the page's own heading.
- The opening heading shows once and is not squeezed into a narrow column. Sidebar keeps its headings
  in a rail, so there the column beside the rail is measured.
- Every section shows.
- The page does not scroll sideways.
- Form fields can be seen and fit the screen.
- No script errors, and no new accessibility faults in the page's content.

**Plugins** (one at a time, then ten together):

- Plume's Chat, SEO, Images and Settings screens open.
- A setting saves, the editor saves a post, and Plume's REST routes answer.
- An ordinary public page is unchanged.
- A saved SEO title and description reach the public page.
- With Contact Form 7 the form shows and fits a phone; an Elementor page is left alone by SEO, and a
  change to it from chat can be shown, published and put back.
- No PHP errors.

## Reading a result

The report is on the workflow run's summary page. Each row names the theme or plugin, where the
fault shows, what it is, and how often it was seen before and now. Pictures of the failing cases,
before and after, are in the run's downloads.

**Not checked** means something could not be downloaded, loaded or set up on either version, such
as a screen that does not open on both. It is never counted as a pass. The run fails if more than a
quarter of the list could not be checked at all, or if something on the built-in theme, or with no
plugins, could not be loaded or set up.

A new page design has no page on the base to compare with, so a fault that the ordinary page on the
same theme also has is not counted for it.

Plume Pro is not covered.

## Before a release

`release-checks.yml` runs the same checks when a release is started, and when it is started by hand.
The base is the release WordPress.org offers and the other side is the zip about to be released, with
every theme and plugin in `list.json`. The release's own `seed.php` and fixtures, taken from its tag,
are used when this checkout's no longer fit it. Plume 2.7.0 and earlier cannot make the pages the theme
checks look at, so themes are first compared on the second release after 2.7.0, one release before a
theme fault can stop a release.

For the first two releases after 2.7.0 a fault only reports. From the third, it stops the release.

```bash
node tests/Compat/run.mjs plugins --released --head dist/plume-2.8.0.zip --full
```

## The weekly check

The `Weekly compatibility` workflow runs every Saturday on main. It asks a different question: has a
new release of WordPress, a theme or a plugin broken Plume?

- It tries every theme and plugin in `list.json`, with their newest releases, on the oldest WordPress Plume
  supports, on the newest, and on the coming one when a beta or release candidate is out.
- One issue labelled `compat-weekly` says what it found, one row for each theme or plugin and
  problem. It is open while there is a fault or something could not be looked at, and closed when
  everything was checked and is clean. The repository's weekly maintenance run reads it and fixes
  what it lists.
- A fault is **new** when there is more of it than in last week's report. What a theme's own ordinary
  page has too is the theme's, not Plume's, and only what is new there is listed, for information.
- What could not be checked this week keeps last week's faults, so a failed download never looks like
  a fix.
- The issue holds only words written in `weekly-issue.mjs` and `weekly.mjs`, names from `list.json` and version numbers. The
  messages and pictures are in the run's downloads. They come from other people's code, so read them
  as data.

To see what a change would report, start the workflow by hand on its branch and read the log of the
`Preview` job. It writes no issue.

## Running them yourself

You need PHP with SQLite and GD, Node, and a checkout of the version to compare with.

```bash
git worktree add /tmp/base origin/main
npx playwright install chromium
node tests/Compat/run.mjs themes --base /tmp/base
node tests/Compat/run.mjs plugins --base /tmp/base --only woocommerce,wordpress-seo
```

`--base` and `--head` also take a built plugin folder or a release zip.

The downloaded themes and plugins run on your machine, as you. The test sites are started without
the shell's keys and tokens, but code running as you can still read them, and your files. Run this
only where no credentials are stored in files or exported in the shell.

The report and pictures are written to `.artifacts/compat/`. In a cloud session, set
`COMPAT_CHROMIUM=/opt/pw-browsers/chromium` to use the browser already there.

The test sites are the throwaway ones of the `plume-verify` skill: WordPress on SQLite, served by
PHP, with no outside requests.

## Changing the list

`list.json` holds the themes, the plugins and the ten that are tried together. `themes` and
`plugins` run on every change. The weekly run adds those under `more`. Add a wordpress.org folder
name. The weekly issue names popular ones that are missing. A plugin that needs its own set-up before it does anything should get that set-up in
`seed.php`, or the check passes without testing it.

## Things to know

- Versions are the current releases on wordpress.org, so a theme or plugin update can change what is
  found. Both sides get the same download, so it does not fail a pull request by itself unless the
  change and the update clash.
- All in One SEO needs one MySQL function that SQLite lacks, which `sqlite-fixes.php` adds.
- With Classic Editor on, Plume's design choice answers 403, because it cannot make pages there, so
  that one answer is not counted.
- Other plugins' own admin notices are hidden before a Plume screen is measured for sideways scroll.
- The theme's ordinary page has a link in its words, so how a theme styles links is not blamed on a
  made page.
