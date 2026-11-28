/* OceanLab MX · Firmware virtual de la boya. Ver firmware.h. */
#include "firmware.h"

#define SAMPLE_HZ 4.0          /* muestreo del acelerómetro */
#define HP_FC 0.025            /* corte del pasa-altas de la doble integración [Hz] */
#define HS_TAU 600.0           /* ventana efectiva para Hs: 10 min */
#define PKT_MAX 64

static const double PI = 3.14159265358979323846;

/* Características de cada sensor virtual: ruido (σ), resolución del ADC, rango, periodo de muestreo,
 * constante de tiempo del filtro paso bajo. Órdenes de magnitud de sensores comerciales genéricos. */
typedef struct { double sigma, lsb, lo, hi, period, tau; } SensorSpec;
static const SensorSpec SPEC[S_COUNT] = {
    /* SST [°C]       */ {0.02, 0.01, -5.0, 45.0, 10.0, 60.0},
    /* aire [°C]      */ {0.10, 0.01, -40.0, 60.0, 10.0, 60.0},
    /* presión [hPa]  */ {0.15, 0.01, 850.0, 1100.0, 10.0, 120.0},
    /* viento [m/s]   */ {0.30, 0.05, 0.0, 60.0, 1.0, 30.0},
    /* acel. [m/s²]   */ {0.02, 0.001, -20.0, 20.0, 1.0 / SAMPLE_HZ, 0.0},
};

typedef struct {
    unsigned rng;
    int state, packets, faults;
    double t, nextSample[S_COUNT], raw[S_COUNT], filt[S_COUNT], truth[IN_COUNT];
    double par[P_COUNT];
    double batteryWh, solarW, loadW, txLeft, nextTx;
    /* doble integración del acelerómetro con pasa-altas (IIR de 1er orden en cada etapa) */
    double accPrev, v, vPrevIn, vHp, zIn, zPrevIn, zHp, mean, var;
    int haveAcc, stuckCount, filtInit[S_COUNT];
    double lastRaw;
    unsigned char pkt[PKT_MAX];
    int pktLen;
} Fw;

static Fw F;

/* ---------- utilidades ---------- */
static double urand(void) { /* xorshift32 → (0, 1] */
    unsigned x = F.rng;
    x ^= x << 13; x ^= x >> 17; x ^= x << 5;
    F.rng = x ? x : 2463534242u;
    return ((x >> 8) + 1) * (1.0 / 16777217.0);
}
static double gauss(void) { /* Box-Muller */
    double u1 = urand(), u2 = urand();
    return fw_sqrt(-2.0 * fw_log(u1)) * fw_cos(2.0 * PI * u2);
}
static double clamp(double x, double lo, double hi) { return x < lo ? lo : (x > hi ? hi : x); }
static double quantize(double x, double lsb) {
    double q = x / lsb;
    long n = (long)(q + (q >= 0 ? 0.5 : -0.5));
    return n * lsb;
}

unsigned fw_crc16(const unsigned char* d, int n) {
    unsigned crc = 0xFFFF;
    for (int i = 0; i < n; ++i) {
        crc ^= (unsigned)d[i] << 8;
        for (int b = 0; b < 8; ++b) crc = (crc & 0x8000) ? ((crc << 1) ^ 0x1021) & 0xFFFF : (crc << 1) & 0xFFFF;
    }
    return crc;
}

double fw_noise_sigma(int s) { return (s >= 0 && s < S_COUNT) ? SPEC[s].sigma * F.par[P_NOISE_SCALE] : 0; }

/* ---------- interfaz ---------- */
void fw_reset(unsigned seed) {
    double keep[P_COUNT];
    int hadPar = F.par[P_CAPACITY_WH] > 0;
    for (int i = 0; i < P_COUNT; ++i) keep[i] = F.par[i];
    unsigned char* p = (unsigned char*)&F;
    for (unsigned i = 0; i < sizeof F; ++i) p[i] = 0;
    F.rng = seed ? seed : 1u;
    if (hadPar) {
        for (int i = 0; i < P_COUNT; ++i) F.par[i] = keep[i];
    } else {
        F.par[P_CAPACITY_WH] = 1200;      /* batería de 100 Ah a 12 V */
        F.par[P_PANEL_W_PER_KWM2] = 120;  /* paneles: 120 W con 1 000 W/m² */
        F.par[P_BASE_W] = 1.2;            /* controlador en reposo */
        F.par[P_SENSOR_W] = 2.5;          /* sensores encendidos */
        F.par[P_RADIO_W] = 18;            /* módem satelital transmitiendo */
        F.par[P_TX_SECONDS] = 20;
        F.par[P_TX_PERIOD_S] = 600;       /* un paquete cada 10 min */
        F.par[P_LOW_PCT] = 20;
        F.par[P_RESUME_PCT] = 30;
        F.par[P_NOISE_SCALE] = 1;
    }
    F.batteryWh = 0.8 * F.par[P_CAPACITY_WH];
    F.state = FW_BOOT;
    F.nextTx = 5;
    F.truth[IN_PRESSURE] = 1013.25;
}

void fw_set(int id, double v) {
    if (id >= 0 && id < P_COUNT) F.par[id] = v;
    if (id == P_CAPACITY_WH && F.batteryWh > v) F.batteryWh = v;
}
void fw_input(int id, double v) { if (id >= 0 && id < IN_COUNT) F.truth[id] = v; }

static void sampleSensor(int s, double dt) {
    const SensorSpec* sp = &SPEC[s];
    double x = F.truth[s] + gauss() * sp->sigma * F.par[P_NOISE_SCALE];
    x = quantize(clamp(x, sp->lo, sp->hi), sp->lsb);
    F.raw[s] = x;
    if (sp->tau <= 0) { F.filt[s] = x; return; }
    /* paso bajo exponencial; la primera muestra inicializa el filtro */
    if (!F.filtInit[s]) { F.filt[s] = x; F.filtInit[s] = 1; }
    else { double a = dt / (sp->tau + dt); F.filt[s] += a * (x - F.filt[s]); }
}

/* Doble integración aceleración → velocidad → desplazamiento, con pasa-altas tras cada integración
 * para eliminar la deriva. Hs se estima como 4·σ(desplazamiento) con varianza exponencial (10 min). */
static void processAcc(double a) {
    const double dt = 1.0 / SAMPLE_HZ;
    const double rc = 1.0 / (2 * PI * HP_FC), al = rc / (rc + dt);
    if (!F.haveAcc) { F.accPrev = a; F.haveAcc = 1; return; }
    double vIn = F.vPrevIn + 0.5 * (a + F.accPrev) * dt; /* trapecio */
    F.accPrev = a;
    F.vHp = al * (F.vHp + vIn - F.vPrevIn);
    F.vPrevIn = vIn;
    double zIn = F.zPrevIn + F.vHp * dt;
    F.zHp = al * (F.zHp + zIn - F.zPrevIn);
    F.zPrevIn = zIn;
    double k = dt / HS_TAU;
    double d = F.zHp - F.mean;
    F.mean += k * d;
    F.var = (1 - k) * (F.var + k * d * d);
}

static void buildPacket(void) {
    /* Trama binaria little-endian: 0xB0 0x1A | ver | estado | uptime u32 | SST, aire, presión, viento ×100 (i16/u16),
     * Hs ×100 u16 | batería % u8 | n paquetes u16 | CRC-16/CCITT-FALSE de todo lo anterior. */
    unsigned char* b = F.pkt;
    int n = 0;
    unsigned up = (unsigned)F.t;
    int vals[4] = {(int)(F.filt[S_SST] * 100), (int)(F.filt[S_AIR_T] * 100), (int)((F.filt[S_PRESSURE] - 800) * 100), (int)(F.filt[S_WIND] * 100)};
    unsigned hs = (unsigned)(clamp(fw_get(OUT_HS_EST), 0, 600) * 100);
    unsigned bat = (unsigned)clamp(fw_get(OUT_BATTERY_PCT), 0, 100);
    b[n++] = 0xB0; b[n++] = 0x1A; b[n++] = 1; b[n++] = (unsigned char)F.state;
    for (int i = 0; i < 4; ++i) b[n++] = (unsigned char)(up >> (8 * i));
    for (int i = 0; i < 4; ++i) { b[n++] = (unsigned char)(vals[i] & 0xFF); b[n++] = (unsigned char)((vals[i] >> 8) & 0xFF); }
    b[n++] = (unsigned char)(hs & 0xFF); b[n++] = (unsigned char)(hs >> 8);
    b[n++] = (unsigned char)bat;
    b[n++] = (unsigned char)(F.packets & 0xFF); b[n++] = (unsigned char)((F.packets >> 8) & 0xFF);
    unsigned crc = fw_crc16(b, n);
    b[n++] = (unsigned char)(crc >> 8); b[n++] = (unsigned char)(crc & 0xFF);
    F.pktLen = n;
}

void fw_tick(double dt) {
    while (dt > 1e-9) {
        double h = dt > 0.05 ? 0.05 : dt;
        dt -= h;
        F.t += h;
        /* energía */
        F.solarW = clamp(F.truth[IN_SOLAR], 0, 1400) / 1000.0 * F.par[P_PANEL_W_PER_KWM2];
        int sensorsOn = F.state == FW_SAMPLING || F.state == FW_TRANSMIT;
        F.loadW = F.par[P_BASE_W] + (sensorsOn ? F.par[P_SENSOR_W] : 0) + (F.state == FW_TRANSMIT ? F.par[P_RADIO_W] : 0);
        F.batteryWh = clamp(F.batteryWh + (F.solarW - F.loadW) * h / 3600.0, 0, F.par[P_CAPACITY_WH]);
        double pct = fw_get(OUT_BATTERY_PCT);

        switch (F.state) {
            case FW_BOOT:
                if (F.t >= 3) F.state = FW_SAMPLING;
                break;
            case FW_SAMPLING:
                if (pct < F.par[P_LOW_PCT]) { F.state = FW_LOW_POWER; break; }
                if (F.t >= F.nextTx) { buildPacket(); F.state = FW_TRANSMIT; F.txLeft = F.par[P_TX_SECONDS]; }
                break;
            case FW_TRANSMIT:
                F.txLeft -= h;
                if (F.txLeft <= 0) { F.packets++; F.nextTx = F.t + F.par[P_TX_PERIOD_S]; F.state = FW_SAMPLING; }
                break;
            case FW_LOW_POWER:
                if (pct >= F.par[P_RESUME_PCT]) F.state = FW_SAMPLING;
                break;
            case FW_FAULT:
                break;
        }
        if (F.state == FW_SAMPLING || F.state == FW_TRANSMIT) {
            for (int s = 0; s < S_COUNT; ++s) {
                if (F.t + 1e-9 >= F.nextSample[s]) {
                    sampleSensor(s, SPEC[s].period);
                    F.nextSample[s] = F.t + SPEC[s].period;
                    if (s == S_ACC) processAcc(F.raw[S_ACC]);
                    if (s == S_PRESSURE) {
                        /* Diagnóstico: 12 lecturas crudas idénticas seguidas (2 min) con ruido activo ⇒ sensor congelado. */
                        if (F.raw[S_PRESSURE] == F.lastRaw && F.par[P_NOISE_SCALE] > 0) F.stuckCount++; else F.stuckCount = 0;
                        F.lastRaw = F.raw[S_PRESSURE];
                        if (F.stuckCount >= 12) { F.state = FW_FAULT; F.faults++; }
                    }
                }
            }
        }
    }
}

double fw_get(int id) {
    switch (id) {
        case OUT_STATE: return F.state;
        case OUT_BATTERY_PCT: return F.par[P_CAPACITY_WH] > 0 ? 100.0 * F.batteryWh / F.par[P_CAPACITY_WH] : 0;
        case OUT_BATTERY_WH: return F.batteryWh;
        case OUT_SOLAR_W: return F.solarW;
        case OUT_LOAD_W: return F.loadW;
        case OUT_SST_RAW: return F.raw[S_SST];       case OUT_SST_FILT: return F.filt[S_SST];
        case OUT_AIR_RAW: return F.raw[S_AIR_T];     case OUT_AIR_FILT: return F.filt[S_AIR_T];
        case OUT_P_RAW: return F.raw[S_PRESSURE];    case OUT_P_FILT: return F.filt[S_PRESSURE];
        case OUT_WIND_RAW: return F.raw[S_WIND];     case OUT_WIND_FILT: return F.filt[S_WIND];
        case OUT_ACC_RAW: return F.raw[S_ACC];
        case OUT_HEAVE_EST: return F.zHp;
        case OUT_HS_EST: return 4.0 * fw_sqrt(F.var > 0 ? F.var : 0);
        case OUT_PACKETS: return F.packets;
        case OUT_UPTIME: return F.t;
        case OUT_FAULTS: return F.faults;
        default: return 0;
    }
}
int fw_packet_len(void) { return F.pktLen; }
int fw_packet_byte(int i) { return (i >= 0 && i < F.pktLen) ? F.pkt[i] : -1; }
