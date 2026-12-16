# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](http://keepachangelog.com/)
and this project adheres to [Semantic Versioning](http://semver.org/).

## [Unreleased]

### Documentation
- README: example nginx configuration that blocks the same paths as `src/.htaccess`
  (nginx ignores `.htaccess`, so `vendor/` and the helper files were reachable)

## [1.6.0 2026-12-16]

### Added
- Selected resources are now part of the export. Their bookings (confirmed and waiting
  for confirmation, the latter marked "(unbestätigt)") appear in the PDF as grey entries
  "<Ressource>: <Titel>" with a "Ressourcen" legend entry, and in the XLSX as rows with
  the resource name, sorted by time together with the appointments. Before, the resource
  selection had no effect. The PDF/XLSX buttons are now also enabled when only resources
  are selected.
- XLSX: the appointment description ("Weitere infos") is formatted like in ChurchTools.
  ChurchTools stores it as Markdown; the export now shows bold, italic, strikethrough
  and code, larger bold headings, bullet and numbered lists, quotes and code blocks
  instead of the raw Markdown characters. Links are shown as "Text (URL)".
  The column is 60 characters wide and multi-line descriptions wrap.

### Changed
- **PDF library a-schild/pdfcalendarbuilder 2.0.0 with TCPDF 7** (was 1.0.16 with TCPDF 6,
  which has an unpatched SSRF advisory). TCPDF 7 ships no font files: `composer install`
  now generates them (new `src/tools/build-fonts.php`, needs network access); the release
  package contains them already. Days with more than 100 entries end with a
  "Weitere Termine..." box.
- Updated dependencies: phpoffice/phpspreadsheet 5.13.0, guzzlehttp/guzzle 7.19.0,
  guzzlehttp/psr7 2.13.8, monolog/monolog 3.14.0
- New dependency league/commonmark 2.10 (Markdown parser)
- The login no longer loads the ChurchTools configuration and the service list, which were
  never used; removed dead code

### Security
- guzzlehttp/guzzle 7.19.0 fixes two low severity advisories (GHSA-q8xj-qg45-4pvq,
  GHSA-fhrc-5gm6-wm85)
- A user entered server must now resolve to a globally routable address only: carrier-grade
  NAT (100.64.0.0/10, used for internal networks e.g. by Tailscale and Kubernetes), 6to4
  and NAT64 addresses and other special ranges were accepted before
- Unexpected errors show a generic message and are written to the PHP error log instead
  of showing internal details; malformed form fields no longer cause a PHP fatal error
- New response headers: `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`,
  `Content-Security-Policy: frame-ancestors 'none'`, `Referrer-Policy: same-origin`
- `.htaccess` also blocks `tools/` and `markdown.php`; the release package no longer
  contains the TCPDF developer scripts

### Fixed
- XLSX download sent an invalid Content-Type header (`vnd.openxmlformats-...` without
  `application/`)

## [1.5.1 2026-11-30]

### Changed
- Updated dependencies: phpoffice/phpspreadsheet 5.12.0, guzzlehttp/guzzle 7.17.0,
  guzzlehttp/psr7 2.13.6, guzzlehttp/promises 2.6.2, monolog/monolog 3.13.0
- Composer resolves dependencies for PHP 8.2 (`config.platform.php`), so the lock
  file stays installable on PHP 8.2 even when it is updated with a newer PHP

## [1.5.0 2026-09-19]

### Changed
- Frontend updated from Bootstrap 4.3.1 to 5.3.8 and from Font Awesome 4.7.0 to
  Font Awesome Free 7.3.1, both loaded from jsDelivr with SRI hashes
- jQuery 3.3.1, Popper and the Bootstrap JavaScript are no longer loaded; the pages
  did not use them
- Login form: wider input fields, labels are now linked to their fields, browsers can
  autofill the credentials
- The von/bis date fields of the "Zeitraum" period are now on one line

## [1.4.0 2026-09-19]

### Added
- New period "Vorangehendes Jahr" exports all 12 months of the previous year
- New period "Zeitraum" exports a user defined date range (von/bis, max. 24 months).
  The PDF has one page per month in the range; appointments before the start date
  or after the end date are left out. The XLSX export lists the range on one sheet.
- Download file names now reflect the period: `calendar-2026-09` for a month,
  `calendar-2026` for a year and `calendar-2026-03-15_2026-06-30` for a range
  (a year export was previously named after its last month, e.g. `calendar-2026-12`)

### Changed
- Alternating month background in XLSX now applies to every multi-month export,
  not only full years
- An invalid date range shows an error with a "Zurück" button and keeps the login
  session; other errors still end the session as before
- Updated dependencies: phpoffice/phpspreadsheet 5.10.0, guzzlehttp/guzzle 7.15.5,
  guzzlehttp/psr7 2.13.1, guzzlehttp/promises 2.5.3, monolog/monolog 3.12.0,
  tecnickcom/tcpdf 6.11.4
- The ChurchTools password is no longer kept in the PHP session; only the
  ChurchTools session cookie is stored. An expired ChurchTools session now asks
  for a new login.
- "Abmelden" now really logs out (new `logout.php`), before it only showed the login page

### Security
- Fixed script injection through the login error message: a server chosen by an
  attacker could return HTML that was shown unescaped
- Fixed script injection through calendar, tag and resource names and calendar colors
- The server URL from `config.php` can no longer be overridden by the login form.
  A user entered server must be a plain public host name (no IP, port or path, no
  private or reserved addresses); API requests do not follow redirects and connect
  to the checked address
- All forms are protected by a CSRF token
- XLSX: appointment texts starting with `=` are written as text, not as formulas;
  only http(s) links become hyperlinks
- Session hardening: new session id after login, `HttpOnly`, `SameSite=Lax` and
  (on HTTPS) `Secure` cookies, strict session mode
- The ChurchTools API client no longer writes its log files into `vendor/`; a new
  `.htaccess` blocks web access to `vendor/`, Composer files and `config.php`.
  **Delete old `vendor/5pm-hdh/churchtools-api/churchtools-api*.log` files on existing
  installations.**
- Only the paper formats A2–A5 are accepted
- Release workflow: `montudor/action-zip` is pinned to a commit SHA

## [1.3.1 2026-08-28]

### Changed
- Release workflow: the release ZIP is now named `churchtools-pdfcalendar-<tag>.zip`
  instead of `churchtools-pdfcalendar.zip`
- Release workflow: release notes are taken from the matching `CHANGELOG.md` section
  instead of being left empty (falls back to auto-generated notes when no section matches)

## [1.3.0 2026-08-28]

### Added
- XLSX export has a new "Tags" column between "Adresse" and "Bild", listing all
  tags of an appointment comma-separated
- New option "Tags anzeigen (nur PDF)" appends the tags of an entry in brackets
  to the calendar text, e.g. `Gottesdienst (mit Abendmahl) [Musik, Jugend]`.
  Off by default, so existing PDFs are unchanged.

### Changed
- Appointments are now fetched with `includeTags()`, so tags arrive with the
  single appointments request. Previously `getTags()` lazily issued one extra
  API request per appointment, which also slowed down tag filtering.

## [1.2.10 2026-07-29]

### Fixed
- Repaired the recurring "Dependabot Updates" failures. guzzlehttp/guzzle and
  guzzlehttp/psr7 reached the project only through `5pm-hdh/churchtools-api`, and
  Dependabot security updates are limited to *direct* dependencies, so it could
  never open pull requests for them — which is why those alerts accumulated
  unattended. Both are now declared explicitly in `src/composer.json`; the parent
  already allowed `guzzle ^7`, so no resolved version changed.
- Closed the superseded phpspreadsheet 5.8.1 pull request that each retry was
  failing against.

### Added
- `.github/dependabot.yml` enabling scheduled weekly updates (previously only
  security updates ran) and covering the `github-actions` ecosystem, whose
  pinned major tags in `build-plugin.yml` had never been updated.

This release carries no runtime change: `vendor/` resolves identically to 1.2.9.

## [1.2.9 2026-07-29]

### Security
- Resolved all 19 open Dependabot alerts by upgrading dependencies:
  - phpoffice/phpspreadsheet 5.4.0 → 5.9.0 — fixes SSRF/RCE in `IOFactory::load`
    (critical), XLS/OLE and Gnumeric memory exhaustion, XLSX/SpreadsheetML CPU
    denial of service, `WEBSERVICE()` SSRF redirect bypass, and two XSS issues in
    the HTML writer
  - guzzlehttp/guzzle 7.10.0 → 7.15.2 — fixes URI fragment disclosure in redirect
    `Referer` headers, host-only cookie scope loss, unbounded response cookies,
    cookie disclosure/injection via IP-address domains, `Proxy-Authorization`
    leakage to origin servers, dot-only cookie domain matching, and silent
    HTTPS-proxy downgrade to cleartext
  - guzzlehttp/psr7 2.8.0 → 2.13.0 — fixes host confusion via weak URI host
    validation and authority reinterpretation, plus CRLF injection in start-line
    serialization and the URI host component

### Changed
- Upgraded tcpdf 6.10.1 → 6.11.3, monolog, zipstream-php, composer/pcre and
  symfony/deprecation-contracts to current releases
- Verified PDF and XLSX output is unchanged: regenerating the same calendar
  before and after the upgrade produces byte-identical content streams apart
  from the embedded generation timestamp

## [1.2.8 2026-02-10]

### Changed
- Upgraded pdfcalendarbuilder to 1.0.16
- Reduced release package size by ~80% (~32 MB savings)
  - Optimized favicon files (5.6 MB → 31 KB)
  - Strip unused TCPDF fonts from build (keep only freesans and helvetica)
  - Remove test, doc, example directories and CI configs from vendor in build
  - Exclude non-runtime files (CLAUDE.md, nbproject, composer.lock) from zip

## [1.2.7 2026-02-10]

### Fixed
- Legend overlapping last row of calendar days when more than 7 calendars are selected [#26](https://github.com/a-schild/churchtools-pdfcalendar/issues/26)
- Upgraded pdfcalendarbuilder to 1.0.14 (color rendering fixes, PHP 8.0+ sort compliance)
- Disable PDF/XLSX buttons until at least one calendar is selected [#2](https://github.com/a-schild/churchtools-pdfcalendar/issues/2)

## [1.2.4 2026-01-15]

### Fixed
- Add support for filter by tag
- Upgrade to php 8.2 +

## [1.2.3 2025-09-17]
- Fix github action

## [1.2.2 2025-09-17]

### Fixed
- Upgrade tcpdf dependency to 6.10+ for security fixes

## [1.2.1]

### Added
- Automated build via github actions

## [1.2.0]
### Added
- Upgrade libraries
- Added more export fields in excel export (Image/Address etc.)
- Added option to export without colors, public/private entries

## [1.1.4]

### Fixed
- Fixed the api change in ct for CSRF

## [1.1.3]

### Fixed
- fix for prev/next year on year wrap

## [1.1.2]

### Added
- you can also generate styled xlsx calendars

## [1.1.0]

### Added
- 1.1 you can also generate full-year calendars, consisting of 12 pages
