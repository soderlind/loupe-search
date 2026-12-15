# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.9.1] - 2026-12-15

### Fixed

- With a persistent object cache (Redis, Memcached), search results cached before a reindex or index change were served for up to an hour, e.g. a total capped by the old hit limit. Clearing the cache now sets a new random generation token, part of every cache key (option `loupe_search_cache_generation`), so old results are never read, wherever transients are stored.

## [1.9.0] - 2026-12-15

### Fixed

- REST `POST /search` returned empty pages beyond hit 1000, even with a raised `loupe_search_max_total_hits`. Loupe rejects more than 1000 hits per request, and the error was swallowed. Deep pages are now fetched in chunks of 1000; facets are counted once.

### Added

- Terms facets in REST `POST /search` accept a `size` up to 1000 (was 50), and return `total`, the number of values with at least `minCount` hits. The `loupe_search_max_facet_size` filter changes the upper bound.

## [1.8.3] - 2026-12-15

### Fixed

- Facets count all values. Loupe counted only the first 100 values of a facet field in alphabetical order before the top buckets were picked, so e.g. an author facet showed only names starting with "A".
- Pagination of the REST search endpoint returned the first page's hits for every page when hits had equal scores. Ties were broken by descending post ID, reversing the engine order the pages are sliced from; ties now keep the engine order.

### Added

- `loupe_search_max_values_per_facet` filter (default 10000): how many distinct values are counted per facet.
- `loupe_search_max_total_hits` filter (default 1000, per post type): raises the hit limit of a large post type, so totals, facet counts and the page depth of REST `POST /search` cover every match.

### Changed

- A changed hit limit is rebuilt in the background without interrupting search. Loupe stores the limit in the index, so an index is opened with the limit it was built with until `WP_Loupe_Auto_Reindex` has built a replacement with the new limit and swapped it in. Opening it with the new limit would make Loupe migrate the live index in place, which fails on large indexes ("database table is locked"). A failed rebuild is retried later (with backoff), and the search cache is cleared when the new index is swapped in.

## [1.8.2] - 2026-12-10

### Changed

- Updated the bundled Loupe library from 1.1.7 to 1.1.9 (with loupe/matcher 0.4.3 and doctrine/dbal 4.6.0). Loupe now ships the facet comma and list value fixes ([loupe-php/loupe#387](https://github.com/loupe-php/loupe/pull/387), [loupe-php/loupe#391](https://github.com/loupe-php/loupe/pull/391)), so their local patches are removed. `reset-index.patch` is rebased onto 1.1.9.
- `bin/strauss.sh` applies patches without fuzz, so a patch that drifted from the bundled source fails the build instead of being applied at the wrong line.

## [1.8.1] - 2026-12-04

### Fixed

- `GET /wp-json/loupe-search/v1/search` with an empty or blank `q` now returns 400 `wp_loupe_missing_query`, as documented and as the POST route already did. Before, it returned 200 and listed every post.

## [1.8.0] - 2026-12-04

### Changed

- Tested up to WordPress 7.2.

### Fixed

- Saving a post no longer fails with a fatal error when the post cannot be written to the search index (e.g. a field changed type since the index was built). The error is logged and the new `loupe_search_index_error` action fires.
- A reindex (settings page, REST, WP-CLI) no longer stops on a document that does not match the index schema. Only that document is skipped; the rest of the batch is indexed.
- Out-of-date indexes are rebuilt in the background after an update even when nobody visits the admin, e.g. on sites updated by auto-updates or WP-CLI. Before, the rebuild waited for the first admin page load. The check on each request only compares versions; the indexes are inspected in the WP-Cron run.

## [1.7.5] - 2026-12-01

### Fixed

- Facet values that contain a comma (e.g. "Oslo, Norway") are no longer split into separate, truncated values. Patched in the bundled Loupe library (`patches/loupe/loupe/facet-and-list-values.patch`).
- Searchable list fields (e.g. taxonomy terms or array meta values) holding numbers can now be searched by each number. Loupe joined list values as "0.10.1.2024", which was read as a single number. Numbers in array meta values are now indexed as text instead of being dropped. Existing indexes are rebuilt automatically in the background after the update.
- A full reindex (settings page, REST, WP-CLI) now rebuilds each unpartitioned index from scratch. Before, the index kept the field types Loupe locked from the first documents, so changing a field's type (e.g. from text to a list) made the reindex fail.

## [1.7.4] - 2026-11-18

### Added

- Search insights: contextual help on Dashboard → Search insights (Overview, Periods, Reading the lists, Export, Privacy) with a link to the Search insights settings.
- WordPress.org screenshot 7: the Search insights contextual help.

## [1.7.3] - 2026-11-18

### Fixed

- Search insights: the From and To dates on the report page now use the date format from Settings → General instead of the browser's locale, with a date picker that follows the site's language and start of week. Without JavaScript the browser's own date fields are used as before. Typed dates are checked before the report is applied, so an invalid or future date shows a message instead of silently using the previous date.

### Changed

- WordPress.org screenshots: updated screenshot 4 (Search insights settings tab) and added screenshot 6 (Search insights report).

## [1.7.2] - 2026-11-17

### Changed

- Search insights: "Searches without results" now lists only queries that found nothing in the whole period. A query that found results some of the time is listed only under Top searches, so the two lists no longer overlap. This applies to the report page and the Dashboard widget.
- Search insights: the "without results" total in the summary counts only searches for queries that found nothing in the whole period, so it matches the list.

## [1.7.1] - 2026-11-17

### Changed

- Search insights now follows WordPress admin design conventions:
  - Number columns are right-aligned.
  - The export button is next to the period heading, labelled "Export this period (CSV)".
  - The period links have a screen-reader heading, and "Custom" is shown as the current period.
  - Inline styles were moved to a stylesheet.
  - The Dashboard widget has more spacing.
- The settings save button is now labelled "Save Changes".

### Fixed

- "Delete all data permanently" now requires a confirmation checkbox, which is also checked on the server. The button is styled as a destructive action.

## [1.7.0] - 2026-11-17

### Added

- Search insights report moved to **Dashboard → Search insights**, with a Dashboard widget for the last 7 days. The settings tab links to it. ([loupe-search-block#9](https://github.com/soderlind/loupe-search-block/issues/9))
- Search insights periods: this month, last week, last month, last quarter and a custom date range, next to the last 7, 30 and 90 days. ([loupe-search-block#11](https://github.com/soderlind/loupe-search-block/issues/11))
- Search insights **Export CSV**: daily totals (day, query, searches, zero results, results sum) for the selected period. Queries that a spreadsheet would read as a formula are exported as text. ([loupe-search-block#11](https://github.com/soderlind/loupe-search-block/issues/11))

### Changed

- Docs list the Loupe Search Multilingual add-on and the Loupe Search Add-ons manager.
- Top searches no longer list queries that never returned a result; they appear only under searches without results. ([loupe-search-block#10](https://github.com/soderlind/loupe-search-block/issues/10))

### Fixed

- The Search column in post lists has a fixed width instead of taking up spare space. ([loupe-search-block#8](https://github.com/soderlind/loupe-search-block/issues/8))

## [1.6.0] - 2026-11-15

### Added

- Index partitions: add-ons can split a post type's index into several Loupe indexes, for example one per language, each with its own stemming and stop words. New filters `loupe_search_partitions`, `loupe_search_post_partition`, `loupe_search_partition_language`, `loupe_search_query_partitions` and `loupe_search_partition_label`; see [docs/filters.md](docs/filters.md#index-partitions). Without them nothing changes.
- The Dashboard's index health table shows a row per partition.

### Changed

- The internal `loupe_search_internal_document_added` action passes the partition as a third argument.

## [1.5.6] - 2026-11-15

### Fixed

- Field weights on the Fields tab no longer show as `1.0` (or `1,0` in some browser locales) next to saved weights shown as `1`, and a saved weight of `0` is no longer replaced by the default.
- The settings Help overview now lists the Search insights tab.

### Changed

- readme.txt lists every public filter and the `loupe_search_searched` action; the full reference is in docs/filters.md.
- The FAQ now explains that multi-word searches match all words, falling back to any word.
- Updated WordPress.org screenshots, including the Search insights tab.

## [1.5.5] - 2026-11-14

### Added
- Common words (stop words) such as "the", "er" or "på" are ignored in searches, so they no longer make most posts match. Bundled [Snowball](https://snowballstem.org/) lists for Danish, Dutch, English, Finnish, French, German, Italian, Norwegian, Portuguese, Russian, Spanish and Swedish are used for the index languages. A query of only stop words is searched as typed. Change the list with the new `loupe_search_stop_words` filter. Indexes are rebuilt automatically after updating.

### Changed
- Multi-word searches now return posts that contain every word, so common words such as "en" or "er" no longer match most of the site (for example "pc-en er treg"). If no post contains every word, posts that contain any of them are returned. Applies to the search page, the REST API and the search ability.

## [1.5.4] - 2026-11-14

### Fixed
- Search terms are now stemmed like indexed content, so inflected forms find each other (for example Norwegian "plager" also finds "plagene"). Exact matches still rank first. This patches the bundled Loupe library until [loupe-php/loupe#384](https://github.com/loupe-php/loupe/pull/384) is released.

## [1.5.3] - 2026-11-14

### Fixed
- REST search (and the Loupe Search block) no longer returns HTTP 400 when an index is out of date. After updating to 1.5.2, every existing index needed a reindex because the bundled Loupe library changed. The old index is now searched until it has been rebuilt.

### Added
- Indexes made stale by a plugin update are rebuilt automatically in the background (WP-Cron) on the first admin page load after the update.

## [1.5.2] - 2026-11-14

### Changed
- Updated the bundled Loupe library from 1.0.1 to 1.1.7 (with loupe/matcher 0.4.1 and doctrine/dbal 4.5.1).

## [1.5.1] - 2026-11-14

### Fixed
- Stemming now works for locales whose code the stemmer does not recognise. The language was the first two letters of the locale, so `nb_NO` and `nn_NO` (`nb`, `nn`) were never stemmed and three-letter locales got the wrong language, e.g. Filipino (`fil`) was stemmed as Finnish (`fi`). Locales are now mapped onto the stemmer's language codes. Reindex after updating.

### Added
- `loupe_search_language` filter to override the language used for stemming.

### Changed
- Docs: list the Loupe Semantic Search add-on.

## [1.5.0] - 2026-11-13

### Changed
- Requires WordPress 7.0 or later.

### Added
- `loupe_search_advanced_hits` filter: rerank or add hits in REST `POST /search` after the merge-level sort and before pagination. The context carries the searched post types, filter and sort strings, the payload, the hit limit and a `matches_filter` callback that returns the candidate post IDs matching the request's filter. Added hits must be of a searched post type, pass the public-visibility check and raise `totalHits`.
- `loupe_search_order_results` now also receives the searched post types and the applied field sort (backwards compatible).
- `loupe_search_settings_tabs` filter: add-ons can add their own tab to Settings → Loupe Search, after the built-in tabs (which they cannot replace). Loupe Semantic Search uses it.
- `loupe_search_is_post_indexable( $post )` function: the indexer's own indexability check (post type, status, password, `loupe_search_is_indexable` including exclusions) for add-ons that keep their own index.

### Fixed
- REST `GET` and `POST /search` skipped post types registered on `init`, such as bbPress forums, topics and replies and post types from CPT UI or a theme. The public search scope was resolved on `plugins_loaded`, before those types existed, so they counted as non-public. The scope is now resolved again on `rest_api_init`.

## [1.4.0] - 2026-10-27

### Added
- Exclude individual posts from search: a *Search* column, Quick Edit checkbox and *Exclude from search* / *Include in search* bulk actions on the post list, plus a *Loupe Search* panel in the editor sidebar. The index updates immediately. Exclusion hides a post from search results only; it is not access control. Fixes [#69](https://github.com/soderlind/loupe-search/issues/69).
- The Dashboard health table shows the number of excluded posts per post type, and the index-status REST response includes `excluded`.
- Search insights (opt-in, off by default): a new Settings tab with the top 20 searches, the top 20 searches without results and the average result count for the last 7, 30 or 90 days. Stores daily totals per normalized query only — no IP address, user, user agent or time of day. Counts front-end visitor searches (the search page, and REST searches that send `countSearch: true`); skips admins, bots, WP-CLI and admin screens, and discards email- or phone-like queries. 90-day retention by default, purged daily; Clear all data button; suggested privacy policy text. Uninstall removes the table, settings and cron event. Fixes [#70](https://github.com/soderlind/loupe-search/issues/70).
- REST: `countSearch` parameter on `GET` and `POST /search`.
- REST: public `GET /search-fields` route listing the searchable post types and the fields each one can filter, facet and sort on, so front ends can offer only allowed options.
- `loupe_search_searched` action and `loupe_search_insights_should_count` filter.
- Docs: recipes for excluding posts by rule and for honouring an SEO plugin's noindex via `loupe_search_is_indexable`.

### Fixed
- REST `POST /search`: `attributesToHighlight` and `attributesToCrop` were silently dropped for every field, so `_formatted` was never returned. The highlightable-field allowlist now reads the field names from the schema correctly.
- REST search: `_formatted` values are now filtered to inline highlight tags (`mark`, `em`, `strong`, `span`, `b`, `i`), so stored markup can't reach the page as HTML.
- The *reindex needed* admin notice now ignores excluded posts, matching the Dashboard health table.

## [1.3.8] - 2026-10-02

### Added
- bbPress support: forums, topics and replies are indexed only when their forum and all parent forums are public. Making a forum private, hidden or public again, or moving a forum or topic, automatically re-checks the affected sub-forums, topics and replies.
- `loupe_search_is_indexable` filter to keep individual posts out of the index.
- `loupe_search_indexable_post_statuses` filter to index extra publicly viewable statuses per post type.

### Fixed
- WP-CLI: the `wp loupe-search` command was registered under the old `WPLoupe` namespace, so every `wp` command crashed on sites where Loupe Search is active.
- A full reindex (settings screen and `wp loupe-search reindex`) now applies the same rules as saving a post, so password-protected posts are no longer indexed by a reindex.

### Changed
- Updated npm development and production dependencies.

## [1.3.7] - 2026-09-27

### Added
- Admin notice that prompts a reindex when a configured post type's index is missing, unreadable, or out of date — for example after upgrading or on multisite where each site keeps its own index. Includes a one-click link to the reindex dashboard.
- The Dashboard “Index health” now shows the indexed document count per post type and flags an empty index (0 documents while content exists) as needing a reindex, instead of reporting it as ready.

### Security
- The index directory is now protected from direct web access with `.htaccess` (Apache), `web.config` (IIS) and `index.php` files, so the SQLite index — which can contain private post data — is no longer directly downloadable. Nginx users must deny access to the directory in their server config. Fixes [#62](https://github.com/soderlind/loupe-search/issues/62).

### Fixed
- Search now applies the site locale for stemming and stopwords; previously the language was only used for the instance cache key and Loupe always ran in English. Fixes [#57](https://github.com/soderlind/loupe-search/issues/57).
- Sortable fields no longer force a sort on every search. Marking a field sortable only makes it eligible for sorting; regular searches keep Loupe's relevance ordering, and an explicit, validated sort can still be requested. Fixes [#64](https://github.com/soderlind/loupe-search/issues/64).
- Typo tolerance now defaults to enabled when the settings were never saved, matching the settings UI; a saved-but-unchecked value still disables it. Fixes [#58](https://github.com/soderlind/loupe-search/issues/58).
- Permanently deleting a post — including via `wp_delete_post()` or when the trash is bypassed — now removes it from the index. Previously only trashing did. Fixes [#59](https://github.com/soderlind/loupe-search/issues/59).
- Multisite installs now store the index under `loupe-search-db/site-{blog_id}` so networked sites no longer share and overwrite one index. Fixes [#56](https://github.com/soderlind/loupe-search/issues/56).
- The SQLite availability check now runs before the loader instantiates the SQLite-backed components. Fixes [#63](https://github.com/soderlind/loupe-search/issues/63).

## [1.3.6] - 2026-09-26

### Fixed
- Match highlighting no longer strips paragraph and layout markup in block themes such as Twenty Twenty-Five; matched terms are now highlighted in place within the rendered `core/post-content`, preserving the theme's markup. Fixes [#54](https://github.com/soderlind/loupe-search/issues/54).
- A custom highlight tag that reuses a common element (e.g. `<span class="hit">`) no longer causes ordinary elements of the same name to be skipped, so matches inside them are highlighted correctly.

## [1.3.5] - 2026-09-23

### Added
- New `loupe_search_order_results` filter to customize how results are ordered or grouped across post types. See the Filters documentation.

### Fixed
- The indexer now runs during WP-Cron, so scheduled posts and cron-driven imports/syncs are indexed automatically instead of being skipped. Fixes [#52](https://github.com/soderlind/loupe-search/issues/52).
- Search result ordering now respects field weights (heavier fields rank higher), and results are merged across post types by relevance instead of always grouping one post type above another. Fixes [#51](https://github.com/soderlind/loupe-search/issues/51).
- Match highlighting now works in block themes that render full post content via `core/post-content` (e.g. Twenty Twenty-Five); previously only the title was highlighted on those themes. Fixes [#50](https://github.com/soderlind/loupe-search/issues/50).

## [1.3.4] - 2026-09-22

### Fixed
- Loupe Search is now fully self-contained: its bundled Composer dependencies (Loupe, Symfony, Doctrine, PSR, etc.) are namespace-scoped with [Strauss](https://github.com/BrianHenryIE/strauss) under `Soderlind\Plugin\LoupeSearch\Vendor\`, so they can no longer collide with different versions of the same libraries loaded by the active theme or another plugin. This fixes fatal errors (e.g. a `TypeError` on load) that appeared with many themes whose `functions.php` loads its own bundled Composer libraries; library-free themes such as Twenty Twenty-Five were never affected. The language detector (`nitotm/efficient-language-detector`) stays unscoped and is registered in the scoped Composer metadata so index/version hashing keeps working.

## [1.3.3] - 2026-09-22

### Fixed
- Categories and tags are now indexed when a post is created or updated. The indexer switched from `save_post_{type}` to `wp_after_insert_post`, which fires after a post's terms and meta are saved. Fixes [#41](https://github.com/soderlind/loupe-search/issues/41). Props [@Zodiac1978](https://github.com/Zodiac1978).
- Renaming or deleting a category/tag now reindexes the posts attached to that term, so search reflects the new term name immediately instead of after a manual reindex. Fixes [#43](https://github.com/soderlind/loupe-search/issues/43). Props [@Zodiac1978](https://github.com/Zodiac1978).
- `Plugin URI` header now points to the GitHub repository instead of a WordPress.org URL, which is not allowed for that field. Fixes [#38](https://github.com/soderlind/loupe-search/issues/38). Props [@Zodiac1978](https://github.com/Zodiac1978).
- i18n cleanups: the deprecated ability and category alias descriptions now name the deprecated `wp-loupe/*` slug (instead of repeating the current name), a trailing space and a needless `>= %s` translatable string were removed, and a missing closing quote in the Prefix Search help text was fixed. Fixes [#36](https://github.com/soderlind/loupe-search/issues/36). Props [@Zodiac1978](https://github.com/Zodiac1978).

## [1.3.2] - 2026-09-22

### Added
- Opt-in match highlighting on the default WordPress search results. Toggle it with the new **Highlight Matches** checkbox on Settings → Loupe Search → Search Behavior (off by default), or override in code with the `loupe_search_highlight` filter. Titles then wrap matched terms in `<mark>` and excerpts become highlighted, cropped snippets built around the match. Tune it with `loupe_search_highlight_fields`, `loupe_search_highlight_start_tag` / `loupe_search_highlight_end_tag`, `loupe_search_highlight_crop_fields`, `loupe_search_highlight_crop_length`, and `loupe_search_highlight_crop_marker`. Matches come from Loupe (so typo-corrected queries still highlight), and highlight tags are sanitized to a safe inline allowlist. See [docs/filters.md](docs/filters.md#highlighting).
- Highlighting works in both classic and block themes. Titles highlight via the `the_title` filter; block-theme excerpts are highlighted by re-injecting the snippet into the `core/post-excerpt` block output, because that block strips tags with `wp_trim_words()`.

### Fixed
- Fatal error when the legacy **WP Loupe** plugin was active alongside Loupe Search: both declared the same classes in the `Soderlind\Plugin\WPLoupe` namespace, so loading one while the other was active died with "Cannot declare class ... already in use". Loupe Search now lives in the `Soderlind\Plugin\LoupeSearch` namespace and stands down with an admin notice while WP Loupe is active, so the two never run at once.

## [1.3.1] - 2026-09-17

### Fixed
- Typo tolerance settings (alphabet size, index length, first-character double counting, prefix search, and thresholds) were silently ignored because Loupe's immutable `TypoTolerance` builder methods returned a new instance that was discarded. Props [@Zodiac1978](https://github.com/Zodiac1978).
- Admin JavaScript strings were not translatable because `wp_set_script_translations()` was never called for the `loupe-search-admin` script. Props [@Zodiac1978](https://github.com/Zodiac1978).
- Fixed the broken link to the "Efficient Similarity Search in Very Large String Sets" research paper in the typo tolerance settings description. Props [@Zodiac1978](https://github.com/Zodiac1978).

## [1.3.0] - 2026-09-01

### Security
- Hardened the WordPress Abilities API integration (`loupe-search/search`, `loupe-search/get-post`, and their deprecated `wp-loupe/*` aliases). The `loupe-search/get-post` ability could return the full body of a published but password-protected post, because it ran the `the_content` filter on raw content without checking `post_password_required()`. It now returns a 404 and never exposes protected content.
- Password-protected posts could surface through the `loupe-search/search` ability and the public REST search when a post gained its password after being indexed, leaving a stale index document. Both now exclude such posts via a shared visibility gate.

### Changed
- The `loupe-search/search` and `loupe-search/get-post` abilities and the REST search endpoints now share one public-visibility gate: published, public post type, and not password protected.
- The `loupe-search/get-post` ability returns proper HTTP status codes (400 for an invalid id, 404 when not viewable) instead of a status-less error.

### Fixed
- The index now purges a post's document when it becomes unpublished or password protected, instead of leaving a stale copy behind.

### Added
- A search benchmark harness.

## [1.2.6] - 2026-08-05

### Fixed
- Reindexing failed with `Cannot open for reading gzip` because the release package omitted `vendor/loupe/matcher/dictionaries/*/dictionary.gz`. The decompounder's `index_*.bin` / `hashes_*.bin` files are a runtime cache built from that archive, not package contents, so without it the dictionary could never be built.

## [1.2.5] - 2026-08-05

### Changed
- The plugin description now summarises what the search does, and Plugin URI points at the WordPress.org listing.
- Tested up to WordPress 7.1.

### Fixed
- The settings help panel still called the plugin "WP Loupe".

## [1.2.4] - 2026-08-03

### Security
- The unauthenticated `POST /search` route and the `loupe-search/search` ability now scope the Loupe query itself to public post types. Previously the hit total and the facet counts were derived from all indexed matches and only the returned rows were filtered, which could reveal how much non-public content is indexed.

### Changed
- The minimum PHP version is now 8.3. The plugin's dependencies (`joomla/string`, `doctrine/dbal`, `mjaschen/phpgeo`) already required PHP 8.2/8.3, so the previously advertised 8.1 requirement was not accurate.
- Stored data moved off the `wp_` prefix, which is reserved for WordPress core. Options `wp_loupe_custom_post_types`, `wp_loupe_fields` and `wp_loupe_advanced` are now `loupe_search_custom_post_types`, `loupe_search_fields` and `loupe_search_advanced`, and the nested `wp_loupe_post_type_field` key is now `loupe_search_post_type_field`. Existing settings are migrated automatically on first load; no action is required.
- Constants `WP_LOUPE_FILE`, `WP_LOUPE_NAME`, `WP_LOUPE_PATH` and `WP_LOUPE_URL` are now `LOUPE_SEARCH_FILE`, `LOUPE_SEARCH_NAME`, `LOUPE_SEARCH_PATH` and `LOUPE_SEARCH_URL`.
- The settings screen slug changed from `wp-loupe` to `loupe-search`, so the settings URL is now `options-general.php?page=loupe-search`. The settings groups, section and field IDs, the admin asset handles and the localized `wpLoupeAdmin` object (now `loupeSearchAdmin`) were renamed to match.
- Search result transients are now prefixed `loupe_search_cache_` instead of `wp_loupe_search_`. Stale caches from earlier versions are removed during the migration.

### Removed
- The 12-hour transient cache in front of `GET /search`. Caching every query and pagination combination from an unauthenticated route could grow the options table without bound; the underlying Loupe query is already cached by `WP_Loupe_Search_Engine`.
- Third-party CLI entry points and build config from the distributed archive (`nitotm/efficient-language-detector/bin/`, `symfony/console/Resources/bin/`, `*.neon`, `*.yml`, `Makefile` and similar), which are not permitted in a WordPress.org payload.
- The unused n-gram databases from the distributed archive. Loupe reads only `resources/ngrams/blob/large.*`, so the release package drops from 197 MB to 25 MB. The 28 MB `large.php` also exceeded the memory limit of the WordPress.org pre-commit linter, which blocked the release.

### Fixed
- The indexer hooked its own deprecated `wp_loupe_field_post_content` filter to strip tags from post content. It now uses `loupe_search_field_post_content`.

### Added
- `WP_Loupe_Utils::get_public_indexed_post_types()`, the single source of truth for what unauthenticated endpoints are allowed to search.
- `loupe_search_max_cacheable_query_length` filter (default 128). Queries longer than this are executed but not cached.

## [1.2.3] - 2026-08-02

### Changed
- Updated the plugin screenshots to reflect the current settings UI.
- Corrected the screenshot descriptions in `readme.txt` to match the current Search Behavior tab (tokenization, prefix search, typo tolerance).

### Internal
- Added unit tests for the indexer, the plugin loader and the deprecated `WP_Loupe_Search` facade, and strengthened the existing hook, abilities and REST tests.

## [1.2.2] - 2026-07-30

### Security
- Public REST search endpoints (`GET`/`POST /search`) and the `loupe-search/search` and `wp-loupe/search` abilities now only return results from public post types, so a configured non-public post type can no longer be exposed through them.
- `sanitize_fields_settings()` now sanitizes the nested post-type keys (via `sanitize_key()` and `post_type_exists()`) and constrains field-name keys to a safe character set.

### Changed
- Updated the bundled Loupe search engine from 0.13.x to 1.0.1: compound-word decomposition for English and German, improved excerpt cropping, and more accurate query-language detection.

### Removed
- The bundled `yahnis-elsts/plugin-update-checker` library. Updates for the WordPress.org copy are served by WordPress.org.

### Fixed
- Admin help-tab CSS is now enqueued via `wp_add_inline_style()` instead of being printed in an inline `<style>` tag.
- Removed a broken documentation link from `readme.txt` and excluded development/test folders (vendor test suites, the update checker) from the release package via `.distignore`.

## [1.2.1] - 2026-07-28

### Fixed
- The `loupe_search_post_types` filter now applies everywhere. It was only applied when resolving the front-end search scope, so the indexer, the REST API and the WordPress Abilities kept using the raw settings value. All four now resolve post types through `WP_Loupe_Utils::get_indexed_post_types()`. The settings screen still shows the stored option.
- Uninstalling now deletes the `wp_loupe_custom_post_types`, `wp_loupe_fields` and `wp_loupe_advanced` options and the cached search results, on every site of a multisite network. Previously only the index directories were removed.
- Removed a bootstrap short-circuit that skipped plugin initialization on REST requests whose path did not start with `/wp-json/wp-loupe`. The prefix predated the `loupe-search/v1` namespace and would have suppressed registration of the plugin's own routes.
- The Composer package is now `soderlind/loupe-search`, and its PSR-4 prefix is no longer over-escaped.
- The `makepot` script wrote `languages/wp-loupe.pot`, which is not the file the plugin loads. It now targets `languages/loupe-search.pot`. The template has been regenerated: it picks up the ability and highlighting strings added in 1.2.0 and corrects a plugin URI that still pointed at the old repository. The npm package is renamed to `loupe-search` to match.

### Removed
- `WP_Loupe_Migration`. The class was never loaded — nothing required the file or referenced the class — and part of it called a `WP_Loupe_Index_Service` class that does not exist. Its `post_date` column work is done by `WP_Loupe_Indexer::ensure_required_columns()`.
- `WP_Loupe_Utils::is_post_indexable()`, an unused duplicate of `WP_Loupe_Indexer::is_indexable()`.

### Documentation
- Added [docs/architecture.md](docs/architecture.md), a map of the components, request routing, the indexing and search flows, the invariants and where to make changes.
- Added a `docs/` index and linked it from the README.
- Corrected the filter reference, the rename notes and the MCP-to-Abilities migration guide, and reworked the search API guide as a tutorial.

## [1.2.0] - 2026-07-27

### Added
- REST search now supports opt-in highlighting and cropping. Send `attributesToHighlight` and/or `attributesToCrop` (field names or `["*"]`) to the POST `/search` endpoint; each hit then includes a `_formatted` object with matched terms wrapped in tags and/or cropped snippets. Tag/marker and length are configurable via `highlightStartTag`, `highlightEndTag`, `cropLength`, and `cropMarker`. Highlight tags are sanitized to a safe allowlist.

### Changed
- WordPress Abilities are now registered as `loupe-search/search` and `loupe-search/get-post` under the `loupe-search` category. The legacy `wp-loupe/search` and `wp-loupe/get-post` abilities (category `wp-loupe`) remain registered as deprecated aliases and will be removed in a future major release.

## [1.1.1] - 2026-07-27

### Fixed
- Front-end search now works when a public, searchable post type (e.g. attachments) is not indexed. Previously the plugin bailed out and fell back to WordPress's default search, returning no Loupe results.

## [1.1.0] - 2026-07-26

### Changed
- Developer filters now use the `loupe_search_*` prefix (e.g. `loupe_search_db_path`, `loupe_search_post_types`, `loupe_search_posts_per_page`, `loupe_search_index_protected`, `loupe_search_field_{$field_name}`, `loupe_search_schema_{$post_type}`, `loupe_search_is_safely_sortable_{$post_type}`).
- REST namespace is now `loupe-search/v1` (e.g. `/wp-json/loupe-search/v1/search`).
- WP-CLI command is now `wp loupe-search` (e.g. `wp loupe-search reindex`).
- Index database folder is now `wp-content/loupe-search-db`. Existing installs keep using the legacy `wp-content/wp-loupe-db` folder automatically if it is present.

### Deprecated
- The `wp_loupe_*` filter names are deprecated since 1.1.0. They still fire via `apply_filters_deprecated()` for backward compatibility and will be removed in a future major release.
- The `wp-loupe/v1` REST namespace is deprecated since 1.1.0; the routes are still registered as an alias and will be removed in a future major release.
- The `wp wp-loupe` WP-CLI command is deprecated since 1.1.0; it still runs (with a warning) as an alias and will be removed in a future major release.
- The legacy `wp-content/wp-loupe-db` folder name is deprecated since 1.1.0.

## [1.0.0] - 2026-07-24

### Added
- Redesigned settings screen with three tabs: **Dashboard**, **Fields**, and **Search Behavior**.
- Dashboard tab showing per-post-type index health (Ready / Needs reindex / Not indexed) with published counts, a reindex panel with a determinate progress bar and Cancel button, and a system status check for required PHP extensions.
- New REST endpoint `GET /wp-json/wp-loupe/v1/index-status` returning index health for configured post types.
- `WP_Loupe_Utils::get_requirements_checks()` for structured requirement diagnostics.

### Changed
- Replaced the Select2 post-type dropdown with an accessible native checkbox picker.
- Field configuration for each post type is now shown in collapsible accordions.
- Reindexing is consolidated on the Dashboard and shows determinate progress with a Cancel option.
- Updated the contextual help tabs to match the redesigned settings screen and removed references to controls that no longer exist (Languages, Typo Thresholds).

### Removed
- Removed the Select2 dependency and its bundled assets.
- Removed the auto-update settings toggle; per-plugin auto-updates are now handled by WordPress core (see `docs/adr/0001-defer-auto-updates-to-core.md`).

## [0.8.5] - 2026-07-23

### Added
- WordPress Abilities API integration (WordPress 6.9+): registers `wp-loupe/search` and `wp-loupe/get-post` abilities for native AI agent and automation discovery.

### Changed
- Lowered minimum PHP requirement to 8.1 and raised minimum WordPress to 6.9.
- Prepared the plugin for the WordPress.org plugin directory: updates are now handled by WordPress.org.

### Removed
- Removed the experimental MCP (Model Context Protocol) server, token service, and WP-CLI token commands in favor of the WordPress Abilities API. **Breaking change** — see the [migration guide](docs/migration-mcp-to-abilities.md).
- Removed the GitHub-based plugin updater.

## [0.8.4] - 2026-04-13

### Changed
- Bumped `loupe/loupe` to 0.13.12.
- Bumped the PHPUnit test stack to `phpunit/phpunit` 12.5 and `pestphp/pest` 4.5.
- Updated JavaScript tooling dependencies and lockfile to address open dependency advisories.
- Updated PHPUnit configuration and legacy test method names for PHPUnit 12 compatibility.

## [0.8.3] - 2026-03-05

### Fixed
- `should_intercept_query()` now validates that all public searchable post types are indexed before intercepting generic searches, preventing silent exclusion of unindexed CPTs.

### Changed
- Added DocBlocks for methods in search hooks, token service, and indexer classes.

## [0.8.2] - 2026-02-26

### Changed
- Enhanced README with WP Loupe compatibility note.
- Updated dev dependencies (`basic-ftp` 5.0.5 → 5.2.0).

## [0.8.1] - 2026-02-20

### Fixed
- Search hooks now activate for AJAX requests (e.g., live search), resolving missing results in AJAX-powered search forms.
- Pagination respects the query `posts_per_page` variable before falling back to the global option.
- `should_intercept_query()` intercepts AJAX search requests, not only main queries.

### Changed
- Search engine retrieves up to 1 000 hits per post type before client-side paging to prevent truncated result sets.
- Updated PHP and JavaScript dependencies.

## [0.8.0] - 2026-01-01

### Added
- Batched reindexing to avoid admin request timeouts on large sites.
- Admin-only maintenance REST endpoint: `POST /wp-json/wp-loupe/v1/reindex-batch`.
- WP-CLI command for batched reindexing: `wp wp-loupe reindex`.
- Pest test runner (dev) alongside PHPUnit.

### Changed
- Reindexing is triggered via a separate admin UI button (not tied to saving settings).

### Documentation
- Updated reindexing and testing docs (admin UI, REST, WP-CLI).

## [0.7.0] - 2025-12-18

### Added
- Override hook for meta-field sortability: `wp_loupe_is_safely_sortable_meta_{$post_type}`.
- Search API guide with hook-based field preparation examples (facets, geo, sorting).

### Fixed
- Geo-point meta fields are treated as sortable-safe (enables geo distance sorting when a geo field is stored as post meta).

## [0.6.0] - 2025-12-18

### Added
- Split search into side-effect free engine plus front-end-only hooks.
- Advanced REST search API: `POST /wp-json/wp-loupe/v1/search` (JSON filters, facets, geo, explicit sorting).

### Removed
- Bundled UI integration (block/shortcode/search form override). Build your own UI using the REST API.

### Changed
- Upgraded `loupe/loupe` to 0.13.4 and added stricter runtime requirements checks.

### Fixed
- Reindexing now safely rebuilds/migrates indexes across Loupe schema upgrades.
- Guarded against empty `wp_loupe_db_path` filter values.

## [0.5.7] - 2025-11-11

### Added
- Always expose core WordPress fields (`post_title`, `post_content`, `post_excerpt`, `post_date`, `post_modified`, `post_author`, `permalink`) in REST post-type field discovery and settings UI regardless of indexing status.

### Changed
- Field discovery now seeds from core fields before merging schema-derived and meta keys to ensure consistent availability in admin UI.

### Fixed
- Typo in 0.5.6 changelog entry ("dependecies" -> "dependencies").

## [0.5.6] - 2025-11-11

### Changed
- Updated dependencies to latest versions


## [0.5.5] - 2025-11-10
### Added
- Settings toggle to enable/disable automatic plugin updates (defaults enabled)
- Schema manager unit test validating baseline `post_date` only
- Updated translation template (`languages/wp-loupe.pot`) with new settings strings
- Unit tests for token service (rate limit bounding & revoke-all) and settings sanitization (auto-update default, field filters)
- Upgrade note covering automatic `post_date` field + SQLite column migration (inline ≤2000 posts; scheduled otherwise) with opt-out (`WP_LOUPE_DISABLE_AUTO_REINDEX`) and manual rebuild fallback

### Changed
- Default schema construction simplified to mandatory baseline (`post_date` only); all other fields are post-type scoped
- Readme wording trimmed to reduce promotional language
- Extracted MCP token issuance & rate limit persistence from settings page into `WP_Loupe_Token_Service` (separation of concerns, improved maintainability & testability)
- Relocated auto-update checkbox to Advanced tab for clearer grouping of maintenance options

### Fixed
- Structural mismatch in `WP_Loupe_Schema_Manager::get_default_schema()` which previously mis-read saved settings globally
- Consistent hard-bounding of rate limit values during persistence (avoids accidental oversize windows/quotas)

### Documentation
- Clarified schema baseline behavior and auto-update control in README changelog
- Added internal developer note (in code comments) about token service extraction rationale
- Documented migration path & reindex strategy for newly enforced `post_date` column/field

### Notes
- Minor internal refactor ahead of future schema expansion; added test coverage for schema baseline
- Service extraction sets foundation for future MCP feature growth (scopes, audit logging)

## [0.5.4] - 2025-09-30
### Added
- Automatic plugin update infrastructure (filter-based) with constant opt-out
- Migration ensuring mandatory `post_date` field presence after Loupe upgrade; conditional reindex (immediate ≤2000 posts, scheduled otherwise)

### Fixed
- Publishing/indexing error from missing SQLite `post_date` column

### Notes
- Introduces migration path setting groundwork for future schema evolution

## [0.5.3] - 2025-09-30
### Added
- Copy buttons (with accessibility & status feedback) for manifest and protected resource endpoints in MCP settings
- Screen-reader friendly live region announcing copy success/failure

### Changed
- Further refined MCP settings layout; ensured no inline JavaScript remains for endpoint copying
- Minor wording tweaks in endpoint descriptions for clarity

### Fixed
- Defensive clipboard fallback path using hidden textarea to support insecure contexts / older browsers

### Notes
- Small UX iteration; next releases will focus on token issuance improvements & dynamic manifest enrichment

## [0.5.2] - 2025-09-29
### Added
- Rate limiting settings UI polish (clear separation of anonymous vs authenticated buckets)
- Discovery endpoints surfaced in settings (manifest & protected resource) for easier client setup

### Changed
- Removed POST `/commands` endpoint from the public endpoint list to avoid method confusion
- Centralized endpoint copy behavior into `admin.js` (removed inline script)
- Improved accessibility: added aria-live region for copy feedback

### Fixed
- Ensured `/.well-known/mcp.json` manifest reliably returns JSON once MCP enabled (rewrite + fallback logic)
- Clipboard copy fallback for browsers or contexts without `navigator.clipboard`

### Notes
- Prepares groundwork for broader rate-limit configurability and future manifest expansion

## [0.5.1] - 2025-09-29
### Added
- MCP token management UI (scope selection, TTL presets including indefinite, revoke-all, last-used tracking, copy-once display)
- Hybrid anonymous vs authenticated (scoped token) access model
- Secure HMAC-signed pagination cursors for `searchPosts`
- WP-CLI token issuance mirrored in admin registry

### Changed
- Wrapped MCP token table in panel container with unified max-width (840px)
- Reordered admin headings and standardized Save button placement

### Notes
- This is an incremental UI/UX refinement over 0.5.0 preview

## [0.5.0] - 2025-09-29
### Added
- Optional MCP (Model Context Protocol) server with discovery manifest and command routing
- Token-based authentication with scoped access (search.read, post.read, schema.read, health.read, commands.read)
- Hybrid anonymous + authenticated search access model
- Secure HMAC-signed cursor pagination for `searchPosts`
- Configurable rate limiting (separate anonymous vs authenticated windows & quotas)
- Admin UI for token issuance (TTL with indefinite option), revocation, last-used tracking
- WP-CLI commands for issuing tokens mirrored into admin registry

### Security
- Hashed token storage (raw value displayed once on creation)
- Pagination cursor tamper detection

### Documentation
- Comprehensive MCP documentation (`docs/mcp.md`) and design notes
- README and admin help text updates for MCP usage and configuration

### Changed
- Bumped minimum PHP requirement to 8.3
- Upgraded `loupe/loupe` dependency to 0.12.13

### Internal
- Added health check command and schema exposure utilities
- Refined factory and settings integration to surface MCP options

### Notes
- MCP feature is disabled by default and must be explicitly enabled in settings

## [0.4.3] - 2023-08-11
### Fixed
- Inline JavaScript using `wp_print_inline_script_tag`.
- Plugin [updates are handled automatically](https://github.com/soderlind/wordpress-plugin-github-updater?tab=readme-ov-file).

## [0.4.2] - 2023-03-17
### Fixed
- Customizer settings not being saved


## [0.4.1] - 2023-03-13
### Changed
- Update advanced settings documentation in README.md
- Update translations for new strings

## [0.4.0] - 2023-03-13
### Added
- Improved caching mechanisms for better performance
- Enhanced field configuration management
- Dedicated methods for taxonomy field handling

### Changed
- Refactored WP_Loupe_Factory class for better code organization
- Improved attribute extraction and configuration building
- Optimized sortable field checking with static caching

### Fixed
- More efficient handling of typo tolerance configuration

## [0.3.2] - 2023-03-12

### Fixed
- In readme.txt, update the `Tested up to` value to 6.7

## [0.3.1] - 2023-03-12

### Fixed
- Bug fix: Non-scalar fields no longer get selected by default for sorting when adding a new post type
- Improved field configuration UI to properly handle non-sortable fields

### Changed
- Updated translations for new strings

## [0.3.0] - 2025-03-12

### Added

- Added proper handling of database files when selecting/deselecting post types
- Improved custom field management with better support for sortable fields
- Enhanced error handling for sortable custom fields like date, text, and number fields
- Fixed issue with field display when creating/removing post type databases

### Changed

- Refactored JavaScript admin code for better maintainability
- Improved user feedback during database operations
- Separated database creation from content indexing process

## [0.2.3] - 2025-03-09

### Changed

- Enhanced field indexing to strictly respect settings configuration
- Improved schema manager to only include explicitly selected fields
- Refined factory class to ensure proper field filtering from settings
- Added filter `wp_loupe_field_{$field_name}` to allow field modification.

## [0.2.2] - 2025-03-08

### Changed

- Modified field indexing to only include explicitly selected fields in settings
- Updated schema manager to respect indexable field settings
- Improved field selection behavior in admin interface

## [0.2.1] - 2025-03-07

### Added

- Added translation support for admin interface
- Updated translation files with new strings

## [0.2.0] - 2025-03-07

### Added

- Added new field settings management interface in the settings page
	- Added ability to configure Weight, Filterable, and Sortable options per field
- Added help tabs to explain field configuration options
	- Added detailed explanations for Weight, Filterable, and Sortable fields
	- Added help sidebar with documentation link


## [0.1.7] - 2025-03-06

### Changed

- Refactored code: Replaced WP_Loupe_Shared trait with WP_Loupe_Factory class
- Improved code organization and maintainability
- Enhanced code structure for better testability

## [0.1.6] - 2025-03-06

### Changed

- Housekeeping


## [0.1.5] - 2025-03-06

### Fixed

- Fixed GitHub API authentication errors in updater class
- Resolved 403 errors when checking for plugin updates

## [0.1.4] - 2025-03-05

### Fixed

- Fixed issue with plugin update notification not showing in some cases
- Fixed GitHub release asset detection for automatic updates

## [0.1.3] - 2025-03-05

### Security

- Improved GitHub integration with proper API token handling
- Updated GitHub actions workflow for better release asset management

### Added

- Added plugin update success notification
- Improved GitHub release asset detection with regex pattern
- Updated installation instructions for automatic updates

### Changed

- Enhanced updater with better error handling
- Updated dependencies to latest versions

## [0.1.2] - 2025-03-04

### Added

- Added "Behind the scenes" documentation section explaining plugin's internal dataflow
- Added detailed step-by-step documentation on indexing and search processes
- Implemented automatic GitHub updates using YahnisElsts/plugin-update-checker library
- Added acknowledgement for third-party libraries used

### Changed

- Improved README documentation with more thorough explanations of architecture
- Enhanced code organization and comments for better developer understanding
- Simplified plugin update process with direct GitHub integration

## [0.1.1] - 2025-03-01

### Fixed

- Clear search results cache when reindexing, saving, updating or deleting posts.

## [0.1.0] - 2025-02-28

### Schema Management:

- Added a new class `WP_Loupe_Schema_Manager` to handle schema configurations for different post types, including methods to get indexable, filterable, and sortable fields.

### Indexing Enhancements:

- Introduced a `prepare_document` method in `WP_Loupe_Indexer` to create documents based on schema configurations.
- Modified the `reindex_all` method to use the `prepare_document` method for consistency and efficiency.

### Search Improvements:

- Enhanced the `search` method in `WP_Loupe_Search` to use schema-based fields for indexing and sorting, and added caching for search results to improve performance.
- Updated the `create_post_objects` method to fetch all posts in a single query, maintaining the search result order.

### Documentation:

- Added detailed documentation on how to customize the search schema for specific post types in `README.md`.

## [0.0.31] - 2025-02-27

- Update README.md

### Added

- Added post type selection in settings page
- Added support for all public post types in search
- Added default selection of 'post' and 'page' for new installations

### Changed

- Improved settings UI with Select2 dropdown for post type selection
- Updated post type handling in search index

## [0.0.20] - 2025-02-05

- Fix Typo in class-wp-loupe-loader.php

## [0.0.19] - 2025-02-04

### Changed

- Update dependencies

## [0.0.18] - 2025-02-03

### Changed

- Fixed return value in posts_pre_query to return null instead of posts for better WP Core integration

## [0.0.17] - 2025-02-02

### Added

- Added wp_loupe_posts_per_page filter hook for customizing posts per page
- Added PHPDoc blocks for all class properties in search class

### Changed

- Improved code documentation for all method parameters
- Enhanced error handling in database operations

## [0.0.16] - 2025-02-01

### Added

- Added proper documentation to WP_Loupe_Search class
- Added missing PHPDoc blocks for class properties

### Fixed

- Fixed PHPCS warnings related to comment formatting
- Fixed inline documentation for better code readability

## [0.0.15] - 2025-01-31

### Added

- Added pagination support for search results
- Added total found posts and max pages calculation
- Added proper handling of posts per page setting

### Changed

- Improved search query interception logic
- Enhanced performance for large result sets

## [0.0.14] - 2025-01-30

### Fixed

- Fixed problem with reindexing all posts and pages from the admin interface

## [0.0.13] - 2025-01-29

### Changed

- Improved search results handling for custom post types
- Enhanced post object creation with proper post type support

## [0.0.12] - 2025-01-28

### Added

- Added comprehensive documentation to all classes and methods
- Added proper DocBlocks following WordPress coding standards

### Changed

- Improved code documentation across all files
- Updated version number in package.json and plugin file

## [0.0.11] - 2025-01-28

### Changed

- Added trait for sharing Loupe instance creation between classes
- Updated field names to match WordPress post field names (title -> post_title, etc)
- Fixed search results handling and post object creation

## [0.0.10] - 2025-01-22

### Changed

- Reduced search attributes to only retrieve 'id', 'post_title', and 'date' for better performance
- Removed 'post_content' from sortable attributes for better performance
- Removed highlighting feature for better performance
- Fixed typo in search query variable (removed extra $ from $$query)

### Fixed

- Code style improvements for better maintainability

[1.2.4]: https://github.com/soderlind/loupe-search/releases/tag/1.2.4
[1.2.3]: https://github.com/soderlind/loupe-search/releases/tag/1.2.3
[1.2.2]: https://github.com/soderlind/loupe-search/releases/tag/1.2.2
[1.2.1]: https://github.com/soderlind/loupe-search/releases/tag/1.2.1
[1.2.0]: https://github.com/soderlind/loupe-search/releases/tag/1.2.0
[1.1.1]: https://github.com/soderlind/loupe-search/releases/tag/1.1.1
[1.1.0]: https://github.com/soderlind/loupe-search/releases/tag/1.1.0
[1.0.0]: https://github.com/soderlind/loupe-search/releases/tag/1.0.0
[0.8.5]: https://github.com/soderlind/wp-loupe/releases/tag/0.8.5
[0.8.4]: https://github.com/soderlind/wp-loupe/releases/tag/0.8.4
[0.8.3]: https://github.com/soderlind/wp-loupe/releases/tag/0.8.3
[0.8.2]: https://github.com/soderlind/wp-loupe/releases/tag/0.8.2
[0.8.1]: https://github.com/soderlind/wp-loupe/releases/tag/0.8.1
[0.8.0]: https://github.com/soderlind/wp-loupe/releases/tag/0.8.0
[0.7.0]: https://github.com/soderlind/wp-loupe/releases/tag/0.7.0
[0.6.0]: https://github.com/soderlind/wp-loupe/releases/tag/0.6.0
[0.5.7]: https://github.com/soderlind/wp-loupe/releases/tag/0.5.7
[0.5.6]: https://github.com/soderlind/wp-loupe/releases/tag/0.5.6
[0.5.5]: https://github.com/soderlind/wp-loupe/releases/tag/0.5.5
[0.5.4]: https://github.com/soderlind/wp-loupe/releases/tag/0.5.4
[0.5.3]: https://github.com/soderlind/wp-loupe/releases/tag/0.5.3
[0.5.2]: https://github.com/soderlind/wp-loupe/releases/tag/0.5.2
[0.5.1]: https://github.com/soderlind/wp-loupe/releases/tag/0.5.1
[0.5.0]: https://github.com/soderlind/wp-loupe/releases/tag/0.5.0
[0.4.3]: https://github.com/soderlind/wp-loupe/releases/tag/0.4.3
[0.4.2]: https://github.com/soderlind/wp-loupe/releases/tag/0.4.2
[0.4.1]: https://github.com/soderlind/wp-loupe/releases/tag/0.4.1
[0.4.0]: https://github.com/soderlind/wp-loupe/releases/tag/0.4.0
[0.3.2]: https://github.com/soderlind/wp-loupe/releases/tag/0.3.2
[0.3.1]: https://github.com/soderlind/wp-loupe/releases/tag/0.3.1
[0.3.0]: https://github.com/soderlind/wp-loupe/releases/tag/0.3.0
[0.2.3]: https://github.com/soderlind/wp-loupe/releases/tag/0.2.3
[0.2.2]: https://github.com/soderlind/wp-loupe/releases/tag/0.2.2
[0.2.1]: https://github.com/soderlind/wp-loupe/releases/tag/0.2.1
[0.2.0]: https://github.com/soderlind/wp-loupe/releases/tag/0.2.0
[0.1.7]: https://github.com/soderlind/wp-loupe/releases/tag/0.1.7
[0.1.6]: https://github.com/soderlind/wp-loupe/releases/tag/0.1.6
[0.1.5]: https://github.com/soderlind/wp-loupe/releases/tag/0.1.5
[0.1.4]: https://github.com/soderlind/wp-loupe/releases/tag/0.1.4
[0.1.3]: https://github.com/soderlind/wp-loupe/releases/tag/0.1.3
[0.1.2]: https://github.com/soderlind/wp-loupe/releases/tag/0.1.2
[0.1.1]: https://github.com/soderlind/wp-loupe/releases/tag/0.1.1
[0.1.0]: https://github.com/soderlind/wp-loupe/releases/tag/0.1.0
[0.0.31]: https://github.com/soderlind/wp-loupe/releases/tag/0.0.31
[0.0.30]: https://github.com/soderlind/wp-loupe/releases/tag/0.0.30
[0.0.20]: https://github.com/soderlind/wp-loupe/releases/tag/0.0.20
[0.0.19]: https://github.com/soderlind/wp-loupe/releases/tag/0.0.19
[0.0.18]: https://github.com/soderlind/wp-loupe/releases/tag/0.0.18
[0.0.17]: https://github.com/soderlind/wp-loupe/releases/tag/0.0.17
[0.0.16]: https://github.com/soderlind/wp-loupe/releases/tag/0.0.16
[0.0.15]: https://github.com/soderlind/wp-loupe/releases/tag/0.0.15
[0.0.14]: https://github.com/soderlind/wp-loupe/releases/tag/0.0.14
[0.0.13]: https://github.com/soderlind/wp-loupe/releases/tag/0.0.13
[0.0.12]: https://github.com/soderlind/wp-loupe/releases/tag/0.0.12
[0.0.11]: https://github.com/soderlind/wp-loupe/releases/tag/0.0.11
[0.0.10]: https://github.com/soderlind/wp-loupe/releases/tag/0.0.10