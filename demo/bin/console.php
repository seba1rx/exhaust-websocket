<?php

declare(strict_types=1);

/**
 * Consola de la demo con el `Kernel` de exhaust: `php demo/bin/console.php websocket:maintain` (o `schedule:run`, que es
 * lo que un cron ejecutaría cada minuto). Usa las mismas variables `WS_*` que el servidor de la demo.
 */

require dirname(__DIR__) . '/bootstrap.php';

$kernel = (new Exhaust\Console\Kernel('demo'))
    ->add(new ExhaustWebsocket\Exhaust\MaintainCommand())
    ->add(new ExhaustWebsocket\Exhaust\TableCommand())
    ->add(new ExhaustWebsocket\Exhaust\ConfigCommand())
    ->add(new ExhaustWebsocket\Exhaust\MetricsCommand())
    ->add(new Exhaust\Console\Commands\ScheduleRunCommand())
    ->schedule(ExhaustWebsocket\Exhaust\Websocket::schedule(...));
exit($kernel->run($argv));
