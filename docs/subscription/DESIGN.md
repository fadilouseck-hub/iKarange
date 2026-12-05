# Online subscription with underwriting approval — design contract

Status: implemented November 2026. Source of the business rules:
- the bulletin d'adhésion / questionnaire médical (PDF, "Questionnaire médical");
- the "Table des Pathologies" (Fatou) — levels, surcharge rates and exclusions per pathology;
- "Infos complémentaires" — annual S/P adjustment, documents per beneficiary, waiting periods, age rules;
- the procedure Daouda Diagne described (Nov 2026);
- the "Grille de cotation Assur+" (received 12/11/2026) — the three formulas, their premiums, limits and benefit
  schedules (§3).

This file is **the contract** between the server (`legacy/ikarange`), the back-office, the iOS app and the Android app.
Field names, ids, statuses and endpoints below are normative. `docs/api/openapi.yaml` mirrors the mobile part.

> The repository is public. The insurer's per-pathology **rates, levels and exclusions are confidential**: they are
> never committed. They live in the database (`sub_matrix`), imported from a git-ignored file
> `legacy/ikarange/config/subscription/matrix.local.json` (or `matrix.local.xlsx` / `.csv`), uploaded as an Excel/CSV
> file or edited in the back-office. The insurer's **barème
> figures** (premiums, limits, ceilings, per-line rates) are not committed either: they live in the database
> (`sub_formulas`, `sub_formula_prices`, `sub_formula_guarantees`), imported from the git-ignored file
> `legacy/ikarange/config/subscription/formulas.local.json` or edited in the back-office. (The apps receive the
> published prices and guarantee labels through `GET products`; the source document stays out of the repository.)
> The committed `config/subscription/questionnaire.json` only holds the public questionnaire (the bulletin's wording)
> and `config/subscription/formulas.provisional.json` only placeholder formulas.
> App mock fixtures and tests use **sample** rates, prices and ceilings.

---

## 1. The path (what must work end to end)

1. **Visitor, in the app**: Welcome screen → **"Nouvelle souscription"** (or "Créer un compte", same flow).
2. **Account** (first step): first name, last name, birth date, sex, e-mail, phone, address (commune/quartier),
   password ×2, CGU → `POST auth/register` → signed in as an *applicant* (no contract yet).
3. **Formula** (barème de garanties with its premium; care network reachable from there).
4. **Beneficiaries**: the principal + spouse (max 1) + children (max `product.maxDependents` dependants in total).
5. **Medical questionnaire, for each beneficiary** (bulletin: lifestyle, biological parameters, history,
   diseases by family, pregnancy, vaccines) + general questions once (other insurance, former insured, family doctor).
6. **Documents**: a photo per beneficiary; ID copy for adults; birth certificate or CNI for minors;
   vaccination booklet optional.
7. **Estimate**: server computes the premium with the barème and the matrix (surcharges, age surcharge, exclusions,
   refusals) — shown as *"Estimation sous réserve de validation par l'assureur"*.
8. **Declaration** (CIMA articles 18 and 19) → **Submit** → application status `submitted`.
   E-mail "Demande reçue" to the applicant; staff notified.
9. **Staff (back-office › Souscriptions)** opens the application: sees the matrix proposal per beneficiary
   (levels per pathology family, rates, exclusions, BMI/blood-pressure flags, consistency checks, optional AI note),
   the documents, adjusts the decision and the premium is recomputed live. Actions:
   - **Approve** → contract created `pending_payment` + payment link (e-mail + in the app);
   - **Request information** (message) → applicant edits/uploads and resubmits;
   - **Reject** (reason) → e-mail + app.
10. **Payment** (in the app, or from the e-mail link, or recorded manually by staff) →
    **activation**: members created (principal + dependants) with **member numbers**, contract active,
    **invoice + contract PDF**, e-mail to the member (with both PDFs), **e-mail to the insurer**,
    in-app notification → the **virtual card** is available for every beneficiary.

Company-plan members are not affected (no change to their journey).

---

## 2. Underwriting matrix (engine rules)

Questionnaire items are grouped as in the bulletin. Each scored item has, in the confidential matrix:
`level2Allowed` (yes → level 2 "Faible", no surcharge), `level3Rate` (yes → level 3 "Modéré", surcharge rate),
`exclusion` (yes → level 4 "Élevé", exclusion), `toDefine` (rate not defined yet → staff decides).

Per beneficiary (`assessMember`):
- **Age** at the subscription date (today). Age > `maxSubscriptionAge` (60) → **ineligible**
  ("Limite d'âge de souscription : 60 ans"). Renewal limit 70 (stored, used at renewal).
- **Age surcharge** +25 % when 56 ≤ age ≤ 70.
- **Lifestyle / history** (not pathology families): tabac, alcool, hospitalisation, opération → their `level3Rate`
  from `sub_matrix` when answered yes (the values are the insurer's, confidential: not written in the repository).
- **Pathology families** (cœur, poumons, ORL, yeux, reins, gynécologie, métabolique, peau, sang, os, nerveux,
  malformations, cancers, autres). For each item answered yes:
  - `exclusion` → level 4: the pathology is **excluded** (listed in the special conditions); staff may refuse;
  - `toDefine` → level "à évaluer": `needsReview`;
  - `level2Allowed` → proposed **level 2** (no surcharge; staff may raise it to 3);
  - else → level 3 at `level3Rate`.
  - Family level = highest item level (levels 1–3); family rate = highest level-3 rate in the family.
- **Limit of 2 families**: at most 2 pathology families may carry a surcharge. If more than 2 families are at
  level 3 → `needsReview` ("Plus de 2 familles de pathologies : étude par le médecin-conseil"); the proposal
  keeps the 2 highest rates.
- **Biometrics** (adults, informative flags): BMI < 18.5 maigreur, 25–29.9 surpoids, 30–39.9 obésité,
  ≥ 40 obésité sévère (alert → `needsReview`); blood pressure ≥ 140/90 élevée, ≥ 160/100 très élevée,
  ≥ 180/110 alerte médicale (alert → `needsReview`).
- **Consistency checks** (always, no AI): pregnancy for a man/child is ignored and flagged; electrophoresis "SS" with
  drépanocytose not declared → alert; missing details on "yes" answers → warning; height/weight out of range → error.
- **Rate** = lifestyle + history + pathology families (≤ 2) + age surcharge. Premium = barème price × (1 + rate/100).
- **Matrix not loaded** (no `sub_matrix` row): no surcharge is computed, every application `needsReview`,
  the estimate says "Tarification par l'assureur".

Application level: `decision` = `ineligible` (a beneficiary ineligible), `review` (any `needsReview`),
`surcharge` (any rate > 0 or exclusion), `standard` (otherwise). Staff can always override.

Interpretations to confirm with the insurer are listed in `docs/subscription/OPEN-QUESTIONS.md`.

---

## 3. Pricing (barèmes de cotation)

Formulas (`sub_formulas`) per organization, each with a coverage rate, territorialities, an annual limit per person
(`annual_limit`), an annual limit per family (`family_limit`), fees, max dependants, guarantees
(`sub_formula_guarantees`, §3.2) and a price table (`sub_formula_prices`: beneficiary `principal|spouse|child`,
`age_min`..`age_max` inclusive, annual `amount` XOF).
A beneficiary without a matching price row → `needsReview` ("Tarif manquant").

### 3.1 The insurer's barèmes

The "Grille de cotation Assur+" was received on 12/11/2026. It defines three formulas:

| Code | Name in the apps | In the grid | Coverage rate |
|---|---|---|---|
| `aar` | Aar | Formule A | 80 % |
| `karangue` | Karangue | Formule B | 90 % (some lines have their own rate, §3.2) |
| `tawfex` | Tawfex | Formule C | 100 % |

For each formula the grid gives an annual limit per person and per family, a net annual premium per adult and per
child, and a benefit schedule: one line per type of care with a reimbursement rate and a ceiling (an amount, or
"frais réels" = no ceiling). Some ceilings are per event (per hospitalisation, per delivery), optics every 2 calendar
years; where the grid gives no period, the ceiling is taken per calendar year (OPEN-QUESTIONS 24).

Loading:
- `legacy/ikarange/config/subscription/formulas.local.json` (git-ignored by `config/subscription/*.local.json`,
  never committed): a JSON array of formulas in the format of `formulas.provisional.json` plus `familyLimit`, the
  four schedule keys of each guarantee (§3.2) and an informative `source` string per formula (ignored by the
  catalog, printed by the importer).
- `php database/import_subscription_formulas.php [path] [--org=ID] [--dry-run]` (`SubscriptionCatalog::importFile`):
  first validates the whole file without any database access (`SubscriptionCatalog::readFile` +
  `validateImport`: a non-empty list, every formula valid with at least one price row, codes unique after
  normalization to lower case; errors name the formula, "Formule 2 (karangue) : …"). `--dry-run` stops there: it
  never connects, adds no column and writes no formula. A real run then connects, runs
  `SubscriptionSetup::upgradeSchema()` (§4), upserts the formulas by `code` (prices and guarantees replaced; a key
  left out of the file takes its default, so an update gives the same formula as a fresh import; `sortOrder` from
  the file, else the position) and retires the organization's other **provisional** formulas
  (deleted, or deactivated when an application refers to them; one already deactivated by an earlier import is
  listed as retired again). Non-provisional formulas that are not in the file are kept. Each formula is saved in its
  own transaction: since everything is validated first, only a database error mid-way can leave an import half
  done, and running it again completes it. It prints counts (price rows, guarantee lines, claim lines) and the
  created / updated / retired / kept summary, never an amount, a rate or a ceiling.
- First use of the subscription organization (`SubscriptionSetup::ensure`, organization = `resolveOrgId`): when the
  file is present and the organization has no formula yet, it is seeded from that file instead of the provisional one,
  after the importer's validation (`validateImport`): when the file is invalid nothing is written from it, the error
  is logged and the provisional formulas are seeded.
- Staff edit everything afterwards in *Barèmes de cotation* (§7), without a new app build.

Without the file (another organization, or a server where it was not uploaded) the three **provisional** formulas
(`provisional = 1`: Essentiel, Sérénité, Premium, placeholder prices of `config/subscription/formulas.provisional.json`)
are seeded as before; the apps show "Tarif provisoire" and the back-office shows a banner until real barèmes are
entered and "provisoire" is cleared.

How the grid is read (each point is listed in `OPEN-QUESTIONS.md` for the insurer to confirm):
- **Prices per person**: the principal and the spouse at the adult price (rows `principal` and `spouse`, adult ages up
  to the renewal age 70), each child at the child price (row `child`, ages 0 to 25 inclusive; an older child has no
  price → review). The +25 % from 56 to 70 is the engine's age rule (§2), not a separate row.
- **Net premiums only**: the grid gives no tax rate and no accessory fees, so `feesAmount` is 0 and the applicant
  pays the net premium.
- **Dependants**: no maximum in the documents → `maxDependents` 10 (editable).
- **Territoriality**: not stated → Sénégal (`SN`).

### 3.2 Benefit schedule (guarantee lines)

Every guarantee line keeps its display fields — `code`, `label`, `rateLabel`, `limitLabel`, `description`, as printed
on the barème — and, when it applies to claims, four schedule fields:

| Field | Column | Meaning |
|---|---|---|
| `typeActe` | `type_acte` | type of care of the claims module this line applies to; `null` = display-only line |
| `rate` | `rate` | reimbursement %, 0–100; `null` = the formula's coverage rate |
| `ceiling` | `ceiling` | XOF; `null` = frais réels (no ceiling) |
| `ceilingPeriod` | `ceiling_period` | `par_evenement` \| `par_an` \| `par_2_ans` (two calendar years); required when there is a ceiling, `null` otherwise |

`typeActe` ∈ `consultation`, `analyse`, `pharmacie`, `hospitalisation`, `imagerie`, `dentaire`, `chirurgie`,
`optique`, `maternite`, `maternite_simple`, `maternite_multiple`, `maternite_chirurgicale`, `maternite_suivi`,
`autre` (`SubscriptionCatalog::TYPE_ACTES`: the `prises_en_charge.type_acte` values plus the maternité
`sous_type_acte` values), at most once per formula. The periods are those of the legacy `baremes.periode_plafond`
(`SubscriptionCatalog::CEILING_PERIODS`). When `typeActe` is null, `rate`, `ceiling` and `ceilingPeriod` are stored
null. Validation messages are in French ("Garantie : type d'acte inconnu.", "Garantie : taux entre 0 et 100.",
"Garantie : période du plafond requise (par événement, par an ou tous les 2 ans).", …).

As loaded from the grid, each formula has claim lines for hospitalisation, chirurgie (petite chirurgie), pré/post-natal
care (`maternite_suivi`), the three kinds of delivery (`maternite_simple`, `maternite_multiple`,
`maternite_chirurgicale`), consultation (généraliste, spécialiste and urgence share one line, hence one budget),
pharmacie, imagerie, analyse, optique, dentaire and ambulance (`autre`, as the company barèmes' "Autre / Transport"),
plus display-only lines (annual limit reminder, daily room caps). The room caps are checked by staff (§9.2).

Maternité care is entered with its sub-type in the back-office prise-en-charge form, and on the provider portal for
members with an online contract (company-plan members keep the former form, without sub-type):
"Accouchement simple" (the default), "Accouchement multiple", "Accouchement chirurgical" or "Suivi pré/post-natal";
each has its own line. The generic `maternite` type ("Maternité (sans sous-type)" in the back-office) stays valid:
such a line applies to maternité prises en charge without a sub-type, or whose sub-type has no line of its own. The
grid has none, so a maternité prise en charge without a sub-type (sent by an older client) gets no line: the
contract's coverage rate, no ceiling (§9.1).

The public `Product.guarantees` (§5.2) keep only the display fields; the schedule fields are used by the claims
module (§9) and the back-office.

### 3.3 Contracts and barème changes

At approval the contract snapshot (`mobile_policies.snapshot.formula`) records the formula as approved: coverage
rate, `annualLimit`, `familyLimit`, fees and the guarantee lines with their schedule fields. Claims of that contract
use the snapshot (§9): a later barème change applies to new applications and to renewals, not to running contracts.
A draft is re-estimated with the current prices the next time it is saved; an approved application keeps its
approved premium. Contracts approved before the schedule existed have no schedule lines: their claims use the
coverage rate, as before.

### 3.4 Settings

Settings (`sub_settings`, per organization, defaults in `config/subscription/defaults.php`):
`ageRules` {maxSubscriptionAge 60, maxRenewalAge 70, surchargeFromAge 56, surchargeToAge 70, surchargeRate 25},
`waitingPeriods` [{code optique, label Lunetterie, months 6}, {maternite, Maternité, 10}, {prothese, Prothèses, 10},
{chronique, Maladies chroniques, 12}], `spAdjustment` brackets (0–64 → 0, 65–79 → 15, 80–89 → 30, 90–99 → 45,
100–109 → 60, 110–119 → 75, 120–129 → 90, ≥ 130 → révision tarifaire), `notifyEmails` (insurer recipients),
`paymentLinkDays` 15, `memberNumberPrefix` "ASP".

---

## 4. Data model (migration `database/011_subscription_underwriting.sql`, CREATE TABLE only)

All tables carry `org_id` where relevant and are scoped by organization in every query.

| Table | Purpose |
|---|---|
| `sub_formulas`, `sub_formula_prices`, `sub_formula_guarantees` | barèmes de cotation (§3) |
| `sub_settings` (org_id, setting, value JSON) | rules above |
| `sub_matrix` (org_id, version, data JSON, is_active, source, created_by) | confidential matrix (rates) |
| `sub_applications` | one application (`DEM-YYYY-NNNNN`): applicant `adherent_id`, status, formula, `data` JSON (members, general), `estimate` JSON, `assessment` JSON (staff view), `decision` JSON, `ai_review` JSON, `message`, versions, timestamps, `policy_id` |
| `sub_application_documents` | encrypted uploads per member/kind |
| `sub_application_events` | audit trail (actor, event, note, user) |
| `sub_payment_links` | e-mail payment link tokens (hash, expiry) |
| `sub_invoices` | invoice per paid contract (`FAC-YYYY-NNNNN`, PDF path) |
| `sub_notifications` | in-app notifications for online members |
| `sub_mail_log` | every e-mail attempted (recipient, subject, event, status, error) |
| `sub_adjustments` | annual S/P adjustment decisions |
| `adherent_contacts` (adherent_id PK, email, address, city) | e-mail/address for members (no ALTER on `adherents`) |
| `adherent_links` (dependent_id PK, principal_id, relation, policy_id) | dependant → principal (and the contract) |

Columns added for the insurer's barèmes (November 2026):

| Column | Type | Meaning |
|---|---|---|
| `sub_formulas.family_limit` (after `annual_limit`) | `int NULL` | XOF per family (principal + dependants) per contract year; NULL = none |
| `sub_formula_guarantees.type_acte` (after `limit_label`) | `varchar(50) NULL` | `prises_en_charge` type_acte or sous_type_acte the line applies to; NULL = display only |
| `sub_formula_guarantees.rate` | `int NULL` | reimbursement %; NULL = coverage rate of the formula |
| `sub_formula_guarantees.ceiling` | `int NULL` | XOF; NULL = frais réels (no ceiling) |
| `sub_formula_guarantees.ceiling_period` | `varchar(20) NULL` | `par_evenement` \| `par_an` \| `par_2_ans`; NULL when `ceiling` is NULL |

They are in the CREATE TABLE statements of migration 011 (fresh installs). The installer still accepts only
`CREATE TABLE IF NOT EXISTS` statements from SQL files; installs that already ran 011 get the columns from
`SubscriptionSetup::upgradeSchema(PDO)`, which `database/install_mobile_api.php` runs right after the migrations (and
`import_subscription_formulas.php` before importing): for each of these 5 columns, `SHOW COLUMNS FROM <table> LIKE
'<column>'` then `ALTER TABLE … ADD COLUMN` when it is missing (MySQL and MariaDB). It touches nothing else, skips a
table that does not exist and returns the list of `table.column` added.

Existing tables reused: `adherents` (applicant at registration; dependants at activation), `entreprises`
(one company per organization "Particuliers — souscription en ligne"), `mobile_online_subscribers`,
`mobile_policies` (contract, created at approval), `mobile_payments`, `mobile_uploads`.

Application statuses: `draft` → `submitted` → (`info_requested` → `submitted`)* → `approved` → `active`;
`rejected`; `cancelled` (by the applicant, before approval). `approved` = contract `pending_payment`.

Member numbers: `{memberNumberPrefix}-{adherent id, 6 digits}` (unique), assigned at activation to the principal
and each dependant. Before activation the applicant's `matricule` is a temporary `DEM-…` value and
`memberNumber` is `null` in the API.

---

## 5. Mobile API (base `/api/mobile/v1`, bearer auth unless "public")

Conventions unchanged (camelCase, XOF integers, `yyyy-MM-dd`, ISO timestamps, `{error:{code,message,fields}}`,
labels localized with `Accept-Language`). New static segments are added to the router whitelist.

### 5.1 `POST auth/register` (public) → 201 `AuthResponse`
Body: `{firstName, lastName, birthDate, gender: "F"|"M", email, phone, address?, city?, password, cguVersion}`
(`verificationToken` accepted and ignored; no SMS). Creates the applicant (`adherents` row in the organization's
online company, login = e-mail in lower case, `adherent_contacts`, `mobile_online_subscribers`) and returns tokens +
`Me` with permissions `subscription.create`, `payments.create`, `payments.view`, `profile.edit`.
Errors: 409 `email_taken`; 422 `invalid_request` with `fields` (`email`, `phone`, `password` ≥ 8 chars,
`birthDate`, `firstName`, `lastName`); 429 rate limit. Login: `POST auth/login {identifier: e-mail, password}`.
`Me.email` / `address` / `city` come from `adherent_contacts`.

### 5.2 `GET products` (public) → `Product[]`
Existing `Product` fields kept (`id`, `name`, `tagline`, `description`, `premiumFrom`, `highlight`, `guarantees`,
`coverageRates` (one value), `territorialities`, `exclusions`, `waitingPeriods` (strings), `deductibleLabel`,
`maxDependents`) plus: `provisional: Bool`, `annualLimit: Int?` (XOF per person per contract year),
`familyLimit: Int?` (XOF per family — principal + dependants — per contract year; `null` = none),
`prices: [{beneficiary, ageMin, ageMax, amount}]`, `feesAmount: Int`. Ids are `frm_<id>`.
`guarantees` items are exactly `{code, label, rateLabel, limitLabel, description}`: the schedule fields of §3.2
(`typeActe`, `rate`, `ceiling`, `ceilingPeriod`) are not sent to the apps.

### 5.3 `GET subscription/questionnaire` (public) → `SubscriptionQuestionnaire`
```json
{"version":"Q-2026-11","declaration":{"version":"DECL-2026-11","text":"Je soussigné(e) certifie sincères et véridiques…"},
 "adultAge":18,
 "sections":[
  {"id":"lifestyle","title":"Mode de vie","questions":[
   {"id":"profession","label":"Profession exercée","kind":"text","required":true,"minAge":18},
   {"id":"tabac","label":"Fumez-vous ?","kind":"boolean","required":true,"minAge":12},
   {"id":"alcool","label":"Consommez-vous de l'alcool ?","kind":"boolean","required":true,"minAge":12}]},
  {"id":"biometrics","title":"Paramètres biologiques","questions":[
   {"id":"heightCm","label":"Taille","kind":"number","unit":"cm","min":30,"max":250,"required":true},
   {"id":"weightKg","label":"Poids","kind":"number","unit":"kg","min":1,"max":300,"required":true},
   {"id":"bloodPressure","label":"Tension artérielle","kind":"blood_pressure","required":false,"minAge":18,"help":"Exemple : 12/8 ou 120/80"},
   {"id":"bloodGroup","label":"Groupe sanguin","kind":"choice","required":false,"options":[{"code":"A+","label":"A+"},…,{"code":"unknown","label":"Je ne sais pas"}]},
   {"id":"electrophoresis","label":"Électrophorèse de l'hémoglobine","kind":"choice","required":false,"options":[AA, AS, AC, SS, SC, unknown]}]},
  {"id":"history","title":"Antécédents","questions":[
   {"id":"hospitalisation","label":"Hospitalisation","kind":"boolean","required":true,"detailLabel":"Pourquoi et à quelle date ?"},
   {"id":"operation","label":"Opération chirurgicale","kind":"boolean","required":true,"detailLabel":"Pourquoi et à quelle date ?"}]},
  {"id":"diseases","title":"Maladies","questions":[
   {"id":"coeur","label":"Cœur","kind":"pathologies","required":true,"detailLabel":"Précisez (dates)",
    "items":[{"id":"hypotension","label":"Hypotension"},…]},
   …,
   {"id":"gynecologie","label":"Gynécologie","kind":"pathologies","required":true,"sex":"F","minAge":12,"items":[…]},
   {"id":"grossesse","label":"Avez-vous connaissance d'un état de grossesse ?","kind":"boolean","required":true,"sex":"F","minAge":12,"detailLabel":"Combien de mois ?"}]},
  {"id":"vaccines","title":"Vaccinations","questions":[
   {"id":"vaccins","label":"Vaccins effectués","kind":"text","required":false,"help":"Joignez la copie du carnet de vaccination dans les documents."}]}],
 "general":[
  {"id":"otherInsurance","label":"Avez-vous un contrat d'assurance maladie en cours de validité ?","kind":"boolean","required":true,"detailLabel":"Compagnie, date de début et date d'échéance"},
  {"id":"formerInsured","label":"Êtes-vous un ancien assuré de la compagnie ?","kind":"boolean","required":true},
  {"id":"familyDoctor","label":"Disposez-vous d'un médecin de famille ?","kind":"boolean","required":true,"detailLabel":"Nom et cabinet d'exercice"}],
 "documents":[
  {"kind":"photo","label":"Photo","appliesTo":"all","required":true},
  {"kind":"identity","label":"Copie de la pièce d'identité","appliesTo":"adult","required":true},
  {"kind":"birth_certificate","label":"Extrait de naissance ou CNI","appliesTo":"minor","required":true},
  {"kind":"vaccination","label":"Carnet de vaccination","appliesTo":"all","required":false}],
 "rules":{"maxSubscriptionAge":60,"maxRenewalAge":70,"ageSurcharge":{"fromAge":56,"toAge":70,"rate":25},
  "waitingPeriods":[{"code":"optique","label":"Lunetterie","months":6},{"code":"maternite","label":"Maternité","months":10},
                    {"code":"prothese","label":"Prothèses","months":10},{"code":"chronique","label":"Maladies chroniques","months":12}]}}
```
`kind` ∈ `boolean | text | number | choice | blood_pressure | pathologies`. Clients must treat an **unknown kind as
`text`** (forward compatibility). A question applies to a beneficiary when `sex` (if set) matches and age ≥ `minAge`
(if set). `required` questions must be answered for every beneficiary they apply to. `appliesTo`: `all`, `adult`
(age ≥ `adultAge`), `minor` (age < `adultAge`).

### 5.4 Applicant answers
```json
{"questionId":"coeur","value":"true","items":["hypertension"],"detail":"depuis 2019"}
```
`value` is a string: `"true"`/`"false"` (boolean, pathologies), the text, the number (`"172"`), the option code,
or `"sys/dia"` for blood pressure (`"120/80"`; `"12/8"` is accepted and normalized ×10). `items` only for
`pathologies` answered `"true"` (at least one item required). `detail` optional free text.

### 5.5 `Application` JSON
```json
{"id":"app_12","number":"DEM-2026-00012",
 "status":{"code":"draft","label":"Brouillon"},
 "productId":"frm_2","productName":"Sérénité","coverageRate":80,"territoriality":"SN",
 "members":[{"ref":"m1","relation":"principal","firstName":"Awa","lastName":"Diop","birthDate":"1990-04-12","gender":"F",
             "answers":[{"questionId":"tabac","value":"false"},…]}],
 "general":[{"questionId":"otherInsurance","value":"false"}],
 "documents":[{"id":"doc_5","memberRef":"m1","kind":"photo","label":"Photo","fileName":"photo.jpg","createdAt":"…"}],
 "requiredDocuments":[{"memberRef":"m1","kind":"photo","label":"Photo — Awa Diop","required":true,"provided":true}],
 "missing":["Questionnaire de Awa : Cœur"],
 "estimate":{…Estimate…},
 "canEdit":true,"canSubmit":false,
 "message":null,
 "submittedAt":null,"decidedAt":null,
 "policy":null}
```
- `relation` ∈ `principal | spouse | child`; exactly one `principal` (the applicant), at most one `spouse`.
- `members[].ref` is chosen by the client (`m1`, `m2`…; stable), echoed by the server.
- `message`: `{level, text}` — staff's request for information, the rejection reason, or the approval note.
- `policy` (after approval): `{"id":"pol_7","number":"ASP-2026-000007","amountDue":245000,
  "status":{"code":"pending_payment","label":"En attente de paiement"},"paymentLinkSentTo":"a***@gmail.com"}`.
  The app pays it with the existing `POST payments {policyId, method, phone, purpose:"subscription", returnURL}`.
- `canEdit` true in `draft` and `info_requested`; `canSubmit` = `canEdit` && `missing` empty.

### 5.6 `Estimate` JSON
```json
{"final":false,"provisionalPricing":true,"decision":"surcharge","eligible":true,
 "messages":[{"level":"info","text":"Estimation sous réserve de validation par l'assureur."}],
 "members":[{"ref":"m1","fullName":"Awa Diop","relationLabel":"Assuré principal","age":36,"eligible":true,
   "basePremium":180000,"surchargeRate":19,"surchargeAmount":34200,"premium":214200,
   "surcharges":[{"label":"Tabac","rate":7},{"label":"Cœur","rate":12}],
   "exclusions":["<affection exclue>"],"messages":[{"level":"warning","text":"…"}]}],
 "fees":[{"label":"Frais d'adhésion","amount":0}],
 "totalPremium":214200,"periodLabel":"par an",
 "waitingPeriods":["Lunetterie : 6 mois","Maternité : 10 mois","Prothèses : 10 mois","Maladies chroniques : 12 mois"]}
```
`final` is true once staff approved (the estimate becomes the contract premium). Rates are integer percentages.
The per-item levels and the matrix are **never** sent to the app. The rates and the exclusion in this example are
made up: they are not the insurer's (the real matrix is confidential, see the note at the top).

### 5.7 Endpoints
| Method / path | Body | Result |
|---|---|---|
| `GET subscription/application` | — | `{application: Application or null}` (latest non-cancelled application of the user) |
| `PUT subscription/application` | `{productId, coverageRate?, territoriality?, members[], general[]}` (partial members/answers allowed while drafting) | 200 `Application` (creates the draft if none; recomputes the estimate). 409 `not_editable` if not `draft`/`info_requested`. 422 `invalid_request` with `fields` (`members`, `productId`…) |
| `POST subscription/application/documents` | `{memberRef, kind, uploadId}` (upload via `POST uploads` with `purpose: "subscription_document"`) | 201 `ApplicationDocument`. Replaces an existing document of the same member/kind for `photo`/`identity`/`birth_certificate`. 422 `upload_missing` (upload unknown, not completed or already used), `invalid_type` (not JPEG, PNG, WebP or PDF), `invalid_request` with `fields` (`memberRef`, `kind`), `too_many_files`. 409 `not_editable`, 404 no application, 503 `storage_unavailable` |
| `DELETE subscription/application/documents/:id` | — | 204 |
| `POST subscription/application/submit` | `{declarationVersion, acceptedDeclaration: true}` | 200 `Application` (`submitted`). 422 `incomplete` with `fields.missing` |
| `POST subscription/application/cancel` | — | 200 `Application` (`cancelled`), only before approval |
| `GET policies/:id/invoice.pdf` | — | PDF (after payment) |
| `GET policies/:id/conditions.pdf` | — | contract PDF (existing route, new content) |
| `GET notifications` | — | now returns the online member's `sub_notifications` |

Legacy test endpoints: `POST quotes` and `POST policies` now answer **410 `app_update_required`**
("Mettez à jour l'application pour souscrire") — an application must be approved by staff before any contract.
`GET health-questionnaire` keeps its old payload for old builds.

After activation: `GET me` (`memberNumber`, `hasActivePolicy: true`, permissions `policy.view`, `card.view`,
`claims.view`, `claims.create`, `family.view`, `vault.view`, `vault.manage`, `payments.view`, `profile.edit` —
exactly these: no `subscription.create`, `payments.create`, `policy.manage` or `family.manage`), `GET me/card` (one
beneficiary per member: principal + dependants, each with its member number), `GET dependents` (dependants of an
online contract), `POST claims` accepts dependants' `beneficiaryId` (`adh_<id>`).
`GET subscription/application` stays available after activation (application `active`, with its `policy`): the
`subscription/*` endpoints are open to every online-subscription member, whatever their permissions, so the apps
must not hide the activated application (member number, card, invoice) behind `subscription.create`.
The app mock servers must grant exactly the same two permission sets (applicant, §5.1; active contract, above).

### 5.8 Payment link (e-mail, public web pages)
- `GET /assurplus/paiement/{token}` — amount, contract number, method choice (Wave, Orange Money, card; phone for
  mobile money) → `POST` creates the `mobile_payments` row (return URL = `{APP_URL}/assurplus/paiement/{token}/retour`)
  and redirects to the checkout page (test mode while no provider is connected).
- `GET /assurplus/paiement/{token}/retour` — result page (paid / not paid, retry).
- Link valid `paymentLinkDays` (15) days, re-sent by staff if needed.

---

## 6. E-mails (`src/core/Mailer.php`)

Transport from env: `MAIL_TRANSPORT=mail` (PHP `mail()`, OVH) or `log` (default: written to
`storage/mail/*.eml`, nothing sent), `MAIL_FROM`, `MAIL_FROM_NAME`, `APP_URL` for links.
Every attempt is logged in `sub_mail_log`. Events:

| Event | To | Content |
|---|---|---|
| `application_submitted` | applicant | number, next steps |
| `application_submitted_staff` | `notifyEmails` | new application to review (link to back-office) |
| `information_requested` | applicant | staff message |
| `application_approved` | applicant | final premium, payment link, contract number |
| `application_rejected` | applicant | reason |
| `payment_received` | applicant | member number(s), invoice PDF + contract PDF attached |
| `contract_activated_insurer` | `notifyEmails` (fallback `organizations.contact_email`) | summary + contract PDF |

---

## 7. Back-office

- **Souscriptions** (`/souscriptions`, permission `souscriptions`): queue (status filter, search, counts),
  detail (`/souscriptions/{id}`): applicant, members, per member the matrix table (answers, proposed level,
  rate, exclusions, flags, BMI/TA), documents (secure download), automatic checks, optional AI note, history;
  decision editor (accept/refuse member, family levels 1–4, extra rate, exclusions) with live premium
  (`POST /api/souscriptions/{id}/preview`); actions approve / request info / reject; after approval: re-send the
  payment link, record a manual payment (cash/transfer), download invoice/contract.
- **Barèmes de cotation** (`/baremes-cotation`, permission `souscriptions`): formulas (annual limit per person and
  per family — "Plafond annuel par famille", empty = none), price tables, guarantees with their schedule columns
  ("Type d'acte" — "—" = display only —, "Taux %" — empty = rate of the formula —, "Plafond (F CFA)" — empty = frais
  réels —, "Période": par événement / par an / tous les 2 ans civils), provisional flag; settings (age rules, waiting periods, notification e-mails, S/P brackets); matrix editor
  (rates/levels/exclusions per item; import/export as Excel .xlsx or CSV — one "Matrice" sheet: "Paramètre | Valeur",
  "Famille | Libellé" and the affections table, format in `src/core/Subscription/Matrix.php`; a template when no matrix
  is loaded; JSON still accepted on import; generic reader/writer `src/core/Spreadsheet.php`).
- **Ajustement annuel** (`/ajustement-annuel`, permission `souscriptions`): over a 12-month period, premiums
  collected vs claims of online contracts → S/P ratio → bracket → proposed majoration (or "révision tarifaire");
  record the decision (`sub_adjustments`).
- **Applications mobiles › Souscriptions en ligne** links to the new page.

---

## 8. Optional AI review

When `SUBSCRIPTION_AI_REVIEW=1` and `ANTHROPIC_API_KEY` are set, the server sends a **pseudonymized** summary
(age, sex, answers, biometrics — no name, no contact, no documents) to the model at submission and stores a short
consistency note for staff (`ai_review`). It never decides. Off by default; the privacy policy mentions it.

---

## 9. Claims of online members (waiting periods, benefit schedule, family limit)

Online contracts only. Company-plan members are unchanged: their prises en charge use their company's barème
(`baremes`) exactly as before. `SubscriptionCoverage` (`src/core/Subscription/Coverage.php`) reads the active online
contract of a member (principal or dependant) from its snapshot (§3.3): `forMember()` returns, besides the contract
and its waiting periods, `annualLimit`, `familyLimit`, `schedule` (the snapshot's guarantee lines that have a
`typeActe`: `{typeActe, label, rate, ceiling, ceilingPeriod}`, `rate` = the contract coverage rate when the line has
none; `[]` for contracts approved before the schedule existed) and `memberIds` (the principal and the dependants
linked to the contract in `adherent_links`).

### 9.1 Rate and ceiling of a prise en charge

`lookupBareme()` (`src/bootstrap.php`) — used by `pec/create`, `pec/update`, `tiers-payant/pec` and `baremes/lookup`
— looks, in this order:
1. **the member's online contract**: the schedule line for the `sous_type_acte` when there is one, else for the
   `type_acte` (`SubscriptionCoverage::baremeFor`), returned in the shape of a `baremes` row
   (`taux_couverture`, `plafond_acte`, `periode_plafond`, `plafond_par: beneficiaire`, `source: contrat_en_ligne`);
   any error is logged and the lookup goes on as if there were no contract;
2. **the company's barème** (`baremes`), as before;
3. **no line**: the contract's coverage rate without a ceiling (provider portal; in the back-office, the rate
   pre-filled from `baremes/lookup`), or the company's rate for company-plan members, as before.

A sub-type must belong to its type: `pec/create`, `pec/update` and `tiers-payant/pec` keep `sous_type_acte` only when
`type_acte` is `maternite` and the sub-type is `maternite_simple`, `maternite_multiple`, `maternite_chirurgicale` or
`maternite_suivi` (any other is dropped), and `baremeFor` ignores a sub-type that does not start with `<type_acte>_`.

The existing code then applies the line's rate and ceiling unchanged: `par_evenement` caps the prise en charge
itself; `par_an` and `par_2_ans` cap the sum of `part_ipm` of the beneficiary's approved / invoiced / paid prises en
charge of the same type of care (its sub-type when it has one) over the **calendar year** of the care (`par_an`) or
that calendar year and the previous one (`par_2_ans`) — per calendar year like the legacy claims module, not per
contract year. Ceilings are per beneficiary. `pec/update` leaves the prise en charge being edited out of that sum
(`calculerConsommationActe(…, $excludePecId)`), so saving an approved one again no longer lowers its own part (this
also fixes company barèmes).
`baremes/lookup` adds `contrat_en_ligne` (bool) and `source` (`contrat_en_ligne` | `entreprise`) to its answer; it
reads the online contract only for a member of the caller's organization.
The member portal (`portail-adherent/baremes`) lists the contract's schedule lines, with consumed / available
amounts, when the company has no barème rows.

### 9.2 Annual limits

- **Per person**: the formula's `annualLimit` becomes each member's `adherents.plafond_annuel` at activation. The
  existing code caps the prises en charge entered on the provider portal (`tiers-payant/pec`) on it, against the
  consumption of the current calendar year; prises en charge entered in the back-office are not capped on it.
- **Per family**: `familyLimit` covers the principal and the dependants together, per **contract year**.
  `SubscriptionCoverage::familyConsumption(PDO, cover, date)` sums `part_ipm` of the approved / invoiced / paid
  prises en charge of `memberIds` with `date_soins` in the contract year that contains `date` (default today): from
  the start date plus N years (the last anniversary not after `date`) to the day before the next one, so each
  renewal starts a new year; 0 without a start date. `familyLimitFlag(PDO, cover, date)` returns
  "Plafond annuel de la famille bientôt atteint : reste … sur …" from 80 % and
  "Plafond annuel de la famille atteint : … consommés sur …" from 100 % (`null` below 80 %, without a family limit
  or without a start date). The flag is added to the alerts of `baremes/lookup` (contract year of the date of care)
  and of the provider eligibility screen (contract year of today). It **does not cap or refuse** a prise en charge:
  staff decide.
- **Display-only lines** (daily room caps) and formula A's number of hospitalisations per year are not enforced
  automatically: staff check them. Room charges have no type of care of their own: for formula B, room charges
  entered as "Hospitalisation" count against the treatment ceiling unless staff split them (OPEN-QUESTIONS 26).

### 9.3 Waiting periods

The contract stores, for each waiting period, its end date (start date + months). The policy detail, the
contract PDF and the card show them. Mobile claims of type `optique` or `maternite` (and `dentaire` with
"prothèse" in the description) during the period are accepted but flagged for staff
("Dans le délai d'attente : …"); the provider eligibility screen shows the same warning.

The readings behind §9.1 and §9.2 (periods where the grid says nothing, shared ceilings, family limit as an alert)
are listed in `OPEN-QUESTIONS.md`.
