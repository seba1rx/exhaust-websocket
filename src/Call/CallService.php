<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Call;

use ExhaustWebsocket\Channels;
use ExhaustWebsocket\Contracts\CallStore;
use ExhaustWebsocket\Contracts\Server;
use ExhaustWebsocket\Exceptions\ServerUnavailable;
use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Support\Clock;
use ExhaustWebsocket\Support\SystemClock;

/**
 * Llamada del servidor a un tab con respuesta. Centrifugo no la trae: se arma con un canal por tab y un id de
 * llamada. Responde solo la conexión llamada, una vez y dentro del plazo; la respuesta es un dato no confiable.
 *
 * Dos modos: `start()` + `result()` (asíncrono, no ocupa un worker de PHP) o `call()` (bloquea hasta la respuesta).
 */
final class CallService
{
    /** @var \Closure(int): void */
    private readonly \Closure $sleep;

    /**
     * @param Server $server Para buscar la conexión del tab y publicar la llamada.
     * @param CallStore $calls Llamadas pendientes.
     * @param int $ttl Segundos de plazo para responder.
     * @param Clock $clock Fuente de la hora.
     * @param (callable(int): void)|null $sleep Espera en microsegundos entre consultas (inyectable en pruebas).
     */
    public function __construct(
        private readonly Server $server,
        private readonly CallStore $calls,
        private readonly int $ttl = 5,
        private readonly Clock $clock = new SystemClock(),
        ?callable $sleep = null,
    ) {
        $this->sleep = $sleep !== null ? \Closure::fromCallable($sleep) : static function (int $us): void {
            usleep($us);
        };
    }

    /**
     * Pide al tab que ejecute un método registrado en el navegador.
     *
     * @param Identity $who Usuario dueño del tab (sale de la sesión, nunca del pedido).
     * @param string $tab Id del tab.
     * @param string $method Método del navegador (lista cerrada en el cliente).
     * @param mixed $params Parámetros.
     * @return string|null Id de la llamada, o null si el tab no está conectado.
     * @throws ServerUnavailable si Centrifugo no responde.
     */
    public function start(Identity $who, string $tab, string $method, mixed $params = null): ?string
    {
        $client = null;
        foreach ($this->server->presence(Channels::user($who)) as $id => $info) {
            if ($info['tab'] === $tab) {
                $client = $id;
            }
        }
        if ($client === null) {
            return null;
        }
        $id = bin2hex(random_bytes(16));
        $this->calls->create($id, $who, $client, $this->clock->now() + $this->ttl);
        $this->server->publish(Channels::tab($who, $tab), ['type' => 'call', 'id' => $id, 'method' => $method, 'params' => $params]);
        return $id;
    }

    /**
     * @param string $id Id devuelto por start().
     * @param Identity $who Usuario de la sesión: no puede leer la llamada de otro.
     * @return array{result: mixed}|null null mientras no haya respuesta.
     */
    public function result(string $id, Identity $who): ?array
    {
        return $this->calls->result($id, $who);
    }

    /**
     * Modo bloqueante: espera la respuesta hasta el plazo.
     *
     * @param string $id Id devuelto por start().
     * @param Identity $who Usuario que llamó.
     * @return array{result: mixed}|null null si venció el plazo sin respuesta.
     */
    public function await(string $id, Identity $who): ?array
    {
        $deadline = $this->clock->now() + $this->ttl;
        do {
            $result = $this->calls->result($id, $who);
            if ($result !== null) {
                return $result;
            }
            ($this->sleep)(50_000);
        } while ($this->clock->now() < $deadline);
        return $this->calls->result($id, $who);
    }
}
