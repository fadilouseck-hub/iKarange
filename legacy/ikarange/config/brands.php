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
    ],
];
