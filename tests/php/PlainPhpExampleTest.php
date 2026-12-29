<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use ExhaustWebsocket\Pdo\Schema;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/docs/examples/plain-php/bootstrap.php';
require_once dirname(__DIR__, 2) . '/docs/examples/plain-php/centrifugo.php';
require_once dirname(__DIR__, 2) . '/docs/examples/plain-php/app.php';

/** El ejemplo sin framework de `docs/examples/plain-php/` funciona de punta a punta (contra MySQL real). */
final class PlainPhpExampleTest extends TestCase
{
    private \PDO $pdo;
    /** @var array<string, object|string> */
    private array $ws;

    protected function setUp(): void
    {
        $dsn = getenv('EXHAUST_WEBSOCKET_TEST_DB_DSN');
        if ($dsn === false || $dsn === '') {
            $this->markTestSkipped('Set EXHAUST_WEBSOCKET_TEST_DB_DSN/_USER/_PASSWORD to run the MySQL tests');
        }
        require_once __DIR__ . '/../../demo/bin/dsn.php';
        if (!in_array(dsnDatabase($dsn), ['exhaust_websocket_test', 'engeen_test'], true)) {
            $this->markTestSkipped('Only the exhaust_websocket_test or engeen_test databases are allowed');
        }
        $this->pdo = new \PDO($dsn, getenv('EXHAUST_WEBSOCKET_TEST_DB_USER') ?: null, getenv('EXHAUST_WEBSOCKET_TEST_DB_PASSWORD') ?: null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        foreach (Schema::drop('ex_') as $sql) {
            $this->pdo->exec($sql);
        }
        foreach (Schema::create('ex_') as $sql) {
            $this->pdo->exec($sql);
        }
        $this->ws = \websocketServices([
            'api_key' => str_repeat('a', 20), 'ticket_key' => str_repeat('k', 32), 'proxy_secret' => str_repeat('p', 20), 'prefix' => 'ex_',
        ], $this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            foreach (Schema::drop('ex_') as $sql) {
                $this->pdo->exec($sql);
            }
        }
    }

    public function testLoginTicketAndConnectGiveTheServerAssignedChannels(): void
    {
        $version = \websocketLogin($this->ws, 'acme', 'ana', 'device-0001');
        [$status, $body] = \websocketTicket($this->ws, 'acme', 'ana', 'device-0001', $version, 'tab-00001');
        $this->assertSame(200, $status);
        $connect = json_encode(['data' => ['ticket' => $body['ticket']]], JSON_THROW_ON_ERROR);

        [$code, $json] = \handleCentrifugo($this->ws, 'connect', str_repeat('p', 20), $connect);
        $this->assertSame(200, $code);
        $this->assertSame(['tenant:acme', 'user:acme.ana', 'tab:acme.ana.tab-00001'], json_decode($json, true)['result']['channels']);

        // el mismo ticket no abre otra conexión
        [, $replay] = \handleCentrifugo($this->ws, 'connect', str_repeat('p', 20), $connect);
        $this->assertSame('ticket_reused', json_decode($replay, true)['error']['message']);
    }

    public function testHousekeepingRunsWithoutCentrifugoAndTheQueuedMessageSurvives(): void
    {
        // Centrifugo no está en 8444: publicar solo encola y el mantenimiento no falla
        $this->ws['publisher']->publish(\ExhaustWebsocket\Channels::tenant('acme'), ['type' => 'notice', 'text' => 'hola']);
        $this->assertSame(['sent' => 0, 'tabsPurged' => 0], $this->ws['housekeeping']->run());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ex_outbox')->fetchColumn());
    }

    public function testTheEndpointRefusesAWrongSecretAndTheReplacedDeviceLosesItsTickets(): void
    {
        $version = \websocketLogin($this->ws, 'acme', 'ana', 'device-0001');
        $this->assertSame(403, \handleCentrifugo($this->ws, 'connect', 'wrong', '{}')[0]);
        $this->assertSame(404, \handleCentrifugo($this->ws, 'nope', str_repeat('p', 20), '{}')[0]);

        \websocketLogin($this->ws, 'acme', 'ana', 'device-0002');
        $this->assertSame(401, \websocketTicket($this->ws, 'acme', 'ana', 'device-0001', $version, 'tab-00001')[0]);
    }
}
