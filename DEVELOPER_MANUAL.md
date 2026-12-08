# PankhCMS Developer Manual

## 1. Introduction

PankhCMS is a modular, PHP-based content management system designed for flexibility, speed, and extensibility. It uses FlightPHP for routing, Eloquent ORM for database operations, and Jenssegers Blade for templating.

This manual serves as the primary resource for backend developers, core maintainers, and plugin authors.

---

## 2. Architecture & Structure

PankhCMS is structured to keep the core small while allowing robust extensions via plugins and themes.

### Project Layout

- `app/` — Controllers, models, core classes, and helpers.
  - `app/Core/Bootstrap.php` — Bootstraps environment, database, Blade, and plugins.
  - `app/Core/PluginManager.php` — Discovers and boots active plugins, managing their lifecycle (`activate`, `deactivate`, `uninstall`).
  - `app/Core/BasePlugin.php` — Base class plugins should extend.
  - `app/Core/Hooks.php` & `app/Core/Event.php` — Extension points and event dispatcher.
  - `app/Helpers/functions.php` — Loader for the global helper functions (composer `files` autoload). The helpers live in topic files beside it: `core.php` (env, paths, translation), `content.php` (slugs, sanitizing, menu trees), `security.php` (client IP, password policy, sessions, CSRF), `login_throttle.php`, `settings.php`, `theme.php` (assets, views, block rendering) and `seo.php`. Add a new helper to the matching topic file inside an `if (!function_exists('name'))` guard naming that same function; `HelperFilesTest` enforces this.
- `views/` — Global Blade templates and admin interface views.
- `public/` — Web server entry point (`index.php`) and published assets.
- `database/` — Migration and seed scripts.
- `storage/` — Cache, logs, uploads.
- `config/` — Application and database configuration.
- `plugins/` — Discoverable plugin packages.
- `themes/` — Front-end themes and view overrides.
- `vendor/` — Composer dependencies.

---

## 3. Plugin System — Developer Guide

PankhCMS features a powerful plugin architecture that enables independently packaged features.

### Creating a Plugin

Plugins reside in the `plugins/` directory. A standard plugin contains:

- `plugin.json` — Metadata (slug, name, version, main file path, description)
- `Plugin.php` — The main plugin class (must extend `BasePlugin`)
- `routes.php` / `admin.php` — (Optional) Route registration for frontend and admin pages
- `views/` — (Optional) Plugin-specific Blade views
- `assets/` — (Optional) JS/CSS to be served
- `migrations/` or `migrations/install.sql` — DB schema for plugin activation

#### Example `plugin.json`

```json
{
  "slug": "contact-form",
  "name": "Contact Form",
  "version": "1.0.0",
  "main": "Plugin.php",
  "description": "A simple contact form plugin."
}
```

### Plugin Lifecycle & Class

Your main plugin file (e.g., `Plugin.php`) should extend `app\Core\BasePlugin`. 

- **`register()`**: Use this to register hooks, events, and admin menus.
- **`boot()`**: Use this to attach runtime behavior, such as including route files.
- **`activate()`**: Called when the plugin is activated via the admin panel. Use it to run migrations or seed data.
- **`deactivate()`**: Called when deactivated. 
- **`uninstall()`**: Called when uninstalled. Clean up your tables and files here.

### Integration Points

#### Hooks and Events

PankhCMS uses a hook system for loose coupling between plugins and the core.

- Register a hook: `Hooks::add('hook.name', $callable)`
- Trigger a hook: `Hooks::run('hook.name', $args)`

#### Admin Menus

To add your plugin to the admin sidebar under "Extensions", call the `AdminMenu::add` method in your plugin's `register()` method:

```php
AdminMenu::add([
    'href' => '/admin/your-plugin', 
    'icon' => 'plug', 
    'label' => 'Your Plugin'
]);
```

#### Manifest Requirements

`plugin.json` must be valid JSON containing at least non-empty string
`slug` and `name` values. `PluginManager::discoverAll()` skips (and
logs) any plugin directory whose manifest is invalid or incomplete —
such plugins never boot and never appear in the admin list.

Only plugins marked active in the `plugins` table boot. If that table
is missing or cannot be read, `PluginManager::getActivePlugins()`
returns an empty list (and logs why) — plugin loading fails closed,
so a deactivated plugin on disk never runs because of a database
problem.

#### Shipped Plugins

- **Search** (`plugins/Search`) — provides `GET /search`. Results are
  restricted to publicly visible pages (`Page::visible()` semantics),
  matched by title, slug, legacy `content` and `content_json` block
  text via an escaped, parameterized LIKE query (portable across
  SQLite and MySQL), capped at 100 query characters and 50 results,
  rendered through the theme's `site.search` view. FTS5 was dropped:
  the old `pages_fts` table was never populated and does not exist on
  MySQL.
- The former **Sitemap** and **ContactForm** plugins were removed: the
  core `GET /sitemap.xml` route (visible-pages only) and the core
  `GET|POST /contact` controller own those features. Existing
  installs with stale `plugins` table rows are unaffected —
  `PluginManager::boot()` skips slugs whose files no longer exist.

#### Plugin Migrations

If your plugin requires database tables, provide SQL in the `migrations/` folder (e.g., `install.sql`). The `PluginManager` can execute packaged SQL files upon activation. Alternatively, you can run DB setup manually inside the `activate()` method.

---

### Transactional Mail (App\Core\Mailer)

All outgoing application mail (password resets, contact notifications)
goes through `App\Core\Mailer::send($to, $subject, $body, $options)`:

- `MAIL_HOST` set → SMTP via PHPMailer (`MAIL_PORT`, `MAIL_USERNAME`,
  `MAIL_PASSWORD`, `MAIL_ENCRYPTION` = `tls` (default) / `ssl` /
  `none`).
- `MAIL_HOST` empty → PHP's `mail()` built-in (local delivery only).
- Sender identity comes from `MAIL_FROM_ADDRESS` / `MAIL_FROM_NAME`.
- Every header-bound value is CR/LF-stripped against injection;
  failures are logged to `storage/logs/mailer.log` and reported by the
  boolean return value — sending must never take a page down.

Callers pass user addresses via `$options['reply_to']` rather than
forging them into From.

### Timezone Handling

The admin `timezone` setting is applied with
`Bootstrap::applyTimezone()` early in `Bootstrap::init()` (and
explicitly in `scripts/prune-page-views.php`), falling back to UTC on
invalid values. All `Carbon::now()` / `strtotime()` / `date()` calls
therefore share one timezone. Admin-submitted `published_at` values
are strictly parsed (`PageController::parsePublishedAt()`) in that
timezone — invalid dates are validation errors, never silent 1970.

## 4. Coding Standards

When contributing to core or building plugins, adhere to these standards:

- **PSR-4 Autoloading:** Ensure new classes follow PSR-4 naming and directory conventions.
- **ORM:** Use Eloquent ORM for database access instead of raw queries whenever possible.
- **Templating:** Use Blade for all view rendering. Keep PHP logic out of templates.
- **Controllers:** Keep controllers thin. Push heavy business logic into models or specialized helper classes.

---

## 5. Security Practices

PankhCMS is heavily focused on security. Any code you write (core or plugin) must comply with these rules:

- **Password Storage:** Always use `password_hash()` for storing passwords. The system relies on strong hashing (BCrypt/Argon2).
- **File Uploads:** Never trust user uploads. Store every upload through `App\Core\Uploads::store($_FILES['field'], '<profile>')` — never call `move_uploaded_file()` or sniff types yourself (a test fails if any other file under `app/` does). The service sniffs the type from the file contents, enforces the profile's allowlist and size cap, requires images to decode, and writes a random filename under `public/uploads/<dir>/`. Profiles (`editor`, `media`, `slider`, `logo`, `favicon`) live in `Uploads::PROFILES`; add one there for a new upload location. On failure the result carries a machine-readable `code` (`Uploads::ERR_*`), an HTTP `status` and a short `error` message. Ensure uploaded files are not executable by the web server.
- **CSRF Protection:** Use CSRF tokens in all forms and AJAX requests. The core admin panel handles this automatically for standard routes.
- **Session Hardening:** Rely on the core `session_init()` helper to enforce secure session settings (e.g., `SameSite=Lax`, strict mode).
- **Rate Limiting:** Protect sensitive endpoints (like login forms) with rate limiting and exponential backoff mechanisms.
- **Input/Output:** Validate all incoming input. Escape output in Blade templates using `{{ $var }}` (which runs `htmlspecialchars`). Use `{!! $var !!}` ONLY when you are absolutely certain the HTML is safe and sanitized.
- **HTML Sanitization:** All untrusted rich-text HTML (page blocks, global blocks, contact fields that render as HTML) must pass through `sanitize_html()` / `App\Core\HtmlSanitizer` — an allowlist sanitizer that strips scripts, event handlers, and unsafe URL schemes (only `http`, `https`, `mailto`, `tel` and relative URLs survive). It runs automatically when page and global-block content is saved in the admin.
- **No eval():** Global blocks are NOT compiled as Blade. Block content stored as a string is rendered through `render_string_block()`, which supports a small placeholder whitelist — `{{ setting('key') }}` — and sanitizes the result. Raw PHP, `@php` blocks, `@include` and other Blade directives in block content are never executed.
- **Iframe embeds:** The sanitizer allows `<iframe>` only for narrowly scoped embed providers — YouTube, Vimeo and Google Maps. Everything else about an iframe (any other host, non-https scheme, wrong path, user info, non-default ports, `srcdoc`, extra attributes, child nodes) is removed. Allowed embeds keep only `src`, `title`, `width`, `height` and `allowfullscreen`; `loading="lazy"`, `referrerpolicy="strict-origin-when-cross-origin"` and a fixed `sandbox` attribute are always forced.

  The allowlist lives in `App\Core\HtmlSanitizer::EMBED_HOSTS` — a map of exact lowercased host to required path prefix:

  ```php
  private const EMBED_HOSTS = [
      'www.youtube.com' => '/embed/',
      'youtube.com' => '/embed/',
      'www.youtube-nocookie.com' => '/embed/',
      'player.vimeo.com' => '/video/',
      'www.google.com' => '/maps/embed',
  ];
  ```

  To add a provider, add an entry here **and** mirror the host in `SecurityHeaders::adminContentSecurityPolicy()`'s `frame-src` so admin previews keep rendering. Reuse `HtmlSanitizer::isAllowedEmbedUrl(string $url): bool` wherever a URL is about to be rendered into an iframe (the `contact_map_embed_url` setting validates against it on save and again when shared to views). The admin CSP's `frame-src` must stay in sync or embed previews break in the editor.
- **No forms in blocks:** `<form>` is always stripped from block content — a live form inside an arbitrary block would force sessions on anonymous page views and defeat the full-page cache (the cache skips pages containing CSRF or captcha fields). Contact functionality belongs on the dedicated `/contact` page; blocks that should lead there can link to `/contact` instead.

---

## 6. Testing & Troubleshooting

- **Linting:** Always lint your PHP files before committing:
  ```bash
  php -l path/to/file.php
  ```
- **Tests:** Add PHPUnit tests in `tests/` for core changes. Run them via `composer test`.
- **Cache Clearing:** Blade views are compiled and cached in `storage/cache/`. If changes aren't appearing, clear the cache:
  ```bash
  find storage/cache -type f -name '*.php' -delete
  ```
- **Permissions:** If you encounter errors relating to uploads, themes, or plugin removal, verify that your web user owns `storage/`, `public/uploads/`, and `themes/`.

---

## 7. Contributing

1. Fork the repository and create a feature branch.
2. Make your changes in a small, focused manner.
3. If adding a feature that modifies core schemas, add the necessary install SQL to `database/migrations`.
4. Run `php -l` and existing tests before submitting.
5. Submit a Pull Request with a clear description of the problem solved or feature added.

---

## 8. License

PankhCMS is released under the MIT License.
