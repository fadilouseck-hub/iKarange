<?php

/**
 * Website brands. The same code and the same database serve every brand: a brand only changes the names, logos
 * and colours shown on the website (back-office, provider portal, member portal, printed statements).
 *
 * The brand is APP_BRAND: a constant defined by the brand's own entry point (legacy/assurplus/index.php, the
 * document root of assurplus.mcedge.sn), else the APP_BRAND environment variable; unknown or empty = ikarange.
 *
 *   name        plain text (page titles, alt texts, fallbacks)
 *   nameHtml    display name (HTML)
 *   tagline     line under the name (HTML)
 *   logoFull    logo of the login pages; logoHasName: the logo already shows the name (no title under it)
 *   logoIcon    small logo (sidebar, top bars, cards)
 *   appIcon     favicon and home-screen icon (PNG); manifest: web app manifest
 *   themeColor  browser bar colour; colors: CSS variables of the layout to override
 *   terms       business vocabulary (term('key')): phrases, not single words, because French agreement changes
 *               with the noun (une entreprise / un souscripteur). A brand only lists the terms it changes; the
 *               others come from ikarange. Plain text: escape with e() in HTML, json_encode in JavaScript.
 */
return [
    'ikarange' => [
        'name'          => "I'KARANGE",
        'nameHtml'      => "I'KARANG&Eacute;",
        'tagline'       => 'Gestion Assurance &amp; Mutuelle',
        'logoFull'      => '/images/logo-full.png',
        'logoFullWidth' => 120,
        'logoHasName'   => false,
        'logoIcon'      => '/images/logo-icon.png',
        'appIcon'       => '/icons/icon-192.png',
        'manifest'      => '/manifest.json',
        'themeColor'    => '#2dd4a8',
        'colors'        => [],
        'terms'         => [
            // Group policyholder (table entreprises)
            'entreprise'             => 'Entreprise',
            'entreprises'            => 'Entreprises',
            'entreprise_min'         => 'entreprise',
            'entreprises_min'        => 'entreprises',
            'une_entreprise'         => 'une entreprise',
            'l_entreprise'           => "l'entreprise",
            'L_entreprise'           => "L'entreprise",
            'de_l_entreprise'        => "de l'entreprise",
            'par_entreprise'         => 'par entreprise',
            'nouvelle_entreprise'    => 'Nouvelle entreprise',
            'modifier_entreprise'    => "Modifier l'entreprise",
            'toutes_les_entreprises' => 'Toutes les entreprises',
            'toutes'                 => 'Toutes',
            'aucune_entreprise'      => 'Aucune entreprise',
            'entreprise_requise'     => "L'entreprise est requise",
            'entreprise_creee'       => 'Entreprise créée',
            'entreprise_modifiee'    => 'Entreprise mise à jour',
            'entreprise_supprimee'   => 'Entreprise supprimée',
            'entreprise_introuvable' => 'Entreprise introuvable',
            'entreprises_actives'    => 'Entreprises actives',
            'factures_entreprises'   => 'Factures entreprises',
            'entreprises_clientes'   => 'Entreprises clientes',
            'aucune_entreprise_trouvee'      => 'Aucune entreprise trouvée',
            'aucune_entreprise_selectionnee' => 'Aucune entreprise sélectionnée',
            'cette_entreprise'       => 'cette entreprise',
            'd_entreprises'          => "d'entreprises",
            // Members of a policyholder (button from a policyholder to its members)
            'beneficiaires'          => 'Bénéficiaires',
            // Who pays the covered part (signature of printed statements)
            'payeur'                 => 'IPM',
            // Covered part in tables, totals and reports
            'part_payeur'            => 'Part IPM',
            'parts_payeur'           => 'parts IPM',
            'total_payeur'           => 'Total IPM',
            'depenses_payeur'        => 'Dépenses IPM',
            'total_depenses_payeur'  => 'Total dépenses IPM',
        ],
    ],
    'assurplus' => [
        'name'          => 'Assur Plus',
        'nameHtml'      => 'Assur Plus',
        'tagline'       => 'Sant&eacute; pour tous',
        'logoFull'      => '/images/assurplus/logo.svg',
        'logoFullWidth' => 230,
        'logoHasName'   => true,
        'logoIcon'      => '/images/assurplus/icon.svg',
        'appIcon'       => '/images/assurplus/icon-192.png',
        'manifest'      => '/manifest-assurplus.json',
        'themeColor'    => '#00C896',
        'colors'        => [
            '--sidebar-bg'     => '#003D2E',
            '--sidebar-hover'  => '#0B4D3B',
            '--sidebar-active' => '#125A46',
            '--sidebar-text'   => '#A9CABF',
            '--primary'        => '#00C896',
            '--primary-dark'   => '#00A87E',
        ],
        'terms'         => [
            'entreprise'             => 'Souscripteur',
            'entreprises'            => 'Souscripteurs',
            'entreprise_min'         => 'souscripteur',
            'entreprises_min'        => 'souscripteurs',
            'une_entreprise'         => 'un souscripteur',
            'l_entreprise'           => 'le souscripteur',
            'L_entreprise'           => 'Le souscripteur',
            'de_l_entreprise'        => 'du souscripteur',
            'par_entreprise'         => 'par souscripteur',
            'nouvelle_entreprise'    => 'Nouveau souscripteur',
            'modifier_entreprise'    => 'Modifier le souscripteur',
            'toutes_les_entreprises' => 'Tous les souscripteurs',
            'toutes'                 => 'Tous',
            'aucune_entreprise'      => 'Aucun souscripteur',
            'entreprise_requise'     => 'Le souscripteur est requis',
            'entreprise_creee'       => 'Souscripteur créé',
            'entreprise_modifiee'    => 'Souscripteur mis à jour',
            'entreprise_supprimee'   => 'Souscripteur supprimé',
            'entreprise_introuvable' => 'Souscripteur introuvable',
            'entreprises_actives'    => 'Souscripteurs actifs',
            'factures_entreprises'   => 'Factures souscripteurs',
            'entreprises_clientes'   => 'Souscripteurs',
            'aucune_entreprise_trouvee'      => 'Aucun souscripteur trouvé',
            'aucune_entreprise_selectionnee' => 'Aucun souscripteur sélectionné',
            'cette_entreprise'       => 'ce souscripteur',
            'd_entreprises'          => 'de souscripteurs',
            'payeur'                 => 'Compagnie',
            'part_payeur'            => 'Part compagnie',
            'parts_payeur'           => 'parts compagnie',
            'total_payeur'           => 'Total compagnie',
            'depenses_payeur'        => 'Dépenses compagnie',
            'total_depenses_payeur'  => 'Total dépenses compagnie',
        ],
    ],
];
