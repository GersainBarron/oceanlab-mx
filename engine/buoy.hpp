// OceanLab MX · Motor físico de la boya (Fase 4).
// C++ sin biblioteca estándar para compilar a WebAssembly con clang (wasm32, freestanding).
// Todo resultado de este motor es SIMULACIÓN: nunca se guarda como observación.
//
// Modelo (lineal, pequeñas amplitudes; ver docs/FISICA_BOYA.md):
//   Oleaje irregular: suma de N componentes de un espectro JONSWAP (Hs, Tp, γ = 3.3) con dispersión
//   direccional cos^2s y fases pseudoaleatorias reproducibles (semilla). Aguas profundas: k = ω²/g.
//   Arfada:   (m + m_a) z'' = k_h (η − z) + c_h (η' − z')            k_h = ρ g A_w,  c_h = 2 ζ √(k_h (m + m_a))
//   Cabeceo y balanceo (por eje):
//             I θ'' = K_θ (α − θ) + c_θ (α' − θ') + M_viento + M_corriente   K_θ = ρ g ∇ GM
//   Guiñada:  relajación de primer orden hacia la dirección del viento (veleta).
//   Integración: Runge-Kutta de 4.º orden con paso fijo.
#pragma once

namespace ol {

// Funciones matemáticas: en WebAssembly se importan de JavaScript (Math.*); en nativo, de <cmath>.
double msin(double);
double mcos(double);
double mexp(double);
double mpow(double, double);
double matan2(double, double);
inline double msqrt(double x) { return __builtin_sqrt(x); }

constexpr double PI = 3.14159265358979323846;
constexpr double G = 9.80665;
constexpr int MAX_WAVES = 48;

struct Params {
    // Mar y atmósfera (en modo en vivo vienen de los datos de la estación).
    double hs = 1.5;            // altura significativa [m]
    double tp = 10.0;           // periodo pico [s]
    double wave_from_deg = 270; // dirección de procedencia del oleaje [° desde el norte]
    double spread_s = 4.0;      // exponente de dispersión direccional cos^(2s)
    double wind_speed = 5.0;    // [m/s] a 10 m
    double wind_from_deg = 270; // [° desde el norte]
    double current_speed = 0.2; // [m/s]
    double current_to_deg = 90; // [° hacia donde va]
    double rho = 1025.0;        // densidad del agua [kg/m³]
    double rho_air = 1.225;     // [kg/m³]
    // Boya genérica (disco con mástil). Valores por omisión de orden de magnitud de boyas de 3 m.
    double mass = 1500.0;       // [kg]
    double diameter = 3.0;      // [m]
    double damping = 0.08;      // razón de amortiguamiento ζ (heave y cabeceo)
    double gm = 0.6;            // altura metacéntrica [m]
    double gyradius = 0.9;      // radio de giro en cabeceo [m]
    double mast_area = 1.6;     // área expuesta al viento [m²]
    double mast_arm = 2.2;      // brazo del centro de presión sobre G [m]
    double cd_air = 1.0;
    double cd_water = 1.0;
    double yaw_tau = 30.0;      // constante de tiempo de veleta [s]
    int n_waves = 32;
    unsigned seed = 20261128u;
};

struct Wave { double a, omega, k, dir, phase; }; // dir: hacia donde se propaga [rad], x = este, y = norte

struct State { double t, z, vz, px, vpx, py, vpy, yaw; };

class Buoy {
public:
    Params p;
    Wave waves[MAX_WAVES];
    int nw = 0;
    State s{};

    void reset();                       // reconstruye el espectro y deja la boya en equilibrio
    void buildSpectrum();               // solo el espectro: permite cambiar el mar sin saltos en la boya
    void step(double dt);               // avanza dt con subpasos RK4 de como máximo 0.02 s
    double eta(double x, double y, double t) const;
    void slope(double x, double y, double t, double& sx, double& sy, double& dsx, double& dsy, double& deta) const;

    // Derivadas del modelo, expuestas para pruebas.
    double kHeave() const { return p.rho * G * area(); }
    double addedMass() const { return p.rho * p.diameter * p.diameter * p.diameter / 3.0; } // disco: (8/3) ρ a³
    double totalHeaveMass() const { return p.mass + addedMass(); }
    double cHeave() const { return 2.0 * p.damping * msqrt(kHeave() * totalHeaveMass()); }
    double kPitch() const { return p.rho * G * (p.mass / p.rho) * p.gm; }
    double inertiaPitch() const { return p.mass * p.gyradius * p.gyradius; }
    double cPitch() const { return 2.0 * p.damping * msqrt(kPitch() * inertiaPitch()); }
    double area() const { return PI * p.diameter * p.diameter / 4.0; }
    double draft() const { return p.mass / (p.rho * area()); }
    double hsFromSpectrum() const;      // 4 √(Σ a²/2): debe igualar p.hs
    void steadyMoments(double& mx, double& my) const; // momentos de viento y corriente [N·m]
    double heaveEnergy(double etaNow, double detaNow) const;

private:
    void deriv(const State& x, State& d) const;
};

} // namespace ol
