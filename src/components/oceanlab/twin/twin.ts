// OceanLab MX · Controlador del gemelo digital: modos en vivo, reproducción histórica y laboratorio.
// Une el motor físico (C++/wasm), el firmware virtual (C/wasm) y la escena 3D. Nada de esto se guarda
// como observación: la página lo marca siempre como SIMULACIÓN.
import { loadModules, PARAM, OUT, FW_IN, FW_P, FW_OUT, FW_STATES, type Modules } from './engine';
import { TwinScene, type View, type WaveComp } from './scene';

type Mode = 'live' | 'history' | 'lab';
type Sea = { hs: number; tp: number; waveFrom: number; wind: number; windFrom: number; current: number; currentTo: number; sst: number; air: number; pressure: number; solar: number };
type Buoy = { mass: number; diameter: number; damping: number; rho: number; capacity: number; sensors: number };
type Txt = Record<string, string>;

import { getJson } from '../../../lib/oceanlab/api';
const DT = 0.05; // subpaso común del motor y del firmware [s]
// Variable del catálogo → campo del mar
const MAP: Record<string, keyof Sea> = {
  wave_height: 'hs', wave_period: 'tp', wave_direction: 'waveFrom', wind_speed: 'wind', wind_direction: 'windFrom',
  current_speed: 'current', current_direction: 'currentTo', sst: 'sst', air_temperature: 'air', pressure_msl: 'pressure', shortwave_radiation: 'solar',
};
const DEFAULT_SEA: Sea = { hs: 1.5, tp: 10, waveFrom: 225, wind: 6, windFrom: 300, current: 0.2, currentTo: 120, sst: 28, air: 26, pressure: 1012, solar: 600 };
const DEFAULT_BUOY: Buoy = { mass: 1500, diameter: 3, damping: 0.08, rho: 1025, capacity: 1200, sensors: 2.5 };

export async function startTwin(root: HTMLElement, T: Txt) {
  const $ = <E extends Element = HTMLElement>(s: string) => root.querySelector(s) as unknown as E;
  const $$ = <E extends Element = HTMLElement>(s: string) => [...root.querySelectorAll(s)] as unknown as E[];
  const canvas = $<HTMLCanvasElement>('[data-tw-canvas]');
  const status = $('[data-tw-status]');
  let mods: Modules;
  try {
    mods = await loadModules();
  } catch {
    status.textContent = T.noWasm;
    return;
  }
  let scene: TwinScene;
  try {
    scene = new TwinScene(canvas);
  } catch {
    status.textContent = T.noWebgl;
    return;
  }
  status.textContent = '';
  const { engine: E, firmware: F } = mods;

  let mode: Mode = 'live';
  let sea: Sea = { ...DEFAULT_SEA };
  let buoy: Buoy = { ...DEFAULT_BUOY };
  let seed = 20261128;
  let speed = 1;
  let station = '';
  let stationName = '';
  let liveValues: Record<string, { value: number | null; data_class: string; valid_at: string | null }> = {};
  let liveSea: Sea | null = null;
  const missing = new Set<string>();

  // ---------- parámetros ----------
  function pushParams(full: boolean) {
    E.ol_set(PARAM.hs, Math.max(0, sea.hs)); E.ol_set(PARAM.tp, Math.max(2, sea.tp)); E.ol_set(PARAM.waveFrom, sea.waveFrom);
    E.ol_set(PARAM.wind, Math.max(0, sea.wind)); E.ol_set(PARAM.windFrom, sea.windFrom);
    E.ol_set(PARAM.current, Math.max(0, sea.current)); E.ol_set(PARAM.currentTo, sea.currentTo);
    E.ol_set(PARAM.rho, buoy.rho); E.ol_set(PARAM.mass, buoy.mass); E.ol_set(PARAM.diameter, buoy.diameter); E.ol_set(PARAM.damping, buoy.damping);
    E.ol_set(PARAM.nWaves, 32); E.ol_set(PARAM.seed, seed);
    if (full) E.ol_reset(); else E.ol_retune();
    const waves: WaveComp[] = [];
    for (let i = 0; i < E.ol_wave_count(); i++) waves.push({ a: E.ol_wave(i, 0), omega: E.ol_wave(i, 1), k: E.ol_wave(i, 2), dir: E.ol_wave(i, 3), phase: E.ol_wave(i, 4) });
    scene.setWaves(waves);
    scene.setDaylight(sea.solar);
    F.fw_set(FW_P.capacity, buoy.capacity); F.fw_set(FW_P.sensors, buoy.sensors);
    F.fw_input(FW_IN.sst, sea.sst); F.fw_input(FW_IN.air, sea.air); F.fw_input(FW_IN.pressure, sea.pressure);
    F.fw_input(FW_IN.wind, sea.wind); F.fw_input(FW_IN.solar, sea.solar);
    renderInputs();
  }
  function resetAll() { F.fw_reset(seed); pushParams(true); vzPrev = E.ol_get(OUT.vz); hist.length = 0; }

  // ---------- modo en vivo ----------
  function seaFromValues(vals: typeof liveValues): Sea {
    const s: Sea = { ...DEFAULT_SEA };
    missing.clear();
    for (const [code, key] of Object.entries(MAP)) {
      const v = vals[code]?.value;
      if (typeof v === 'number') s[key] = v; else missing.add(code);
    }
    return s;
  }
  window.addEventListener('oceanlab:station', (e) => {
    const d = (e as CustomEvent).detail as { code: string; name: string; values: typeof liveValues };
    const changed = d.code !== station;
    station = d.code; stationName = d.name; liveValues = d.values;
    liveSea = seaFromValues(d.values);
    if (mode === 'live') { sea = { ...liveSea }; changed ? resetAll() : pushParams(false); }
    if (mode === 'history' && changed) loadHistory();
    $('[data-tw-station]').textContent = stationName;
  });

  // ---------- modo histórico ----------
  let histSeries: Record<string, { t: number; v: number }[]> = {};
  let histT0 = 0, histPos = 0, histPlaying = false;
  const dateInput = $<HTMLInputElement>('[data-tw-date]');
  const slider = $<HTMLInputElement>('[data-tw-time]');
  const today = new Date();
  dateInput.max = today.toISOString().slice(0, 10);
  dateInput.min = new Date(today.getTime() - 30 * 86400_000).toISOString().slice(0, 10);
  dateInput.value = new Date(today.getTime() - 86400_000).toISOString().slice(0, 10); // ayer: un día completo de datos
  async function loadHistory() {
    if (!station) return;
    const day = dateInput.value;
    const from = `${day}T00:00:00Z`, to = `${day}T23:59:59Z`;
    histT0 = Date.parse(from);
    $('[data-tw-hstatus]').textContent = T.loading;
    histSeries = {};
    await Promise.all(Object.keys(MAP).map(async (code) => {
      try {
        const j = await getJson(`stations/${station}/historical&variable=${code}&from=${from}&to=${to}&limit=200`);
        histSeries[code] = j.data.map((x: any) => ({ t: Date.parse(x.valid_at), v: x.value }));
      } catch { /* sin datos */ }
    }));
    const n = Object.values(histSeries).reduce((a, s) => a + s.length, 0);
    $('[data-tw-hstatus]').textContent = n ? '' : T.noHistoryDay;
    applyHistory(true);
  }
  function valueAt(code: string, t: number): number | null {
    const s = histSeries[code];
    if (!s?.length || t < s[0].t - 1800_000 || t > s[s.length - 1].t + 1800_000) return null;
    let best = s[0];
    for (const p of s) if (Math.abs(p.t - t) < Math.abs(best.t - t)) best = p;
    return Math.abs(best.t - t) <= 1800_000 ? best.v : null; // sin datos a ±30 min ⇒ no se inventa
  }
  let lastHistKey = '';
  function applyHistory(force = false) {
    const t = histT0 + histPos * 3600_000;
    const s: Sea = { ...DEFAULT_SEA };
    missing.clear();
    for (const [code, key] of Object.entries(MAP)) { const v = valueAt(code, t); if (v === null) missing.add(code); else s[key] = v; }
    const key = JSON.stringify(s);
    if (!force && key === lastHistKey) return;
    lastHistKey = key;
    sea = s;
    force ? resetAll() : pushParams(false);
    $('[data-tw-clock]').textContent = new Intl.DateTimeFormat(T.locale, { dateStyle: 'medium', timeStyle: 'short', timeZone: 'UTC' }).format(new Date(t)) + ' UTC';
  }
  dateInput.addEventListener('change', loadHistory);
  slider.addEventListener('input', () => { histPos = Number(slider.value); applyHistory(); });
  $('[data-tw-play]').addEventListener('click', (e) => {
    histPlaying = !histPlaying;
    (e.currentTarget as HTMLElement).setAttribute('aria-pressed', String(histPlaying));
    (e.currentTarget as HTMLElement).textContent = histPlaying ? T.pause : T.play;
  });

  // ---------- laboratorio ----------
  const LAB: { key: string; obj: 'sea' | 'buoy'; min: number; max: number; step: number }[] = [
    { key: 'hs', obj: 'sea', min: 0, max: 8, step: 0.1 }, { key: 'tp', obj: 'sea', min: 3, max: 20, step: 0.5 },
    { key: 'waveFrom', obj: 'sea', min: 0, max: 359, step: 1 }, { key: 'wind', obj: 'sea', min: 0, max: 35, step: 0.5 },
    { key: 'windFrom', obj: 'sea', min: 0, max: 359, step: 1 }, { key: 'current', obj: 'sea', min: 0, max: 2, step: 0.05 },
    { key: 'currentTo', obj: 'sea', min: 0, max: 359, step: 1 }, { key: 'solar', obj: 'sea', min: 0, max: 1100, step: 10 },
    { key: 'mass', obj: 'buoy', min: 300, max: 6000, step: 50 }, { key: 'diameter', obj: 'buoy', min: 1, max: 6, step: 0.1 },
    { key: 'damping', obj: 'buoy', min: 0, max: 0.5, step: 0.01 }, { key: 'rho', obj: 'buoy', min: 1000, max: 1035, step: 0.5 },
    { key: 'capacity', obj: 'buoy', min: 20, max: 3000, step: 10 }, { key: 'sensors', obj: 'buoy', min: 0.2, max: 30, step: 0.1 },
  ];
  const labBox = $('[data-tw-lab]');
  labBox.innerHTML = LAB.map((p) => `<label class="tw-slider"><span>${T['p_' + p.key]}</span>
    <input type="range" data-k="${p.key}" data-o="${p.obj}" min="${p.min}" max="${p.max}" step="${p.step}">
    <output class="mono" data-v="${p.key}"></output></label>`).join('');
  function syncSliders() {
    for (const p of LAB) {
      const v = (p.obj === 'sea' ? sea : buoy)[p.key as never] as number;
      const inp = labBox.querySelector<HTMLInputElement>(`input[data-k="${p.key}"]`)!;
      inp.value = String(v);
      labBox.querySelector(`output[data-v="${p.key}"]`)!.textContent = fmt(v, p.step < 1 ? 2 : 0);
    }
  }
  labBox.addEventListener('input', (e) => {
    const inp = e.target as HTMLInputElement;
    if (!inp.dataset.k) return;
    const v = Number(inp.value);
    if (inp.dataset.o === 'sea') (sea as any)[inp.dataset.k] = v; else (buoy as any)[inp.dataset.k] = v;
    labBox.querySelector(`output[data-v="${inp.dataset.k}"]`)!.textContent = fmt(v, Number(inp.step) < 1 ? 2 : 0);
    // Cambiar la boya exige reiniciar su estado; cambiar el mar solo reajusta el espectro.
    inp.dataset.o === 'buoy' && ['mass', 'diameter', 'rho'].includes(inp.dataset.k) ? pushParams(true) : pushParams(false);
  });
  $('[data-tw-export]').addEventListener('click', () => {
    const cfg = { oceanlab: 'gemelo-digital', version: 1, data_class: 'SIMULATED', seed, sea, buoy, exported_at: new Date().toISOString() };
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([JSON.stringify(cfg, null, 2)], { type: 'application/json' }));
    a.download = `oceanlab-experimento-${Date.now()}.json`;
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
  });
  $<HTMLInputElement>('[data-tw-import]').addEventListener('change', async (e) => {
    const f = (e.target as HTMLInputElement).files?.[0];
    if (!f || f.size > 20_000) return;
    try {
      const j = JSON.parse(await f.text());
      if (j?.oceanlab !== 'gemelo-digital') throw new Error();
      for (const k of Object.keys(DEFAULT_SEA)) if (typeof j.sea?.[k] === 'number' && Number.isFinite(j.sea[k])) (sea as any)[k] = j.sea[k];
      for (const k of Object.keys(DEFAULT_BUOY)) if (typeof j.buoy?.[k] === 'number' && Number.isFinite(j.buoy[k])) (buoy as any)[k] = j.buoy[k];
      if (Number.isInteger(j.seed) && j.seed > 0) seed = j.seed;
      for (const p of LAB) { const o = p.obj === 'sea' ? sea : buoy; (o as any)[p.key] = Math.min(p.max, Math.max(p.min, (o as any)[p.key])); }
      syncSliders();
      resetAll();
      status.textContent = T.imported;
    } catch { status.textContent = T.badFile; }
  });
  $('[data-tw-reset]').addEventListener('click', () => { if (mode === 'lab') { sea = { ...DEFAULT_SEA }; buoy = { ...DEFAULT_BUOY }; syncSliders(); } resetAll(); });

  // ---------- modos y vistas ----------
  function setMode(m: Mode) {
    mode = m;
    $$<HTMLButtonElement>('[data-tw-mode]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.twMode === m)));
    $('[data-tw-panel-history]').hidden = m !== 'history';
    $('[data-tw-panel-lab]').hidden = m !== 'lab';
    root.dataset.mode = m;
    if (m === 'live') { sea = liveSea ? { ...liveSea } : { ...DEFAULT_SEA }; if (!liveSea) missing.add('*'); resetAll(); }
    if (m === 'history') loadHistory();
    if (m === 'lab') { missing.clear(); syncSliders(); resetAll(); }
  }
  $$<HTMLButtonElement>('[data-tw-mode]').forEach((b) => b.addEventListener('click', () => setMode(b.dataset.twMode as Mode)));
  $<HTMLSelectElement>('[data-tw-view]').addEventListener('change', (e) => { scene.setView((e.target as HTMLSelectElement).value as View); updateLabels(); });
  $<HTMLSelectElement>('[data-tw-speed]').addEventListener('change', (e) => { speed = Number((e.target as HTMLSelectElement).value); });

  // ---------- lecturas ----------
  const fmt = (v: number | null, d = 2) => (v === null || !Number.isFinite(v) ? '—' : new Intl.NumberFormat(T.locale, { maximumFractionDigits: d, minimumFractionDigits: 0 }).format(v));
  const deg = (r: number) => (r * 180) / Math.PI;
  // Distintivo EN VIVO: solo en modo en vivo y solo si la estación tiene valores frescos (no HISTORICAL).
  function renderLive() {
    const fresh = Object.values(liveValues).filter((v) => typeof v?.value === 'number' && v.data_class !== 'HISTORICAL');
    const on = mode === 'live' && fresh.length > 0;
    root.dataset.live = on ? 'on' : 'off';
    const el = $('[data-tw-live]');
    el.hidden = !on;
    if (on) {
      const last = fresh.map((v) => (v.valid_at ? Date.parse(v.valid_at) : 0)).reduce((a, b) => Math.max(a, b), 0);
      const hhmm = last ? new Intl.DateTimeFormat(T.locale, { hour: '2-digit', minute: '2-digit' }).format(new Date(last)) : '';
      $('[data-tw-live-text]').textContent = `${T.live} · ${T.liveFed} ${stationName}${hhmm ? ' · ' + hhmm : ''}`;
    }
  }
  function renderInputs() {
    renderLive();
    const rows: [string, string, string][] = [
      [T.p_hs, fmt(sea.hs), 'm'], [T.p_tp, fmt(sea.tp, 1), 's'], [T.p_waveFrom, fmt(sea.waveFrom, 0), '°'],
      [T.p_wind, fmt(sea.wind, 1), 'm/s'], [T.p_windFrom, fmt(sea.windFrom, 0), '°'], [T.p_current, fmt(sea.current), 'm/s'], [T.p_currentTo, fmt(sea.currentTo, 0), '°'],
    ];
    const src = mode === 'lab' ? T.srcLab : mode === 'history' ? T.srcHistory : T.srcLive;
    $('[data-tw-inputs]').innerHTML = rows.map(([k, v, u]) => `<span>${k}</span><span class="mono">${v} ${u}</span>`).join('');
    const miss = [...missing].filter((m) => m !== '*');
    $('[data-tw-src]').textContent = src + (missing.has('*') ? ' ' + T.noLive : miss.length ? ` ${T.missing}: ${miss.join(', ')}` : '');
  }

  const hist: { t: number; z: number; eta: number }[] = [];
  const plot = $<HTMLCanvasElement>('[data-tw-plot]');
  function drawPlot() {
    const ctx = plot.getContext('2d');
    if (!ctx) return;
    const r = plot.getBoundingClientRect();
    const dpr = Math.min(2, devicePixelRatio || 1);
    if (plot.width !== Math.round(r.width * dpr)) { plot.width = Math.round(r.width * dpr); plot.height = Math.round(r.height * dpr); }
    const W = plot.width, H = plot.height;
    ctx.clearRect(0, 0, W, H);
    if (hist.length < 2) return;
    const t1 = hist[hist.length - 1].t, t0 = t1 - 30;
    const amp = Math.max(0.2, ...hist.map((h) => Math.max(Math.abs(h.z), Math.abs(h.eta))));
    ctx.strokeStyle = '#1f3a63'; ctx.lineWidth = 1 * dpr;
    ctx.beginPath(); ctx.moveTo(0, H / 2); ctx.lineTo(W, H / 2); ctx.stroke();
    const line = (key: 'z' | 'eta', color: string, dash: number[]) => {
      ctx.strokeStyle = color; ctx.lineWidth = 2 * dpr; ctx.setLineDash(dash.map((d) => d * dpr));
      ctx.beginPath();
      hist.forEach((h, i) => { const x = ((h.t - t0) / 30) * W, y = H / 2 - (h[key] / amp) * (H / 2 - 4 * dpr); i ? ctx.lineTo(x, y) : ctx.moveTo(x, y); });
      ctx.stroke(); ctx.setLineDash([]);
    };
    line('eta', '#f0b45e', [5, 4]);
    line('z', '#5fd4e6', []);
  }

  function renderReadouts() {
    const g = (i: number) => E.ol_get(i);
    const tilt = Math.hypot(g(OUT.tiltE), g(OUT.tiltN));
    $('[data-tw-phys]').innerHTML = [
      [T.r_z, `${fmt(g(OUT.z))} m`], [T.r_eta, `${fmt(g(OUT.eta))} m`], [T.r_tilt, `${fmt(deg(tilt), 1)}°`],
      [T.r_yaw, `${fmt((deg(g(OUT.yaw)) + 360) % 360, 0)}°`], [T.r_hs, `${fmt(g(OUT.hs))} m`], [T.r_draft, `${fmt(g(OUT.draft), 2)} m`],
      [T.r_tn, `${fmt(g(OUT.tHeave), 2)} s`], [T.r_tp, `${fmt(g(OUT.tPitch), 2)} s`],
    ].map(([k, v]) => `<span>${k}</span><span class="mono">${v}</span>`).join('');
    const f = (i: number) => F.fw_get(i);
    const st = FW_STATES[f(FW_OUT.state)] ?? '—';
    const pktLen = F.fw_packet_len();
    const hex = Array.from({ length: pktLen }, (_, i) => F.fw_packet_byte(i).toString(16).padStart(2, '0')).join(' ');
    $('[data-tw-fw]').innerHTML = [
      [T.f_state, st], [T.f_battery, `${fmt(f(FW_OUT.batteryPct), 1)} % (${fmt(f(FW_OUT.batteryWh), 0)} Wh)`],
      [T.f_power, `${fmt(f(FW_OUT.solarW), 1)} W / ${fmt(f(FW_OUT.loadW), 1)} W`],
      [T.f_sst, `${fmt(f(FW_OUT.sstRaw))} → ${fmt(f(FW_OUT.sstFilt))} °C`], [T.f_air, `${fmt(f(FW_OUT.airRaw))} → ${fmt(f(FW_OUT.airFilt))} °C`],
      [T.f_p, `${fmt(f(FW_OUT.pRaw))} → ${fmt(f(FW_OUT.pFilt))} hPa`], [T.f_wind, `${fmt(f(FW_OUT.windRaw))} → ${fmt(f(FW_OUT.windFilt))} m/s`],
      [T.f_hs, `${fmt(f(FW_OUT.hsEst))} m (${T.f_model} ${fmt(g(OUT.hs))} m)`],
      [T.f_packets, `${fmt(f(FW_OUT.packets), 0)} · ${T.f_uptime} ${fmt(f(FW_OUT.uptime) / 60, 1)} min`],
    ].map(([k, v]) => `<span>${k}</span><span class="mono">${v}</span>`).join('');
    $('[data-tw-pkt]').textContent = hex || '—';
    root.dataset.fwstate = st;
  }

  const LABELS: [string, string][] = [
    ['antenna', T.l_antenna], ['light', T.l_light], ['anemometer', T.l_anemometer], ['solar', T.l_solar],
    ['hull', T.l_hull], ['ctd', T.l_ctd], ['battery', T.l_battery], ['electronics', T.l_electronics],
  ];
  const labelBox = $('[data-tw-labels]');
  labelBox.innerHTML = LABELS.map(([k, t]) => `<span class="tw-label" data-l="${k}">${t}</span>`).join('');
  function updateLabels() {
    const show = scene.getView() === 'instruments' || scene.getView() === 'cutaway';
    labelBox.hidden = !show;
    if (!show) return;
    for (const [k] of LABELS) {
      const el = labelBox.querySelector<HTMLElement>(`[data-l="${k}"]`)!;
      const obj = scene.anchors[k];
      if (!obj) { el.hidden = true; continue; }
      const [x, y, vis] = scene.screenOf(obj);
      const internal = k === 'battery' || k === 'electronics';
      el.hidden = !vis || (internal && scene.getView() !== 'cutaway');
      el.style.transform = `translate(${x.toFixed(0)}px, ${y.toFixed(0)}px)`;
    }
  }

  // ---------- bucle ----------
  let vzPrev = 0, last = performance.now(), acc = 0, visible = true, hudT = 0;
  const reduced = matchMedia('(prefers-reduced-motion: reduce)').matches;
  const io = new IntersectionObserver((es) => { visible = es.some((e) => e.isIntersecting); if (visible) { last = performance.now(); requestAnimationFrame(frame); } }, { threshold: 0.05 });
  io.observe(canvas);
  new ResizeObserver(() => scene.resize()).observe(canvas);

  function stepSim(simDt: number) {
    acc += simDt;
    let n = 0;
    while (acc >= DT && n < 4000) { // tope para no congelar la página con velocidades altas
      E.ol_step(DT);
      const vz = E.ol_get(OUT.vz);
      F.fw_input(FW_IN.acc, (vz - vzPrev) / DT); // aceleración vertical que «siente» el acelerómetro
      vzPrev = vz;
      F.fw_tick(DT);
      acc -= DT; n++;
    }
    if (n >= 4000) acc = 0;
  }

  function frame(now: number) {
    if (!visible) return;
    const dt = Math.min(0.25, (now - last) / 1000); // tras una pausa larga no se intenta «alcanzar» el tiempo perdido
    last = now;
    if (mode === 'history' && histPlaying) {
      histPos = Math.min(23.75, histPos + dt * 0.5 * speed); // 1 h de datos cada 2 s × velocidad
      slider.value = String(histPos);
      applyHistory();
      if (histPos >= 23.75) { histPlaying = false; $('[data-tw-play]').textContent = T.play; }
    }
    stepSim(dt * (mode === 'history' ? 1 : speed));
    const t = E.ol_get(OUT.t), z = E.ol_get(OUT.z);
    const wTo = ((sea.windFrom + 180) * Math.PI) / 180, cTo = (sea.currentTo * Math.PI) / 180;
    const fw = 0.5 * 1.225 * 1.0 * 1.6 * sea.wind * sea.wind;
    const draft = E.ol_get(OUT.draft);
    const fc = 0.5 * buoy.rho * 1.0 * buoy.diameter * draft * sea.current * sea.current;
    scene.setPose(t, z, E.ol_get(OUT.tiltE), E.ol_get(OUT.tiltN), E.ol_get(OUT.yaw), {
      wind: [fw * Math.sin(wTo), fw * Math.cos(wTo)], current: [fc * Math.sin(cTo), fc * Math.cos(cTo)], buoyancy: buoy.mass * 9.81,
    });
    hist.push({ t, z, eta: E.ol_get(OUT.eta) });
    while (hist.length && hist[0].t < t - 30) hist.shift();
    scene.render();
    updateLabels();
    if (now - hudT > 250) { hudT = now; renderReadouts(); drawPlot(); root.dataset.simt = t.toFixed(1); }
    if (!reduced || mode === 'lab') requestAnimationFrame(frame);
    else setTimeout(() => requestAnimationFrame(frame), 250); // movimiento reducido: 4 cuadros por segundo
  }

  setMode('live');
  window.dispatchEvent(new CustomEvent('oceanlab:twin-ready'));
  requestAnimationFrame(frame);
}
