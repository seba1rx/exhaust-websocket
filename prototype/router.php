<?php

declare(strict_types=1);

require __DIR__ . '/src/app.php';

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $files = [
        '/' => ['public/index.html', 'text/html; charset=utf-8'],
        '/app.js' => ['public/app.js', 'text/javascript'],
        '/centrifuge.js' => ['../node_modules/centrifuge/dist/centrifuge.js', 'text/javascript'],
    ];
    if (isset($files[$path])) {
        header('Content-Type: ' . $files[$path][1]);
        readfile(__DIR__ . '/' . $files[$path][0]);
        return;
    }
}

if (str_starts_with($path, '/centrifugo/')) {
    // Rutas que solo puede llamar Centrifugo: confían en `user` y `meta` del cuerpo.
    if (!hash_equals(secrets()['proxy_secret'], $_SERVER['HTTP_X_PROXY_SECRET'] ?? '')) {
        reply(['error' => 'forbidden'], 403);
    }
    require __DIR__ . '/src/proxy.php';
    return;
}

require __DIR__ . '/src/web.php';
