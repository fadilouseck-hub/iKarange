# Website brands: I'KARANGE and Assur Plus

One website, two addresses:

| Address | Folder on the hosting | Brand |
|---|---|---|
| https://ikarange.mcedge.sn | `ikarange/` (this repository's `legacy/ikarange`) | I'KARANGE |
| https://assurplus.mcedge.sn | `assurplus/` (this repository's `legacy/assurplus`) | Assur Plus |

Both addresses run **the same code with the same database and the same accounts**. Staff, providers and members log in with
the same login and password at either address. Only the names, logos, colours and some business words change:
- back-office: sidebar, page titles, footer;
- login page;
- provider portal (*Tiers payant*) and member portal (*Portail adhérent*);
- member card;
- printed statements, reports and receipts;
- favicon, home-screen icon and web app manifest;
- business vocabulary (below): Assur Plus says *Souscripteur* where I'KARANGE says *Entreprise*.

## Business vocabulary

`config/brands.php` → `terms` holds the words that differ between the brands; the code uses `term('key')` (plain text:
`e(term(…))` in HTML, `termJs('key')` inside a script or, through `e()`, inside an Alpine attribute). A brand lists only
the terms it changes; a missing one falls back to the I'KARANGE term. Terms are whole phrases because French agreement
follows the noun: *Nouvelle entreprise* / *Nouveau souscripteur*, *Toutes* / *Tous*, *Aucune entreprise trouvée* /
*Aucun souscripteur trouvé*.

| Key (examples) | I'KARANGE | Assur Plus |
|---|---|---|
| `entreprise`, `entreprises` | Entreprise(s) | Souscripteur(s) |
| `factures_entreprises` | Factures entreprises | Factures souscripteurs |
| `nouvelle_entreprise`, `entreprise_requise` | Nouvelle entreprise, L'entreprise est requise | Nouveau souscripteur, Le souscripteur est requis |
| `payeur` (statement signature) | IPM | Compagnie |
| `part_payeur` / `parts_payeur` (covered part in tables, statements, receipts, exports) | Part IPM / parts IPM | Part compagnie / parts compagnie |
| `total_payeur`, `depenses_payeur`, `total_depenses_payeur` (reports, dashboard, statistics) | Total IPM, Dépenses IPM, Total dépenses IPM | Total compagnie, Dépenses compagnie, Total dépenses compagnie |

Where it applies: the menu and the access profile editor (`accessModules()`), the policyholders page, the dashboard and
statistics, members, premiums, company invoices and their printed statements, reports and their CSV exports, the provider
portal (member details, invoicing, receipts), the member portal, the assistant (it understands both words on both
brands), the members' CSV template (column *Entreprise* or *Souscripteur*: the import accepts both) and the Apple Wallet
card generated from the back office. Unchanged on purpose: routes, tables, columns, JSON keys and permission keys
(`/entreprises`, `entreprise_id`, `entreprises`, `factures-ent`), the mobile API texts (the apps call the I'KARANGE
address), the privacy policy, and the "Part IPM" column labels.

Each policyholder row of `/entreprises` has a **Bénéficiaires** button (with its member count) that opens
`/adherents?entreprise_id=ID`: the members list filtered on that policyholder, with a chip to remove the filter; *Nouvel
adhérent* is then preselected on it. The button is shown to users who hold the *Adhérents* module.

## How it works

- `legacy/assurplus/` holds no copy of the site, only two files:
  - `index.php` defines `APP_BRAND = 'assurplus'`, serves the logos and icons from `../ikarange/public/` and hands every
    other request to `../ikarange/public/index.php`.
  - `.htaccess` sends every request to `index.php`.
  - Missing files, hidden files and anything outside `public/` (`.env`, `config/`, `src/`) get a 404.
- `legacy/ikarange/config/brands.php` holds each brand's name, tagline, logos, icons, manifest and colours.
  `brand('name')`, `brand('logoIcon')`, etc. (`src/bootstrap.php`) return the current brand's value. Without `APP_BRAND`
  (constant, or environment variable) the brand is `ikarange`, so ikarange.mcedge.sn is unchanged.
- The mobile API (`/api/mobile/…`) uses the mobile apps' brand, whatever address the apps call: `MOBILE_APP_BRAND`
  (environment variable), default `assurplus`. The Wallet card, `insurerName` / `productName`, e-mails and PDFs it
  produces therefore say "Assur Plus".
- Both brands share one database. The platform's own organization is named "I'KARANGE" there. On another brand,
  `orgDisplayName()` shows it under that brand's name: in the super administrator's organization switcher, on the
  printed PEC receipt, provider statement and ordonnance, and in the mobile API. Other organizations keep their own name.
- E-mails send `X-Mailer: <brand name>`, and PDFs record the brand name as their Producer.
- The Assur Plus logos come from `Logos/`:
  - `public/images/assurplus/logo.svg` (with the name) and `icon.svg` (mark only);
  - the home-screen icons `icon-192.png` / `icon-512.png` are the iOS app icon resized.

Links in e-mails use `APP_URL` from the server `.env` (https://ikarange.mcedge.sn/), whichever address the person used.
The mobile apps keep using https://ikarange.mcedge.sn/api/mobile/v1. The API also answers at the Assur Plus address, but
the apps don't need it.

## Adding a brand

1. Add an entry to `config/brands.php` and its logos under `public/images/<brand>/`, plus `public/manifest-<brand>.json`.
2. Copy `legacy/assurplus/` to `legacy/<brand>/` and change `APP_BRAND` in `index.php`.
3. Create the subdomain (below) and deploy with `dev/deploy-assurplus-site.sh user@host /home/modeling/<brand>`.

## Putting the Assur Plus address online

1. **Deploy the website first:** `dev/deploy-website.sh user@host`. It uploads the brand code and the Assur Plus logos.
   ikarange.mcedge.sn looks the same afterwards.
2. **OVH, Multisite** (hosting plan of `ikarange.mcedge.sn`):
   - add the subdomain `assurplus.mcedge.sn`;
   - root folder `assurplus`, a sibling of the `ikarange` folder;
   - same options as `ikarange.mcedge.sn` (SSL on);
   - let OVH create the DNS record when the `mcedge.sn` zone is at OVH. Otherwise add the same kind of record as
     `ikarange.mcedge.sn` at the DNS host.
   - Then regenerate the SSL certificate so it covers the new subdomain.
3. **Deploy the folder:** `dev/deploy-assurplus-site.sh user@host`.
   - It checks that step 1 is live and that the folder is empty (an OVH placeholder `index.html` must be removed: it
     would be served instead of the site).
   - It copies the I'KARANGE folder's `.ovhconfig` when there is one, so both run the same PHP version.
   - It uploads the two files and smoke-tests: brand, logo, API 401, and 404 on `.env`, `config/` and the confidential
     matrix.
4. **Take it offline:** delete `assurplus/index.php` and `assurplus/.htaccess` (or the Multisite entry). Nothing else
   depends on it.

## Local

- `dev/serve.sh` serves I'KARANGE on http://localhost:8080.
- `dev/serve-assurplus.sh` serves Assur Plus on http://localhost:8081. Both use the same local database.
- Browsers share cookies between ports of the same host, so a login on one also applies to the other locally.
- `php dev/test-brands.php` checks both brands, the files served by the Assur Plus entry point and the 404s, on
  temporary ports 8093/8094, and the business vocabulary of both brands in a temporary fictional organization (removed
  at the end; `--cleanup` removes what an interrupted run left).
