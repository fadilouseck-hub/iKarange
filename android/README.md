# Assur Plus — Android app (insured)

Native Jetpack Compose port of the iOS app ([`ios/`](../ios/README.md)): same screens, same design tokens, same
strings (French source, English from the iOS String Catalog), same API contract and the same demo backend. It is one
client of the ASSUR+ platform: premiums, eligibility, coverage, claim amounts and statuses are computed by the API and
only displayed here.

- Spec: [`docs/android-app-prompt.md`](../docs/android-app-prompt.md), [`docs/ios-app-prompt.md`](../docs/ios-app-prompt.md)
- API contract: [`docs/api/openapi.yaml`](../docs/api/openapi.yaml) (keep in sync with `core/network/AssurApi.kt`)
- Porting conventions (SwiftUI → Compose mapping): [`PORTING.md`](PORTING.md)

## Requirements

JDK 17+ (tested with Homebrew OpenJDK 21), Android SDK with platform 37 and build-tools 37.0.0, AGP 9.4 / Gradle 9.7
(wrapper included). `minSdk` 26 (Android 8.0), `targetSdk` 36. Create `android/local.properties` with
`sdk.dir=/path/to/Android/sdk` (or open the folder in Android Studio).

## Run

| Flavor | App id | Backend |
|---|---|---|
| `mock` | `sn.assurplus.app.mock` ("Assur Plus Mock") | in-process `MockServer` on the shared JSON fixtures — no network |
| `live` | `sn.assurplus.app` | Tenant `apiBaseURL` — `https://ikarange.mcedge.sn/api/mobile/v1` (debug only: `APIBaseURL` extra) |

```bash
cd android && ./gradlew :app:installMockDebug
```

```bash
cd android && ./gradlew :app:testMockDebugUnitTest
```

```bash
cd android && ./gradlew :app:connectedMockDebugAndroidTest
```

Demo accounts (mock flavor, fake data) are the same as iOS: **77 000 00 01** / `assur1234` (Awa Diop, principal) and
**77 000 00 02** / `assur1234` (Moussa Diop, dependant with restricted rights). OTP code: `123456` (OTP login).
Welcome › **Nouvelle souscription** (`welcome.subscribe`) or **Créer un compte** (`welcome.register`) starts the online
application with any new e-mail address; the mock approves submitted applications by itself (see *Online
subscription* below). On the emulator, the claim and vault pickers offer *Utiliser une facture d'exemple*.

Launch extras (debug / mock — the counterpart of the iOS launch arguments), e.g.
`adb shell am start -n sn.assurplus.app.mock/sn.assurplus.app.app.MainActivity --ez ResetState true --es MockSignIn principal`:

| Extra | Effect |
|---|---|
| `ResetState` (bool) | In-memory tokens, cache and settings (fresh launch) |
| `MockSignIn principal\|dependent` | Skip the login screen |
| `MockLatency 0.05` | Simulated network latency in seconds (default 0.35) |
| `MockQRLifetime 12` | QR token lifetime in seconds (default 60) |
| `AppLanguage fr\|en` | Force the UI language |
| `APIBaseURL <url>` | Live debug builds only: local backend, e.g. `http://10.0.2.2:8080/api/mobile/v1` |

## White-label tenant

`app/src/main/assets/tenant.json` is the iOS `Tenant.plist` converted to JSON (same keys): name, wordmark, brand
colours, API URL, login identifier, backend feature flags, support contacts, legal links, languages. Regenerate with
`plutil -convert json -r -o android/app/src/main/assets/tenant.json ios/AssurPlus/Tenant/Tenant.plist`.

Assur Plus has `selfRegistration: true` (as on iOS): the Welcome screen shows **Nouvelle souscription** and **Créer un
compte**, which both open the online application at its account step. `otpLogin` and `passwordReset` stay `false` (no
SMS provider). The login field accepts the portal username of company members or the e-mail of online applicants.

## Online subscription

Same journey and contract as iOS — see [`ios/README.md`](../ios/README.md) (*Online subscription*),
[`docs/subscription/DESIGN.md`](../docs/subscription/DESIGN.md) (normative) and
[`docs/subscription/OPERATIONS.md`](../docs/subscription/OPERATIONS.md) (staff, server, deployment):

1. account step: `POST /auth/register` (identity, e-mail, phone, address, password, CGU — no SMS code);
2. formula (`GET /products`, "Tarif provisoire" while the insurer's barèmes are not entered), beneficiaries (principal,
   at most one spouse, children up to `maxDependents`);
3. medical questionnaire of the bulletin for each beneficiary (`GET /subscription/questionnaire`; a question kind the
   app does not know is shown as a text field), general questions once;
4. documents per beneficiary (`POST /uploads` with purpose `subscription_document`, then
   `POST /subscription/application/documents`);
5. the server's estimate ("Estimation sous réserve de validation par l'assureur"), the declaration, then submit
   (`PUT /subscription/application` saves the draft, `POST /subscription/application/submit`);
6. staff approve, request information (the application opens again for changes) or reject it in the back-office;
7. after approval: pay the contract with `POST /payments` (`purpose: "subscription"`) — or from the link in the
   approval e-mail — which activates it: member numbers, a card for every beneficiary, invoice and contract PDFs.

Checkout is still the server's test page ("MODE TEST — aucun débit réel") until real Wave / Orange Money / card
accounts and their webhooks are connected. Company-plan members are unaffected.

**Mock flavor**: the same journey on `assets/mock/mock-subscription.json` — byte-identical copy of the iOS fixture
(public questionnaire, **sample** matrix rates — not the insurer's — and the provisional formulas) — with
`mock/SubscriptionEngine.kt`, a port of the server engine. Any new e-mail address can register; the applicant then
logs in with that e-mail. **Mock auto-approval** stands in for staff: after submission the application is `submitted`,
and the next read (`GET /subscription/application`, e.g. back on Home) returns it `approved` with the final estimate,
the contract `pending_payment` and a notification — unless the estimate's decision is `review` or `ineligible`, in
which case it stays `submitted` (as it would wait for staff). Paying it (simulated checkout) activates the contract:
member numbers, a card for every beneficiary, notifications. There is no mock for *information requested* or
*rejected* (staff actions on a real server).

Test tags — the same identifiers as the iOS app (`AcceptanceTests.createAccountSubscribeAndPay` walks the whole
journey on the mock flavor, like the iOS `SubscriptionAcceptanceTests`): Welcome `welcome.subscribe`,
`welcome.register`, `welcome.login`; account step `register.firstName`, `register.lastName`, `register.birthDate`,
`register.gender`, `register.email`, `auth.phone`, `register.address`, `register.city`, `register.password`,
`register.passwordConfirmation`, `register.cgu`; application steps `subscription.next`, `subscription.back`,
`subscription.close`, `subscription.error`, `subscription.staffMessage`, `subscription.product.<productId>`,
`subscription.provisional.<productId>`, `subscription.rate`, `subscription.addSpouse`, `subscription.addChild`,
`subscription.member.<ref>` (`.remove`), dependant form `member.firstName`, `member.lastName`, `member.save`;
questionnaire `subscription.questionnaire.title`, `subscription.questionnaire.missing`, `question.<ref|general>.<id>`
(Oui/Non; `.field`, `.choice`, `.detail`, `.item.<itemId>`); documents `subscription.document.<ref>.<kind>`
(`.status` once received), `subscription.documents.missing`, sample `picker.sample`; estimate
`subscription.estimate.total`, `subscription.estimate.disclaimer`, `subscription.estimate.member.<ref>`,
`subscription.missing`; `subscription.declaration.text`, `subscription.acceptDeclaration`,
`subscription.applicationNumber`, `subscription.cancelApplication`, `subscription.done`; Home `home.subscribe`,
`home.application`, `home.application.status`, `home.application.continue`, `home.application.complete`,
`home.application.amount`, `home.application.pay`, `home.application.reason`, `home.application.cancel`; after
activation `subscription.memberNumber`, `subscription.policyNumber`, `subscription.showCard`, `subscription.invoice`,
`subscription.home`, Home `home.application.active`, `home.application.card`, `home.application.invoice`; closed
application `subscription.closed.status`, `subscription.restart`.

**Live debug against a local server**: `dev/serve.sh`, then the `live` debug build with the extra
`APIBaseURL http://10.0.2.2:8080/api/mobile/v1`; approve the application in the local back-office
(`http://localhost:8080/souscriptions`) and pay on the test page.

## Languages

Strings are written in French in code, exactly as in Swift, and translated at runtime with `t("…")`. The English table
`assets/l10n/en.json` is exported from `ios/AssurPlus/Resources/Localizable.xcstrings` by `tools/export_strings.py`;
Android-only strings go in `tools/strings-overrides.json`. Same rules as iOS: follow the device language when supported,
otherwise French; a choice in Profil › Langue persists, applies immediately and is sent as `Accept-Language`.

## Architecture

```
app/src/main/java/sn/assurplus/app/
  app/            Application, MainActivity, AppEnvironment (DI), AuthSession, Router (tabs, stacks, deep links),
                  RootView (launch / auth / lock / tabs), floating tab bar, services (payments, wallet, documents)
  core/
    network/      Endpoint, APIClient (bearer, single-flight refresh with rotation, error mapping), AssurApi, APIError
    model/        @Serializable DTOs mirroring the OpenAPI schemas (same names as the Swift models)
    persist/      file-based response cache in noBackupFilesDir, RemoteResource (stale-while-revalidate), ProtectedStorage
    security/     Keystore-encrypted token store, BiometricPrompt
    upload/       resumable chunked uploads, image compression (JPEG, ≤1600 px, quality 70)
    format/       XOF amounts (`20 000 FCFA`), +221 phone numbers, dates
    l10n/         runtime translation tables, language settings
  designsystem/   iOS tokens (colours, spacing, radius, Dynamic Type sizes), buttons, cards, badges, grouped lists,
                  large-title screens with glass bar buttons, sheets, action sheets, state views, document picker,
                  SF Symbol → Material icon map
  features/       auth, home, card, claims, subscription, payment, family, policy, vault, network, notifications, profile
  mock/           MockServer (port of the iOS fake backend), generated PDFs / sample invoice
assets/           tenant.json, l10n/*.json, mock/*.json (same fixtures as iOS)
```

- Navigation mirrors iOS: a floating capsule tab bar over per-tab stacks (Home, Claims and Profile push routes;
  re-tapping a tab pops to its root), full flows (subscription, new claim) as page sheets, deep links
  `assurplus://claims/<id>`, `assurplus://card`, …
- Offline: dashboard, card (and the last QR token until it expires), contract, dependants, claims, providers,
  payments and notifications are cached and shown first, with a retry banner when a refresh fails.
- QR code: drawn locally (ZXing matrix, same dot / round-eye / centre-logo style as iOS) from the short-lived signed
  token `GET /me/card/qr-token`, renewed 10 s before expiry; screen brightness is raised while the card is shown.
- Document scanning: ML Kit Document Scanner (edge detection, multi-page, no camera permission); photos through the
  system Photo Picker; files through the Storage Access Framework. OCR runs on the server.
- Map: osmdroid with OpenStreetMap tiles (no API key). For production volumes switch to Google Maps (needs a key) or
  a commercial tile provider — OSM's public tile servers are not meant for heavy app traffic.

## Security

- HTTPS only (`network_security_config.xml`; cleartext allowed only to the emulator host for local debugging).
- Tokens encrypted with an AES-GCM key held in the Android Keystore. A rejected refresh logs the user out.
- Optional biometric lock at launch and after 60 s in the background.
- Content hidden in Recents (`setRecentsScreenshotEnabled(false)`, `FLAG_SECURE` on Android < 13 in live builds).
- No HTTP cache. Cached responses and documents live in `noBackupFilesDir`; backups and device transfer exclude all
  app data. Logout clears tokens, cache and files.

## Differences from iOS (platform)

| iOS | Android |
|---|---|
| Apple Wallet (`.pkpass`) | Google Wallet: `GET /me/card/google-wallet` returns a signed save link — **`TODO(backend)`** |
| APNs | FCM not wired yet: needs a Firebase project and `google-services.json`. Notification taps are already routed (`target_kind` / `target_id` extras) |
| VisionKit document camera | ML Kit Document Scanner (requires Google Play services; photo / file import otherwise) |
| MapKit | osmdroid (OpenStreetMap) |
| Face ID / Touch ID | BiometricPrompt (fingerprint / face, device credential fallback) |
| SF Symbols, SF Pro | Material Symbols (closest match per symbol), Roboto |
