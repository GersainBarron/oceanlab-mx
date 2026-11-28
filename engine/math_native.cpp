// Funciones matemáticas para la compilación nativa (pruebas). En WebAssembly se importan de JavaScript.
#include <cmath>
#include "buoy.hpp"
namespace ol {
double msin(double x) { return std::sin(x); }
double mcos(double x) { return std::cos(x); }
double mexp(double x) { return std::exp(x); }
double mpow(double x, double y) { return std::pow(x, y); }
double matan2(double y, double x) { return std::atan2(y, x); }
}
