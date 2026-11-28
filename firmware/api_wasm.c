/* Exporta la interfaz del firmware para WebAssembly. */
#include "firmware.h"
#define EXPORT(n) __attribute__((export_name(n)))
EXPORT("fw_reset") void w_reset(unsigned s) { fw_reset(s); }
EXPORT("fw_set") void w_set(int i, double v) { fw_set(i, v); }
EXPORT("fw_input") void w_input(int i, double v) { fw_input(i, v); }
EXPORT("fw_tick") void w_tick(double dt) { fw_tick(dt); }
EXPORT("fw_get") double w_get(int i) { return fw_get(i); }
EXPORT("fw_packet_len") int w_plen(void) { return fw_packet_len(); }
EXPORT("fw_packet_byte") int w_pbyte(int i) { return fw_packet_byte(i); }
