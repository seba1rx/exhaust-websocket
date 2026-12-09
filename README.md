# engeen_ws — prototipo

Prueba de que Centrifugo cubre aislamiento por tenant, pub/sub, RPC en ambos sentidos, un dispositivo por credencial y
seguimiento de tabs, con PHP atendiendo por petición. **No es código de producción** (usuarios fijos, estado en
archivos, certificado autofirmado).

## Requisitos
Linux x86_64, PHP 8.4 (curl, openssl), Node 22+, `openssl` y `curl`.

## Correr
```bash
npm ci
bin/start.sh          # descarga Centrifugo la primera vez
```
1. Abre `https://localhost:8443` y acepta el certificado (si no, el navegador bloquea el `wss`).
2. Abre `http://localhost:8090` (usar `localhost`, no `127.0.0.1`: es el origen permitido). Contraseña: `demo`.
3. Para el segundo dispositivo, usa una ventana privada u otro navegador.

## Probar
```bash
npx playwright install chromium   # la primera vez
npx playwright test               # 14 pruebas, puertos 8190/8543/8544
bin/load.sh 1000 20               # conexiones y mensajes; puertos 8290/8643/8644
```

## Cómo funciona
1. El navegador entra por HTTP y pide un ticket (firmado, 30 s) para su tab.
2. Abre el `wss` enviando el ticket. Centrifugo pregunta a PHP (`/centrifugo/connect`), que lo valida y **decide los
   canales**: `tenant:<t>`, `user:<t.u>` y `tab:<t.u>.<tab>`.
3. PHP publica por la API interna (puerto 8444, solo loopback).
4. Los RPC del navegador llegan a `/centrifugo/rpc` con la identidad ya verificada.
5. Llamada PHP → navegador: PHP publica `{type: "call", id}` en el canal del tab y espera un RPC `call.reply` de esa
   misma conexión.
6. Otro dispositivo sube la versión de las credenciales: HTTP responde 401 y Centrifugo desconecta con el código 4501
   (el cliente no reconecta).

| Archivo | Qué hace |
|---|---|
| `bin/setup.php` | secretos, certificado y `centrifugo.json` en `var/` |
| `prototype/router.php` | enrutador; exige el secreto en `/centrifugo/*` |
| `prototype/src/web.php` | rutas del navegador |
| `prototype/src/proxy.php` | rutas que llama Centrifugo |
| `prototype/public/app.js` | cliente |
