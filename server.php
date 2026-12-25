<?php

// Used by start.bat. PHP's own server does not say how long styles, fonts, pictures and the script stay the same, and the browser fetches all of them again with every page.
// The rest goes on as Laravel does it. On a real server nginx does this, see README.md.
$file = urldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '');
$types = ['css' => 'text/css; charset=UTF-8', 'js' => 'text/javascript; charset=UTF-8', 'png' => 'image/png', 'woff' => 'font/woff'];
if (preg_match('~^/(?:css|js|fonts|img)/[\w-]+\.(css|js|png|woff)$~D', $file, $found) && is_file(__DIR__."/public{$file}")) {
    header("Content-Type: {$types[$found[1]]}");
    header('Content-Length: '.filesize(__DIR__."/public{$file}"));
    header('Cache-Control: max-age=2592000');
    readfile(__DIR__."/public{$file}");

    return true;
}

return require __DIR__.'/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php';
