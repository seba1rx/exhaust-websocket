<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tests;

use ExhaustWebsocket\Engeen\Push;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** El aviso para el puente con engeen.js solo admite toast, log y texto, con valores acotados. */
final class PushTest extends TestCase
{
    public function testItBuildsTheShapeTheBridgeExpects(): void
    {
        $push = Push::new()->toast('success', 'Listo', 5000)->log('info', 'x', 'detalle')->text('estado', 'Terminado');
        $this->assertSame([
            'type' => 'engeen',
            'commands' => [
                'toast' => ['success' => ['title' => 'Listo', 'duration' => 5000]],
                'log' => ['info' => ['text' => 'x', 'details' => 'detalle']],
                'html' => ['estado' => 'Terminado'],
            ],
        ], $push->toArray());
    }

    public function testItIsImmutable(): void
    {
        $base = Push::new()->toast('info', 'a');
        $base->toast('error', 'b');
        $this->assertSame(['info'], array_keys($base->toArray()['commands']['toast']));
    }

    public function testHtmlIsNotEscapedHereBecauseTheBridgeTreatsTextAsText(): void
    {
        $text = '<img src=x onerror=alert(1)>';
        $this->assertSame($text, Push::new()->text('estado', $text)->toArray()['commands']['html']['estado']);
    }

    /** @return array<string, array{0: \Closure(): mixed}> */
    public static function invalid(): array
    {
        return [
            'toast de un tipo desconocido' => [static fn () => Push::new()->toast('fatal', 'x')],
            'toast sin texto' => [static fn () => Push::new()->toast('info', '')],
            'toast demasiado largo' => [static fn () => Push::new()->toast('info', str_repeat('a', Push::MAX_TEXT + 1))],
            'toast muy corto' => [static fn () => Push::new()->toast('info', 'x', 10)],
            'toast eterno' => [static fn () => Push::new()->toast('info', 'x', 60000)],
            'log de un tipo desconocido' => [static fn () => Push::new()->log('fatal', 'x')],
            'log con detalle vacío' => [static fn () => Push::new()->log('info', 'x', '')],
            'emojis que pasan de 2.000 unidades UTF-16' => [static fn () => Push::new()->toast('info', str_repeat('😀', 1001))],
            'más de 20 elementos' => [static function () { $p = Push::new(); for ($i = 0; $i < 21; $i++) { $p = $p->text("el{$i}", 'x'); } }],
            'id con espacios' => [static fn () => Push::new()->text('a b', 'x')],
            'id con comillas' => [static fn () => Push::new()->text('a"onload=', 'x')],
            'id vacío' => [static fn () => Push::new()->text('', 'x')],
            'aviso vacío' => [static fn () => Push::new()->toArray()],
        ];
    }

    /** @param \Closure(): mixed $build */
    #[DataProvider('invalid')]
    public function testItRefusesWhatTheBridgeWouldDrop(\Closure $build): void
    {
        $this->expectException(\Exception::class);
        $build();
    }
}
