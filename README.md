# OceanLab MX

**Observatorio Oceanográfico Inteligente de México** · *Intelligent Oceanographic Observatory of Mexico*

🌊 **Versión en vivo (datos reales):** https://gersadesign.com/lab/oceanlab-mx/
🧪 **Demo con datos sintéticos:** https://gersainbarron.github.io/oceanlab-mx/
👤 **Autor:** [Gersaín Barrón Velázquez](https://gersadesign.com/) · laboratorio [GersaDesign](https://gersadesign.com/)

[Español](#español) · [English](#english)

![Demo del observatorio con datos sintéticos](docs/img/demo-observatorio.png)

---

## Español

OceanLab MX es un observatorio oceanográfico experimental e independiente. Reúne en una sola página:

- **10 estaciones virtuales del Pacífico mexicano** (Ensenada a Puerto Chiapas) con 18 variables marinas y meteorológicas: temperatura del mar, oleaje, corrientes, nivel del mar, viento, presión, radiación y más.
- **Mapa propio** en proyección de Mercator (Natural Earth + d3-geo), mini gráficas, histórico y pronóstico.
- **Gemelo digital 3D de una boya** (Three.js) movido por un **motor físico en C++** (oleaje JONSWAP, arfada, cabeceo, integración RK4) y un **firmware virtual en C** (sensores con ruido, filtros, energía, máquina de estados, tramas con CRC-16), ambos compilados a **WebAssembly** sin Emscripten.
- **Backend PHP 8.3 + MySQL**: conectores a Open-Meteo, validación, normalización, deduplicación, API REST de solo lectura, cron, mantenimiento diario y verificación de pronósticos.
- Sección **«Matemática y métodos»** con todas las ecuaciones en KaTeX.

> No es un sistema oficial de monitoreo, alerta temprana, navegación ni protección civil. Las simulaciones no sustituyen avisos oficiales.

### Dos modos

| Modo | Qué muestra | Qué necesita | Dónde corre |
| --- | --- | --- | --- |
| **`demo`** (por omisión) | Datos **SINTÉTICOS** generados en el navegador. Se mueven cada 5 s. Todo valor dice `SIMULATED`. | Solo Node.js | GitHub Pages, tu computadora |
| **`api`** | Datos reales de Open-Meteo guardados cada 15 min | PHP ≥ 8.1, MySQL/MariaDB, cron | Hosting con PHP (así funciona [gersadesign.com](https://gersadesign.com/lab/oceanlab-mx/)) |

El demo nunca se presenta como dato real: la barra de estado dice **SINTÉTICO** en violeta (no el verde de «EN VIVO»), hay un aviso fijo arriba y cada tarjeta indica `Clase: SIMULATED` y `Fuente: oceanlab-synthetic`.

### Probar el demo en tu computadora (2 minutos)

Requiere [Node.js 22](https://nodejs.org/) o superior.

```sh
git clone https://github.com/GersainBarron/oceanlab-mx.git
cd oceanlab-mx
npm install
npm run dev
```

Abre http://localhost:4321/ (español) o http://localhost:4321/en/ (inglés). No hay que configurar nada: no usa base de datos ni claves.

Para generar el sitio estático igual que GitHub Pages: `npm run build:pages` (queda en `dist/`).

### Cómo funciona el generador sintético

[`src/lib/oceanlab/synthetic.ts`](src/lib/oceanlab/synthetic.ts) responde **las mismas rutas y con la misma forma** que la API PHP (contrato 1.0.0), así que la interfaz es idéntica en los dos modos. Cada valor es una función determinista de la estación y el instante:

- Gradiente de latitud (aguas frías de la Corriente de California al norte, cálidas al sur).
- Ciclos diurnos de temperatura del aire, brisa marina y radiación solar con la elevación real del sol (cero de noche).
- Marea con las constituyentes armónicas M2, S2, K1 y O1.
- Sistemas sinópticos que cruzan la costa (bajan la presión, suben viento y oleaje) y el chorro de viento del Golfo de Tehuantepec.
- Oleaje total como suma energética de mar de fondo y mar de viento: `Hs² = Hs_swell² + Hs_viento²`.
- Ruido suave de 1 a 3 minutos para que se vea moverse.
- Pronóstico: el mismo «océano» más una desviación que crece con la raíz del horizonte.

Al ser determinista, el histórico, el valor actual y el pronóstico son coherentes, y dos personas ven lo mismo a la misma hora. Las pruebas en [`tests/synthetic.test.ts`](tests/synthetic.test.ts) comprueban límites físicos, contrato y etiquetado.

### Instalar la versión con datos reales

1. **Base de datos.** Crea una base MySQL/MariaDB e importa [`database/migrations/001_esquema_inicial.sql`](database/migrations/001_esquema_inicial.sql). Luego: `INSERT INTO schema_migrations (version) VALUES ('001_esquema_inicial');`
2. **Configuración privada.** Copia [`config/oceanlab-config.example.php`](config/oceanlab-config.example.php) como `oceanlab-config.php` en la carpeta **padre** de tu raíz pública (fuera de la web) y llena tus datos. También puedes usar variables de entorno (`OCEANLAB_DB_HOST`, `OCEANLAB_DB_USER`, `OCEANLAB_DB_PASSWORD`, `OCEANLAB_DB_NAME`, …). **Nunca subas ese archivo a GitHub**; ya está en `.gitignore`.
3. **Compila** con `npm run build:api` y sube `dist/` a tu hosting. El backend viaja en `dist/api/oceanlab/`.
4. **Cron** (rutas de ejemplo, usa la de tu hosting):

   | Frecuencia | Comando |
   | --- | --- |
   | `*/15 * * * *` | `php /RUTA/public_html/api/oceanlab/cron.php current` |
   | `15 */4 * * *` | `php /RUTA/public_html/api/oceanlab/cron.php forecast` |
   | `30 3 * * *` | `php /RUTA/public_html/api/oceanlab/cron.php maintenance` |

5. Revisa `https://tu-dominio/api/oceanlab/v1/index.php?route=status`: debe decir `"database": "AVAILABLE"`.

Guía paso a paso (escrita para Hostinger, sirve para cualquier hosting con PHP): [`docs/DEPLOY_HOSTINGER.md`](docs/DEPLOY_HOSTINGER.md).

**Desarrollo local con datos reales:**

```sh
mysql -u root -e "CREATE DATABASE oceanlab CHARACTER SET utf8mb4"
mysql -u root oceanlab < database/migrations/001_esquema_inicial.sql
export OCEANLAB_DB_HOST=127.0.0.1 OCEANLAB_DB_USER=root OCEANLAB_DB_PASSWORD= OCEANLAB_DB_NAME=oceanlab
npm run build:api
php dist/api/oceanlab/cron.php current --force
php dist/api/oceanlab/cron.php forecast --force
php -S 127.0.0.1:4322 -t dist      # http://127.0.0.1:4322/
```

### Publicar tu propio demo en GitHub Pages

Haz un fork, ve a **Settings → Pages → Source: GitHub Actions** y haz un push a `main`. El flujo [`.github/workflows/pages.yml`](.github/workflows/pages.yml) prueba, compila en modo demo y publica en `https://<tu-usuario>.github.io/<tu-repo>/` (la ruta base se deduce sola).

### Pruebas

```sh
npm test                 # generador sintético (Vitest) + backend PHP (unitarias)
bash engine/build.sh     # 12 pruebas del motor C++ y recompila buoy.wasm (clang + wasm-ld)
bash firmware/build.sh   # 11 pruebas del firmware C y recompila firmware.wasm
```

Las pruebas de integración con MySQL se activan con `OCEANLAB_TEST_DB_NAME=oceanlab_test` (borra y recrea esa base). Los `.wasm` compilados se versionan en `public/oceanlab/wasm/` y la compilación es reproducible.

### Estructura

| Ruta | Contenido |
| --- | --- |
| `src/components/oceanlab/OceanLabApp.astro` | Observatorio: mapa, telemetría, gráficas, calidad |
| `src/components/oceanlab/DigitalTwin.astro`, `twin/` | Gemelo digital 3D (escena Three.js, controlador, envoltorio WebAssembly) |
| `src/components/oceanlab/OceanLabMath.astro` | Matemática y métodos (KaTeX) |
| `src/lib/oceanlab/api.ts` | Elige modo `demo` o `api` |
| `src/lib/oceanlab/synthetic.ts` | Generador de datos sintéticos |
| `public/api/oceanlab/` | Backend PHP: API v1, cron, conectores, repositorio SQL, mantenimiento |
| `public/api/oceanlab/lib/catalog.json` | Fuentes, variables (con límites físicos) y estaciones; única fuente de verdad |
| `engine/` | Motor físico de la boya en C++ → `buoy.wasm` |
| `firmware/` | Firmware virtual en C → `firmware.wasm` |
| `database/migrations/` | Esquema MySQL |
| `config/` | Plantilla de configuración privada (sin datos) |
| `tests/` | Pruebas PHP, TypeScript y fixtures reales de Open-Meteo |
| `tools/` | Generador del mapa y scripts de compilación |
| `docs/` | Arquitectura, fuentes de datos, física, firmware, validación científica, despliegue |

### API v1 (modo `api`, solo lectura)

`status`, `sources`, `current`, `stations`, `stations/{id}`, `stations/{id}/current`, `stations/{id}/historical?variable=&from=&to=&limit=&page=`, `stations/{id}/forecast?variable=`, `stations/{id}/series?hours=`, `stations/{id}/daily?variable=&days=`, `verification?days=`, `reports/{fecha|latest}`. Forma explícita: `/api/oceanlab/v1/index.php?route=<ruta>`. Detalle en [`docs/ARCHITECTURE_DECISIONS.md`](docs/ARCHITECTURE_DECISIONS.md) y [`docs/DATA_SOURCES.md`](docs/DATA_SOURCES.md).

### Licencia y atribución

- Código: [MIT](LICENSE) © Gersaín Barrón Velázquez.
- Datos de la versión en vivo: **Weather data by [Open-Meteo.com](https://open-meteo.com/)**, [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/). El plan gratuito de Open-Meteo es solo para uso **no comercial**; si usas este código con fines comerciales, necesitas un plan de pago de Open-Meteo.
- Costas: [Natural Earth](https://www.naturalearthdata.com/) (dominio público). Tipografía Recursive (SIL OFL 1.1). Three.js y KaTeX (MIT).
- Las referencias a iniciativas mexicanas (SEMAR, Apixqui, etc.) son informativas y no implican afiliación.

---

## English

OceanLab MX is an independent, experimental ocean observatory. One page brings together:

- **10 virtual stations in the Mexican Pacific** (Ensenada to Puerto Chiapas) with 18 marine and weather variables.
- **Own map** in Mercator projection, sparklines, history and forecast charts.
- **3D buoy digital twin** (Three.js) driven by a **C++ physics engine** (JONSWAP sea, heave, pitch, RK4) and a **virtual C firmware** (noisy sensors, filters, power budget, state machine, CRC-16 frames), both compiled to **WebAssembly** without Emscripten.
- **PHP 8.3 + MySQL backend**: Open-Meteo connectors, validation, normalisation, deduplication, read-only REST API, cron jobs, daily maintenance and forecast verification.
- A **“Math and methods”** section with every equation rendered by KaTeX.

> Not an official monitoring, early-warning, navigation or civil-protection system.

**Live version with real data:** https://gersadesign.com/en/lab/oceanlab-mx/ · **Synthetic demo:** https://gersainbarron.github.io/oceanlab-mx/en/

### Two modes

- **`demo`** (default): **SYNTHETIC** data generated in the browser by [`src/lib/oceanlab/synthetic.ts`](src/lib/oceanlab/synthetic.ts), which answers the same routes with the same shape as the PHP API. Values move every 5 s and are always labelled `SIMULATED` (violet badge, never the green “LIVE” one). Needs only Node.js; this is what GitHub Pages serves.
- **`api`**: real Open-Meteo data stored every 15 minutes by the PHP backend. Needs PHP ≥ 8.1, MySQL/MariaDB and cron.

### Quick start (demo)

```sh
git clone https://github.com/GersainBarron/oceanlab-mx.git
cd oceanlab-mx
npm install
npm run dev      # http://localhost:4321/en/
```

No database, no keys. `npm run build:pages` produces the same static site GitHub Pages serves.

### Real-data setup

1. Create a MySQL/MariaDB database and import `database/migrations/001_esquema_inicial.sql`.
2. Copy `config/oceanlab-config.example.php` to `oceanlab-config.php` in the folder **above** your web root and fill it in (or use `OCEANLAB_DB_*` environment variables). **Never commit it**; it is git-ignored.
3. `npm run build:api` and upload `dist/`.
4. Cron: `cron.php current` every 15 min, `cron.php forecast` every 4 h, `cron.php maintenance` daily.
5. Check `/api/oceanlab/v1/index.php?route=status`.

Full guide (Spanish): [`docs/DEPLOY_HOSTINGER.md`](docs/DEPLOY_HOSTINGER.md).

### Your own GitHub Pages demo

Fork, set **Settings → Pages → Source: GitHub Actions**, push to `main`. The workflow tests, builds in demo mode and deploys to `https://<you>.github.io/<repo>/`.

### Tests

`npm test` (synthetic generator + PHP unit tests), `bash engine/build.sh` (C++ engine, 12 tests), `bash firmware/build.sh` (C firmware, 11 tests).

### License and attribution

Code: [MIT](LICENSE) © Gersaín Barrón Velázquez · [gersadesign.com](https://gersadesign.com/). Live data: **Weather data by [Open-Meteo.com](https://open-meteo.com/)** (CC BY 4.0; free tier is non-commercial only). Coastlines: Natural Earth (public domain). Font: Recursive (OFL 1.1).

![Gemelo digital de la boya · Buoy digital twin](docs/img/demo-gemelo.png)
