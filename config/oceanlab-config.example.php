<?php
// OceanLab MX · Configuración privada (plantilla).
// 1. Copia este archivo como «oceanlab-config.php» en la carpeta PADRE de tu raíz pública
//    (por ejemplo, junto a public_html y no dentro), o indica su ruta en la variable OCEANLAB_CONFIG.
// 2. Llena los valores. NUNCA subas oceanlab-config.php a GitHub (ya está en .gitignore).
// También puedes usar variables de entorno: OCEANLAB_DB_HOST, OCEANLAB_DB_PORT, OCEANLAB_DB_USER,
// OCEANLAB_DB_PASSWORD, OCEANLAB_DB_NAME, OCEANLAB_CRON_TOKEN, OCEANLAB_CORS_ORIGIN, OCEANLAB_USER_AGENT.
return [
    'db_host' => 'localhost',
    'db_port' => 3306,
    'db_user' => '',
    'db_password' => '',
    'db_name' => '',
    // Solo si usas el cron por HTTP. 64 caracteres aleatorios: `openssl rand -hex 32`
    'cron_token' => null,
    // Opcional. Origen permitido para CORS, p. ej. 'https://tu-dominio.com'. null = solo mismo origen.
    'cors_origin' => null,
    // Opcional. Identifica tu instalación ante las fuentes de datos.
    // 'user_agent' => 'OceanLabMX/1.0 (+https://tu-dominio.com/)',
    // Opcional. Por omisión: <carpeta padre de la raíz pública>/oceanlab-cache
    // 'cache_dir' => '/ruta/a/oceanlab-cache',
    // Opcional. Retención en días (mínimo 7). Valores por omisión:
    // 'retention' => [
    //     'observations_detail_days' => 90,  // después solo se conserva el valor de cada hora en punto
    //     'forecasts_days' => 400,
    //     'runs_days' => 180,
    //     'resolved_events_days' => 365,
    // ],
];
