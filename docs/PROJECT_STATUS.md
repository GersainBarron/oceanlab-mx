# OceanLab MX · Estado del proyecto

Actualizado: 2026-11-28.

## En producción

Fases 0 y 1, publicadas el 2026-11-28 en https://gersadesign.com/lab/oceanlab-mx/. Primera ingestión real a las 08:15 UTC: 90 observaciones y 14 309 filas de pronóstico, estado general AVAILABLE. Crons activos en hPanel: `current` cada 15 min y `forecast` cada 4 h.

## Fases 2 a 5 (publicadas el 2026-11-28)

Se publicaron en una sola etapa el 2026-11-28.

## Repositorio abierto (2026-11-28)

Este repositorio es la versión de código abierto. Añade un modo demo con datos sintéticos (`src/lib/oceanlab/synthetic.ts`) que se publica en GitHub Pages; el modo `api` usa el backend PHP real.

| Bloque | Qué incluye | Evidencia |
| --- | --- | --- |
| Fase 2 · Observatorio geográfico | 10 estaciones, mapa SVG propio (Natural Earth), capas, flechas de dirección, zoom, tarjetas con mini gráfica y tendencia, gráfica 24 h / 7 d / 30 d con pronóstico, estados de calidad | Capturas a 1280 y 390 px sin errores; 5 estaciones nuevas verificadas sobre mar |
| Fase 9 · Mantenimiento | Resúmenes diarios, retención (detalle 90 días), verificación de pronósticos, reportes diarios, cron `maintenance` | Prueba de integración con valores conocidos |
| Fase 4 · Motor físico | C++ → WebAssembly: JONSWAP, arfada, cabeceo, balanceo, veleta, RK4 | 12/12 pruebas contra soluciones analíticas (`FISICA_BOYA.md`) |
| Fase 5 · Firmware virtual | C → WebAssembly: sensores con ruido, filtros, Hs a bordo, energía, estados, trama con CRC | 11/11 pruebas (`FIRMWARE.md`) |
| Página | Barra EN VIVO (solo con datos frescos), distintivo en tarjetas y en el gemelo, sección de tecnologías y sección «Matemática y métodos» con todas las fórmulas (KaTeX en compilación) | Capturas a 1280 y 390 px |
| Fase 3 · Gemelo digital 3D | three.js, oleaje en GPU con las mismas componentes del motor, 7 vistas, modos en vivo, histórico y laboratorio, exportar e importar experimentos | Chromium sin interfaz con WebGL: sin errores; firmware emite tramas válidas |

## Pruebas ejecutadas (2026-11-28)

- `npm run test:oceanlab` con MariaDB 10.11: **27 de 27 aprobadas**.
- `engine/build.sh`: **12 de 12**. `firmware/build.sh`: **11 de 11**.
- `npm run build`: correcto, 53 páginas.

## Al publicar

1. Hacer merge (o publicar por etapas, como decida Gersaín).
2. Agregar en hPanel el tercer cron: `30 3 * * *` → `cron.php maintenance` (`DEPLOY_HOSTINGER.md`).
3. Revisar la página publicada con datos reales y el estado de las 10 estaciones.

## Pendiente

- Conector NOAA NDBC (primeras observaciones `OBSERVED`): bloqueado porque el entorno de desarrollo no tiene salida a ndbc.noaa.gov.
- IA (Fase 7): sin datos suficientes todavía; no se entrena nada que no se pueda validar.
- Enlazar OceanLab MX desde el índice del laboratorio.

## Limitaciones conocidas

- Todos los datos actuales son salidas de modelos (`MODEL_ANALYSIS`), no mediciones.
- `issued_at` de los pronósticos es la hora de obtención, no la de la corrida del modelo (ADR-008).
- La verificación de pronósticos compara contra análisis guardados, no contra mediciones independientes.
- El gemelo usa el periodo medio de Open-Meteo como aproximación del periodo pico.
