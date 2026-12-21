<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Contracts;

use ExhaustWebsocket\Identity;

/** Llamadas pendientes del servidor al navegador, a la espera de su única respuesta. */
interface CallStore
{
    /**
     * @param string $id Id de la llamada (no adivinable).
     * @param Identity $who Usuario al que se llama.
     * @param string $client Id de la conexión llamada: solo ella puede responder.
     * @param int $expiresAt Segundo Unix hasta el que se acepta la respuesta.
     * @return void
     */
    public function create(string $id, Identity $who, string $client, int $expiresAt): void;

    /**
     * Guarda la respuesta si es la conexión y el usuario llamados, es la primera y no venció. Atómico.
     *
     * @param string $id Id de la llamada.
     * @param Identity $who Usuario que responde.
     * @param string $client Conexión que responde.
     * @param mixed $result Respuesta del navegador: dato no confiable.
     * @param int $now Hora actual.
     * @return bool false si se rechaza por cualquier motivo.
     */
    public function reply(string $id, Identity $who, string $client, mixed $result, int $now): bool;

    /**
     * @param string $id Id de la llamada.
     * @param Identity $who Usuario que la pide: solo ve las llamadas que hizo a sus propios tabs.
     * @return array{result: mixed}|null null mientras no haya respuesta, si la llamada no existe o es de otro usuario.
     */
    public function result(string $id, Identity $who): ?array;

    /**
     * Borra las llamadas vencidas hace más de `$before` segundos.
     *
     * @param int $before Segundo Unix: se borra lo que venció antes.
     * @return void
     */
    public function purge(int $before): void;
}
