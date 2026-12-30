<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use Exhaust\App;
use Exhaust\Response\Response;
use ExhaustWebsocket\Exhaust\Services;
use ExhaustWebsocket\Exhaust\Websocket;
use ExhaustWebsocket\Pdo\Schema;
use PHPUnit\Framework\TestCase;

/**
 * `Websocket::flushAfterResponse()` con el outbox real en MySQL/MariaDB: lo de una transacción que la petición dejó
 * abierta no se publica. Sin `EXHAUST_WEBSOCKET_TEST_DB_DSN` se salta: queda "no verificado".
 */
final class FlushAfterResponseTest extends TestCase
{
    private const PREFIX = 'wsf_';
    private \PDO $pdo;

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
        foreach ([...Schema::drop(self::PREFIX), ...Schema::create(self::PREFIX)] as $sql) {
            $this->pdo->exec($sql);
        }
    }

    protected function tearDown(): void
    {
        Websocket::reset();
        if (isset($this->pdo)) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            foreach (Schema::drop(self::PREFIX) as $sql) {
                $this->pdo->exec($sql);
            }
        }
    }

    /**
     * @param \PDO|\Closure(): \PDO $pdo
     */
    private function services(\PDO|\Closure $pdo): Services
    {
        // un puerto cerrado: Centrifugo "caído", lo que se intente publicar queda en la cola
        return Services::create([
            'centrifugo_url' => 'http://127.0.0.1:1',
            'api_key' => str_repeat('a', 16),
            'ticket_key' => str_repeat('t', 32),
            'proxy_secret' => str_repeat('p', 16),
            'table_prefix' => self::PREFIX,
        ], $pdo);
    }

    private function queued(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . self::PREFIX . 'outbox')->fetchColumn();
    }

    public function testAMessageOfATransactionLeftOpenIsRolledBackAndNeverPublished(): void
    {
        Websocket::use($this->services($this->pdo));
        Websocket::flushAfterResponse();
        $publisher = Websocket::services()->publisher;
        $publisher->publish('tenant:acme', ['type' => 'notice', 'text' => 'confirmado']);
        // un controlador que lanzó entre beginTransaction() y commit(): la transacción queda abierta
        $this->pdo->beginTransaction();
        $publisher->publish('tenant:acme', ['type' => 'notice', 'text' => 'revertido']);

        App::getInstance()->terminate(Response::json([]));

        $this->assertFalse($this->pdo->inTransaction());
        $texts = $this->pdo->query('SELECT payload FROM ' . self::PREFIX . 'outbox')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(1, $texts, 'lo confirmado sigue en cola (Centrifugo caído); lo revertido ya no existe');
        $this->assertStringContainsString('confirmado', $texts[0]);
    }

    public function testTheRollbackNeverOpensAConnectionThatNobodyUsed(): void
    {
        $opened = 0;
        $services = $this->services(function () use (&$opened): \PDO {
            $opened++;
            return $this->pdo;
        });
        $this->assertFalse(($services->rollBackOpenTransaction)());
        $this->assertSame(0, $opened);

        $services->publisher->publish('tenant:acme', ['type' => 'notice']);
        $this->assertSame(1, $opened);
        $this->pdo->beginTransaction();
        $services->publisher->publish('tenant:acme', ['type' => 'notice']);
        $this->assertTrue(($services->rollBackOpenTransaction)());
        $this->assertFalse(($services->rollBackOpenTransaction)());
        $this->assertSame(1, $this->queued());
    }
}
