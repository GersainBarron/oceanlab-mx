# OceanLab MX · Auditoría (Fase 0)

Fecha: 2026-11-28. Autor: Gersaín Barrón Velázquez, con asistencia de Claude (Anthropic).
Todo lo marcado **verificado** se comprobó con una ejecución real; lo marcado **por verificar** no se ha podido comprobar desde el entorno de desarrollo y no debe darse por cierto.

## 1. Sitio GersaDesign (repositorio `GersainBarron/Web-Personal`)

| Aspecto | Hallazgo | Estado |
| --- | --- | --- |
| Framework | Astro `^7.4.12`, salida estática (`astro build` → `dist/`) | verificado (build local correcto, 51 páginas) |
| Node.js | `>=22.23.4` (`.nvmrc` 22.23.4) | verificado |
| Idiomas | i18n de Astro, español en `/`, inglés en `/en/` | verificado |
| Contenido del laboratorio | Colección `lab` en `src/content/lab/{es,en}/*.mdx`, ruta `/lab/[slug]` | verificado |
| Matemáticas | `remark-math` + `rehype-katex` (KaTeX) | verificado |
| Estilos | `src/styles/global.css`, tipografía Recursive autoalojada, tokens CSS, modo oscuro por `prefers-color-scheme` | verificado |
| Componentes reutilizables | `layouts/Base.astro` (cabecera, pie, metadatos OG, hreflang), `LabPost.astro`, `LabIndex.astro` | verificado |
| Pruebas | No había pruebas automatizadas | verificado |
| CI | No hay `.github/workflows` | verificado |
| Despliegue | Hostinger despliega automáticamente al actualizar `main` | dicho por Gersaín (2026-11-28) |

**Consecuencia:** hacer merge a `main` publica en producción. Todo el trabajo va en ramas con PR.

## 2. Alojamiento (Hostinger)

| Capacidad | Hallazgo | Estado |
| --- | --- | --- |
| Plan | Business Web Hosting, activo hasta 2028-12-20 | dicho por Gersaín |
| Tipo de sitio | hPanel lo llama «aplicación Node.js», pero Hostinger **compila con npm y publica `dist/` como archivos estáticos**. No hay servidor Node en ejecución | verificado en la vista previa del PR #1 |
| PHP | 8.3.37 en la carpeta publicada, con `pdo_mysql`, `mysqli`, `curl`, `allow_url_fopen`; `max_execution_time` 360; `memory_limit` 2048M | verificado con una sonda temporal en la vista previa |
| Vistas previas | El bot de Hostinger publica una vista previa por PR en `*.hostingersite.com` y la actualiza en cada push | verificado |
| Variables de entorno | hPanel → Websites → Manage site → Environment variables | asistente de Hostinger |
| Cabeceras de producción | `platform: hostinger`, `server: hcdn` (CDN de Hostinger), HTTP/2 y HTTP/3, HSTS | verificado con `curl -I` |
| MySQL / MariaDB | Incluido en planes Business; host, usuario y límite de tamaño | **por verificar** en hPanel |
| Cron | hPanel → Advanced → Cron Jobs; si aplica a sitios Node.js | **por verificar** |
| SSH | Disponible en Business según la documentación general | **por verificar** |
| Salida HTTP hacia APIs externas | Necesaria para Open-Meteo | **por verificar** en producción |
| Límite de tamaño de base de datos | Afecta la retención | **por verificar** |

## 3. Matriz de compatibilidad

| Componente | Requiere | Compatible | Alternativa si falla |
| --- | --- | --- | --- |
| Página del observatorio | HTML estático | Sí | — |
| API `/api/oceanlab/v1/` | PHP ≥ 8.1 con PDO MySQL | Sí (verificado PHP 8.3) | Ruta explícita `index.php?route=` si no hay `mod_rewrite` |
| Ingestión | cron de hPanel ejecutando `php cron.php` | Probable | Cron por HTTP desde un servicio externo, con autorización de Gersaín |
| Salida HTTP a Open-Meteo | cURL saliente | Por verificar en la vista previa | Sin alternativa gratuita; la página muestra UNAVAILABLE |
| Persistencia | MySQL/MariaDB | Sí (incluido en Business) | Solo caché JSON |
| Caché | Escritura en la carpeta padre de `public_html` o en `/tmp` | Por verificar | La API responde 503 sin inventar datos |
| Migraciones | Importar el SQL en phpMyAdmin | Sí | SSH + `mysql` |
| Node en ejecución, Python, Docker, Redis, PostgreSQL, GPU | No se usan | — | — |

## 4. Lección del primer intento

Agregar `@astrojs/node` mueve la salida a `dist/client` + `dist/server`. Como Hostinger publica `dist/` tal cual, la vista previa del PR mostró la portada con 403 y todas las páginas con 404. Por eso el backend es PHP (ADR-001).
