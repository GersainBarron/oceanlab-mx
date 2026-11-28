// OceanLab MX · Acceso a datos. Dos modos, elegidos al compilar con PUBLIC_OCEANLAB_MODE:
//   demo (por omisión): datos SINTÉTICOS generados en el navegador (synthetic.ts). Sin backend.
//   api: la API PHP real (public/api/oceanlab/v1) con datos de Open-Meteo guardados en MySQL.
import { synthApi } from './synthetic';

export const MODE: 'demo' | 'api' = import.meta.env.PUBLIC_OCEANLAB_MODE === 'api' ? 'api' : 'demo';
export const BASE = import.meta.env.BASE_URL.replace(/\/?$/, '/');
// Ruta explícita a index.php: funciona aunque el servidor no aplique las reglas de reescritura.
const API_ROOT: string = import.meta.env.PUBLIC_OCEANLAB_API || `${BASE}api/oceanlab/v1/index.php`;
export const API_STATUS_URL = `${API_ROOT}?route=status`;

/** GET a una ruta de la API (p. ej. `/stations/acapulco/series&hours=24`). Lanza si falla. */
export async function getJson(path: string): Promise<any> {
  if (MODE === 'demo') {
    // Pequeña espera para que la interfaz se comporte igual que con red.
    await new Promise((r) => setTimeout(r, 30));
    return synthApi(path);
  }
  const r = await fetch(`${API_ROOT}?route=${path.replace(/^\//, '')}`, { headers: { Accept: 'application/json' } });
  if (!r.ok) throw new Error(String(r.status));
  return r.json();
}
