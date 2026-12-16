# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

PHP web application that generates PDF and XLSX calendars from ChurchTools event data. Users log in with ChurchTools credentials, select calendars/resources, and export monthly, yearly or custom date range calendars. The UI is German-language only.

**Requirements:** PHP 8.2+, Composer, web server

**Local toolchain:** PHP and Composer are not on `PATH` on this machine. They ship with
Laragon — prepend `C:\laragon\bin\php\php-8.3.<n>-Win32-vs16-x64` and `C:\laragon\bin\composer`
to `$env:Path` before running `php` or `composer`. (The installed PHP build changes over
time — run `ls C:\laragon\bin\php` before assuming a version; 8.3.33 was current on
2026-11-30.)

`composer update` against the `churchtools-api` VCS repository hits GitHub's anonymous
API rate limit ("Could not authenticate against github.com"). Pass the `gh` token for
the one command: `COMPOSER_AUTH="{\"github-oauth\":{\"github.com\":\"$(gh auth token)\"}}"`.

Whether the CLI loads the needed extensions depends on the build: 8.3.30 had a
configured `php.ini`, 8.3.33 ships only `php.ini-development`/`-production`, so
Composer fails with "openssl extension is required". Load them explicitly (on a
configured build this only prints "Module already loaded" warnings):

```bash
P=/c/laragon/bin/php/php-8.3.33-Win32-vs16-x64
"$P/php.exe" -d extension_dir="$P/ext" -d extension=php_openssl.dll -d extension=php_mbstring.dll \
  -d extension=php_zip.dll -d extension=php_curl.dll -d extension=php_gd.dll \
  -d extension=php_fileinfo.dll /c/laragon/bin/composer/composer.phar install
```

`-d` flags do not reach child processes: `composer install` runs
`src/tools/build-fonts.php`, which starts tc-lib-pdf-font's `build_fonts.php`, which
runs a nested `composer install` — that one fails with the openssl error again. Use a
php.ini instead and point `PHPRC` at its directory (in the session scratchpad, not the
repo): `extension_dir="<php>/ext"` plus `extension=openssl`, `mbstring`, `zip`, `curl`,
`gd`, `fileinfo`.

`src/composer.json` pins `config.platform.php` to `8.2.0`, the declared minimum, so a
local PHP 8.3 does not lock packages that need 8.3 (e.g. maennchen/zipstream-php 3.2).
Raise both together when dropping PHP 8.2.

## Build / Install

```bash
cd src
composer install                                  # development
composer install --no-dev --optimize-autoloader    # production
```

There is no test suite, linter, or build step beyond Composer.

**PDF fonts:** pdfcalendarbuilder 2.x uses TCPDF 7, which ships no font files. The
root `composer.json` runs `src/tools/build-fonts.php` as post-install/post-update
script (a dependency's own Composer scripts never run in the root project). It builds
`vendor/tecnickcom/tc-lib-pdf-font/target/fonts/` (~42 MB, needs network, ~15 s) when
`core/helvetica.json` is missing, then deletes the ~117 MB of downloaded sources in
`util/vendor`. The library uses `freesans` (`freefont/`); TCPDF loads `core/` by
default. Without them: `unable to read file: helvetica.json`. `composer run build-fonts`
repeats the step. The script exits with 404 unless run from the CLI (it lies in the
web root).

## Releases

GitHub Actions (`.github/workflows/build-plugin.yml`) triggers on `v*` tags, runs
`composer install --no-dev` in `src/`, zips the project as
`churchtools-pdfcalendar-<tag>.zip` and publishes a GitHub Release with it.

The workflow keeps only the `core` and `freefont` font sets (7.4 MB instead of 42 MB),
asserts that `helvetica.json` and `freesans.json` exist, and removes the font sources
and `tcpdf/scripts` (developer scripts that run shell commands).

Release notes are taken from the matching `CHANGELOG.md` section, so **add the entry
before tagging**. The heading must be `## [<version> <date>]` (older entries without a
date, `## [<version>]`, also match); if no section matches the tag, the workflow falls
back to auto-generated notes.

## Architecture

Three-page stateless web flow — no database, no framework, no MVC. All data comes from the ChurchTools REST API on demand. The password is never stored: after login only the ChurchTools session cookies (`$_SESSION["ctCookies"]`) and the server host are kept.

### Page flow

1. **`src/index.php`** — Login form. Collects ChurchTools server URL (or reads it from `config.php`), email, password. POSTs to step 2.
2. **`src/selectcalendars.php`** — Authenticates via ChurchTools API, fetches available calendars/resources/services/tags, renders selection UI with output options (time period, paper size, orientation, filters, colors). Two submit buttons: PDF or XLSX.
3. **`src/generatecalendar.php`** — Restores the ChurchTools session from the saved cookies, fetches appointments for the selected date range, applies public/private and tag filters, fetches the bookings of the selected resources, generates the chosen output format and streams it as a download.

Per month, appointments and bookings are turned into common rows (`appointmentRows()`,
`bookingRows()`: start/end as local `DateTime`, legend, color, title, remarks, info,
link, address, tags, image), sorted by start and written by one PDF/XLSX loop.
Bookings come from `ResourceBookingsRequest::forResources()` with `status_ids` 1 and 2
(`$bookingStatusIds`; 3 = rejected, 99 = deleted); `calculated` dates are the occurrence
of a repeating booking. Resources have no color, so all bookings use `$resourceColor`
and the title starts with the resource name unless one resource is the only selection.
Tags and the public/private filter apply to appointments only.

Shared helpers live in **`src/common.php`** (included by every page): hardened session
start, `ctLogout()` (used by `src/logout.php`), CSRF token, server URL validation,
ChurchTools session save/restore, `h()` escaping, `ctSafeColor()`, `getContrastColor()`,
`ctSetText()` for XLSX cells. `UserInputException` marks errors whose message is safe to
show and which keep the session.

**`src/markdown.php`** (only used by `generatecalendar.php`): `CtMarkdownToRichText::writeCell()`
writes the appointment description (`Appointment::getInformation()`, "Beschreibung" in
ChurchTools, stored as Markdown) as an Excel rich text cell. It walks the
league/commonmark AST; text without formatting falls back to `ctSetText()`. Rich text
runs carry their own font and do **not** inherit the cell's font color, so callers pass
the row's text color (ARGB) for colored legend rows. Raw HTML in the Markdown is shown
as text, never interpreted. Only the description is Markdown: title and "Bemerkung"
(`note`) are plain text, and the PDF does not show the description.

### Security rules

- Escape every value from ChurchTools or the request with `h()` in HTML; colors go
  through `ctSafeColor()`, IDs in inline JS through `(int)`.
- Every POST form carries `csrfToken` (`ctCsrfToken()`), and every POST handler calls
  `ctCheckCsrf()`.
- The server URL comes from `ctResolveServerURL()`: `config.php` wins; user input must
  be a host name whose addresses all pass `ctIsPublicIp()` (`FILTER_FLAG_GLOBAL_RANGE`
  plus a NAT64 `64:ff9b::/32` check; the older `NO_PRIV|NO_RES` flags let 100.64.0.0/10
  and 6to4 through). It installs a `CTClient` without redirects, pinned via
  `CURLOPT_RESOLVE` to the checked IP (against DNS rebinding).
- Page handlers catch `Throwable` (array form fields cause `TypeError`s) and show
  `ctPublicErrorMessage($e)`: messages of `UserInputException` and the API client's
  `CTRequestException` family; anything else is logged and replaced by a generic text.
- `ctStartSession()` also sends the security headers (nosniff, `X-Frame-Options: DENY`,
  `frame-ancestors 'none'`, `Referrer-Policy`). There is no full CSP: the pages use
  inline scripts, `onclick` handlers and inline styles.
- XLSX text cells use `ctSetText()` (`setCellValue()` turns a leading `=` into a
  formula); only `ctIsWebUrl()` links become hyperlinks.
- `common.php` disables the API client file log (`CTLog::enableFileLog(false)`), which
  would otherwise write into `vendor/` inside the web root. `src/.htaccess` (README has the nginx equivalent; keep both in step) blocks
  `vendor/`, `tools/`, Composer files, `config.php`, `common.php` and `markdown.php`.
- The API client does *not* round-trip the session cookie via
  `getSessionCookieString()`/`setSessionCookie()`: the string loses the domain of a
  host-only cookie, so the restored cookie is never sent. Save/restore the
  `CookieJar::toArray()` data instead (the jar is reachable as
  `CTConfig::getRequestConfig()["cookies"]`).

### Key dependencies

| Package | Purpose |
|---------|---------|
| `5pm-hdh/churchtools-api` | ChurchTools REST API client (custom branch: `dev-appointment-tag-support`) |
| `a-schild/pdfcalendarbuilder` | PDF calendar grid generation (2.x, wraps TCPDF 7; see "PDF fonts") |
| `phpoffice/phpspreadsheet` | XLSX generation |
| `league/commonmark` | Parses the Markdown of appointment descriptions for the XLSX rich text |

### Configuration

Copy `src/config.sample` to `src/config.php`. The only setting is `serverURL` — if set, the login page hides the server URL field.

### Notable implementation details

- Timezone is hardcoded to `Europe/Zurich`.
- Color contrast for text on colored backgrounds is computed via `getContrastColor()` in `generatecalendar.php`.
- Tag filtering uses OR logic (entries matching ANY selected tag are included).
- Appointments are fetched with `->includeTags()` so tags arrive in the same request.
  Without it, `Appointment::getTags()` lazily fires `/api/tags/appointment/{id}` once
  per appointment (see `Appointment.php`) — an N+1 that a year export would multiply by
  hundreds. Keep `includeTags()` on the request whenever tags are read.
- `PhpSpreadsheet\Shared\Date::PHPToExcel()` reads the DateTime's wall-clock fields in
  its own timezone, and `generatecalendar.php` calls `setTimezone('Europe/Zurich')` first,
  so XLSX times are local. (The TypeScript sibling had a UTC bug here because ExcelJS
  serializes via `getTime()` instead — that bug does not exist in this codebase.)
- Full-year export produces 12 pages (one per month) in PDF, or a single sheet in XLSX.
  The period (`sel_month`: prev/now/next, prev_year/current_year/next_year, range)
  is resolved to `$firstMonth`..`$lastMonth`; a `range` also sets `$rangeStart`/`$rangeEnd`,
  which clip the API from/to of the first and last month (max. `$maxRangeMonths` = 24).
  An invalid range throws `UserInputException`, whose handler keeps the session.
- `index.php` and `selectcalendars.php` use `declare(strict_types=1)`; `generatecalendar.php`
  does *not*, and relies on weak-mode coercion (e.g. it passes `round()`'s float to
  `CalendarBuilder::writeTimestamp()`, which is typed `int`). Adding strict types there
  would break PDF generation without extra casts.
- PHP files mix inline HTML/PHP.
- `CalendarBuilder::output()` discards TCPDF's return value, so only the streaming
  destinations (`I`, `D`) work — `S` returns nothing.
- Frontend uses Bootstrap 5.3.8 (CSS only) and Font Awesome Free 7.3.1 from jsDelivr, with
  SRI hashes. No Bootstrap JS, jQuery or Popper: the page scripts are plain JS. In a
  Bootstrap 5 `.row` every direct child gets `width: 100%`, so wrap inputs and buttons
  in `col-*` divs. Icons use FA 6+ names (`fa-solid fa-right-to-bracket`, not `fa fa-sign-in`).
