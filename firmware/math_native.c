/* Funciones matemáticas para la compilación nativa (pruebas). En WebAssembly se importan de JavaScript. */
#include <math.h>
double fw_sin(double x) { return sin(x); }
double fw_cos(double x) { return cos(x); }
double fw_log(double x) { return log(x); }
