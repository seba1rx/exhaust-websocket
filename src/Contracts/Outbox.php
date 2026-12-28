<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Contracts;

use ExhaustWebsocket\Outbox\OutboxMessage;

/**
 * Cola de publicaciones pendientes. Si comparte la conexión de base de datos de la app, un mensaje agregado dentro de
 * una transacción solo existe si esa transacción se confirma (outbox transaccional): no se avisa de lo que no ocurrió.
 */
interface Outbox
{
    /**
     * @param string $channel Canal destino.
     * @param array<string, mixed> $data Contenido.
     * @param int $now Hora actual (el mensaje queda disponible de inmediato).
     * @return void
     */
    public function add(string $channel, array $data, int $now): void;

    /**
     * Toma mensajes vencidos para enviarlos. Cada uno queda oculto `$hold` segundos: si quien lo tomó muere sin
     * confirmarlo, vuelve a estar disponible. Atómico por mensaje: dos workers no toman el mismo.
     *
     * @param int $limit Máximo de mensajes.
     * @param int $now Hora actual.
     * @param int $hold Segundos que queda reservado.
     * @return list<OutboxMessage> Con `attempts` ya incrementado.
     */
    public function reserve(int $limit, int $now, int $hold): array;

    /**
     * @param int $id Mensaje enviado, o descartado tras agotar los intentos.
     * @return void
     */
    public function done(int $id): void;

    /**
     * @param int $id Mensaje que falló.
     * @param int $at Segundo Unix desde el que se reintenta.
     * @return void
     */
    public function retryAt(int $id, int $at): void;

    /**
     * Estado de la cola, para métricas. Sin contenido de mensajes ni canales.
     *
     * @param int $now Hora actual.
     * @return array{pending: int, due: int, retrying: int, overdue_seconds: int} Mensajes en la cola; los ya vencidos
     *         (pendientes de enviar); los que ya se intentaron alguna vez; y cuánto lleva esperando el más antiguo de los
     *         vencidos (0 si no hay).
     */
    public function stats(int $now): array;
}
