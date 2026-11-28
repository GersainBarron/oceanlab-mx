# OceanLab MX · Decisiones de arquitectura

Formato breve: contexto, decisión y consecuencias. Una decisión nueva no borra la anterior; la marca como reemplazada.

## ADR-001 · Backend en PHP dentro de `public/` (reemplaza la versión Node del mismo día)

**Contexto.** El primer intento usó el adaptador `@astrojs/node`, porque hPanel describe el sitio como «aplicación Node.js». La vista previa de Hostinger del PR #1 mostró lo contrario: Hostinger compila el proyecto y publica `dist/` como archivos estáticos. Con el adaptador, la portada daba 403 y las páginas 404, y `dist/server/entry.mjs` quedaba descargable. Una sonda en la misma vista previa confirmó PHP 8.3.37 con `pdo_mysql`, `mysqli`, `curl`, `allow_url_fopen`, 360 s de ejecución y 2 GB de memoria.
**Decisión.** Sitio 100 % estático, como antes. El backend es PHP sin dependencias (PDO + cURL) en `public/api/oceanlab/`, que Astro copia a `dist/`. La biblioteca (`lib/`) se bloquea con `.htaccess` y sus archivos solo definen clases. Las credenciales van en `oceanlab-config.php` fuera de la carpeta pública.
**Consecuencias.** No cambia nada en la configuración de compilación de hPanel. Es la arquitectura que pedía la especificación original. No se debe volver a agregar el adaptador de Node.

## ADR-002 · La ingestión la dispara el cron de hPanel

**Decisión.** Sin procesos permanentes. El cron ejecuta `php …/api/oceanlab/cron.php current|forecast` (CLI, sin exponer nada por HTTP). La alternativa es `POST /api/oceanlab/cron.php?job=…` con `Authorization: Bearer <cron_token>`: responde 404 sin token válido (no revela la ruta), exige un token de 24 caracteres o más y lo compara con `hash_equals`.

## ADR-003 · Contrato de datos y clasificación

Cada registro normalizado lleva fuente, estación, variable, hora de validez UTC, hora de ingestión, valor canónico, valor y unidad originales, método de transformación, clase (`MODEL_ANALYSIS`, `FORECAST`, …), bandera de calidad y celda del modelo que respondió. Los datos de Open-Meteo **nunca** se etiquetan `OBSERVED`, porque son salidas de modelos. Un valor más viejo que `stale_after_minutes` se sirve como `HISTORICAL` con disponibilidad `STALE`. Un valor faltante se sirve como `UNAVAILABLE` con `value: null`, nunca con un número de relleno.

## ADR-004 · Un conector por familia de API, con fases explícitas

`lib/OpenMeteo.php` implementa construcción de URL, `parse`, `validate` y `normalize`; `fetch` vive en `lib/Http.php`. `persist` y `reportStatus` son comunes en `lib/Ingest.php` y `lib/Repository.php`. Una nueva fuente (NDBC) agrega su conector y su entrada en `catalog.json` sin tocar la API ni la página.

## ADR-005 · Resiliencia

- Timeout de 15 s, 2 reintentos con backoff exponencial (1 s, 2 s) solo para red, timeout, 429 y 5xx.
- Lista de hosts permitidos y solo HTTPS (anti-SSRF); redirecciones prohibidas; límite de 2 MB por respuesta.
- Cada fuente se procesa por separado: una caída no detiene a la otra.
- `GET_LOCK` de MySQL impide ejecuciones simultáneas del mismo trabajo.
- Intervalo mínimo por fuente (14 min para `current`, 350 min para `forecast`) para no descargar datos repetidos; Open-Meteo no envía `ETag`.
- Inserciones en transacción con clave única: repetir una ejecución no duplica datos.
- Eventos de calidad deduplicados por clave y cerrados automáticamente al recuperarse la fuente.
- Caché `latest.json` escrita de forma atómica; la API la usa si MySQL no responde.

## ADR-006 · Índices

- `observations`: clave única `(station_id, source_id, variable_id, observed_at)` para deduplicar; `(station_id, variable_id, observed_at)` para series por variable (comprobado con `EXPLAIN` en MariaDB 10.11 sobre 86 000 filas: `key = ix_obs_station_var_time`, `Using index condition`); `(station_id, observed_at)` para el estado de una estación; `(source_id, ingested_at)` para auditoría por fuente.
- `forecasts`: clave única `(station_id, source_id, variable_id, issued_at, valid_at)`; `(station_id, variable_id, valid_at)` para consultas por estación.

## ADR-007 · Fechas

Todo se guarda en UTC (`DATETIME`, PHP con `date_default_timezone_set('UTC')` y la sesión MySQL con `time_zone = '+00:00'`; Open-Meteo se pide con `timezone=GMT` y se rechaza cualquier respuesta con `utc_offset_seconds ≠ 0`). La página muestra cada estación en su zona horaria.

## ADR-008 · Pronósticos: hora de emisión y retención

Open-Meteo no informa la hora de la corrida del modelo. `issued_at` se registra como la hora de obtención truncada a la hora, y así se documenta: es la hora en que OceanLab conoció el pronóstico, no la de la corrida. De cada corrida nueva se guardan todas las horas; de las corridas anteriores solo los horizontes 1, 3, 6, 12, 24, 48 y 72 h, suficientes para evaluar después el pronóstico contra lo ocurrido.

## ADR-009 · Crecimiento de la base de datos (medido)

Tamaño medido en MariaDB 10.11 con índices: 244 B por observación y 307 B por pronóstico.
- Observaciones: 5 estaciones × 18 variables × 96 por día = 8 640 filas/día ≈ 3.2 M/año ≈ **0.77 GB/año**.
- Pronósticos tras el adelgazamiento: unas 2 520 filas/día de corridas antiguas + la corrida vigente ≈ 0.9 M/año ≈ **0.28 GB/año**.
Con 10 estaciones (Fase 2) las observaciones se duplican: 17 280 filas/día. El mantenimiento diario (ADR-015) reduce a horario el detalle de más de 90 días, así que en régimen estable la tabla queda en ≈ 90 × 17 280 + 4 320 filas/día después: ≈ 0.38 GB los primeros 90 días y ≈ 0.38 GB/año a partir de ahí. Pendiente: confirmar el límite de tamaño de base de datos del plan.

## ADR-010 · Pruebas sin dependencias nuevas

Las pruebas son un script PHP (`tests/run.php`) sin PHPUnit ni Composer, porque Hostinger no necesita nada instalado y el repositorio no usa Composer. Las de integración corren contra MySQL/MariaDB real con fixtures de respuestas reales de Open-Meteo.

## ADR-011 · Catálogo único en JSON

`public/api/oceanlab/lib/catalog.json` lo leen el backend PHP y la página Astro (importación en tiempo de compilación). Así las estaciones y variables de la página nunca se desalinean de la API.

## ADR-012 · Mapa en SVG propio, sin mosaicos externos (Fase 2)

El mapa es un SVG generado una vez con `tools/gen-map.mjs` a partir de Natural Earth 1:50m (dominio público, paquete `world-atlas`) en proyección Mercator con `d3-geo`. El resultado (`src/components/oceanlab/mexico-map.json`, 23 KB) se versiona; las dependencias del generador no se agregan al sitio.
- Motivo: sin servidores de mosaicos de terceros (sin límites de uso, sin rastreo, sin claves) y funciona igual en la vista previa y en producción.
- Las estaciones se proyectan con la misma fórmula Mercator en el navegador; el cursor muestra coordenadas con la inversa.
- Cada estación se colorea con su propio valor. **No hay interpolación espacial**: la página lo dice junto al mapa (requisito de la especificación).
- Viento y oleaje se dibujan hacia donde van (la fuente da «de dónde vienen» y se suman 180°); la corriente ya viene como «hacia dónde va».

## ADR-013 · Rechazos aislados no degradan una fuente

Un valor fuera de límites físicos se rechaza siempre y se cuenta en `ingestion_runs.records_rejected`. La fuente solo se marca `partial` (y la página la muestra «Degradada») si los rechazos superan el 1 % de lo recibido o hay un error estructural. Caso real del 2026-11-28: el pronóstico de radiación de onda corta de Open-Meteo trae −1 W/m² de noche en 3 de 14 310 valores.

## ADR-014 · Serie compacta para mini gráficas

`GET stations/{id}/series?hours=1..72` devuelve todas las variables de una estación en una sola consulta (`[valid_at, value]`), para las mini gráficas y la tendencia a 3 h de las tarjetas. Evita 18 peticiones por estación.

## ADR-015 · Mantenimiento diario (Fase 9)

`php cron.php maintenance` (una vez al día) hace, con `GET_LOCK` y un presupuesto de 240 s:
1. **Resúmenes diarios** (`daily_summaries`): mínimo, máximo, media y número de valores por estación, variable y día UTC de los últimos 35 días. Idempotente.
2. **Verificación de pronósticos** de los últimos 30 días por variable y horizonte (1, 3, 6, 12, 24, 48 y 72 h): MAE, RMSE, sesgo, MAE de la persistencia y *skill* = 1 − MAE/MAE_persistencia. Se compara contra el valor que OceanLab guardó después para la misma hora: es el análisis del mismo proveedor, **no una medición independiente**; así se documenta en la API (`/verification`).
3. **Retención configurable** con borrados por lotes de 5 000 filas: detalle de 15 min por 90 días y después solo la hora en punto; pronósticos vencidos 400 días; bitácora de ejecuciones 180 días; eventos resueltos 365 días.
4. **Reporte diario** en JSON fuera de la carpeta pública (`oceanlab-cache/report-AAAA-MM-DD.json`), registrado en `scientific_reports` y servido por `/reports/{fecha}`.

La caché y los reportes usan la misma carpeta para la web y el cron: la que contiene `public_html` (en CLI no existe `DOCUMENT_ROOT`).

## ADR-016 · WebAssembly sin Emscripten (Fases 4 y 5)

El motor (C++) y el firmware (C) se compilan con clang `--target=wasm32 -nostdlib`, sin biblioteca estándar. Las funciones matemáticas (`sin`, `cos`, `exp`, `pow`, `log`, `atan2`) se importan de `Math` de JavaScript. Resultado: 9 kB y 4 kB, sin código de arranque ni dependencias. Hostinger no compila C: los `.wasm` se versionan en `public/oceanlab/wasm/` y `build.sh` los regenera de forma reproducible (mismo sha256).

## ADR-017 · Gemelo digital en el navegador (Fase 3)

three.js 0.170.0 (versión exacta) en un fragmento que solo se descarga cuando el bloque entra en pantalla (≈ 130 kB comprimidos), o con un botón si el navegador pide ahorro de datos. El oleaje se calcula en la GPU con las mismas componentes del motor, así que la imagen y la física no se contradicen. El modo en vivo toma los últimos valores de la estación elegida mediante un evento del navegador; el histórico, los valores guardados del día (sin dato a ±30 min ⇒ valor de referencia, y se dice cuál falta); el laboratorio, valores del usuario que nunca salen del navegador. Todo el bloque lleva la marca SIMULACIÓN.
