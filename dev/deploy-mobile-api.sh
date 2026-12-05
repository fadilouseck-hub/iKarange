#!/bin/bash
# Deploys the Assur Plus mobile API to the I'KARANGE server over SSH/SFTP.
#
#   dev/deploy-mobile-api.sh user@host [remote_site_root]
#
# Run it yourself: SSH asks for the password/key here, in your terminal. Nothing secret is stored or printed.
# It uploads the API files, the online-subscription core (src/core/Subscription, mailer, PDF writer, encrypted
# storage, public config), migrations and the apps' public pages (legal pages, payment link), runs the additive
# installer (new tables, seeding, router hooks, MOBILE_SECRET), and smoke-tests the API and the pages.
#
# The insurer's underwriting matrix (config/subscription/matrix.local.json) and barème (config/subscription/
# formulas.local.json: premiums, limits, ceilings) are CONFIDENTIAL and never committed: no *.local.json file is
# uploaded by this script. Upload them yourself, then import them on the server (see the reminders at the end).
set -euo pipefail

TARGET="${1:?usage: dev/deploy-mobile-api.sh user@host [remote_site_root]}"
REMOTE_DIR="${2:-/home/modeling/ikarange}"
SITE_URL="${SITE_URL:-https://ikarange.mcedge.sn}"
LOCAL="$(cd "$(dirname "$0")/../legacy/ikarange" && pwd)"
STAMP="$(date +%Y%m%d-%H%M%S)"

# One connection for every step (one password prompt).
CONTROL="/tmp/ikarange-deploy-$$"
SSH=(ssh -o ControlMaster=auto -o ControlPath="$CONTROL" -o ControlPersist=120)
trap 'ssh -o ControlPath="$CONTROL" -O exit "$TARGET" >/dev/null 2>&1 || true' EXIT

echo "→ Checking $TARGET:$REMOTE_DIR"
"${SSH[@]}" "$TARGET" "test -f '$REMOTE_DIR/src/router.php' && test -f '$REMOTE_DIR/.env' && php -v | head -1" \
  || { echo "✗ $REMOTE_DIR does not look like the I'KARANGE site root (pass it as the 2nd argument)"; exit 1; }

# The mobile API uses the website's bootstrap (brand(), orgDisplayName(), term()) and config/brands.php, uploaded by
# dev/deploy-website.sh: deploy the website first.
"${SSH[@]}" "$TARGET" "grep -q 'function orgDisplayName' '$REMOTE_DIR/src/bootstrap.php' && grep -q 'function isMobileApiRequest' '$REMOTE_DIR/src/bootstrap.php' && test -f '$REMOTE_DIR/config/brands.php'" \
  || { echo "✗ The server's src/bootstrap.php is older than this mobile API: run dev/deploy-website.sh first, then this script."; exit 1; }

echo "→ Backing up files that will change"
"${SSH[@]}" "$TARGET" "cd '$REMOTE_DIR' && mkdir -p backups && tar czf backups/pre-mobile-api-$STAMP.tgz src/router.php \$(for p in src/api/mobile src/core src/pages/public config/subscription database/install_mobile_api.php src/api/applications-mobiles/souscriptions.php; do test -e \$p && echo \$p; done)"

echo "→ Uploading"
"${SSH[@]}" "$TARGET" "mkdir -p '$REMOTE_DIR/src/api/mobile' '$REMOTE_DIR/src/pages/public' '$REMOTE_DIR/src/core/Subscription' '$REMOTE_DIR/src/api/applications-mobiles' '$REMOTE_DIR/config/subscription' && mkdir -p -m 750 '$REMOTE_DIR/storage/mail' '$REMOTE_DIR/storage/subscriptions'"
scp -o ControlPath="$CONTROL" -q "$LOCAL/src/api/mobile/index.php" "$LOCAL/src/api/mobile/assistant.php" "$LOCAL/src/api/mobile/subscription.php" "$LOCAL/src/api/mobile/care.php" "$TARGET:$REMOTE_DIR/src/api/mobile/"
# PlatformSchema.php + 012: the installer creates the November 2026 tables; Spreadsheet.php: the matrix importer reads .xlsx/.csv.
# Ordonnances.php + Teleconsultations.php: required by src/api/mobile/care.php (GET prescriptions / teleconsultations),
# with what they load: Medicaments.php, ActesMedicaux.php, TiersPayant.php, PlatformSettings.php. AppleWallet.php: the
# member's Wallet card (GET me/card/wallet-pass), branded from config/brands.php.
scp -o ControlPath="$CONTROL" -q "$LOCAL/src/core/AppleWallet.php" "$LOCAL/src/core/Mailer.php" "$LOCAL/src/core/Pdf.php" "$LOCAL/src/core/SecureFiles.php" "$LOCAL/src/core/AccountDeletion.php" "$LOCAL/src/core/PlatformSchema.php" "$LOCAL/src/core/Spreadsheet.php" \
  "$LOCAL/src/core/Ordonnances.php" "$LOCAL/src/core/Teleconsultations.php" "$LOCAL/src/core/Medicaments.php" "$LOCAL/src/core/ActesMedicaux.php" "$LOCAL/src/core/TiersPayant.php" "$LOCAL/src/core/PlatformSettings.php" "$TARGET:$REMOTE_DIR/src/core/"
scp -o ControlPath="$CONTROL" -q "$LOCAL/src/core/Subscription/autoload.php" "$LOCAL/src/core/Subscription/Support.php" "$LOCAL/src/core/Subscription/Settings.php" \
  "$LOCAL/src/core/Subscription/Catalog.php" "$LOCAL/src/core/Subscription/Matrix.php" "$LOCAL/src/core/Subscription/Questionnaire.php" \
  "$LOCAL/src/core/Subscription/Engine.php" "$LOCAL/src/core/Subscription/Notifier.php" "$LOCAL/src/core/Subscription/Documents.php" \
  "$LOCAL/src/core/Subscription/AiReview.php" "$LOCAL/src/core/Subscription/Adjustment.php" "$LOCAL/src/core/Subscription/Setup.php" \
  "$LOCAL/src/core/Subscription/Applications.php" "$LOCAL/src/core/Subscription/Coverage.php" "$TARGET:$REMOTE_DIR/src/core/Subscription/"
# Public config only: the confidential *.local.json files (matrix, barème) are never uploaded by this script.
scp -o ControlPath="$CONTROL" -q "$LOCAL/config/subscription/defaults.php" "$LOCAL/config/subscription/questionnaire.json" "$LOCAL/config/subscription/formulas.provisional.json" "$TARGET:$REMOTE_DIR/config/subscription/"
scp -o ControlPath="$CONTROL" -q "$LOCAL/database/008_mobile_api.sql" "$LOCAL/database/009_feedback_assistant.sql" "$LOCAL/database/010_online_subscription.sql" "$LOCAL/database/011_subscription_underwriting.sql" "$LOCAL/database/012_platform_extensions.sql" "$LOCAL/database/upgrade_platform.php" "$LOCAL/database/import_medicaments.php" "$LOCAL/database/install_mobile_api.php" "$LOCAL/database/import_subscription_matrix.php" "$LOCAL/database/import_subscription_formulas.php" "$LOCAL/database/create_subscription_tester.php" "$LOCAL/database/process_deletion_request.php" "$TARGET:$REMOTE_DIR/database/"
scp -o ControlPath="$CONTROL" -q "$LOCAL/src/pages/public/legal.php" "$LOCAL/src/pages/public/privacy.php" "$LOCAL/src/pages/public/account-deletion.php" "$LOCAL/src/pages/public/payment-link.php" "$TARGET:$REMOTE_DIR/src/pages/public/"
# Back-office list of app contracts: reads the formula from the new contract snapshot (subscription.php no longer has the test catalogue).
scp -o ControlPath="$CONTROL" -q "$LOCAL/src/api/applications-mobiles/souscriptions.php" "$TARGET:$REMOTE_DIR/src/api/applications-mobiles/"
# Operator legal details: uploaded only if the server has none yet (the owner fills it on the server or here).
"${SSH[@]}" "$TARGET" "test -f '$REMOTE_DIR/config/public_legal.php'" || scp -o ControlPath="$CONTROL" -q "$LOCAL/config/public_legal.php" "$TARGET:$REMOTE_DIR/config/"

echo "→ Installing (tables, seeding, router hooks, secret)"
"${SSH[@]}" "$TARGET" "cd '$REMOTE_DIR' && for f in src/api/mobile/index.php src/api/mobile/assistant.php src/api/mobile/subscription.php src/api/mobile/care.php src/pages/public/privacy.php src/pages/public/account-deletion.php src/pages/public/payment-link.php src/core/Mailer.php src/core/Pdf.php src/core/SecureFiles.php src/core/AccountDeletion.php src/core/PlatformSchema.php src/core/Spreadsheet.php src/core/Ordonnances.php src/core/Teleconsultations.php src/core/Medicaments.php src/core/ActesMedicaux.php src/core/TiersPayant.php src/core/PlatformSettings.php src/core/AppleWallet.php src/core/Subscription/*.php config/subscription/defaults.php database/install_mobile_api.php database/upgrade_platform.php database/import_subscription_matrix.php database/import_subscription_formulas.php src/api/applications-mobiles/souscriptions.php; do php -l \$f >/dev/null || { echo \"✗ \$f\"; exit 1; }; done && php database/install_mobile_api.php && php -l src/router.php"

echo "→ Smoke test"
code=$(curl -s -o /dev/null -w '%{http_code}' "$SITE_URL/api/mobile/v1/me")
body=$(curl -s "$SITE_URL/api/mobile/v1/me")
echo "  GET /api/mobile/v1/me → $code $body"
if [ "$code" = "401" ] && echo "$body" | grep -q '"unauthorized"'; then
  echo "✓ Mobile API is live. Backup: $REMOTE_DIR/backups/pre-mobile-api-$STAMP.tgz"
  for page in confidentialite suppression-compte; do
    echo "  GET /assurplus/$page → $(curl -s -o /dev/null -w '%{http_code}' "$SITE_URL/assurplus/$page")"
  done
  echo "  GET /api/mobile/v1/products → $(curl -s -o /dev/null -w '%{http_code}' "$SITE_URL/api/mobile/v1/products")"
  echo ""
  echo "Reminder — underwriting matrix (confidential, never committed, not uploaded by this script):"
  echo "  scp legacy/ikarange/config/subscription/matrix.local.json $TARGET:$REMOTE_DIR/config/subscription/"
  echo "  ssh $TARGET \"cd '$REMOTE_DIR' && php database/import_subscription_matrix.php config/subscription/matrix.local.json\""
  echo "  Until it is imported, every application goes to staff review (\"Tarification par l'assureur\")."
  echo "Reminder — insurer barème: premiums, limits, ceilings (confidential, never committed, not uploaded by this script):"
  echo "  scp legacy/ikarange/config/subscription/formulas.local.json $TARGET:$REMOTE_DIR/config/subscription/"
  echo "  ssh $TARGET \"cd '$REMOTE_DIR' && php database/import_subscription_formulas.php --dry-run && php database/import_subscription_formulas.php\""
  echo "  Until it is imported, the apps show the provisional formulas (\"Tarif provisoire\")."
  echo "E-mails: set MAIL_TRANSPORT=mail, MAIL_FROM, MAIL_FROM_NAME and APP_URL in the server .env (default transport: log)."
else
  echo "✗ Unexpected answer. Restore with: tar xzf backups/pre-mobile-api-$STAMP.tgz (in $REMOTE_DIR)"
  exit 1
fi
