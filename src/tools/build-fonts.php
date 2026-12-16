<?php
declare(strict_types=1);

/*
 * Generates the TCPDF 7 font assets (tc-lib-pdf-font) when they are missing.
 *
 * pdfcalendarbuilder 2.x uses TCPDF 7, which does not ship font definitions.
 * Composer replaces the package directory on install/update and removes them,
 * so this runs as post-install-cmd / post-update-cmd (see composer.json).
 * Without the fonts PDF generation fails with "unable to read file: helvetica.json".
 *
 * Command line only: src/ is the web root, and .htaccess blocks tools/ as well.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$fontPkg = dirname(__DIR__) . '/vendor/tecnickcom/tc-lib-pdf-font';

if (!is_dir($fontPkg)) {
    fwrite(STDOUT, "tc-lib-pdf-font not installed, skipping font build\n");
    exit(0);
}

if (is_file($fontPkg . '/target/fonts/core/helvetica.json')) {
    fwrite(STDOUT, "TCPDF font assets already present\n");
    exit(0);
}

fwrite(STDOUT, "Building TCPDF font assets...\n");
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fontPkg . '/util/build_fonts.php'), $rc);
if ($rc !== 0) {
    exit($rc);
}

// The build downloads ~120 MB of font sources into util/vendor; only target/fonts is used.
removeTree($fontPkg . '/util/vendor');
exit(0);

function removeTree(string $dir): void
{
    if (!is_dir($dir) || is_link($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        ($item->isDir() && !$item->isLink()) ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}
