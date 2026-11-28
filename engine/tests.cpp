// OceanLab MX · Pruebas de verificación del motor físico (compilación nativa).
//   g++ -std=c++17 -O2 buoy.cpp math_native.cpp tests.cpp -o /tmp/ol-engine-tests && /tmp/ol-engine-tests
// Cada prueba compara el integrador contra una solución analítica conocida.
#include <cmath>
#include <cstdio>
#include <initializer_list>
#include "buoy.hpp"

static int fails = 0, passes = 0;
static void check(bool ok, const char* name, double got, double want, double tol) {
    std::printf("%s - %s (obtenido %.6g, esperado %.6g, tolerancia %.3g)\n", ok ? "ok  " : "FAIL", name, got, want, tol);
    (ok ? passes : fails)++;
}
static void near(const char* name, double got, double want, double relTol) {
    check(std::fabs(got - want) <= relTol * std::fabs(want) + 1e-12, name, got, want, relTol);
}

static ol::Buoy calm() {
    ol::Buoy b;
    b.p.hs = 0; b.p.wind_speed = 0; b.p.current_speed = 0;
    b.reset();
    return b;
}

int main() {
    // 1. El espectro discretizado reproduce exactamente la Hs pedida.
    for (double hs : {0.5, 1.5, 4.0}) {
        ol::Buoy b; b.p.hs = hs; b.reset();
        near("espectro JONSWAP normalizado a Hs", b.hsFromSpectrum(), hs, 1e-12);
    }

    // 2. Oscilación libre amortiguada en arfada: periodo y decremento logarítmico.
    {
        ol::Buoy b = calm();
        b.p.damping = 0.05; b.reset();
        b.s.z = 0.5;
        const double wn = std::sqrt(b.kHeave() / b.totalHeaveMass());
        const double wd = wn * std::sqrt(1 - 0.05 * 0.05);
        double tUp[3] = {0, 0, 0}, peak[3] = {0, 0, 0}, lastV = 0;
        int nUp = 0;
        const double dt = 0.001;
        for (int i = 0; i < 200000 && nUp < 3; ++i) { // máximos sucesivos: la velocidad cruza de + a −
            b.step(dt);
            if (lastV > 0 && b.s.vz <= 0) { peak[nUp] = b.s.z; tUp[nUp] = b.s.t; nUp++; }
            lastV = b.s.vz;
        }
        near("periodo amortiguado de arfada", tUp[1] - tUp[0], 2 * M_PI / wd, 2e-3);
        const double delta = std::log(peak[0] / peak[1]);
        near("decremento logarítmico ⇒ ζ", delta / std::sqrt(4 * M_PI * M_PI + delta * delta), 0.05, 1e-2);
    }

    // 3. Conservación de energía sin amortiguamiento (calidad del integrador RK4).
    {
        ol::Buoy b = calm();
        b.p.damping = 0; b.reset();
        b.s.z = 0.3;
        const double e0 = b.heaveEnergy(0, 0);
        const double Tn = 2 * M_PI / std::sqrt(b.kHeave() / b.totalHeaveMass());
        b.step(100 * Tn);
        // RK4 disipa O((ωh)^6) por paso: con h = 0.02 s la deriva esperada en 100 periodos es ~1e-6.
        near("energía conservada en 100 periodos (ζ = 0)", b.heaveEnergy(0, 0), e0, 1e-5);
    }

    // 4. Respuesta a una sola componente: amplitud estacionaria = RAO analítica.
    {
        ol::Buoy b;
        b.p.hs = 1.0; b.p.n_waves = 1; b.p.wind_speed = 0; b.p.current_speed = 0; b.p.damping = 0.1;
        b.reset();
        const double w = b.waves[0].omega, a = b.waves[0].a;
        const double k = b.kHeave(), c = b.cHeave(), M = b.totalHeaveMass();
        const double rao = std::sqrt((k * k + c * c * w * w) / ((k - M * w * w) * (k - M * w * w) + c * c * w * w));
        b.step(400.0); // transitorio
        double zmax = 0;
        const double T = 2 * M_PI / w;
        for (double t = 0; t < 3 * T; t += 0.005) { b.step(0.005); zmax = std::fmax(zmax, std::fabs(b.s.z)); }
        near("RAO de arfada (amplitud estacionaria)", zmax / a, rao, 2e-3);
    }

    // 5. Escora estática por viento: θ = M / K_θ.
    {
        ol::Buoy b;
        b.p.hs = 0; b.p.current_speed = 0; b.p.wind_speed = 12; b.p.wind_from_deg = 270; // del oeste ⇒ se inclina al este
        b.reset();
        b.step(300.0);
        const double M = 0.5 * b.p.rho_air * b.p.cd_air * b.p.mast_area * 144.0 * b.p.mast_arm;
        near("escora estática por viento (eje este)", b.s.px, M / b.kPitch(), 1e-6);
        check(std::fabs(b.s.py) < 1e-9, "sin escora en el eje norte", b.s.py, 0, 1e-9);
    }

    // 6. Reproducibilidad: misma semilla ⇒ misma trayectoria; otra semilla ⇒ otra trayectoria.
    {
        ol::Buoy a, b, c;
        a.reset(); b.reset(); c.p.seed = 7; c.reset();
        a.step(60); b.step(60); c.step(60);
        check(a.s.z == b.s.z && a.s.px == b.s.px, "misma semilla, mismo resultado", a.s.z, b.s.z, 0);
        check(a.s.z != c.s.z, "otra semilla, otro mar", c.s.z, a.s.z, 0);
    }

    // 7. Ola larga (ω → 0): la boya sigue la superficie (RAO → 1).
    {
        ol::Buoy b;
        b.p.hs = 1.0; b.p.n_waves = 1; b.p.tp = 60; b.p.wind_speed = 0; b.p.current_speed = 0;
        b.reset();
        b.step(600.0);
        double err = 0;
        for (int i = 0; i < 2000; ++i) { b.step(0.05); err = std::fmax(err, std::fabs(b.s.z - b.eta(0, 0, b.s.t))); }
        check(err < 0.02 * b.waves[0].a * 4, "oleaje muy largo: la boya sigue la superficie", err, 0, 0.08 * b.waves[0].a);
    }

    std::printf("\n%d pruebas · %d aprobadas · %d fallidas\n", passes + fails, passes, fails);
    return fails ? 1 : 0;
}
