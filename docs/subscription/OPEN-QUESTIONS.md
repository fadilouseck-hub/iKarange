# Points to confirm with the insurer (Daouda / Fatou)

What was built follows the documents received in November 2026. Where a document is silent or ambiguous, the
choice below was made so the system works. **Every choice can be changed by staff** (matrix editor, barèmes page,
settings) or in one place in the code. Please confirm or correct each point.

## Missing input
1. **The 3 barèmes de cotation** — **resolved**: received on 12/11/2026 ("Grille de cotation Assur+") and loaded
   from the confidential file `config/subscription/formulas.local.json` (git-ignored; the figures are not in this
   repository). The three formulas are Aar, Karangue and Tawfex; the import retires the provisional formulas
   (Essentiel, Sérénité, Premium). How the grid was read is in 21–31 below.

## Medical matrix (Table des Pathologies)
2. **"Niveau 3 : majoration limitée à maximum 2 familles de pathologies."** Implemented as: at most 2 pathology
   families carry a surcharge; when more than 2 are at level 3 the file goes to the medical adviser
   (proposal keeps the 2 highest rates). Alternative reading: only the 2 highest are charged and the file is accepted.
3. **Affections with both "Faible" (level 2) and "Modéré" (level 3) values** in the Table des Pathologies: the
   proposal is **level 2, no surcharge**; staff can raise it to level 3. (The affections concerned are listed in
   *Barèmes de cotation › Matrice médicale*, not here: the matrix is confidential and this repository is public.)
4. **"Exclus" (level 4)**: implemented as *exclusion of the pathology* from the cover (listed in the special
   conditions); staff can also refuse the person. Is the person refused, or only the pathology excluded?
5. **Items marked "?"** in the Table des Pathologies, items without a value and affections of the bulletin that
   are not in the table: the file goes to staff review (the items concerned are listed in the matrix editor, not
   here). The électrophorèse and vaccination answers are not scored: they are shown to staff (an "SS"
   electrophoresis without a declared drépanocytose raises an alert).
6. **Tabac, alcool, hospitalisation, opération**: their rates from the matrix are added on top of the pathology
   families and do **not** count in the "2 families" limit. Correct?
7. **Rates add up** (e.g. tabac *a* % + cœur *b* % + age 25 % = *a* + *b* + 25 %) and apply to the beneficiary's
   own premium. Or should they multiply, or apply to the whole family premium?
8. **BMI and blood pressure** tables have no rates: they are shown to staff as flags (alert levels send the file to
   review) without automatic surcharge. Should some classes carry a surcharge?
9. **Children's Z-score table**: shown for information only (needs WHO reference tables to compute).

## Age, documents, waiting periods (Infos complémentaires)
10. **Age limit 60 at subscription** applied to every beneficiary (principal, spouse, children). Is there a
    maximum age for children (e.g. 21 or 25)? Children are priced up to 25 (see 23).
11. **25 % surcharge for 56–70**: applied per beneficiary on their own premium.
12. **Adult = 18 years** for the documents rule (ID for adults, birth certificate or CNI for minors).
13. **Waiting periods** (6 months lunetterie, 10 months maternité and prothèses, 12 months maladies chroniques):
    counted from the contract start date (payment date). Claims inside the period are accepted but flagged for
    staff, not refused automatically. Chronic diseases cannot be detected from the claim type: staff checks them.

## Process
14. **Who approves**: any staff user with the "Souscriptions" permission. Should approval require two people
    (e.g. a medical adviser for "review" files)?
15. **Payment**: Wave / Orange Money / card checkout is still the **test page** (no merchant accounts yet). Staff
    can record a payment received another way (cash, transfer). Real provider accounts are needed to go live.
16. **Insurer notification e-mail**: recipients are set in *Barèmes de cotation › Paramètres* (fallback: the
    organization's contact e-mail). Which address(es)?
17. **AI check of the questionnaire** (procedure: "contrôle de l'IA"): rule-based checks always run; the optional
    AI note sends a pseudonymized summary (no name, no contact) to the AI provider. It is **off** until the
    privacy policy and the insurer agree to it.
18. **Annual adjustment**: computed on the online-subscription portfolio of the organization over the chosen
    12-month period (premiums collected vs claims paid). Applied at renewal (renewal itself is not automated yet).
19. **New application after a refusal**: a refused applicant currently cannot start a new application (the refusal
    is final in the app; staff can see it in *Souscriptions › Refusées*). Should a refused person be allowed to apply
    again, and after how long? A cancelled application (by the applicant, before approval) can always be replaced
    by a new one.
20. **Payments recorded by staff**: cash, transfer and cheque. Should Wave / Orange Money received outside the app
    also be recordable by staff once the merchant accounts exist?

## Barèmes de cotation ("Grille de cotation Assur+", 12/11/2026)
The figures (premiums, limits, ceilings) are confidential and are not repeated here: see *Barèmes de cotation* in
the back-office. Each point below says what the system does today.

21. **Price basis.** The main sheet gives a net annual premium per adult and per child; a second sheet ("Feuil1", an
    older Serenity'Care quote) gives "Famille" / "Célibataire" amounts instead. The system prices **per person**:
    the principal and the spouse at the adult price, each child at the child price. "Feuil1" is not used. Correct?
22. **Prime TTC.** Only net premiums are given; taxes and accessory fees are not. Today the applicant pays the net
    premium plus the formula's fees, which are 0. What tax rate and what fixed fees (accessoires, coût de police)
    apply, and are they per contract or per person?
23. **Children's age limit.** Children are priced as children from 0 to 25 years inclusive. An older child has no
    price, so the application goes to staff review ("Tarif manquant"). Confirm the age limit (see also 10).
24. **Ceiling periods.** Should ceilings run per contract year instead, and are the interpretations right?
    - Where the grid says nothing, a ceiling is taken **per calendar year**: the claims module counts consumption
      per calendar year, not per contract year. (The per-person annual limit, each member's plafond annuel, caps
      only the prises en charge entered on the provider portal, against the consumption of the current calendar
      year; those entered in the back-office are not capped on it.)
    - Stated in the grid: optics every 2 calendar years; formula A hospitalisation per hospitalisation.
    - Interpretations: formula B hospitalisation treatment ceiling per year; deliveries per event (per delivery);
      pre/post-natal per year, on its own line ("Suivi pré/post-natal" in both prise-en-charge forms, back-office
      and provider portal; each kind of delivery also has its own line). A maternité prise en charge without a
      sub-type (sent by an older client) gets no line: the contract's coverage rate, no ceiling.
25. **Shared ceilings.** The grid shows one ceiling for several lines. Should the hospitalisation block share one
    budget?
    - Consultations généraliste / spécialiste / urgence: one line, so they **share one budget**.
    - Hospitalisation block: hospitalisation and "petite chirurgie" are two types of care in the claims module, so
      each has the **full ceiling** (they do not share it).
26. **Not enforced automatically.** Formula A's maximum number of hospitalisations per year (see the back-office) and
    the daily room caps (all formulas) are shown in the barème; staff check them when they handle a prise en charge.
    The claims module has no type of care for room charges: for formula B, room charges entered as "Hospitalisation"
    count against the treatment ceiling unless staff split them. Should room charges get their own type of care?
27. **Ambulance.** The claims module has no type of care for ambulance; like the company barèmes ("Autre /
    Transport"), the line is attached to the type `autre`, with its ceiling **per calendar year**. Every prise en
    charge of type "Autre" of an online member therefore uses the ambulance rate and ceiling. Is the ceiling per year
    or per transport, and should other "Autre" care be covered differently?
28. **Family limit.** Shown in the apps (guarantees list) and in the back-office. Providers and staff get an alert at
    80 % and at 100 % of the family's consumption over the contract year of the care (each renewal starts a new
    year), but it **does not cap a prise en charge** automatically. The per-person limit is still each member's
    plafond annuel (see 24). Should reaching the family limit block further prises en charge?
29. **Number of dependants.** No maximum in the documents (the bulletin has 1 spouse + 4 children per sheet, more on
    an extra sheet). Set to 10 per formula, editable in the back-office. Is there a maximum?
30. **Formula names and territoriality.** The grid's header says "Formule Aar / Karangue / Tawfex" and its tariff
    rows "Formule A / B / C"; read as A = Aar, B = Karangue, C = Tawfex. The apps show Aar, Karangue, Tawfex.
    Territoriality is not stated: Sénégal. Confirm both.
31. **Barème changes and running contracts.** An online contract follows the barème frozen in it at approval: a
    later change of the barème applies to new contracts and to renewals, not to running ones. Confirm.
