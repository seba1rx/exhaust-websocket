<?php

declare(strict_types=1);

/**
 * Genera var/: secretos, certificado autofirmado y la configuración de Centrifugo.
 * Los secretos se crean una sola vez; la configuración se reescribe en cada ejecución.
 */

$root = dirname(__DIR__);
$var = getenv('WS_VAR_DIR') ?: $root . '/var';
foreach (['', '/tls', '/sessions', '/log'] as $dir) {
    is_dir($var . $dir) || mkdir($var . $dir, 0700, true);
}

$secretsFile = $var . '/secrets.json';
if (!is_file($secretsFile)) {
    file_put_contents($secretsFile, json_encode([
        'api_key' => bin2hex(random_bytes(24)),
        'proxy_secret' => bin2hex(random_bytes(24)),
        'ticket_key' => bin2hex(random_bytes(32)),
    ], JSON_PRETTY_PRINT));
    chmod($secretsFile, 0600);
}
$secrets = json_decode((string) file_get_contents($secretsFile), true, flags: JSON_THROW_ON_ERROR);

if (!is_file($var . '/tls/cert.pem')) {
    passthru(sprintf(
        'openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj /CN=localhost '
        . '-addext "subjectAltName=DNS:localhost,IP:127.0.0.1" -keyout %s -out %s 2>/dev/null',
        escapeshellarg($var . '/tls/key.pem'),
        escapeshellarg($var . '/tls/cert.pem'),
    ), $code);
    $code === 0 || exit("openssl falló\n");
    chmod($var . '/tls/key.pem', 0600);
}

$env = static fn (string $name, string $default): string => getenv($name) !== false ? (string) getenv($name) : $default;
$app = 'http://127.0.0.1:' . $env('APP_PORT', '8090');

// Solo Centrifugo conoce este encabezado: sin él las rutas proxy responden 403.
$proxy = static fn (string $path): array => [
    'endpoint' => $app . $path,
    'timeout' => '5s',
    'include_connection_meta' => true,
    'http' => ['static_headers' => ['X-Proxy-Secret' => $secrets['proxy_secret']]],
];

$config = [
    'http_server' => [
        // público: solo el websocket. La API y health quedan en el puerto interno, en loopback.
        'port' => (int) $env('WS_PORT', '8443'),
        'internal_address' => '127.0.0.1',
        'internal_port' => $env('WS_INTERNAL_PORT', '8444'),
        'tls' => ['enabled' => true, 'cert_pem' => $var . '/tls/cert.pem', 'key_pem' => $var . '/tls/key.pem'],
        'tls_external' => true,
    ],
    // en nivel info Centrifugo escribe los tickets y los datos de cada RPC
    'log' => ['level' => $env('WS_LOG_LEVEL', 'warn')],
    'http_api' => ['key' => $secrets['api_key']],
    'health' => ['enabled' => true],
    'client' => [
        'allowed_origins' => ['http://localhost:' . $env('APP_PORT', '8090')],
        'ping_interval' => $env('WS_PING_INTERVAL', '25s'),
        'pong_timeout' => $env('WS_PONG_TIMEOUT', '8s'),
        'proxy' => [
            'connect' => ['enabled' => true] + $proxy('/centrifugo/connect'),
            'refresh' => ['enabled' => true] + $proxy('/centrifugo/refresh'),
        ],
    ],
    // El navegador no puede suscribirse ni publicar por su cuenta (valores por defecto):
    // las suscripciones las decide PHP en la respuesta de conexión.
    'channel' => ['namespaces' => [
        ['name' => 'tenant'],
        ['name' => 'user', 'presence' => true],
        ['name' => 'tab'],
    ]],
    'rpc' => [
        'proxy' => $proxy('/centrifugo/rpc'),
        'without_namespace' => ['proxy_enabled' => true],
    ],
];

file_put_contents($var . '/centrifugo.json', json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
chmod($var . '/centrifugo.json', 0600);
