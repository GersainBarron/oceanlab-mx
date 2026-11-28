// OceanLab MX · Motor físico de la boya: implementación. Ver buoy.hpp.
#include "buoy.hpp"

namespace ol {

namespace {
constexpr double DEG = PI / 180.0;

// Generador congruencial lineal: fases reproducibles con la misma semilla en cualquier plataforma.
struct Lcg {
    unsigned s;
    double next() { s = s * 1664525u + 1013904223u; return (s >> 8) * (1.0 / 16777216.0); }
};

// Espectro JONSWAP sin normalizar (la escala se fija después para que Hs sea exacto).
double jonswap(double w, double wp) {
    const double sigma = w <= wp ? 0.07 : 0.09;
    const double r = mexp(-((w - wp) * (w - wp)) / (2.0 * sigma * sigma * wp * wp));
    return mpow(w, -5.0) * mexp(-1.25 * mpow(wp / w, 4.0)) * mpow(3.3, r);
}

void add(State& a, const State& b, double h) {
    a.t += b.t * h; a.z += b.z * h; a.vz += b.vz * h; a.px += b.px * h; a.vpx += b.vpx * h; a.py += b.py * h; a.vpy += b.vpy * h; a.yaw += b.yaw * h;
}
double wrapPi(double a) {
    while (a > PI) a -= 2 * PI;
    while (a < -PI) a += 2 * PI;
    return a;
}
} // namespace

void Buoy::reset() {
    buildSpectrum();
    s = State{};
    s.yaw = (p.wind_from_deg) * DEG; // la boya arranca orientada al viento
    // Equilibrio estático de inclinación bajo viento y corriente.
    double mx, my;
    steadyMoments(mx, my);
    s.px = mx / kPitch();
    s.py = my / kPitch();
    s.z = eta(0, 0, 0);
}

void Buoy::buildSpectrum() {
    nw = p.n_waves < 1 ? 1 : (p.n_waves > MAX_WAVES ? MAX_WAVES : p.n_waves);
    const double wp = 2 * PI / (p.tp > 1.0 ? p.tp : 1.0);
    const double w0 = 0.5 * wp, w1 = 3.0 * wp, dw = (w1 - w0) / nw;
    const double mean = (p.wave_from_deg + 180.0) * DEG; // hacia donde se propaga
    Lcg rng{p.seed ? p.seed : 1u};
    double sum = 0;
    for (int i = 0; i < nw; ++i) {
        Wave& c = waves[i];
        c.omega = w0 + (i + 0.5) * dw;
        c.k = c.omega * c.omega / G;
        c.a = msqrt(2.0 * jonswap(c.omega, wp) * dw);
        // Dispersión direccional: se muestrea cos^(2s) por inversión aproximada con rechazo determinista.
        double th = 0;
        for (int tries = 0; tries < 64; ++tries) {
            const double cand = (rng.next() - 0.5) * PI;          // ±90°
            const double acc = mpow(mcos(cand / 2.0), 2.0 * p.spread_s);
            if (rng.next() <= acc) { th = cand; break; }
        }
        c.dir = mean + th;
        c.phase = rng.next() * 2 * PI;
        sum += c.a * c.a / 2.0;
    }
    // Normalización exacta: 4 √m0 = Hs.
    const double target = p.hs > 0 ? p.hs : 0;
    const double scale = sum > 0 ? (target / 4.0) / msqrt(sum) : 0;
    for (int i = 0; i < nw; ++i) waves[i].a *= scale;
}

double Buoy::eta(double x, double y, double t) const {
    double e = 0;
    for (int i = 0; i < nw; ++i) {
        const Wave& c = waves[i];
        e += c.a * mcos(c.k * (x * msin(c.dir) + y * mcos(c.dir)) - c.omega * t + c.phase);
    }
    return e;
}

// Pendientes de la superficie (∂η/∂x, ∂η/∂y), sus derivadas temporales y ∂η/∂t.
void Buoy::slope(double x, double y, double t, double& sx, double& sy, double& dsx, double& dsy, double& deta) const {
    sx = sy = dsx = dsy = deta = 0;
    for (int i = 0; i < nw; ++i) {
        const Wave& c = waves[i];
        const double ux = msin(c.dir), uy = mcos(c.dir);
        const double arg = c.k * (x * ux + y * uy) - c.omega * t + c.phase;
        const double sn = msin(arg), cs = mcos(arg);
        sx += -c.a * c.k * ux * sn;
        sy += -c.a * c.k * uy * sn;
        dsx += c.a * c.k * ux * c.omega * cs;
        dsy += c.a * c.k * uy * c.omega * cs;
        deta += c.a * c.omega * sn;
    }
}

double Buoy::hsFromSpectrum() const {
    double m0 = 0;
    for (int i = 0; i < nw; ++i) m0 += waves[i].a * waves[i].a / 2.0;
    return 4.0 * msqrt(m0);
}

void Buoy::steadyMoments(double& mx, double& my) const {
    // Viento: empuja la parte alta del mástil hacia donde sopla.
    const double wTo = (p.wind_from_deg + 180.0) * DEG;
    const double fw = 0.5 * p.rho_air * p.cd_air * p.mast_area * p.wind_speed * p.wind_speed;
    // Corriente: arrastra el casco sumergido; la parte alta se inclina en sentido contrario.
    const double cTo = p.current_to_deg * DEG;
    const double d = draft();
    const double fc = 0.5 * p.rho * p.cd_water * p.diameter * d * p.current_speed * p.current_speed;
    const double mw = fw * p.mast_arm, mc = fc * (d / 2.0);
    mx = mw * msin(wTo) - mc * msin(cTo);
    my = mw * mcos(wTo) - mc * mcos(cTo);
}

void Buoy::deriv(const State& x, State& d) const {
    double sx, sy, dsx, dsy, deta;
    slope(0, 0, x.t, sx, sy, dsx, dsy, deta);
    const double e = eta(0, 0, x.t);
    double mx, my;
    steadyMoments(mx, my);
    const double kh = kHeave(), ch = cHeave(), M = totalHeaveMass();
    const double kp = kPitch(), cp = cPitch(), I = inertiaPitch();
    // La parte alta de la boya se inclina hacia la normal de la superficie: α = (−∂η/∂x, −∂η/∂y).
    const double ax = -sx, ay = -sy, dax = -dsx, day = -dsy;
    d.t = 1;
    d.z = x.vz;
    d.vz = (kh * (e - x.z) + ch * (deta - x.vz)) / M;
    d.px = x.vpx;
    d.vpx = (kp * (ax - x.px) + cp * (dax - x.vpx) + mx) / I;
    d.py = x.vpy;
    d.vpy = (kp * (ay - x.py) + cp * (day - x.vpy) + my) / I;
    // Veleta: la proa apunta hacia de dónde viene el viento.
    const double target = p.wind_from_deg * DEG;
    d.yaw = (p.wind_speed > 0.5 ? wrapPi(target - x.yaw) : 0.0) / (p.yaw_tau > 1 ? p.yaw_tau : 1);
}

void Buoy::step(double dt) {
    if (dt <= 0) return;
    const int n = static_cast<int>(dt / 0.02) + 1;
    const double h = dt / n;
    for (int i = 0; i < n; ++i) {
        State k1, k2, k3, k4, tmp;
        deriv(s, k1);
        tmp = s; add(tmp, k1, h / 2); deriv(tmp, k2);
        tmp = s; add(tmp, k2, h / 2); deriv(tmp, k3);
        tmp = s; add(tmp, k3, h); deriv(tmp, k4);
        State inc{};
        add(inc, k1, 1); add(inc, k2, 2); add(inc, k3, 2); add(inc, k4, 1);
        add(s, inc, h / 6); // incluye t (d.t = 1)
    }
    s.yaw = wrapPi(s.yaw);
}

double Buoy::heaveEnergy(double etaNow, double detaNow) const {
    const double rel = s.z - etaNow, vrel = s.vz - detaNow;
    return 0.5 * totalHeaveMass() * vrel * vrel + 0.5 * kHeave() * rel * rel;
}

} // namespace ol
