<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Contracts;

use ExhaustWebsocket\Exceptions\ServerUnavailable;

/**
 * Cliente de la API de servidor de Centrifugo. La app depende de esta interfaz, no de Centrifugo.
 */
interface Server
{
    /**
     * @param string $channel Canal destino.
     * @param array<string, mixed> $data Contenido; para el navegador es dato del servidor, no del usuario.
     * @return void
     * @throws ServerUnavailable
     */
    public function publish(string $channel, array $data): void;

    /**
     * @param string $channel Canal cuya presencia se consulta.
     * @return array<string, array{tab: string, device: string}> id de conexión => datos de conexión.
     * @throws ServerUnavailable
     */
    public function presence(string $channel): array;

    /**
     * Corta todas las conexiones de un usuario.
     *
     * @param string $user Id global (`tenant.usuario`).
     * @param int $code Código de desconexión (4500-4999 es definitivo: el cliente no reconecta).
     * @param string $reason Motivo corto.
     * @return void
     * @throws ServerUnavailable
     */
    public function disconnect(string $user, int $code, string $reason): void;
}
