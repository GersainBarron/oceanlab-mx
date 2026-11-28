/* Funciones matemáticas importadas de JavaScript (Math.*) para wasm32. */
__attribute__((import_module("env"), import_name("sin"))) double js_sin(double);
__attribute__((import_module("env"), import_name("cos"))) double js_cos(double);
__attribute__((import_module("env"), import_name("log"))) double js_log(double);
double fw_sin(double x) { return js_sin(x); }
double fw_cos(double x) { return js_cos(x); }
double fw_log(double x) { return js_log(x); }
