<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Support;

/** Fuente de la hora, inyectable para probar plazos (ticket de 30 s, gracia de 1 hora) sin esperar. */
interface Clock
{
    /**
     * @return int Segundos desde la época Unix.
     */
    public function now(): int;
}
