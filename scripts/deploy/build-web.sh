#!/bin/bash
# Build all Vooket web apps for same-origin hosting: each domain proxies
# /api, /storage and /app to the backend, so no API domain is baked in.
# Usage: CUSTOMER_URL=https://new.vooket.com VENDOR_URL=https://newvendor.vooket.com build-web.sh OUTDIR
# (both optional: only used for display links in admin/partner)
set -euo pipefail
cd ~/vooket
OUT=$1; rm -rf "$OUT"; mkdir -p "$OUT"
KEY=$(ssh vooket "grep ^REVERB_APP_KEY= /opt/vooket/app.env | cut -d= -f2")
CUST=${CUSTOMER_URL:-}; VEND=${VENDOR_URL:-}
build() { # dir outname
  (cd "$1" && [ -d node_modules ] || (cd "$1" && npm ci --no-audit --no-fund >/dev/null 2>&1))
  (cd "$1" && env VITE_API_BASE_URL=/api/v1 VITE_DATA_SOURCE=api VITE_REVERB_APP_KEY="$KEY" VITE_REVERB_HOST= \
     VITE_REVERB_PORT=443 VITE_REVERB_SCHEME=https VITE_CUSTOMER_WEB_URL="$CUST" VITE_VENDOR_WEB_URL="$VEND" \
     npx vite build --outDir "$OUT/$2" --emptyOutDir >/dev/null 2>&1) && echo "built $2" || { echo "FAILED $2"; exit 1; }
}
build customer-web-optimized customer
build admin-web admin
build vendor-web vendor
build partner-web partner
