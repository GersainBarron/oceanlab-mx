// OceanLab MX · Compilación con el backend PHP real (datos de Open-Meteo guardados en MySQL).
//   node tools/build-api.mjs   →   sube dist/ a un hosting con PHP 8.1+ y MySQL (ver docs/DEPLOY_HOSTINGER.md)
import { spawnSync } from 'node:child_process';
const env = { ...process.env, PUBLIC_OCEANLAB_MODE: 'api' };
const r = spawnSync('npx', ['astro', 'build'], { stdio: 'inherit', env, shell: process.platform === 'win32' });
process.exit(r.status ?? 1);
