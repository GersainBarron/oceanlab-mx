// OceanLab MX · Pruebas del generador sintético (modo demo). Ejecutar: npm run test:synthetic
import { describe, expect, it } from 'vitest';
import catalog from '../public/api/oceanlab/lib/catalog.json';
import { synthApi, synthValue, SYNTH_SOURCE } from '../src/lib/oceanlab/synthetic';

const ST = catalog.stations;
const api = (p: string) => synthApi(p) as any;

describe('generador sintético', () => {
  it('cada valor está dentro de los límites físicos del catálogo', () => {
    const t0 = Date.UTC(2026, 0, 1);
    for (const s of ST) for (const v of catalog.variables) for (let h = 0; h < 24 * 30; h += 7) {
      const x = synthValue(s as any, v.code, t0 + h * 3600_000);
      expect(x, `${s.code}/${v.code}`).not.toBeNull();
      expect(x!).toBeGreaterThanOrEqual(v.physical_min);
      expect(x!).toBeLessThanOrEqual(v.physical_max);
    }
  });
  it('es determinista', () => {
    const t = Date.UTC(2026, 5, 1, 12);
    expect(synthValue(ST[0] as any, 'sst', t)).toBe(synthValue(ST[0] as any, 'sst', t));
  });
  it('el sur es más cálido que el norte y no hay sol de noche', () => {
    const t = Date.UTC(2026, 10, 28, 20);
    const ens = ST.find((s) => s.code === 'ensenada')!, chi = ST.find((s) => s.code === 'puerto-chiapas')!;
    expect(synthValue(chi as any, 'sst', t)!).toBeGreaterThan(synthValue(ens as any, 'sst', t)! + 5);
    expect(synthValue(ens as any, 'shortwave_radiation', Date.UTC(2026, 10, 28, 10))).toBe(0); // 2 a. m. en Ensenada
  });
  it('todas las respuestas se marcan como SIMULATED y nunca como dato real', () => {
    const cur = api('current');
    expect(cur.meta.synthetic).toBe(true);
    expect(cur.data).toHaveLength(ST.length);
    for (const st of cur.data) for (const v of st.values) {
      expect(v.data_class).toBe('SIMULATED');
      expect(v.source).toBe(SYNTH_SOURCE);
    }
    expect(api('status').data.overall).toBe('SIMULATED');
  });
  it('respeta el contrato de la API: series, histórico paginado y pronóstico', () => {
    const series = api('stations/acapulco/series&hours=24');
    expect(Object.keys(series.data)).toHaveLength(catalog.variables.length);
    expect(series.data.sst.length).toBeGreaterThan(90);
    const to = new Date(), from = new Date(to.getTime() - 86400_000);
    const h = api(`stations/acapulco/historical&variable=sst&from=${from.toISOString()}&to=${to.toISOString()}&limit=50&page=1`);
    expect(h.data).toHaveLength(50);
    expect(h.meta.has_more).toBe(true);
    const fc = api('stations/acapulco/forecast&variable=wave_height');
    expect(fc.data.length).toBeGreaterThan(100);
    expect(Date.parse(fc.data[0].valid_at)).toBeGreaterThan(Date.now() - 5000);
  });
  it('rutas o estaciones desconocidas fallan como la API real', () => {
    expect(() => api('nada')).toThrow();
    expect(() => api('stations/atlantida/current')).toThrow();
  });
});
