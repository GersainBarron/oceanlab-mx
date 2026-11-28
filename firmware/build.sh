#!/usr/bin/env bash
# OceanLab MX · Compila el firmware virtual a WebAssembly y corre sus pruebas nativas.
# Requiere clang ≥ 15 y wasm-ld. El .wasm resultante se versiona en public/oceanlab/wasm/.
set -euo pipefail
cd "$(dirname "$0")"
OUT=../public/oceanlab/wasm
mkdir -p "$OUT"
cc -std=c99 -O2 -Wall -Wextra firmware.c math_native.c tests.c -lm -o /tmp/ol-fw-tests
/tmp/ol-fw-tests
clang --target=wasm32 -std=c99 -O2 -nostdlib -ffreestanding -Wl,--no-entry -Wl,--strip-all -Wl,--export-memory=memory \
  -o "$OUT/firmware.wasm" firmware.c math_wasm.c api_wasm.c
sha256sum "$OUT/firmware.wasm"
