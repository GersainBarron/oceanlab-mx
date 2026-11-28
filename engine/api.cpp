// OceanLab MX · Interfaz C del motor para WebAssembly: una sola boya, sin memoria dinámica.
#include "buoy.hpp"

#define EXPORT(name) extern "C" __attribute__((export_name(name)))

static ol::Buoy B;

// Parámetros por índice (el orden es el contrato con engine.ts; ver PARAM_IDS allí).
EXPORT("ol_set") void ol_set(int id, double v) {
    ol::Params& p = B.p;
    switch (id) {
        case 0: p.hs = v; break;            case 1: p.tp = v; break;
        case 2: p.wave_from_deg = v; break; case 3: p.spread_s = v; break;
        case 4: p.wind_speed = v; break;    case 5: p.wind_from_deg = v; break;
        case 6: p.current_speed = v; break; case 7: p.current_to_deg = v; break;
        case 8: p.rho = v; break;           case 9: p.mass = v; break;
        case 10: p.diameter = v; break;     case 11: p.damping = v; break;
        case 12: p.gm = v; break;           case 13: p.gyradius = v; break;
        case 14: p.mast_area = v; break;    case 15: p.mast_arm = v; break;
        case 16: p.n_waves = static_cast<int>(v); break;
        case 17: p.seed = static_cast<unsigned>(v); break;
        default: break;
    }
}
EXPORT("ol_reset") void ol_reset() { B.reset(); }
EXPORT("ol_retune") void ol_retune() { B.buildSpectrum(); } // cambia el mar sin reiniciar la boya
EXPORT("ol_step") void ol_step(double dt) { B.step(dt); }

// Estado: 0 t, 1 z, 2 vz, 3 inclinación x (este), 4 inclinación y (norte), 5 guiñada [rad], 6 η en la boya,
// 7 Hs del espectro, 8 calado, 9 periodo natural de arfada, 10 periodo natural de cabeceo, 11 energía de arfada relativa.
EXPORT("ol_get") double ol_get(int id) {
    const ol::State& s = B.s;
    switch (id) {
        case 0: return s.t;   case 1: return s.z;  case 2: return s.vz;
        case 3: return s.px;  case 4: return s.py; case 5: return s.yaw;
        case 6: return B.eta(0, 0, s.t);
        case 7: return B.hsFromSpectrum();
        case 8: return B.draft();
        case 9: return 2 * ol::PI * ol::msqrt(B.totalHeaveMass() / B.kHeave());
        case 10: return 2 * ol::PI * ol::msqrt(B.inertiaPitch() / B.kPitch());
        case 11: { double sx, sy, dsx, dsy, de; B.slope(0, 0, s.t, sx, sy, dsx, dsy, de); return B.heaveEnergy(B.eta(0, 0, s.t), de); }
        default: return 0;
    }
}
EXPORT("ol_wave_count") int ol_wave_count() { return B.nw; }
// Componente i: 0 amplitud, 1 ω, 2 k, 3 dirección de propagación [rad desde el norte], 4 fase.
EXPORT("ol_wave") double ol_wave(int i, int f) {
    if (i < 0 || i >= B.nw) return 0;
    const ol::Wave& w = B.waves[i];
    switch (f) { case 0: return w.a; case 1: return w.omega; case 2: return w.k; case 3: return w.dir; case 4: return w.phase; default: return 0; }
}
EXPORT("ol_eta") double ol_eta(double x, double y, double t) { return B.eta(x, y, t); }
