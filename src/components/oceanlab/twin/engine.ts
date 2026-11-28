// OceanLab MX · Envoltorio TypeScript de los módulos WebAssembly (motor físico y firmware virtual).
// Los índices son el contrato con engine/api.cpp y firmware/firmware.h.

export const PARAM = {
  hs: 0, tp: 1, waveFrom: 2, spread: 3, wind: 4, windFrom: 5, current: 6, currentTo: 7, rho: 8,
  mass: 9, diameter: 10, damping: 11, gm: 12, gyradius: 13, mastArea: 14, mastArm: 15, nWaves: 16, seed: 17,
} as const;
export const OUT = { t: 0, z: 1, vz: 2, tiltE: 3, tiltN: 4, yaw: 5, eta: 6, hs: 7, draft: 8, tHeave: 9, tPitch: 10, energy: 11 } as const;

export const FW_IN = { sst: 0, air: 1, pressure: 2, wind: 3, acc: 4, solar: 5 } as const;
export const FW_P = { capacity: 0, panel: 1, base: 2, sensors: 3, radio: 4, txSeconds: 5, txPeriod: 6, low: 7, resume: 8, noise: 9 } as const;
export const FW_OUT = {
  state: 0, batteryPct: 1, batteryWh: 2, solarW: 3, loadW: 4, sstRaw: 5, sstFilt: 6, airRaw: 7, airFilt: 8, pRaw: 9, pFilt: 10,
  windRaw: 11, windFilt: 12, accRaw: 13, heaveEst: 14, hsEst: 15, packets: 16, uptime: 17, faults: 18,
} as const;
export const FW_STATES = ['BOOT', 'SAMPLING', 'TRANSMIT', 'LOW_POWER', 'FAULT'] as const;

type EngineExports = {
  ol_set(id: number, v: number): void; ol_reset(): void; ol_retune(): void; ol_step(dt: number): void; ol_get(id: number): number;
  ol_wave_count(): number; ol_wave(i: number, f: number): number; ol_eta(x: number, y: number, t: number): number;
};
type FirmwareExports = {
  fw_reset(seed: number): void; fw_set(id: number, v: number): void; fw_input(id: number, v: number): void; fw_tick(dt: number): void;
  fw_get(id: number): number; fw_packet_len(): number; fw_packet_byte(i: number): number;
};

async function load<T>(url: string, env: Record<string, (...a: number[]) => number>): Promise<T> {
  const res = await fetch(url);
  if (!res.ok) throw new Error(`${url}: ${res.status}`);
  const bytes = await res.arrayBuffer();
  const { instance } = await WebAssembly.instantiate(bytes, { env });
  return instance.exports as unknown as T;
}

export async function loadModules(base = `${import.meta.env.BASE_URL.replace(/\/?$/, '/')}oceanlab/wasm/`) {
  const math = { sin: Math.sin, cos: Math.cos, exp: Math.exp, pow: Math.pow, atan2: Math.atan2, log: Math.log };
  const [engine, firmware] = await Promise.all([
    load<EngineExports>(base + 'buoy.wasm', math),
    load<FirmwareExports>(base + 'firmware.wasm', math),
  ]);
  return { engine, firmware };
}
export type Modules = Awaited<ReturnType<typeof loadModules>>;
