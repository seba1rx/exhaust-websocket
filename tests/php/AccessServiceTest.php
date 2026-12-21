<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use ExhaustWebsocket\Access\AccessService;
use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Lease\InMemoryLeaseStore;
use ExhaustWebsocket\Proxy\ProxyHandler;
use PHPUnit\Framework\TestCase;

final class AccessServiceTest extends TestCase
{
    private FakeServer $server;
    private AccessService $access;
    private Identity $ana;

    protected function setUp(): void
    {
        $this->server = new FakeServer();
        $this->access = new AccessService(new InMemoryLeaseStore(), $this->server);
        $this->ana = new Identity('acme', 'ana');
    }

    public function testSecondDeviceReplacesTheFirstAndDisconnectsIt(): void
    {
        $first = $this->access->login($this->ana, 'device-aaaa');
        $second = $this->access->login($this->ana, 'device-bbbb');
        $this->assertFalse($first->replaced);
        $this->assertTrue($second->replaced);
        $this->assertSame([['acme.ana', ProxyHandler::SESSION_REPLACED, 'session_replaced']], $this->server->disconnected);
        $this->assertFalse($this->access->isCurrent($this->ana, $first->version));
        $this->assertTrue($this->access->isCurrent($this->ana, $second->version));
    }

    public function testSameDeviceLoggingInAgainReplacesNobody(): void
    {
        $this->access->login($this->ana, 'device-aaaa');
        $again = $this->access->login($this->ana, 'device-aaaa');
        $this->assertFalse($again->replaced);
        $this->assertSame([], $this->server->disconnected);
    }

    public function testUsersWithTheSameNameInOtherTenantsDoNotEvictEachOther(): void
    {
        $acme = $this->access->login(new Identity('acme', 'ana'), 'device-aaaa');
        $this->access->login(new Identity('globex', 'ana'), 'device-bbbb');
        $this->assertTrue($this->access->isCurrent(new Identity('acme', 'ana'), $acme->version));
    }

    public function testLoginWorksAndStillLocksOutTheOldDeviceWhenCentrifugoIsDown(): void
    {
        $first = $this->access->login($this->ana, 'device-aaaa');
        $this->server->down = true;
        $second = $this->access->login($this->ana, 'device-bbbb');
        $this->assertTrue($second->replaced);
        $this->assertFalse($this->access->isCurrent($this->ana, $first->version));
    }

    public function testLogoutWorksWhenCentrifugoIsDownAndInvalidatesTheSession(): void
    {
        $lease = $this->access->login($this->ana, 'device-aaaa');
        $this->server->down = true;
        $this->access->logout($this->ana);
        $this->assertFalse($this->access->isCurrent($this->ana, $lease->version));
    }
    public function testALogoutFromAReplacedSessionDoesNotEvictTheCurrentDevice(): void
    {
        $old = $this->access->login($this->ana, 'device-aaaa');
        $current = $this->access->login($this->ana, 'device-bbbb');
        $this->server->disconnected = [];

        $this->access->logout($this->ana, $old->version);

        $this->assertTrue($this->access->isCurrent($this->ana, $current->version));
        $this->assertSame([], $this->server->disconnected);
    }

    public function testALogoutFromTheCurrentSessionStillWorks(): void
    {
        $current = $this->access->login($this->ana, 'device-aaaa');
        $this->access->logout($this->ana, $current->version);
        $this->assertFalse($this->access->isCurrent($this->ana, $current->version));
        $this->assertCount(1, $this->server->disconnected);
    }
}
