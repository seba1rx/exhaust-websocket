<?php

declare(strict_types=1);

// Router de `php -S`: la página y los scripts del demo son estáticos; el resto lo atiende exhaust.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$files = [
    '/' => [__DIR__ . '/public/index.html', 'text/html; charset=utf-8'],
    '/app.js' => [__DIR__ . '/public/app.js', 'text/javascript'],
    '/centrifuge.js' => [dirname(__DIR__) . '/node_modules/centrifuge/dist/centrifuge.js', 'text/javascript'],
    '/exhaust-websocket.js' => [dirname(__DIR__) . '/assets/exhaust-websocket.js', 'text/javascript'],
    '/exhaust-websocket-engeen.js' => [dirname(__DIR__) . '/assets/exhaust-websocket-engeen.js', 'text/javascript'],
    '/engeen.js' => [dirname(__DIR__) . '/vendor/seba1rx/exhaust/resources/js/engeen.js', 'text/javascript'],
    '/tm.html' => [__DIR__ . '/public/tm.html', 'text/html; charset=utf-8'],
    '/tm.js' => [__DIR__ . '/public/tm.js', 'text/javascript'],
    '/exhaust-websocket-tabmanager.js' => [dirname(__DIR__) . '/assets/exhaust-websocket-tabmanager.js', 'text/javascript'],
    '/tabmanager.js' => [dirname(__DIR__) . '/vendor/seba1rx/tabmanager/assets/seba1rx_tabmanagerclient.js', 'text/javascript'],
];
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($files[$path])) {
    header('Content-Type: ' . $files[$path][1]);
    readfile($files[$path][0]);
    return true;
}

$_SERVER['DOCUMENT_ROOT'] = __DIR__ . '/public';
require __DIR__ . '/public/index.php';
