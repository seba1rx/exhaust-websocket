<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use ExhaustWebsocket\Exceptions\ServerUnavailable;
use ExhaustWebsocket\Server\CentrifugoServer;
use PHPUnit\Framework\TestCase;

final class CentrifugoServerTest extends TestCase
{
    /** @var resource|null */
    private $process = null;

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $this->router !== null && @unlink($this->router);
    }

    /** @var string|null Archivo del enrutador falso, para borrarlo al terminar. */
    private ?string $router = null;

    /**
     * Levanta un Centrifugo de mentira con `php -S`.
     *
     * @param string $code Código del enrutador.
     * @return int Puerto.
     */
    private function fake(string $code): int
    {
        $this->router = sys_get_temp_dir() . '/ws-fake-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($this->router, $code);
        $port = random_int(20000, 40000);
        $this->process = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $this->router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
            usleep(100_000);
        }
        return $port;
    }

    /** Un Centrifugo de mentira: como el real, rechaza un cuerpo `[]` y exige la clave en `X-API-Key`. */
    public function testInfoSendsAnObjectBodyAndSumsTheConnectionsOfEveryNode(): void
    {
        $port = $this->fake(<<<'PHP'
<?php
$body = file_get_contents('php://input');
header('Content-Type: application/json');
if (($_SERVER['HTTP_X_API_KEY'] ?? '') !== 'clave-de-prueba-api' || $_SERVER['REQUEST_URI'] !== '/api/info' || $body !== '{}') {
    http_response_code(400);
    echo 'Bad Request';
    return;
}
echo json_encode(['result' => ['nodes' => [['num_clients' => 3], ['num_clients' => 4]]]]);
PHP);

        $this->assertSame(['nodes' => 2, 'clients' => 7], (new CentrifugoServer("http://127.0.0.1:{$port}", 'clave-de-prueba-api'))->info());
    }

    /** Un Centrifugo congelado acepta la conexión y no contesta: la comprobación de salud debe rendirse pronto. */
    public function testInfoGivesUpWithinItsOwnShortTimeoutOnAServerThatNeverAnswers(): void
    {
        $port = $this->fake("<?php\nsleep(3);\n");
        $started = microtime(true);

        try {
            (new CentrifugoServer("http://127.0.0.1:{$port}", 'clave-de-prueba-api'))->info(0.3);
            $this->fail('Expected ServerUnavailable');
        } catch (ServerUnavailable) {
            $this->assertLessThan(1.5, microtime(true) - $started, 'no debe esperar los 3 s generales');
        }
    }
    public function testItRefusesAClearTextRemoteUrlAndAWeakKey(): void
    {
        foreach (['http://centrifugo.example:8444', 'ftp://127.0.0.1', '127.0.0.1:8444', 'http://'] as $url) {
            try {
                new CentrifugoServer($url, 'clave-de-prueba-api');
                $this->fail("se aceptó {$url}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        new CentrifugoServer('http://127.0.0.1:8444', 'corta');
    }

    public function testItAcceptsLoopbackOverHttpAndAnyHostOverHttps(): void
    {
        foreach (['http://localhost:8444', 'http://127.0.0.1:8444', 'http://[::1]:8444', 'https://centrifugo.example'] as $url) {
            $this->assertInstanceOf(CentrifugoServer::class, new CentrifugoServer($url, 'clave-de-prueba-api'));
        }
    }
    public function testAnUnreachableServerThrowsWithoutLeakingTheKeyOrTheData(): void
    {
        $server = new CentrifugoServer('http://127.0.0.1:1', 'clave-secreta-api', 1);
        try {
            $server->publish('tenant:acme', ['dato' => 'sensible']);
            $this->fail('Expected ServerUnavailable');
        } catch (ServerUnavailable $e) {
            $this->assertStringNotContainsString('clave-secreta-api', $e->getMessage());
            $this->assertStringNotContainsString('sensible', $e->getMessage());
        }
    }
}
