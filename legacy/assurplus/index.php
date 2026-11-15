<?php

/**
 * Assur Plus website: entry point of assurplus.mcedge.sn (this folder is the subdomain's document root).
 *
 * It holds no copy of the site: it runs the I'KARANGE site next to it (same code, same database, same accounts)
 * with the Assur Plus brand (config/brands.php). Deploying the I'KARANGE site therefore updates both addresses.
 *
 * Server layout:  <hosting>/ikarange/   the I'KARANGE site (ikarange.mcedge.sn)
 *                 <hosting>/assurplus/  this file and .htaccess (assurplus.mcedge.sn)
 * Locally:        dev/serve-assurplus.sh (http://localhost:8081)
 */

define('APP_BRAND', 'assurplus');

$siteRoot = dirname(__DIR__) . '/ikarange';
$public   = realpath($siteRoot . '/public');
if ($public === false || !is_file($public . '/index.php')) {
    http_response_code(503);
    error_log('Assur Plus website: the I\'KARANGE site is not at ' . $siteRoot);
    exit('Service indisponible.');
}

// Static files of the shared public folder (logos, icons, manifests). Only these types; never PHP or hidden files.
$path = rawurldecode((string)(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/'));
$types = [
    'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp',
    'svg' => 'image/svg+xml', 'ico' => 'image/x-icon', 'json' => 'application/json',
    'css' => 'text/css', 'js' => 'text/javascript', 'woff2' => 'font/woff2', 'txt' => 'text/plain',
];
$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
if (isset($types[$ext])) {
    // No route ends with these extensions: a file outside public/, hidden or missing is a plain 404.
    $file = str_contains($path, '/.') || str_contains($path, "\0") ? false : realpath($public . $path);
    if ($file === false || !str_starts_with($file, $public . DIRECTORY_SEPARATOR) || !is_file($file)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        exit('Not found');
    }
    $modified = filemtime($file) ?: time();
    $text = in_array($ext, ['json', 'txt', 'css', 'js'], true);
    header('Content-Type: ' . $types[$ext] . ($text ? '; charset=utf-8' : ''));
    header('Cache-Control: public, max-age=86400');
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $modified) . ' GMT');
    header('X-Content-Type-Options: nosniff');
    $since = strtotime((string)($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? ''));
    if ($since !== false && $since >= $modified) {
        http_response_code(304);
        exit;
    }
    header('Content-Length: ' . filesize($file));
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') readfile($file);
    exit;
}

// Everything else: the site's front controller.
require $public . '/index.php';
