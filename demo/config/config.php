<?php

declare(strict_types=1);

/** Configuración mínima de la app de demostración: sin plantillas (headless) y sin Eloquent. */
return [
    'debug' => ['frontend' => false, 'backend' => false, 'database' => false],
    'exception' => ['show_detail' => false, 'show_trace' => false, 'dialog' => ['title' => '{reason}', 'text' => null]],
    'routing' => ['check_ambiguity' => true],
    'session' => ['sessionLifetime' => 1800, 'secure' => null, 'sameSite' => 'Strict', 'default_mode' => 'write'],
    'request' => ['csrf' => false, 'trusted_proxies' => [], 'api_prefixes' => ['centrifugo'], 'ignore' => [], 'text_fields' => [], 'legacy_null_as_empty_string' => false],
    'maintenance' => ['retry_after' => null],
    'access' => ['validate_remote_request_address' => false, 'allowed_remote_request_addresses' => ['0.0.0.0']],
    'headless' => true,
    'template_engine' => ['use' => 'twig', 'configuration' => ['pathToCompilation' => '/storage/templates_compile/', 'pathToCache' => '/storage/templates_cache/']],
    'health' => ['enabled' => true, 'live_path' => '/health', 'ready_path' => '/ready'],
    'DB' => ['use' => 'development', 'environment' => ['development' => [], 'production' => []]],
    'website' => ['app_url' => 'localhost', 'app_info' => ['language' => 'es', 'title' => 'ExhaustWebsocket demo']],
    'mailing' => ['use_mailing' => false],
    'jwt' => ['uses_token' => false],
    'constants' => [],
    'websocket' => [],
];
