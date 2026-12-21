<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Support;

/** Hora real del sistema. */
final class SystemClock implements Clock
{
    /** {@inheritDoc} */
    public function now(): int
    {
        return time();
    }
}
