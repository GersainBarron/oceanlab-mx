# OceanLab MX · Fuentes de datos

Última revisión: 2026-11-28. Solo se marca como **integrada** una fuente con conector probado con solicitudes reales.

## 1. Fuentes integradas

### 1.1 Open-Meteo Marine API (integrada)

| Campo | Valor |
| --- | --- |
| Documentación | https://open-meteo.com/en/docs/marine-weather-api |
| Endpoint | `https://marine-api.open-meteo.com/v1/marine` |
| Acceso | HTTP GET, JSON, sin clave en el uso gratuito |
| Modelos combinados | MeteoFrance MFWAM (0.08°, 3-horario, cada 12 h), MeteoFrance SMOC corrientes y mareas (0.08°, horario, cada 24 h), MeteoFrance SST (0.08°, 6-horario, cada 24 h), ECMWF WAM (9 km, horario, cada 6 h), NCEP GFS Wave (0.16°/0.25°), DWD GWAM/EWAM, ERA5-Ocean (reanálisis desde 1940) |
| Variables usadas | `sea_surface_temperature`, `wave_height`, `wave_direction`, `wave_period`, `wind_wave_height`, `swell_wave_height`, `ocean_current_velocity`, `ocean_current_direction`, `sea_level_height_msl` |
| Unidades devueltas | °C, m, °, s, **km/h** (corriente, se convierte a m/s) |
| Pronóstico | hasta 8 días (`forecast_days`), por omisión 7 |
| Clasificación en OceanLab | bloque `current` → `MODEL_ANALYSIS`; bloque `hourly` futuro → `FORECAST` |
| Limitación declarada | Datos de modelo, no mediciones; la exactitud cerca de la costa es limitada |

### 1.2 Open-Meteo Weather Forecast API (integrada)

| Campo | Valor |
| --- | --- |
| Documentación | https://open-meteo.com/en/docs |
| Endpoint | `https://api.open-meteo.com/v1/forecast` |
| Variables usadas | `temperature_2m`, `relative_humidity_2m`, `pressure_msl`, `wind_speed_10m`, `wind_direction_10m`, `wind_gusts_10m`, `precipitation`, `cloud_cover`, `shortwave_radiation` |
| Unidades | °C, %, hPa, m/s (se pide `wind_speed_unit=ms`), mm, W/m² |
| Resolución temporal de `current` | 15 minutos (`interval: 900`) |
| Clasificación | `MODEL_ANALYSIS` / `FORECAST` |

### 1.3 Condiciones de uso de Open-Meteo (verificado en https://open-meteo.com/en/terms el 2026-11-28)

- Uso gratuito solo **no comercial**: menos de 10 000 llamadas al día, 5 000 por hora y 600 por minuto. Los límites se aplican por IP.
- Licencia de los datos: **CC BY 4.0**. Atribución obligatoria con un enlace junto a donde se muestran: `Weather data by Open-Meteo.com` → https://open-meteo.com/. Implementado en la página y en `/api/oceanlab/v1/sources`.
- Salida desde Hostinger hacia Open-Meteo: verificada desde PHP en la vista previa del PR (HTTP 200).
- Ejemplos de uso no comercial según Open-Meteo: sitios privados o sin fines de lucro, sin suscripciones ni publicidad; contenido educativo. Ejemplos de uso comercial: sitios con publicidad o suscripciones, **actividades promocionales**. **Decisión (Gersaín, 2026-11-28):** gersadesign.com es un sitio personal sin publicidad, suscripciones ni ventas, así que se trata como uso **no comercial**. Si el sitio llegara a tener publicidad o servicios de pago, hay que revisar esta decisión y considerar la API de pago.
- Cada ubicación en una solicitud multi-punto cuenta como una llamada. Las respuestas traen `x-ratelimit-*` (límite por minuto).
- No envía `ETag` ni `Last-Modified` (verificado): la protección contra descargas redundantes es el intervalo mínimo por fuente en `ingestion_runs`.

**Presupuesto de llamadas (10 estaciones):** trabajo `current` cada 15 min = 96 × (10 + 10) = 1 920 llamadas/día; `forecast` como máximo 4 × 20 = 80/día. Total ≈ 2 000/día (20 % del límite gratuito).

**Riesgo observado:** el 2026-11-28 una solicitud desde la IP compartida del entorno de desarrollo recibió `HTTP 429: Daily API request limit exceeded`, sin que OceanLab hubiera hecho casi ninguna llamada. En alojamiento compartido la IP de salida también es compartida, así que puede pasar en producción. El sistema lo registra como `source_unavailable`, conserva el último dato como `HISTORICAL` y lo reintenta en la siguiente ejecución.

## 2. Respuestas reales de prueba

Guardadas en `tests/fixtures/` (2026-11-28 ~06:49 UTC) y usadas por las pruebas:

- `open-meteo-marine-current.json` y `open-meteo-weather-current.json`: las 5 estaciones, todas las variables con valor.
- `open-meteo-marine-forecast-1st.json`: pronóstico horario de 7 días para Ensenada.

Ejemplo (Golfo de Tehuantepec, 2026-11-28 06:30 UTC): viento 18.05 m/s del norte, ráfagas 25.2 m/s, oleaje de viento 2.66 m con periodo 6.95 s. Es coherente con un evento de viento «tehuano», lo cual sirve como comprobación cualitativa, no como validación.

## 3. Estaciones virtuales (Fases 1 y 2)

Puntos de consulta de modelos ubicados mar adentro. **No son boyas físicas ni estaciones de Apixqui.**

| Código | Nombre | Lat | Lon | Celda Marine devuelta | Zona horaria |
| --- | --- | --- | --- | --- | --- |
| `ensenada` | Ensenada | 31.80 | −116.75 | 31.7917, −116.7917 | America/Tijuana |
| `los-cabos` | Los Cabos | 22.82 | −109.85 | 22.7917, −109.8750 | America/Mazatlan |
| `manzanillo` | Manzanillo | 18.98 | −104.38 | 18.9583, −104.3750 | America/Mexico_City |
| `acapulco` | Acapulco | 16.78 | −99.92 | 16.7917, −99.9583 | America/Mexico_City |
| `golfo-tehuantepec` | Golfo de Tehuantepec | 15.80 | −95.00 | 15.7917, −95.0417 | America/Mexico_City |
| `mazatlan` | Mazatlán | 23.15 | −106.55 | 23.1250, −106.5417 | America/Mazatlan |
| `puerto-vallarta` | Puerto Vallarta | 20.65 | −105.45 | 20.7083, −105.4583 | America/Mexico_City |
| `lazaro-cardenas` | Lázaro Cárdenas | 17.85 | −102.25 | 17.8750, −102.2917 | America/Mexico_City |
| `puerto-escondido` | Puerto Escondido | 15.75 | −97.10 | 15.7917, −97.1250 | America/Mexico_City |
| `puerto-chiapas` | Puerto Chiapas | 14.55 | −92.55 | 14.5417, −92.5417 | America/Mexico_City |

Verificación de celda oceánica: en ambas APIs `elevation = 0.0`, `surface_pressure = pressure_msl` y las 9 variables marinas tienen valor (control negativo, mismo día: un punto terrestre en la Ciudad de México devolvió `elevation = 2238`, `wave_height = null` y `sea_surface_temperature = null`). El conector rechaza cualquier respuesta cuya celda se aleje más de 0.3° de la estación pedida.

Las 5 estaciones de la Fase 2 se verificaron el 2026-11-28 ~08:25 UTC con el mismo método: celda Marine con temperatura del mar, oleaje, corriente y nivel del mar no nulos, y celda Weather con `elevation = 0.0` y `surface_pressure = pressure_msl`. Las 10 regiones del Pacífico de la especificación quedan cubiertas.

## 4. Fuentes por investigar (no integradas)

| Fuente | URL | Estado |
| --- | --- | --- |
| NOAA NDBC | https://www.ndbc.noaa.gov/ | Siguiente conector (observaciones reales, `OBSERVED`). Falta elegir boyas relevantes para el Pacífico mexicano |
| SEMAR, Meteorología | https://meteorologia.semar.gob.mx/ | Sin revisar términos ni mecanismo de acceso |
| CONABIO SIMAR+ | https://simar.conabio.gob.mx/ | Sin revisar |
| CICESE REDMAR | https://redmar.cicese.mx/ | Sin revisar |
| IMT RENEOM | https://reneom.imt.mx/ | Sin revisar |
| Copernicus Marine | https://marine.copernicus.eu/ | Requiere cuenta y Python (`copernicusmarine`); flujo offline futuro |
| NOAA NHC | https://www.nhc.noaa.gov/ | Sin revisar |

No se hará scraping de ninguna fuente sin revisar antes sus términos de uso.
