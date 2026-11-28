# OceanLab MX · Validación científica

Este archivo registra solo validaciones **ejecutadas**. Lo que no se ha ejecutado aparece como pendiente.

## Fase 1 (2026-11-28)

| Comprobación | Método | Resultado |
| --- | --- | --- |
| Estaciones sobre celdas oceánicas | Solicitud real a ambas APIs; `elevation`, presión de superficie y variables marinas no nulas. Control negativo con un punto terrestre | 5/5 estaciones en mar; el control terrestre devolvió `null` |
| Nombres exactos de variables | Solicitudes reales con los 18 parámetros | Todas respondieron con valor y unidad |
| Conversión de unidades | Prueba unitaria: km/h → m/s (÷ 3.6), nudos → m/s | Correcta; unidades desconocidas se rechazan |
| Plausibilidad física | Límites por variable en `catalog.json` (p. ej. SST −2.5 a 40 °C). No son umbrales de peligro | Prueba unitaria correcta |
| Coherencia cualitativa | Tehuantepec con viento norte de 18 m/s y oleaje de viento de 2.7 m con periodo corto (7 s) frente a mar de fondo de periodo largo (13–15 s) en las demás estaciones | Coherente con un evento «tehuano». Observación cualitativa, no validación cuantitativa |

## Fase 2: 5 estaciones más (2026-11-28)

Mismo método que en la Fase 1 para Mazatlán, Puerto Vallarta, Lázaro Cárdenas, Puerto Escondido y Puerto Chiapas: 5/5 en celdas oceánicas con valores marinos no nulos.

## Verificación de pronósticos (método implementado, sin resultados todavía)

`Maintenance.php` calcula, por variable y horizonte (1, 3, 6, 12, 24, 48 y 72 h): MAE, RMSE, sesgo, MAE de persistencia y skill = 1 − MAE / MAE_persistencia. La referencia son los valores de análisis guardados después, **no una medición independiente**; la API lo dice en `meta.note`. Probado con datos de prueba conocidos (h = 6: MAE 1, sesgo 1, persistencia 2, skill 0.5). Los resultados reales aparecerán cuando haya corridas guardadas suficientes.

## Motor físico (2026-11-28) · `engine/tests.cpp`

| Prueba | Esperado | Obtenido | Tolerancia |
| --- | --- | --- | --- |
| Espectro JONSWAP normalizado a Hs (0.5, 1.5 y 4 m) | Hs | Hs | 1e-12 |
| Periodo amortiguado de arfada | 2.44418 s (analítico) | 2.444 s | 0.002 s |
| Decremento logarítmico ⇒ ζ | 0.05 | 0.0499999 | 0.01 |
| Energía en 100 periodos sin amortiguamiento | 3197.34 J | 3197.33 J | 1e-5 relativo |
| RAO de arfada (respuesta estacionaria a una ola) | 1.22104 (analítico) | 1.22104 | 0.002 |
| Escora estática por viento | 0.0351761 rad (analítico) | 0.0351761 rad | 1e-6 |
| Sin escora en el eje perpendicular | 0 | 1.1e-17 | 1e-9 |
| Misma semilla ⇒ mismo resultado; otra semilla ⇒ otro mar | — | correcto | exacto |
| Ola muy larga: la boya sigue la superficie | 0 | 0.0018 m | 1 % de Hs |

Las versiones nativa y WebAssembly coinciden en ~1e-16.

## Firmware virtual (2026-11-28) · `firmware/tests.c`

| Prueba | Esperado | Obtenido |
| --- | --- | --- |
| CRC-16/CCITT-FALSE de «123456789» | 0x29B1 | 0x29B1 |
| σ del ruido de SST | 0.02 °C | 0.0198 °C |
| Sesgo del ruido | 0 | −0.0005 °C |
| Filtro paso bajo converge | 28 °C | 27.995 °C |
| Hs a bordo con oleaje de 9 s (±10 %) | 2.828 m | 2.616 m (−7.5 %, documentado) |
| Energía de 1 h | 3.7 Wh | 3.7 Wh |
| Trama | 23 bytes, CRC válido | correcto |
| Bajo consumo bajo 20 % y recuperación con sol | LOW_POWER → SAMPLING | correcto |
| Sensor congelado | FAULT | correcto |

## Gemelo digital en el navegador (2026-11-28)

Chromium sin interfaz con WebGL por software, a 1280 px y 390 px: escena 3D, siete vistas, modos en vivo, histórico y laboratorio, sin errores de consola ni desbordamiento horizontal. El firmware arranca, muestrea y emite una trama con CRC válido.

## Pendiente

- Comparar Open-Meteo contra observaciones independientes (NOAA NDBC). Bloqueado: el entorno de desarrollo no tiene salida a ndbc.noaa.gov.
- Resultados reales de verificación de pronósticos cuando haya al menos 30 días de corridas.
- IA (Fase 7): no hay datos suficientes para entrenar ni validar un modelo honesto todavía.
