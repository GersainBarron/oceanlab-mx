// OceanLab MX · Generador de datos SINTÉTICOS para el modo demo (GitHub Pages, desarrollo local sin backend).
//
// Responde las mismas rutas y con la misma forma que la API PHP real (contrato 1.0.0), pero cada valor
// sale de fórmulas deterministas: ciclos diurnos, marea armónica, sistemas sinópticos y «ruido» suave
// hecho con sumas de senos sembradas por estación. Nada de esto es una medición ni un modelo científico.
// Todos los valores llevan data_class = 'SIMULATED' y source = 'oceanlab-synthetic'.
//
// Al ser determinista, el histórico, el valor actual y el pronóstico de una misma estación son coherentes
// entre sí, y dos visitantes ven lo mismo a la misma hora.
import catalog from '../../../public/api/oceanlab/lib/catalog.json';

export const SYNTH_SOURCE = 'oceanlab-synthetic';
const ATTRIBUTION = 'Datos sintéticos generados en el navegador · Synthetic data generated in the browser';
const CONTRACT = '1.0.0';
const STEP_MIN = 15; // el «histórico» sintético va en una rejilla de 15 min, como el cron real
const H = 3600_000;

type Station = (typeof catalog.stations)[number];
type Variable = (typeof catalog.variables)[number];
const STATIONS = catalog.stations as Station[];
const VARIABLES = catalog.variables as Variable[];
const VAR = Object.fromEntries(VARIABLES.map((v) => [v.code, v])) as Record<string, Variable>;

// ---------- utilidades deterministas ----------
function hash(s: string): number {
  let h = 2166136261;
  for (let i = 0; i < s.length; i++) h = Math.imul(h ^ s.charCodeAt(i), 16777619);
  return (h >>> 0) / 4294967296; // [0, 1)
}
/** Ruido suave en [-1, 1]: suma de senos con periodos y fases sembrados. `t` en horas. */
function smooth(seed: string, t: number, periods: number[]): number {
  let acc = 0, norm = 0;
  periods.forEach((p, i) => {
    const w = 1 / (i + 1);
    const ph = hash(`${seed}:${i}`) * 2 * Math.PI;
    const pp = p * (0.8 + 0.4 * hash(`${seed}:p${i}`));
    acc += w * Math.sin((2 * Math.PI * t) / pp + ph);
    norm += w;
  });
  return acc / norm;
}
const clamp = (v: number, lo: number, hi: number) => Math.min(hi, Math.max(lo, v));
const round = (v: number, d: number) => Math.round(v * 10 ** d) / 10 ** d;
const deg = (v: number) => ((v % 360) + 360) % 360;
const rad = Math.PI / 180;

/** Elevación solar aproximada (grados) para lat/lon y un instante. */
function solarElevation(lat: number, lon: number, ms: number): number {
  const d = new Date(ms);
  const start = Date.UTC(d.getUTCFullYear(), 0, 1);
  const doy = (ms - start) / 86400_000;
  const decl = -23.44 * Math.cos(((2 * Math.PI) / 365) * (doy + 10));
  const hourUtc = d.getUTCHours() + d.getUTCMinutes() / 60;
  const solarHour = hourUtc + lon / 15;
  const ha = (solarHour - 12) * 15;
  const s = Math.sin(lat * rad) * Math.sin(decl * rad) + Math.cos(lat * rad) * Math.cos(decl * rad) * Math.cos(ha * rad);
  return Math.asin(clamp(s, -1, 1)) / rad;
}
/** Hora solar local [0, 24). */
function solarHour(lon: number, ms: number): number {
  const d = new Date(ms);
  return (((d.getUTCHours() + d.getUTCMinutes() / 60 + lon / 15) % 24) + 24) % 24;
}

// ---------- el «océano» sintético ----------
// «Turbulencia» de minutos: hace que el demo se mueva a simple vista cada pocos segundos.
// Amplitud en la unidad canónica de cada variable y decimales con que se redondea.
const JITTER: Record<string, [number, number]> = {
  sst: [0.08, 2], air_temperature: [0.25, 1], relative_humidity: [1.2, 0], pressure_msl: [0.15, 1],
  wind_speed: [0.7, 2], wind_direction: [6, 0], wind_gusts: [1.2, 2], cloud_cover: [3, 0],
  shortwave_radiation: [18, 0], swell_wave_height: [0.06, 2], wind_wave_height: [0.05, 2], wave_height: [0.08, 2],
  wave_period: [0.25, 1], wave_direction: [4, 0], sea_level: [0.01, 2], current_speed: [0.025, 3], current_direction: [5, 0],
};

/** Valor sintético de una variable en una estación e instante (ms). Unidades canónicas del catálogo. */
export function synthValue(st: Station, code: string, ms: number): number | null {
  const v = baseValue(st, code, ms);
  const j = JITTER[code];
  if (v == null || !j || (code === 'shortwave_radiation' && v === 0)) return v;
  const n = smooth(`${st.code}:${code}:j`, ms / 60_000, [1.3, 3.1, 0.7]); // periodos de 1 a 3 minutos
  const out = v + j[0] * n;
  if (code.endsWith('_direction')) return round(deg(out), j[1]);
  const vr = VAR[code];
  return round(clamp(out, Math.max(vr?.physical_min ?? -Infinity, code === 'pressure_msl' || code === 'sst' || code === 'air_temperature' || code === 'sea_level' ? -Infinity : 0), vr?.physical_max ?? Infinity), j[1]);
}

function baseValue(st: Station, code: string, ms: number): number | null {
  const t = ms / H;
  const lat = st.latitude, lon = st.longitude;
  const k = st.code;
  const south = clamp((32 - lat) / 17, 0, 1); // 0 = Ensenada (frío, California), 1 = Chiapas (cálido)
  const diurnal = Math.cos(((solarHour(lon, ms) - 15) / 24) * 2 * Math.PI); // máximo ~15 h local

  // Sistemas sinópticos (frentes / nortes) que cruzan toda la costa con desfase según la longitud.
  const synoptic = smooth('synoptic', t + (lon + 105) * 0.6, [96, 160, 61]);
  const gustiness = 0.5 + 0.5 * smooth(`${k}:gust`, t, [9, 23, 5]);

  const windSpeed = () => {
    const base = 4 + 3 * south + (k === 'golfo-tehuantepec' ? 5 : 0); // Tehuantepec: chorro de viento
    const sea = 1.6 * Math.cos(((solarHour(lon, ms) - 16) / 24) * 2 * Math.PI); // brisa marina de la tarde
    return clamp(base + sea + 3.2 * smooth(`${k}:wind`, t, [30, 11, 70]) + 2.2 * Math.max(0, synoptic), 0.2, 30);
  };
  const windDir = () => {
    const base = k === 'golfo-tehuantepec' ? 10 : 300 - 40 * south; // NO en el norte, O-SO en el sur
    return deg(base + 55 * smooth(`${k}:wdir`, t, [40, 17]) + 25 * synoptic);
  };
  const swell = () => clamp(0.9 + 0.6 * south + 0.7 * smooth(`${k}:swell`, t, [120, 50, 200]) + 0.5 * Math.max(0, synoptic), 0.15, 6);
  const windSea = () => clamp(0.018 * windSpeed() ** 1.6 + 0.1, 0.05, 6);

  switch (code) {
    case 'sst':
      return round(18.5 + 11 * south + 0.6 * smooth(`${k}:sst`, t, [240, 500]) + 0.25 * diurnal, 1);
    case 'air_temperature':
      return round(16.5 + 10 * south + (2.6 + 1.2 * (1 - south)) * diurnal + 1.2 * smooth(`${k}:air`, t, [72, 31]) - 1.5 * Math.max(0, synoptic), 1);
    case 'relative_humidity': {
      const air = baseValue(st, 'air_temperature', ms)!;
      return round(clamp(88 - 2.2 * (air - (16.5 + 10 * south)) + 6 * smooth(`${k}:rh`, t, [19, 53]), 25, 100), 0);
    }
    case 'pressure_msl':
      return round(1013 + 1.1 * Math.cos(((solarHour(lon, ms) - 10) / 12) * 2 * Math.PI) - 6 * synoptic + 2 * smooth(`${k}:p`, t, [150, 300]), 1);
    case 'wind_speed':
      return round(windSpeed(), 2);
    case 'wind_direction':
      return round(windDir(), 0);
    case 'wind_gusts':
      return round(windSpeed() * (1.35 + 0.35 * gustiness), 2);
    case 'cloud_cover':
      return round(clamp(45 + 50 * smooth(`${k}:cloud`, t, [14, 37, 90]) + 25 * synoptic, 0, 100), 0);
    case 'precipitation': {
      const c = baseValue(st, 'cloud_cover', ms)!;
      const wet = smooth(`${k}:rain`, t, [8, 21]);
      return c > 85 && wet > 0.25 ? round((wet - 0.25) * 4 * south + 0.1, 1) : 0;
    }
    case 'shortwave_radiation': {
      const el = solarElevation(lat, lon, ms);
      if (el <= 0) return 0;
      const c = baseValue(st, 'cloud_cover', ms)! / 100;
      return round(1050 * Math.sin(el * rad) ** 1.15 * (1 - 0.72 * c ** 2), 0);
    }
    case 'swell_wave_height':
      return round(swell(), 2);
    case 'wind_wave_height':
      return round(windSea(), 2);
    case 'wave_height':
      return round(Math.hypot(swell(), windSea()), 2); // suma energética: Hs² = Hs_swell² + Hs_viento²
    case 'wave_period':
      return round(clamp(9 + 4 * smooth(`${k}:tp`, t, [80, 160]) + 1.2 * swell(), 4, 20), 1);
    case 'wave_direction':
      return round(deg(225 - 20 * south + 25 * smooth(`${k}:mwd`, t, [70, 150])), 0);
    case 'sea_level': {
      // Marea: constituyentes M2, S2, K1 y O1 con fases sembradas por estación (amplitudes de orden real).
      const amp = 0.35 + 0.35 * (1 - south);
      const c = (p: number, a: number, s: string) => a * Math.cos((2 * Math.PI * t) / p + hash(`${k}:${s}`) * 6.283);
      return round(0.6 + amp * (c(12.4206, 1, 'M2') + c(12, 0.45, 'S2') + c(23.9345, 0.55, 'K1') + c(25.8193, 0.38, 'O1')), 2);
    }
    case 'current_speed':
      return round(clamp(0.18 + 0.15 * south + 0.14 * smooth(`${k}:cur`, t, [12.42, 40, 90]) + 0.012 * windSpeed(), 0.01, 2), 3);
    case 'current_direction':
      return round(deg(150 - 40 * south + 60 * smooth(`${k}:cdir`, t, [12.42, 60])), 0);
    default:
      return null;
  }
}

/** Pronóstico sintético: el mismo «océano» más una desviación que crece con el horizonte. */
function synthForecast(st: Station, code: string, ms: number, issued: number): number | null {
  const v = synthValue(st, code, ms);
  if (v == null) return null;
  const hz = Math.max(0, (ms - issued) / H);
  const drift = smooth(`${st.code}:${code}:fc:${issued}`, ms / H, [18, 41]) * Math.sqrt(hz) * 0.06;
  const isDir = code.endsWith('_direction');
  const scale = isDir ? 90 : Math.max(Math.abs(v) * 0.15, 0.3);
  const out = v + drift * scale;
  if (isDir) return round(deg(out), 0);
  if (['relative_humidity', 'cloud_cover'].includes(code)) return round(clamp(out, 0, 100), 0);
  if (['shortwave_radiation', 'precipitation'].includes(code)) return v === 0 ? 0 : round(Math.max(0, out), 1);
  return round(Math.max(code === 'pressure_msl' || code === 'sst' || code === 'air_temperature' || code === 'sea_level' ? -Infinity : 0, out), 3);
}

// ---------- rutas de la API ----------
const iso = (ms: number) => new Date(ms).toISOString().replace(/\.\d{3}Z$/, 'Z');
const floorStep = (ms: number) => Math.floor(ms / (STEP_MIN * 60_000)) * STEP_MIN * 60_000;
const meta = (extra: Record<string, unknown> = {}) => ({ contract_version: CONTRACT, generated_at: iso(Date.now()), served_from: 'synthetic', synthetic: true, ...extra });

function valueRecord(st: Station, v: Variable, ms: number) {
  const value = synthValue(st, v.code, ms);
  return {
    variable: v.code, name_es: v.name_es, name_en: v.name_en, value, unit: v.canonical_unit,
    valid_at: iso(ms), ingested_at: iso(ms), data_class: 'SIMULATED', quality_flag: 'GOOD',
    availability: value == null ? 'UNAVAILABLE' : 'AVAILABLE', source: SYNTH_SOURCE, attribution: ATTRIBUTION,
    transform: 'sintético', original: { value, unit: v.canonical_unit }, model_cell: null,
  };
}
const stationInfo = (s: Station) => ({ code: s.code, name: s.name, station_type: s.station_type, latitude: s.latitude, longitude: s.longitude, timezone: s.timezone });

class SynthError extends Error {
  constructor(public status: number, public code: string, msg: string) { super(msg); }
}

/** Mismo contrato que GET /api/oceanlab/v1/index.php?route=<path>. `path` incluye los «&param=valor». */
export function synthApi(path: string): unknown {
  const [route, ...rest] = path.replace(/^\//, '').split('&');
  const q = new URLSearchParams(rest.join('&'));
  const parts = route.split('/').filter(Boolean);
  // «Ahora» avanza en pasos de 5 s para que la página se anime sin saturar el navegador.
  const now = Math.floor(Date.now() / 5000) * 5000;

  if (parts[0] === 'status') {
    const stepsSinceMidnight = Math.floor((now % 86400_000) / (STEP_MIN * 60_000));
    return {
      meta: meta(),
      data: {
        api: 'AVAILABLE', stations: STATIONS.length, database: 'SYNTHETIC', overall: 'SIMULATED', active_sources: 1, last_update: iso(now),
        records: { observations: STATIONS.length * VARIABLES.length * (96 * 30 + stepsSinceMidnight), forecasts: STATIONS.length * VARIABLES.length * 168, open_quality_events: 0 },
        sources: [{
          code: SYNTH_SOURCE, name: 'OceanLab synthetic generator', license: 'MIT', attribution: ATTRIBUTION, docs_url: null, enabled: true,
          update_interval_minutes: 0, last_run: iso(now), last_success: iso(now), last_status: 'ok', last_duration_ms: 0, latest_data: iso(now), state: 'SIMULATED',
        }],
        open_events: [],
      },
    };
  }
  if (parts[0] === 'sources') {
    return { meta: meta(), data: [{ code: SYNTH_SOURCE, name: 'OceanLab synthetic generator', license: 'MIT', attribution: ATTRIBUTION }] };
  }
  if (parts[0] === 'current') {
    return { meta: meta(), data: STATIONS.map((s) => ({ station: stationInfo(s), values: VARIABLES.map((v) => valueRecord(s, v, now)) })) };
  }
  if (parts[0] === 'stations' && !parts[1]) return { meta: meta(), data: STATIONS.map(stationInfo) };

  if (parts[0] === 'stations' && parts[1]) {
    const st = STATIONS.find((s) => s.code === parts[1]);
    if (!st) throw new SynthError(404, 'NOT_FOUND', 'Estación desconocida.');
    const sub = parts[2] ?? '';
    if (sub === '') return { meta: meta(), data: { ...stationInfo(st), variables: VARIABLES.map((v) => v.code) } };
    if (sub === 'current') return { meta: meta(), data: { station: stationInfo(st), values: VARIABLES.map((v) => valueRecord(st, v, now)) } };

    if (sub === 'series') {
      const hours = clamp(Number(q.get('hours') ?? 24) || 24, 1, 72);
      const from = now - hours * H;
      const data: Record<string, [string, number | null][]> = {};
      for (const v of VARIABLES) {
        const pts: [string, number | null][] = [];
        for (let ms = floorStep(from) + STEP_MIN * 60_000; ms < now; ms += STEP_MIN * 60_000) pts.push([iso(ms), synthValue(st, v.code, ms)]);
        pts.push([iso(now), synthValue(st, v.code, now)]);
        data[v.code] = pts;
      }
      return { meta: meta({ station: st.code, hours, from: iso(from), format: '[valid_at, value] en la unidad canónica de cada variable' }), data };
    }

    const v = VAR[q.get('variable') ?? ''];
    if (sub === 'historical') {
      if (!v) throw new SynthError(400, 'BAD_REQUEST', 'Variable desconocida.');
      const from = Math.max(Date.parse(q.get('from') ?? '') || now - 24 * H, now - 31 * 86400_000);
      const to = Math.min(Date.parse(q.get('to') ?? '') || now, now);
      const limit = clamp(Number(q.get('limit') ?? 500) || 500, 1, 2000);
      const page = Math.max(1, Number(q.get('page') ?? 1) || 1);
      const all: number[] = [];
      for (let ms = floorStep(from) + (floorStep(from) < from ? STEP_MIN * 60_000 : 0); ms <= to; ms += STEP_MIN * 60_000) all.push(ms);
      const slice = all.slice((page - 1) * limit, page * limit);
      return {
        meta: meta({ station: st.code, variable: v.code, unit: v.canonical_unit, from: iso(from), to: iso(to), page, limit, has_more: page * limit < all.length }),
        data: slice.map((ms) => ({ valid_at: iso(ms), value: synthValue(st, v.code, ms), data_class: 'SIMULATED', quality_flag: 'GOOD', source: SYNTH_SOURCE })),
      };
    }
    if (sub === 'forecast') {
      if (!v) throw new SynthError(400, 'BAD_REQUEST', 'Variable desconocida.');
      const issued = Math.floor(now / (6 * H)) * 6 * H; // una «corrida» cada 6 h
      const data = [];
      for (let h = 1; h <= 168; h++) {
        const ms = issued + h * H;
        if (ms <= now) continue;
        data.push({ valid_at: iso(ms), horizon_hours: h, value: synthForecast(st, v.code, ms, issued), source: SYNTH_SOURCE });
      }
      return {
        meta: meta({ station: st.code, variable: v.code, unit: v.canonical_unit, data_class: 'SIMULATED', issued_at: iso(issued), note: 'Pronóstico sintético. No es un pronóstico real. · Synthetic forecast, not a real forecast.' }),
        data,
      };
    }
  }
  throw new SynthError(404, 'NOT_FOUND', 'Ruta desconocida.');
}
