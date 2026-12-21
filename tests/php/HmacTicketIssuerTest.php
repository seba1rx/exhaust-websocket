<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Support\FixedClock;
use ExhaustWebsocket\Ticket\HmacTicketIssuer;
use PHPUnit\Framework\TestCase;

final class HmacTicketIssuerTest extends TestCase
{
    private const KEY = 'una-clave-de-prueba-de-32-bytes-o-mas!!';
    private FixedClock $clock;
    private HmacTicketIssuer $issuer;

    protected function setUp(): void
    {
        $this->clock = new FixedClock();
        $this->issuer = new HmacTicketIssuer(self::KEY, 30, $this->clock);
    }

    public function testRoundTripKeepsEveryClaim(): void
    {
        $claims = $this->issuer->verify($this->issuer->issue(new Identity('acme', 'ana'), 'tab-12345', 'dev-12345', 3));
        $this->assertSame('acme.ana', $claims?->who->key());
        $this->assertSame(['tab-12345', 'dev-12345', 3], [$claims->tab, $claims->device, $claims->version]);
    }

    public function testEachTicketHasItsOwnId(): void
    {
        $who = new Identity('acme', 'ana');
        $a = $this->issuer->verify($this->issuer->issue($who, 'tab-12345', 'dev-12345', 0));
        $b = $this->issuer->verify($this->issuer->issue($who, 'tab-12345', 'dev-12345', 0));
        $this->assertNotSame($a?->id, $b?->id);
    }

    public function testExpiresAfterTtl(): void
    {
        $ticket = $this->issuer->issue(new Identity('acme', 'ana'), 'tab-12345', 'dev-12345', 0);
        $this->clock->advance(30);
        $this->assertNotNull($this->issuer->verify($ticket));
        $this->clock->advance(1);
        $this->assertNull($this->issuer->verify($ticket));
    }

    public function testChangingTheTenantInsideTheTicketBreaksTheSignature(): void
    {
        $ticket = $this->issuer->issue(new Identity('acme', 'ana'), 'tab-12345', 'dev-12345', 0);
        [$body, $mac] = explode('.', $ticket);
        $data = json_decode((string) base64_decode(strtr($body, '-_', '+/')), true);
        $data['tenant'] = 'globex';
        $forged = rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=') . '.' . $mac;
        $this->assertNull($this->issuer->verify($forged));
    }

    public function testATicketSignedWithAnotherKeyIsRejected(): void
    {
        $other = new HmacTicketIssuer(str_repeat('x', 32), 30, $this->clock);
        $this->assertNull($this->issuer->verify($other->issue(new Identity('acme', 'ana'), 'tab-12345', 'dev-12345', 0)));
    }

    public function testGarbageIsRejected(): void
    {
        foreach (['', 'abc', '.', 'a.b', '....'] as $garbage) {
            $this->assertNull($this->issuer->verify($garbage));
        }
    }

    public function testTabIdsThatCouldBreakChannelNamesAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->issuer->issue(new Identity('acme', 'ana'), 'tab.con.puntos', 'dev-12345', 0);
    }

    public function testShortKeyIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new HmacTicketIssuer('corta');
    }
}
