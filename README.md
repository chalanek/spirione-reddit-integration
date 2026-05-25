# SpiriONE — Reddit Data API integration

Read-only Reddit Data API integration extracted from the
[SpiriONE](https://spirione.net) emotion-sentiment dashboard
for the purpose of Reddit API access review.

This repository contains the **complete, unmodified source code**
of the Reddit integration that runs in production at
[spirione.net](https://spirione.net). Nothing has been edited or
rewritten for this review.

## What is SpiriONE

SpiriONE is a free, non-commercial, publicly accessible
emotion-sentiment dashboard that aggregates how collective mood
around current events shifts over time. It combines three signal
sources:

- **Reddit** — public search results, phrase-occurrence counts only
- **GDELT** — US State Department Global Knowledge Graph news API
- **RSS** — curated public news outlet feeds

The aggregated emotion index is displayed on a public, ad-free
dashboard at https://spirione.net.

## What this integration does

The Reddit integration is strictly **read-only** and uses only one
data endpoint: `GET /search`. It does not submit, comment, vote,
message, follow, subscribe, modify user state, or read any
non-public content.

For each tracked phrase, the integration:

1. Authenticates as an app via OAuth2 `client_credentials` against
   `https://www.reddit.com/api/v1/access_token` — see
   [`reddit/client.php`](reddit/client.php) lines 42–108.
2. Queries `https://oauth.reddit.com/search` for that phrase and
   reads only the integer length of `data.children` (i.e. the
   number of matched listings) — see
   [`reddit/client.php`](reddit/client.php) lines 209–235 and
   [`reddit/batch.php`](reddit/batch.php) lines 103–230.
3. Stores **only** that integer count in a local MySQL cache with
   a 30-minute TTL — see [`reddit/cache.php`](reddit/cache.php)
   lines 73–95 and the schema in
   [`setup/create_reddit_table.php`](setup/create_reddit_table.php).

The cache table schema persists exactly four columns of Reddit-
derived data:

- `phrase_hash` — SHA-256 of the phrase (for index lookup)
- `phrase_text` — the phrase itself (e.g. `"inflation"`)
- `count_value` — integer
- `cached_at`, `expires_at` — timestamps

**Nothing** identifying any Reddit user, post, comment, or
subreddit is ever persisted.

## Responsible Builder Policy compliance

| Policy clause | Where it is honored in the code |
|---|---|
| No commercial use, no resale | No monetization in SpiriONE; this code stores integers only |
| No mining/scraping of content | Only `count()` of search children is read; response body is discarded — see `reddit/client.php:230–234`, `reddit/batch.php:191–196` |
| No AI/ML training on Reddit data | Stored data is integer counts only; no text content exists in storage |
| No re-identification of users | No `author`, `username`, `id`, or `permalink` is ever read or stored |
| Rate-limit respect | Cache TTL 1800s, sample cap of 25 phrases/run, concurrency clamped to `max(1, min(20, $configured))` — see `reddit/bootstrap.php:74–78` |
| Graceful 403/429 handling | Run is aborted on probe block — see `reddit/client.php:243–259`, `reddit/batch.php:59–70` |
| Single OAuth client | Token is cached in-process; refreshed only near expiry — see `reddit/client.php:42–108` |

## File overview

| File | Purpose |
|---|---|
| `reddit.php` | Entrypoint that loads the five submodule files |
| `reddit/bootstrap.php` | Constants, progress reporting helpers, concurrency clamping |
| `reddit/client.php` | OAuth token acquisition, single HTTP GET, accessibility probe |
| `reddit/batch.php` | Cache-first batch orchestration with parallel curl_multi fetches |
| `reddit/cache.php` | MySQL cache CRUD + cleanup |
| `reddit/phrase.php` | Single-phrase fetch helper with cache-first behavior |
| `setup/create_reddit_table.php` | Creates the `reddit_phrase_cache` MySQL table |
| `setup/add_reddit_runtime_config.php` | Seeds runtime config keys (cache TTL, sample size, concurrency, timeouts, user agent, OAuth keys) |

## Volume

In normal operation:

- Run frequency: every 30 minutes (matches cache TTL)
- Typical run: ≤ 25 search requests + 1 OAuth token refresh
- Steady-state ceiling: ~50 search requests / hour (~0.7 req/min)
- Hard concurrency cap: 20 parallel HTTP requests
- 403/429 response aborts the run for that cycle

Well below the 100 QPM OAuth rate limit.

## Dependencies not included in this repository

The integration's `require_once` statements reference shared
infrastructure that lives in the main (private) SpiriONE
codebase:

- `src/functions/http_helpers.php` — wrapper around `curl_init`
- `src/functions/security.php` — input validation helpers
- `src/core/config_manager.php` — runtime config reader
  (`config_get`) backed by a MySQL `spirione_config` table
- `src/core/database.php` — `db_connect()` PDO helper
- `src/functions/emo_logger.php` — application logger
- `certs/cacert.pem` — TLS CA bundle

These are intentionally **not** included in this repository
because:

1. They are shared by all SpiriONE modules (donation, RSS,
   GDELT, emotion model, admin UI) and are not Reddit-specific.
2. The main SpiriONE codebase is private and contains
   modules unrelated to this Reddit access request.

The Reddit integration code in this repository is a faithful
1:1 copy of the production code and accurately represents
what would be running against Reddit's API.

## License

The code in this repository is published solely for the purpose
of Reddit Data API access review. All rights reserved by the
SpiriONE project; please do not redistribute.

## Contact

- Project website: https://spirione.net
- Reddit account: `u/Helpful_Hand3720`
