<?php

declare(strict_types=1);

/**
 * Mantenimiento: ejecútelo cada minuto (cron o un temporizador de systemd).
 * Entrega la cola de publicación (lo que falló mientras Centrifugo estaba caído) y borra lo vencido.
 * Sin esto, los mensajes pendientes no se reintentan y las tablas crecen.
 *
 *   * * * * *  php /ruta/a/maintain.php
 */

require __DIR__ . '/bootstrap.php';

// `$cfg` y `$pdo` los arma su app igual que para el resto de los endpoints
// $ws = websocketServices($cfg, $pdo);
// $ws['housekeeping']->run();
