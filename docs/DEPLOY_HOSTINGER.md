# OceanLab MX · Despliegue en Hostinger

> Guía escrita para la instalación original en gersadesign.com (hosting compartido con PHP 8.3 y MySQL). Sirve para cualquier hosting con PHP ≥ 8.1, MySQL/MariaDB y cron. Compila con `npm run build:api` (no con el modo demo).

Hostinger compila el proyecto y publica `dist/` cada vez que se actualiza `main`. OceanLab no cambia la configuración de compilación. La vista previa del PR #1 ya demostró que el sitio sigue funcionando, que PHP responde, que `lib/` está bloqueado y que el servidor puede consultar Open-Meteo (verificado el 2026-11-28).

Lo único que falta en producción son la base de datos, el archivo de configuración y el cron. Mientras no existan, la página dice «No disponible» y no muestra valores; el resto del sitio no se ve afectado.

## 1. Base de datos (hPanel → Databases → MySQL Databases)

1. Crea una base, un usuario y una contraseña fuerte. Anota los tres y el **host** que muestre hPanel (normalmente `localhost`).
2. Abre phpMyAdmin para esa base → pestaña **Importar** → sube `database/migrations/001_esquema_inicial.sql` → Continuar.
3. En la pestaña **SQL** ejecuta: `INSERT INTO schema_migrations (version) VALUES ('001_esquema_inicial');`

El catálogo (fuentes, variables y estaciones) se carga solo en la primera ingestión.

## 2. Archivo de configuración privada

Con el Administrador de archivos de hPanel, ve a la carpeta que **contiene** `public_html` (un nivel arriba; la sonda confirmó que PHP puede escribir ahí) y crea `oceanlab-config.php` con el contenido de `config/oceanlab-config.example.php`, llenando tus datos:

```php
<?php
return [
    'db_host' => 'localhost',
    'db_port' => 3306,
    'db_user' => 'u…_oceanlab',
    'db_password' => '…',
    'db_name' => 'u…_oceanlab',
    'cron_token' => null,   // solo si usas el cron por HTTP (paso 4, opción B)
];
```

Va fuera de `public_html` para que no se pueda descargar y para que el despliegue no lo borre. Las variables de entorno de hPanel son para Node y no llegan a PHP, así que este archivo es el mecanismo.

## 3. Publicación

Publica el sitio (en la instalación original, un merge a `main` dispara el despliegue). Cuando termine, comprueba:

- `https://gersadesign.com/` y `https://gersadesign.com/lab/` se ven igual que antes.
- `https://gersadesign.com/api/oceanlab/v1/status` responde con `"database": "AVAILABLE"`.

Si algo falla, revierte el commit en GitHub para regresar el sitio a la versión anterior.

## 4. Tareas cron (hPanel → Advanced → Cron Jobs)

**Opción A, recomendada (comando PHP):** en el formulario de cron elige PHP o comando personalizado, con la ruta completa que hPanel muestra para `public_html`:

| Frecuencia | Expresión | Comando |
| --- | --- | --- |
| Cada 15 min | `*/15 * * * *` | `php /RUTA/public_html/api/oceanlab/cron.php current` |
| Cada 6 h, minuto 15 | `15 */6 * * *` | `php /RUTA/public_html/api/oceanlab/cron.php forecast` |
| Diario, 03:30 | `30 3 * * *` | `php /RUTA/public_html/api/oceanlab/cron.php maintenance` |

El tercer cron (mantenimiento) llegó con el proyecto completo: calcula los resúmenes diarios, evalúa los pronósticos contra persistencia, aplica la retención y escribe el reporte diario. Se puede cambiar la retención en `oceanlab-config.php` con la clave `'retention'` (ver el ejemplo).

**Opción B (HTTP):** pon en `cron_token` 64 caracteres aleatorios (`openssl rand -hex 32`) y usa:

```
curl -fsS -m 120 -X POST -H "Authorization: Bearer TOKEN" "https://gersadesign.com/api/oceanlab/cron.php?job=current"
```

Para probar sin esperar al cron, ejecuta una vez cada comando desde la terminal SSH de hPanel. Si no tienes SSH, usa la opción B con `curl` desde tu computadora. La respuesta lista cada fuente con `status` y los registros recibidos, insertados y rechazados.

Las horas del cron van en la zona del servidor. Da igual, porque OceanLab guarda todo en UTC.

## 5. Comprobación

- `https://gersadesign.com/lab/oceanlab-mx/` muestra las 5 estaciones con valores, fecha, fuente y clase.
- `https://gersadesign.com/api/oceanlab/v1/status` muestra, por fuente, la última ejecución, la última correcta, su duración, la antigüedad del dato y los eventos abiertos. `overall` solo es `AVAILABLE` si todas las fuentes tienen datos frescos (menos de 90 min).

## Rutas útiles

| Ruta | Para qué |
| --- | --- |
| `/api/oceanlab/v1/status` | Salud del observatorio |
| `/api/oceanlab/v1/current` | Datos actuales de todas las estaciones |
| `/api/oceanlab/v1/index.php?route=status` | Lo mismo sin depender de `mod_rewrite` |
