<?php

declare(strict_types=1);

/**
 * Prototipo: la parte PHP. En el package estas piezas serán clases sobre exhaust
 * (sesión, Tenant, CredentialVersion, base de datos) en vez de archivos.
 */

define('VAR_DIR', getenv('WS_VAR_DIR') ?: __DIR__ . '/../../var');

/** Usuarios de demostración: el id es global (tenant.usuario). */
const USERS = ['acme.ana' => 'demo', 'acme.beto' => 'demo', 'globex.carla' => 'demo'];

/** Dato propio de cada tenant, para comprobar que nunca se cruza. */
const TENANT_DATA = ['acme' => 'ventas de ACME: 100', 'globex' => 'ventas de GLOBEX: 999'];

const TICKET_TTL = 30;
const CALL_TTL = 5;

/** Código de desconexión definitivo: el cliente oficial no reconecta con 4500-4999. */
const SESSION_REPLACED = 4501;

function secrets(): array
{
    static $secrets = null;
    return $secrets ??= json_decode((string) file_get_contents(VAR_DIR . '/secrets.json'), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * Estado compartido entre los workers de PHP, bajo un lock exclusivo.
 *
 * @param callable(array&): mixed $fn
 */
function state(callable $fn): mixed
{
    $handle = fopen(VAR_DIR . '/state.json', 'c+');
    flock($handle, LOCK_EX);
    try {
        $data = json_decode((string) stream_get_contents($handle), true) ?: ['leases' => [], 'calls' => []];
        $result = $fn($data);
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode($data));
        return $result;
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/** Versión vigente de las credenciales del usuario; sube al cambiar de dispositivo o salir. */
function leaseVersion(string $user): int
{
    return state(static fn (array &$d): int => $d['leases'][$user]['version'] ?? 0);
}

function signTicket(array $claims): string
{
    $body = rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=');
    return $body . '.' . hash_hmac('sha256', $body, secrets()['ticket_key']);
}

/** Claims del ticket, o null si la firma, el plazo o la versión no valen. */
function readTicket(string $ticket): ?array
{
    [$body, $mac] = explode('.', $ticket, 2) + [1 => ''];
    if (!hash_equals(hash_hmac('sha256', $body, secrets()['ticket_key']), $mac)) {
        return null;
    }
    $claims = json_decode((string) base64_decode(strtr($body, '-_', '+/')), true);
    if (!is_array($claims) || $claims['exp'] < time() || $claims['ver'] !== leaseVersion($claims['user'])) {
        return null;
    }
    return $claims;
}

/** Llama a la API de servidor de Centrifugo (puerto interno). */
function centrifugo(string $method, array $params): array
{
    $curl = curl_init('http://127.0.0.1:' . (getenv('WS_INTERNAL_PORT') ?: '8444') . '/api/' . $method);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($params),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-API-Key: ' . secrets()['api_key']],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 3,
    ]);
    $body = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $reply = is_string($body) ? json_decode($body, true) : null;
    if ($status !== 200 || !is_array($reply) || isset($reply['error'])) {
        throw new RuntimeException("Centrifugo {$method} falló ({$status})");
    }
    return $reply['result'] ?? [];
}

/**
 * Igual que centrifugo(), pero un fallo no corta la petición: se registra (sin datos) y devuelve null.
 * Para lo que PHP ya dejó resuelto por su cuenta (R4): la versión de la credencial invalida al dispositivo viejo.
 */
function centrifugoQuiet(string $method, array $params): ?array
{
    try {
        return centrifugo($method, $params);
    } catch (RuntimeException $e) {
        error_log('websocket: ' . $e->getMessage());
        return null;
    }
}

/** Responde 503 controlado cuando la operación necesita a Centrifugo y este no responde. */
function websocketUnavailable(): never
{
    reply(['error' => 'websocket_unavailable'], 503);
}

/**
 * Id global del usuario: `tenant.nombre`. El punto separa, así que ninguna de las dos partes puede contenerlo
 * (con altas dinámicas, `a.b`+`c` y `a`+`b.c` darían el mismo id, el mismo lease y los mismos canales).
 *
 * @param mixed $tenant Valor recibido del navegador.
 * @param mixed $name Valor recibido del navegador.
 * @return string|null El id, o null si alguna parte no es una cadena de letras, números, `_` o `-`.
 */
function userId(mixed $tenant, mixed $name): ?string
{
    $valid = static fn (mixed $part): bool => is_string($part) && preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $part) === 1;
    return $valid($tenant) && $valid($name) ? "{$tenant}.{$name}" : null;
}

/** El tenant sale del id autenticado, nunca de lo que mande el navegador. */
function tenantOf(string $user): string
{
    return explode('.', $user, 2)[0];
}

/** Tabs conectados del usuario: id de tab => id de conexión. */
function tabsOf(string $user): array
{
    $tabs = [];
    foreach (centrifugo('presence', ['channel' => "user:{$user}"])['presence'] ?? [] as $client => $info) {
        $tabs[$info['conn_info']['tab'] ?? '?'] = $client;
    }
    return $tabs;
}

function reply(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data === [] ? new stdClass() : $data);
    exit;
}

function input(): array
{
    // exigir JSON obliga a un preflight CORS a cualquier otro origen
    if (!str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
        reply(['error' => 'content_type'], 415);
    }
    return json_decode((string) file_get_contents('php://input'), true) ?: [];
}

/** Usuario de la sesión HTTP, o 401 si sus credenciales fueron reemplazadas. */
function currentUser(): string
{
    session_save_path(VAR_DIR . '/sessions');
    session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Strict', 'read_and_close' => true]);
    $user = $_SESSION['user'] ?? null;
    if ($user === null) {
        reply(['error' => 'unauthenticated'], 401);
    }
    if ($_SESSION['ver'] !== leaseVersion($user)) {
        reply(['error' => 'session_replaced'], 401);
    }
    return $user;
}
