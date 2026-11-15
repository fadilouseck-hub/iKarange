# ASSUR+ iOS — screen map and gap analysis

Status: **built without the 20 "maquettes assur+"** (not provided yet). Screens below are derived from
`docs/ios-app-prompt.md` and the *Cahier des charges ASSUR+* (§5–§13, §23, §34). When the mockups arrive,
re-run this mapping and list the visual deltas per screen.

## Navigation shell

Tab bar: **Accueil · Carte · Sinistres · Réseau · Profil**. Secondary features are pushed from Accueil
(Famille, Contrat, Paiements, Dossier médical, Notifications) and Profil (settings). A future
"Services" entry (téléconsultation, RDV — out of scope V1) can be added as a 6th tab or an Accueil tile.

## Screens → features

| # | Screen | Feature (prompt §) | Spec (CDC §) |
|---|--------|--------------------|--------------|
| 1 | Welcome (*Nouvelle souscription* `welcome.subscribe`, *Se connecter* `welcome.login`, *Créer un compte* `welcome.register` — the subscription buttons only when the tenant enables `selfRegistration`) | 1 Auth / 2 Onboarding | 5.1 |
| 2 | Login (username or e-mail + password; phone + password / phone + OTP on phone-login tenants) | 1 Auth | 5.1 |
| 3 | OTP verification (only when the tenant enables `otpLogin`) | 1 Auth | 5.1 |
| 4 | Sign-up = account step of the subscription application (identity, e-mail, phone, address, password, CGU; `POST /auth/register`, no SMS) | 1 Auth / 2 Onboarding | 5.1 |
| 5 | Forgot password (only when the tenant enables `passwordReset`) | 1 Auth | 5.1 |
| 6 | Biometric lock | 1 Auth / 11 Profile | 27 |
| 7 | Accueil (dashboard; for an online applicant without a contract: the application card, see below) | 4 Dashboard | 8 |
| 8 | Contrat (Conditions Particulières, PDF, renewal/termination) | 4 + 6 | 8, 9 |
| 9 | Carte tiers-payant (QR, beneficiary switcher, Wallet) | 5 Card | 8, 17 |
| 10 | Souscription — application with underwriting approval (see below) | 2 Onboarding | 5.2, 6 |
| 11 | Paiement (method choice, waiting, result) — also pays an approved application | 3 Payment | 7 |
| 12 | Historique des paiements | 3 Payment | 7 |
| 13 | Famille (list + beneficiary detail) | 6 Family | 9 |
| 14 | Ajout / retrait d'un bénéficiaire (request form) | 6 Family | 9 |
| 15 | Dossier médical (categories, list, viewer, upload) | 7 Vault | 9 |
| 16 | Sinistres (list) | 8 Claims | 10 |
| 17 | Déclaration de sinistre (wizard: beneficiary → type → scan → upload → OCR → review → submit) | 8 Claims | 10, 11 |
| 18 | Détail sinistre (timeline, requested documents, settlement) | 8 Claims | 10, 12 |
| 19 | Réseau de soins (map / list, filters, provider detail, PDF) | 9 Network | 13 |
| 20 | Notifications | 10 Notifications | 23 |
| 21 | Profil & réglages (info, photo, password, Face ID, notifications, language, legal, support, logout, deletion) | 11 Profile | — |
| 22 | Assistant (AI answers to basic questions, server-side model) and feedback form (information / suggestion / bug / other) | 12 Support (sheets from Profil) | — |

## Souscription (screen 10) — application with underwriting approval

Contract: `docs/subscription/DESIGN.md` §1 and §5 (normative). Presented as a sheet from Welcome (visitor), from Home
(signed-in applicant without a contract) or from the deep link `assurplus://subscribe`. Every step saves the draft with
`PUT /subscription/application`; the server's estimate is shown as it changes.

| Step | Screen | API |
|---|---|---|
| 1 | Votre compte — identity, e-mail, phone, address (commune/quartier), password ×2, CGU (only when signed out) | `POST /auth/register` |
| 2 | Formule — barème de garanties with its premium ("Tarif provisoire" while provisional); care network reachable from there | `GET /products` |
| 3 | Bénéficiaires — principal + spouse (max 1) + children (max `maxDependents` dependants in total) | `PUT /subscription/application` |
| 4 | Questionnaire médical, per beneficiary (mode de vie, paramètres biologiques, antécédents, maladies by family, grossesse, vaccins), then the general questions once; questions filtered by sex and `minAge`; unknown kinds shown as text | `GET /subscription/questionnaire` |
| 5 | Documents — photo per beneficiary, ID copy for adults, birth certificate or CNI for minors, vaccination booklet (optional) | `POST /uploads` (`subscription_document`), `POST/DELETE /subscription/application/documents` |
| 6 | Estimation — per beneficiary: base premium, surcharges (label + %), exclusions, messages; total; waiting periods; "Estimation sous réserve de validation par l'assureur" | `Application.estimate` |
| 7 | Déclaration (CIMA articles 18 and 19) → submit; what is still `missing` is listed and blocks submission | `POST /subscription/application/submit` |
| 8 | Demande envoyée / Votre demande — status from the server: `submitted` (waiting for the insurer; cancel possible), `info_requested` (staff message, the form reopens for changes and a new submission), `approved` (amount due → payment), `rejected` (reason) or `cancelled`. Reopening the sheet resumes at the screen matching the status | `GET /subscription/application`, `POST /subscription/application/cancel` |
| 9 | Paiement of the approved contract (screen 11) | `POST /payments` (`purpose: subscription`, `policyId` = `application.policy.id`) |
| 10 | Confirmation — contract active, member number(s), card for every beneficiary, invoice and contract PDFs | `GET /me`, `GET /me/card`, `GET /policies/{id}/invoice.pdf`, `GET /policies/{id}/conditions.pdf` |

Staff decide between steps 7 and 9 in the back-office (*Souscriptions*). The MockAPI build stands in for staff: the
next read after submission returns the application `approved` (unless the estimate's decision is `review` or
`ineligible`, then it stays `submitted`). Old builds that still call `POST /quotes` / `POST /policies` receive 410
`app_update_required`.

**Accueil — application card** (`home.application`, signed-in applicant until the contract is active), driven by
`GET /subscription/application`: status badge (`home.application.status`) and application number, then per status —
`draft`: *Continuer ma demande* (resumes at the first step with something missing); `submitted`: waiting for the
insurer's decision (e-mail and in-app notification); `info_requested`: staff message and *Compléter mon dossier*;
`approved`: approval note, *Prime définitive* (`home.application.amount`) and *Payer ma prime*
(`home.application.pay`); `rejected`: the reason (`home.application.reason`); `cancelled`: *Nouvelle demande*.
Without any application, *Nouvelle souscription* (`home.subscribe`) opens the flow. Once the contract is active the regular
dashboard (contract, card, limits) replaces the card.

## Contradictions / ambiguities found

1. **Acceptance scenario 2** differs: the CDC (§34) defines it from the *provider's* side (scan → identify →
   eligibility → rights). The prompt reframes it for the insured app (show card → QR refresh → Wallet).
   The provider-side scan belongs to the provider portal, not this app.
2. **Termination / renewal** (CDC §9): "résiliation 2 mois avant échéance", "renouvellement automatique… débit
   automatique". The app only displays dates and a `canTerminate` flag from the API; no termination endpoint
   is listed in the prompt → added `POST /policies/{id}/termination-requests` as `TODO(backend)`.
3. **Forgot password, CGU text, password change, notification preferences, account deletion, vault file
   download, notification read state, chunked uploads** have no endpoint in the prompt's list → added to
   `docs/api/openapi.yaml` with `TODO(backend)`.
4. **Upload contract**: the prompt lists `POST /claims/{id}/documents (upload)` but also requires resumable
   uploads. Resolved as a tus-like `/uploads` resource (create → PATCH chunks with `Upload-Offset` → HEAD to
   resume) and `POST /claims/{id}/documents` / `POST /vault/documents` referencing the `uploadId`.
5. **Apple Wallet**: the legacy system produces `.pkpass` files, but `legacy/ikarange/storage/wallet/certs` is
   empty — passes cannot be signed locally, so MockAPI simulates the "added" result.
6. **VisionKit document camera** is unavailable in the iOS Simulator; the claim flow falls back to the photo
   library / Files, and MockAPI offers a bundled sample invoice so the UI test can run.
7. **Subscription**: the prompt's 8-step wizard ended with an instant quote, contract and payment. The insurer's
   procedure (November 2026) requires underwriting first: the journey is now an application approved by staff
   before any contract exists (`docs/subscription/DESIGN.md`). Self-registration needs no SMS code (no SMS provider).

## Missing from the spec (to arbitrate — CDC §40)

Now specified by the insurer's documents (November 2026, `docs/subscription/DESIGN.md`): the medical questionnaire,
the underwriting rules (surcharges, exclusions, eligibility, age limits and age surcharge), the waiting periods and the
documents per beneficiary. Still missing: the insurer's barèmes de cotation (formulas, guarantees, limits, prices —
provisional placeholders until then), the points listed in `docs/subscription/OPEN-QUESTIONS.md`, deductibles,
mandatory documents per claim type, rejection reasons, suspension rules. All are rendered as received from the API;
fixtures contain placeholder formulas and **sample** matrix rates (the insurer's matrix is confidential).
