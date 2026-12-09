<?php

declare(strict_types=1);

/** Rutas proxy de Centrifugo. El secreto ya se verificó en router.php. */

$body = input();
$refresh = (int) (getenv('WS_REFRESH_SECONDS') ?: 60);
$gone = ['disconnect' => ['code' => SESSION_REPLACED, 'reason' => 'session_replaced']];

if ($path === '/centrifugo/connect') {
    $claims = readTicket((string) ($body['data']['ticket'] ?? ''));
    if ($claims === null) {
        reply($gone);
    }
    ['user' => $user, 'tab' => $tab, 'device' => $device, 'ver' => $version] = $claims;
    reply(['result' => [
        'user' => $user,
        'expire_at' => time() + $refresh,
        'info' => ['tab' => $tab, 'device' => $device],
        'meta' => ['tab' => $tab, 'ver' => $version],
        // el equivalente al realm: el navegador no elige canales
        'channels' => ['tenant:' . tenantOf($user), "user:{$user}", "tab:{$user}.{$tab}"],
    ]]);
}

$user = (string) ($body['user'] ?? '');
$meta = $body['meta'] ?? [];

// Segunda barrera además de la desconexión por API: una conexión vieja no se renueva ni opera.
if (($meta['ver'] ?? null) !== leaseVersion($user)) {
    reply($path === '/centrifugo/refresh' ? ['result' => ['expired' => true]] : $gone);
}

if ($path === '/centrifugo/refresh') {
    reply(['result' => ['expire_at' => time() + $refresh]]);
}

if ($path === '/centrifugo/rpc') {
    $data = $body['data'] ?? [];
    switch ($body['method'] ?? '') {
        case 'tenant.data':
            // ignora a propósito cualquier tenant que venga en $data
            reply(['result' => ['data' => ['tenant' => tenantOf($user), 'data' => TENANT_DATA[tenantOf($user)] ?? null]]]);

        case 'call.reply':
            $accepted = state(static function (array &$d) use ($data, $user, $body): bool {
                $id = (string) ($data['id'] ?? '');
                $call = $d['calls'][$id] ?? null;
                // misma persona, misma conexión, una sola vez y dentro del plazo
                if ($call === null || $call['user'] !== $user || $call['client'] !== ($body['client'] ?? null)
                    || array_key_exists('result', $call) || $call['exp'] < time()) {
                    return false;
                }
                $d['calls'][$id]['result'] = $data['result'] ?? null;
                return true;
            });
            reply($accepted ? ['result' => ['data' => ['ok' => true]]] : ['error' => ['code' => 403, 'message' => 'call_rejected']]);

        default:
            reply(['error' => ['code' => 404, 'message' => 'method_not_found']]);
    }
}

reply(['error' => 'not_found'], 404);
