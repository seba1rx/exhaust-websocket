<?php

declare(strict_types=1);

namespace Demo\Controllers;

use Demo\Support\Wiring;
use Exhaust\Exceptions\UnprocessableEntityHttpException;
use Exhaust\Response\Response;
use ExhaustWebsocket\Channels;
use ExhaustWebsocket\Engeen\Push;
use ExhaustWebsocket\Exceptions\ServerUnavailable;
use ExhaustWebsocket\Exhaust\Session;
use ExhaustWebsocket\Exhaust\Websocket;

/** Lo que la demo hace con el servidor websocket: aviso al tenant, tabs conectados y llamadas a un tab. */
final class Realtime
{
    /** Avisos que se conservan por tenant. */
    private const KEEP_NOTICES = 100;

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
        $tenant = Session::identity()->tenant;
        $pdo = Wiring::pdo();
        $pdo->prepare('INSERT INTO demo_notices (tenant, text) VALUES (?, ?)')->execute([$tenant, $text]);
        $this->pruneNotices($pdo, $tenant);
        $publisher = Websocket::services()->publisher;
        $publisher->publish(Channels::tenant($tenant), ['type' => 'notice', 'id' => (int) $pdo->lastInsertId(), 'text' => $text]);
        return $publisher->flush() > 0 ? Response::json(new \stdClass()) : Response::json(['queued' => true], 202);
    }

    /**
     * Como `notify`, en la forma recomendada con exhaust ≥ 1.10: guarda el aviso y lo encola en una transacción, y no
     * llama a `flush()`; lo publica `Websocket::flushAfterResponse()` después de responder. Con `fail: true` lanza
     * entre el encolado y el commit (la transacción queda abierta): el aviso no debe publicarse nunca.
     *
     * @return Response 202 `{queued: true}`.
     * @throws UnprocessableEntityHttpException con `fail: true`.
     */
    public function notifyAfterResponse(): Response
    {
        $body = app()->request->json();
        $text = is_string($body['text'] ?? null) ? mb_substr($body['text'], 0, 500) : '';
        $tenant = Session::identity()->tenant;
        $pdo = Wiring::pdo();
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO demo_notices (tenant, text) VALUES (?, ?)')->execute([$tenant, $text]);
        Websocket::services()->publisher->publish(Channels::tenant($tenant), ['type' => 'notice', 'id' => (int) $pdo->lastInsertId(), 'text' => $text]);
        if (($body['fail'] ?? false) === true) {
            throw new UnprocessableEntityHttpException([], 'Simulated failure before commit');
        }
        $pdo->commit();
        $this->pruneNotices($pdo, $tenant);
        return Response::json(['queued' => true], 202);
    }

    /**
     * Manda un aviso engeen (toast, línea de consola y texto en la página) a todos los tabs del propio usuario. Los
     * textos llegan del navegador y se publican tal cual: es el puente quien los trata como texto.
     *
     * @return Response 200 si se envió, 202 si quedó en cola, 422 si un texto no es válido.
     */
    public function push(): Response
    {
        $body = app()->request->json();
        $text = static fn (string $key): string => is_string($body[$key] ?? null) ? $body[$key] : '';
        try {
            $push = Push::new()->toast('info', $text('toast'))->log('info', $text('log'))->text('push-target', $text('html'));
        } catch (\InvalidArgumentException) {
            return Response::json(['error' => 'invalid_push'], 422);
        }
        $publisher = Websocket::services()->publisher;
        $publisher->publish(Channels::user(Session::identity()), $push->toArray());
        return $publisher->flush() > 0 ? Response::json(new \stdClass()) : Response::json(['queued' => true], 202);
    }

    /**
     * Conserva solo los últimos `KEEP_NOTICES` avisos del tenant: la tabla no crece sin límite aunque nadie la limpie.
     *
     * @param \PDO $pdo Conexión de la demo.
     * @param string $tenant Tenant de la sesión.
     * @return void
     */
    private function pruneNotices(\PDO $pdo, string $tenant): void
    {
        $pdo->prepare(
            'DELETE FROM demo_notices WHERE tenant = ? AND id < (SELECT id FROM (SELECT id FROM demo_notices WHERE tenant = ? ORDER BY id DESC LIMIT 1 OFFSET ' . (self::KEEP_NOTICES - 1) . ') AS cutoff)',
        )->execute([$tenant, $tenant]);
    }

    /**
     * Estado que el cliente pide tras reconectar: los últimos avisos de SU tenant (sale de la sesión, no del navegador).
     *
     * @return Response `{notices: [{id, text}]}`, del más antiguo al más nuevo.
     */
    public function notices(): Response
    {
        $select = Wiring::pdo()->prepare('SELECT id, text FROM demo_notices WHERE tenant = ? ORDER BY id DESC LIMIT 20');
        $select->execute([Session::identity()->tenant]);
        $rows = array_reverse($select->fetchAll(\PDO::FETCH_ASSOC));
        return Response::json(['notices' => array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'text' => $r['text']], $rows)]);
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
