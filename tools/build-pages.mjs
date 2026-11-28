// OceanLab MX · Compilación para GitHub Pages (funciona igual en Windows, macOS y Linux).
//   node tools/build-pages.mjs   →   dist/ listo para https://<usuario>.github.io/<repo>/
// Variables opcionales: SITE (https://<usuario>.github.io) y BASE (/<repo>). En GitHub Actions se deducen solas.
import { spawnSync } from 'node:child_process';
import { rmSync, existsSync } from 'node:fs';

const [owner, repo] = (process.env.GITHUB_REPOSITORY || 'GersainBarron/oceanlab-mx').split('/');
const env = {
  ...process.env,
  SITE: process.env.SITE || `https://${owner.toLowerCase()}.github.io`,
  BASE: process.env.BASE || `/${repo}`,
  PUBLIC_OCEANLAB_MODE: 'demo',
};
const r = spawnSync('npx', ['astro', 'build'], { stdio: 'inherit', env, shell: process.platform === 'win32' });
if (r.status !== 0) process.exit(r.status ?? 1);

// Pages es estático: el backend PHP no se publica (sigue en public/api/oceanlab/ del repositorio).
const api = new URL('../dist/api/', import.meta.url);
if (existsSync(api)) rmSync(api, { recursive: true, force: true });
console.log(`Listo: ${env.SITE}${env.BASE}/ (modo demo, datos sintéticos).`);
