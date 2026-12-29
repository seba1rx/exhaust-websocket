# Mediciones sin procesar

Salida tal cual de las matrices de pruebas de 2026-12-29 (`bin/nginx-limits.sh`, `bin/restart-load.sh`); las tablas interpretadas están
en `docs/DESPLIEGUE.md` y en `PRUEBAS.md` (documento de trabajo, fuera de este repositorio). Una sola máquina compartida (WSL2, 8 núcleos),
MySQL en Docker Desktop: úsense como órdenes de magnitud.

| Archivo | Qué es | Validez |
|---|---|---|
| `nginx-usuarios-tras-una-ip.txt` | `SCENARIO=nat`: 100 y 300 usuarios de una sola IP, 5 configuraciones de límites, con `php -S` | válida |
| `fpm-capacidad.txt` | `SCENARIO=capacity`: `connect` válidos con 10/200/1.000 a la vez y 1–16 procesos, y el caso de dos pools | válida (con la carpeta de sesiones corregida) |
| `fpm-ataque-tickets-falsos.txt` | ataque de 3.000 conexiones falsas, con y sin límites, 2–16 procesos de php-fpm | **anterior a corregir el `php.ini`** (~1 % de errores fatales de sesión y un archivo de sesión por pedido); la conclusión (ningún 502/504) no depende de eso, las latencias sí |
| `fpm-300-usuarios-con-limites.txt`, `fpm-300-usuarios-sin-limites.txt` | reconexión de 300 usuarios tras una IP con php-fpm | **anteriores a la misma corrección**; no se repitieron |
| `fpm-5000-colapso-nginx.txt` | recuento de pedidos por ruta y estado de nginx en la corrida de 5.000 clientes con php-fpm, parada a los 12 min | válida: es el colapso (muchos 499) |

Las primeras tablas de capacidad (`fpm-cap.txt`, con el `php.ini` roto) se descartaron y no se guardan.
