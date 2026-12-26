#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PROJECTS="${AIFINA_PROJECTS_ROOT:-$HOME/projects}"
PARITONE="${PARITONE_DIR:-$PROJECTS/packages/paritone}"
ERP_SDK="${ERP_SDK_DIR:-$PROJECTS/packages/erp-sdk}"
BRIDGE="$ROOT/rust/paritone-runner/paritone-bridge"
mkdir -p "$BRIDGE/.deps"
ln -sfn "$(realpath -e "$PARITONE")" "$BRIDGE/.deps/paritone"
ln -sfn "$(realpath -e "$ERP_SDK")" "$BRIDGE/.deps/erp-sdk"
exec cargo run --quiet --manifest-path "$BRIDGE/Cargo.toml" -- "$@"
