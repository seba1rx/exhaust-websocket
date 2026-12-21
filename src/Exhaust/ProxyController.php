<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Exhaust;

use Exhaust\Exceptions\NotFoundHttpException;
use Exhaust\Response\Response;

/**
 * Rutas que llama Centrifugo. Sin sesión: la identidad sale del ticket firmado o de la conexión ya autenticada.
 * Lee el cuerpo con `json()`, no del payload: el payload convierte "12345678" en entero y rompería los ids.
 */
final class ProxyController
{
    /**
     * @return Response Respuesta de connect.
     */
    public function connect(): Response
    {
        return $this->answer('connect');
    }

    /**
     * @return Response Respuesta de refresh.
     */
    public function refresh(): Response
    {
        return $this->answer('refresh');
    }

    /**
     * @return Response Respuesta de rpc.
     */
    public function rpc(): Response
    {
        return $this->answer('rpc');
    }

    /**
     * @param string $action `connect`, `refresh` o `rpc`.
     * @return Response
     * @throws NotFoundHttpException si la acción no existe.
     */
    private function answer(string $action): Response
    {
        $reply = Websocket::services()->proxy->handle($action, app()->request->json());
        if ($reply === null) {
            throw new NotFoundHttpException('Not found');
        }
        return Response::json($reply)->header('Cache-Control', 'no-store');
    }
}
