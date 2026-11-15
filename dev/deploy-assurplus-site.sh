#!/bin/bash
# Puts the Assur Plus website online: uploads legacy/assurplus/ (index.php + .htaccess, no other code) to the folder
# the subdomain assurplus.mcedge.sn points to. The folder runs the I'KARANGE site next to it with the Assur Plus brand
# (docs/website/BRANDS.md), so run dev/deploy-website.sh first: it uploads the brand code and the Assur Plus logos.
#
#   dev/deploy-assurplus-site.sh user@host [remote_dir] [ikarange_dir]
#     remote_dir    folder of the subdomain   (default /home/modeling/assurplus)
#     ikarange_dir  the I'KARANGE site root   (default /home/modeling/ikarange; must be the sibling folder "ikarange")
#   AP_URL=https://assurplus.mcedge.sn  IK_URL=https://ikarange.mcedge.sn  (smoke-test addresses)
#
# Run it yourself: SSH asks for the password/key here, in your terminal. Nothing secret is stored or printed.
set -euo pipefail

TARGET="${1:?usage: dev/deploy-assurplus-site.sh user@host [remote_dir] [ikarange_dir]}"
REMOTE_DIR="${2:-/home/modeling/assurplus}"
IK_DIR="${3:-/home/modeling/ikarange}"
AP_URL="${AP_URL:-https://assurplus.mcedge.sn}"
IK_URL="${IK_URL:-https://ikarange.mcedge.sn}"
REPO="$(cd "$(dirname "$0")/.." && pwd)"
LOCAL="$REPO/legacy/assurplus"
STAMP="$(date +%Y%m%d-%H%M%S)"
FILES=(index.php .htaccess)

if [ -n "$(git -C "$REPO" status --porcelain -- legacy/assurplus)" ]; then
  echo "✗ Commit legacy/assurplus first (uncommitted changes)."; exit 1
fi
if [ "$(dirname "$REMOTE_DIR")/ikarange" != "$IK_DIR" ]; then
  echo "✗ index.php expects the I'KARANGE site in the sibling folder: $(dirname "$REMOTE_DIR")/ikarange (got $IK_DIR)."; exit 1
fi

CONTROL="/tmp/assurplus-site-deploy-$$"
SSH=(ssh -o ControlMaster=auto -o ControlPath="$CONTROL" -o ControlPersist=120)
trap 'ssh -o ControlPath="$CONTROL" -O exit "$TARGET" >/dev/null 2>&1 || true' EXIT

echo "→ Checking the I'KARANGE site at $TARGET:$IK_DIR"
"${SSH[@]}" "$TARGET" "test -f '$IK_DIR/public/index.php' && test -f '$IK_DIR/.env' && php -v | head -1" \
  || { echo "✗ $IK_DIR does not look like the I'KARANGE site root"; exit 1; }
"${SSH[@]}" "$TARGET" "test -f '$IK_DIR/config/brands.php' && test -f '$IK_DIR/public/images/assurplus/logo.svg' && grep -q 'function brand(' '$IK_DIR/src/bootstrap.php'" \
  || { echo "✗ The brand code is not on the server yet: run dev/deploy-website.sh first."; exit 1; }

echo "→ Preparing $REMOTE_DIR"
"${SSH[@]}" "$TARGET" "mkdir -p '$REMOTE_DIR' && cd '$REMOTE_DIR' && \
  extra=\$(ls -A | grep -vxE 'index.php|\\.htaccess|\\.ovhconfig|backups' || true); \
  if [ -n \"\$extra\" ]; then echo '  ✗ The folder holds other files:'; echo \"\$extra\" | sed 's/^/    /'; exit 1; fi; \
  if [ -f index.php ] || [ -f .htaccess ]; then mkdir -p backups && tar czf backups/pre-deploy-$STAMP.tgz \$(ls index.php .htaccess 2>/dev/null) && echo '  backup: backups/pre-deploy-$STAMP.tgz'; fi" \
  || { echo "✗ Nothing uploaded: $REMOTE_DIR is not empty (pick another folder or clear it with the owner)."; exit 1; }

# OVH: a folder with its own .ovhconfig runs its own PHP version; reuse the I'KARANGE site's settings when it has one.
"${SSH[@]}" "$TARGET" "if [ -f '$IK_DIR/.ovhconfig' ] && [ ! -f '$REMOTE_DIR/.ovhconfig' ]; then cp '$IK_DIR/.ovhconfig' '$REMOTE_DIR/.ovhconfig' && echo '  copied .ovhconfig from the ikarange folder'; fi"

echo "→ Uploading"
for f in "${FILES[@]}"; do
  scp -o ControlPath="$CONTROL" -q "$LOCAL/$f" "$TARGET:$REMOTE_DIR/$f"
done
"${SSH[@]}" "$TARGET" "cd '$REMOTE_DIR' && chmod 644 index.php .htaccess && php -l index.php >/dev/null && echo '  php -l ok'"

echo "→ Smoke test $AP_URL"
code() { curl -s -o /dev/null -w '%{http_code}' "$@"; }
login=$(code "$AP_URL/login")
apBrand=$(curl -s "$AP_URL/login" | grep -c 'images/assurplus/logo.svg' || true)
logo=$(curl -s -o /dev/null -w '%{http_code} %{content_type}' "$AP_URL/images/assurplus/logo.svg")
api=$(code -H 'Accept: application/json' "$AP_URL/api/mobile/v1/me")
envFile=$(code "$AP_URL/.env")
cfg=$(code "$AP_URL/config/app.php")
matrix=$(code "$AP_URL/config/subscription/matrix.local.json")
ikBrand=$(curl -s "$IK_URL/login" | grep -c 'images/logo-full.png' || true)
echo "  GET /login → $login (Assur Plus logo: $apBrand) · logo.svg → $logo · /api/mobile/v1/me → $api"
echo "  /.env → $envFile · /config/app.php → $cfg · /config/subscription/matrix.local.json → $matrix"
echo "  $IK_URL/login still shows the I'KARANGE logo → $ikBrand"
if [ "$login" = "200" ] && [ "$apBrand" -ge 1 ] && [[ "$logo" == "200 image/svg+xml"* ]] && [ "$api" = "401" ] \
   && [ "$envFile" = "404" ] && [ "$cfg" = "404" ] && [ "$matrix" = "404" ] && [ "$ikBrand" -ge 1 ]; then
  echo "✓ Assur Plus website online at $AP_URL"
else
  echo "✗ Unexpected answer. If $AP_URL does not answer at all, the subdomain/DNS/SSL is not ready yet (OVH Multisite)."
  echo "  To take the folder offline: rm $REMOTE_DIR/index.php $REMOTE_DIR/.htaccess (backups in $REMOTE_DIR/backups)."
  exit 1
fi
