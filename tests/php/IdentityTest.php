<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use ExhaustWebsocket\Exceptions\InvalidIdentity;
use ExhaustWebsocket\Identity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IdentityTest extends TestCase
{
    public function testKeyJoinsTenantAndUser(): void
    {
        $this->assertSame('acme.ana', (new Identity('acme', 'ana'))->key());
    }

    /** @return iterable<string, array{mixed, mixed}> */
    public static function invalidParts(): iterable
    {
        yield 'dot in tenant' => ['a.b', 'c'];
        yield 'dot in user' => ['a', 'b.c'];
        yield 'colon' => ['a:b', 'c'];
        yield 'empty tenant' => ['', 'c'];
        yield 'empty user' => ['a', ''];
        yield 'array' => [['a'], 'c'];
        yield 'null' => [null, null];
        yield 'too long' => [str_repeat('a', 65), 'c'];
        yield 'space' => ['a b', 'c'];
    }

    #[DataProvider('invalidParts')]
    public function testTryFromRejectsAmbiguousOrInvalidParts(mixed $tenant, mixed $user): void
    {
        $this->assertNull(Identity::tryFrom($tenant, $user));
    }

    public function testConstructorThrowsOnInvalidParts(): void
    {
        $this->expectException(InvalidIdentity::class);
        new Identity('a.b', 'c');
    }

    public function testNumericIdsAreAccepted(): void
    {
        $this->assertSame('7.42', Identity::tryFrom(7, 42)?->key());
    }

    public function testTwoDifferentPairsNeverShareAKey(): void
    {
        $this->assertNull(Identity::tryFrom('a.b', 'c'));
        $this->assertNotSame((new Identity('a', 'bc'))->key(), (new Identity('ab', 'c'))->key());
    }

    public function testFromKeyNeedsExactlyOneDot(): void
    {
        $this->assertSame('acme', Identity::fromKey('acme.ana')?->tenant);
        $this->assertNull(Identity::fromKey('acme'));
        $this->assertNull(Identity::fromKey('a.b.c'));
        $this->assertNull(Identity::fromKey(''));
    }
}
