<?php

declare(strict_types=1);

/**
 * Prepara la base de la demo. Uso: `php demo/bin/db.php migrate|reset|bump <tenant.usuario>|backdate-tab <tenant.usuario> <tab> [segundos]|count-notices <tenant>`
 * Solo acepta las bases `exhaust_websocket_test` y `engeen_test`: `migrate` y `reset` borran datos.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$dsn = getenv('WS_DB_DSN') ?: exit("Set WS_DB_DSN, WS_DB_USER and WS_DB_PASSWORD\n");
require __DIR__ . '/dsn.php';
if (!in_array(dsnDatabase($dsn), ['exhaust_websocket_test', 'engeen_test'], true)) {
    exit("Only the exhaust_websocket_test or engeen_test databases are allowed\n");
}
$pdo = new PDO($dsn, getenv('WS_DB_USER') ?: null, getenv('WS_DB_PASSWORD') ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

switch ($argv[1] ?? '') {
    case 'migrate':
        foreach (ExhaustWebsocket\Pdo\Schema::create() as $sql) {
            $pdo->exec($sql);
        }
        // estado propio de la demo: lo que se recupera por HTTP tras una reconexión
        $pdo->exec('CREATE TABLE IF NOT EXISTS demo_notices (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant VARCHAR(64) NOT NULL, text VARCHAR(500) NOT NULL, KEY by_tenant (tenant, id)) ENGINE=InnoDB');
        break;
    case 'reset':
        foreach (['leases', 'calls', 'outbox', 'tabs', 'used_tickets'] as $table) {
            $pdo->exec("TRUNCATE TABLE ws_{$table}");
        }
        $pdo->exec('TRUNCATE TABLE demo_notices');
        break;
    case 'bump':
        // sube la versión sin llamar a Centrifugo: simula que la desconexión por API falló
        $pdo->prepare('INSERT INTO ws_leases (user_key, version, device) VALUES (?, 9, ?) ON DUPLICATE KEY UPDATE version = 9, device = VALUES(device)')
            ->execute([$argv[2] ?? exit("Missing user\n"), 'otro-dispositivo']);
        break;
    case 'backdate-tab':
        // el registro deja de ver renovaciones de ese tab (como si Centrifugo hubiera dejado de renovar su conexión)
        $pdo->prepare('UPDATE ws_tabs SET last_seen = last_seen - ? WHERE user_key = ? AND tab = ?')
            ->execute([(int) ($argv[4] ?? 3600), $argv[2] ?? exit("Missing user\n"), $argv[3] ?? exit("Missing tab\n")]);
        break;
    case 'count-notices':
        $count = $pdo->prepare('SELECT COUNT(*) FROM demo_notices WHERE tenant = ?');
        $count->execute([$argv[2] ?? exit("Missing tenant\n")]);
        echo $count->fetchColumn(), "\n";
        break;
    default:
        exit("Usage: db.php migrate|reset|bump <tenant.user>|backdate-tab <tenant.user> <tab> [seconds]|count-notices <tenant>\n");
}
