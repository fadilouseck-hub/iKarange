#!/bin/bash
# Deploys I'KARANGE website (back-office) changes to the server over SSH/SFTP.
#
#   dev/deploy-website.sh user@host [remote_site_root]
#
# Run it yourself: SSH asks for the password/key here, in your terminal. Nothing secret is stored or printed.
# Safety:
#  - every server file about to be replaced must match a version committed in git; if one was edited on the server
#    outside git, nothing is uploaded and the script stops (so a server-only change is never overwritten silently);
#  - the files are backed up on the server before upload, and syntax-checked after;
#  - smoke test: login page, new page (redirects to login) and its API (401 without a session).
set -euo pipefail

TARGET="${1:?usage: dev/deploy-website.sh user@host [remote_site_root]}"
REMOTE_DIR="${2:-/home/modeling/ikarange}"
SITE_URL="${SITE_URL:-https://ikarange.mcedge.sn}"
REPO="$(cd "$(dirname "$0")/.." && pwd)"
LOCAL="$REPO/legacy/ikarange"
STAMP="$(date +%Y%m%d-%H%M%S)"

# Files of the website changes, relative to the site root.
FILES=(
  src/router.php
  src/bootstrap.php
  src/core/AccountDeletion.php
  src/core/Mailer.php
  src/core/Pdf.php
  src/core/SecureFiles.php
  src/core/Subscription/autoload.php
  src/core/Subscription/Support.php
  src/core/Subscription/Settings.php
  src/core/Subscription/Catalog.php
  src/core/Subscription/Matrix.php
  src/core/Subscription/Questionnaire.php
  src/core/Subscription/Engine.php
  src/core/Subscription/Notifier.php
  src/core/Subscription/Documents.php
  src/core/Subscription/AiReview.php
  src/core/Subscription/Adjustment.php
  src/core/Subscription/Setup.php
  src/core/Subscription/Applications.php
  src/core/Subscription/Coverage.php
  src/api/tiers-payant/couverture.php
  src/api/baremes/lookup.php
  src/api/pec/create.php
  src/api/pec/update.php
  src/api/portail-adherent/baremes.php
  src/pages/prises-en-charge.php
  src/api/tiers-payant/pec.php
  src/pages/tiers-payant.php
  config/subscription/defaults.php
  config/subscription/questionnaire.json
  config/subscription/formulas.provisional.json
  src/pages/public/payment-link.php
  src/pages/gestion-acces.php
  src/pages/applications-mobiles.php
  src/api/applications-mobiles/_guard.php
  src/api/applications-mobiles/feedback.php
  src/api/applications-mobiles/souscriptions.php
  src/api/applications-mobiles/suppressions.php
  database/process_deletion_request.php
  src/api/assistant.php
  src/pages/souscriptions.php
  src/pages/souscription-detail.php
  src/pages/baremes-cotation.php
  src/pages/ajustement-annuel.php
  src/api/souscriptions/_guard.php
  src/api/souscriptions/list.php
  src/api/souscriptions/show.php
  src/api/souscriptions/preview.php
  src/api/souscriptions/decision.php
  src/api/souscriptions/document.php
  src/api/souscriptions/pdf.php
  src/api/souscriptions/ajustement.php
  src/api/baremes-cotation/formulas.php
  src/api/baremes-cotation/settings.php
  src/api/baremes-cotation/matrix.php
  # Website brands (I'KARANGE and Assur Plus, see docs/website/BRANDS.md)
  config/brands.php
  src/core/App.php
  src/views/layout.php
  src/views/layout-bottom.php
  src/pages/login.php
  src/pages/portail-adherent.php
  src/pages/adherents.php
  src/pages/prestataires.php
  src/pages/rapports.php
  src/api/tiers-payant/facturation.php
  src/api/tiers-payant/pec-receipt.php
  src/api/factures-prestataires/etat.php
  src/api/factures-prestataires/etat-global.php
  src/api/factures-entreprises/etat.php
  src/api/factures-entreprises/etat-global.php
  public/manifest-assurplus.json
  public/images/assurplus/logo.svg
  public/images/assurplus/icon.svg
  public/images/assurplus/icon-192.png
  public/images/assurplus/icon-512.png
)

if [ -n "$(git -C "$REPO" status --porcelain -- "${FILES[@]/#/legacy/ikarange/}")" ]; then
  echo "✗ Commit the website files first (uncommitted changes in the files to deploy)."; exit 1
fi

CONTROL="/tmp/ikarange-web-deploy-$$"
SSH=(ssh -o ControlMaster=auto -o ControlPath="$CONTROL" -o ControlPersist=120)
trap 'ssh -o ControlPath="$CONTROL" -O exit "$TARGET" >/dev/null 2>&1 || true' EXIT

echo "→ Checking $TARGET:$REMOTE_DIR"
"${SSH[@]}" "$TARGET" "test -f '$REMOTE_DIR/src/router.php' && test -f '$REMOTE_DIR/.env' && php -v | head -1" \
  || { echo "✗ $REMOTE_DIR does not look like the I'KARANGE site root (pass it as the 2nd argument)"; exit 1; }

echo "→ Checking that the server files match git (no server-only edits)"
remote_hashes="$("${SSH[@]}" "$TARGET" "cd '$REMOTE_DIR' && for f in ${FILES[*]}; do if [ -f \"\$f\" ]; then echo \"\$(sha256sum \"\$f\" | cut -d' ' -f1) \$f\"; fi; done")"
drift=0
while read -r hash file; do
  [ -z "$file" ] && continue
  known=0
  for commit in $(git -C "$REPO" log --format=%H -- "legacy/ikarange/$file"); do
    if [ "$(git -C "$REPO" show "$commit:legacy/ikarange/$file" 2>/dev/null | shasum -a 256 | cut -d' ' -f1)" = "$hash" ]; then
      known=1; break
    fi
  done
  if [ "$known" = 0 ]; then echo "  ✗ $file was changed on the server outside git"; drift=1; fi
done <<< "$remote_hashes"
if [ "$drift" = 1 ]; then
  echo "✗ Nothing uploaded. Download those files, commit them, then deploy again."; exit 1
fi

echo "→ Backing up files that will change"
"${SSH[@]}" "$TARGET" "cd '$REMOTE_DIR' && mkdir -p backups && tar czf backups/pre-website-$STAMP.tgz \$(for f in ${FILES[*]}; do test -f \"\$f\" && echo \"\$f\"; done)"

echo "→ Uploading"
"${SSH[@]}" "$TARGET" "cd '$REMOTE_DIR' && mkdir -p src/core/Subscription src/api/applications-mobiles src/api/souscriptions src/api/baremes-cotation src/pages/public config/subscription database public/images/assurplus"
for f in "${FILES[@]}"; do
  scp -o ControlPath="$CONTROL" -q "$LOCAL/$f" "$TARGET:$REMOTE_DIR/$f"
done

echo "→ Syntax check (PHP files)"
"${SSH[@]}" "$TARGET" "cd '$REMOTE_DIR' && for f in ${FILES[*]}; do case \"\$f\" in *.php) php -l \"\$f\" >/dev/null || { echo \"✗ \$f\"; exit 1; };; esac; done"

echo "→ Smoke test"
login=$(curl -s -o /dev/null -w '%{http_code}' "$SITE_URL/login")
page=$(curl -s -o /dev/null -w '%{http_code}' "$SITE_URL/applications-mobiles")
api=$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "$SITE_URL/api/applications-mobiles/feedback")
subPage=$(curl -s -o /dev/null -w '%{http_code}' "$SITE_URL/souscriptions")
subApi=$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "$SITE_URL/api/souscriptions")
echo "  GET /login → $login · GET /applications-mobiles → $page · GET /api/applications-mobiles/feedback → $api"
brand=$(curl -s "$SITE_URL/login" | grep -c "images/logo-full.png" || true)
apLogo=$(curl -s -o /dev/null -w '%{http_code}' "$SITE_URL/images/assurplus/logo.svg")
echo "  GET /souscriptions → $subPage · GET /api/souscriptions → $subApi"
echo "  /login shows the I'KARANGE logo → $brand · GET /images/assurplus/logo.svg → $apLogo"
if [ "$login" = "200" ] && [ "$page" = "302" ] && [ "$api" = "401" ] && [ "$subPage" = "302" ] && [ "$subApi" = "401" ] \
   && [ "$brand" -ge 1 ] && [ "$apLogo" = "200" ]; then
  echo "✓ Website updated. Backup: $REMOTE_DIR/backups/pre-website-$STAMP.tgz"
else
  echo "✗ Unexpected answer. Restore with: tar xzf backups/pre-website-$STAMP.tgz (in $REMOTE_DIR)"
  exit 1
fi
