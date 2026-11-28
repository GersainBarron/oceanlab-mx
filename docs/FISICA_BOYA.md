# OceanLab MX · Física de la boya (motor C++)

Código: `engine/`. Compilado a `public/oceanlab/wasm/buoy.wasm` con clang (`wasm32`, sin biblioteca estándar). Todo lo que produce es **SIMULACIÓN**: no se guarda en las tablas de observaciones.

## Alcance

Modelo lineal de pequeñas amplitudes de una boya genérica de disco con mástil (por omisión 3 m de diámetro y 1 500 kg, del orden de las boyas meteorológicas costeras). No representa a ningún fabricante ni a ninguna boya real. Sirve para explicar y explorar, no para diseñar amarres ni certificar equipos.

## Oleaje

- Espectro JONSWAP con γ = 3.3, definido por Hs y Tp.
- N = 32 componentes (máximo 48) con frecuencias entre 0.5·ωp y 3·ωp.
- Dispersión direccional cos^2s (s = 4) alrededor de la dirección media.
- Fases pseudoaleatorias reproducibles: generador congruencial lineal con semilla (por omisión 20261128).
- Aguas profundas: k = ω²/g.
- Normalización exacta: las amplitudes se escalan para que 4·√(Σ a²/2) = Hs.
- La misma lista de componentes alimenta al motor y al sombreador de la escena 3D, así que el mar que se ve es el mismo que mueve a la boya.

## Dinámica

| Grado de libertad | Ecuación | Parámetros |
| --- | --- | --- |
| Arfada | (m + mₐ) z'' = kₕ (η − z) + cₕ (η' − z') | kₕ = ρ g A_w, mₐ = ρ D³/3 (disco), cₕ = 2ζ √(kₕ (m + mₐ)) |
| Cabeceo y balanceo (por eje) | I θ'' = K_θ (α − θ) + c_θ (α' − θ') + M_viento + M_corriente | K_θ = ρ g ∇ GM, I = m r_g², α = pendiente de la superficie |
| Guiñada | ψ' = (ψ_viento − ψ) / τ | τ = 30 s (veleta) |

- Viento: F = ½ ρ_aire C_d A_mástil U², con brazo sobre el centro de gravedad.
- Corriente: F = ½ ρ C_d D · calado · V².
- Integración: Runge-Kutta de 4.º orden con subpasos de 0.02 s como máximo.
- Cambiar el estado de mar (`ol_retune`) reconstruye solo el espectro: la boya no salta.

Periodos naturales con los valores por omisión: arfada 2.44 s, cabeceo 2.33 s. Por eso la boya sigue casi exactamente al oleaje oceánico (periodos de 6 a 16 s), que es lo esperado para una boya de disco.

## Limitaciones

- Sin no linealidades (rompientes, oleaje empinado, inmersión de cubierta).
- Sin difracción ni radiación dependientes de la frecuencia; la masa añadida y el amortiguamiento son constantes.
- Sin cadena de fondeo dinámica: la línea de la escena es solo visual.
- Periodo de entrada: Open-Meteo entrega un periodo medio (`wave_period`); el gemelo lo usa como aproximación del periodo pico. Tp real suele ser mayor que el periodo medio.

## Pruebas (12 de 12 aprobadas)

Ver `SCIENTIFIC_VALIDATION.md` § Motor físico. Se ejecutan con `engine/build.sh`, que además verifica que las versiones nativa y WebAssembly den el mismo resultado.
