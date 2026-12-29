<?php

declare(strict_types=1);

/**
 * Endpoint que llama Centrifugo: POST /centrifugo/connect, /centrifugo/refresh y /centrifugo/rpc.
 * No debe abrir sesión ni pedir cookie: la identidad sale del ticket firmado.
 *
 * @param array<string, object|string> $ws Servicios de `websocketServices()`.
 * @param string $action `connect`, `refresh` o `rpc` (el último tramo de la ruta).
 * @param string|null $secret Valor de la cabecera `X-Proxy-Secret`.
 * @param string $rawBody Cuerpo de la petición.
 * @return array{0: int, 1: string} Estado HTTP y cuerpo JSON.
 */
function handleCentrifugo(array $ws, string $action, ?string $secret, string $rawBody): array
{
    // sin este secreto cualquiera podría hacerse pasar por cualquier usuario
    if ($secret === null || !hash_equals($ws['proxySecret'], $secret)) {
        return [403, '{"error":"forbidden"}'];
    }
    $body = json_decode($rawBody, true);
    $reply = is_array($body) ? $ws['proxy']->handle($action, $body) : null;
    return $reply === null ? [404, '{"error":"not_found"}'] : [200, json_encode($reply, JSON_THROW_ON_ERROR)];
}
