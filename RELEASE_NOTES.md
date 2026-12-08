# PankhCMS Release Notes — v1.0.0-rc1 (release candidate)

This is a release candidate. It has not been tagged or published; the
version label is proposed and may change before the actual tag.

## Unreleased

- **Helper functions split by topic.** The 1,000-line `app/Helpers/functions.php` is now a loader that requires `core.php`, `content.php`, `security.php`, `login_throttle.php`, `settings.php`, `theme.php` and `seo.php` from the same directory. Every function moved unchanged (same names, same `function_exists()` guards), and composer's `files` autoload still points at `functions.php`, so no `composer dump-autoload` is needed and nothing calling the helpers changes. One latent bug fixed on the way: `setting_cache_dir()` was guarded by `function_exists('setting')`, so a plugin or environment that pre-defined `setting()` would have silently lost `setting_cache_dir()`. **Deploy the new topic files together with `functions.php`** — the loader fails fast if one is missing.
- **One upload path for every admin upload.** Editor images, the media library, slider images, the site logo and the favicon each had their own validation code, and the rules had drifted: slider images were checked by the *client's file extension only* (no content sniffing), and only editor images had to actually decode. All five now go through `App\Core\Uploads::store()` with a named profile (`Uploads::PROFILES`): the type is sniffed from the file contents, the stored extension comes from the allowlist, the size cap is checked against the file on disk, every image must decode (`getimagesize`), and files are written with random names and 0644 permissions. Behaviour changes: slider uploads are now content-checked (10 MB cap) and report failed saves (`?status=upload-failed`) instead of silently saving a slide without its image; media-library images must now decode; PHP upload errors on logo/favicon/slider (e.g. over `upload_max_filesize`) are reported instead of ignored. Per-profile types and caps are otherwise unchanged (editor 5 MB images; media 20 MB images + PDF; logo 2 MB images; favicon 512 KB PNG/ICO). `MediaController::recordUpload()` now takes the `$_FILES` entry and the `Uploads::store()` result.
- **Plugin loading fails closed.** `PluginManager::getActivePlugins()` used to fall back to *every* plugin directory on disk when the `plugins` table was missing or the query failed, so a database hiccup (or a not-yet-migrated install) booted deactivated plugins too. It now returns no plugins in those cases and logs the error; only rows with `active = 1` ever boot. Installs that have run `php scripts/migrate.php` are unaffected.
- **Subdirectory installs: admin no longer locked out by maintenance mode.** `public/index.php` matched `/admin` and `/install` against the raw request URI, so with `APP_URL=https://host/site` the admin panel at `/site/admin` was treated as a public page and answered with the maintenance 503. Paths are now resolved relative to the `APP_URL` base path (new `app_request_path()` helper, shared with the page cache) and sections match whole segments (`path_in_section()`), so the admin CSP is also no longer sent on public pages such as `/administration`. The page cache's base-path strip is now segment-aware too (`/sitemap` is no longer read as `/site` + `map`).
- **Subdirectory installs: page views are counted again.** The view beacon posted to `/_v` at the domain root, outside a subdirectory install, so no views were recorded. The layouts now post to `@json(app_url_path('/_v'))` (e.g. `/site/_v`), `public/index.php` matches the beacon on the app-relative path, and `VisitTracker::handleBeacon()` strips the base path from the reported `location.pathname` so the slug lookup and stored `path` stay app-relative. **Custom themes** that copied the old snippet should replace `sendBeacon('/_v', …)` with `sendBeacon(@json(app_url_path('/_v')), …)`. Clear `storage/cache/pages/` after updating so cached pages pick up the new snippet.
- **Iframe embeds allowed for YouTube, Vimeo and Google Maps only.** The allowlist sanitizer now keeps `<iframe>` when the `src` is an https URL on an exact allowlisted host with the required path (`/embed/` for YouTube, `/video/` for Vimeo, `/maps/embed` for Google Maps). Allowed embeds keep only `src`/`title`/`width`/`height`/`allowfullscreen`; `loading="lazy"`, `referrerpolicy` and a fixed `sandbox` are always forced; `srcdoc`, `style`, `allow` and event handlers are stripped. Everything else (any other host, http, protocol-relative URLs, user info, non-default ports, wrong paths) is removed entirely, and `<form>`, `<svg>`, `<object>`, `<embed>`, `<style>` remain stripped.
- **Contact map URL validation.** `contact_map_embed_url` is validated against the embed allowlist when saved (rejected with a settings message; the stored value keeps working) and again when shared to views (an unsafe value renders as no map). The built-in default changed from the legacy `maps.google.com/maps?q=...&output=embed` form to `https://www.google.com/maps/embed?pb=...`.
- **Admin CSP frame-src widened for embed previews.** The admin panel's `frame-src` now includes the allowed embed origins so previews render in the editor. Public site headers are unchanged (no CSP on public pages).
- **Bundled editor removed.** The 13 MB third-party editor bundle under
  `public/assets/tinymce/` is gone, replaced by a tiny dependency-free
  editor (`public/assets/admin/mini-editor.js`) with upload, link and
  source-view support. **On existing installs delete `public/assets/tinymce/`**
  after updating. Not carried over: the table button and rich-text
  (HTML) pasting — paste is plain-text only; tables keep rendering but
  can no longer be created in the builder. Embeds are pasted via the
  HTML source view.
- **Contact captcha refresh without reload.** Every submission response
  now carries a fresh math question in its JSON; the form updates the
  question in place after a wrong guess or a successful send, and each
  question can be answered at most once.
- **Editor-upload delete fix.** Deleting an image uploaded through the
  page-builder editor now removes the real file from
  `public/uploads/editor/` (the delete path previously only looked in
  `public/uploads/media/`), with the same "still in use" guard and
  realpath containment.
- **Page-builder escaping fix.** Block HTML and hero titles are escaped
  when interpolated into the builder DOM, so content containing markup
  can no longer break out of its textarea/input during editing.

## Highlights

- **Automatic recovery from failed database restores.** Every restore
  takes a verified recovery backup of the live database first. If the
  restore fails, the database is returned to its pre-restore state
  automatically; if recovery itself fails, maintenance mode is forced on
  and an operator-instructions file is written to `storage/backups/`.
- **Hardened backup/restore pipeline.** Allowlist HTML sanitization for
  all page and block content, safe script-context encoding for block
  JSON in the editor, SQLite snapshots via `VACUUM INTO` with a
  `PRAGMA integrity_check` before any file is replaced, ZIP entry
  validation (traversal, absolute paths, duplicates, size caps), and a
  generic 500 page with details only when `APP_DEBUG=true`.
- **Linux CI.** GitHub Actions workflow (ubuntu-latest, PHP 8.2,
  MariaDB 11.8 service) runs the full suite including the MySQL
  recovery failure-path tests. Verified locally in equivalent Linux
  containers: 96 tests / 368 assertions / 0 skipped.

## Security fixes included

- Plugin uninstall path traversal (slug allowlist + realpath containment).
- `eval()` removed from global block rendering (placeholder whitelist +
  sanitization instead of Blade compilation).
- Missing permission checks: `manage_backups`, `manage_messages`, and
  draft preview (`?preview=1` now requires `manage_pages`).
- Sanitization on save for page and global-block HTML; script-context
  XSS fix in the page editor.
- Plugin ZIP upload validation (kept disabled unless
  `ENABLE_PLUGIN_UPLOADS` is set).
- Installer hardening: admin credentials are never written to `.env`,
  password policy enforced, PHP 8.2 requirement, install lock untracked.
- Trusted-proxy client IP resolution (`TRUSTED_PROXIES`, rightmost
  untrusted address) and per-account login throttling that survives IP
  rotation.
- Security headers (nosniff, SAMEORIGIN, Referrer-Policy, admin CSP,
  HSTS on HTTPS) and centralized error logging to `storage/logs/`.
- Sessions bound to the password hash: password changes and resets
  invalidate other sessions. Deleted-user sessions are rejected.
- Password-reset links use `APP_URL` only; CR/LF stripped from mail
  headers.
- Contact form: working math captcha, honeypot, per-IP rate limiting.
- Canonical role seeding (Administrator/Editor/Author/Viewer) shared by
  installer and migrations; lockout guards for the last admin and the
  last `manage_users` role.
- Unsigned foreign keys in the initial schema (fixes `errno 150` on
  MySQL/MariaDB fresh installs).

## Fixes and improvements

- Contact form actually works (captcha token was never generated).
- `POST /admin/pages/@id/delete` route added; dead category URLs
  removed from the sitemap.
- Full-page cache rewritten for Flight v3 with invalidation hooks on
  content changes; anonymous visitors stay session-less.
- BackupManager rewritten: storage exclusions, `VACUUM INTO` snapshots,
  PDO-based MySQL dumps (no credentials on command lines).
- Vendored TinyMCE updated to 8.9.3 (`license_key: 'gpl'`).
- Theme assets copied into `public/themes` on activation; MIME types by
  extension; the PHP route remains a fallback.
- API: pagination (`per_page` capped at 100), optional token expiry,
  throttled `last_used_at` writes.
- Schema consolidated: `database/migrations` is the single source of
  truth; the installer runs `scripts/migrate.php`.
- Added MIT `LICENSE`, `composer test` script, phpunit pinned to ^11.5
  (PHP 8.2 compatible) with `config.platform.php=8.2.0`.
- Removed committed debris (debug scripts, stray files, hardcoded
  paths) and merged `app/helpers.php` into `app/Helpers/functions.php`.

## Fixes (post-RC1 review batch)

- **Fresh-install schema corrections.** `media` and `block_placements`
  now match the columns the code actually uses (the old definitions
  500'd every media-library and public page render on new installs).
- **Admin views restored.** `.gitignore` directory rules are anchored to
  the repo root (the bare `media/` rule had swallowed the TinyMCE media
  plugin and would have swallowed `views/admin/media/`); the missing
  media index/picker and admin 404/403 views now exist.
- **Security headers on cached pages.** The pre-bootstrap page cache now
  sends the same site-wide security headers as normal responses
  (`App\Core\SecurityHeaders`).
- **Search plugin rebuilt.** Publicly-visible-only results, portable
  escaped LIKE search (FTS dropped — never populated, not on MySQL),
  correct `site.search` view, capped queries, view-only field
  whitelist.
- **Plugin clean-ups.** The Sitemap plugin (shadowed the core
  `visible()`-based route and leaked scheduled pages) and the
  ContactForm plugin (unresolvable view) were removed; core routes own
  both features. Stale plugin-table rows are skipped gracefully.
- **Timezone + publish dates.** The `timezone` setting is applied via
  `Bootstrap::applyTimezone()` before any date use; `published_at` is
  strictly validated (no more silent 1970) and page create/edit forms
  show validation errors at all.
- **Cache freshness.** Rescheduling a page re-arms
  `published_notified_at`; sliders, SEO, taxonomies, content types and
  media deletes now clear the page cache.
- **Cache-hit analytics.** Cached pages count views through a
  lightweight POST /_v beacon (sendBeacon injected by the public
  layouts, handled pre-bootstrap DB-only in VisitTracker::handleBeacon:
  anonymized IP, bot-free, session-less). The early cache path itself
  never touches the database.
- **client_ip hardening.** Exactly one configured forwarding header is
  trusted (`TRUSTED_PROXY_HEADER`: X-Forwarded-For / X-Real-IP /
  CF-Connecting-IP); mixing headers is no longer spoofable.
- **API token hygiene.** Password change/reset (self-service or admin)
  revokes every API token for the account.
- **Theme slug validation.** `^[a-z0-9_-]+$` plus realpath confinement
  under `themes/`; `../app`-style ACTIVE_THEME values are rejected.
- **Page-cache host allowlist.** Cache keys come from
  `ALLOWED_HOSTS`/`APP_URL`; unknown Host headers neither read nor
  write cache files.
- **Block sanitization.** The page-block text partials sanitize their
  HTML like the page templates do.
- **Throttle flood cap.** The login-throttle directory is bounded
  (cap enforced opportunistically and by the daily prune job).
- **Mailer.** Transactional mail (password reset, contact
  notifications) goes through `App\Core\Mailer`: SMTP via PHPMailer
  when `MAIL_HOST` is set, `mail()` fallback otherwise, failures logged
  to `storage/logs/mailer.log`.
- **Admin performance.** Auth user memoization with eager-loaded
  permissions, 50-per-page media lists, one-query plugin admin.
- **Small clean-ups.** Redundant CSRF header expression removed;
  GlobalBlock 404s instead of 500s; reserved top-level slugs rejected;
  contact messages store the anonymized IP by default
  (`CONTACT_STORE_FULL_IP=true` to keep full addresses); invalid plugin
  manifests are skipped with a log line.

## Compatibility

- **PHP 8.2+** (tested up to 8.4). Required extensions: `pdo_sqlite` or
  `pdo_mysql`, `zip`, `fileinfo`, `mbstring`, `dom`, `openssl`.
- Databases: SQLite (file-backed; `:memory:` for tests) and
  MySQL/MariaDB (verified against MariaDB 11.8).
- FlightPHP 3, Eloquent 11, Blade — see `composer.json`.

## Backup & restore behavior

- Backups are ZIP archives in `storage/backups/`; full backups contain
  the database, `public/uploads/` and `themes/`; `storage/backups`,
  `storage/cache` and `storage/logs` are never included.
- Restore is **database-only**, requires the `manage_backups`
  permission, CSRF token, and an explicit confirmation checkbox.
- A recovery backup is taken automatically before every restore; a
  failed restore automatically reverts the database to its pre-restore
  state. Maintenance mode is enabled during the restore and restored to
  its previous state afterwards.
- There are **no default credentials**; the administrator account is
  created during installation.

## Known limitations

- MySQL restore is not atomic: a dump failing mid-import leaves partial
  state until the automatic recovery completes. If recovery also fails,
  follow `storage/backups/RESTORE-FAILED-*.txt`.
- Backup archives are retained until deleted manually — prune them in
  Admin > Backups.
- Restores cover the database only; uploaded files and themes must be
  restored from full backups manually.
- Only restore archives produced by this system; the import executes
  SQL from the archive by design.
- GitHub-hosted CI results pending the first push (workflow committed;
  job verified in local Linux containers).

## Upgrade instructions

See "Upgrading an Existing Installation" in `README.md`. In short:
back up, replace application files (keep `.env`, `storage/`,
`public/uploads/`, `themes/`, `plugins/`), run `php scripts/migrate.php`,
clear `storage/cache` if needed, and verify the site and admin panel.
