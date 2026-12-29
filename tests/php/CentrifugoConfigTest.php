<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use Exhaust\Console\Kernel;
use ExhaustWebsocket\Exhaust\ConfigCommand;
use ExhaustWebsocket\Server\CentrifugoConfig;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

/** La configuración de Centrifugo: valores seguros por defecto, rechazo de los inseguros y el comando que la escribe. */
final class CentrifugoConfigTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/wsconf-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    /** @return array{app_url:string,origins:list<string>,api_key:string,proxy_secret:string} */
    private function options(): array
    {
        return ['app_url' => 'http://127.0.0.1:8090', 'origins' => ['https://app.example.com'], 'api_key' => str_repeat('a', 24), 'proxy_secret' => str_repeat('p', 24)];
    }

    public function testTheDefaultsKeepTheApiInternalAndTheLogQuiet(): void
    {
        $c = CentrifugoConfig::build($this->options());

        $this->assertSame('127.0.0.1', $c['http_server']['internal_address']);
        $this->assertNotSame($c['http_server']['port'], (int) $c['http_server']['internal_port']);
        $this->assertSame('warn', $c['log']['level']);
        $this->assertSame(['https://app.example.com'], $c['client']['allowed_origins']);
        $this->assertArrayNotHasKey('tls', $c['http_server'], 'sin certificado: detrás de un proxy con TLS');
        $json = (string) json_encode($c);
        foreach (['allow_subscribe_for_client', 'allow_publish_for_client', 'allow_user_limited_channels', 'allow_presence_for_client'] as $open) {
            $this->assertStringNotContainsString($open, $json, 'el navegador no se suscribe ni publica por su cuenta');
        }
    }

    public function testPrometheusMetricsAreOnTheInternalPortOnly(): void
    {
        $c = CentrifugoConfig::build($this->options());

        $this->assertSame(['enabled' => true], $c['prometheus']);
        // sin `prometheus.external`, Centrifugo sirve /metrics solo en el puerto interno (loopback), no en el público
        $this->assertArrayNotHasKey('external', $c['prometheus']);
        $this->assertSame('127.0.0.1', $c['http_server']['internal_address']);
    }

    public function testEveryProxyCallCarriesTheSharedSecretAndTheChannelsStayThree(): void
    {
        $c = CentrifugoConfig::build($this->options());
        $proxies = [$c['client']['proxy']['connect'], $c['client']['proxy']['refresh'], $c['rpc']['proxy']];

        foreach ($proxies as $p) {
            $this->assertSame(str_repeat('p', 24), $p['http']['static_headers']['X-Proxy-Secret']);
            $this->assertStringStartsWith('http://127.0.0.1:8090/centrifugo/', $p['endpoint']);
        }
        $this->assertSame(['tenant', 'user', 'tab'], array_column($c['channel']['namespaces'], 'name'));
        $this->assertSame(str_repeat('a', 24), $c['http_api']['key']);
    }

    public function testTheProxyTimeoutIsFiveSecondsUnlessTheAppAsksForAnother(): void
    {
        $c = CentrifugoConfig::build($this->options());
        $this->assertSame('5s', $c['client']['proxy']['connect']['timeout']);

        $c = CentrifugoConfig::build(['proxy_timeout' => '30s'] + $this->options());
        foreach ([$c['client']['proxy']['connect'], $c['client']['proxy']['refresh'], $c['rpc']['proxy']] as $p) {
            $this->assertSame('30s', $p['timeout']);
        }
    }

    public function testTlsIsEnabledOnlyWithACertificate(): void
    {
        $c = CentrifugoConfig::build($this->options() + ['tls' => ['cert' => '/c.pem', 'key' => '/k.pem']]);
        $this->assertSame(['enabled' => true, 'cert_pem' => '/c.pem', 'key_pem' => '/k.pem'], $c['http_server']['tls']);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function unsafe(): array
    {
        return [
            'comodín de origen' => [['origins' => ['*']]],
            'origen con ruta' => [['origins' => ['https://a.example.com/x']]],
            'origen sin esquema' => [['origins' => ['app.example.com']]],
            'sin orígenes' => [['origins' => []]],
            'secreto corto' => [['proxy_secret' => 'corto']],
            'api key corta' => [['api_key' => 'corta']],
            'app_url con barra' => [['app_url' => 'http://127.0.0.1:8090/']],
            'app_url con ruta' => [['app_url' => 'http://127.0.0.1:8090/x']],
            'nivel de log raro' => [['log_level' => 'verbose']],
            'info sin permiso explícito' => [['log_level' => 'info']],
            'debug sin permiso explícito' => [['log_level' => 'debug']],
            'info con un permiso que no es true' => [['log_level' => 'info', 'allow_verbose_log' => 'yes']],
            'puertos iguales' => [['port' => 9000, 'internal_port' => 9000]],
            'puerto fuera de rango' => [['port' => 70000]],
            'timeout del proxy sin unidad' => [['proxy_timeout' => '5']],
            'timeout del proxy en cero' => [['proxy_timeout' => '0s']],
            'timeout del proxy en milisegundos' => [['proxy_timeout' => '500ms']],
        ];
    }

    /**
     * @param array<string, mixed> $override
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unsafe')]
    public function testItRefusesUnsafeOrMalformedValues(array $override): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CentrifugoConfig::build($override + $this->options());
    }

    public function testTheCommandWritesAPrivateFileFromASecretsFile(): void
    {
        $out = $this->dir . '/centrifugo.json';

        $code = $this->exec(['origins' => 'https://a.example.com, https://b.example.com']);

        $this->assertSame(0, $code);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($out)), -4), 'lleva secretos: solo el dueño lo lee');
        $written = json_decode((string) file_get_contents($out), true);
        $this->assertSame(['https://a.example.com', 'https://b.example.com'], $written['client']['allowed_origins']);
        $this->assertSame(str_repeat('p', 24), $written['rpc']['proxy']['http']['static_headers']['X-Proxy-Secret']);
    }

    public function testVerboseLoggingNeedsAnExplicitPermissionInTheFunctionAndTheCommand(): void
    {
        $config = CentrifugoConfig::build(['log_level' => 'info', 'allow_verbose_log' => true] + $this->options());
        $this->assertSame('info', $config['log']['level']);

        $this->assertNotSame(0, $this->exec(['log-level' => 'info']));
        $this->assertFileDoesNotExist($this->dir . '/centrifugo.json');
        $this->assertSame(0, $this->exec(['log-level' => 'info', 'allow-verbose-log' => 'yes']));
        $this->assertSame(0, $this->exec(['log-level' => 'error']));
    }

    public function testTheCommandFailsWithoutWritingOnBadInput(): void
    {
        $this->assertNotSame(0, $this->exec(['origins' => null]), 'faltan los orígenes');
        $this->assertNotSame(0, $this->exec(['origins' => '*']), 'comodín');
        $this->assertNotSame(0, $this->exec(['cert' => '/c.pem']), 'cert sin key');
        $this->assertNotSame(0, $this->exec(['secrets' => $this->dir . '/no-existe.json']));
        file_put_contents($this->dir . '/secrets.json', '{"api_key":"x"}');
        $this->assertNotSame(0, $this->exec([]), 'secretos incompletos');
        $this->assertFileDoesNotExist($this->dir . '/centrifugo.json');
    }

    /**
     * Ejecuta `websocket:config` con opciones válidas, cambiadas por `$override` (un valor null quita la opción).
     *
     * @param array<string, string|null> $override
     */
    private function exec(array $override): int
    {
        $secrets = $this->dir . '/secrets.json';
        is_file($secrets) || file_put_contents($secrets, json_encode(['api_key' => str_repeat('a', 24), 'proxy_secret' => str_repeat('p', 24)]));
        $options = $override + ['secrets' => $secrets, 'app-url' => 'http://127.0.0.1:8090', 'origins' => 'https://a.example.com', 'out' => $this->dir . '/centrifugo.json'];
        $args = [];
        foreach ($options as $name => $value) {
            $value === null || $args[] = "--{$name}={$value}";
        }
        return (new Kernel())->add(new ConfigCommand())->run(['console', 'websocket:config', ...$args], new BufferedOutput());
    }
}
