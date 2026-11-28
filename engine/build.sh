#!/usr/bin/env bash
# OceanLab MX · Compila el motor a WebAssembly y corre las pruebas nativas.
# Requiere clang ≥ 15 y wasm-ld (no necesita Emscripten). Hostinger no compila esto:
# el .wasm resultante se versiona en public/oceanlab/wasm/.
set -euo pipefail
cd "$(dirname "$0")"
OUT=../public/oceanlab/wasm
mkdir -p "$OUT"
g++ -std=c++17 -O2 -Wall -Wextra buoy.cpp math_native.cpp tests.cpp -o /tmp/ol-engine-tests
/tmp/ol-engine-tests
clang++ --target=wasm32 -std=c++17 -O2 -nostdlib -fno-exceptions -fno-rtti -ffreestanding \
  -Wl,--no-entry -Wl,--strip-all -Wl,--export-memory=memory \
  -o "$OUT/buoy.wasm" buoy.cpp math_wasm.cpp api.cpp
sha256sum "$OUT/buoy.wasm"
