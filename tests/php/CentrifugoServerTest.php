<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use ExhaustWebsocket\Exceptions\ServerUnavailable;
use ExhaustWebsocket\Server\CentrifugoServer;
use PHPUnit\Framework\TestCase;

final class CentrifugoServerTest extends TestCase
{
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
