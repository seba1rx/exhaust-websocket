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
        $parts = parse_url($baseUrl);
        $scheme = $parts['scheme'] ?? '';
        $host = trim($parts['host'] ?? '', '[]');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new \InvalidArgumentException('The Centrifugo API url must be http(s)://host:port.');
        }
        // la clave de la API viaja en cada llamada: sin TLS solo se acepta hacia esta misma máquina
        if ($scheme === 'http' && !in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            throw new \InvalidArgumentException('The Centrifugo API key would travel in clear text: use https or a loopback host.');
        }
        if (strlen($apiKey) < 16) {
            throw new \InvalidArgumentException('The Centrifugo API key must have at least 16 characters.');
        }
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
    public function info(float $timeout = 3.0): array
    {
        $nodes = $this->call('info', [], $timeout)['nodes'] ?? [];
        return ['nodes' => count($nodes), 'clients' => (int) array_sum(array_map(static fn (array $n): int => (int) ($n['num_clients'] ?? 0), $nodes))];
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
    private function call(string $method, array $params, ?float $timeout = null): array
    {
        $curl = curl_init(rtrim($this->baseUrl, '/') . '/api/' . $method);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            // `[]` es una lista y Centrifugo la rechaza (400): un cuerpo vacío debe ser el objeto `{}`
            CURLOPT_POSTFIELDS => json_encode($params === [] ? new \stdClass() : $params),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-API-Key: ' . $this->apiKey],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => (int) (min(1.0, $timeout ?? 1.0) * 1000),
            CURLOPT_TIMEOUT_MS => (int) (($timeout ?? $this->timeout) * 1000),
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
