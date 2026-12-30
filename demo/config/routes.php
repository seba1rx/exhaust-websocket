<?php

declare(strict_types=1);

use Demo\Controllers\Auth;
use Demo\Controllers\Realtime;
use Demo\Controllers\Tabs;
use Exhaust\Routing\Route;
use ExhaustWebsocket\Exhaust\Routes;

$routes = new Route();
$credentials = 'credentials:ExhaustWebsocket\Exhaust\CredentialVersionResolver';

$routes->post('/login', [Auth::class, 'login'])->api()->name('login')->noStore();
$routes->post('/logout', [Auth::class, 'logout'])->api()->name('logout')->middleware(['auth', 'csrf'])->noStore();
$routes->get('/me', [Auth::class, 'me'])->api()->name('me')->middleware([$credentials, 'auth'])->noStore();
$routes->get('/tabs', [Realtime::class, 'tabs'])->api()->name('tabs')->middleware([$credentials, 'auth'])->noStore();
$routes->get('/tabs/registry', [Realtime::class, 'registry'])->api()->name('tabs.registry')->middleware([$credentials, 'auth'])->noStore();
$routes->get('/notices', [Realtime::class, 'notices'])->api()->name('notices')->middleware([$credentials, 'auth'])->noStore();
$routes->post('/notify', [Realtime::class, 'notify'])->api()->name('notify')->middleware([$credentials, 'auth', 'csrf', 'ws.throttle:300,60,session'])->noStore();
$routes->post('/notify-after', [Realtime::class, 'notifyAfterResponse'])->api()->name('notify.after')->middleware([$credentials, 'auth', 'csrf', 'ws.throttle:300,60,session'])->noStore();
$routes->post('/push', [Realtime::class, 'push'])->api()->name('push')->middleware([$credentials, 'auth', 'csrf', 'ws.throttle:300,60,session'])->noStore();
$routes->post('/call', [Realtime::class, 'call'])->api()->name('call')->middleware([$credentials, 'auth', 'csrf', 'ws.throttle:120,60,session'])->noStore();
$routes->post('/call-async', [Realtime::class, 'callAsync'])->api()->name('call.async')->middleware([$credentials, 'auth', 'csrf', 'ws.throttle:120,60,session'])->noStore();
$routes->get('/call-async/{id}', [Realtime::class, 'callResult'])->api()->name('call.result')->middleware([$credentials, 'auth'])->noStore();

// endpoints del cliente de tabmanager sobre la sesión de exhaust (sin usuario también: tabmanager funciona para invitados)
$routes->post('/tm/new-tab', [Tabs::class, 'newTab'])->api()->name('tm.new')->noStore();
$routes->post('/tm/heartbeat', [Tabs::class, 'heartbeat'])->api()->name('tm.heartbeat')->noStore();
$routes->post('/tm/tab-close', [Tabs::class, 'close'])->api()->name('tm.close')->noStore();
$routes->get('/tm/tab-status', [Tabs::class, 'status'])->api()->name('tm.status')->noStore();
$routes->get('/tm/tabs', [Tabs::class, 'index'])->api()->name('tm.tabs')->middleware([$credentials, 'auth'])->noStore();

// /centrifugo/connect|refresh|rpc y /websocket/ticket
// WS_TICKET_LIMIT: solo para pruebas de carga (por defecto, el del package)
Routes::register($routes, ['csrf', $credentials], getenv('WS_TICKET_LIMIT') ? ['ticket' => [(int) getenv('WS_TICKET_LIMIT'), 60]] : []);

return $routes->all();
