<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Tabs;

/** Lo que el servidor puede afirmar de un tab. No distingue «cerrado» de «suspendido»: nadie puede. */
enum TabState: string
{
    /** Renovó su conexión hace poco: está vivo. */
    case Connected = 'connected';
    /** Dejó de renovar hace menos del plazo de gracia: cerrado o suspendido, sus datos se conservan. */
    case Disconnected = 'disconnected';
    /** Lleva más del plazo de gracia sin renovar: sus datos ya pueden borrarse. */
    case Expired = 'expired';
    /** El websocket nunca lo vio (o el registro ya lo limpió). */
    case Unknown = 'unknown';
}
