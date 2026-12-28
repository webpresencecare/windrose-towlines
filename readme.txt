=== Windrose Towlines - Network Content ===
Contributors: patricia70
Tags: multisite, network, query loop, multilingual, aggregation
Requires at least: 7.2
Tested up to: 7.2
Requires PHP: 8.4
Stable tag: 0.2.7
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Network content for multisite: list posts of other sites in an Advanced Query Loop, by reading groups set in Network Admin.

== Description ==

A site lists posts of other sites of its network in a Query Loop of Advanced Query Loop, with the Query Loop's own design. The posts stay on their own site: nothing is copied, imported or fetched by RSS, and a click opens the post on its own site. A reading group can also offer an RSS feed of the newest posts on each of its reading sites.

Network administrators decide who reads whom, with **reading groups** (Network Admin, Settings, Windrose Towlines): reading sites, shared sites and post types. Sites can be chosen one by one, be every site of the network, a Windrose Sabir language group, or the shared sites of other groups ("All artists" reads "Rock" and "Jazz"). A site may be in several groups: headquarters can read every zone while each zone's main site reads its own branches.

In the block editor, Advanced Query Loop's "AQL: Extensions" panel gets a **Network content** control on sites that may read others. The editor keeps showing this site's posts; preview the page to see the network list.

On the site:

* The newest (or latest modified) posts of the chosen sites, one page at a time; pagination counts the network list.
* Each item says its language when it differs from the page (with the right direction for Arabic, Hebrew and other right-to-left languages), and its links carry hreflang.
* Taxonomy filters of the Query Loop or of Advanced Query Loop apply on every site, by term slug: choose this site's "News" category to list the posts of every site's category with the slug `news`.
* Only published posts without a password, from public sites. Drafts, private and password-protected posts are never listed.
* A shared site is read while its "Search engine visibility" setting (Settings, Reading) does not discourage search engines, and it is not archived, spam or deleted. A site that discourages search engines is left out of lists and feeds; a site that another plugin hides from visitors is still listed while that setting allows search engines.
* Items are rendered by the reading site: what a plugin active only on the shared site adds or restricts (shortcodes, blocks, access rules) does not apply to the list.
* An RSS feed per reading group (when its "RSS feed" setting is on): each reading site offers the newest posts at its address followed by `/feed/towlines/<group ID>/`, excerpts only, each item with its language.
* Fast on large networks: a small network index (site, post ID, type, dates and term slugs, never content) chooses each page with two indexed queries, and lists and feeds are cached until a shared site changes a post.

Windrose Towlines is part of the Windrose Suite, a free set of plugins and themes for WordPress networks: https://www.webpresencecare.com/windrose/ . Each Windrose plugin and theme works on its own.

Source code, issues and build steps: https://github.com/webpresencecare/windrose-towlines

Security: please report vulnerabilities privately through GitHub: https://github.com/webpresencecare/windrose-towlines/security/advisories/new . Never in a public support thread.

== External services ==

GitHub, for updates only. The bundled update library contacts the GitHub API (api.github.com) to check for updates of Windrose plugins, and downloads them from GitHub's file hosts (objects.githubusercontent.com, release-assets.githubusercontent.com or github-releases.githubusercontent.com): sent are the repository name and a "Windrose" User-Agent. Nothing else leaves the network: Windrose Towlines reads the posts of the same network on the server. GitHub terms: https://docs.github.com/en/site-policy/github-terms/github-terms-of-service, privacy: https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement

== Privacy ==

Windrose Towlines keeps no personal data and sets no cookies. Its network index holds, for each published post of a shared site, the site, the post ID, the post type, the dates and the slugs of its terms, never its content or its author.

== Uninstall ==

Deleting the plugin removes its network index, the cached lists and feeds, and the post types each site recorded. The reading groups are removed too when "Also delete the reading groups" is on (Network Admin, Settings, Windrose Towlines).

== Frequently Asked Questions ==

= Why does the editor show this site's posts? =

The block editor reads each post of a Query Loop by its ID from the current site, and other sites' posts have IDs of their own that would mix with this site's. Preview the page to see the network list.

= Which Advanced Query Loop settings work across sites? =

Post types (several), order by date or modified date, items per page, offset, and taxonomy filters (the Query Loop's own and Advanced Query Loop's: IN, NOT IN, AND, EXISTS, NOT EXISTS, with children). Taxonomy filters match other sites' terms by slug: this site needs a term with the same slug to choose it (its name may differ, for example "News" here and "Actualités" on the French site, both with the slug `news`). Settings that point to posts of the current site (exclude the current post, include or exclude posts, post parent) and meta queries do not apply to other sites. Advanced Query Loop's dynamic placeholders (`{aql:...}`, since its version 6.0) are not resolved in a network list. Tested with Advanced Query Loop 6.0.0.

= Which sites can be read? =

The shared sites of a reading group that are public in WordPress's own sense: "Search engine visibility" (Settings, Reading) does not discourage search engines, and the site is not archived, spam or deleted. A site that discourages search engines is left out of every list and feed, even with published posts. A site that another plugin hides from visitors (a login wall, a maintenance page) is still listed while that setting allows search engines, so choose the shared sites with this in mind. Each item is rendered with the plugins and the theme of the site that shows the list: what a plugin active only on the shared site adds or restricts does not apply.

= Where is a group's RSS feed? =

Turn on "RSS feed" in the group (Network Admin, Settings, Windrose Towlines). Each reading site of the group then offers it at its address followed by `/feed/towlines/<group ID>/` (shown in the group), for example `https://example.com/feed/towlines/3/`. It holds the newest posts of the shared sites (as many as the site's "Syndication feeds show the most recent" setting, in Settings, Reading), with their excerpt only, never the full content.

= Is this plugin written with AI? =

Yes. I write the Windrose plugins and themes with Claude Code, Anthropic's AI coding assistant: I design each feature, test it on real sites and review every release, and every commit written with Claude says so. Independent reviews are welcome on GitHub.

== Changelog ==

= 0.2.7 =
* Ready for PHP 8.6: an internal constant has a new name, because PHP 8.6 reports the old one as deprecated. No change in behavior.

= 0.2.6 =
* Translations: texts that were one entry with two meanings are now separate entries for translators, and every hint for translators describes its own text. No change in behavior.

= 0.2.5 =
* French translation (fr_FR): every text of the plugin, in the release zip. No change in behavior.

= 0.2.4 =
* Network screen: the text about the index now says that it also holds the slugs of each post's terms (it has since 0.2.0).
* The External services section of the readme now says plainly that the update check contacts GitHub.
* The release zip now holds a translations template (languages/windrose-towlines.pot) and build/third-party-notices.txt: the npm packages inside the built scripts, each with its version and license.
* The External services section names the hosts updates are downloaded from.
* Windrose Common 1.5.2 (comments only). No other change in behavior.

= 0.2.3 =
* A release that needs a newer WordPress or PHP than the site has is not installed: WordPress refuses it where it checks, and the plugin's updater refuses the download in every other case. Each release now says its minimum versions, and the bundled update library passes them to WordPress with the update offer and the "View details" window. No automatic update is started for such a release.
* Built with the newest WordPress packages. The table of reading groups follows the newest DataViews.

= 0.2.2 =
* Deleting a reading group now asks for confirmation first.
* Tested with Advanced Query Loop 6.0.0. Its new dynamic placeholders ({aql:...}) are not resolved in a network list.
* Documentation: which sites are read. A shared site is read while its "Search engine visibility" setting does not discourage search engines; a site that another plugin hides from visitors is still listed while that setting allows them; items are rendered by the reading site (see the FAQ).

= 0.2.1 =
* Deactivating the plugin removes its scheduled index jobs, and its feed's address from the rewrite rules of every site (the index table and the settings stay until the plugin is deleted). Activated again, the plugin builds its index anew, so posts published, changed or deleted while it was off are listed right.
* The release zip leaves out CONTRIBUTING.md and SECURITY.md.
* Code: translations load through WordPress's own loading (the plugin's Domain Path, WordPress 6.8 and later); the plugin no longer calls load_plugin_textdomain(). Nothing changes on sites.

= 0.2.0 =
* New: an RSS feed per reading group on its reading sites (`/feed/towlines/<group ID>/`), switched on per group, with excerpts only and each item's language.
* New: taxonomy filters of the Query Loop and of Advanced Query Loop apply across sites, by term slug.
* The network index keeps each post's term slugs (a new column, filled again in the background after the update). The table is now upgraded on the first request after an update, so lists do not wait for an administrator.

= 0.1.1 =
* Fix: deleting a site no longer writes the next background job into that site's tables (jobs are always scheduled on the main site).

= 0.1.0 =
* First version: reading groups, the network index, the Network content control in Advanced Query Loop, network lists with each item's language.
