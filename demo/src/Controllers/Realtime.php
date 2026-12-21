<?php

declare(strict_types=1);

namespace Demo\Controllers;

use Exhaust\Response\Response;
use ExhaustWebsocket\Channels;
use ExhaustWebsocket\Exceptions\ServerUnavailable;
use ExhaustWebsocket\Exhaust\Session;
use ExhaustWebsocket\Exhaust\Websocket;

/** Lo que la demo hace con el servidor websocket: aviso al tenant, tabs conectados y llamadas a un tab. */
final class Realtime
{
    /**
     * @return Response 503 `{error: websocket_unavailable}`.
     */
    private function unavailable(): Response
    {
        return Response::json(['error' => 'websocket_unavailable'], 503);
    }

    /**
     * Tabs conectados del usuario.
     *
     * @return Response `{tabs: [...]}`, o 503 si Centrifugo no responde.
     */
    public function tabs(): Response
    {
        try {
            $presence = Websocket::services()->server->presence(Channels::user(Session::identity()));
        } catch (ServerUnavailable) {
            return $this->unavailable();
        }
        return Response::json(['tabs' => array_values(array_unique(array_column($presence, 'tab')))]);
    }

    /**
     * Estado de los tabs del usuario según el registro del websocket (no llama a Centrifugo).
     *
     * @return Response `{healthy, tabs: {id: {state, lastSeen}}}`
     */
    public function registry(): Response
    {
        $liveness = Websocket::services()->liveness;
        $tabs = array_map(static fn (array $t): array => ['state' => $t['state']->value, 'lastSeen' => $t['lastSeen']], $liveness->tabsOf(Session::identity()));
        return Response::json(['healthy' => $liveness->healthy(), 'tabs' => $tabs === [] ? new \stdClass() : $tabs]);
    }

    /**
     * Aviso a todo el tenant del usuario. Se encola y se envía; si Centrifugo no responde queda para el reintento.
     *
     * @return Response 200 si se envió, 202 si quedó en cola.
     */
    public function notify(): Response
    {
        $text = app()->request->json()['text'] ?? '';
        $text = is_string($text) ? mb_substr($text, 0, 500) : '';
        $publisher = Websocket::services()->publisher;
        $publisher->publish(Channels::tenant(Session::identity()->tenant), ['type' => 'notice', 'text' => $text]);
        return $publisher->flush() > 0 ? Response::json(new \stdClass()) : Response::json(['queued' => true], 202);
    }

    /**
     * Llama a un tab del propio usuario y espera la respuesta (modo bloqueante).
     *
     * @return Response `{id, result}`; 404 si el tab no está conectado, 504 si no respondió a tiempo, 503 sin Centrifugo.
     */
    public function call(): Response
    {
        $body = app()->request->json();
        $calls = Websocket::services()->callService;
        try {
            $id = $calls->start(Session::identity(), is_string($body['tab'] ?? null) ? $body['tab'] : '', is_string($body['method'] ?? null) ? $body['method'] : '', $body['params'] ?? null);
        } catch (ServerUnavailable) {
            return $this->unavailable();
        }
        if ($id === null) {
            return Response::json(['error' => 'tab_not_connected'], 404);
        }
        $answer = $calls->await($id, Session::identity());
        return $answer === null ? Response::json(['id' => $id, 'error' => 'timeout'], 504) : Response::json(['id' => $id, 'result' => $answer['result']]);
    }

    /**
     * Igual que `call`, pero sin esperar: devuelve el id y la respuesta se pide después.
     *
     * @return Response 202 `{id}`.
     */
    public function callAsync(): Response
    {
        $body = app()->request->json();
        try {
            $id = Websocket::services()->callService->start(Session::identity(), is_string($body['tab'] ?? null) ? $body['tab'] : '', is_string($body['method'] ?? null) ? $body['method'] : '', $body['params'] ?? null);
        } catch (ServerUnavailable) {
            return $this->unavailable();
        }
        return $id === null ? Response::json(['error' => 'tab_not_connected'], 404) : Response::json(['id' => $id], 202);
    }

    /**
     * @param string $id Id devuelto por `callAsync`.
     * @return Response `{pending: true}` o `{result}`.
     */
    public function callResult(string $id): Response
    {
        $answer = Websocket::services()->callService->result($id, Session::identity());
        return Response::json($answer ?? ['pending' => true]);
    }
}
