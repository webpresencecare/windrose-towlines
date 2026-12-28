# Windrose Towlines - Network Content

> Part of **[the Windrose Suite](https://www.webpresencecare.com/windrose/)**: WordPress for networks of sites, private by default, multilingual if you want it, free for everyone. Each Windrose plugin and theme works on its own.

Network content for WordPress multisite networks, part of the Windrose Suite. A site lists posts of other sites of its network in a Query Loop of [Advanced Query Loop](https://wordpress.org/plugins/advanced-query-loop/). The posts stay on their own site: nothing is copied, imported or fetched by RSS, and a click opens the post on its own site. Network administrators decide which site may read which sites, with **reading groups**.

Requires WordPress 7.2, PHP 8.4 and Advanced Query Loop (tested with Advanced Query Loop 6.0.0). Network-activated only. Works with or without Multisite Language Switcher; with Windrose Sabir, a reading group can follow a language group.

## What it does

- **Reading groups** (Network Admin, Settings, Windrose Towlines): each group has reading sites (they may list), shared sites (they are read) and post types. Reading and shared sites can be chosen one by one, be every site of the network (new sites join on their own), or a Windrose Sabir language group; shared sites can also be the shared sites of other groups, so "All artists" can read "Rock" and "Jazz", and a band added to "Rock" appears in both. A group cannot end up reading itself. A site may be in several groups.
- **In the block editor**: Advanced Query Loop's "AQL: Extensions" panel gets a **Network content** control on sites that may read others: the groups to read and, optionally, only some of their sites. The editor keeps showing this site's posts (the block editor reads posts by ID from the current site only); preview the page to see the network list.
- **On the site**: the Query Loop lists the newest posts (or the latest modified) of the chosen sites, with the Query Loop's own design (Post Title, Post Date, Featured Image, Excerpt and so on render each post on its own site). Each item says its language (`lang`, and `dir` for right-to-left languages) when it differs from the page, and its links carry `hreflang`. Pagination, Query Total and No Results count the network list.
- **Only public content**: published posts without a password, of the group's post types, from public sites. Drafts, private posts and password-protected posts are never listed.
- **Which sites are read**: a shared site is read while it is public in WordPress's own sense, that is, its "Search engine visibility" setting (Settings, Reading) does not discourage search engines (`public = 1` in the network's list of sites), and it is not archived, spam or deleted. So a site that discourages search engines is left out of every list and feed, even with published posts. The other way round, a site that another plugin hides from visitors (a login wall, a maintenance page) is still listed as long as that setting allows search engines: choose the shared sites with this in mind.
- **Items are rendered by the reading site**: each post is read on its own site, but with the plugins and the theme of the site that shows the list. What a plugin active only on the shared site adds or restricts (its shortcodes and blocks, its access rules) does not apply to the list.
- **Taxonomy filters across sites, by slug**: the Query Loop's own filters (`taxQuery`, include and exclude) and Advanced Query Loop's taxonomy query (`tax_query`: IN, NOT IN, AND, EXISTS, NOT EXISTS, relation AND or OR, with or without children) apply to the network list. The reading site's chosen terms are turned into slugs and matched on every shared site by slug, so the reading site needs a term with the same slug (its name may differ: "News" here, "Actualités" on the French site, both `news`). As on a list of this site's posts, Advanced Query Loop's taxonomy query replaces the Query Loop's when the block has one, and a term this site does not have matches nothing (IN) or is ignored (NOT IN, AND).
- **An RSS feed per reading group**: with the group's "RSS feed" setting on, each of its reading sites offers the newest posts of the shared sites at `<site address>/feed/towlines/<group ID>/` (plain permalinks: `?feed=towlines&windrose_towlines_feed=<group ID>`). Same rules as the lists (published, password-free, public sites, the group's post types); as many items as the reading site's "Syndication feeds show the most recent"; each item with its title, link and guid on its own site, date, author, categories and tags, its language (`dc:language`) and its **excerpt only**, never the full content. Core sends Last-Modified, ETag and 304 answers from the newest change among the group's posts.
- **Advanced Query Loop's other settings** that apply to the network list: post types (several), order by date or modified date, items per page, offset. Settings that point to posts of the current site (exclude the current post, include or exclude posts, post parent) and meta queries do not apply to other sites. Advanced Query Loop's dynamic placeholders (`{aql:...}`, new in its version 6.0 and offered for meta query values) are not resolved in a network list: a term filter holding one matches nothing (IN) or is ignored (NOT IN, AND), as for any term this site does not have.

Examples: a global site listing the news of a hundred language sites; a headquarters reading every zone while each zone's main site reads its own branches; a record label listing the news of its musicians' sites, with a "Rock bands" site reading the rock band sites only.

## How it stays fast

A small **network index** (`{base_prefix}windrose_towlines_index`) holds one row per published post of a shared post type on a shared site: site, post ID, post type, dates and term slugs, never content. A page of a list is chosen with two indexed queries, whatever the number of sites or posts; then each site present on the page is read once (one switch, its caches primed) to render its items. For visitors who are not logged in, the rendered list is cached on the reading site (feeds for everyone) and rebuilt when a site of its groups publishes, updates or removes a post or changes its terms. A taxonomy filter reads the term slugs of the rows the indexed post types and sites already chose (no extra query). Measured with version 0.1.0 (before the index kept term slugs, so without a taxonomy filter) on a test network of 100 sites and 10,000 posts: choosing a page took 1 to 5 ms, page 1 or page 30, and a whole page of 10 items from 10 sites about 30 ms without any object cache.

The index follows every post change (publish, update, unpublish, trash, delete, password, post type), every change of a post's terms, a term's slug edit or deletion, and every group change on its own; sites added to a group are filled in the background (WP-Cron, 20 sites per run). After changes made outside WordPress (a database import, for example), **Rebuild the index** on the network screen or `wp windrose-towlines rebuild`; `wp windrose-towlines check` compares the index with the posts.

## Data

| Name | Where | What |
|---|---|---|
| `windrose_towlines_groups` | network option | The reading groups: `{ id, label, readers, sources, post_types, feed }`; members `{ all, sites, languages, groups }` |
| `windrose_towlines_network` | network option | `{ delete_data }`: whether deleting the plugin deletes the groups |
| `{base_prefix}windrose_towlines_index` | network table | `site_id`, `post_id`, `post_type`, `post_date_gmt`, `post_modified_gmt`, `terms` (`" taxonomy:slug taxonomy:slug "`, core's internal taxonomies left out) |
| `windrose_towlines_db`, `windrose_towlines_shared`, `windrose_towlines_queue`, `windrose_towlines_changed` | network options | Index schema version (2 since 0.2.0: the `terms` column), sites and post types indexed, sites waiting to be filled, change counters per group |
| `windrose_towlines_upgrading` | site transient | An upgrade of the index table is running (one minute at most) |
| `windrose_towlines_post_types` | site meta | The site's public post types, recorded when its admin loads (offered on the network screen) |
| `windrose_towlines_list_*` | transients of reading sites | Rendered lists for visitors who are not logged in, and feeds (`windrose_towlines_list_feed_<group ID>`), one day at most |
| `windrose_towlines_feed` | query var | The group of a feed (`feed=towlines`); rewrite rule `feed/towlines/([0-9]+)/?$` on every site |
| `query.windroseTowlines` | Query Loop block attribute | `{ groups, sites }` chosen in the editor |

Schema upgrades (0.1 to 0.2): the table is altered on the first request after the update (one request at a time), then every shared site is filled again in the background, which writes the terms of the rows already there; until a site is filled again, taxonomy filters see its posts without terms. A first install still happens only on activation, in Network Admin, WP-Cron or WP-CLI.

Hooks: WP-Cron events `windrose_towlines_fill` and `windrose_towlines_resync`. REST: `windrose-towlines/v1` (`/groups`, `/sites`, `/index/rebuild`, `/settings`), for network administrators only. WP-CLI: `wp windrose-towlines rebuild|check|status`.

Uninstall: the index table, its options, the post type records and the cached lists always go; the reading groups only when "Also delete the reading groups" is on.

## Privacy

Windrose Towlines keeps no personal data and sets no cookies. It reads only published, public posts of the same network, on the server; its index holds, for each of them, the site, the post ID, the post type, the dates and the slugs of its terms, never its content or its author.

## Outside services

- **GitHub** (`api.github.com` and its download host): the server checks the plugin's releases for updates, about twice a day, and downloads a release when you update. No site or visitor data is sent.

## Releasing

1. Set the version in the plugin header and the `WINDROSE_TOWLINES_VERSION` constant (and in `stubs/constants.php`, `package.json`, `readme.txt`); `npm run build`; run the checks; commit.
2. Wait for the green CI run of that commit, then tag `vX.Y.Z` and push the tag. `.github/workflows/release.yml` builds `windrose-towlines.zip` with `bin/build-zip.sh` and publishes the release. Its notes start with the `Requires at least` and `Requires PHP` headers of `windrose-towlines.php`, which the updater reads (the workflow fails when one is missing or is not a version of two or three numbers). The release is a draft first: the workflow reads its notes back and publishes it only when the two lines are there, each on its own; otherwise it stays a draft, which no site sees.

## Development

JavaScript in `src/admin` (built into `build/admin`, committed): `network` (the network screen, React with WordPress components and DataViews, bundled: WordPress does not provide it) and `editor` (the Network content control, a fill of Advanced Query Loop's `AQLControls` slot). After every build, `bin/guard-build.mjs` adds the direct access guard to the generated PHP files, and `bin/third-party-notices.js` writes `build/third-party-notices.txt`: the npm packages whose code webpack put into the built files (`webpack.config.js` adds that list to wp-scripts' own configuration), each with its version, license and license text.

```
npm install
npm run format
npm run build
npm run lint:js
npm run lint:style
```

PHP checks (`composer install` brings the tools):

```
vendor/bin/phpcs --standard=phpcs.xml.dist
vendor/bin/phpstan analyse -c phpstan.neon.dist
bash bin/install-wp-tests.sh /tmp/wp-tests           # the newest WordPress release and its test library (WP_BUILD=nightly: the nightly); DB_NAME, DB_USER, DB_PASSWORD, DB_HOST
export WP_TESTS_DIR=/tmp/wp-tests/develop/tests/phpunit WP_TESTS_CONFIG_FILE_PATH=/tmp/wp-tests/wp-tests-config.php
vendor/bin/phpunit                              # multisite
vendor/bin/phpunit -c phpunit-single.xml.dist   # single site
```

PHPUnit runs on its own test database, never on a site's data; Advanced Query Loop is not needed there (the tests write the block markup it saves).

**Browser tests.** The Playwright tests in `tests/e2e/` are not run on GitHub, and this repository has no Playwright configuration. To run them you need `@playwright/test` (`npm install` brings it, with `@wordpress/scripts`) and `@axe-core/playwright`, which you install yourself; a Playwright configuration of your own (`testDir` this folder, `baseURL` the main site's address, and the stored login of a network administrator); and WP-CLI (`wp`) on the same machine, working on that network. The tests read one environment variable, `WINDROSE_E2E_WP_PATH` (the WordPress folder; without it WP-CLI finds WordPress from the folder the tests run in). They expect a test network, never a live one: a subdirectory network with pretty permalinks whose main site is in English, with a site `/fr/` whose language is French (`fr_FR`) and a site `/ar/` whose language is Arabic (`ar`), both open to search engines, and with Windrose Towlines and Advanced Query Loop active for the network (without them every test is skipped). They create and delete their own posts, pages and categories on the three sites and one reading group, put the reading groups back as they were, and rebuild the index at the end.

**Translations.** `languages/windrose-towlines.pot` is the template translators start from, made with WP-CLI from the PHP files and the built scripts. Refresh it after `npm run build` when texts have changed, from the plugin's folder:

```
wp i18n make-pot . languages/windrose-towlines.pot --exclude=node_modules,vendor,tests,src,bin,stubs,dist --headers='{"Report-Msgid-Bugs-To":"https://github.com/webpresencecare/windrose-towlines/issues"}'
```

On GitHub (`.github/workflows/ci.yml`, every push to `main` and every pull request): php -l on PHP 8.4, 8.5 and 8.6, PHPCS, PHPStan (PHP 8.4), JavaScript and style lint with a fresh build equal to the committed `build/`, PHPUnit multisite and single site on PHP 8.4, 8.5 and 8.6, each against the newest WordPress release and the nightly. Playwright stays local (it needs a running network).

## Status

Updates come from this repository's GitHub releases, with no opt-in: when WordPress checks for plugin updates, the bundled update library asks GitHub's API (api.github.com) for the latest release, sending the repository name and a "Windrose" User-Agent, nothing about the site (answers are kept 12 hours). The download comes from one of GitHub's file hosts (objects.githubusercontent.com, release-assets.githubusercontent.com or github-releases.githubusercontent.com) and is checked against the sha256 digest GitHub publishes before it is installed. A release that needs a newer WordPress or PHP than the site has is not installed: WordPress refuses it where it checks, and the plugin's updater refuses the download in every other case. The plugin is not on wordpress.org.

## Security

Please report vulnerabilities privately, never in a public issue: see [SECURITY.md](SECURITY.md).

## Contributing

Reviews, tests and issues are welcome: see [CONTRIBUTING.md](CONTRIBUTING.md).

## How this code is written

I write this plugin with Claude Code (Anthropic's AI coding assistant): I design each feature, test it on real sites and review every release. Commits written with Claude say so in a `Co-Authored-By` line. Human review is especially welcome.

## License

GPL-2.0-or-later. The built scripts contain code of npm packages under their own licenses (most of them MIT): `build/third-party-notices.txt`, also in the release zip, names each one with its version and its license text.
