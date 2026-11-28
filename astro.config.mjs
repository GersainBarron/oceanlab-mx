// @ts-check
// OceanLab MX · Configuración de Astro.
//   SITE y BASE permiten publicar en GitHub Pages (https://<usuario>.github.io/oceanlab-mx/) o en la raíz de un dominio.
//   PUBLIC_OCEANLAB_MODE=demo (por omisión) usa datos sintéticos; =api usa el backend PHP de public/api/oceanlab.
import { defineConfig } from 'astro/config';

export default defineConfig({
  site: process.env.SITE || 'https://gersainbarron.github.io',
  base: process.env.BASE || '/',
  trailingSlash: 'ignore',
});
