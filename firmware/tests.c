/* OceanLab MX · Pruebas del firmware virtual (compilación nativa).
 *   cc -std=c99 -O2 firmware.c math_native.c tests.c -lm -o /tmp/ol-fw-tests && /tmp/ol-fw-tests */
#include <math.h>
#include <stdio.h>
#include "firmware.h"

static int pass = 0, fail = 0;
static void check(int ok, const char* name, double got, double want) {
    printf("%s - %s (obtenido %.6g, esperado %.6g)\n", ok ? "ok  " : "FAIL", name, got, want);
    if (ok) pass++; else fail++;
}

int main(void) {
    /* 1. CRC-16/CCITT-FALSE: vector de referencia "123456789" → 0x29B1. */
    check(fw_crc16((const unsigned char*)"123456789", 9) == 0x29B1, "CRC-16/CCITT-FALSE", fw_crc16((const unsigned char*)"123456789", 9), 0x29B1);

    /* 2. Ruido del sensor de SST: la desviación estándar medida coincide con la especificada. */
    {
        fw_reset(42);
        fw_input(IN_SST, 28.0); fw_input(IN_SOLAR, 800);
        double s = 0, s2 = 0; int n = 0;
        fw_tick(5);
        for (int i = 0; i < 4000; ++i) { fw_tick(10.0); double x = fw_get(OUT_SST_RAW) - 28.0; s += x; s2 += x * x; n++; }
        double sd = sqrt(s2 / n - (s / n) * (s / n));
        check(fabs(sd - fw_noise_sigma(S_SST)) < 0.1 * fw_noise_sigma(S_SST), "σ del ruido de SST", sd, fw_noise_sigma(S_SST));
        check(fabs(s / n) < 0.003, "ruido sin sesgo", s / n, 0);
        check(fabs(fw_get(OUT_SST_FILT) - 28.0) < 0.01, "filtro paso bajo converge al valor real", fw_get(OUT_SST_FILT), 28.0);
    }

    /* 3. Estimación de Hs desde el acelerómetro: oleaje sinusoidal z = a·sin(ωt), Hs teórica = 4·a/√2. */
    {
        const double a = 1.0, T = 9.0, w = 2 * 3.14159265358979 / T;
        fw_reset(7);
        fw_input(IN_SOLAR, 800);
        double t = 0;
        for (int i = 0; i < 4 * 3600 * 20; ++i) { /* 4 h a 20 Hz */
            fw_input(IN_HEAVE_ACC, -a * w * w * sin(w * t));
            fw_tick(0.05); t += 0.05;
        }
        double want = 4 * a / sqrt(2.0);
        /* Los dos pasa-altas (0.025 Hz) que evitan la deriva atenúan ~5 % la amplitud a 9 s y el ruido del
         * acelerómetro la compensa en parte: se acepta ±10 % y se documenta el sesgo medido (≈ −7.5 %). */
        check(fabs(fw_get(OUT_HS_EST) - want) < 0.10 * want, "Hs estimada (±10 %) con periodo de 9 s", fw_get(OUT_HS_EST), want);
    }

    /* 4. Balance de energía sin sol: la batería baja exactamente lo consumido. */
    {
        fw_reset(1);
        fw_input(IN_SOLAR, 0);
        fw_set(P_TX_PERIOD_S, 1e9); /* sin transmisiones */
        fw_tick(40);                 /* arranque y primera transmisión */
        double e0 = fw_get(OUT_BATTERY_WH), load = fw_get(OUT_LOAD_W);
        fw_tick(3600);
        check(fabs((e0 - fw_get(OUT_BATTERY_WH)) - load) < 1e-6, "consumo de 1 h = potencia × 1 h", e0 - fw_get(OUT_BATTERY_WH), load);
    }

    /* 5. Máquina de estados: transmite, entra en bajo consumo y se recupera con sol. */
    {
        fw_reset(3);
        fw_set(P_TX_PERIOD_S, 600);
        fw_input(IN_SOLAR, 0);
        fw_tick(60);
        check(fw_get(OUT_PACKETS) >= 1, "primer paquete transmitido", fw_get(OUT_PACKETS), 1);
        int len = fw_packet_len();
        unsigned char b[64];
        for (int i = 0; i < len; ++i) b[i] = (unsigned char)fw_packet_byte(i);
        unsigned crc = fw_crc16(b, len - 2);
        check(len == 23 && b[0] == 0xB0 && b[1] == 0x1A && ((crc >> 8) == b[len - 2]) && ((crc & 0xFF) == b[len - 1]), "trama de 23 bytes con CRC válido", len, 23);
        fw_set(P_CAPACITY_WH, 30); /* batería pequeña para forzar bajo consumo */
        for (int i = 0; i < 48 && fw_get(OUT_STATE) != FW_LOW_POWER; ++i) fw_tick(600);
        check(fw_get(OUT_STATE) == FW_LOW_POWER, "bajo consumo con batería < 20 %", fw_get(OUT_STATE), FW_LOW_POWER);
        fw_input(IN_SOLAR, 900);
        for (int i = 0; i < 24 && fw_get(OUT_STATE) == FW_LOW_POWER; ++i) fw_tick(600);
        check(fw_get(OUT_STATE) == FW_SAMPLING || fw_get(OUT_STATE) == FW_TRANSMIT, "se recupera al cargar con sol", fw_get(OUT_STATE), FW_SAMPLING);
    }

    /* 6. Diagnóstico: sensor de presión congelado ⇒ estado de falla. */
    {
        fw_set(P_CAPACITY_WH, 1200);
        fw_reset(5);
        fw_input(IN_SOLAR, 800);
        fw_tick(30);
        fw_input(IN_PRESSURE, 1013.0);
        fw_set(P_NOISE_SCALE, 1e-9); /* ruido mínimo: lecturas idénticas tras cuantizar */
        fw_tick(200);
        check(fw_get(OUT_STATE) == FW_FAULT, "sensor congelado ⇒ FAULT", fw_get(OUT_STATE), FW_FAULT);
    }

    printf("\n%d pruebas · %d aprobadas · %d fallidas\n", pass + fail, pass, fail);
    return fail ? 1 : 0;
}
