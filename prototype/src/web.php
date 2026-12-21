<?php

declare(strict_types=1);

/** Rutas que usa el navegador. */

if ($method === 'GET' && $path === '/me') {
    reply(['user' => currentUser()]);
}

if ($method === 'GET' && $path === '/tabs') {
    $user = currentUser();
    try {
        reply(['tabs' => array_keys(tabsOf($user))]);
    } catch (RuntimeException) {
        websocketUnavailable();
    }
}

if ($method !== 'POST') {
    reply(['error' => 'not_found'], 404);
}

$body = input();

if ($path === '/login') {
    $user = userId($body['tenant'] ?? null, $body['name'] ?? null);
    if ($user === null) {
        reply(['error' => 'invalid_id'], 422);
    }
    $device = (string) ($body['device'] ?? '');
    if (($body['password'] ?? null) !== (USERS[$user] ?? false) || !preg_match('/^[a-zA-Z0-9-]{8,64}$/', $device)) {
        reply(['error' => 'credentials'], 401);
    }
    // otro dispositivo toma el relevo: sube la versión y se expulsa al anterior
    [$version, $replaced] = state(static function (array &$d) use ($user, $device): array {
        $lease = $d['leases'][$user] ?? ['version' => 0, 'device' => null];
        $replaced = $lease['device'] !== null && $lease['device'] !== $device;
        $version = $lease['version'] + ($replaced ? 1 : 0);
        $d['leases'][$user] = ['version' => $version, 'device' => $device];
        return [$version, $replaced];
    });
    if ($replaced) {
        centrifugoQuiet('disconnect', ['user' => $user, 'disconnect' => ['code' => SESSION_REPLACED, 'reason' => 'session_replaced']]);
    }
    session_save_path(VAR_DIR . '/sessions');
    session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Strict', 'use_strict_mode' => true]);
    session_regenerate_id(true);
    $_SESSION = ['user' => $user, 'ver' => $version, 'device' => $device];
    reply(['user' => $user, 'replaced' => $replaced]);
}

$user = currentUser();

if ($path === '/logout') {
    state(static function (array &$d) use ($user): void {
        $d['leases'][$user] = ['version' => ($d['leases'][$user]['version'] ?? 0) + 1, 'device' => null];
    });
    centrifugoQuiet('disconnect', ['user' => $user, 'disconnect' => ['code' => SESSION_REPLACED, 'reason' => 'logout']]);
    reply([]);
}

if ($path === '/ticket') {
    $tab = (string) ($body['tab'] ?? '');
    if (!preg_match('/^[a-zA-Z0-9-]{8,64}$/', $tab)) {
        reply(['error' => 'tab'], 422);
    }
    reply(['ticket' => signTicket([
        'user' => $user,
        'tab' => $tab,
        'device' => $_SESSION['device'],
        'ver' => $_SESSION['ver'],
        'exp' => time() + TICKET_TTL,
    ])]);
}

if ($path === '/notify') {
    if (centrifugoQuiet('publish', ['channel' => 'tenant:' . tenantOf($user), 'data' => ['type' => 'notice', 'text' => (string) ($body['text'] ?? '')]]) === null) {
        websocketUnavailable();
    }
    reply([]);
}

// Llamada servidor -> navegador con respuesta: Centrifugo no la trae, se construye aquí.
if ($path === '/call') {
    $tab = (string) ($body['tab'] ?? '');
    try {
        $client = tabsOf($user)[$tab] ?? null;
    } catch (RuntimeException) {
        websocketUnavailable();
    }
    if ($client === null) {
        reply(['error' => 'tab_not_connected'], 404);
    }
    $id = bin2hex(random_bytes(16));
    state(static function (array &$d) use ($id, $user, $client): void {
        $d['calls'] = array_filter($d['calls'], static fn (array $c): bool => $c['exp'] >= time() - 60);
        $d['calls'][$id] = ['user' => $user, 'client' => $client, 'exp' => time() + CALL_TTL];
    });
    $published = centrifugoQuiet('publish', ['channel' => "tab:{$user}.{$tab}", 'data' => [
        'type' => 'call', 'id' => $id, 'method' => (string) ($body['method'] ?? ''), 'params' => $body['params'] ?? null,
    ]]);
    if ($published === null) {
        websocketUnavailable();
    }

    $deadline = microtime(true) + CALL_TTL;
    do {
        usleep(50_000);
        $call = state(static fn (array &$d): array => $d['calls'][$id]);
        if (array_key_exists('result', $call)) {
            reply(['id' => $id, 'result' => $call['result']]);
        }
    } while (microtime(true) < $deadline);
    reply(['id' => $id, 'error' => 'timeout'], 504);
}

reply(['error' => 'not_found'], 404);
