<?php

declare(strict_types=1);

/**
 * Proceso de apoyo de ConcurrentLoginTest: abre su propia conexión, espera la hora de salida y reclama la reserva.
 * Uso: php lease_worker.php <prefijo> <tenant> <usuario> <dispositivo> <hora de salida en microsegundos>
 * Imprime una línea JSON `{"version":N,"replaced":bool}`.
 */

use ExhaustWebsocket\Identity;
use ExhaustWebsocket\Pdo\PdoLeaseStore;

require __DIR__ . '/../../vendor/autoload.php';

[, $prefix, $tenant, $user, $device, $start] = $argv;
$pdo = new PDO(
    (string) getenv('EXHAUST_WEBSOCKET_TEST_DB_DSN'),
    getenv('EXHAUST_WEBSOCKET_TEST_DB_USER') ?: null,
    getenv('EXHAUST_WEBSOCKET_TEST_DB_PASSWORD') ?: null,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
$store = new PdoLeaseStore($pdo, $prefix);
while ((int) (microtime(true) * 1_000_000) < (int) $start) {
    usleep(200);
}
$lease = $store->claim(new Identity($tenant, $user), $device);
echo json_encode(['version' => $lease->version, 'replaced' => $lease->replaced]), "\n";
