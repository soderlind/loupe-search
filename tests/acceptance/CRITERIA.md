# Loupe Search acceptance criteria

These criteria are the contract for the Playwright suite in this folder. They cover Loupe Search with every add-on active: Admin Search, Search Block, Semantic Search, Multilingual, Cross-site Search and the Add-ons manager. Each test title starts with its criterion ID.

Run the suite with `npm run test:acceptance`.

## Environment

- **Site:** the Local multisite at `http://plugins.local` (WordPress 7.2). No `webServer` is used; the site must already be running in Local.
- **Hub** (`/loupe-acc/`): Polylang (English as default, Norsk bokmål), Loupe Search, Search Block, Admin Search, Multilingual, and Semantic Search (with the AI plugin). Semantic hybrid search is off so that result counts are deterministic.
- **Remote** (`/loupe-acc-2/`): Loupe Search, plus one post titled "Quillbrook Remote".
- **Cross-site Search** is network-activated only for the run, in allowlist mode with sites = [hub, remote]. Teardown purges this run's documents from the shared combined index and restores the original activation state and settings.
- **Fixtures** on the hub all use the keyword `quillbrook`:
  - 12 published English posts. 11 are by `per`; "Quillbrook Author Note" is by the Author.
  - 2 published Norwegian posts.
  - 1 private post by `per`: "Quillbrook Private Ledger".
  - Every post has a numeric `acc_score` meta value.
  - "Ashgrove Score" is the post AC-12 corrupts. Its text does not contain the keyword.
- **Indexed fields:** posts and pages. Title has weight 2 and is sortable; content and excerpt are indexed; `acc_score` is filterable and sortable on posts.
- **Search insights** is enabled on the hub.
- **Seeding:** `helpers/seed-hub.php` is idempotent. The subsites are kept between runs.
- **Actors:**
  - **Admin:** the super admin `per`, logged in with Local's one-click login.
  - **Author:** `accauthor` (role Author). Its random password is kept in the gitignored `.auth/` folder.
  - **Visitor:** a browser that is not logged in, with a desktop Chrome user agent.
- **Policy:** one worker and no retries. A failure caused by an app bug stays red and is reported. The suite never patches the app.

## Loupe Search: front end

| ID | Actor | Given | When | Then |
| --- | --- | --- | --- | --- |
| AC-01 | Visitor | The fixtures are indexed | They open `/?s=quillbrook` and then go to the next page | Page 1 shows 10 English results and page 2 shows 2. Norwegian and private posts never appear. |
| AC-02 | Visitor | Same | They search for the typo `quilbrook` | The English fixtures are still found. |
| AC-03 | Visitor | Same | They search for a word that is in no post | The theme's no-results text is shown. |

## Loupe Search: REST API

| ID | Actor | Given | When | Then |
| --- | --- | --- | --- | --- |
| AC-04 | Visitor | Same | `GET /wp-json/loupe-search/v1/search?q=quillbrook` | 200, and all 12 English titles are in the hits. Without `lang`, every language partition is searched. |
| AC-05 | Visitor | — | `GET` without `q`, `GET` with `q=` and `POST {"q":""}` | Each returns 400 (`docs/search-api.md`: "`q` missing or empty"). |
| AC-06 | Visitor | — | `GET /index-status` and `POST /reindex-batch` | 401 or 403. |

## Loupe Search: admin

| ID | Actor | Given | When | Then |
| --- | --- | --- | --- | --- |
| AC-07 | Admin | — | They open Settings → Loupe Search | The tabs start Dashboard, Fields, Search Behavior, Search insights. If an Add-ons tab is present, it is last. |
| AC-08 | Admin | Posts and pages are indexed | They untick Pages on the Fields tab, save and reload | Pages stays unticked. The test restores Pages and reindexes it afterwards. |
| AC-09 | Admin | — | They click "Reindex now" on the Dashboard tab | "Reindex completed successfully!" is shown, and search still returns the 12 English posts. |
| AC-10 | Admin (CLI) | — | `wp loupe-search reindex` runs, then a post is created with WP-CLI | The command exits 0. Without a manual reindex, `/?s=<word from the new post>` finds the post. |
| AC-11 | Visitor, Admin | Insights is enabled | A visitor searches a unique word, and the admin searches another | The insights report lists the visitor's word with at least 1 search. The admin's word is not listed. |
| AC-12 | Admin | `acc_score` was indexed as a number | The post's `acc_score` becomes a list, and the post is saved through the REST API | The save returns 200, and `/?s=quillbrook` still returns the 12 English posts. |

## Admin Search

| ID | Actor | Given | When | Then |
| --- | --- | --- | --- | --- |
| AC-20 | Admin | — | They open the admin-bar "Loupe Search" modal and search for `quillbrook` | 15 matches are found, and the private post is among them. |
| AC-21 | Author, Admin | — | Each searches Posts for `quillbrook` | The Author does not see the admin's private post, but does see their own post. The admin sees the private post. |
| AC-22 | Admin | — | They filter Posts to Published and search `quillbrook` | The private post is hidden, and published posts are listed. |
| AC-23 | Admin | — | They search Posts for a word that is in no post | "No posts found." |

## Cross-site Search

| ID | Actor | Given | When | Then |
| --- | --- | --- | --- | --- |
| AC-30 | Visitor | Both sites are indexed into the combined index | `GET` the hub's `/wp-json/loupe-cross-site/v1/search?q=quillbrook` | 200, with hits from both sites, including "Quillbrook Remote". |
| AC-31 | Visitor | A hub page contains the cross-site search block | They type `quillbrook` and press Enter | Results from both sites are shown, including "Quillbrook Remote". |

## Multilingual

| ID | Actor | Given | When | Then |
| --- | --- | --- | --- | --- |
| AC-32 | Visitor | — | They open `/nb/?s=quillbrook` | Only the 2 Norwegian posts are shown. |
| AC-33 | Visitor | — | REST search with `lang=nb`, then with `lang=xx` | `nb` returns only the 2 Norwegian posts. `xx` returns 200. |

## Add-ons manager

| ID | Actor | Given | When | Then |
| --- | --- | --- | --- | --- |
| AC-34 | Admin | — | They open Network Admin → Plugins → Loupe Search Add-ons | The 3 catalogued add-ons are listed with their installed versions: Loupe Search Block, Loupe Semantic Search and Loupe Search Multilingual. |

## Regression

| ID | Actor | Given | When | Then |
| --- | --- | --- | --- | --- |
| AC-40 | — | Admin Search is temporarily active on `/loupe/`, and Cross-site Search is network-active | The Search Block's own acceptance suite runs | It passes. Afterwards, Admin Search's activation on `/loupe/` is restored. |

## Changes after approval

- AC-02 originally used `quilbrok`. That word is two edits from the keyword, and Loupe allows one typo in an 8-letter word, so it now uses `quilbrook`.
- AC-04 originally asked for "English hits". The REST route searches every language partition when no `lang` is given, so the test checks that the English posts are present.
- AC-34 originally said "all 6 add-ons". The manager catalogs 3 add-ons (`loupe-search-addons/includes/Catalog.php`).

## Known app bugs

These stay red until the app is fixed. The tests are not weakened.

- **AC-05:** `GET /wp-json/loupe-search/v1/search?q=` returns 200 and lists all posts. `docs/search-api.md` documents a 400 `wp_loupe_missing_query`. A missing `q` and POST `{"q":""}` return 400 as documented. Fixed in #104; AC-05 passes once that is merged.
