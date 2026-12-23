<?php

// Run by start.bat before the system starts.
if (PHP_VERSION_ID < 80300) {
    echo 'PHP 8.3 or newer is needed. Found: '.PHP_VERSION.PHP_EOL;
    exit(1);
}
$missing = array_filter(
    ['pdo_sqlite', 'zip', 'gd', 'mbstring', 'fileinfo', 'dom', 'xmlreader', 'xmlwriter', 'simplexml', 'openssl', 'ctype', 'iconv'],
    fn ($name) => ! extension_loaded($name),
);
if ($missing) {
    echo 'PHP extensions are missing: '.implode(', ', $missing).PHP_EOL;
    exit(1);
}
