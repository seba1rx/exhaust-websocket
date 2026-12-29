<?php

declare(strict_types=1);

defined('APP_ROOT') || define('APP_ROOT', __DIR__);

require_once dirname(__DIR__) . '/vendor/autoload.php';

include dirname(__DIR__) . '/vendor/seba1rx/exhaust/src/Exceptions/handler.php';

/**
 * @return \Exhaust\App El singleton de la app.
 */
function app(): \Exhaust\App
{
    return \Exhaust\App::getInstance();
}

$app = app();
$app->loadConfiguration(require APP_ROOT . '/config/config.php');
date_default_timezone_set('UTC');
\Exhaust\Exceptions\ErrorResponder::convertPhpErrors();

// El tenant sale de la sesión del usuario que entró, nunca del navegador.
\Exhaust\Tenancy\Tenant::resolveUsing(static fn (): ?string => $_SESSION['demo_tenant'] ?? null);

\ExhaustWebsocket\Exhaust\Websocket::use(\Demo\Support\Wiring::services());
\ExhaustWebsocket\Exhaust\Websocket::health();   // informativo: sin Centrifugo /ready sigue en 200
\Exhaust\Http\Pipeline::alias('auth', \Demo\Support\RequireAuth::class);

if (PHP_SAPI !== 'cli') {
    $app->init();
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    // Lo que llama Centrifugo no lleva cookie ni usa la sesión (la identidad sale del ticket firmado o de la conexión):
    // abrirla aquí crearía un archivo de sesión por cada `connect`, también con un ticket falso. `request.api_prefixes`
    // (config.php) lo decide con el análisis de ruta de exhaust, no con `parse_url` (que lee `//centrifugo/x` como host).
    if (\Exhaust\App::usesSession($app->request)) {
        $session = new \Exhaust\Session\ExhaustSessionAdmin(['sessionLifetime' => 1800, 'sameSite' => 'Strict']);
        $session->activateSession();
        $app->sessionManager = $session;
    }
}
