<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Server;

/**
 * Configuración de Centrifugo que espera el package: proxy de connect, refresh y rpc hacia la app con el secreto
 * compartido, canales `tenant`, `user` (con presencia) y `tab`, API solo en el puerto interno (loopback) y origen
 * permitido explícito. Es una función pura: no toca el disco ni la red.
 */
final class CentrifugoConfig
{
    private const LOG_LEVELS = ['debug', 'info', 'warn', 'error', 'none'];

    /**
     * @param array{
     *   app_url: string,
     *   origins: list<string>,
     *   api_key: string,
     *   proxy_secret: string,
     *   port?: int,
     *   internal_port?: int,
     *   tls?: array{cert: string, key: string}|null,
     *   log_level?: string,
     *   allow_verbose_log?: bool,
     *   ping_interval?: string,
     *   pong_timeout?: string,
     *   proxy_timeout?: string
     * } $options `app_url`: dónde llama Centrifugo a PHP (sin barra final). `origins`: orígenes del navegador, sin
     *   comodín. `tls`: certificado y clave; sin él Centrifugo habla HTTP plano (detrás de un proxy inverso con TLS).
     * @return array<string, mixed> Contenido de `centrifugo.json`.
     * @throws \InvalidArgumentException si un valor es inseguro o mal formado.
     */
    public static function build(array $options): array
    {
        $appUrl = $options['app_url'];
        if (!preg_match('~^https?://[A-Za-z0-9.-]+(:\d{1,5})?$~', $appUrl)) {
            throw new \InvalidArgumentException('app_url must be http(s)://host[:port] without path or trailing slash');
        }
        if ($options['origins'] === []) {
            throw new \InvalidArgumentException('At least one allowed origin is required');
        }
        foreach ($options['origins'] as $origin) {
            // un origen amplio deja que cualquier página abra el websocket con las cookies del usuario
            if (!preg_match('~^https?://[A-Za-z0-9.-]+(:\d{1,5})?$~', $origin)) {
                throw new \InvalidArgumentException("Invalid origin '{$origin}': use scheme://host[:port], no wildcard or path");
            }
        }
        foreach (['api_key', 'proxy_secret'] as $secret) {
            if (strlen($options[$secret]) < 16) {
                throw new \InvalidArgumentException("{$secret} must have at least 16 characters");
            }
        }
        $level = $options['log_level'] ?? 'warn';
        if (!in_array($level, self::LOG_LEVELS, true)) {
            throw new \InvalidArgumentException("Invalid log level '{$level}'");
        }
        // en info y debug Centrifugo escribe los tickets y los datos de las llamadas: solo con una orden explícita
        if (in_array($level, ['debug', 'info'], true) && ($options['allow_verbose_log'] ?? false) !== true) {
            throw new \InvalidArgumentException("Log level '{$level}' writes tickets and call data to the log: pass allow_verbose_log to use it on purpose");
        }
        $port = $options['port'] ?? 8443;
        $internal = $options['internal_port'] ?? 8444;
        foreach ([$port, $internal] as $p) {
            if ($p < 1 || $p > 65535) {
                throw new \InvalidArgumentException("Invalid port {$p}");
            }
        }
        if ($port === $internal) {
            throw new \InvalidArgumentException('The public and the internal port must differ');
        }

        $proxyTimeout = $options['proxy_timeout'] ?? '5s';
        if (!preg_match('~^[1-9]\d{0,2}s$~', $proxyTimeout)) {
            throw new \InvalidArgumentException("Invalid proxy_timeout '{$proxyTimeout}': use whole seconds, e.g. '5s'");
        }

        // Solo Centrifugo conoce este encabezado: sin él las rutas proxy de la app responden 403.
        $proxy = static fn (string $path): array => [
            'endpoint' => $appUrl . $path,
            'timeout' => $proxyTimeout,
            'include_connection_meta' => true,
            'http' => ['static_headers' => ['X-Proxy-Secret' => $options['proxy_secret']]],
        ];

        $http = [
            // público: solo el websocket. La API y health quedan en el puerto interno, en loopback.
            'port' => $port,
            'internal_address' => '127.0.0.1',
            'internal_port' => (string) $internal,
        ];
        if (($options['tls'] ?? null) !== null) {
            $http['tls'] = ['enabled' => true, 'cert_pem' => $options['tls']['cert'], 'key_pem' => $options['tls']['key']];
            $http['tls_external'] = true;
        }

        return [
            'http_server' => $http,
            // en nivel info Centrifugo escribe los tickets y los datos de cada RPC
            'log' => ['level' => $level],
            'http_api' => ['key' => $options['api_key']],
            'health' => ['enabled' => true],
            // `/metrics` se sirve solo en el puerto interno (loopback), junto a la API y `/health`
            'prometheus' => ['enabled' => true],
            'client' => [
                'allowed_origins' => array_values($options['origins']),
                'ping_interval' => $options['ping_interval'] ?? '25s',
                'pong_timeout' => $options['pong_timeout'] ?? '8s',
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
    }
}
