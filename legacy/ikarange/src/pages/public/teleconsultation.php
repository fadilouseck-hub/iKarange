<?php

/**
 * Public page of the member's teleconsultation link /visio/{token} (no login; the 64-hex join token is the credential),
 * called from src/router.php. Brand-aware (logo, colours, name of the site that serves it).
 *   before the window (Teleconsultations::OUVERTURE_AVANT_MIN minutes before the appointment): when it opens, and the page
 *     reloads itself at that time;
 *   during the window: "Rejoindre" → the call screen of public/js/teleconsultation.js (same code as the portals) through
 *     /api/visio/{token}/signal;
 *   afterwards (ended, patient absent, or the planned end + FERMETURE_APRES_MIN minutes): "Lien expiré"; cancelled: "annulée".
 * Shows the provider's name and the date and time only: no member name, no motif, no medical data. No inline script
 * (Content-Security-Policy script-src 'self'); the configuration is in a data attribute.
 */

require_once basePath('src/core/Teleconsultations.php');

function teleconsultationPublicPage(string $token, string $method): never
{
    session_write_close();
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer'); // the token is in the address
    header('X-Robots-Tag: noindex, nofollow');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; "
        . "media-src 'self' blob: mediastream:; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
    header('Permissions-Policy: camera=(self), microphone=(self), display-capture=(), geolocation=()');
    if ($method !== 'GET' && $method !== 'HEAD') {
        teleconsultationPublicRender('Méthode non autorisée', '<div class="card"><p>Méthode non autorisée.</p></div>', 405);
    }
    $t = Teleconsultations::findByToken(db(), $token);
    if (!$t) {
        teleconsultationPublicRender('Lien invalide', '<div class="card warn"><h1>Lien invalide</h1><p>Ce lien de téléconsultation n\'existe pas. '
            . 'Vérifiez que vous avez copié le lien complet reçu de votre établissement de santé.</p></div>', 404);
    }
    $now = time();
    $etat = Teleconsultations::etat($t, $now);
    $w = Teleconsultations::window($t);
    $provider = (string)($t['prestataire_nom'] ?? '');
    $when = '<div class="row"><span>Établissement</span><span>' . e($provider !== '' ? $provider : '—') . '</span></div>'
        . '<div class="row"><span>Date</span><span>' . e(date('d/m/Y', $w['rdv'])) . '</span></div>'
        . '<div class="row"><span>Heure</span><span>' . e(date('H:i', $w['rdv'])) . '</span></div>';

    if ($etat['phase'] === 'avant') {
        // Reload when it opens (at the latest every 5 minutes): no script needed.
        $refresh = max(5, min(300, $w['ouverture'] - $now + 2));
        teleconsultationPublicRender('Téléconsultation à venir', '<div class="card"><h1>Votre téléconsultation</h1>' . $when
            . '<p class="muted">Vous pourrez la rejoindre à partir du <strong>' . e(Teleconsultations::frDateTime($w['ouverture'])) . '</strong>, '
            . Teleconsultations::OUVERTURE_AVANT_MIN . ' minutes avant le rendez-vous. Gardez cette page ouverte : elle s\'actualise toute seule.</p></div>'
            . teleconsultationPublicTips(), 200, $refresh);
    }
    if ($etat['phase'] === 'ferme') {
        if ($etat['statut_affiche'] === 'annulee') {
            teleconsultationPublicRender('Téléconsultation annulée', '<div class="card warn"><h1>Téléconsultation annulée</h1><p>Ce rendez-vous a été annulé par '
                . 'l\'établissement. Contactez-le pour convenir d\'un autre rendez-vous.</p>' . $when . '</div>', 410);
        }
        teleconsultationPublicRender('Lien expiré', '<div class="card warn"><h1>Lien expiré</h1><p>Cette téléconsultation est close : le lien ne peut plus être utilisé.</p>'
            . $when . '</div>', 410);
    }

    // Open: the call screen (public/js/teleconsultation.js mounts it when the member clicks "Rejoindre").
    $config = [
        'signalUrl' => '/api/visio/' . $token . '/signal',
        'role' => 'adherent',
        'peerLabel' => $provider !== '' ? $provider : "l'établissement",
        'lienExterne' => $t['lien_externe'] ?: null,
    ];
    $body = '<div class="card" id="tlc-intro"><h1>Votre téléconsultation</h1>' . $when
        . '<div data-tlc-before-join><p class="muted">En cliquant sur « Rejoindre », votre navigateur vous demandera l\'accès à la caméra et au micro. '
        . 'Sans caméra, vous pourrez tout de même entendre votre médecin et échanger par écrit.</p>'
        . '<button type="button" class="button" data-tlc-join>Rejoindre la téléconsultation</button></div></div>'
        . '<div id="tlc-public" data-tlc-public data-config="' . e((string)json_encode($config, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE)) . '"></div>'
        . teleconsultationPublicTips();
    teleconsultationPublicRender('Téléconsultation', $body, 200, null, true);
}

function teleconsultationPublicTips(): string
{
    return '<p class="muted small">Conseils : installez-vous au calme, avec une bonne connexion (Wi-Fi de préférence), et utilisez une version récente de '
        . 'Chrome, Safari, Firefox ou Edge. Ne partagez pas ce lien : il donne accès à votre consultation.</p>';
}

function teleconsultationPublicRender(string $title, string $body, int $status = 200, ?int $refresh = null, bool $call = false): never
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    $name = (string)brand('name');
    $vars = array_merge(['--primary' => '#2dd4a8', '--primary-dark' => '#25b890', '--sidebar-bg' => '#1a3a3a'], (array)brand('colors'));
    $css = '';
    foreach ($vars as $k => $v) {
        if (preg_match('/^--[a-z-]+$/', (string)$k) && preg_match('/^#[0-9A-Fa-f]{3,8}$/', (string)$v)) $css .= $k . ':' . $v . ';';
    }
    $script = '/js/teleconsultation.js';
    $mtime = @filemtime(basePath('public' . $script));
    echo '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
        . '<meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer">'
        . '<meta name="theme-color" content="' . e((string)brand('themeColor')) . '">'
        . ($refresh !== null ? '<meta http-equiv="refresh" content="' . (int)$refresh . '">' : '')
        . '<title>' . e($title) . ' — ' . e($name) . '</title><link rel="icon" href="' . e((string)brand('appIcon')) . '"><style>'
        . ':root{' . $css . '--bg:#f5f5f9;--card:#fff;--text:#0f1f1f;--muted:#4b5c5c;--warn:#fff1d6}'
        . '@media(prefers-color-scheme:dark){:root{--bg:#0b1414;--card:#152222;--text:#f1f6f5;--muted:#a9bdbb;--warn:#3a2c0e}}'
        . '*{box-sizing:border-box}[hidden]{display:none!important}body{font-family:-apple-system,system-ui,"Segoe UI",Roboto,sans-serif;margin:0;background:var(--bg);color:var(--text)}'
        . 'header{display:flex;align-items:center;gap:10px;justify-content:center;padding:14px 16px;background:var(--sidebar-bg);color:#fff;font-weight:700;font-size:17px}'
        . 'header img{height:30px;width:auto}main{max-width:' . ($call ? '980px' : '480px') . ';margin:0 auto;padding:16px 16px 32px}'
        . '.card{background:var(--card);border-radius:16px;padding:20px;margin-bottom:16px}.card.warn{background:var(--warn)}'
        . 'h1{font-size:20px;margin:0 0 12px}p{line-height:1.45}.muted{color:var(--muted)}.small{font-size:13px}'
        . '.row{display:flex;justify-content:space-between;gap:12px;padding:6px 0;color:var(--muted)}.row span:last-child{color:var(--text);font-weight:600;text-align:right}'
        . '.button{display:block;width:100%;margin-top:16px;padding:15px;border:0;border-radius:12px;font-size:17px;font-weight:600;background:var(--primary-dark);color:#fff;cursor:pointer}'
        . '.button:focus-visible{outline:3px solid var(--primary);outline-offset:2px}'
        . '</style></head><body><header><img src="' . e((string)brand('logoIcon')) . '" alt=""><span>' . brand('nameHtml') . '</span></header><main>' . $body . '</main>'
        . ($call ? '<script src="' . e($script) . ($mtime ? '?v=' . $mtime : '') . '"></script>' : '')
        . '</body></html>';
    exit;
}
