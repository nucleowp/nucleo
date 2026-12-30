=== Nucleo – AI Page Builder & MCP Server ===
Contributors: nucleowp
Tags: page builder, ai, mcp, mcp server, ai agent
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.8.27
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI page builder with a built-in MCP server: AI agents build pages as JSON, compiled to static HTML and CSS on save. Works with any MCP client.

== Description ==

Nucleo is an AI page builder for WordPress with a built-in MCP server. It describes pages as JSON documents. The compiler turns them into HTML and CSS when you save, so every frontend request receives a page that is already built. Nucleo does not track visitors and does not call home. Third-party services load only when you turn them on: see External services.

Free version features:

* JSON document schema with field validation;
* core blocks: section, container, heading, text, image, button, menu, accordion, tabs, slider and more;
* compiler with HTML and CSS output;
* header, footer, single, archive, search and 404 layouts, printed by the Nucleo Canvas theme (see the FAQ);
* quality engine with SEO and accessibility checks (for example, a page with two h1 headings);
* content model: custom post types, taxonomies and field groups, with repeater and relation fields;
* MCP server to connect AI agents, with OAuth 2.1;
* WP-CLI commands.

No runtime cost: the work happens on save, not on every visit.

Read the [NucleoWP WordPress MCP documentation](https://nucleowp.dev/en/mcp/) and the [full documentation](https://nucleowp.dev/en/docs/). To connect an AI agent, follow [Connect an agent](https://nucleowp.dev/en/docs/connect-agent/). The theme, the plugin and the CLI are on the [NucleoWP download page](https://nucleowp.dev/en/download/).

== Installation ==

1. Upload the nucleo folder to wp-content/plugins, or install the zip from Plugins, Add New.
2. Activate Nucleo from the Plugins screen. On activation the plugin checks PHP, WordPress, OPcache and write permissions, and shows the recommended actions.
3. Requirements: WordPress 6.9 or later, PHP 8.2 or later, MySQL 5.7 or MariaDB 10.4 or later. OPcache is recommended. Node and Chrome are not required.

== Frequently Asked Questions ==

= Do I need a license? =

No. The free version works without a key and without an account.

= Does Nucleo slow down my site? =

No. The compiler works on save. The frontend receives ready-made HTML and CSS. It contacts a third-party service only if you add one, for example a captcha on a form or a YouTube video.

= Do layouts need a specific theme? =

Pages built with Nucleo work with any theme: Nucleo fills the content area of the page. Header, footer and template layouts are printed by Nucleo Canvas, a free GPL theme that you can download from [nucleowp.dev](https://nucleowp.dev/en/download/). With another theme, the layouts you create are saved but not shown.

= What is the difference with the Pro version? =

The Pro version adds WooCommerce, multilingual sites, popups, the CSS purger, the asset audit and starter kits. See [plans and pricing](https://nucleowp.dev/en/pro/).

== Screenshots ==

1. The visual editor: page structure, live preview and the settings of the selected element.
2. AI agents: the MCP server URL and the steps to connect an MCP client.
3. Design system: color tokens with a contrast check and a live preview.
4. A published page: static HTML and CSS, here with the Nucleo Canvas theme.
5. Overview: site status, average SEO score and quick actions.

== External services ==

Nucleo works without external services. The services below are used only when you configure them. Nucleo sends no data to its author.

= Form captcha: Google reCAPTCHA, hCaptcha, Cloudflare Turnstile, Friendly Captcha =

Used only when you choose a captcha provider in Nucleo > Settings > Captcha and a page contains a Nucleo native form.

* When the page with the form loads, the visitor's browser loads the provider's widget script and the provider receives the visitor's IP address and browser data. Friendly Captcha is the exception: its widget script ships with the plugin, and the widget contacts Friendly Captcha from the browser to solve the puzzle (global.frcapi.com or eu.frcapi.com, with the fallback hosts global0, global1, eu0 and eu1 on the same domain).
* When the visitor submits the form, your server sends the captcha token and your secret key to the provider's verification endpoint, once per submission:
  * Google reCAPTCHA: www.google.com/recaptcha/api/siteverify, with the visitor's IP address too;
  * hCaptcha: api.hcaptcha.com/siteverify, with your site key too;
  * Cloudflare Turnstile: challenges.cloudflare.com/turnstile/v0/siteverify;
  * Friendly Captcha: global.frcapi.com/api/v2/captcha/siteverify, with your site key too. The API key travels in the X-API-Key header.

Terms and privacy:

* Google reCAPTCHA: [Terms](https://policies.google.com/terms), [Privacy](https://policies.google.com/privacy)
* hCaptcha: [Terms](https://www.hcaptcha.com/terms), [Privacy](https://www.hcaptcha.com/privacy)
* Cloudflare Turnstile: [Terms](https://www.cloudflare.com/website-terms/), [Privacy](https://www.cloudflare.com/privacypolicy/)
* Friendly Captcha: [Terms](https://friendlycaptcha.com/legal/terms/), [Privacy](https://friendlycaptcha.com/legal/privacy-end-users/)

= Google Fonts =

Used when you import a Google Fonts family into the design tokens. Your server downloads the CSS from fonts.googleapis.com and the font files from fonts.gstatic.com once, and stores them on your site. Visitors never contact Google. The request contains the family name and weights. [Terms](https://developers.google.com/fonts/terms), [Privacy](https://policies.google.com/privacy)

= YouTube and Vimeo =

Used when a page contains a Video or Embed block with a YouTube or Vimeo address. The frontend shows the thumbnail from i.ytimg.com for YouTube and loads the player from youtube-nocookie.com or player.vimeo.com when the visitor clicks play. The provider receives the visitor's IP address and browser data.

* YouTube: [Terms](https://www.youtube.com/t/terms), [Privacy](https://policies.google.com/privacy)
* Vimeo: [Terms](https://vimeo.com/terms), [Privacy](https://vimeo.com/privacy)

= AI agents over MCP (Claude, ChatGPT, VS Code and other MCP clients) =

Used only when an administrator connects an AI client to the site's MCP endpoint (Nucleo > AI agents). The site does not contact the AI provider. The AI client calls the site.

* Sign-in: the administrator approves the client on a WordPress consent page. Then WordPress redirects the browser to the client's callback address with a one-time authorization code. Examples: claude.ai/api/mcp/auth_callback for Claude and chatgpt.com/connector_platform_oauth_redirect for ChatGPT. Local clients use a localhost address. The client exchanges the code for an access token limited to the approved scopes.
* Client metadata: if the client identifies itself with a URL, the site downloads that public JSON document once to read the client's name and callback addresses.
* Use: the agent reads and writes pages, layouts, design tokens, content and site options (title, tagline, homepage, date formats, icons) through the site's MCP endpoint, within the approved scopes and the permissions of the approving user. The content it reads reaches the AI provider, which processes it under its own terms.
* Limits: the MCP endpoint accepts only an OAuth token issued by this site; a WordPress cookie or an application password is refused. A token cannot install or activate plugins or themes, manage users, download language packs, change the plugin settings or import a site: these actions stay in the WordPress dashboard and in WP-CLI. Nucleo runs no server between the agent and the site: the OAuth server is the site itself.

* Anthropic (Claude): [Terms](https://www.anthropic.com/legal/consumer-terms), [Privacy](https://www.anthropic.com/legal/privacy)
* OpenAI (ChatGPT, Codex): [Terms](https://openai.com/policies/terms-of-use/), [Privacy](https://openai.com/policies/privacy-policy/)
* Microsoft (VS Code, GitHub Copilot): [Terms](https://www.microsoft.com/en-us/servicesagreement), [Privacy](https://www.microsoft.com/en-us/privacy/privacystatement)

= Addresses you enter =

These features contact only the address that you or a connected AI agent provide:

* Embed block: an address other than YouTube or Vimeo, for example a Google Maps page, loads in a frame when the visitor clicks it. That site receives the visitor's IP address and browser data.
* Form webhook: on submit, the form fields are sent to the webhook URL set in the form.
* Media import: the image at the given URL is downloaded into the media library.

== Source code ==

All PHP and JavaScript of Nucleo ships unminified. The only minified files are the Friendly Captcha widget scripts in assets/lib/friendlycaptcha (version 1.1.5, MPL-2.0). Their source is at https://github.com/FriendlyCaptcha/friendly-captcha-sdk and on npm as @friendlycaptcha/sdk.

The font metrics in data/font-metrics.json come from @capsizecss/metrics 3.7.0 (MIT, https://github.com/seek-oss/capsize). The license is in data/LICENSE-capsize-metrics.txt.

== Changelog ==

= 0.8.27 =

* Other: Website and documentation updates.

= 0.8.26 =

* Improved: The form values that `nc/native-form` keeps for a few minutes, while waiting for the OTP code or after an error without JavaScript, are encrypted in the database. A copy of the database is not enough to read them. It applies to all forms, with no settings; attached files are not encrypted.
* Fixed: In `nc/native-form` a group disappears, with its title, when `when` hides all its fields. The numbering of groups skips it.

= 0.8.25 =

* New: Archives of terms, content types and authors and the posts page have a canonical link, even without `meta.seo`. From the second page on it points to the current page, with the pagination of `nc/collection` too. Filtered or sorted lists point to the archive without filters. The PHP filter `nucleo/canonical` changes or removes it.
* Fixed: The WordPress sitemap leaves out every content whose page has `noindex`, also when it comes from a layout or from an expression; before, only `noindex: true` in the document counted.
* Fixed: `og:url` on archives points to the current page; before, from the second page on, it always pointed to the first.
* Fixed: `nucleo-layout-explain` recognizes the posts page as the blog with permalinks enabled too.
* Fixed: Two Nucleo sites on the same MySQL server no longer postpone each other's recompilations.
* Other: With Yoast SEO or Rank Math active, canonical, `og:url` and sitemap do not change.

= 0.8.24 =

* Improved: Agents connected through MCP get more complete descriptions. `nucleo-doc-patch` lists the allowed operations and their fields, `nucleo-guide` explains its parameters and how to move to the next phase, `nucleo-doc-publish` explains how to acknowledge a blocking quality issue and when the consent of the user is needed.
* Fixed: `nucleo-catalog-list` and `nucleo-catalog-get` present every reference topic, including `expressions`, `model` and `layouts`; before, some were missing. The description of `nucleo-gap-list` separates the fields `issueNumber` and `version`.

= 0.8.23 =

* New: In layouts, `meta.seo` accepts expressions in `title`, `description`, `image` and in every value of `schema`, for example `{"expr": "post.excerpt"}` or `{"expr": "term.name"}`. Posts, content types without a Nucleo document and term archives get their own title, meta description, Open Graph and structured data. Each field follows the order document, layout, WordPress.
* New: `seo.sitemapExclude` in `nucleo-settings-set` leaves taxonomies, content types and authors out of the WordPress sitemap. It does not add `noindex`.
* Fixed: `og:image` uses the featured image when `meta.seo.image` is missing. Pages with `meta.seo` and no image will show it when shared.
* Other: A fixed text in `meta.seo` of a layout stays ignored, because it would be the same on every page. With Yoast SEO or Rank Math active nothing changes.

= 0.8.22 =

* Fixed: `nc/calendar` reads `start` and `end` bound to a `date` or `datetime` field of the model, with `source: nucleo` or with an expression such as `post.start`; before, it printed nothing, without warnings. A `date` field gives an all-day event, a `datetime` field uses the time and the site timezone. The `| date:'Y-m-d'` workaround keeps working.
* Fixed: Texts bound with an expression and read when the page is requested, such as those of `nc/calendar` and of the `nc/collection` count, show dates, `select` fields and relations as the rest of the page does; before, they stayed empty.
* New: The `calendar_date_format` error flags a `format` on `start` or `end` of `nc/calendar` that gives a date the block cannot read, for example `j F Y`.
* Other: Pages already saved get these fixes with `nucleo-cache-rebuild`, and a calendar that was empty until now will appear. Tests and releases run on new infrastructure.

= 0.8.21 =

* New: In `nc/native-form`, the space of a field with an icon is set with `--nc-form-prefix-inset`, `--nc-form-prefix-size` and `--nc-form-prefix-gap` on the `controlWrap` role: the text is indented by their sum. Without these variables the text fields stay as before.
* Fixed: In `nc/native-form`, the icon of a `select` is now visible and the text leaves room for it; before, the field covered it. With a right-to-left language the icon is on the right.

= 0.8.20 =

* Fixed: `settings.className` and `settings.script` on `nc/section-ref` now reach the root of the section; before, they were lost without a warning. The classes are added to those of the section, the script replaces its own. A class or script ignored until now will take effect when the page is recompiled, and an invalid value gives an error on save.

= 0.8.19 =

* New: In `nc/native-form`, `value` is the initial value of visible fields, for example "Italy" in a `select`; it also counts for `when` conditions. Before, it only worked with `hidden`: a `value` ignored until now shows up in the form.
* New: The `form.value.invalid` warning reports a `value` that the field ignores or does not accept, for example because it is not one of the options.
* Fixed: In `nc/native-form`, line icons in `submitIcon`, `nextIcon` and `backIcon`, for example `arrow-right`, are no longer filled.

= 0.8.18 =

* Fixed: In `nc/native-form` with `checks: custom`, selected checkboxes and radios show their mark: before, it measured 0×0 and was not visible.

= 0.8.17 =

* Fixed: In `nc/native-form` the texts written in the block, such as `sentMessage`, `successMessage` and the account email texts, replace placeholders like `{masked:email}`, `{field:x}` and `{link}` again.
* Fixed: `lineClamp` and `aspectRatio` written as a number (`3`, `1.5`) no longer get `px`, which the browser discarded.
* Other: Pages already saved get these two fixes with `nucleo-cache-rebuild`.

= 0.8.16 =

* Fixed: `fuzzy` also corrects a typo that is found inside another word of the site, for example "chinacea" in "echinacea": before, it counted as a valid word.

= 0.8.15 =

* Improved: With `fuzzy`, searched words of 4 letters are no longer corrected: a single error was enough to turn them into another valid word.
* Improved: `fuzzy` also corrects a wrong first letter, from 6 letters up, when no close word has the same initial.
* New: `fuzzyWords: "terms"` on the `search` filters of `nc/collection`: corrections use only the `searchTax` terms, for content whose titles are sentences, such as articles.
* Other: Documentation updates.

= 0.8.14 =

* New: `fuzzy` on the `search` filters of `nc/collection`: a search with no results is repeated with its typos corrected, using the words of the titles and of the `searchTax` terms. A line above the results says which text was used (`correctedLabel`).
* New: `listMaxHeight` on a single dropdown filter of `nc/collection`: it limits the long list and leaves the others in full, in the mobile panel too.
* Other: Documentation updates.

= 0.8.13 =

* Improved: `listMaxHeight` also applies in the `nc/collection` mobile panel with `drawerFilters: "expanded"`: a filter with many options scrolls inside its own list. To show the full list in the panel, set `none` for phones.
* Fixed: the `data-found` attribute of `nc/collection` follows the total number of results after a filter or a search.
* Other: Documentation updates.

= 0.8.12 =

* New: `settings.resetFilters` in `nc/search`: a search with a different text clears the filters of the collections driven by `target`, including those in sections that are not shown.
* Fixed: right after a plugin update, two simultaneous requests could return a 500 error while rewriting the same compiled file.
* Other: Documentation updates.

= 0.8.11 =

* Fixed: with `navigate`, submitting `nc/search` creates a single history entry; before, the first Back stayed on the same page.
* Improved: without `navigate`, each search submitted from `nc/search` has its own history entry, so Back returns to the previous search.
* Fixed: with Back and Forward, `nc/collection` restores filters, search text and results; before, after a page change in the list, only the address changed.
* Other: Documentation updates.

= 0.8.10 =

* Fixed: an `nc/collection` inside a node with a condition on `collection.<prefix>.found` keeps working after the filters or the search change; before, its filters stopped responding.
* Fixed: with `clearButton`, the `nc/search` field no longer also shows the native X of Chrome and Safari.
* Other: Documentation updates.

= 0.8.9 =

* New: in `nc/collection` cards, expressions read the searched text with `collection.search`, for example to show the term found by `searchTax`.
* Improved: with counts on, the option that clears a single-choice filter shows the total without that filter.
* Fixed: with `empty: hide` the option that clears the filter no longer disappears after a choice.
* Other: Documentation updates.

= 0.8.8 =

* New: `term.counts.<type>` in expressions and `counts.<type>` in the `term` source count the content of one type linked to the term; `term.count` stays the total of every type.
* Fixed: a boolean section parameter bound to a field that is not yes/no (an image, for example) is true when the field has a value; it used to stay false.
* Other: Documentation updates.

= 0.8.7 =

* Fixed: a term image field gives its alternative text with `<field>.alt`, also when passed as a parameter to a section.
* Other: Documentation updates.

= 0.8.6 =

* New: `rendering.smoothing` token, `auto` (default) or `antialiased`, to choose the text rendering on macOS.
* Action needed: the theme no longer forces `-webkit-font-smoothing: antialiased`: text uses the system rendering, unless `rendering.smoothing` is `antialiased`.
* Other: Documentation updates.

= 0.8.5 =

* New: in expressions `term.taxonomy` gives the name of the term's taxonomy, to limit a condition to one taxonomy in a shared layout.
* Other: Documentation updates.

= 0.8.4 =

* New: `meta.seo.noindex` also accepts an `{expr}` condition, evaluated at every request. In an archive layout, for example `term.count < 2`, it sets `noindex, follow` on the term archives where it holds and removes them from the taxonomy sitemap.
* Fixed: in a term archive, the option counts of the filter of the same taxonomy are computed without the current term, because choosing them leads to the archive of the content type.
* Other: Documentation updates.

= 0.8.3 =

* New: nc/accordion can take its items from a repeater field of the post: `settings.field` names the field, `titleField` and `htmlField` the sub-fields (default `title` and `html`). The items are read at every request, and `faq` also produces the FAQPage data from them.
* New: in a term archive, nc/collection with `archive` shows the term as chosen in the filter of its taxonomy: checked and among the active filters. Removing it or choosing another one leads to the archive of the content type with the chosen filters.
* Other: Documentation updates.

= 0.8.2 =

* New: nc/collection shows when it is loading. During a request for filters, pages or "Load more" the root has `aria-busy="true"` and `data-loading` (`results` or `more`), the results have `aria-busy="true"` and the "Load more" link is disabled, so repeated clicks are ignored. By default the results being updated are dimmed and "Load more" shows a spinning indicator.
* New: `style.custom` has the `busy` state (`[aria-busy="true"]`) to style a block while it loads.
* Other: Documentation updates.

= 0.8.1 =

* Fixed: in nc/search with `focusRing: block` the clear × also drops its own focus ring: only the ring around the block remains.
* Fixed: push counts `sources/<id>.json` files as created, updated or unchanged; before, the source was saved but the report said 0.
* Fixed: remote sources, the `missing_key` error names the expected key and the keys found in the row.

= 0.8.0 =

* New: remote sources. A source fetches a JSON or CSV list from an https URL on a schedule and writes the values into the model fields of existing content, matched by key. It never creates or deletes content; if the call fails or the response is empty, the values stay. Allowed hosts, no redirects, size and row limits, a minimum interval between calls. Define them with `sources/<id>.json` files in the site folder or with `nucleo/sources-set`; `nucleo/sources-list` shows the outcome of the last run, `nucleo/sources-run` runs them now.
* Other: Documentation updates.

= 0.7.8 =

* New: `settings.focusRing: block` in `nc/search` and `nc/native-form` draws a single focus ring around the whole block when keyboard focus is inside it, on a field or a button. Use it when the visible border is on the block, as in a search pill that also holds the button.
* Other: Documentation updates.

= 0.7.7 =

* New: `settings.focusRing` in `nc/search` and `nc/native-form` chooses where the focus ring goes: `field` on the field as before, `control` on the field container, `none` left to the site style. With `control` and `none` the theme ring does not appear on the field either.
* Fixed: In `nc/collection`, with the sort label inside the pill, the focus ring appeared twice, on the pill and on the select. Now only the pill ring stays.
* Other: Documentation updates.

= 0.7.6 =

* New: `"empty": true` in the `visible` bind of a section shows the node only when the parameter is empty (blank text, image without `src`, list without items, boolean false), also for a parameter bound to data. Use it for a placeholder, for example a card without an image.
* Fixed: When a push changes a section and makes a document that uses it invalid, the error now gives the node path, the reason and the fix, instead of just "invalid document".
* Other: Documentation updates.

= 0.7.5 =

* New: CSV import and export for content. In Tools › CSV, a five-step wizard imports a file by matching each column to a field of the content type (core fields, taxonomies, custom fields), with a preview that writes nothing and per-row errors you can download as CSV.
* New: The CSV export picks columns by group (core, taxonomies, fields) and filters by status, term and date range.
* New: `wp nucleo csv export <type>` and `wp nucleo csv import <file>` commands, with `--map-file`, `--map` and `--dry-run`.
* New: `content-csv-columns`, `content-csv-open`, `content-csv-import` and `content-csv-export` abilities, also available over MCP.
* Other: Documentation updates.

= 0.7.4 =

* Fixed: A menu with a custom item (for example `ref: "home"` or a `url`) no longer shows as updated on every `nucleo push` right after a `pull`. An item saved on the site with url `/` also matches the exported `ref: "home"`.

= 0.7.3 =

* New: `taxonomy` and `relation` filters of `nc/collection` have `orderby` (`name`, `count` or `field:<key>`) and `order`. A number field of the term or of the related content gives a manual order; options without a value go last.
* New: `maxOptions` on `taxonomy` filters (1–1000). The default stays 100, but rises to 1000 when the filter has `menuSearch` or `index`: before, a filter with search showed only the first 100 options.
* Fixed: `nucleo push --dry-run` right after a `pull` no longer reports conflicts on drafts. A draft read by slug took the current time as its date, so its fingerprint did not match the base.
* Fixed: The `need` field of `gap-report` accepts up to 2000 characters instead of 500.
* Other: CLI improvements.

= 0.7.2 =

* Fixed: An element with the `hidden` attribute stays hidden even when the document gives it a `display` (through `parts`, `roles`, `style.custom` or the node style). Before, for example, a `nc/native-form` `submit` or `next` button with `display: inline-flex` stayed visible in steps where the form hides it. This applies to every block; `hidden="until-found"` stays searchable.

= 0.7.1 =

* Security: The SEO title of a page is escaped in `<title>`, and a value bound to the request does not become a shortcode.
* Security: On a password-protected post, model fields and the content block show the password form until the visitor enters it.
* Security: `content-get` requires the edit permission on the single post.
* Security: The `viewAs` preview shows sections with the permissions of the user who asks for it, and collection cards do not read values that change for each visitor (user email, logout link, `param()`).
* Security: Critical CSS containing `</style` or `<!--` is rejected, and a stylesheet with an invalid `media` attribute stays out of the critical CSS.
* Security: WooCommerce blocks use links and scripts from their own attributes only when they point to the site itself.
* Security: OAuth tokens stop working when the user changes their password, and a refresh chain lasts at most 90 days. Existing connections keep working after the update.
* Fixed: Deleting a `nc/native-form` submission also deletes the files uploaded with the form.

= 0.7.0 =

* New: Every block declares its anatomy (roles, elements, states) and `style.roles.<role>` accepts the properties of `style.custom` on each role, per state and breakpoint. `catalog-get` returns the anatomy.
* New: `style.custom` has a wider grammar: states `selected`, `pressed`, `invalid`, `required`, `placeholder-shown` and `target`, `is:`, `has:` and `not:`, `data-*` and `aria-*` attributes, `within`, `next`, `siblings`, `media` (hover, reduced-motion, print), up to 6 targets per rule and 200 rules per node.
* New: `media:<file>` in the values of `background`, `mask` and `list-style`, and `motion.keyframes.<name>` tokens for your own animations, referenced as `$motion.<name>`.
* New: Site stylesheet (`styles/<name>.css`, abilities `nucleo/site-css-set` and `nucleo/site-css-get`) and `settings.className` on every node, with `u-*` classes. The stylesheet goes through a parser that rejects `@import`, external `url()` and dangerous functions.
* New: Events `nc-<block>:<event>` and API `root.nc<Block>` for menu, offcanvas, accordion, tabs, slider, search, toc, native-form, collection, embed and video, reachable with `window.nucleo.api(el)`.
* New: `behaviors` on a node (`toggle`, `inview`, `scrolled`, `dialog`), loaded only on the pages that use them.
* New: Site scripts (`scripts/<name>.js`), off by default and turned on in the settings. They are not in the WordPress.org package.
* New: `nc/element` block, a generic container with tags and attributes from closed lists, and four accessibility rules in `quality-check`.
* New: The parts of `nc/collection` are child blocks (`nc/collection-filter`, `-sort`, `-active`, `-apply`, `-views`), also outside the collection with `settings.target`. `nc/offcanvas` has `inlineFrom` for the filters in the mobile panel.
* New: Composable form: `nc/form-field`, `nc/form-step` and `nc/form-actions` inside `nc/native-form`, at any depth.
* New: `settings.icons.<role>` gives an icon to every button or field that declares the slot, with name, position and icon-only.
* New: `content.messages` for the texts of collection, form, query, slider, search, breadcrumbs, calendar, menu, offcanvas, pagination, video, embed and WooCommerce blocks, on three levels: node, site, default.
* New: Site policies `policy.<key>` for numeric limits (OTP, submission rates, `perPage`, uploaded files, budgets), each with a minimum and a cap. `site-describe` lists them.
* Improved: The base CSS of the blocks sits in `@layer nc-base` when the theme declares `nucleo-layers`, so document styles win without raising specificity. Nucleo Canvas declares it.
* Improved: The dry run of write abilities follows the same path as saving: same errors, no writes and no audit rows.
* Improved: The agent guide (R4.6) and the MCP instructions list every route in order, from style keys to the component. A report of kind `pattern` stays on the site.
* Fixed: `nc/collection-count` applies the bind on the texts `content.text`, `content.one` and `content.zero`.
* Other: Documentation and guides rewritten around the new routes; the CLI carries `styles/` and `scripts/` with push and pull and no longer has the `nucleo mcp` command.

= 0.6.19 =

* New: `nc/native-form` has a `file` field, for example for a CV in a job application. It accepts only the types in `accept` up to `maxSize` MB, checks the real file type on the server and stores files as private attachments of the created post; temporary files are deleted after 2 hours.
* New: Style keys `applyGap` and `applyFontSize` for the Apply button of `nc/collection`, `detailWeight` for the option detail, `closeTop` and `closeRight` for the close button of `nc/offcanvas`.
* Fixed: With `listMaxHeight` the dropdown menu has no default height limit, so Clear and Apply stay visible.
* Fixed: In the mobile panel with expanded dropdowns, `controlRingOpen` no longer draws a ring on the filter titles.
* Fixed: The detail of a chosen option keeps its own weight, and the Apply icon has space before the text.

= 0.6.18 =

* New: Style keys for `nc/collection`: text weight, ring of the open dropdown, height of the menu list alone, count aligned to the end.
* New: An `apply*` style group for the Apply button and `chipRemove*` keys for the × of the chips.
* New: Each collection filter can set its own dropdown width.
* New: `nc/offcanvas` has a handle for the bottom sheet and keys for the handle and the close button position.
* Improved: The option detail sits under the option name; the offcanvas close button stays above a sticky header.
* Improved: With deferred apply, a preview hides only the options without results; the whole filter hides after Apply.

= 0.6.17 =

* Fixed: With deferred apply in `nc/collection`, sorting applies at once instead of waiting for Apply.
* Fixed: Texts with `{count}`, such as the Apply label, follow the number of results.
* Fixed: `{total}` is replaced in the dropdown search label, and the filter placeholder is kept for dropdown search.
* Fixed: Clear and Apply in dropdowns have the block style and are not repeated in the mobile panel.
* Fixed: The close button of the mobile filter panel is visible.
* Fixed: Pills in the mobile panel wrap, and options beyond `limit` stay hidden until "+N".

= 0.6.16 =

* New: `filters[].optionFields` reads term fields, or fields of the related post, for each option, with the labels of model `select` fields.
* New: Tools for long option lists in `nc/collection`: detail text, facet pills, A–Z index, chosen chips, a count text with `{shown}`, `{total}` and `{selected}`, and a "+N" limit.
* New: Expanded dropdowns and pill options in the mobile filter panel (`settings.drawerFilters`, `filters[].drawerUi`).
* New: `nucleo/collection/filter_options` PHP filter to sort, remove or add options from a site component.
* New: `facet*`, `index*` and `detail*` style keys in the `choices` group.

= 0.6.15 =

* New: `nc/collection` toolbar (`settings.toolbar`) that places filters, count, active filters, reset, sort and views in start, end and below areas, with a chip and × for every choice.
* New: Deferred apply for `nc/collection` (`settings.applyMode`): choices update counts and the number of results, and the results change on Apply. Apply labels accept `{count}`, and `applyIcon` adds an icon.
* New: Mobile filter panel from the bottom, left or right (`settings.drawerSide`), with a handle, title, close icon and a footer with Clear and Apply.
* New: Style keys for chips and for segmented view buttons, and the `overlay` style group on `nc/collection`.
* New: `nc-collection:preview` and `nc-collection:update` events and the `ncCollection` object, so site components can build their own controls on the collection state.
* Fixed: Shadow keys of block parts accept shadow tokens.

= 0.6.14 =

* New: Style keys for the dropdown panel of `nc/collection` (radius, padding, width, max height, shadow, offset, border), for its items (padding, radius, hover background, weight of the chosen item, checkbox) and for the count.
* New: Separate "open" and "with a choice" states for dropdowns, and a badge with the number of choices (`filters[].badge`).
* New: Search inside the panel (`filters[].menuSearch`) and Clear and Apply buttons (`filters[].actions`).
* New: With `empty: hide`, a filter with no options that have results is hidden entirely.
* New: Magnifier inside the field of the `search` filter (`filters[].icon`) and `settings.sortLabelPosition` to put the sort label inside the pill.
* New: `focusWidth` and `focusOffset` for the focus ring of fields, selects and pills in the collection and the search.
* New: `nc/offcanvas` has a ✕ button (`settings.closeButton`), a bottom sheet (`side: bottom`, `height`), a side per breakpoint (`sideFrom`) and the `overlay` style group for backdrop, ✕ button and sheet.
* New: `settings.termIcon` and `termIconPosition` of `nc/post-meta`: an icon before or after each term, for example an arrow in the chips.
* Fixed: `style.custom` with values per breakpoint (`{"base": …, "md": …}`) passes document validation.
* Fixed: The rebuild queue no longer loses the `nucleo_rebuild` event when the worker finds the lock busy or stops; if the queue has documents and the schedule is empty, Nucleo reschedules it.

= 0.6.13 =

* Fixed: With an old link and `filters[].urlAliases`, `param()` of the current name also reads the alias value, like the collections.

= 0.6.12 =

* New: `filters[].urlAliases` in the search filters of `nc/collection`: links with the old parameter name keep working.
* New: `settings.display` of `nc/collection-count` (`visible`, `screen-reader`, `none`) hides or removes the count in the bar.
* New: `hideLabel` works for every filter type, not only search.
* New: `if(condition, then, else)` function in expressions.

= 0.6.11 =

* Fixed: Nodes with expressions or visibility inside the empty state and header of a collection, and inside the empty state of nc/query, are evaluated on every request and after every filter.
* New: Several collections follow the same search with `urlParam` in the search filter, keeping separate counts; nc/search accepts that name as target and has `navigate`.
* New: Texts and visibility that read `collection` or `param()` refresh after a search or a filter, without reloading the page.
* New: `searchTax` in the search filter also matches term names; the `matching()` function shows the matched term.
* New: `content.zero` and `hideZero` for the count; `empty` and `count` for filter options; an empty state without children prints nothing.

= 0.6.10 =

* Fixed: Rows of a collection with the same sort value keep a stable order, by content ID.

= 0.6.9 =

* New: Expressions read the result count of each collection on the page, with collection.<prefix>.found, pages and page. The new sum() function adds counts together, for a total or a single empty state.
* New: The count text of a collection accepts {search} and {remaining}. A terms collection accepts a search filter on the name.
* New: The table of contents can be built from the headings of the content, with a choice of levels.
* New: In the slider, dots, arrows and pause each have their own position.
* New: The search field has a button that clears it, and its icon can sit inside or outside the field.
* New: In the native form, the options of select, radio and checkboxes can come from the content of a post type.
* New: Collection filters accept item.id and item.slug and, without another order, follow the order of the list.
* New: New styleable parts in lists (bold, italic and links). The choices legend wraps like the others.
* New: Reports made with an earlier version no longer send themselves: they are resent or discarded by key.
* Fixed: After a section update, the last pages recompiled in a batch no longer lose the fields of their cards.
* Fixed: The dot rules of lists no longer override the dot and item parts.

= 0.6.8 =

* New: Keyed parts style a single element. In the native form, field:<name> styles one field and group:<key> one group.
* New: The native form has icons on the Next and Back buttons, with a choice of icon position. It also has fields and buttons on one row, legends that wrap as a block, a decorative mark before groups and new styleable parts.
* New: Icons in the search button and field, and in the calendar links.
* New: The menu can show the arrow after links at every width and hide the item of the current page.
* New: A decorative dot in lists. New styleable parts for logo, slider, text and collection.
* Fixed: In the native form, the text of a field with an icon no longer runs under the icon.

= 0.6.7 =

* New: The document preview (nucleo/doc-preview) accepts a request with a search, a page number and URL parameters, and shows the page as for that request.

= 0.6.6 =

* New: The nc/form-part block holds the content of a native form before the fields or after the buttons, such as a title, an introduction or a link; it is hidden after a successful submit.
* Fixed: A form with the user.resetPassword action was rejected by document validation and by the CLI push.
* Fixed: The users.pages setting now applies to the WordPress emails and to the logout: the password links lead to the reset page and the logout goes to afterLogout.

= 0.6.5 =

* New: The user.resetPassword action sets a new password from the emailed link, in a form on a site page.
* New: users.pages.resetPassword sets the password reset page. The user.lostPassword email and the WordPress emails (password recovery, new user) link to it instead of wp-login.php.
* New: The user.lostPassword email has its own texts in the form (resetMailSubject, resetMailBody).
* New: prefill "param.<name>" fills a form field from a URL parameter.
* Fixed: Registering again with an account that was never activated now sends the password reset email at once, instead of the WordPress email ten minutes later.
* Fixed: Opening an activation link with no saved redirect ended in a redirect loop; it now goes to the login page or the home page.

= 0.6.4 =

* New: archive:<type> references work wherever a link works (settings.href, links in text, templates and bind fallbacks), not only in menus.
* New: The slice:start,length filter extracts part of a text, for example the initial of a name.
* New: The param('<name>') function reads a URL parameter of the request, for example the result of an account activation.
* New: The users.pages setting of nucleo/settings-set sets the login page, the password recovery page and the page after logout. site.login_url, site.lost_password_url, site.logout_url and the email links use it.
* New: user.register emails accept {user.*}, {field:<name>}, {login} and {lostpassword}. The notice for an email already registered also has its own texts in the form.
* Fixed: Pushing from the CLI failed with error 405 on site-import; css-optimize-off and js-optimize-off answer POST again too.
* Fixed: A fallback such as page:ricerca in a link computed by a bind gave an empty link. Without a fallback, an empty bind uses the value written in the node.

= 0.6.3 =

* New: nc/native-form, user.register accepts a password. The account starts inactive and is activated only from the link sent by email, valid for 48 hours. Without a password, the WordPress link to choose one stays.
* New: The users.registration setting of nucleo/settings-set, which only an administrator can change. With "form", registration is open only from the site forms, even when WordPress registration stays closed.
* New: The approval email for pending users uses the form texts, and loginUrl gives the site login page.
* New: The allow condition on user.login and user.update, an expression on user. When it is false the action stops with deniedMessage; on login the check runs after the password and before the session.
* New: The values of fields in user.register and user.update can be expressions on the form fields, for example display_name built from first and last name. display_name is writable.
* New: settings.containerBreakpoints on nc/container with responsiveMode container. It sets the widths of md, lg and xl for the styles of the descendants, in place of the site breakpoints.
* New: site-import has the prune field. It lists or removes the Nucleo documents and the menus that no longer have a file; menus assigned to a location or used by a document stay.
* Fixed: An internal reference with parameters and an anchor, for example page:ricerca?p_q=…#lista, keeps them also when a bind computes it. The new urlencode filter encodes a value placed in a URL only once.

= 0.6.2 =

* Fixed: The custom separator of nc/breadcrumbs no longer uses a function that WordPress provides only from 7.1.

= 0.6.1 =

* Fixed: The Canvas theme offers its own update right after the plugin update, without clearing the update cache by hand.

= 0.6.0 =

* New: expressions {"expr": "…"} are the main way to read data: binds, visibility.when, settings.where and settings.orderBy of nc/query and nc/collection, conditions of nc/native-form fields. One language with roots (post, item, user, site, woo, query…), functions and filters, checked on save with errors that give the position and the fix. The older forms stay valid; catalog-get {topic: expressions} describes the language.
* New: The quality engine warns when the expressions of a page read too much data (perf.expr.cost), without blocking publishing.
* Action needed: Binds, visibility.when, settings.where and orderings written in the older form run on the same evaluator as expressions. The saved document does not change; the next three entries are the only visible differences.
* Action needed: In visibility.when, a condition on a select compares the saved value, then the label: equals "Closed" shows the block also when Closed is the label of the saved option.
* Action needed: In settings.where, gt today on a date and time field compares by day: a time of today no longer counts as "after today". gte, lt and lte do not change.
* Action needed: In settings.where, eq false on a boolean field also includes the items without the field.
* Improved: post.tax and item.tax also read the public taxonomies registered only in WordPress, such as category and post_tag.
* Improved: meta(post, '<key>') also reads an unregistered key of the page content, if it is not protected; in layouts the exposed meta of every public type apply.
* New: nc/native-form has the user actions user.login, user.register, user.update and user.lostPassword: login, registration with role and approval, profile and password recovery in the site pages, on the WordPress functions. Registration follows the site setting and assigns only roles with no capabilities beyond reading; a new email applies after the confirmation link; pending users are approved from Users in wp-admin.
* Fixed: In the preview as a role, conditions on user.roles see the simulated role.
* New: nc/native-form has loginBlockedMessage, the text shown when a security plugin such as 2FA stops the login from the form: it asks to sign in from the site login page instead of saying that the password is wrong.
* Fixed: User actions are better protected. user.login does not open a session with an application password; an OAuth token cannot use them; user.update writes only values typed by the visitor; a user waiting for approval cannot sign in through XML-RPC either; a role other than the default one without approval needs the capability to promote users.
* Fixed: The email change link no longer works if the account password or email changes after the request.
* Fixed: Expressions are better protected: bind values cannot inject placeholders or hidden slots, URLs computed on save follow the rules of fixed values, and a page that reads the logged-in user stays out of the cache.
* Fixed: The push dry-run also checks the content and terms of the types and taxonomies that the incoming model creates.

= 0.5.40 =

* New: binds, parts and visibility conditions accept via, which reads the field on the first published item linked by a relation; for example the speaker image in an event card.
* New: settings.lang works on every block and becomes the lang attribute of its first element; on nc/section-ref it goes on the root of the section, and the language check takes parents into account.
* Improved: nc/collection without paging accepts up to 200 cards per page.
* Improved: media-import and media-upload accept files up to the upload limit of the site, between 10 and 64 MB.
* Fixed: a parameter bind on a style the block does not have is rejected when the section is saved, not only on the page that uses it.

= 0.5.39 =

* New: nc/native-form has rateLimitMessage, the text shown when the same visitor submits or checks too many times in a minute; by default it asks to wait a minute instead of showing the generic error.

= 0.5.38 =

* New: nc/native-form has otpDailyLimit, the daily cap of codes per address, and otpLimitMessage, the text shown when a code limit is hit.
* New: The nc/offcanvas button takes an icon with triggerIcon and triggerIconPosition, styled with the triggerIcon part.
* New: The nc/menu style key toggleSize sets the size of the icon button.
* New: Each saved gap records the Nucleo version; after an update, gaps not yet sent are not sent again, and gap-list shows the version.
* Fixed: The language switcher shows the language folder on pages in the second language too.
* Fixed: listStyle, margin and padding on nc/repeater with tag ul or ol are no longer overridden by the block CSS.
* Fixed: The Design page shows the fluid text limits set in fluid.min and fluid.max.

= 0.5.37 =

* New: nc/native-form has otpWrongMessage, the text shown when the code typed is wrong.
* Fixed: nc/calendar with start or end bound to data now shows in layouts too.
* Fixed: In the signed preview, the nc/calendar .ics link works and the "code sent" message fills its placeholders.
* Fixed: Texts inside nc/form-success replace {field:x}, {masked:x} and {var:x}.
* Fixed: stepCounterLabel counts the items of the step bar, code check and confirmation included.
* Fixed: Note fields respect boxed and width.
* Fixed: doc-preview with viewAs on an invalid document shows the real error.

= 0.5.36 =

* New: The nc/calendar block builds "Add to calendar" links for Google Calendar, Outlook and an .ics file, with title, start, end, location and description bindable to data.
* New: style.parts accepts the position group, for example for a sticky bar; in style.custom each value can change by breakpoint (base, md, lg, xl).
* New: nc/native-form has stepCounterLabel with {current} and {total}, with the counter part; a backLabel per step; codeBackLabel for the Back button while the code is asked.
* New: The step bar has the progressCurrent and progressDone parts.
* New: sentMessage accepts {field:x}, {masked:x} and {var:x}; note fields also replace {field:x} and {masked:x} while typing.
* Fixed: In the signed preview, nc/native-form starts the wizard and shows the field icons.
* Fixed: Inside nc/form-success, blocks bound to data are filled.

= 0.5.35 =

* New: nc/native-form has resendAfter: the OTP code can be sent again after a countdown; a resend that comes too early gets 429.
* New: The nucleo/form/otp_verified filter, after an OTP step is verified, lets a component return variables and prefill values for the verified address. Variables feed when var:<name>, note fields and the {var:x} placeholder, and are never saved with the entry.
* New: The nc/form-success child shows blocks in place of the result message; the success message and title accept {field:x}, {masked:x} and {var:x}.
* New: The step bar can show the code check and the confirmation (progressCodeLabel, progressDoneLabel).
* New: Fields have boxed, display segmented for radios and checkboxes, a prefix icon; there is a note type; validateOn blur, and errors update while typing; new style parts for groups, steps, segments, icon, note, resend and success.
* Fixed: The nc/native-form script loads right away, so steps and conditional fields are in place before the first interaction.
* Fixed: The selectIcon and errorIcon icons are visible.
* Fixed: In the signed preview, forms keep their data-* attributes and blocks load their scripts.
* Fixed: successTitle and errorTitle appear in the nc/native-form catalog.

= 0.5.34 =

* New: nc/native-form has the parts submit, back, next, controlInvalid, messageError, messageSuccess, errorIcon and selectIcon, the icons submitIcon, errorIcon and selectIcon, checks custom and the checkRadius key.
* New: The fluid token group (min, max) sets the width range in which fluid text grows; the default stays 360-1920 px.
* New: nucleo/site-options-set sets the site logo (logo), read by nc/logo.
* New: A boolean section parameter can be bound to data and decides the visibility of a node.
* New: nc/collection has rowsColumns for the columns of the rows view; nc/text and the other blocks with typography have lineClamp.
* New: Internal references accept parameters, for example page:search?p_q=valerian, also in links inside a text and in form redirects.
* Fixed: A search marked as 404 by a multilingual plugin uses the search layout and answers 200; nucleo/layout-explain recognises URLs with ?s=.
* Fixed: The consent of form.action.consequential depends only on the form actions: an edited shared section no longer expires it. A file with acknowledge is saved even when unchanged.
* Fixed: The language switcher with display code shows the language code used in URLs (EN instead of EN-US).
* Fixed: The push preview no longer marks as updated the content items and terms whose parent is in the same push; an empty field added to a taxonomy does not change the term hashes.
* Fixed: nucleo/gap-report states the maximum and the length of need, and block also accepts an area such as cli.

= 0.5.33 =

* New: nucleo/doc-preview accepts viewAs (anonymous, role:<slug> or user:<id> of a test user) and shows the page as that visitor would see it, with no session and no extra privileges.
* New: In preview, nc/native-form forms make a test submission: validation is the real one, but no action runs and the response says what would have happened. The new nucleo/form-try ability does the same without a browser.
* New: The Extend\PreviewableAction interface lets a component action be tried without writing anything.
* Fixed: The script of a component block loads from the component plugin, not from plugins/nucleo/: before it returned 404 and the block had no JS.

= 0.5.32 =

* New: settings.group of nc/collection and nc/query puts the results under a heading for each value of a field, for example a bibliography split by cited product.
* New: The nucleo bind refs:<type>.<field> counts the published posts that cite the current post in a relation field.
* New: The visibility condition not_role:<slug>; seo.h1.multiple treats role:x and not_role:x as exclusive branches.
* New: The binds post.id and post.slug, and the relation filter of nc/collection also accepts the slug: a card can link to the already filtered list.
* New: The search filter of nc/collection has placeholder and hideLabel.
* New: nc/tabs has the list and tabActive parts.
* New: nc/native-form has settings.anchor and groupAnchor, checkbox prefill, the successTitle and errorTitle titles and a status class on the message; field help accepts links.
* New: The form.prefill.meta rule warns when a prefill reads a user meta not registered with show_in_rest.
* Improved: The guide counts a form as tested after a successful submission, also without a save action.
* Fixed: The search and filter parts of nc/collection win over the base control rule.
* Fixed: nc/collection-header and nc/collection-empty receive the node class, so their style rules apply.

= 0.5.31 =

* New: ActionResult::fail accepts field errors. The message and the errors of a component action reach the visitor, also without JavaScript; internal errors stay generic.
* New: nc/tabs accepts nc/tab-item panels, which hold any block, like nc/accordion with nc/accordion-item.
* New: settings.params of nc/collection sets fixed parameters for a component source, validated against its schema; an active filter replaces them.
* New: nc/collection filters on a relation field of the model, with the linked content as options.
* New: The nc/collection-header block shows between the filters and the results of nc/collection.
* New: The textOverflow style key; with ellipsis it truncates the text on one line with an ellipsis.
* New: The push report counts the menus created, updated and unchanged, and an unchanged menu is not rewritten.
* Improved: seo.h1.multiple does not count together h1 headings that never show together, such as those for anonymous and for logged-in visitors.
* Improved: The search field of nc/collection takes the free space of the filter row, with the search and filter parts.
* Improved: A menu item pointing to an unpublished page states the page status.
* Fixed: The filter on a multiple relation and the current user condition no longer find content that does not reference the id.

= 0.5.30 =

* New: The password field of nc/native-form, with a minimum length and a "Repeat password" check. The value reaches only component actions: never saved entries, emails, webhooks or logs.
* New: settings.audience loggedIn shows a form only to logged-in users and rejects anonymous submissions. Component actions receive the id of the submitting user.
* New: Form fields are prefilled from the logged-in user's data with prefill: user.<field>, and context fields read user.<field> on submit.
* New: A component source with perUser in its schema gives nc/collection a list for each logged-in user, with a separate cache and responses the browser does not store.
* New: settings.separator of nc/breadcrumbs chooses the separator, which can be styled with the separator part.
* Fixed: nucleo/catalog-get reports the supports.bind keys the validator really accepts.
* Fixed: gap-report explains how to reactivate the license when the site address has changed, instead of saying the server cannot be reached.

= 0.5.29 =

* New: The gridColumn and gridRow style keys place a block in a cell of the parent grid: auto, a line, span N, or start and end, also per breakpoint.
* New: The h2, h3 and h4 headings of nc/post-content without an id get one from their text, so the #anchor links of nc/toc reach them.
* New: A media:<file> link in an HTML text becomes the URL of the file in the Media Library.
* Fixed: Internal references such as page:<slug> are resolved in every HTML text, including the consent field label, which used to become a relative link.
* Fixed: A node with visible bound to a list parameter disappears when the list is empty.
* Fixed: A column nc/container flex no longer wraps unless the style asks for wrap. The aspectRatio cards of a collection in a column container no longer overlap the next block.
* Fixed: The number field of nc/native-form shows its placeholder.
* Fixed: The phase 4 guide asks for a test submission only for forms that have none yet.
* Fixed: With Nucleo Pro, the limit of 20 gap-report submissions a day applies to each activated site, not to each license.
* Other: Automatic check of the Italian translations.

= 0.5.28 =

* Fixed: Missing Italian translations for 47 texts, including "Yes" in the form email body and the validation messages of nc/query, binds and visibility.

= 0.5.27 =

* New: The {field:x.value} placeholder writes the saved value of a field; {field:x} and {fields} write the option label for select, radio and checkboxes, and "Yes" for accepted checkbox and consent fields.
* Fixed: nc/native-form errors in the browser use the same texts as the server, in the site language, instead of the browser messages.
* Fixed: A submission made before the form script has loaded is held and repeated once when the script is ready.
* Fixed: Without JavaScript, a submission with errors returns to the page with the submitted values and the error under each field. The data stays on the server for 10 minutes and is read only once.
* Fixed: In the {fields} email the consent field label arrives without HTML.

= 0.5.26 =

* New: An nc/native-form field can have a when condition. The condition reads a page value through a bind source (for example post:meta:ecm or user:role) or the value of another field. A field whose condition is false is not shown, not required and not sent, also on the server.
* New: The consent field label accepts links, bold and italic. The save action records the text and date of each consent with the submission.
* New: Form steps have an optional text (description) and a progress bar (settings.progress).
* New: The errorColor and textareaMinHeight form style keys; the stepLegend, groupLegend, choiceLegend, error, stepText, textarea, progress and progressItem parts.
* New: The overflowWrap and wordBreak style keys for all blocks.
* Fixed: The form always shows Nucleo's error messages under the fields instead of the browser bubble, and with a 422 response it also shows the general message.
* Fixed: The placeholder of a select becomes the text of the empty option.
* Fixed: requiredMark also appears on required checkbox and consent fields.

= 0.5.25 =

* New: The user source reads the logged-in user's data, read only (name, first and last name, email, avatar, role), and the login, registration, lost password and logout links, which lead back to the current page. The meta:<key> fields work only for user meta registered with show_in_rest. Pages that show user data stay out of the page cache.
* New: nc/query lists the logged-in user's items with settings.author "current" or with the where condition is "current_user" on a field. The list is computed on every request, with a cache per user, and is empty for anonymous visitors.
* New: site-options-set loginBrand shows the site logo and primary color on the WordPress login, registration and lost password pages. Authentication stays with WordPress.
* New: The listStyle and listStylePosition style keys; the marker part of nc/list, the item and marker parts of nc/repeater, and the headings, paragraphs and lists of nc/post-content.
* New: visible on a section parameter with parts shows the node if at least one part has a value.
* Fixed: nc/image without src no longer prints an empty image, and an image bound to an empty value is removed.
* Fixed: The inner search field of nc/collection, driven by an external nc/search, is hidden as soon as the page loads.
* Other: CLI improvements.

= 0.5.24 =

* New: A bind can join several fields with parts and a separator (for example "GMP · SGS Italia"). Empty parts are skipped.
* New: template accepts the forms zero, one and other, for singular and plural ("1 product", "17 products").
* New: The <key>.count field counts the rows of a repeater or the published items of a relation.
* New: nc/query and nc/collection have a second sort key, settings.then with thenOrder.
* New: nc/query accepts an nc/collection-empty child for a styled empty state. The settings.empty text now sits in a container with the nc-query__empty class.
* New: gap-list shows the report queue and whether WP-Cron is stalled; gap-report with resend: true sends the waiting reports right away.
* Fixed: A refusal for the daily limit no longer uses up the attempts of a report, and the retry stops at the first refusal.
* Fixed: The nc/collection filter panel and the nc/offcanvas panel open above every other element of the page, including the mobile menu button.
* Fixed: The inner search field of nc/collection stays hidden when an external nc/search drives it, even if the site CSS gives it a display.

= 0.5.23 =

* New: An image or link that takes src or href from a bind no longer needs a static value. The same applies to section params bound to data.
* New: Binds accept case (lower, upper, capitalize) and template with {value}, for example "Register by {value}". With format and case lower, month names come out in lowercase.
* New: nc/query also orders by menu_order and by a model field (field:<key>), with settings.order asc or desc.
* New: settings.where of nc/query and nc/collection accepts tax:<taxonomy>, for a fixed term.
* New: nc/post-title accepts the tags from h1 to h6.
* New: gap-report reports not delivered because of an error or the daily limit are retried on their own. gap-list shows the delivery status, the issue and its number; a report that already arrived is not sent again.
* Fixed: Ordering by a field no longer excludes the items that do not have it.
* Fixed: format, equals and map on a section param bound to data are no longer lost.
* Fixed: format on the post date is applied.
* Fixed: relatedTo "field:<key>" of nc/query looks for the relation field in every model type, not in the listed type.
* Fixed: On mobile the nc/collection filter panel sits above the menu button, and the "Filters" button appears only with mobileFilters drawer.
* Fixed: An nc/search with target hides the inner search field of the nc/collection.

= 0.5.22 =

* New: nc/query and nc/collection accept settings.where, a fixed filter on model fields (eq, neq, in, not_in, gt, gte, lt, lte, filled, empty). The value "today" is the site date: a list of upcoming events updates itself at midnight.
* New: nc/query with relatedTo "field:<key>" lists as cards the items chosen in the relation field of the current post, in the saved order.
* New: nc/collection with settings.archive on a term archive layout shows only the items of the current term, also after filters and pagination.
* New: Date filters of nc/collection have the year preset, with one option for each year found in the content.
* New: nc/search with settings.target refreshes an nc/collection on the page instead of searching the whole site.
* New: format, equals and map work for binds of every source. equals and map compare the saved value: for a select the value, not the label.
* New: Post data exposes image.alt and tax:<taxonomy> (the term names). A model image field also exposes <key>.alt.
* New: visibility.when accepts equals, not_equals and in, also in the cards of nc/query and nc/collection.
* New: A bind or visibility condition on a field that does not exist returns the validation error unknown_field, with the list of allowed fields.
* New: Model types with public false can be listed in nc/query and nc/collection.
* Fixed: An nc/container with a link and no label takes the link name from the text of its children.
* Fixed: nc/breadcrumbs with archive shows the archive also on term pages and post type archives.
* Fixed: nc/collection without filters no longer prints the "Filters" button.
* Fixed: Under a Nucleo single layout the Canvas theme no longer adds the post navigation.

= 0.5.21 =

* New: visible on a section param bound to data hides the node when the content's data is empty. Each card of nc/query or nc/collection decides on its own.
* Fixed: push --dry-run validates content and terms against the model sent in the same push. A new field in model/model.json no longer returns "Unknown field".
* Fixed: An empty field no longer changes the fingerprint (hash) of a content item. Adding a field to the model no longer puts every item of the type in conflict; a base computed by earlier versions stays valid.
* Fixed: The guide asks for a single layout only for types with public pages. A type with public false no longer needs one.

= 0.5.20 =

* New: An nc/section-ref binds its text, html, link and image params to content data with bind settings.params.<name>. In a card of nc/collection or nc/query each card shows the value of its own content; the fixed value stays as fallback.
* Fixed: A bind on a section param is no longer dropped silently. An undeclared param, a different type, visible, equals, map and sub-fields return an error.

= 0.5.19 =

* New: gap-report accepts kind, limit or bug, so the agent can tell a Nucleo limit from a defect.

= 0.5.18 =

* New: media-upload, media-import and nucleo push also accept documents (pdf, office, opendocument, rtf, csv, txt, zip), so media:<file> works in file fields.
* Fixed: The nucleo push dry-run counts updates like the real push and, like the push, lists the created or updated files.

= 0.5.17 =

* Improved: In nc/menu, mobileArrowIcon also accepts the name of any icon, from the built-in set or added with nucleo-icons-set; an unknown name gives unknown icon.

= 0.5.16 =

* New: In nc/menu, mobileArrowIcon picks the mobile panel arrow, chevron or →; arrowColor and arrowSize set its color and size.
* Improved: nucleo push shows the changes to the content model, also in dry-run, and stops on a destructive change before uploading any file.

= 0.5.15 =

* New: Content types and taxonomies with public false stay in the Dashboard and Nucleo accepts them, with labels built on the type name ("Add Event").
* New: File, date and time, time and rich text fields. Relation and file fields work inside repeaters too.
* New: A repeater can hold another repeater, up to two levels, in the Dashboard, in content-upsert and in nc/repeater.
* New: Binds of a file field give its URL, name, size and extension, also in repeater rows.
* New: nucleo pull and nucleo push carry the content model in model/model.json, before terms and content. So do wp nucleo export and import.
* New: mobileArrows in nc/menu shows an arrow beside each item of the mobile panel.
* Improved: The Nucleo AI menu icon in the Dashboard is the Nucleo mark.
* Improved: The error for a $param in style names the exact bind key.
* Fixed: In the Dashboard, a relation in a repeater row added or moved by hand is saved under the right row.
* Fixed: 63 missing Italian translations.
* Other: Documentation updates.

= 0.5.14 =

* Fixed: In Nucleo Pro, "Check again" in Dashboard › Updates shows the new version right away. Before, the license check stayed cached for up to 24 hours and hid it. The update now also shows the Nucleo icon.

= 0.5.13 =

* New: A section list parameter can hold objects, with text, boolean and image fields declared in fields. Repeated copies read them with item.<field>.
* New: equals and map in a parameter bind: a boolean or a text picks a background, a layout or a variant.
* New: nc/slot block. The child blocks of nc/section-ref take its place in the section, for example the cards of a grid.
* New: In the mobile menu, a full-width dropdown panel under the header, extra content with nc/menu-extra, and styles for the toggle button while the menu is open.
* New: nc/accordion accepts child blocks through nc/accordion-item, including a menu. collapseBelow keeps the panels open from a breakpoint up, so footer columns fold into an accordion on mobile only.
* Improved: nc/text and nc/accordion accept layout styles, for example a grid. style.custom has the expanded and opened states.
* Improved: push --dry-run also checks the pages already on the site that use a section changed by the push.
* Improved: After a push, the pages that use a changed section are recompiled right away, for up to 15 seconds. The report warns about those still queued and those left on the previous version.
* Fixed: An empty image parameter removes the image instead of blocking the page with an error.
* Fixed: wp nucleo import and wp nucleo sync exit with code 1 when there are errors, and print the warnings. With errors, sync does not run --prune.
* Other: Documentation updates.

= 0.5.12 =

* Other: Publishes 0.5.11 on the website, with a corrected changelog. No code changes.

= 0.5.11 =

* New: The Nucleo Canvas theme lets the plugin print the header, footer and content layouts, which the plugin compiles and sanitizes. Nucleo Canvas 0.5.11 requires Nucleo 0.5.11.
* New: In the Nucleo Canvas theme, a mobile menu with an accessible toggle button, desktop dropdown submenus that open with touch and keyboard, floated images contained in the text.
* Improved: In the Nucleo Canvas theme, a 404 page with search, archive and search titles, links to the previous and next post, styles for galleries, wide and full alignments, tables, quotes, code, comments and forms.
* Other: Updates to the website and the theme documentation.

= 0.5.10 =

* Fixed: On the WooCommerce product page, with JavaScript delayed until the first interaction, a click on the gallery magnifier opens the lightbox even when it is the visitor's first interaction. Before, that click was lost.
* Other: Updates to the website, the plugin listing and the documentation, for the new guides and the screenshots.

= 0.5.9 =

* Fixed: After a Nucleo update, the first request to the admin or to WP-CLI no longer ends in a fatal error. It happened once, on sites with at least one Nucleo page.

= 0.5.8 =

* New: A defer rule can load a plugin script at the visitor's first interaction or when the browser is idle. With group it delays the script, its dependents and their inline code together; with replay it repeats the first click after the scripts run.
* New: A rule can target a script printed outside the WordPress queue, by a part of its URL or of its code. Consent banners, payments and captchas are not delayed without force.
* Improved: Rules also apply to scripts enqueued late and to script modules. jQuery, cart and checkout are not delayed without force.
* Improved: assets-rules-set reports ignored rules and delays that do not apply, with the reason.
* Improved: Nucleo is tested with WordPress 7.2 and PHP 8.6.
* Fixed: A rule with no page types applies to all pages. Before, it was dropped without notice.
* Fixed: The default rules for form plugins no longer remove assets where the form is on the page through a shortcode, a block or a widget.
* Other: Updates to the website, the CLI and the documentation, for the new guides and the JavaScript commands.

= 0.5.7 =

* Improved: On the Plugins screen, the name of Nucleo says what the plugin does: AI page builder and MCP server.
* Other: Updates to the plugin listing, the public repository and the changelog, to align the texts.

= 0.5.6 =

* Improved: On the Plugins screen, Nucleo shows the author and the link to the plugin site.
* Other: Updates to the plugin listing and the theme documentation, to align the texts.

= 0.5.5 =

* Improved: The Nucleo Canvas theme is ready for the WordPress.org theme directory. The package for the directory has no updater and contacts no external service.
* Fixed: In the Nucleo Canvas theme, long titles, code blocks, tables and embeds no longer widen the page on mobile.
* Fixed: In the Nucleo Canvas theme, the featured image no longer touches the text that follows.
* Improved: The Nucleo Canvas theme has a new screenshot, which shows the theme without plugins.

= 0.5.4 =

* Fixed: With critical CSS on, a Nucleo page no longer shifts its layout on mobile. In the lab test CLS goes from 0.77 to 0.
* Improved: With a published critical CSS, the compiled CSS of the page is printed inline in place of its link. Over 50 kB it stays a link.
* Improved: Deferred stylesheets apply all at once, when the last one has arrived.
* Improved: critical-set accepts sheets, the list of stylesheets the page loads, and looks for rules only there. The nucleo critical command sends it on its own.
* Action needed: The Critical CSS box of the Performance page is gone. Publish critical CSS with nucleo critical or with the external service.

= 0.5.3 =

* Action needed: The OAuth scope nucleo:admin no longer exists. A connected agent no longer runs site-import, settings-set and mail-log: they stay in the dashboard, in WP-CLI and in the Nucleo CLI.
* Action needed: The MCP endpoint accepts only an OAuth token. A client set up with an application password gets 401 and connects again with OAuth.
* Security: status, settings-get, site-export and wpml-check require the nucleo:read scope; cache-rebuild, icons-set and site-options-set require nucleo:design.
* Security: With an OAuth token, site-options-set does not download language packs.
* Improved: An authorization request that still contains nucleo:admin ignores that scope, without an error.
* Fixed: The license files of the font metrics and of Friendly Captcha have the .txt extension.

= 0.5.2 =

* Action needed: Saved form submissions use the meta keys _nucleo_form, _nucleo_data and _nucleo_context instead of _nc_form, _nc_data and _nc_context. The update renames the existing ones.
* Improved: The Friendly Captcha widget is updated to 1.1.5.
* Improved: JSON-LD is printed with wp_get_inline_script_tag.
* Improved: The readme says that layouts are printed by the Nucleo Canvas theme.
* Fixed: Three PHP files were missing the ABSPATH check.
* Fixed: The package for WordPress.org no longer shows settings and integrations whose code it does not contain.

= 0.5.1 =

* Security: forms decide the captcha exemption from their configuration, not from the request fields; an unknown OTP code gets a 400 error.
* Security: layouts and global sections require edit_theme_options; with an OAuth token, writing also requires the nucleo:design scope.
* Security: a section included in a page shows drafts, private and protected content only to users who can edit them; publishing and rebuilds use the permissions of the page author.
* Security: media import, form webhooks and the OAuth client connect only to the verified IP address and do not follow unverified redirects; the 100.64.0.0/10 and 198.18.0.0/15 ranges are blocked too.
* Security: nc/query lists only the content types allowed by collections; nc/collection parts reject visibility conditions.
* Security: in tabs, protected meta keys need the permission to edit the post; doc-preview with contextPostId needs the same permission.

= 0.5.0 =

* Improved: Internal changes that prepare the WPML integration of Nucleo Pro. Nothing changes for sites that use this package.

= 0.4.4 =

* Security: OAuth endpoints, native forms and custom fields read only the keys they expect and sanitize each value by type.
* Security: The document title goes through kses for users without unfiltered_html.
* Security: CSS values in styles, style.custom and tokens must follow a closed grammar: numbers with units, colors, keywords, quoted names and a fixed list of CSS functions.
* Action needed: A generic nc/embed accepts only oEmbed providers known to WordPress. The nucleo/embed_hosts filter adds other hosts.
* Improved: The cache conflict notice has a Dismiss link and stays closed until the conflicts change.
* Improved: Every PHP file checks ABSPATH, and block titles and condition labels are translatable.
* Improved: The Friendly Captcha widget is updated to 1.1.3.
* Action needed: doc-create, doc-patch and layout-conditions-set refuse a new or changed language condition, because this package does not detect the language of the request. Site import and push remove it and return a warning. Conditions saved earlier stay.
* Fixed: The agent guide no longer points to kit-list or to the woo/* blocks, which this package does not contain.

= 0.4.3 =

* Action needed: style.custom is a list of structured rules; Nucleo builds the selector from closed lists (state, inner element, position, pseudo-element). Documents in the previous format are converted on load.
* Action needed: critical-set uses the CSS it receives as a list of selectors and saves the matching rules of the local stylesheets; the others are dropped.
* Security: SVG icons, preview and SEO meta tags go through wp_kses or esc_* where they are printed; JSON-LD uses wp_json_encode.

= 0.4.2 =

* Improved: MCP tool descriptions say when to use each tool and which tool to use instead.

= 0.4.1 =

* New: Repeater and relation fields and field groups on a taxonomy work in Free too.
* Action needed: The artifact store moves from wp-content/cache/nucleo to uploads/nucleo/store; the update moves the site folder.
* Action needed: The transients and the cookie of OTP codes and collections use the nucleo_ prefix instead of nc_.
* Improved: Captcha scripts, the menu style and the preview style load with wp_enqueue_script and wp_enqueue_style.

Older versions: https://nucleowp.dev/en/changelog/
