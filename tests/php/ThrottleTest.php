<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use ExhaustWebsocket\Exhaust\Throttle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Argumentos del alias `ws.throttle:<máximo>,<segundos>,<ámbito>`: llegan como texto y no pueden desactivar el límite. */
final class ThrottleTest extends TestCase
{
    public function testItAcceptsTheTextArgumentsAnAliasPasses(): void
    {
        $this->assertInstanceOf(Throttle::class, new Throttle('60', '60', 'proxy'));
        $this->assertInstanceOf(Throttle::class, new Throttle(1, 1));
    }

    /** @return array<string, array{0: int|string, 1: int|string, 2: string}> */
    public static function invalid(): array
    {
        return [
            'máximo cero (sin límite)' => [0, 60, 'session'],
            'ventana cero' => [60, 0, 'session'],
            'negativo' => ['-1', '60', 'session'],
            'no numérico' => ['mucho', '60', 'session'],
            'decimal' => ['1.5', '60', 'session'],
            'vacío' => ['', '60', 'session'],
            'ámbito desconocido' => [60, 60, 'ip'],
        ];
    }

    #[DataProvider('invalid')]
    public function testItRefusesValuesThatWouldSwitchTheLimitOffOrBreakIt(int|string $max, int|string $window, string $scope): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Throttle($max, $window, $scope);
    }
}
