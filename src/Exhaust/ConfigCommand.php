<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Exhaust;

use Exhaust\Console\Command;
use ExhaustWebsocket\Server\CentrifugoConfig;

/**
 * `websocket:config`: escribe el `centrifugo.json` que espera el package. Los secretos se leen de un archivo JSON
 * (`api_key`, `proxy_secret`), nunca de la línea de comandos, para que no queden en el historial ni en `ps`.
 */
final class ConfigCommand extends Command
{
    public string $signature = 'websocket:config [--secrets=] [--app-url=] [--origins=] [--out=] [--port=] [--internal-port=] [--cert=] [--key=] [--log-level=] [--allow-verbose-log=]';
    public string $description = 'Writes the Centrifugo configuration file';
    public array $help = [
        '--secrets' => 'JSON file with api_key and proxy_secret (required)',
        '--app-url' => 'Where Centrifugo calls PHP, e.g. http://127.0.0.1:8090 (required)',
        '--origins' => 'Allowed browser origins, comma separated, e.g. https://app.example.com (required; no wildcard)',
        '--out' => 'Output file (defaults to centrifugo.json)',
        '--port' => 'Public websocket port (defaults to 8443)',
        '--internal-port' => 'Internal API port, loopback only (defaults to 8444)',
        '--cert' => 'TLS certificate (PEM); without --cert and --key Centrifugo serves plain HTTP: put a TLS proxy in front',
        '--key' => 'TLS private key (PEM)',
        '--log-level' => 'warn, error or none (defaults to warn); debug and info need --allow-verbose-log=yes',
        '--allow-verbose-log' => 'yes: accept debug or info, which write tickets and call data to the log',
    ];

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        foreach (['secrets', 'app-url', 'origins'] as $required) {
            if (!$this->option($required)) {
                $this->error("Missing --{$required}");
                return self::FAILURE;
            }
        }
        $cert = $this->option('cert') ?: null;
        $key = $this->option('key') ?: null;
        if (($cert === null) !== ($key === null)) {
            $this->error('--cert and --key go together');
            return self::FAILURE;
        }
        $file = (string) $this->option('secrets');
        $secrets = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($secrets) || !is_string($secrets['api_key'] ?? null) || !is_string($secrets['proxy_secret'] ?? null)) {
            $this->error("The secrets file '{$file}' must be JSON with api_key and proxy_secret");
            return self::FAILURE;
        }

        try {
            $config = CentrifugoConfig::build([
                'app_url' => (string) $this->option('app-url'),
                'origins' => array_values(array_filter(array_map('trim', explode(',', (string) $this->option('origins'))), 'strlen')),
                'api_key' => $secrets['api_key'],
                'proxy_secret' => $secrets['proxy_secret'],
                'port' => (int) ($this->option('port') ?: 8443),
                'internal_port' => (int) ($this->option('internal-port') ?: 8444),
                'tls' => $cert === null ? null : ['cert' => (string) $cert, 'key' => (string) $key],
                'log_level' => (string) ($this->option('log-level') ?: 'warn'),
                'allow_verbose_log' => $this->option('allow-verbose-log') === 'yes',
            ]);
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $out = (string) ($this->option('out') ?: 'centrifugo.json');
        // el archivo lleva los secretos: se crea ya con permisos 0600, sin una ventana con otros permisos
        $old = umask(0177);
        try {
            $written = file_put_contents($out, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } finally {
            umask($old);
        }
        if ($written === false) {
            $this->error("Can not write '{$out}'");
            return self::FAILURE;
        }
        chmod($out, 0600);
        $this->info("Centrifugo configuration written: {$out}");
        return self::SUCCESS;
    }
}
