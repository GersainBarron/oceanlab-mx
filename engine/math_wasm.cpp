// Funciones matemáticas importadas de JavaScript (Math.sin, Math.cos, …) para la compilación wasm32.
#include "buoy.hpp"
extern "C" {
__attribute__((import_module("env"), import_name("sin"))) double js_sin(double);
__attribute__((import_module("env"), import_name("cos"))) double js_cos(double);
__attribute__((import_module("env"), import_name("exp"))) double js_exp(double);
__attribute__((import_module("env"), import_name("pow"))) double js_pow(double, double);
__attribute__((import_module("env"), import_name("atan2"))) double js_atan2(double, double);
}
namespace ol {
double msin(double x) { return js_sin(x); }
double mcos(double x) { return js_cos(x); }
double mexp(double x) { return js_exp(x); }
double mpow(double x, double y) { return js_pow(x, y); }
double matan2(double y, double x) { return js_atan2(y, x); }
}
