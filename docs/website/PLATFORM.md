# Website: November 2026 extensions

Built from the insurer's feedback of 16/11/2026. Same code and database for both brands (see [BRANDS.md](BRANDS.md)).
Open points to confirm with the insurer are in [OPEN-QUESTIONS.md](../subscription/OPEN-QUESTIONS.md), §"Tiers payant,
ordonnances, téléconsultation".

| Module | Back-office page (permission key) | Provider portal (`/tiers-payant`) | Member portal |
|---|---|---|---|
| Access rights | Gestion des accès `/gestion-acces` (`acces`) | — | — |
| Invoices paid / not paid | Factures prestataires / entreprises | tab **Mes factures** | — |
| Acts nomenclature | Nomenclature des actes `/nomenclature-actes` (`nomenclature`) | field **Acte** of the PEC form | — |
| Medication catalogue | Médicaments `/medicaments` (`medicaments`) | autocomplete of the ordonnance form | — |
| Ordonnances | Ordonnances `/ordonnances` (`ordonnances`, read-only) | tab **Ordonnances** | tab **Mes ordonnances** |
| Teleconsultation | Téléconsultations `/teleconsultations` (`teleconsultations`, read-only) | tab **Téléconsultations** | tab **Mes téléconsultations** |

Administrators see every module. **Existing access profiles do not get the four new keys** (`nomenclature`,
`medicaments`, `ordonnances`, `teleconsultations`): add them in Gestion des accès › Profils d'accès where needed.

## Access rights

- The server checks the rights (`requirePermission()` in `src/bootstrap.php`, helpers in `src/core/AccessControl.php`)
  for Gestion des accès, Utilisateurs prestataires, Compagnies d'assurance, Souscriptions, Applications mobiles and
  the modules above. The other legacy modules still only hide their menu entry (follow-up).
- Staff sessions are re-read from `users` on every request: a role, profile or deactivation change applies at the
  next click.
- A Gestionnaire holding `acces` only grants modules he has himself, never the Administrateur role nor `acces`.
  Nobody changes his own role, profile or active flag; each organization keeps one active Administrateur.
- Every change is written to `access_audit` (tab **Journal**, last 200 changes, never a password).
- A new insurer (Assureurs) gets an administrator `<slug>-admin` with a random password shown once and three profiles
  (Administrateur, Gestionnaire, Consultation).
- Existing administrator profiles (name starting with "Admin", or holding `acces`) get the new modules
  `nomenclature`, `medicaments`, `ordonnances`, `teleconsultations` from `database/upgrade_platform.php`; an
  administrator grants them to other profiles in Gestion des accès.

## Invoices

- Setting an invoice to **Payée** sets *Montant déjà réglé* to the total and records `date_paiement`; a payment equal
  to the total sets the status to Payée (`src/core/Invoices.php`). Old rows saved as Payée with 0 paid are displayed
  as fully paid (`Invoices::effectivePaid()`); the stored values are corrected only by the data fix below.
- Statements: the signature box reads `term('payeur')` (IPM on I'KARANGE, Compagnie on Assur Plus); statements use the
  invoice's own period and company.
- Providers see their invoices, status, paid amount, balance and payment date in **Mes factures**
  (`GET /api/tiers-payant/factures`, their own invoices only).
- A provider invoice can be **Rejetée** (Factures prestataires): reason required (`motif_rejet`, shown in **Mes
  factures**), only from En attente / Validée with nothing paid, final. Its prises en charge (provider, period and
  company of the invoice) go back to *approuvée* so the provider submits a corrected invoice
  (`Invoices::releasePecs()`). Schema: `factures_prestataires.statut` gains `rejetee`, new column `motif_rejet`
  (`PlatformSchema`, run by `upgrade_platform.php`).

## Acts nomenclature and the "Acte" field

- Catalogue per organization: code, libellé, type d'acte (the PEC types), sous-type, tarif (whole FCFA), actif.
  Import as Excel (.xlsx) or CSV (`Code | Libellé | Type d'acte | Sous-type | Tarif (FCFA) | Actif`; usual aliases
  accepted): preview, then apply as a whole (one transaction); export and template from the same page.
- In the PEC forms (portal and back-office) **Acte** comes after *Type d'acte*: the list shows the acts of that type;
  choosing one fills the amount with its tariff (editable). Code and libellé are copied on the PEC.
- Amount above the tariff: a **staff setting** at the top of Nomenclature des actes (`/api/actes/politique`, per
  organization, who and when kept): `signaler` (default: accepted, flagged `[TARIF NOMENCLATURE]` for staff),
  `plafonner` (brought down to the tariff) or `refuser` (error). `TP_DEPASSEMENT_TARIF` in `.env` is only the default
  until staff save a value (`src/core/PlatformSettings.php`, table `platform_settings`).
- Official template ("Télécharger le modèle"): `Code | Libellé | Type d'acte | Sous-type | Tarif (FCFA) | Actif`
  (required: Code, Libellé, Type d'acte, Tarif).
- The insurer's list (Imed procedures with tariffs) is **not loaded yet**. Until it arrives, the committed fictional
  sample `legacy/ikarange/database/samples/actes-test.csv` (27 acts, codes `TEST-`, invented round tariffs, every
  type of care) fills the "Acte" field. Once the real list is imported, the banner **"Désactiver les codes TEST-"** on
  Nomenclature des actes (`POST /api/actes/desactiver-test`) or `--desactiver-test` of the CLI switches them off
  (never deleted: prises en charge keep their snapshot). The real tariffs are the insurer's data: never commit them.
- CLI: `php database/import_actes.php <file> [--org=ID] [--apply] [--desactiver-absents] [--desactiver-test]`
  (check only without `--apply`; prints counts per type, never a tariff).
- Tariffs and prices are for staff and providers only. The mobile API and the member portal never send an act
  tariff or a medicine price (test: `dev/test-tiers-payant.php`, step "Mobile API: no catalogue price").

## Medication catalogue

- Per organization: code (generated `MED-00001…` when empty), nom, DCI, forme, dosage, conditionnement, famille, prix
  (whole FCFA), actif. Import/export as on the acts page (`Code | Nom | DCI | Forme | Dosage | Conditionnement | Famille |
  Prix (FCFA) | Actif`). Rows without a code match on nom + dosage + forme + conditionnement. Staff also add and edit
  medicines by hand, and filter the list by family.
- **The insurer's price list is accepted as it is** (.xlsx, first sheet, or CSV): `Famille d'actes | NOART | LIBART |
  P. PUBLIC | Nomenclature` → famille, code (upsert key), nom, prix; unknown or empty columns are ignored, a line whose
  name starts with "Total" (no family) is skipped. The import shows added / updated / unchanged / skipped / errors
  before anything is written. Families in the December 2026 list: PPH - Pharmacie, SVAC - Vaccins, PCONT - Contraceptif.
- **These prices are the insurer's confidential data: keep the file outside the repository; never commit it nor any
  CSV / SQL / seed derived from it.** Two ways to load it on a server:
  - back office: Médicaments › "Importer un fichier Excel/CSV" (preview, then apply);
  - CLI, from the site root, with the file outside the site:
    ```
    php database/import_medicaments.php /path/outside/the/site/medicaments-prix.xlsx --org=ID            # check only
    php database/import_medicaments.php /path/outside/the/site/medicaments-prix.xlsx --org=ID --apply    # write
    ```
    (`--desactiver-absents` also deactivates the medicines missing from the file; prices are never printed; without
    `--org` the Assur Plus organization is used.) Re-running with a newer list updates prices by NOART.
- Prices: staff (Médicaments, Ordonnances) and providers (prescriber search, pharmacy dispensing) see them; the member
  apps and portal never receive them (`GET prescriptions` sends names, quantities and the ordonnance number only).

## Ordonnances

- Written by a **clinique, hôpital or dentiste** (agréé) in the provider portal: member search, lines from the
  catalogue or free text, posologie, quantity, optional doctor and observations. The ordonnance gets a number
  `ORD-XXXXXX` (no 0/O/1/I/L) and is printed for the patient.
- Valid for a number of days set by staff on the Ordonnances page (`/api/ordonnances/reglages`, 1–730; default
  `ORDONNANCE_VALIDITE_JOURS` in `.env`, else 90); the expiry date is fixed when the ordonnance is written. Statuses: émise, partiellement délivrée, délivrée,
  annulée; *expirée* is computed. The prescriber can cancel it while nothing has been dispensed.
- A **pharmacie** (agréée) of the same organization types the number (case, spaces and the `ORD` prefix do not
  matter), checks the member card, enters the quantities and unit prices (prefilled from the catalogue), sees the
  shares, then validates: one PEC *pharmacie* (en attente) is created per dispensing, in one locked transaction.
  Prices above the catalogue are flagged `[PRIX MÉDICAMENT]`, lines outside the catalogue `[HORS CATALOGUE]`.
- Failed number lookups are limited per portal session (20 per 10 minutes).
- Staff see every ordonnance, its lines, dispensings and PECs (read-only); the member sees his own in the member
  portal.

## Teleconsultation

- Scheduled by a **clinique or hôpital** (agréé) for a member: date, time, duration, reason, optional doctor, optional
  external meeting link (then the built-in video is replaced by an "Ouvrir la visioconférence" button).
- The patient joins from **Mes téléconsultations** in the member portal or with the patient link `/visio/<token>`
  (copied by the provider; no login, no medical data on the page). The room opens 30 minutes before the time and
  closes at the end, at the latest 2 hours after the planned end.
- Video and sound go directly between the two browsers (WebRTC); the server only relays the connection messages and
  the chat (`teleconsultation_signaux`, polled every few seconds, pruned after 2 minutes; the chat is kept).
- At the end the provider writes the compte rendu (read by staff with the `teleconsultations` permission, not by the
  member), can create the PEC (consultation, same rules as the portal form, one per teleconsultation) and an ordonnance.
- Requirements: the site must be served over **HTTPS** (browsers refuse the camera otherwise) and the browser must
  be allowed to use the camera and microphone. `.env`:
  - `TELECONSULT_STUN_URLS`: comma-separated STUN URLs (default: a public Google STUN server; `none` = none);
  - `TELECONSULT_TURN_URL`, `TELECONSULT_TURN_USER`, `TELECONSULT_TURN_PASS`: a TURN relay. **Recommended**: without
    it, calls between some mobile or company networks do not connect (the chat still works and the screen says so).
- Tested in Chrome only (two pages on one machine). Real phones, Safari, Firefox and calls across networks still need
  a test once deployed.

## Deploying

Checklist for the deployment of everything committed after `46d3512` (the version live on 2026-12-05), in this order.
Run the commands from the site root on the server (`/home/modeling/ikarange` by default). Nothing in this list prints
or needs a secret; the scripts read the server `.env`.

1. **Database backup.** Take a full dump of the production database and keep it outside the site folder, e.g.
   `mysqldump --single-transaction <db> | gzip > ~/backups/ikarange-before-platform-$(date +%Y%m%d-%H%M).sql.gz`
   (credentials from the server `.env`, never on the command line history of a shared account). Check the file is not
   empty before going on.
2. **Website, then mobile API**, from a clean checkout of `main` on your machine (both scripts refuse to run without SSH
   to the server; SSH asks for the password or key in your terminal):
   ```
   dev/deploy-website.sh user@host [/home/modeling/ikarange]
   dev/deploy-mobile-api.sh user@host [/home/modeling/ikarange]
   ```
   - `deploy-website.sh` stops if a server file was edited outside git, backs up every file it replaces
     (`backups/pre-website-<stamp>.tgz`), uploads `src/core/PlatformSchema.php`, `database/012_platform_extensions.sql`
     and `database/upgrade_platform.php` first and **runs `php database/upgrade_platform.php`** (step 3) before any
     code, then uploads the rest of its `FILES` list, syntax-checks it and smoke-tests the site.
   - `deploy-mobile-api.sh` must run second: it checks that the server's `src/bootstrap.php` is the new one. It uploads
     `src/api/mobile/index.php`, `care.php`, `subscription.php`, `assistant.php` and the core files they load
     (`Ordonnances.php`, `Teleconsultations.php`, `Medicaments.php`, `ActesMedicaux.php`, `TiersPayant.php`,
     `PlatformSettings.php`, `AppleWallet.php`, `Mailer.php`, `Pdf.php`, `src/core/Subscription/*`), then runs
     `php database/install_mobile_api.php` (same schema step, idempotent) and smoke-tests `/api/mobile/v1`.
   - Without SSH: upload the three schema files, run step 3, then upload every file of `FILES` in
     `dev/deploy-website.sh` and the files listed in `dev/deploy-mobile-api.sh`, keeping their paths. The file lists in
     those two scripts are the exact upload list (they cover every server file changed since `46d3512`; the install
     SQL `001_schema.sql` / `002_seed.sql` and `tests/` are not deployed, and `database/run_seed.php` is never run on
     production).
   - Never uploaded: `.env`, `config/subscription/*.local.json` (the insurer's matrix and barème, already on the
     server), the insurer's price lists.
3. **`php database/upgrade_platform.php`** (run by `deploy-website.sh`; run it yourself when uploading by hand, before
   the code). Additive and idempotent: creates the 9 tables (`actes_medicaux`, `medicaments`, `ordonnances`,
   `ordonnance_lignes`, `ordonnance_delivrances`, `teleconsultations`, `teleconsultation_signaux`, `access_audit`,
   `platform_settings`), adds the new columns (`prises_en_charge`, `factures_*`, `motif_rejet`, `famille`…) and the
   `rejetee` invoice status, maps the legacy invoice permission keys, and **gives `nomenclature`, `medicaments`,
   `ordonnances` and `teleconsultations` to the existing administrator profiles** (name starting with "Admin", or
   holding "Gestion des accès"). It prints every table, column and profile it changed; a second run prints
   "up to date". Other profiles get the new modules from Gestion des accès, by an administrator.
4. **Data fix for old "Payée" invoices** (approved by the owner; after the backup of step 1). Invoices saved as Payée
   before the payment rules kept "montant déjà réglé" at 0. Dry run first, read the list, then apply:
   ```
   php database/fix_paid_invoices.php            # dry run: lists table, id, org, number, paid → total; changes nothing
   php database/fix_paid_invoices.php --apply    # sets paid = total on those rows (one transaction)
   php database/fix_paid_invoices.php            # must now print "Nothing to fix."
   ```
   `--org=ID` limits it to one organization. The payment date of those rows stays unknown (not invented).
5. **Medication catalogue** (the insurer's price list; confidential, never in git). Copy the file to the server
   **outside the site folder**, check it, import it into the Assur Plus organization, then delete the copy:
   ```
   php database/import_medicaments.php /path/outside/the/site/medicaments-prix.xlsx --org=ID            # check only
   php database/import_medicaments.php /path/outside/the/site/medicaments-prix.xlsx --org=ID --apply    # write
   ```
   Without `--org` it uses the online-subscription organization (`SUBSCRIPTION_ORG_ID`, else slug `assurplus`, else
   the first active one) and prints which one: check it is the Assur Plus organization. The check prints counts and
   families, never prices. Re-running updates prices by NOART. Staff can also import it from the Médicaments page.
6. **Acts nomenclature.** Until the insurer's list arrives, load the fictional sample (codes `TEST-`): from
   Nomenclature des actes › "Importer un fichier Excel/CSV" with `database/samples/actes-test.csv`, or
   ```
   php database/import_actes.php database/samples/actes-test.csv --org=ID            # check only
   php database/import_actes.php database/samples/actes-test.csv --org=ID --apply    # write (27 test acts)
   ```
   When the real list arrives (keep it outside the site folder, like the medicines), import it the same way and switch
   the test acts off in the same run:
   ```
   php database/import_actes.php /path/outside/the/site/actes.xlsx --org=ID --apply --desactiver-test
   ```
   or import it from the page, then click "Désactiver les codes TEST-". `--org` as for the medicines.
7. **`.env` (optional):** `TELECONSULT_STUN_URLS` / `TELECONSULT_TURN_*` (a TURN server is recommended for
   teleconsultation); `MOBILE_APP_BRAND` only to override the mobile apps' brand (default `assurplus`).
   `TP_DEPASSEMENT_TARIF` and `ORDONNANCE_VALIDITE_JOURS` are defaults only: staff set them in the back office.
8. **Post-deploy checks** (the scripts print most of them):
   - `https://ikarange.mcedge.sn/login` → 200 with the I'KARANGE logo; `https://assurplus.mcedge.sn/login` → 200 with
     the Assur Plus logo and no "I'KARANGE" anywhere.
   - Without a session: `/souscriptions`, `/ordonnances` → 302; `/api/souscriptions`, `/api/ordonnances`,
     `/api/tiers-payant/factures`, `/api/mobile/v1/me` → 401; `/visio/<64 zeros>` → 404; `/js/teleconsultation.js` → 200.
   - Signed in as staff on assurplus.mcedge.sn: the menu shows Nomenclature des actes, Médicaments, Ordonnances,
     Téléconsultations for an administrator; the top bar shows "Assur Plus" (not "I'KARANGE"); Médicaments lists the
     imported count; a provider invoice can be set to Rejetée with a reason; an invoice set to Payée shows the full
     amount paid.
   - Provider portal (tiers payant): tabs Mes factures, Ordonnances, Téléconsultation open; in a prise en charge, the
     "Acte" field after "Type d'acte" lists the acts of that type with their tariff.
   - Mobile app: sign in, "Mes ordonnances" shows the ORD number and no price, the Wallet card says "Assur Plus".
   - `php database/upgrade_platform.php` and `php database/fix_paid_invoices.php` both report nothing left to do.
9. **Rollback:** `tar xzf backups/pre-website-<stamp>.tgz` and `tar xzf backups/pre-mobile-api-<stamp>.tgz` (site
   root) restore the code; the schema changes are additive and can stay. Restore the dump of step 1 only if data must
   be rolled back (the data fix of step 4 is the only change to existing rows besides the profile grants).

## Testing locally

`php dev/test-tiers-payant.php --port=P` (ports P..P+4) covers the acts, medication catalogue, ordonnances,
teleconsultation, provider invoices and the portals, in fictional organizations it creates and removes. The other
suites: `dev/test-backoffice.php`, `dev/test-brands.php`, `dev/test-subscription-flow.php`,
`legacy/ikarange/tests/subscription_engine_test.php`.
