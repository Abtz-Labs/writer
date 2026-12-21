# Architecture

## Request Flow

`index.php` runs top to bottom:

1. **CLI-server guard** — when served by `php -S`, real files pass through and sensitive
   ones (databases and sidecars, dumps/backups/archives, dotfiles, `tests.php`,
   `import.php`, `setup-token.txt`, `storage/`, docs/data files, `*.config.json`) return
   `404`. Matching uses the decoded path; mirrors `.htaccess`.
   `display_errors` is off outside test/CLI mode and uncaught throwables return a generic 500.
2. **Configuration** — `define()` constants, `WRITER_DB_PATH`, section banners.
3. **Bootstrap** — `bootSession()`, `initDatabase()`, security headers, `dispatch()`.
   Under `WRITER_TESTING`, bootstrap returns early and the file acts as a library.

`dispatch()` is a flat route table: `route($method, $pattern, $handler)` matches an
anchored PCRE against `requestPath()` and calls the handler. API handlers return JSON;
page handlers call `renderPage()`.

## Authentication

- **First-time setup** — `POST /api/onboarding` (or the `/onboarding` form) requires the
  setup token (`WRITER_SETUP_TOKEN` or generated `setup-token.txt`, deleted after setup),
  validates username/password, and atomically inserts the settings row with a random
  `auth_token`, a hashed password, and a hashed recovery key. `custom_scripts` is ignored
  during onboarding.
- **API auth** — protected endpoints require the `X-Auth-Token` header. Only
  `sha256:<hex>` of the token is stored; `verifyAuthToken()` checks it and upgrades legacy
  plaintext rows on successful use. `requireAuthRow($token)` is the single header check;
  API route wrappers call `requireAuth()`, which also accepts a web session (+ CSRF on
  mutations) for the panel/settings.
- **Web auth** — the session stores only the token hash version in
  `$_SESSION['authTokenHash']`; rotating the token invalidates other sessions. Login
  accepts username/password, the auth token, or the recovery key. The raw token is never
  embedded in admin HTML; admin JS sends the session cookie plus `X-CSRF-Token`.
- **Before setup** — while `onboarding_complete` is false, `dispatch()` redirects every
  human-facing GET to `/onboarding`; API, feed and OG routes are exempt.
- **Rate limiting** — a sliding-window limiter keyed by bucket + IP (`login` 5/15min,
  `onboarding` 5/hour), keyed on `REMOTE_ADDR` unless `WRITER_TRUST_PROXY` is configured.
  CSRF is checked before the limiter; successful logins are never counted.

## Security Model

| Concern             | Implementation                                                                                  |
| ------------------- | ----------------------------------------------------------------------------------------------- |
| Password hashing    | bcrypt (`password_hash`). Legacy sha256 and `$scrypt$` (sodium) hashes verify and rehash on login. |
| Password comparison | `password_verify`; the auth token and recovery key use `hash_equals`.                             |
| Auth tokens         | `bin2hex(random_bytes(32))`; stored only as `sha256:<hex>`; legacy plaintext rows upgrade on use. |
| CSRF                | Per-session token in every web form's `_csrf` field, checked by `verifyCsrf()` on web POSTs; rotates on login; empty tokens never match. |
| Sessions            | `HttpOnly`, `SameSite=Strict`, `Secure` when HTTPS, 24h lifetime, strict mode, cookies only, regenerated on login; auth pages send `no-store`. |
| CSP                 | Built from defaults plus validated https `csp_script_domains`; `object-src 'none'`, `base-uri 'self'`, `form-action 'self'`, `frame-ancestors 'none'`. |
| Draft exposure      | Public API and pages only return published posts; drafts 404 unless authenticated (preview).      |
| Token leak          | `GET /api/settings` returns only public fields unauthenticated; full settings require `X-Auth-Token`; `auth_token` is never returned. |
| Recovery key        | sha256-hashed at rest, rotates on use.                                                            |

## Post Creation Pipeline

On create/update (`inferMetadata()`):

- **slug** — lowercase, alphanumerics + hyphens; collisions get `-1`, `-2` suffixes.
- **keywords** — top 10 words (3+ chars, stop words removed) by frequency.
- **meta_description** — first 160 chars of plain text.
- **reading_time** — `ceil(wordCount / 200)`, minimum 1.
- **excerpt** — first 200 chars of plain text (Markdown stripped).

## Post Timestamps

- **created_at** — set on creation; never modified.
- **updated_at** — set on create and update.
- **published_at** — defaults to `created_at`; settable for scheduled dates. All ordering
  uses `published_at` descending.

## Destructive Action Confirmation

`DELETE /api/posts/:slug` and `POST /api/settings/rotate-token` return `202` with a
`confirmation_url`. An authenticated `POST` to that URL executes the action. Tokens live
in the `confirmations` table with a 5-minute TTL and lazy cleanup; expired/invalid tokens
return `410`.

## Data Layer

SQLite via PDO, in `getDb()` (WAL, `busy_timeout`, `foreign_keys`). Three tables:

- **posts** — the blog posts.
- **settings** — a single row (`id = 'settings'`).
- **confirmations** — pending destructive actions.
- **posts_fts** — FTS5 virtual table (`tokenize='trigram'`) kept in sync by
  `posts_ai` / `posts_ad` / `posts_au` triggers using the `'delete'` command. The importer
  runs one `'rebuild'` after a bulk load; there is no boot-time rebuild.

Migrations use `PRAGMA user_version` (currently v2).

## Rendering

- Bodies are stored as Markdown; `renderBodyHtml()` = `sanitizeHtml(parseMarkdown($body))`.
- The sanitizer is a faithful tokenizer port of the `xss` package (no `ext-dom`); it keeps
  `<script src>` only for strict `https://gist.github.com/<user>/<hex>.js` embeds, applies
  the URL scheme policy to `href`/`src`/`poster`/`cite`, keeps only the first duplicate
  attribute, and forces `rel="noopener noreferrer"` on `target="_blank"`.
- `cover_image` is scheme-validated on save and render (`safeCoverImageUrl()`).
- `renderPage()` builds the full HTML document: meta, Open Graph tags, inlined CSS, the
  header, the page body, the footer, modals, and the highlight.js boot script.
- Pages are built by `view*()` string builders (`viewIndex`, `viewPost`, `viewPanel`,
  `viewSettings`, …). Output is escaped with `h()`.
- Syntax highlighting is client-side: highlight.js loads from jsdelivr and runs
  `hljs.highlightAll()`.

## Search

`searchPublishedCardPage($q, $limit, $offset)` builds an FTS5 `MATCH` from quoted per-word
terms (terms shorter than 3 chars are dropped, since a trigram index cannot match them)
and orders by `bm25(posts_fts, 10, 6, 8, 7, 4, 1)` over title, slug, tags, keywords,
excerpt and body. Queries under 3 chars fall back to a title `LIKE` with `ESCAPE '\'`.
Public listings filter `status = 'published'` and paginate in SQL; markdown renders only
for the page shown. Public `page` is capped at `MAX_PUBLIC_PAGE` and `q` at
`MAX_SEARCH_QUERY_LENGTH`. The admin panel searches all posts (drafts included) with LIKE
wildcards escaped.

## Responsive Topic List

The topic filter on `/` and `/search` is one shared builder (`viewTopics()`). On mobile the
list is clipped to a single line with a `…` control; tapping expands it and the control
becomes "Show less". From 769px up the list wraps and the control is hidden. The control's
`hidden` attribute is set by an inline script when the list does not overflow.

## OG Images and RSS

- `/og/site.png` and `/og/:slug.png` render 1200×630 PNGs with GD (`generateOGImage()`),
  cached atomically in `og-images/` (gitignored) and served with `Cache-Control:
  max-age=86400`. OG slugs must match `^[a-z0-9-]+$`; `site` is reserved. The published
  check runs before the cache; the cache is cleared on post update/delete/settings.
- `/feed.xml` builds RSS 2.0 by hand from the newest 20 published posts quoted by SQL,
  escapes XML text (no CDATA) and validates the `Host` header or uses `WRITER_BASE_URL`;
  served with `Cache-Control: max-age=3600`.

## Gists

`renderGistsInHtml()` replaces each gist `<script src>` in a rendered body with a styled
embed. Gist JSON is fetched only from `https://api.github.com` (manual redirects, at most
3), size- and count-capped, and cached in `gist_cache` for an hour (`GIST_CACHE_TTL`;
failures negative-cached for 5 minutes). Code is escaped and language/URL fields are
allowlist-validated before rendering.
