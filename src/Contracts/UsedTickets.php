<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Contracts;

/** Registro de los tickets de conexión ya usados: cada uno vale una sola vez. */
interface UsedTickets
{
    /**
     * Marca el ticket como usado. Es atómico: si dos conexiones lo presentan a la vez, solo una lo consigue.
     *
     * @param string $id Id único del ticket (`jti`).
     * @param int $expiresAt Segundo Unix en que el ticket vence; después el registro ya no necesita recordarlo.
     * @return bool true si es la primera vez que se usa; false si ya se había usado.
     */
    public function consume(string $id, int $expiresAt): bool;

    /**
     * @param int $now Segundo Unix actual.
     * @return int Registros borrados: los de tickets que ya vencieron.
     */
    public function purge(int $now): int;
}
