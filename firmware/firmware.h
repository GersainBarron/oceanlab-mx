/* OceanLab MX · Firmware virtual de la boya (Fase 5). C99 sin biblioteca estándar.
 * Simula la electrónica de una boya genérica: sensores con ruido y cuantización, muestreo,
 * filtrado, estimación de oleaje con el acelerómetro, máquina de estados, energía y telemetría.
 * Todo lo que produce es SIMULACIÓN: las «verdades» de entrada vienen de los datos de la
 * estación (modelos públicos) o del laboratorio, y de la dinámica del motor físico. */
#ifndef OL_FIRMWARE_H
#define OL_FIRMWARE_H

double fw_sin(double);
double fw_cos(double);
double fw_log(double);
static inline double fw_sqrt(double x) { return __builtin_sqrt(x); }

enum { FW_BOOT = 0, FW_SAMPLING = 1, FW_TRANSMIT = 2, FW_LOW_POWER = 3, FW_FAULT = 4 };

/* Entradas de «verdad» (lo que mediría un sensor perfecto). */
enum { IN_SST = 0, IN_AIR_T, IN_PRESSURE, IN_WIND, IN_HEAVE_ACC, IN_SOLAR, IN_COUNT };

/* Sensores virtuales: mismo orden que las entradas, salvo la radiación (no se mide, alimenta el panel). */
enum { S_SST = 0, S_AIR_T, S_PRESSURE, S_WIND, S_ACC, S_COUNT };

/* Salidas consultables con fw_get. */
enum {
    OUT_STATE = 0, OUT_BATTERY_PCT, OUT_BATTERY_WH, OUT_SOLAR_W, OUT_LOAD_W,
    OUT_SST_RAW, OUT_SST_FILT, OUT_AIR_RAW, OUT_AIR_FILT, OUT_P_RAW, OUT_P_FILT, OUT_WIND_RAW, OUT_WIND_FILT,
    OUT_ACC_RAW, OUT_HEAVE_EST, OUT_HS_EST, OUT_PACKETS, OUT_UPTIME, OUT_FAULTS, OUT_COUNT
};

/* Parámetros ajustables con fw_set. */
enum {
    P_CAPACITY_WH = 0, P_PANEL_W_PER_KWM2, P_BASE_W, P_SENSOR_W, P_RADIO_W, P_TX_SECONDS, P_TX_PERIOD_S,
    P_LOW_PCT, P_RESUME_PCT, P_NOISE_SCALE, P_COUNT
};

void fw_reset(unsigned seed);
void fw_set(int id, double v);
void fw_input(int id, double v);
void fw_tick(double dt);
double fw_get(int id);
int fw_packet_len(void);
int fw_packet_byte(int i);
unsigned fw_crc16(const unsigned char* data, int n); /* CRC-16/CCITT-FALSE */
double fw_noise_sigma(int sensor);

#endif
