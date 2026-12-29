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

// los archivos con secretos nacen 0600: sin una ventana con los permisos por defecto
umask(0177);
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
require $root . '/vendor/autoload.php';

$config = ExhaustWebsocket\Server\CentrifugoConfig::build([
    'app_url' => 'http://127.0.0.1:' . $env('APP_PORT', '8090'),
    'origins' => ['http://localhost:' . $env('APP_PORT', '8090')],
    'api_key' => $secrets['api_key'],
    'proxy_secret' => $secrets['proxy_secret'],
    'port' => (int) $env('WS_PORT', '8443'),
    'internal_port' => (int) $env('WS_INTERNAL_PORT', '8444'),
    'tls' => ['cert' => $var . '/tls/cert.pem', 'key' => $var . '/tls/key.pem'],
    'log_level' => $env('WS_LOG_LEVEL', 'warn'),
    'allow_verbose_log' => $env('WS_ALLOW_VERBOSE_LOG', '') === 'yes',
    'ping_interval' => $env('WS_PING_INTERVAL', '25s'),
    'pong_timeout' => $env('WS_PONG_TIMEOUT', '8s'),
    'proxy_timeout' => $env('WS_PROXY_TIMEOUT', '5s'),
]);
file_put_contents($var . '/centrifugo.json', json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
chmod($var . '/centrifugo.json', 0600);
