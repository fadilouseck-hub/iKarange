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
  # November 2026 extensions (client feedback): access rights, invoices, matrix as Excel/CSV, acts nomenclature,
  # medication catalogue, ordonnances, teleconsultation, "Souscripteur" vocabulary. The schema files come first: they
  # are uploaded and run (database/upgrade_platform.php) before the rest, because the new code reads the new tables.
  src/core/PlatformSchema.php
  database/012_platform_extensions.sql
  database/upgrade_platform.php
  database/import_medicaments.php
  database/fix_paid_invoices.php
  database/import_actes.php
  database/samples/actes-test.csv
  src/core/AccessControl.php
  src/core/Invoices.php
  src/core/Spreadsheet.php
  src/core/ActesMedicaux.php
  src/core/PlatformSettings.php
  src/core/TiersPayant.php
  src/core/Medicaments.php
  src/core/Ordonnances.php
  src/core/Teleconsultations.php
  src/core/AppleWallet.php
  public/js/teleconsultation.js
  src/api/acces/_guard.php
  src/api/acces/journal.php
  src/api/acces/profiles.php
  src/api/acces/users.php
  src/api/auth/login.php
  src/api/auth/prestataire-login.php
  src/api/assureurs/create.php
  src/api/adherents/create.php
  src/api/adherents/import.php
  src/api/adherents/template.php
  src/api/adherents/update.php
  src/api/baremes/list.php
  src/api/baremes/save.php
  src/api/compagnies/create.php
  src/api/compagnies/delete.php
  src/api/compagnies/list.php
  src/api/compagnies/update.php
  src/api/entreprises/list.php
  src/api/entreprises/show.php
  src/api/primes/create.php
  src/api/rapports/beneficiaires.php
  src/api/rapports/prestations.php
  src/api/rapports/remboursements.php
  src/api/rapports/prestataires.php
  src/api/factures-entreprises/create.php
  src/api/factures-entreprises/generate.php
  src/api/factures-entreprises/list.php
  src/api/factures-entreprises/update.php
  src/api/factures-prestataires/create.php
  src/api/factures-prestataires/generate.php
  src/api/factures-prestataires/list.php
  src/api/factures-prestataires/update.php
  src/api/utilisateurs-prestataires/create.php
  src/api/utilisateurs-prestataires/delete.php
  src/api/utilisateurs-prestataires/list.php
  src/api/utilisateurs-prestataires/update.php
  src/api/actes/index.php
  src/api/actes/import.php
  src/api/actes/desactiver-test.php
  src/api/actes/export.php
  src/api/actes/politique.php
  src/api/medicaments/index.php
  src/api/medicaments/import.php
  src/api/medicaments/export.php
  src/api/ordonnances/index.php
  src/api/ordonnances/reglages.php
  src/api/teleconsultations/index.php
  src/api/teleconsultations/public.php
  src/api/pec/list.php
  src/api/pec/show.php
  src/api/portail-adherent/pec.php
  src/api/portail-adherent/ordonnances.php
  src/api/portail-adherent/teleconsultations.php
  src/api/portail-adherent/teleconsultation-signal.php
  src/api/tiers-payant/search.php
  src/api/tiers-payant/facture-submit.php
  src/api/tiers-payant/factures.php
  src/api/tiers-payant/lookup.php
  src/api/tiers-payant/actes.php
  src/api/tiers-payant/medicaments.php
  src/api/tiers-payant/ordonnances.php
  src/api/tiers-payant/ordonnance-lookup.php
  src/api/tiers-payant/ordonnance-delivrer.php
  src/api/tiers-payant/ordonnance-print.php
  src/api/tiers-payant/teleconsultations.php
  src/api/tiers-payant/teleconsultation-signal.php
  src/pages/dashboard.php
  src/pages/statistiques.php
  src/pages/entreprises.php
  src/pages/assureurs.php
  src/pages/compagnies-assurance.php
  src/pages/primes-budget.php
  src/pages/utilisateurs-prestataires.php
  src/pages/factures-entreprises.php
  src/pages/factures-prestataires.php
  src/pages/pec-detail.php
  src/pages/nomenclature-actes.php
  src/pages/medicaments.php
  src/pages/ordonnances.php
  src/pages/teleconsultations.php
  src/pages/public/teleconsultation.php
)
# Uploaded and run first (additive and idempotent: CREATE TABLE IF NOT EXISTS, ADD COLUMN when missing, data fixes).
SCHEMA_FILES=(src/core/PlatformSchema.php database/012_platform_extensions.sql database/upgrade_platform.php)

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
"${SSH[@]}" "$TARGET" "cd '$REMOTE_DIR' && mkdir -p src/core/Subscription src/api/applications-mobiles src/api/souscriptions src/api/baremes-cotation src/pages/public config/subscription database database/samples public/images/assurplus public/js src/api/acces src/api/actes src/api/medicaments src/api/ordonnances src/api/teleconsultations src/api/portail-adherent src/api/tiers-payant"
echo "→ Database upgrade first (new tables and columns; the new code reads them)"
for f in "${SCHEMA_FILES[@]}"; do
  scp -o ControlPath="$CONTROL" -q "$LOCAL/$f" "$TARGET:$REMOTE_DIR/$f"
done
"${SSH[@]}" "$TARGET" "cd '$REMOTE_DIR' && php -l src/core/PlatformSchema.php >/dev/null && php -l database/upgrade_platform.php >/dev/null && php database/upgrade_platform.php" \
  || { echo "✗ Database upgrade failed: no code uploaded. Restore with: tar xzf backups/pre-website-$STAMP.tgz (in $REMOTE_DIR)"; exit 1; }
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
ordPage=$(curl -s -o /dev/null -w '%{http_code}' "$SITE_URL/ordonnances")
ordApi=$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "$SITE_URL/api/ordonnances")
tpFact=$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "$SITE_URL/api/tiers-payant/factures")
visio=$(curl -s -o /dev/null -w '%{http_code}' "$SITE_URL/visio/$(printf '0%.0s' {1..64})")
tlcJs=$(curl -s -o /dev/null -w '%{http_code}' "$SITE_URL/js/teleconsultation.js")
echo "  GET /ordonnances → $ordPage · GET /api/ordonnances → $ordApi · GET /api/tiers-payant/factures → $tpFact"
echo "  GET /visio/<unknown link> → $visio · GET /js/teleconsultation.js → $tlcJs"
if [ "$login" = "200" ] && [ "$page" = "302" ] && [ "$api" = "401" ] && [ "$subPage" = "302" ] && [ "$subApi" = "401" ] \
   && [ "$brand" -ge 1 ] && [ "$apLogo" = "200" ] && [ "$ordPage" = "302" ] && [ "$ordApi" = "401" ] && [ "$tpFact" = "401" ] \
   && [ "$visio" = "404" ] && [ "$tlcJs" = "200" ]; then
  echo "✓ Website updated. Backup: $REMOTE_DIR/backups/pre-website-$STAMP.tgz"
else
  echo "✗ Unexpected answer. Restore with: tar xzf backups/pre-website-$STAMP.tgz (in $REMOTE_DIR)"
  exit 1
fi
