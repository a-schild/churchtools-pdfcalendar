# churchtools-pdfcalendar
Generate PDF month calendars from churchtools

Currently the UI is in german only

## Requirements
- php 8.2 or better
- Churchtools (Tested with v3.101.1)

## Demoserver
- A demo server can be accessed under this URL 
  https://ctdemo.oncloud7.ch/
  You can then specify the name/url of your CT installation, together with valid login credentials

## Installation as complete package
- Download and expand the archive to your web server
  https://github.com/a-schild/churchtools-pdfcalendar/releases
- Copy `config.sample` to `config.php`
- Modify the serverURL to match your churchtool server name

## Installation via console and composer:
- Copy/expand the sources on your webserver
- Copy `config.sample` to `config.php`
- Modify the serverURL to match your churchtool server name
- Run composer in `src/` to install the required dependencies
  ```
  composer install --no-dev --optimize-autoloader
  ```
  This also generates the PDF font files (TCPDF 7 ships none) into
  `vendor/tecnickcom/tc-lib-pdf-font/target/fonts/`. The step downloads the font
  sources, so it needs network access; without the fonts the PDF export fails with
  `unable to read file: helvetica.json`. Run `composer run build-fonts` to repeat it.

## Security notes
- Serve the application over HTTPS only, the login form sends ChurchTools passwords
- `src/.htaccess` blocks web access to `vendor/`, `tools/`, the Composer files,
  `config.php` and the PHP helper files. On nginx or other servers without `.htaccess`
  support, deny these paths in the server configuration. For nginx, add this to the
  `server` block, before the `location ~ \.php$` block (nginx uses the first matching
  regex location):

  ```nginx
  # Same paths as src/.htaccess
  location ~* ^/(vendor|tools)(/|$) {
      return 404;
  }
  location ~* ^/(composer\.(json|lock)|config\.(php|sample)|common\.php|markdown\.php)$ {
      return 404;
  }
  ```

  The paths assume the application is served from the web root (`root .../src;`).
  For a subdirectory, put its path in front, e.g. `^/calendar/(vendor|tools)(/|$)`.
- Without `serverURL` in `config.php`, users may log in to any public ChurchTools
  host. Set it to restrict the installation to your own server.

## Usage
- Go to the `index.php` page with your webbrowser and enter your ct credentials
- Select the calendars and/or resources and the period to export, then generate a PDF or
  XLSX file. Resource bookings that are confirmed or wait for confirmation are included.
  Available periods:
  - previous, current or next month (1 page)
  - previous, current or next year (12 pages)
  - a user defined date range (1 page per month, max. 24 months)

## Changelog
- See [CHANGELOG.md](CHANGELOG.md) for the notable changes of each release

