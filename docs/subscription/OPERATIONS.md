# Online subscription — operations guide

How the online subscription with underwriting approval is run, configured, deployed and tested.
The rules themselves are in [`DESIGN.md`](DESIGN.md) (normative) and the choices still to confirm with the insurer
are in [`OPEN-QUESTIONS.md`](OPEN-QUESTIONS.md). The mobile API contract is [`docs/api/openapi.yaml`](../api/openapi.yaml).

> The repository is public. The insurer's per-pathology **rates, levels and exclusions are confidential**: they live
> only in the database (`sub_matrix`) and in the git-ignored file `legacy/ikarange/config/subscription/matrix.local.json`.
> The insurer's **barème figures** (premiums, limits, ceilings, per-line rates) live only in the database
> (`sub_formulas`, `sub_formula_prices`, `sub_formula_guarantees`) and in the git-ignored file
> `legacy/ikarange/config/subscription/formulas.local.json`.
> Never paste either into a commit, a commit message, an issue, a fixture, a test, a screenshot or this document:
> tests and examples use made-up numbers.

Script names marked "(see dev/)" or "(see database/)" are the intended names; check the folder for the exact file.

---

## 1. The journey in one page

| Who | Where | What |
|---|---|---|
| Visitor | App, Welcome › **Nouvelle souscription** | Creates an account (e-mail + password, no SMS), chooses a formula, adds beneficiaries (spouse, children), answers the medical questionnaire for each, uploads the documents, sees the estimate, accepts the declaration (CIMA art. 18 and 19) and submits. Receives the e-mail "Demande reçue". |
| Staff | Back-office › **Souscriptions** | Reviews the application (matrix proposal, documents, checks), adjusts the decision, then **approves**, **requests information** or **rejects**. |
| Applicant | App or e-mail | After approval, pays the contract (in the app, or from the payment link in the e-mail). Staff can also record a payment received in cash or by transfer. |
| Server | — | On payment: creates the members and their member numbers, activates the contract, generates the invoice and contract PDFs, e-mails the member (both PDFs) and the insurer, and makes the virtual card available for every beneficiary. |

Application statuses: `draft` (Brouillon) → `submitted` → (`info_requested` → `submitted`)* → `approved`
(contract waiting for payment) → `active`; or `rejected`; or `cancelled` (by the applicant, before approval).

Company-plan members (IPM) are not affected: they keep their journey and never see the subscription screens.

---

## 2. Staff guide (back-office)

Access requires the **`souscriptions`** permission (Gestion des accès › profile). Administrators have it.

Who manages access: back-office menu **Gestion des accès** (`/gestion-acces`), visible to the role **Administrateur**
(every module) and to a profile that includes "Gestion des accès". Tabs: **Utilisateurs** (staff accounts: role
Administrateur or Gestionnaire, access profile, active flag, password of 8 characters or more), **Profils d'accès**
(modules per profile, same list as the menu) and **Journal** (last 200 changes: who, when, which fields; never a
password). The rights are enforced by the server (`requirePermission()` in `src/bootstrap.php`) for Gestion des
accès, Utilisateurs prestataires, Compagnies d'assurance, Souscriptions, Applications mobiles and the November 2026
modules; the other legacy modules still only hide their menu entry. A Gestionnaire holding "Gestion des accès" only
grants modules he has himself, never the Administrateur role nor "Gestion des accès"; nobody changes his own role,
profile or active flag, and each organization keeps one active Administrateur. Role, profile and deactivation
changes apply at the user's next click (the session is re-read on every request). A new insurer created under
**Assureurs** gets an administrator `<slug>-admin` with a random password shown once, and three editable profiles
(Administrateur, Gestionnaire, Consultation).

### 2.1 Souscriptions (`/souscriptions`)

1. **Queue**: filter by status, search by name or number (`DEM-YYYY-NNNNN`), counts per status. Start with the
   `submitted` applications.
2. **Detail** (`/souscriptions/{id}`):
   - applicant, formula, beneficiaries;
   - per beneficiary, the matrix table: answers, proposed level per pathology family, rate, exclusions, BMI and blood
     pressure flags;
   - documents (secure download — files are stored encrypted);
   - automatic consistency checks (always run, no AI) and, if enabled, the AI consistency note (§3.3) — a hint, never
     a decision;
   - history (every action, who, when).
3. **Decision editor**: accept or refuse a beneficiary, set the family levels (1–4), add an extra rate, add or
   remove exclusions. The premium is recomputed live. The matrix only *proposes*: staff always decide.
   Applications whose proposal is `review` need a human look first: more than 2 pathology families with a
   surcharge, an item "à évaluer", a missing price ("Tarif manquant"), a BMI or blood-pressure alert, or no matrix
   loaded. `ineligible` means a beneficiary is over the subscription age limit.
4. **Actions**:
   - **Approve** → the contract is created (`pending_payment`), the applicant gets the e-mail with the final premium,
     the contract number and the **payment link** (valid `paymentLinkDays`, 15 days by default), and sees it in the app;
   - **Request information** (message) → the applicant edits or adds documents in the app and submits again;
   - **Reject** (reason) → e-mail and in-app message to the applicant.
5. **After approval**: re-send the payment link (e.g. expired), **record a manual payment** (cash, transfer —
   this activates the contract exactly like an online payment), download the invoice and the contract.

Who approves: any user with the `souscriptions` permission (see OPEN-QUESTIONS 14 for a possible two-person rule).

### 2.2 Barèmes de cotation (`/baremes-cotation`)

Formulas (annual limit per person and per family), price tables, guarantees with their claim settings (type of care,
rate, ceiling, period), the *provisoire* flag, the settings (age rules, waiting periods, insurer notification
e-mails, S/P brackets, payment-link validity, member-number prefix) and the matrix editor (levels/rates/exclusions
per questionnaire item). The matrix is imported and exported as an **Excel (.xlsx) or CSV** file ("Importer un
fichier Excel/CSV", "Exporter (Excel)", "CSV"; with no matrix yet, "Télécharger le modèle" gives every questionnaire
item without rule): one sheet with a "Paramètre | Valeur" block (version, source, families surcharged at most,
confidential), a "Famille | Libellé" block and the affections table ("Identifiant | Affection | Groupe | Règle |
Famille | Niv. 3 : taux % | Niv. 2 possible | Exclusion (niv. 4) | À définir"; Oui/Non, rate = integer 0-500). Edit
it in Excel without changing the headers or the identifiers; an import becomes a new active version. A file with an
error is refused as a whole, the message giving the line and the item (never the value). A JSON file in the stored
format is still accepted. The exported file holds the insurer's confidential values: do not e-mail or share it
outside the insurer and the owner. See §5 to load or update the barèmes.

### 2.3 Ajustement annuel (`/ajustement-annuel`)

See §7.

### 2.4 E-mails sent

| Event | To |
|---|---|
| `application_submitted` | applicant — number and next steps |
| `application_submitted_staff` | insurer/staff recipients (`notifyEmails`) — new application to review, with a link to the back-office |
| `information_requested` | applicant — staff message |
| `application_approved` | applicant — final premium, contract number, payment link |
| `application_rejected` | applicant — reason |
| `payment_received` | applicant — member number(s), invoice PDF and contract PDF attached |
| `contract_activated_insurer` | `notifyEmails` (fallback: the organization's contact e-mail) — summary and contract PDF |

Every attempt is logged in `sub_mail_log` (recipient, subject, event, status, error): check it first when someone
says they received nothing.

### 2.5 Prises en charge of online members

For a member covered by an online contract (principal or dependant), the barème lookup of a prise en charge
(back-office and provider portal) uses the contract's benefit schedule first: the rate and the ceiling of the line
for that type of care are applied automatically, as for a company barème (DESIGN §9). Then:

- **Maternité**: both forms (back-office and provider portal) ask for the sub-type: "Accouchement simple" (the
  default), "Accouchement multiple", "Accouchement chirurgical" or "Suivi pré/post-natal" (pre/post-natal care).
  Each has its own line. A maternité prise en charge without a sub-type (sent by an older client) gets no line: the
  contract's coverage rate, without a ceiling.
- **Per-person annual limit** (plafond annuel): applied automatically only to prises en charge entered on the
  provider portal (consumption of the current calendar year); those entered in the back-office are not capped on it.
- **Family limit**: an alert appears from 80 % and at 100 % of the family's annual limit, counted over the contract
  year of the care (each renewal starts a new year) ("Plafond annuel de la famille bientôt atteint / atteint"). It
  does not block anything: staff decide.
- **Waiting periods**: care inside a waiting period is accepted but flagged ("Dans le délai d'attente : …").
- **Checked by hand**: the daily room caps, formula A's number of hospitalisations per year, and chronic diseases
  inside their waiting period. For formula B, room charges entered as "Hospitalisation" count against the treatment
  ceiling unless staff split them (OPEN-QUESTIONS 26). Ambulance is the type "Autre".

Contracts approved before the schedule existed keep using the formula's coverage rate without per-line ceilings.

---

## 3. Configuration (server `.env`)

Set on the server only. `.env` is never committed and its values are never printed in logs, tickets or chats.

| Variable | Meaning |
|---|---|
| `MAIL_TRANSPORT` | `mail` = send with PHP `mail()` (OVH hosting). `log` (default) = nothing is sent, each e-mail is written to `legacy/ikarange/storage/mail/*.eml` (git-ignored). Keep `log` everywhere except production. |
| `MAIL_FROM` | Sender address of the e-mails (must be allowed to send from the hosting's domain). Default: `no-reply@` + the host of `APP_URL`. |
| `MAIL_FROM_NAME` | Sender display name. Default: `Assur Plus`. |
| `APP_URL` | Public base URL of the site, used in e-mail links (back-office link, payment link `{APP_URL}/assurplus/paiement/{token}` and its return page). Must be the real `https://` URL in production: when unset, the host of the current request is used, which is wrong for anything sent from a script. |
| `SUBSCRIPTION_ORG_ID` | Id (`organizations.id`) of the organization that offers online subscription. Public endpoints (`GET products`, `GET subscription/questionnaire`) and `POST auth/register` have no signed-in user to take the organization from. When unset (or not an active organization): the active organization with slug `assurplus`, else the first active organization. Set it explicitly in production. |
| `SUBSCRIPTION_AI_REVIEW` | `1` turns on the optional AI consistency note at submission (§3.3). Off by default (any other value). |
| `ANTHROPIC_API_KEY` | Key used by the AI note (and by the in-app assistant). Without it the AI note is skipped even when `SUBSCRIPTION_AI_REVIEW=1`. |
| `MOBILE_SECRET` | Existing mobile-API secret (≥ 32 random characters, added to `.env` by `database/install_mobile_api.php` if missing, never printed). The key of the encrypted storage of the application documents: without it, document uploads answer 503 `storage_unavailable`. Never change it once documents are stored (they could no longer be decrypted). |

### 3.1 Organization data

- On first use for an organization, the server seeds what is missing: the settings (defaults of
  `config/subscription/defaults.php`), the formulas when the organization has none — for the subscription
  organization, from the insurer's barème `config/subscription/formulas.local.json` **if that git-ignored file is
  present** (§5.1) and passes the importer's validation (an invalid file is logged and nothing is written from it),
  otherwise (and for any other organization) the three provisional formulas of
  `config/subscription/formulas.provisional.json` — and, for the subscription organization only, the matrix from
  `config/subscription/matrix.local.json` **if that git-ignored file is present and no matrix exists yet** (§4
  step 5). Nothing is overwritten afterwards.
- The online-subscription company ("Particuliers — souscription en ligne") is created once per organization:
  applicants and their dependants are attached to it.
- `notifyEmails` (Barèmes de cotation › Paramètres): who receives new applications and activations at the
  insurer. Fallback: `organizations.contact_email`. Still to confirm with the insurer (OPEN-QUESTIONS 16).

### 3.2 Waiting periods, age rules

Settings per organization, defaults in `config/subscription/defaults.php`: maximum age at subscription 60, at renewal
70, +25 % from 56 to 70, waiting periods (Lunetterie 6 months, Maternité 10, Prothèses 10, Maladies chroniques 12).
Waiting periods run from the contract start date (payment date); claims inside the period are accepted but flagged
for staff.

### 3.3 Optional AI note

With `SUBSCRIPTION_AI_REVIEW=1` and `ANTHROPIC_API_KEY`, the server sends a **pseudonymized** summary (age, sex,
answers, biometrics — no name, no contact, no documents) at submission and stores a short consistency note for staff.
It never decides. Turn it on only once the privacy policy mentions it and the insurer agreed (OPEN-QUESTIONS 17).

---

## 4. Deploying

Production changes need the owner's approval at the time of the action. The deploy scripts are run by the owner (or
the person the owner assigns) from their own terminal: SSH asks for the password or key there, nothing secret is
stored or printed. Each script backs up the files it replaces and prints the restore command.

1. **Commit first.** `dev/deploy-website.sh` refuses to run with uncommitted website files, and refuses to overwrite a
   server file that was edited outside git.
2. **Mobile API, migrations, configuration**:
   ```bash
   dev/deploy-mobile-api.sh user@host [remote_site_root]
   ```
   Uploads the mobile API (including the subscription code and the mailer), the migrations (including
   `database/011_subscription_underwriting.sql`), the public questionnaire `config/subscription/questionnaire.json`
   and the defaults, the public payment-link pages, the importers (`database/import_subscription_matrix.php`,
   `database/import_subscription_formulas.php`), then runs `php database/install_mobile_api.php` and smoke-tests
   the API. The installer is additive: `CREATE TABLE IF NOT EXISTS` from the SQL files, then
   `SubscriptionSetup::upgradeSchema()` adds the 5 barème columns to `sub_formulas` (`family_limit`) and
   `sub_formula_guarantees` (`type_acte`, `rate`, `ceiling`, `ceiling_period`) when they are missing and prints
   which ones it added. No other table is altered and nothing is dropped. Check that the script's upload list
   contains every new file (see dev/).
3. **Back-office pages** (Souscriptions, Barèmes de cotation, Ajustement annuel, the link from Applications mobiles):
   ```bash
   dev/deploy-website.sh user@host [remote_site_root]
   ```
4. **Server `.env`**: add the variables of §3 (`MAIL_TRANSPORT=mail` only when the sender is ready).
5. **Confidential matrix** — the file is never committed and never uploaded by the deploy scripts:
   - the owner copies `legacy/ikarange/config/subscription/matrix.local.json` to the server
     (`config/subscription/matrix.local.json`, outside the public web root);
   - on the server, from the site root:
     ```bash
     php database/import_subscription_matrix.php   # (see database/ for its options: file path, organization)
     ```
     It stores the matrix as a new version in `sub_matrix` and makes it the active one (earlier versions are kept).
     If the file is already in place when the subscription is first used and no matrix exists yet, the server
     imports it by itself ("import automatique"); the script is for later updates;
   - then delete the copied file from the server, or keep it only in that git-ignored location;
   - the CLI also reads an Excel (.xlsx) or CSV file in the format of the back-office export:
     `php database/import_subscription_matrix.php config/subscription/matrix.local.xlsx --dry-run`
     (`config/subscription/*.local.*` files are git-ignored), then without `--dry-run`;
   - alternative: "Importer un fichier Excel/CSV" in Barèmes de cotation › Matrice médicale (an Excel or CSV file
     in the format of "Exporter (Excel)"; the JSON file is accepted too).
   Without an active matrix nothing breaks: no surcharge is computed, every application goes to review and the
   estimate says "Tarification par l'assureur".
6. **Confidential barème** — same rule, the file is never committed and never uploaded by the deploy scripts:
   copy `legacy/ikarange/config/subscription/formulas.local.json` to `config/subscription/` on the server, run
   `php database/import_subscription_formulas.php --dry-run` then `php database/import_subscription_formulas.php`,
   and check that `{APP_URL}/config/subscription/formulas.local.json` answers 404 (§5.1).
   Without it the provisional formulas stay in place ("Tarif provisoire").
7. **Check**: `GET {APP_URL}/api/mobile/v1/products` and `GET {APP_URL}/api/mobile/v1/subscription/questionnaire`
   answer 200 without a token; `products` lists Aar, Karangue and Tawfex with `provisional: false` once step 6 is
   done; the back-office shows Souscriptions and Barèmes de cotation (with the *provisoire* banner while a
   provisional formula is active); with `MAIL_TRANSPORT=mail`, submit a synthetic test application and check
   `sub_mail_log`.

Never run `database/run_seed.php` (demo data) on production.

---

## 5. Loading and updating the barèmes

The insurer's barèmes ("Grille de cotation Assur+", received 12/11/2026: formulas Aar, Karangue and Tawfex) are in
the git-ignored file `legacy/ikarange/config/subscription/formulas.local.json` (format: DESIGN §3.1). Its figures
never go into the repository — not in a commit, a commit message, a test, a fixture, an issue, a screenshot or this
document. Without it, three **provisional** formulas (Essentiel, Sérénité, Premium, placeholder prices from
`config/subscription/formulas.provisional.json`) are in place: the apps show "Tarif provisoire" and the back-office
shows a banner. How the grid was read (price per person, periods, shared ceilings, family limit…) is listed in
OPEN-QUESTIONS 21–31.

### 5.1 Import or update from the file

The deploy scripts never upload this file. The owner (or the person the owner assigns), with the owner's approval
for production:

1. copy the file to the server, next to the other configuration (outside the public web root):
   ```bash
   scp legacy/ikarange/config/subscription/formulas.local.json user@host:<site root>/config/subscription/
   ```
2. on the server, from the site root, validate without writing any formula:
   ```bash
   php database/import_subscription_formulas.php --dry-run
   ```
   Usage: `php database/import_subscription_formulas.php [path] [--org=ID] [--dry-run]`; `path` defaults to
   `config/subscription/formulas.local.json`, `--org` to `SUBSCRIPTION_ORG_ID` (else the organization with slug
   `assurplus`, else the first active one). The script validates the whole file first, without any database
   access: when a formula is invalid, nothing is written and the message names the formula. `--dry-run` stops
   there (no connection, no column added). Exit code 1 on any error.
3. import:
   ```bash
   php database/import_subscription_formulas.php
   ```
   After the same validation, the script adds the missing barème columns (`SubscriptionSetup::upgradeSchema()`,
   §4 step 2), then imports. Formulas are matched by `code` within the organization: created, or updated with their
   prices and guarantees replaced; a field left out of the file goes back to its default, as for a new formula, so
   an update gives the same result as a fresh import. The organization's other provisional formulas are retired
   (deleted, or deactivated when an application refers to them); other non-provisional formulas are left as they
   are. The script prints, per formula, the code, the name and counts (price rows, guarantee lines, claim lines),
   then the created / updated / retired / kept summary. It never prints an amount, a rate or a ceiling, so its
   output can be pasted into a report.
   Running it again with the same file is safe (the formulas are updated in place).
4. check that `{APP_URL}/config/subscription/formulas.local.json` answers **404**, not the file (the root
   `.htaccess` rewrites every request into `/public`, where no such file exists). Then delete the copied file from the server, or
   keep it only in that git-ignored location.
5. check `GET {APP_URL}/api/mobile/v1/products`: the three formulas with `provisional: false`.

If the file is already on the server when the subscription is first used and the organization has no formula yet,
the server seeds from it by itself; the script is for every later update.

### 5.2 Edit in the back-office

*Barèmes de cotation › Formules*, for each formula:

1. name, tagline/description, coverage rate, territoriality, annual limit per person ("Plafond annuel par
   personne") and per family ("Plafond annuel par famille"; empty = none for both), fees, maximum number of
   dependants;
2. guarantees: label, rate label, limit label (as printed on the barème) and, for lines that apply to claims:
   "Type d'acte" ("—" = display only), "Taux %" (empty = the formula's rate), "Plafond (F CFA)" (empty = frais
   réels) and "Période" (par événement / par an / tous les 2 ans civils). The type of care links the line to the
   prises en charge of online members: its rate and ceiling are then applied automatically (DESIGN §9). Each type
   of care can be used once per formula. For maternité, give each sub-type its own line ("Accouchement simple",
   "Accouchement multiple", "Accouchement chirurgical", "Suivi pré/post-natal"): "Maternité (sans sous-type)" only
   applies to maternité prises en charge without a sub-type, or whose sub-type has no line;
3. price table: one row per beneficiary type (`principal`, `spouse`, `child`) and age band (`age_min`..`age_max`,
   inclusive), with the **annual** amount in FCFA. Cover every age that can subscribe (0 to 60) and renew (up to 70)
   for each beneficiary type: a beneficiary without a matching row sends the application to review ("Tarif manquant");
4. untick **provisoire** — the apps stop showing "Tarif provisoire" and the banner disappears.

Back-office edits are stored in the database only: the file is not rewritten. A later import of the file replaces
the formulas it contains (fields, prices and guarantees; a field left out of the file goes back to its default), so
report the same change in the local file (and keep it out of git) before importing again.

### 5.3 Effect on applications and contracts

- A draft is re-estimated with the new prices the next time it is saved; staff see the current prices when they
  review.
- An approved application keeps the premium that was approved (it is the contract premium).
- A contract keeps the barème frozen in it at approval (rates, ceilings, per-person and family limits): a change
  applies to new contracts and renewals, not to running ones (OPEN-QUESTIONS 31).
- Make sure no formula that the insurer does not offer stays available to new applicants (the import retires the
  provisional ones; deactivate any other in the back-office).

---

## 6. Going live with real payment providers

Today the checkout is the server's **test page** ("MODE TEST — aucun débit réel"): no provider is called. Staff can
record real payments received another way (cash, transfer), which activates the contract. To take payments online:

**Missing (business)**
- merchant accounts: Wave (business/merchant API), Orange Money (merchant API, per country), and a card acquirer or
  payment aggregator;
- the contractual return flows (settlement, fees, refunds) and who reconciles them.

**Missing (code)**
- per provider: creating the checkout (in place of the test page URL returned by `POST payments` and used by the
  payment-link page), and a **webhook** endpoint that verifies the provider's signature, confirms the payment
  server-side and runs the same activation as the test page (the app's outcome is never trusted);
- provider keys and webhook secrets in the server `.env` (never committed);
- phone numbers outside Senegal (the current check accepts `+221` only) if Mali and Mauritania are opened;
- removing the test page and the "(test)" labels once every enabled method is real;
- reconciliation view and refunds (not built).

**Missing (stores and legal)**
- store declarations (Play data safety, App Store privacy) updated for the real providers;
- privacy policy and CGU mention of the providers.

---

## 7. Annual S/P adjustment

Back-office › **Ajustement annuel**:

1. choose a 12-month period;
2. the page computes, for the organization's online contracts, the premiums collected and the claims, the S/P ratio
   (claims / premiums, in %), the bracket and the proposed majoration;
3. record the decision (stored in `sub_adjustments`).

Default brackets (editable in Barèmes de cotation › Paramètres): 0–64 % → 0; 65–79 → 15; 80–89 → 30; 90–99 → 45;
100–109 → 60; 110–119 → 75; 120–129 → 90; ≥ 130 → révision tarifaire.
The decision is applied at renewal; renewal itself is not automated yet (OPEN-QUESTIONS 18).

---

## 8. Testing locally

Local only, on the local MySQL copy, with synthetic data. Never point these tools at production.

1. **Server**: `dev/serve.sh` — PHP built-in server on `http://localhost:8080` with the local database settings,
   `APP_URL=http://localhost:8080/` and a development `MOBILE_SECRET`. `MAIL_TRANSPORT` is unset, so e-mails are
   written to `legacy/ikarange/storage/mail/*.eml` instead of being sent: open them to check content and links.
2. **Tables and seeding**: run `php legacy/ikarange/database/install_mobile_api.php` once with the same database
   variables as `dev/serve.sh`. It creates the missing tables, adds the missing barème columns and seeds what the
   subscription organization lacks: the settings, the formulas (from `formulas.local.json` when present, else the
   provisional ones) and the matrix (from `matrix.local.json` when present); it also adds the missing router hooks
   (and `MOBILE_SECRET` to `.env` when missing). Existing data is not modified.
3. **Matrix** (optional): `php legacy/ikarange/database/import_subscription_matrix.php` (see database/) imports the
   local git-ignored `matrix.local.json`. Without it, every application goes to review — also worth testing.
   **Barèmes** (optional): `php legacy/ikarange/database/import_subscription_formulas.php --dry-run`, then without
   `--dry-run` and with the same database variables as `dev/serve.sh` (otherwise it uses those of `.env`), imports
   the local git-ignored `formulas.local.json` (and retires the local provisional formulas).
   Needed only when the organization already had formulas (otherwise step 2 seeded them from the file), or after
   the file changed. Automated tests use made-up formulas and numbers only, never the values of that file.
4. **End-to-end API test**: `dev/test-subscription-flow.*` (see dev/; its header lists what it covers) — intended to
   register a synthetic applicant, save an application, upload documents, submit, approve it as staff, pay on the test
   page and check the activation (member numbers, card per beneficiary, invoice, e-mails in `storage/mail`).
5. **Back-office test**: `dev/test-backoffice.*` (see dev/) — intended to cover the Souscriptions queue and detail,
   the decision preview, approve / request information / reject, manual payment, Barèmes de cotation and Ajustement
   annuel.
6. **Apps against the local server**: iOS scheme `AssurPlus` with `-APIBaseURL http://localhost:8080/api/mobile/v1`;
   Android `live` debug build with the extra `APIBaseURL http://10.0.2.2:8080/api/mobile/v1`. Approve the application
   in the local back-office (`http://localhost:8080/souscriptions`), then pay on the test page.
7. **Apps without a server**: the MockAPI scheme (iOS) and the `mock` flavor (Android) simulate the whole journey,
   including the staff approval (see `ios/README.md` and `android/README.md`).

Useful checks: `sub_mail_log` (every e-mail attempt), `sub_application_events` (audit trail of an application),
`sub_notifications` (what the app shows in Notifications).
