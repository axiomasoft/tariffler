#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PROJECTS="${AIFINA_PROJECTS_ROOT:-$HOME/projects}"
PARITONE="${PARITONE_DIR:-$PROJECTS/packages/paritone}"
ERP_SDK="${ERP_SDK_DIR:-$PROJECTS/packages/erp-sdk}"
mkdir -p "$ROOT/rust/paritone-runner/.deps"
ln -sfn "$(realpath -e "$PARITONE")" "$ROOT/rust/paritone-runner/.deps/paritone"
ln -sfn "$(realpath -e "$ERP_SDK")" "$ROOT/rust/paritone-runner/.deps/erp-sdk"
exec cargo run --quiet --manifest-path "$ROOT/rust/paritone-runner/Cargo.toml" -- "$@"
