# OceanLab MX · Firmware virtual (C)

Código: `firmware/` (C99 sin biblioteca estándar). Compilado a `public/oceanlab/wasm/firmware.wasm`. Es un firmware **didáctico**: imita la lógica típica de una boya autónoma, no el firmware de ningún equipo real. Todo lo que produce es **SIMULACIÓN**.

## Qué hace

| Bloque | Comportamiento |
| --- | --- |
| Sensores | SST, temperatura del aire, presión, viento y acelerómetro vertical. Ruido gaussiano (Box-Muller sobre xorshift), saturación al rango del sensor, cuantización del convertidor y periodo de muestreo propio |
| Filtros | Paso bajo exponencial por sensor; la primera muestra inicializa el filtro |
| Oleaje a bordo | Acelerómetro a 4 Hz, doble integración por trapecios con un pasa-altas de 0.025 Hz tras cada integración (quita la deriva), Hs = 4σ con varianza exponencial de 10 min |
| Energía | Panel solar proporcional a la radiación de onda corta; consumos de base, sensores y radio; batería en Wh |
| Estados | BOOT → SAMPLING ⇄ TRANSMIT; LOW_POWER bajo 20 % (vuelve sobre 30 %); FAULT si la presión cruda repite el mismo valor 12 veces seguidas |
| Telemetría | Trama binaria de 23 bytes con CRC-16/CCITT-FALSE cada 10 min |

## Formato de la trama

`B0 1A | versión | estado | uptime u32 | SST·100 i16 | aire·100 i16 | (presión − 800)·100 u16 | viento·100 u16 | Hs·100 u16 | batería % u8 | n.º de paquetes u16 | CRC-16 (big-endian)`. Valores multibyte en little-endian salvo el CRC.

## Limitación conocida

La estimación de Hs a bordo subestima en torno a 7.5 % con oleaje de 9 s, por el pasa-altas que elimina la deriva. Está dentro de la tolerancia de la prueba (±10 %) y se documenta en lugar de ocultarse. Además necesita unos 10 min de datos para converger: en el gemelo, la Hs a bordo arranca baja y sube.

## Pruebas (11 de 11 aprobadas)

Ver `SCIENTIFIC_VALIDATION.md` § Firmware. Se ejecutan con `firmware/build.sh`.
