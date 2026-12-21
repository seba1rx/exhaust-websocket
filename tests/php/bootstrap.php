<?php

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

// exhaust deja `app()` a cargo de la app que lo consume
if (!function_exists('app')) {
    function app(): Exhaust\App
    {
        return Exhaust\App::getInstance();
    }
}
