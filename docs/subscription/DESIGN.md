# Online subscription with underwriting approval — design contract

Status: implemented November 2026. Source of the business rules:
- the bulletin d'adhésion / questionnaire médical (PDF, "Questionnaire médical");
- the "Table des Pathologies" (Fatou) — levels, surcharge rates and exclusions per pathology;
- "Infos complémentaires" — annual S/P adjustment, documents per beneficiary, waiting periods, age rules;
- the procedure Daouda Diagne described (Nov 2026).

This file is **the contract** between the server (`legacy/ikarange`), the back-office, the iOS app and the Android app.
Field names, ids, statuses and endpoints below are normative. `docs/api/openapi.yaml` mirrors the mobile part.

> The repository is public. The insurer's per-pathology **rates, levels and exclusions are confidential**: they are
> never committed. They live in the database (`sub_matrix`), imported from a git-ignored file
> `legacy/ikarange/config/subscription/matrix.local.json` or edited in the back-office. The committed
> `config/subscription/questionnaire.json` only holds the public questionnaire (the bulletin's wording).
> App mock fixtures use **sample** rates.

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

Formulas (`sub_formulas`) per organization, each with a coverage rate, territorialities, annual limit, fees,
max dependants, guarantees (`sub_formula_guarantees`: label, rate label, limit label) and a price table
(`sub_formula_prices`: beneficiary `principal|spouse|child`, `age_min`..`age_max` inclusive, annual `amount` XOF).
A beneficiary without a matching price row → `needsReview` ("Tarif manquant").

The three insurer barèmes had not been received when this was built: three **provisional** formulas
(`provisional = 1`: Essentiel, Sérénité, Premium) are seeded; the apps show "Tarif provisoire" and the back-office
shows a banner until staff enter the real barèmes (page *Barèmes de cotation*) and clear "provisoire".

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
| `sub_formulas`, `sub_formula_prices`, `sub_formula_guarantees` | barèmes de cotation |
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
| `adherent_links` (dependent_id PK, principal_id, relation) | dependant → principal |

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
`maxDependents`) plus: `provisional: Bool`, `annualLimit: Int?`, `prices: [{beneficiary, ageMin, ageMax, amount}]`,
`feesAmount: Int`. Ids are `frm_<id>`.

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
- **Barèmes de cotation** (`/baremes-cotation`, permission `souscriptions`): formulas, price tables, guarantees,
  provisional flag; settings (age rules, waiting periods, notification e-mails, S/P brackets); matrix editor
  (rates/levels/exclusions per item, import/export JSON).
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

## 9. Waiting periods

The contract stores, for each waiting period, its end date (start date + months). The policy detail, the
contract PDF and the card show them. Mobile claims of type `optique` or `maternite` (and `dentaire` with
"prothèse" in the description) during the period are accepted but flagged for staff
("Dans le délai d'attente : …"); the provider eligibility screen shows the same warning.
