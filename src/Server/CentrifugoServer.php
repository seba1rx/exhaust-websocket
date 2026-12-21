<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Server;

use ExhaustWebsocket\Contracts\Server;
use ExhaustWebsocket\Exceptions\ServerUnavailable;

/** API de servidor de Centrifugo por HTTP (puerto interno, nunca publicado). */
final class CentrifugoServer implements Server
{
    /**
     * @param string $baseUrl Url de la API interna, p. ej. `http://127.0.0.1:8444`.
     * @param string $apiKey Clave de la API.
     * @param int $timeout Segundos máximos por llamada: un Centrifugo lento no debe colgar una petición HTTP.
     */
    public function __construct(
        private readonly string $baseUrl,
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly int $timeout = 3,
    ) {
    }

    /** {@inheritDoc} */
    public function publish(string $channel, array $data): void
    {
        $this->call('publish', ['channel' => $channel, 'data' => $data]);
    }

    /** {@inheritDoc} */
    public function presence(string $channel): array
    {
        $presence = [];
        foreach ($this->call('presence', ['channel' => $channel])['presence'] ?? [] as $client => $info) {
            $presence[(string) $client] = [
                'tab' => (string) ($info['conn_info']['tab'] ?? ''),
                'device' => (string) ($info['conn_info']['device'] ?? ''),
            ];
        }
        return $presence;
    }

    /** {@inheritDoc} */
    public function disconnect(string $user, int $code, string $reason): void
    {
        $this->call('disconnect', ['user' => $user, 'disconnect' => ['code' => $code, 'reason' => $reason]]);
    }

    /**
     * @param string $method Método de la API.
     * @param array<string, mixed> $params Parámetros.
     * @return array<string, mixed> El `result` de la respuesta.
     * @throws ServerUnavailable en cualquier fallo; el mensaje no incluye parámetros.
     */
    private function call(string $method, array $params): array
    {
        $curl = curl_init(rtrim($this->baseUrl, '/') . '/api/' . $method);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($params),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-API-Key: ' . $this->apiKey],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_TIMEOUT => $this->timeout,
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $reply = is_string($body) ? json_decode($body, true) : null;
        if ($status !== 200 || !is_array($reply) || isset($reply['error'])) {
            throw new ServerUnavailable("Centrifugo {$method} failed (HTTP {$status})");
        }
        return $reply['result'] ?? [];
    }
}
