# Sample files (fictional)

- `actes-test.csv`: **fictional test acts**, for the Nomenclature des actes until the insurer sends its real list.
  - Codes start with `TEST-`, and the tariffs are invented round numbers. None of it is insurer data.
  - Same columns as "Télécharger le modèle": `Code ; Libellé ; Type d'acte ; Sous-type ; Tarif (FCFA) ; Actif`.
  - Import it from Nomenclature des actes › "Importer un fichier Excel/CSV", or run
    `php database/import_actes.php database/samples/actes-test.csv --apply`.
  - When the real list arrives, import it, then deactivate the test acts: use the "Désactiver les codes TEST-" button,
    or `php database/import_actes.php <real list> --apply --desactiver-test`.

The insurer's real tariffs and price lists are never committed here.
