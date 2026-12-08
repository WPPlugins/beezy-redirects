=== Beezy Redirects ===
Contributors: beezycode
Tags: redirect, 301, 404, redirection, seo
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Redirects and 404 errors in one clear screen: live tester, automatic redirects on slug changes, 404 suggestions and chain repair.

== Description ==

Beezy Redirects sends visitors and search engines from old addresses to the right page, and shows you which missing pages people still ask for.

= Redirects =

* 301, 302, 307 and 308 redirects, plus 410 Gone and 451 for pages removed on purpose.
* Exact addresses, wildcards (`/old-folder/*` to `/new-folder/$1`) and regular expressions.
* An address tester at the top of the screen: paste any address and see every hop it takes, with the rule behind each one.
* Upper and lower case, a trailing slash and query strings handled the way you choose, per site or per redirect. Campaign tags can be passed on to the new address.
* Visit counts and last use for every redirect, and a filter for redirects nobody used in a year.
* Fast: exact redirects are found in a lookup list kept in one option, so normal page views cost no extra database query.

= Automatic redirects =

When you change the address of a published post, page, category or tag, the old address sends visitors to the new one. Child pages move with their parent. Redirects that pointed to the old address are updated, so no chains build up, and changing a slug back never creates a loop.

= 404 log with suggestions =

* Missing addresses are grouped, with how often they were asked for and the page that linked to them.
* Each one gets a suggested page, found by comparing the words in the address with your posts, pages and terms. One click turns it into a redirect.
* Visitors and search engines are kept apart from missing files, bots and scanners asking for files like wp-config.php.
* No IP addresses are stored. Old entries are removed automatically.

= Chains and loops =

Redirects that lead to another redirect are listed and fixed with one click, so every old address goes straight to its page.

= Import and export =

* Import from Redirection, Rank Math, Yoast SEO Premium, 301 Redirects, Safe Redirect Manager and Simple 301 Redirects.
* Import CSV files and Redirect / RedirectMatch lines from .htaccess.
* Export everything as CSV.
* WP-CLI: `wp beezy-redirects list|add|delete|test|import|export`.

== Installation ==

1. Install and activate the plugin.
2. Open **Redirects** in the admin menu.
3. Add a redirect, or import the ones you have in **Import & tools**.

== Frequently Asked Questions ==

= Does it slow my site down? =

No. Exact redirects are looked up in a list kept in memory with the site's options. Wildcard and regex redirects are checked in order only when no exact one matches.

= What happens when I delete the plugin? =

Your redirects stay in the database unless you turn on "Also delete all redirects and the 404 log" in Settings first. Old links keep working if you install the plugin again.

= Does it store personal data? =

The 404 log keeps the missing address, the number of visits, the time and the referring page without its query string. It never stores IP addresses or anything that identifies a visitor.

= Does it contact other servers? =

No.

== Screenshots ==

1. Overview: redirect chains to fix, the missing pages people ask for most and the redirects added automatically.
2. Every redirect with an on/off switch, its visits and when it was last used.
3. The address tester shows every hop an address takes, with the rule behind each one.
4. A wildcard redirect: everything under /summer-2026/ goes to the same page under /guides/.
5. The 404 log keeps visitors and search engines apart from missing files, bots and scanners.
6. Import from Redirection, Rank Math and other plugins, from a CSV file or from .htaccess.

== Changelog ==

= 1.0.1 =
* New Pro tab that lists what Beezy Redirects Pro adds. It is shown only when Pro is not installed and has no locked or disabled settings.

= 1.0.0 =
* First release.
