<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Support;

/** Reloj manual para pruebas: la hora solo avanza cuando se le indica. */
final class FixedClock implements Clock
{
    /**
     * @param int $now Hora inicial.
     */
    public function __construct(private int $now = 1_800_000_000)
    {
    }

    /** {@inheritDoc} */
    public function now(): int
    {
        return $this->now;
    }

    /**
     * Adelanta el reloj.
     *
     * @param int $seconds Segundos a avanzar.
     * @return void
     */
    public function advance(int $seconds): void
    {
        $this->now += $seconds;
    }
}
