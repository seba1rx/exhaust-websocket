<?php

declare(strict_types=1);

namespace Demo\Support;

use ExhaustWebsocket\Exhaust\Services;
use ExhaustWebsocket\Proxy\RpcContext;
use ExhaustWebsocket\Proxy\RpcRegistry;

/** Arma los servicios del package para la demo con lo que dejan `bin/setup.php` y las variables de entorno. */
final class Wiring
{
    /** Usuarios de demostración: tenant => usuario => contraseña. */
    public const USERS = ['acme' => ['ana' => 'demo', 'beto' => 'demo'], 'globex' => ['carla' => 'demo', 'dora' => 'demo']];

    /**
     * Contraseña de un usuario de la demo, o null si no existe. Con `WS_DEMO_LOAD_USERS=<n>` existen además `load.u0` a
     * `load.u<n-1>`: solo para las pruebas de carga (cada cliente necesita su propia sesión). No es para producción.
     *
     * @param string $tenant Tenant.
     * @param string $user Usuario.
     * @return string|null
     */
    public static function password(string $tenant, string $user): ?string
    {
        $extra = (int) getenv('WS_DEMO_LOAD_USERS');
        if ($extra > 0 && $tenant === 'load' && preg_match('/^u(\d{1,6})$/', $user, $m) === 1 && (int) $m[1] < $extra) {
            return 'demo';
        }
        return self::USERS[$tenant][$user] ?? null;
    }

    /** Dato propio de cada tenant, para comprobar que nunca se cruza. */
    private const TENANT_DATA = ['acme' => 'ventas de ACME: 100', 'globex' => 'ventas de GLOBEX: 999'];

    /** Conexión de la petición: la misma para la app y para el outbox del package. */
    private static ?\PDO $pdo = null;

    /**
     * Una sola conexión por petición, compartida con los almacenes del package (`services()`): así el aviso entra en
     * la misma transacción que el dato que anuncia, y una transacción revertida se lleva también el aviso.
     *
     * @return \PDO Conexión a la base de la demo (variables `WS_DB_DSN`, `WS_DB_USER`, `WS_DB_PASSWORD`).
     */
    public static function pdo(): \PDO
    {
        $dsn = getenv('WS_DB_DSN') ?: throw new \RuntimeException('Set WS_DB_DSN (and WS_DB_USER, WS_DB_PASSWORD) for the demo database');
        return self::$pdo ??= new \PDO($dsn, getenv('WS_DB_USER') ?: null, getenv('WS_DB_PASSWORD') ?: null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    /**
     * @return Services
     */
    public static function services(): Services
    {
        $var = getenv('WS_VAR_DIR') ?: dirname(__DIR__, 3) . '/var';
        $secrets = json_decode((string) file_get_contents($var . '/secrets.json'), true, flags: JSON_THROW_ON_ERROR);

        $rpc = (new RpcRegistry())->register(
            'tenant.data',
            // ignora a propósito cualquier tenant que venga en los datos: el contexto sale de la conexión
            static fn (RpcContext $c, array $data): array => ['tenant' => $c->who->tenant, 'data' => self::TENANT_DATA[$c->who->tenant] ?? null],
        );
        return Services::create([
            'centrifugo_url' => 'http://127.0.0.1:' . (getenv('WS_INTERNAL_PORT') ?: '8444'),
            'api_key' => $secrets['api_key'],
            'ticket_key' => $secrets['ticket_key'],
            'proxy_secret' => $secrets['proxy_secret'],
            'refresh_seconds' => (int) (getenv('WS_REFRESH_SECONDS') ?: 60),
            'tab_grace_seconds' => (int) (getenv('WS_TAB_GRACE_SECONDS') ?: 3600),
        ], static fn (): \PDO => self::pdo(), $rpc);
    }
}
