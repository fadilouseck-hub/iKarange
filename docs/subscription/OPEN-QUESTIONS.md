# Points to confirm with the insurer (Daouda / Fatou)

What was built follows the documents received in November 2026. Where a document is silent or ambiguous, the
choice below was made so the system works. **Every choice can be changed by staff** (matrix editor, barèmes page,
settings) or in one place in the code. Please confirm or correct each point.

## Missing input
1. **The 3 barèmes de cotation** (Daouda's e-mail "modèles de Barèmes", 11/11) were not among the files received.
   Three provisional formulas (Essentiel, Sérénité, Premium) with placeholder prices are in place and labelled
   "Tarif provisoire". Needed: formula names, guarantees (rates, ceilings), premium per beneficiary (principal,
   spouse, child) and per age band, fees, coverage rate, territoriality, annual limit.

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
    maximum age for children (e.g. 21 or 25)? The provisional price tables stop at 25 for children.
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
