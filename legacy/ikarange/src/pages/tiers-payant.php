<?php
/**
 * Tiers Payant — Prestataire Portal
 * Standalone page with its own layout (no admin sidebar).
 * Shows login form if not authenticated, portal dashboard if authenticated.
 */

require_once basePath('src/core/TiersPayant.php');
require_once basePath('src/core/Invoices.php');
require_once basePath('src/core/Ordonnances.php');
require_once basePath('src/core/Teleconsultations.php');

$prestaUser = prestaUser();
$pageTitle  = 'Tiers payant';
$activeTab  = 'tiers-payant';

// The portal session can outlive the account: re-read it (active account, provider name / type / status).
if ($prestaUser) {
    $prestaRow = TiersPayant::providerRow(db(), $prestaUser);
    if ($prestaRow === null) {
        unset($_SESSION['prestataire_user']);
        $prestaUser = null;
    } else {
        $prestaUser = array_merge($prestaUser, TiersPayant::sessionFields($prestaRow));
        $_SESSION['prestataire_user'] = $prestaUser;
    }
}

// If admin is logged in, show with sidebar; if prestataire is logged in, custom layout; otherwise login
if (authUser()) {
    // Admin viewing the page — show with sidebar layout
    $showNav = true;
    require basePath('src/views/layout.php');
    if (!$prestaUser) {
        // Admin not logged in as prestataire — redirect to unified login
        echo '<div style="display:flex;align-items:center;justify-content:center;min-height:60vh;">';
        echo '<div class="ik-card" style="padding:2rem;text-align:center;max-width:400px;">';
        echo '<i class="bx bx-heart" style="font-size:3rem;color:var(--primary);"></i>';
        echo '<h5 style="margin:1rem 0 0.5rem;">Portail Tiers Payant</h5>';
        echo '<p style="color:#888;font-size:0.85rem;">Pour acceder au portail prestataire, connectez-vous avec un compte prestataire via la page de connexion.</p>';
        echo '<a href="/login" class="btn btn-primary" style="margin-top:1rem;">Se connecter</a>';
        echo '</div></div>';
        require basePath('src/views/layout-bottom.php');
        return;
    }
    // Admin + prestataire logged in: show portal inside admin layout
    renderPortal($prestaUser);
    require basePath('src/views/layout-bottom.php');
    return;
}

// ── No admin session → standalone prestataire portal ──
if (!$prestaUser) {
    // Redirect to unified login
    redirect('/login');
}

// Prestataire is logged in → standalone portal
$showNav = false;
require basePath('src/views/layout.php');
renderStandalonePortal($prestaUser);
require basePath('src/views/layout-bottom.php');
return;


// ════════════════════════════════════════════════════════
// RENDER FUNCTIONS
// ════════════════════════════════════════════════════════

function renderLoginPage(): void {
?>
<div style="min-height:100vh;display:flex;align-items:center;justify-content:center;background:var(--bg-body);padding:1rem;">
  <div x-data="tiersPayantLogin()" style="width:100%;max-width:420px;">

    <div class="text-center mb-4">
      <img src="<?= e(brand('logoFull')) ?>" alt="<?= e(brand('name')) ?>" style="width:<?= (int)brand('logoFullWidth') ?>px;max-width:100%;height:auto;margin-bottom:0.75rem;">
<?php if (!brand('logoHasName')): ?>
      <h2 style="font-weight:700;color:#1a3a3a;margin-bottom:0.25rem;"><?= brand('nameHtml') ?></h2>
<?php endif; ?>
      <p style="color:#888;font-size:0.85rem;">Portail Tiers Payant</p>
    </div>

    <div class="ik-card" style="padding:2rem;">
      <h4 style="text-align:center;font-weight:600;margin-bottom:0.25rem;">Connexion Prestataire</h4>
      <p style="text-align:center;color:#888;font-size:0.82rem;margin-bottom:1.5rem;">
        Acc&egrave;s au syst&egrave;me de tiers payant
      </p>

      <form @submit.prevent="submit()">
        <div class="mb-3">
          <label class="form-label">Login</label>
          <input type="text" class="form-control" x-model="login" required autofocus placeholder="Votre identifiant">
        </div>
        <div class="mb-4">
          <label class="form-label">Mot de passe</label>
          <div style="position:relative;">
            <input :type="showPwd ? 'text' : 'password'" class="form-control" x-model="password" required placeholder="Votre mot de passe">
            <button type="button" @click="showPwd = !showPwd"
                    style="position:absolute;right:0.5rem;top:50%;transform:translateY(-50%);background:none;border:none;color:#888;cursor:pointer;">
              <i class="bx" :class="showPwd ? 'bx-hide' : 'bx-show'"></i>
            </button>
          </div>
        </div>
        <div x-show="error" x-cloak class="alert alert-danger py-2 px-3 small" x-text="error"></div>
        <button type="submit" class="btn btn-primary w-100" :disabled="loading" style="padding:0.6rem;">
          <span x-show="!loading">Se connecter</span>
          <span x-show="loading"><i class="bx bx-loader-alt bx-spin"></i> Connexion...</span>
        </button>
      </form>
    </div>
  </div>
</div>

<script>
function tiersPayantLogin() {
  return {
    login: '', password: '', showPwd: false, loading: false, error: '',
    async submit() {
      this.error = '';
      this.loading = true;
      try {
        await api('/api/prestataire-login', { method: 'POST', body: { login: this.login, password: this.password } });
        window.location.reload();
      } catch (e) { this.error = e.error || 'Identifiants incorrects'; }
      this.loading = false;
    }
  };
}
</script>
<?php
}


function renderStandalonePortal(array $presta): void {
    $prestaName = htmlspecialchars($presta['prestataire_nom'] ?? $presta['nom_complet'] ?? 'Prestataire');
    $userName   = htmlspecialchars($presta['nom_complet'] ?? $presta['login']);
?>
<!-- Standalone Portal Header -->
<style>
  .tp-topbar {
    background: var(--sidebar-bg);
    padding: 0.75rem 1.5rem;
    display: flex;
    align-items: center;
    justify-content: space-between;
    position: sticky;
    top: 0;
    z-index: 1000;
  }
  .tp-topbar .tp-brand {
    display: flex;
    align-items: center;
    gap: 0.75rem;
    text-decoration: none;
  }
  .tp-topbar .tp-brand-icon {
    width: 38px; height: 38px;
    display: flex; align-items: center; justify-content: center;
  }
  .tp-topbar .tp-brand-icon img { width: 100%; height: 100%; object-fit: contain; }
  .tp-topbar .tp-brand-text { color: #fff; font-weight: 700; font-size: 1.1rem; }
  .tp-topbar .tp-brand-sub { color: var(--sidebar-text); font-size: 0.7rem; font-weight: 400; }
  .tp-topbar .tp-user {
    display: flex; align-items: center; gap: 0.75rem; color: #fff;
  }
  .tp-topbar .tp-user-info { text-align: right; }
  .tp-topbar .tp-user-name { font-size: 0.85rem; font-weight: 600; }
  .tp-topbar .tp-user-role { font-size: 0.72rem; color: #b0c4c4; }
  .tp-topbar .tp-logout {
    background: rgba(255,255,255,0.1);
    border: 1px solid rgba(255,255,255,0.2);
    color: #fff;
    padding: 0.35rem 0.75rem;
    border-radius: 6px;
    font-size: 0.8rem;
    cursor: pointer;
    display: flex; align-items: center; gap: 0.3rem;
    transition: background .15s;
  }
  .tp-topbar .tp-logout:hover { background: rgba(255,255,255,0.2); }

  .tp-body { max-width: 900px; margin: 0 auto; padding: 1.5rem; }

  /* Phone: the bar used to be wider than the screen (the browser then zoomed the whole portal out) */
  @media (max-width: 576px) {
    .tp-topbar { padding: 0.6rem 1rem; gap: 0.5rem; }
    .tp-topbar .tp-brand { min-width: 0; }
    .tp-topbar .tp-brand-icon { flex-shrink: 0; width: 32px; height: 32px; }
    .tp-topbar .tp-user { min-width: 0; gap: 0.5rem; }
    .tp-topbar .tp-user-info { min-width: 0; max-width: 38vw; }
    .tp-topbar .tp-user-name, .tp-topbar .tp-user-role { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .tp-topbar .tp-logout { padding: 0.35rem 0.5rem; white-space: nowrap; }
    .tp-body { padding: 1rem; }
  }
</style>

<div class="tp-topbar">
  <div class="tp-brand">
    <span class="tp-brand-icon"><img src="<?= e(brand('logoIcon')) ?>" alt="<?= e(brand('name')) ?>"></span>
    <span>
      <span class="tp-brand-text"><?= brand('nameHtml') ?></span><br>
      <span class="tp-brand-sub">Portail Tiers Payant</span>
    </span>
  </div>
  <div class="tp-user">
    <div class="tp-user-info">
      <div class="tp-user-name"><?= $userName ?></div>
      <div class="tp-user-role"><?= $prestaName ?></div>
    </div>
    <button class="tp-logout" onclick="fetch('/api/prestataire-logout',{method:'POST',headers:{'X-CSRF-TOKEN':CSRF}}).then(()=>location.reload())">
      <i class="bx bx-log-out"></i> D&eacute;connexion
    </button>
  </div>
</div>

<div class="tp-body">
  <?php renderPortalContent($presta); ?>
</div>
<?php
}


function renderPortal(array $presta): void {
    renderPortalContent($presta);
}


function renderPortalContent(array $presta): void {
    $prestaName = htmlspecialchars($presta['prestataire_nom'] ?? 'Prestataire');
    $agree = ($presta['prestataire_statut'] ?? 'agree') === 'agree';
    // "Ordonnances" tab: prescribers write them, pharmacies dispense them (type re-read from the database on page load).
    $ordRole = Ordonnances::canPrescribe($presta['prestataire_type'] ?? '') ? 'prescripteur'
        : (Ordonnances::canDispense($presta['prestataire_type'] ?? '') ? 'pharmacie' : null);
    // "Téléconsultation" tab: clinics and hospitals (Teleconsultations::PROVIDER_TYPES).
    $tlcEnabled = Teleconsultations::canHold($presta['prestataire_type'] ?? '');
    $portalConfig = [
        'typesActe' => TiersPayant::TYPES_ACTE,
        'sousTypes' => TiersPayant::SOUS_TYPES_MATERNITE,
        'tariffPolicy' => TiersPayant::tariffPolicy(db(), prestaOrgId()),
        'agree' => $agree,
        'today' => date('Y-m-d'),
        'factureStatuts' => Invoices::STATUT_LABELS, // "Mes factures": status labels shown to providers
        'terms' => ['selectEntreprise' => 'Sélectionnez au moins ' . term('une_entreprise')], // brand vocabulary (toasts)
        'ordonnances' => [
            'role' => $ordRole, // 'prescripteur' | 'pharmacie' | null (no tab)
            'validiteJours' => Ordonnances::validiteJours(db(), prestaOrgId()),
            'maxLignes' => Ordonnances::MAX_LIGNES,
            'maxQuantite' => Ordonnances::MAX_QUANTITE,
        ],
        'teleconsultations' => [
            'enabled' => $tlcEnabled,
            'durees' => Teleconsultations::DUREES,
            'dureeDefaut' => Teleconsultations::DUREE_DEFAUT,
            'ouvertureAvant' => Teleconsultations::OUVERTURE_AVANT_MIN,
            'maxCompteRendu' => Teleconsultations::MAX_COMPTE_RENDU,
            // Server clock (unix time) and UTC offset of the site's time zone: appointment times are the server's local
            // time, whatever the time zone of the browser.
            'serverTime' => time(),
            'utcOffset' => (int)date('Z'),
        ],
    ];
    $tlcScript = '/js/teleconsultation.js';
    $tlcVersion = @filemtime(basePath('public' . $tlcScript)) ?: 1;
?>
<script>window.TP_CONFIG = <?= json_encode($portalConfig, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;</script>
<div x-data="tiersPayantPortal()" x-init="init()">

<?php if (!$agree): ?>
  <div class="alert alert-warning py-2 px-3 small mb-3">
    <i class="bx bx-error-circle"></i>
    Votre &eacute;tablissement n'est plus agr&eacute;&eacute; (suspendu ou r&eacute;sili&eacute;) : la cr&eacute;ation de prises en charge est d&eacute;sactiv&eacute;e.
    Contactez le gestionnaire.
  </div>
<?php endif; ?>

  <!-- Module tabs. The look is in CSS classes: a string :style replaces the whole style attribute in Alpine 3 (the
       buttons used to lose their padding and borderless look). They wrap on a phone instead of overflowing. -->
  <style>
    .tp-tabs { display:flex; flex-wrap:wrap; gap:0; border-bottom:2px solid #e9ecef; margin-bottom:1.25rem; }
    .tp-tab-btn { padding:0.75rem 1.25rem; background:none; border:none; border-bottom:2px solid transparent; font-size:0.9rem;
                  cursor:pointer; margin-bottom:-2px; color:#888; white-space:nowrap; }
    .tp-tab-btn:hover { color:var(--primary-dark); }
    .tp-tab-btn.active { border-bottom-color:var(--primary); color:var(--primary-dark); font-weight:600; }
    @media (max-width: 576px) { .tp-tab-btn { padding:0.6rem 0.75rem; font-size:0.84rem; } }
  </style>
  <div class="tp-tabs">
    <button type="button" class="tp-tab-btn" :class="module === 'tiers-payant' && 'active'" @click="module = 'tiers-payant'" data-tp-tab="tiers-payant">
      <i class="bx bx-heart"></i> Tiers Payant
    </button>
<?php if ($ordRole !== null): ?>
    <button type="button" class="tp-tab-btn" :class="module === 'ordonnances' && 'active'" @click="openOrdonnances()" data-tp-tab="ordonnances">
      <i class="bx bx-capsule"></i> Ordonnances
    </button>
<?php endif; ?>
<?php if ($tlcEnabled): ?>
    <button type="button" class="tp-tab-btn" :class="module === 'teleconsultations' && 'active'" @click="openTeleconsultations()" data-tp-tab="teleconsultations">
      <i class="bx bx-video"></i> T&eacute;l&eacute;consultation
    </button>
<?php endif; ?>
    <button type="button" class="tp-tab-btn" :class="module === 'facturation' && 'active'" @click="module = 'facturation'; loadFacturation()" data-tp-tab="facturation">
      <i class="bx bx-receipt"></i> Facturation
    </button>
    <button type="button" class="tp-tab-btn" :class="module === 'factures' && 'active'" @click="openFactures()" data-tp-tab="factures">
      <i class="bx bx-wallet"></i> Mes factures
    </button>
  </div>

  <!-- ── Search Section: Tiers Payant, Ordonnances for prescribers (the ordonnance is written for the member found) and
       Téléconsultation (scheduled for the member found) ── -->
  <div class="ik-card mb-4" x-show="module === 'tiers-payant' || (module === 'ordonnances' && ordRole === 'prescripteur') || (module === 'teleconsultations' && tlcEnabled)">
    <div style="display:flex;align-items:center;gap:0.75rem;margin-bottom:1rem;">
      <div style="width:40px;height:40px;background:#e6f9f1;border-radius:8px;display:flex;align-items:center;justify-content:center;">
        <i class="bx bx-search" style="font-size:1.2rem;color:#15803d;"></i>
      </div>
      <div>
        <h5 style="font-weight:600;margin:0;color:#1a3a3a;">Identifiez l'adh&eacute;rent</h5>
        <p style="font-size:0.78rem;color:#888;margin:0;">Recherchez par matricule, nom ou pr&eacute;nom</p>
      </div>
    </div>

    <div style="position:relative;">
      <div style="position:relative;">
        <i class="bx bx-search" style="position:absolute;left:0.75rem;top:50%;transform:translateY(-50%);color:#aaa;font-size:1.1rem;"></i>
        <input type="text"
               class="form-control"
               style="padding-left:2.5rem;border-radius:8px;height:44px;"
               placeholder="Saisissez le matricule ou le nom de l'adh&eacute;rent..."
               x-model="searchQuery"
               @input.debounce.400ms="doSearch()"
               @focus="showDropdown = searchResults.length > 0"
               @keydown.escape="showDropdown = false">
      </div>

      <!-- Search results dropdown -->
      <div x-show="showDropdown && searchResults.length > 0" x-cloak
           @click.outside="showDropdown = false"
           style="position:absolute;top:100%;left:0;right:0;background:#fff;border:1px solid #e0e0e0;border-radius:8px;margin-top:4px;max-height:280px;overflow-y:auto;z-index:100;box-shadow:0 8px 24px rgba(0,0,0,0.12);">
        <template x-for="r in searchResults" :key="r.id">
          <div @click="selectAdherent(r)"
               style="padding:0.75rem 1rem;cursor:pointer;border-bottom:1px solid #f5f5f5;display:flex;align-items:center;gap:0.75rem;transition:background .1s;"
               onmouseover="this.style.background='#f8f9fa'" onmouseout="this.style.background='transparent'">
            <div style="width:36px;height:36px;background:#e6f9f1;border-radius:50%;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
              <i class="bx bx-user" style="color:#15803d;"></i>
            </div>
            <div style="flex:1;min-width:0;">
              <div style="font-weight:600;font-size:0.875rem;color:#1a3a3a;" x-text="r.nom.toUpperCase() + ' ' + r.prenom"></div>
              <div style="font-size:0.75rem;color:#888;">
                <span x-text="r.matricule" style="font-weight:600;"></span>
                <span> &bull; </span>
                <span x-text="r.entreprise_nom || '—'"></span>
              </div>
            </div>
          </div>
        </template>
      </div>

      <!-- No results -->
      <div x-show="showDropdown && searchResults.length === 0 && searchQuery.length >= 2 && !searching" x-cloak
           style="position:absolute;top:100%;left:0;right:0;background:#fff;border:1px solid #e0e0e0;border-radius:8px;margin-top:4px;padding:1.5rem;text-align:center;color:#888;box-shadow:0 8px 24px rgba(0,0,0,0.12);">
        <i class="bx bx-search-alt" style="font-size:1.5rem;color:#ddd;display:block;margin-bottom:0.5rem;"></i>
        Aucun adh&eacute;rent trouv&eacute;
      </div>
    </div>
  </div>

  <!-- ══════ Module: Tiers Payant ══════ -->
  <div x-show="module === 'tiers-payant'">

  <!-- ── Selected Adherent Section ── -->
  <template x-if="selectedAdherent">
    <div>
      <!-- Adherent Info + Coverage Row -->
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem;margin-bottom:1rem;">

        <!-- Adherent Info Card -->
        <div class="ik-card">
          <div style="display:flex;align-items:center;gap:0.75rem;margin-bottom:1rem;">
            <div style="width:48px;height:48px;background:linear-gradient(135deg, #1a3a3a, #2d5454);border-radius:50%;display:flex;align-items:center;justify-content:center;">
              <i class="bx bx-user" style="font-size:1.3rem;color:#fff;"></i>
            </div>
            <div>
              <div style="font-weight:700;font-size:1rem;color:#1a3a3a;" x-text="selectedAdherent.nom.toUpperCase() + ' ' + selectedAdherent.prenom"></div>
              <div style="font-size:0.78rem;color:#888;">Adh&eacute;rent</div>
            </div>
          </div>

          <div style="display:grid;grid-template-columns:auto 1fr;gap:0.25rem 1rem;font-size:0.85rem;">
            <span style="color:#888;">Matricule:</span>
            <span style="font-weight:600;color:#1a3a3a;" x-text="selectedAdherent.matricule"></span>

            <span style="color:#888;"><?= e(term('entreprise')) ?>:</span>
            <span x-text="selectedAdherent.entreprise_nom || '—'"></span>

            <span style="color:#888;">Cat&eacute;gorie:</span>
            <span x-text="formatCategorie(selectedAdherent.categorie)"></span>

            <span style="color:#888;">Statut:</span>
            <span>
              <span class="badge-status badge-actif" x-text="selectedAdherent.statut === 'actif' ? 'Actif' : selectedAdherent.statut"></span>
            </span>
          </div>
<?php if ($ordRole === 'prescripteur'): ?>
          <button type="button" class="btn btn-outline-primary btn-sm mt-3" @click="openOrdonnances()" data-tp="rediger-ordonnance">
            <i class="bx bx-capsule"></i> R&eacute;diger une ordonnance
          </button>
<?php endif; ?>
<?php if ($tlcEnabled): ?>
          <button type="button" class="btn btn-outline-primary btn-sm mt-3" @click="planTeleconsultation()" data-tp="planifier-tlc">
            <i class="bx bx-video"></i> Planifier une t&eacute;l&eacute;consultation
          </button>
<?php endif; ?>
        </div>

        <!-- Coverage Card -->
        <div class="ik-card">
          <h6 style="font-weight:600;color:#1a3a3a;margin-bottom:1rem;">
            <i class="bx bx-shield-quarter" style="color:#2dd4a8;margin-right:0.3rem;"></i>
            Couverture
          </h6>

          <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:0.75rem;margin-bottom:1rem;">
            <div style="text-align:center;padding:0.75rem;background:#f8f9fa;border-radius:8px;">
              <div style="font-size:0.72rem;color:#888;margin-bottom:0.25rem;">Plafond annuel</div>
              <div style="font-weight:700;font-size:0.95rem;color:#1a3a3a;" x-text="fmtMoney(coverage.plafond)"></div>
            </div>
            <div style="text-align:center;padding:0.75rem;background:#fff3e0;border-radius:8px;">
              <div style="font-size:0.72rem;color:#888;margin-bottom:0.25rem;">Consomm&eacute;</div>
              <div style="font-weight:700;font-size:0.95rem;color:#e65100;" x-text="fmtMoney(coverage.consomme)"></div>
            </div>
            <div style="text-align:center;padding:0.75rem;background:#e6f9f1;border-radius:8px;">
              <div style="font-size:0.72rem;color:#888;margin-bottom:0.25rem;">Disponible</div>
              <div style="font-weight:700;font-size:0.95rem;color:#15803d;" x-text="fmtMoney(coverage.disponible)"></div>
            </div>
          </div>

          <!-- Progress bar -->
          <div style="margin-bottom:0.5rem;">
            <div style="display:flex;justify-content:space-between;font-size:0.75rem;color:#888;margin-bottom:0.25rem;">
              <span>Consommation</span>
              <span x-text="coveragePercent + '%'"></span>
            </div>
            <div style="background:#e9ecef;border-radius:20px;height:8px;overflow:hidden;">
              <div style="height:100%;border-radius:20px;transition:width .5s ease;"
                   :style="{ width: coveragePercent + '%', background: coveragePercent > 80 ? '#dc3545' : coveragePercent > 50 ? '#ffc107' : '#2dd4a8' }">
              </div>
            </div>
          </div>

          <div style="font-size:0.78rem;color:#888;">
            Taux de couverture: <strong style="color:#1a3a3a;" x-text="coverage.taux + '%'"></strong>
            <template x-if="coverage.contrat">
              <span> &middot; Contrat <strong x-text="coverage.contrat.numero"></strong> (<span x-text="coverage.contrat.formule"></span>)</span>
            </template>
          </div>
          <template x-for="alerte in (coverage.alertes || [])" :key="alerte">
            <div style="margin-top:0.5rem;padding:0.5rem 0.75rem;background:#fff3e0;color:#9a5b00;border-radius:8px;font-size:0.8rem;">
              <i class="bx bx-error-circle"></i> <span x-text="alerte"></span>
            </div>
          </template>
        </div>
      </div>

      <!-- ── PEC Creation Form ── -->
      <div class="ik-card mb-4">
        <div style="display:flex;align-items:center;gap:0.75rem;margin-bottom:1.25rem;">
          <div style="width:40px;height:40px;background:#e3f2fd;border-radius:8px;display:flex;align-items:center;justify-content:center;">
            <i class="bx bx-file-blank" style="font-size:1.2rem;color:#1565c0;"></i>
          </div>
          <div>
            <h5 style="font-weight:600;margin:0;color:#1a3a3a;">Nouvelle prise en charge</h5>
            <p style="font-size:0.78rem;color:#888;margin:0;">Cr&eacute;er une demande de prise en charge pour cet adh&eacute;rent</p>
          </div>
        </div>

        <form @submit.prevent="submitPec()">
          <div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem;">
            <!-- Type d'acte -->
            <div class="mb-3">
              <label class="form-label">Type d'acte</label>
              <select class="form-select" x-model="pecForm.type_acte" required @change="onTypeChange()">
                <option value="consultation">Consultation</option>
                <option value="hospitalisation">Hospitalisation</option>
                <option value="pharmacie">Pharmacie</option>
                <option value="analyse">Analyse</option>
                <option value="imagerie">Imagerie</option>
                <option value="chirurgie">Chirurgie</option>
                <option value="dentaire">Dentaire</option>
                <option value="optique">Optique</option>
                <option value="maternite">Maternit&eacute;</option>
                <option value="autre">Autre</option>
              </select>
            </div>

            <!-- Acte (nomenclature of the organization: choosing one prefills the amount with its tariff, still editable;
                 "Autre (hors nomenclature)" = free entry, the only choice while the catalogue is empty) -->
            <div class="mb-3">
              <label class="form-label">Acte</label>
              <input type="text" class="form-control form-control-sm mb-1" placeholder="Filtrer les actes (code ou libell&eacute;)..."
                     x-model="acteFilter" x-show="actes.length > 15" x-cloak>
              <select class="form-select" x-model="pecForm.acte_id" @change="onActeChange()" :disabled="actesLoading">
                <option value="">Autre (hors nomenclature)</option>
                <template x-for="a in actesVisibles" :key="a.id">
                  <option :value="String(a.id)" x-text="acteOption(a)" :selected="String(a.id) === String(pecForm.acte_id)"></option>
                </template>
              </select>
              <div style="font-size:0.72rem;color:#888;margin-top:0.25rem;" x-show="!actesLoading && actes.length === 0" x-cloak>
                Aucun acte de ce type dans la nomenclature : choisissez &laquo; Autre &raquo; et saisissez le montant.
              </div>
            </div>

            <!-- Sous-type (maternité, online-contract members: delivery and pre/post-natal care are separate lines) -->
            <div class="mb-3" x-show="pecForm.type_acte === 'maternite' && coverage.contrat" x-cloak>
              <label class="form-label">Sous-type</label>
              <select class="form-select" x-model="pecForm.sous_type_acte" @change="onSousTypeChange()">
                <option value="maternite_simple">Accouchement simple</option>
                <option value="maternite_multiple">Accouchement multiple</option>
                <option value="maternite_chirurgicale">Accouchement chirurgical</option>
                <option value="maternite_suivi">Suivi pr&eacute;/post-natal</option>
              </select>
            </div>

            <!-- Date des soins -->
            <div class="mb-3">
              <label class="form-label">Date des soins</label>
              <input type="date" class="form-control" x-model="pecForm.date_soins" required :max="today" @change="schedulePreview()">
            </div>

            <!-- Motif -->
            <div class="mb-3">
              <label class="form-label">Motif</label>
              <input type="text" class="form-control" x-model="pecForm.motif" placeholder="Motif de la consultation" @change="schedulePreview()">
            </div>

            <!-- Montant total -->
            <div class="mb-3">
              <label class="form-label">Montant total (FCFA)</label>
              <input type="number" class="form-control" x-model.number="pecForm.montant_total" min="1" required placeholder="0" @input="schedulePreview()">
              <div style="font-size:0.72rem;color:#888;margin-top:0.25rem;" x-show="acteChoisi && acteChoisi.montant > 0" x-cloak
                   x-text="acteChoisi ? 'Tarif de la nomenclature : ' + fmtMoney(acteChoisi.montant) : ''"></div>
            </div>
          </div>

          <!-- Amount above the act's tariff (policy TP_DEPASSEMENT_TARIF: flagged by default) -->
          <div x-show="tarifDepasse" x-cloak class="alert alert-warning py-2 px-3 small mb-3">
            <i class="bx bx-error-circle"></i> <span x-text="tarifMessage"></span>
          </div>

          <!-- Exact preview (GET /api/tiers-payant/lookup: same computation as the creation) -->
          <div x-show="pecForm.montant_total > 0" x-cloak
               style="background:#f8f9fa;border-radius:8px;padding:0.75rem 1rem;margin-bottom:1rem;font-size:0.85rem;">
            <div style="display:flex;gap:1.5rem;flex-wrap:wrap;align-items:center;">
              <div>
                <span style="color:#888;">Taux :</span>
                <strong style="color:#1a3a3a;" x-text="(preview ? preview.taux : coverage.taux) + ' %'"></strong>
              </div>
              <div>
                <span style="color:#888;">Part <?= e(term('payeur')) ?> (<?= htmlspecialchars($presta['prestataire_nom'] ?? '') ?>):</span>
                <strong style="color:#1565c0;" x-text="fmtMoney(preview ? preview.part_ipm : Math.round(pecForm.montant_total * coverage.taux / 100))"></strong>
              </div>
              <div>
                <span style="color:#888;">Part adh&eacute;rent:</span>
                <strong style="color:#e65100;" x-text="fmtMoney(preview ? preview.part_adherent : pecForm.montant_total - Math.round(pecForm.montant_total * coverage.taux / 100))"></strong>
              </div>
              <span x-show="previewLoading" x-cloak style="color:#888;"><i class="bx bx-loader-alt bx-spin"></i></span>
              <span x-show="!preview && !previewLoading && !previewError" x-cloak style="color:#888;font-size:0.75rem;">(estimation)</span>
            </div>
            <template x-for="(alerte, i) in (preview ? preview.alertes : [])" :key="i">
              <div style="margin-top:0.5rem;padding:0.4rem 0.7rem;background:#fff3e0;color:#9a5b00;border-radius:6px;font-size:0.8rem;">
                <i class="bx bx-error-circle"></i> <span x-text="alerte"></span>
              </div>
            </template>
            <div x-show="previewError" x-cloak style="margin-top:0.5rem;color:#c62828;font-size:0.8rem;" x-text="previewError"></div>
          </div>

          <div x-show="pecError" x-cloak class="alert alert-danger py-2 px-3 small mb-3" x-text="pecError"></div>
          <div x-show="pecSuccess" x-cloak class="alert alert-success py-2 px-3 small mb-3" x-text="pecSuccess"></div>

          <button type="submit" class="btn btn-primary" :disabled="pecLoading || !config.agree" style="padding:0.5rem 2rem;">
            <span x-show="!pecLoading"><i class="bx bx-check"></i> Cr&eacute;er la prise en charge</span>
            <span x-show="pecLoading"><i class="bx bx-loader-alt bx-spin"></i> Cr&eacute;ation...</span>
          </button>
        </form>
      </div>

      <!-- ── Historique des PEC ── -->
      <div class="ik-card" x-show="historique.length > 0" x-cloak>
        <h6 style="font-weight:600;color:#1a3a3a;margin-bottom:1rem;">
          <i class="bx bx-history" style="color:#7b1fa2;margin-right:0.3rem;"></i>
          Historique des prises en charge
        </h6>

        <table class="ik-table">
          <thead>
            <tr>
              <th>N&deg;</th>
              <th>Date soins</th>
              <th>Type acte</th>
              <th>Montant</th>
              <th><?= e(term('part_payeur')) ?></th>
              <th>Part Adh.</th>
              <th>Statut</th>
            </tr>
          </thead>
          <tbody>
            <template x-for="h in historique" :key="h.id">
              <tr>
                <td style="font-weight:600;font-size:0.8rem;" x-text="h.numero"></td>
                <td x-text="fmtDate(h.date_soins)"></td>
                <td>
                  <span class="badge-type badge-clinique" x-text="formatTypeActe(h.type_acte)"></span>
                  <template x-if="acteText(h)"><div style="font-size:0.72rem;color:#666;margin-top:0.2rem;" x-text="acteText(h)"></div></template>
                  <template x-if="h.ordonnance_numero"><div style="font-size:0.72rem;color:#666;margin-top:0.2rem;" x-text="'Ordonnance ' + h.ordonnance_numero"></div></template>
                </td>
                <td x-text="fmtMoney(h.montant_total)"></td>
                <td x-text="fmtMoney(h.part_ipm)"></td>
                <td x-text="fmtMoney(h.part_adherent)"></td>
                <td>
                  <span class="badge-status" :class="'badge-' + h.statut" x-text="formatStatut(h.statut)"></span>
                </td>
              </tr>
            </template>
          </tbody>
        </table>
      </div>

    </div>
  </template>

  <!-- ── Empty State (no adherent selected) ── -->
  <div x-show="!selectedAdherent && !searching" x-cloak class="text-center" style="padding:4rem 1rem;color:#999;">
    <i class="bx bx-search-alt-2" style="font-size:4rem;color:#ddd;display:block;margin-bottom:1rem;"></i>
    <h5 style="color:#888;font-weight:600;">Recherchez un adh&eacute;rent</h5>
    <p style="font-size:0.85rem;">Utilisez la barre de recherche ci-dessus pour identifier un adh&eacute;rent et cr&eacute;er une prise en charge.</p>
  </div>

  </div><!-- /module tiers-payant -->

<?php if ($ordRole !== null): ?>
  <!-- ══════ Module: Ordonnances ══════
       Prescribers (Ordonnances::PRESCRIBER_TYPES): write an ordonnance for the member found above (catalogue medication via
       GET /api/tiers-payant/medicaments, or free text) → numero ORD-XXXXXX, printed for the patient; list, print, cancel.
       Pharmacies: type the numero (GET /api/tiers-payant/ordonnances/lookup), dispense quantities ≤ what is left at a
       unit price → one prise en charge (POST …/ordonnances/{id}/delivrer) whose receipt opens. -->
  <div x-show="module === 'ordonnances'" x-cloak id="tp-ordonnances">
    <style>
      .tp-med-dropdown { position:absolute; top:100%; left:0; right:0; background:#fff; border:1px solid #e0e0e0; border-radius:8px; margin-top:4px;
                         max-height:300px; overflow-y:auto; z-index:100; box-shadow:0 8px 24px rgba(0,0,0,0.12); }
      .tp-med-item { display:block; width:100%; text-align:left; background:none; border:none; border-bottom:1px solid #f5f5f5; padding:0.6rem 0.9rem; cursor:pointer; }
      .tp-med-item:hover, .tp-med-item:focus { background:#f8f9fa; outline:none; }
      .tp-med-name { display:block; font-weight:600; font-size:0.85rem; color:#1a3a3a; }
      .tp-med-sub { display:block; font-size:0.74rem; color:#888; }
      .tp-med-free { color:var(--primary-dark); font-size:0.82rem; }
      .tp-med-hint { padding:0.6rem 0.9rem; font-size:0.8rem; color:#888; }
      #tp-ordonnances .tp-ord-table th, #tp-ordonnances .tp-ord-table td { vertical-align:top; padding-left:0.6rem; padding-right:0.6rem; }
      #tp-ordonnances .tp-ord-table input { min-width:70px; }
      .tp-ord-numero { font-family:'Courier New',monospace; font-size:1.1rem; letter-spacing:2px; text-transform:uppercase; max-width:220px; }
      .tp-ord-num { font-family:'Courier New',monospace; font-weight:700; letter-spacing:1px; color:#1a3a3a; white-space:nowrap; }
      .tp-flag { font-size:0.72rem; color:#9a5b00; margin-top:0.2rem; }
      .tp-ord-chip { border:1px solid #dfe3e6; background:#fff; color:#555; border-radius:999px; padding:0.2rem 0.7rem; font-size:0.78rem; cursor:pointer; }
      .tp-ord-chip.active { background:var(--primary-dark); border-color:var(--primary-dark); color:#fff; }
    </style>

<?php if ($ordRole === 'prescripteur'): ?>
    <!-- ── New ordonnance for the selected member ── -->
    <template x-if="!selectedAdherent">
      <div class="ik-card mb-4 text-center" style="padding:2rem 1rem;color:#888;" data-tp="ordonnance-sans-adherent">
        <i class="bx bx-capsule" style="font-size:2.5rem;color:#ddd;display:block;margin-bottom:0.5rem;"></i>
        <p style="margin:0;font-size:0.85rem;">Recherchez l'adh&eacute;rent ci-dessus pour lui r&eacute;diger une ordonnance.</p>
      </div>
    </template>
    <template x-if="selectedAdherent">
      <div class="ik-card mb-4" data-tp="ordonnance-form">
        <div style="display:flex;align-items:center;gap:0.75rem;margin-bottom:1rem;flex-wrap:wrap;">
          <div style="width:40px;height:40px;background:#e8f5e9;border-radius:8px;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
            <i class="bx bx-capsule" style="font-size:1.2rem;color:#2e7d32;"></i>
          </div>
          <div style="flex:1;min-width:200px;">
            <h5 style="font-weight:600;margin:0;color:#1a3a3a;">Nouvelle ordonnance</h5>
            <p style="font-size:0.78rem;color:#888;margin:0;">
              Pour <strong x-text="selectedAdherent.nom.toUpperCase() + ' ' + selectedAdherent.prenom"></strong>
              (<span x-text="selectedAdherent.matricule"></span>) &middot; valable <span x-text="config.ordonnances.validiteJours"></span> jours
            </p>
          </div>
          <span x-show="ordForm.teleconsultation_id" x-cloak class="badge-status badge-reglee"><i class="bx bx-video"></i> Suite &agrave; la t&eacute;l&eacute;consultation</span>
        </div>

        <form @submit.prevent="submitOrdonnance()">
          <!-- Medication: catalogue autocomplete, or free text -->
          <label class="form-label">M&eacute;dicaments</label>
          <div style="position:relative;" class="mb-2" @click.outside="medDropdown = false">
            <i class="bx bx-search" style="position:absolute;left:0.75rem;top:50%;transform:translateY(-50%);color:#aaa;"></i>
            <input type="text" class="form-control" style="padding-left:2.3rem;" maxlength="255" autocomplete="off"
                   placeholder="Ajouter un m&eacute;dicament : nom, DCI ou code (2 lettres au moins)..."
                   x-model="medQuery" @input.debounce.300ms="searchMedicaments()" @focus="medDropdown = medQuery.trim().length >= 2"
                   @keydown.escape="medDropdown = false" @keydown.enter.prevent="addFirstMedicament()" data-tp="med-search">
            <div x-show="medDropdown && medQuery.trim().length >= 2" x-cloak class="tp-med-dropdown">
              <template x-for="m in medResults" :key="m.id">
                <button type="button" class="tp-med-item" @click="addMedicament(m)">
                  <span class="tp-med-name" x-text="m.libelle"></span>
                  <span class="tp-med-sub" x-text="[m.code, m.dci, m.prix > 0 ? fmtMoney(m.prix) : ''].filter(Boolean).join(' · ')"></span>
                </button>
              </template>
              <div x-show="medSearching" class="tp-med-hint"><i class="bx bx-loader-alt bx-spin"></i> Recherche...</div>
              <div x-show="!medSearching && medResults.length === 0" class="tp-med-hint">Aucun m&eacute;dicament du catalogue ne correspond.</div>
              <button type="button" class="tp-med-item tp-med-free" @click="addFreeText()">
                <i class="bx bx-edit"></i> Ajouter &laquo;&nbsp;<span x-text="medQuery.trim()"></span>&nbsp;&raquo; (hors catalogue)
              </button>
            </div>
          </div>

          <template x-if="ordForm.lignes.length === 0">
            <div style="background:#f8f9fa;border-radius:8px;padding:0.9rem 1rem;font-size:0.8rem;color:#888;margin-bottom:1rem;">
              Aucun m&eacute;dicament pour l'instant. Cherchez-le dans le catalogue ou saisissez son nom puis choisissez &laquo;&nbsp;hors catalogue&nbsp;&raquo;.
            </div>
          </template>
          <template x-if="ordForm.lignes.length > 0">
            <div style="overflow-x:auto;margin-bottom:1rem;">
              <table class="ik-table tp-ord-table" style="margin:0;">
                <thead><tr><th>M&eacute;dicament</th><th>Posologie</th><th style="width:100px;">Quantit&eacute;</th><th style="width:40px;"></th></tr></thead>
                <tbody>
                  <template x-for="(l, i) in ordForm.lignes" :key="l.key">
                    <tr>
                      <td style="min-width:180px;">
                        <div class="row-name" x-text="l.libelle"></div>
                        <div class="row-sub" x-text="l.medicament_id ? l.code + (l.prix > 0 ? ' · ' + fmtMoney(l.prix) : '') : 'Hors catalogue'"></div>
                      </td>
                      <td style="min-width:200px;"><input type="text" class="form-control form-control-sm" x-model="l.posologie" maxlength="255" placeholder="ex. 1 comprim&eacute; matin et soir pendant 5 jours"></td>
                      <td><input type="number" class="form-control form-control-sm" x-model.number="l.quantite" min="1" :max="config.ordonnances.maxQuantite" step="1" required></td>
                      <td><button type="button" class="action-btn delete" title="Retirer" @click="removeLigne(i)"><i class="bx bx-trash"></i></button></td>
                    </tr>
                  </template>
                </tbody>
              </table>
            </div>
          </template>

          <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(220px, 1fr));gap:1rem;">
            <div class="mb-3">
              <label class="form-label">M&eacute;decin prescripteur <span style="color:#888;font-weight:400;">(facultatif)</span></label>
              <input type="text" class="form-control" x-model="ordForm.prescripteur_nom" maxlength="255" placeholder="Dr ...">
            </div>
            <div class="mb-3">
              <label class="form-label">Observations <span style="color:#888;font-weight:400;">(facultatif, imprim&eacute;es)</span></label>
              <textarea class="form-control" rows="1" x-model="ordForm.observations" maxlength="2000" placeholder="ex. ne pas substituer"></textarea>
            </div>
          </div>

          <div x-show="ordFormError" x-cloak class="alert alert-danger py-2 px-3 small mb-3" x-text="ordFormError"></div>
          <template x-if="ordLast">
            <div class="alert alert-success py-2 px-3 small mb-3" data-tp="ordonnance-creee" style="display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap;">
              <span style="flex:1;min-width:200px;">
                Ordonnance <strong class="tp-ord-num" x-text="ordLast.numero"></strong> cr&eacute;&eacute;e, valable jusqu'au <span x-text="fmtDay(ordLast.date_expiration)"></span>.
                Remettez-la au patient : la pharmacie la retrouve avec ce num&eacute;ro.
              </span>
              <button type="button" class="btn btn-success btn-sm" @click="printOrdonnance(ordLast)"><i class="bx bx-printer"></i> Imprimer</button>
            </div>
          </template>

          <button type="submit" class="btn btn-primary" :disabled="ordSubmitting || !config.agree || ordForm.lignes.length === 0" style="padding:0.5rem 2rem;">
            <span x-show="!ordSubmitting"><i class="bx bx-check"></i> Cr&eacute;er l'ordonnance</span>
            <span x-show="ordSubmitting"><i class="bx bx-loader-alt bx-spin"></i> Cr&eacute;ation...</span>
          </button>
        </form>
      </div>
    </template>

    <!-- ── The ordonnances this provider wrote ── -->
    <div class="ik-card" data-tp="mes-ordonnances">
      <div style="display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap;margin-bottom:0.75rem;">
        <h6 style="font-weight:600;color:#1a3a3a;margin:0;flex:1;min-width:160px;"><i class="bx bx-list-ul" style="color:#2e7d32;"></i> Mes ordonnances</h6>
        <template x-if="selectedAdherent">
          <span style="display:flex;gap:0.35rem;">
            <button type="button" class="tp-ord-chip" :class="ordScope === 'adherent' && 'active'" @click="ordScope = 'adherent'">Cet adh&eacute;rent</button>
            <button type="button" class="tp-ord-chip" :class="ordScope === 'toutes' && 'active'" @click="ordScope = 'toutes'">Toutes</button>
          </span>
        </template>
        <input type="text" class="form-control form-control-sm" style="max-width:220px;" placeholder="N&deg;, nom ou matricule..." x-model="ordSearch">
        <button type="button" class="btn btn-outline-primary btn-sm" @click="loadOrdonnances(true)" :disabled="ordLoading"><i class="bx bx-refresh" :class="ordLoading && 'bx-spin'"></i></button>
      </div>
      <template x-if="ordListError">
        <div class="alert alert-danger py-2 px-3 small" x-text="ordListError"></div>
      </template>
      <template x-if="ordLoading && !ordLoaded">
        <div style="text-align:center;padding:1.5rem;color:#888;"><i class="bx bx-loader-alt bx-spin" style="font-size:1.5rem;"></i></div>
      </template>
      <template x-if="ordLoaded && ordonnancesVisibles.length === 0">
        <div style="text-align:center;padding:1.5rem;color:#888;font-size:0.85rem;">Aucune ordonnance.</div>
      </template>
      <template x-if="ordLoaded && ordonnancesVisibles.length > 0">
        <div style="overflow-x:auto;">
          <table class="ik-table tp-ord-table" style="margin:0;">
            <thead><tr><th>N&deg;</th><th>Adh&eacute;rent</th><th>M&eacute;dicaments</th><th>Statut</th><th style="width:80px;"></th></tr></thead>
            <tbody>
              <template x-for="o in ordonnancesVisibles" :key="o.id">
                <tr>
                  <td>
                    <div class="tp-ord-num" x-text="o.numero"></div>
                    <div class="row-sub" x-text="'Le ' + fmtDay(o.date_prescription)"></div>
                  </td>
                  <td>
                    <div class="row-name" x-text="(o.adherent.nom || '').toUpperCase() + ' ' + (o.adherent.prenom || '')"></div>
                    <div class="row-sub" x-text="o.adherent.matricule"></div>
                  </td>
                  <td style="white-space:normal;min-width:180px;">
                    <template x-for="l in o.lignes" :key="l.id">
                      <div style="font-size:0.78rem;"><span x-text="l.libelle"></span> <span class="row-sub" x-text="'× ' + l.quantite_prescrite + (l.quantite_delivree ? ' (délivré ' + l.quantite_delivree + ')' : '')"></span></div>
                    </template>
                  </td>
                  <td>
                    <span class="badge-status" :class="o.badge" x-text="o.statut_label"></span>
                    <div class="row-sub" x-show="o.statut_affiche === 'emise' || o.statut_affiche === 'partiellement_delivree'" x-text="'Jusqu\'au ' + fmtDay(o.date_expiration)"></div>
                  </td>
                  <td style="white-space:nowrap;">
                    <button type="button" class="action-btn" title="Imprimer" @click="printOrdonnance(o)"><i class="bx bx-printer"></i></button>
                    <button type="button" class="action-btn delete" title="Annuler l'ordonnance" x-show="o.annulable" @click="cancelOrdonnance(o)"><i class="bx bx-x-circle"></i></button>
                  </td>
                </tr>
              </template>
            </tbody>
          </table>
        </div>
      </template>
    </div>
<?php else: ?>
    <!-- ── Pharmacy: dispense an ordonnance by its numero ── -->
    <div class="ik-card mb-4" data-tp="delivrer">
      <div style="display:flex;align-items:center;gap:0.75rem;margin-bottom:1rem;">
        <div style="width:40px;height:40px;background:#e8f5e9;border-radius:8px;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
          <i class="bx bx-capsule" style="font-size:1.2rem;color:#2e7d32;"></i>
        </div>
        <div>
          <h5 style="font-weight:600;margin:0;color:#1a3a3a;">D&eacute;livrer une ordonnance</h5>
          <p style="font-size:0.78rem;color:#888;margin:0;">Saisissez le num&eacute;ro imprim&eacute; sur l'ordonnance du patient (ORD-&hellip;)</p>
        </div>
      </div>
      <form @submit.prevent="lookupOrdonnance()" style="display:flex;gap:0.5rem;flex-wrap:wrap;align-items:center;">
        <input type="text" class="form-control tp-ord-numero" x-model="delivNumero" placeholder="ORD-XXXXXX" maxlength="20"
               autocomplete="off" autocapitalize="characters" spellcheck="false" aria-label="Num&eacute;ro d'ordonnance" data-tp="ord-numero">
        <button type="submit" class="btn btn-primary" :disabled="delivLoading || !delivNumero.trim()">
          <span x-show="!delivLoading"><i class="bx bx-search"></i> Rechercher</span>
          <span x-show="delivLoading"><i class="bx bx-loader-alt bx-spin"></i></span>
        </button>
      </form>
      <div x-show="delivError" x-cloak class="alert alert-danger py-2 px-3 small mt-3 mb-0" x-text="delivError" data-tp="deliv-error"></div>
      <template x-if="delivDone">
        <div class="alert alert-success py-2 px-3 small mt-3 mb-0" data-tp="deliv-done" style="display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap;">
          <span style="flex:1;min-width:200px;">
            D&eacute;livrance enregistr&eacute;e : prise en charge <strong x-text="delivDone.pec.numero"></strong>
            (<span x-text="fmtMoney(delivDone.pec.montant_total)"></span>, part <?= e(term('payeur')) ?> <span x-text="fmtMoney(delivDone.pec.part_ipm)"></span>)
            &middot; ordonnance <span x-text="delivDone.ordonnance.statut_label.toLowerCase()"></span>.
          </span>
          <a class="btn btn-success btn-sm" :href="delivDone.receipt_url" target="_blank" rel="noopener"><i class="bx bx-printer"></i> Bon de prise en charge</a>
        </div>
      </template>
    </div>

    <template x-if="deliv">
      <div class="ik-card mb-4" data-tp="deliv-ordonnance">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:0.75rem;flex-wrap:wrap;margin-bottom:0.75rem;">
          <div>
            <div class="tp-ord-num" style="font-size:1.25rem;" x-text="deliv.numero"></div>
            <div class="row-sub" style="font-size:0.78rem;color:#888;"
                 x-text="'Prescrite le ' + fmtDay(deliv.date_prescription) + ' par ' + (deliv.prescripteur.etablissement || '—') + (deliv.prescripteur.medecin ? ' (' + deliv.prescripteur.medecin + ')' : '') + ' · valable jusqu\'au ' + fmtDay(deliv.date_expiration)"></div>
          </div>
          <span class="badge-status" :class="deliv.badge" x-text="deliv.statut_label"></span>
        </div>
        <div style="background:#f8f9fa;border-radius:8px;padding:0.6rem 0.9rem;font-size:0.85rem;margin-bottom:1rem;">
          <i class="bx bx-user" style="color:#15803d;"></i>
          <strong x-text="(deliv.adherent.nom || '').toUpperCase() + ' ' + (deliv.adherent.prenom || '')"></strong>
          &middot; <span x-text="deliv.adherent.matricule"></span>
          <span x-show="deliv.adherent.entreprise_nom" x-text="' · ' + deliv.adherent.entreprise_nom"></span>
          <div class="row-sub" style="font-size:0.75rem;color:#888;margin-top:0.2rem;">V&eacute;rifiez l'identit&eacute; du patient (carte d'adh&eacute;rent) avant de d&eacute;livrer.</div>
        </div>

        <div style="overflow-x:auto;margin-bottom:1rem;">
          <table class="ik-table tp-ord-table" style="margin:0;">
            <thead><tr>
              <th>M&eacute;dicament</th><th style="text-align:center;">Reste</th><th style="width:100px;">&Agrave; d&eacute;livrer</th>
              <th style="width:130px;">Prix unitaire (F)</th><th style="text-align:right;">Total</th>
            </tr></thead>
            <tbody>
              <template x-for="l in deliv.lignes" :key="l.id">
                <tr :style="{ opacity: l.reste > 0 ? 1 : 0.55 }">
                  <td style="min-width:200px;white-space:normal;">
                    <div class="row-name" x-text="l.libelle"></div>
                    <div class="row-sub" x-show="l.posologie" x-text="l.posologie"></div>
                    <div class="row-sub" x-text="'Prescrit ' + l.quantite_prescrite + (l.quantite_delivree ? ' · déjà délivré ' + l.quantite_delivree : '')
                      + (l.prix_reference ? ' · prix catalogue ' + fmtMoney(l.prix_reference) : ' · hors catalogue')"></div>
                    <template x-if="lineFlag(l)"><div class="tp-flag"><i class="bx bx-error-circle"></i> <span x-text="lineFlag(l)"></span></div></template>
                  </td>
                  <td style="text-align:center;font-weight:600;" x-text="l.reste"></td>
                  <td><input type="number" class="form-control form-control-sm" min="0" :max="l.reste" step="1" x-model="delivLignes[l.id].quantite"
                             :disabled="l.reste === 0" @input="scheduleDelivPreview()"></td>
                  <td><input type="number" class="form-control form-control-sm" min="1" step="1" x-model="delivLignes[l.id].prix"
                             :placeholder="l.prix_reference ? '' : 'À saisir'" :disabled="l.reste === 0" @input="scheduleDelivPreview()"></td>
                  <td style="text-align:right;white-space:nowrap;font-weight:600;" x-text="fmtMoney(lineTotal(l))"></td>
                </tr>
              </template>
            </tbody>
          </table>
        </div>
        <template x-if="deliv.observations">
          <div style="font-size:0.8rem;color:#555;margin-bottom:0.75rem;white-space:pre-wrap;"><strong>Observations du prescripteur :</strong> <span x-text="deliv.observations"></span></div>
        </template>

        <!-- Shares of the prise en charge (GET /api/tiers-payant/lookup, type pharmacie: same computation as the creation) -->
        <div style="background:#f8f9fa;border-radius:8px;padding:0.75rem 1rem;margin-bottom:1rem;font-size:0.85rem;">
          <div style="display:flex;gap:1.5rem;flex-wrap:wrap;align-items:center;">
            <div><span style="color:#888;">Montant :</span> <strong x-text="fmtMoney(delivTotal)"></strong></div>
            <template x-if="delivPreview">
              <div style="display:flex;gap:1.5rem;flex-wrap:wrap;">
                <div><span style="color:#888;">Taux :</span> <strong x-text="delivPreview.taux + ' %'"></strong></div>
                <div><span style="color:#888;">Part <?= e(term('payeur')) ?> :</span> <strong style="color:#1565c0;" x-text="fmtMoney(delivPreview.part_ipm)"></strong></div>
                <div><span style="color:#888;">Part adh&eacute;rent :</span> <strong style="color:#e65100;" x-text="fmtMoney(delivPreview.part_adherent)"></strong></div>
              </div>
            </template>
            <span x-show="delivPreviewLoading" x-cloak style="color:#888;"><i class="bx bx-loader-alt bx-spin"></i></span>
          </div>
          <template x-for="(alerte, i) in (delivPreview ? delivPreview.alertes : [])" :key="i">
            <div style="margin-top:0.5rem;padding:0.4rem 0.7rem;background:#fff3e0;color:#9a5b00;border-radius:6px;font-size:0.8rem;">
              <i class="bx bx-error-circle"></i> <span x-text="alerte"></span>
            </div>
          </template>
          <div x-show="delivPreviewError" x-cloak style="margin-top:0.5rem;color:#c62828;font-size:0.8rem;" x-text="delivPreviewError"></div>
        </div>

        <div x-show="delivInvalid" x-cloak class="row-sub mb-2" style="color:#c62828;font-size:0.8rem;" x-text="delivInvalid"></div>
        <div x-show="delivSubmitError" x-cloak class="alert alert-danger py-2 px-3 small mb-3" style="display:flex;gap:0.75rem;align-items:center;flex-wrap:wrap;">
          <span style="flex:1;" x-text="delivSubmitError"></span>
          <button type="button" class="btn btn-sm btn-outline-danger" @click="lookupOrdonnance(true)">Recharger l'ordonnance</button>
        </div>
        <button type="button" class="btn btn-primary" @click="submitDelivrance()" :disabled="delivSubmitting || !config.agree || !!delivInvalid" style="padding:0.5rem 2rem;">
          <span x-show="!delivSubmitting"><i class="bx bx-check"></i> Valider la d&eacute;livrance</span>
          <span x-show="delivSubmitting"><i class="bx bx-loader-alt bx-spin"></i> Enregistrement...</span>
        </button>
      </div>
    </template>

    <!-- ── This pharmacy's recent dispensings ── -->
    <div class="ik-card" data-tp="mes-delivrances">
      <div style="display:flex;align-items:center;gap:0.75rem;margin-bottom:0.75rem;">
        <h6 style="font-weight:600;color:#1a3a3a;margin:0;flex:1;"><i class="bx bx-list-ul" style="color:#2e7d32;"></i> D&eacute;livrances r&eacute;centes</h6>
        <button type="button" class="btn btn-outline-primary btn-sm" @click="loadOrdonnances(true)" :disabled="ordLoading"><i class="bx bx-refresh" :class="ordLoading && 'bx-spin'"></i></button>
      </div>
      <template x-if="ordListError">
        <div class="alert alert-danger py-2 px-3 small" x-text="ordListError"></div>
      </template>
      <template x-if="ordLoaded && ordonnances.length === 0">
        <div style="text-align:center;padding:1.5rem;color:#888;font-size:0.85rem;">Aucune d&eacute;livrance pour le moment.</div>
      </template>
      <template x-if="ordLoaded && ordonnances.length > 0">
        <div style="overflow-x:auto;">
          <table class="ik-table tp-ord-table" style="margin:0;">
            <thead><tr><th>Date</th><th>Ordonnance</th><th>Adh&eacute;rent</th><th>M&eacute;dicaments</th><th style="text-align:right;">Montant</th><th>Prise en charge</th></tr></thead>
            <tbody>
              <template x-for="d in ordonnances" :key="d.pec_id">
                <tr>
                  <td style="white-space:nowrap;" x-text="fmtDay(d.date)"></td>
                  <td>
                    <div class="tp-ord-num" x-text="d.ordonnance.numero"></div>
                    <span class="badge-status" :class="d.ordonnance.badge" x-text="d.ordonnance.statut_label"></span>
                  </td>
                  <td>
                    <div class="row-name" x-text="(d.adherent.nom || '').toUpperCase() + ' ' + (d.adherent.prenom || '')"></div>
                    <div class="row-sub" x-text="d.adherent.matricule"></div>
                  </td>
                  <td style="white-space:normal;min-width:160px;">
                    <template x-for="(l, i) in d.lignes" :key="i">
                      <div style="font-size:0.78rem;" x-text="l.libelle + ' × ' + l.quantite"></div>
                    </template>
                  </td>
                  <td style="text-align:right;white-space:nowrap;" x-text="fmtMoney(d.montant_total)"></td>
                  <td style="white-space:nowrap;">
                    <a :href="'/api/tiers-payant/pec-receipt/' + d.pec_id" target="_blank" rel="noopener" style="font-weight:600;color:var(--primary-dark);" x-text="d.pec_numero"></a>
                    <div><span class="badge-status" :class="'badge-' + d.pec_statut" x-text="formatStatut(d.pec_statut)"></span></div>
                  </td>
                </tr>
              </template>
            </tbody>
          </table>
        </div>
      </template>
    </div>
<?php endif; ?>
  </div><!-- /module ordonnances -->
<?php endif; ?>

<?php if ($tlcEnabled): ?>
  <!-- ══════ Module: Téléconsultation ══════
       Clinics and hospitals (Teleconsultations::PROVIDER_TYPES): schedule a video consultation for the member found above
       (POST /api/tiers-payant/teleconsultations → TLC-XXXXXX and the patient's link /visio/<token>), list them (today /
       upcoming / past), start the call (shared screen of public/js/teleconsultation.js: built-in video + chat, or the
       external link), then close it: compte rendu, one prise en charge (type consultation, act of the nomenclature) and
       ordonnances (B2's form, prefilled with the member and the teleconsultation). -->
  <div x-show="module === 'teleconsultations'" x-cloak id="tp-teleconsultations">
    <style>
      #tp-teleconsultations .tp-tlc-table th, #tp-teleconsultations .tp-tlc-table td { vertical-align:top; padding-left:0.6rem; padding-right:0.6rem; }
      .tp-tlc-num { font-family:'Courier New',monospace; font-weight:700; letter-spacing:1px; color:#1a3a3a; white-space:nowrap; }
      .tp-tlc-actions { display:flex; gap:0.3rem; flex-wrap:wrap; align-items:center; }
      .tp-tlc-actions .btn { padding:0.2rem 0.6rem; font-size:0.78rem; white-space:nowrap; }
      .tp-tlc-chip { border:1px solid #dfe3e6; background:#fff; color:#555; border-radius:999px; padding:0.2rem 0.7rem; font-size:0.78rem; cursor:pointer; }
      .tp-tlc-chip.active { background:var(--primary-dark); border-color:var(--primary-dark); color:#fff; }
      .tp-tlc-chip .n { font-weight:700; margin-left:0.25rem; }
      .tp-tlc-modal { max-width:1100px !important; }
      .tp-tlc-section { border-top:1px solid #eef1f3; padding-top:1rem; margin-top:1rem; }
      .tp-tlc-help { font-size:0.72rem; color:#888; margin-top:0.25rem; }
      @media (max-width: 576px) {
        .tp-tlc-overlay { padding:0 !important; }
        .tp-tlc-modal { max-height:100vh !important; height:100%; border-radius:0 !important; }
        .tp-tlc-modal .ik-modal-header, .tp-tlc-modal .ik-modal-body { padding-left:0.75rem; padding-right:0.75rem; }
        #tp-teleconsultations .tp-tlc-table thead { display:none; }
        #tp-teleconsultations .tp-tlc-table, #tp-teleconsultations .tp-tlc-table tbody, #tp-teleconsultations .tp-tlc-table tr,
        #tp-teleconsultations .tp-tlc-table td { display:block; width:100%; }
        #tp-teleconsultations .tp-tlc-table tr { padding:0.6rem 0; border-bottom:1px solid #eef1f3; }
        #tp-teleconsultations .tp-tlc-table td { padding:0.2rem 0.75rem; border:none; }
      }
    </style>

    <!-- ── Schedule for the selected member ── -->
    <template x-if="!selectedAdherent">
      <div class="ik-card mb-4 text-center" style="padding:2rem 1rem;color:#888;" data-tp="tlc-sans-adherent">
        <i class="bx bx-video" style="font-size:2.5rem;color:#ddd;display:block;margin-bottom:0.5rem;"></i>
        <p style="margin:0;font-size:0.85rem;">Recherchez l'adh&eacute;rent ci-dessus pour planifier une t&eacute;l&eacute;consultation.</p>
      </div>
    </template>
    <template x-if="selectedAdherent">
      <div class="ik-card mb-4" data-tp="tlc-form">
        <div style="display:flex;align-items:center;gap:0.75rem;margin-bottom:1rem;">
          <div style="width:40px;height:40px;background:#e3f2fd;border-radius:8px;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
            <i class="bx bx-video" style="font-size:1.2rem;color:#1565c0;"></i>
          </div>
          <div style="min-width:0;">
            <h5 style="font-weight:600;margin:0;color:#1a3a3a;">Planifier une t&eacute;l&eacute;consultation</h5>
            <p style="font-size:0.78rem;color:#888;margin:0;">
              Pour <strong x-text="selectedAdherent.nom.toUpperCase() + ' ' + selectedAdherent.prenom"></strong>
              (<span x-text="selectedAdherent.matricule"></span>) &middot; le lien du patient s'ouvre <span x-text="config.teleconsultations.ouvertureAvant"></span> minutes avant l'heure
            </p>
          </div>
        </div>
        <form @submit.prevent="submitTlc()">
          <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(160px, 1fr));gap:0 1rem;">
            <div class="mb-3">
              <label class="form-label">Date</label>
              <input type="date" class="form-control" x-model="tlcForm.date" :min="today" required data-tp="tlc-date">
            </div>
            <div class="mb-3">
              <label class="form-label">Heure</label>
              <input type="time" class="form-control" x-model="tlcForm.heure" required step="300" data-tp="tlc-heure">
            </div>
            <div class="mb-3">
              <label class="form-label">Dur&eacute;e</label>
              <select class="form-select" x-model.number="tlcForm.duree_minutes">
                <template x-for="d in config.teleconsultations.durees" :key="d">
                  <option :value="d" x-text="d + ' min'" :selected="Number(d) === Number(tlcForm.duree_minutes)"></option>
                </template>
              </select>
            </div>
            <div class="mb-3">
              <label class="form-label">M&eacute;decin <span style="color:#888;font-weight:400;">(facultatif)</span></label>
              <input type="text" class="form-control" x-model="tlcForm.medecin_nom" maxlength="255" placeholder="Dr ...">
            </div>
          </div>
          <div class="mb-3">
            <label class="form-label">Motif <span style="color:#888;font-weight:400;">(facultatif)</span></label>
            <input type="text" class="form-control" x-model="tlcForm.motif" maxlength="500" placeholder="ex. suivi de traitement">
          </div>
          <div class="mb-3">
            <label class="form-label">Lien externe <span style="color:#888;font-weight:400;">(facultatif)</span></label>
            <input type="url" class="form-control" x-model="tlcForm.lien_externe" maxlength="500" placeholder="https://..." inputmode="url">
            <div class="tp-tlc-help">Laissez vide pour la vid&eacute;o int&eacute;gr&eacute;e. Sinon, le patient verra ce lien de visioconf&eacute;rence (adresse https://) &agrave; la place.</div>
          </div>
          <div x-show="tlcFormError" x-cloak class="alert alert-danger py-2 px-3 small mb-3" x-text="tlcFormError"></div>
          <template x-if="tlcLast">
            <div class="alert alert-success py-2 px-3 small mb-3" data-tp="tlc-creee" style="display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap;">
              <span style="flex:1;min-width:200px;">
                T&eacute;l&eacute;consultation <strong class="tp-tlc-num" x-text="tlcLast.numero"></strong> planifi&eacute;e le <span x-text="tlcWhen(tlcLast)"></span>.
                Envoyez le lien au patient (SMS, WhatsApp, e-mail) : il pourra aussi la rejoindre depuis son espace adh&eacute;rent.
              </span>
              <button type="button" class="btn btn-success btn-sm" @click="copyLink(tlcLast)" x-show="tlcLast.lien_patient"><i class="bx bx-link"></i> Copier le lien patient</button>
            </div>
          </template>
          <button type="submit" class="btn btn-primary" :disabled="tlcSubmitting || !config.agree" style="padding:0.5rem 2rem;">
            <span x-show="!tlcSubmitting"><i class="bx bx-calendar-plus"></i> Planifier</span>
            <span x-show="tlcSubmitting"><i class="bx bx-loader-alt bx-spin"></i> Planification...</span>
          </button>
        </form>
      </div>
    </template>

    <!-- ── The teleconsultations of this provider ── -->
    <div class="ik-card" data-tp="mes-teleconsultations">
      <div style="display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap;margin-bottom:0.75rem;">
        <h6 style="font-weight:600;color:#1a3a3a;margin:0;flex:1;min-width:160px;"><i class="bx bx-list-ul" style="color:#1565c0;"></i> Mes t&eacute;l&eacute;consultations</h6>
        <span style="display:flex;gap:0.35rem;flex-wrap:wrap;">
          <template x-for="c in tlcFiltres" :key="c.key">
            <button type="button" class="tp-tlc-chip" :class="tlcFiltre === c.key && 'active'" @click="tlcFiltre = c.key" :data-tlc-filtre="c.key">
              <span x-text="c.label"></span><span class="n" x-text="c.count"></span>
            </button>
          </template>
        </span>
        <input type="text" class="form-control form-control-sm" style="max-width:200px;" placeholder="N&deg;, nom ou matricule..." x-model="tlcSearch">
        <button type="button" class="btn btn-outline-primary btn-sm" @click="loadTeleconsultations()" :disabled="tlcLoading" title="Actualiser"><i class="bx bx-refresh" :class="tlcLoading && 'bx-spin'"></i></button>
      </div>
      <template x-if="tlcListError">
        <div class="alert alert-danger py-2 px-3 small" x-text="tlcListError"></div>
      </template>
      <template x-if="tlcLoading && !tlcLoaded">
        <div style="text-align:center;padding:1.5rem;color:#888;"><i class="bx bx-loader-alt bx-spin" style="font-size:1.5rem;"></i></div>
      </template>
      <template x-if="tlcLoaded && tlcVisibles.length === 0">
        <div style="text-align:center;padding:1.5rem;color:#888;font-size:0.85rem;" data-tp="tlc-vide">Aucune t&eacute;l&eacute;consultation.</div>
      </template>
      <template x-if="tlcLoaded && tlcVisibles.length > 0">
        <div style="overflow-x:auto;">
          <table class="ik-table tp-tlc-table" style="margin:0;">
            <thead><tr><th>Rendez-vous</th><th>Adh&eacute;rent</th><th>Motif</th><th>Statut</th><th>Actions</th></tr></thead>
            <tbody>
              <template x-for="t in tlcVisibles" :key="t.id">
                <tr :data-tlc-id="t.id">
                  <td>
                    <div class="tp-tlc-num" x-text="t.numero"></div>
                    <div class="row-sub" x-text="tlcWhen(t) + ' · ' + t.duree_minutes + ' min'"></div>
                  </td>
                  <td>
                    <div class="row-name" x-text="(t.adherent.nom || '').toUpperCase() + ' ' + (t.adherent.prenom || '')"></div>
                    <div class="row-sub" x-text="t.adherent.matricule"></div>
                  </td>
                  <td style="white-space:normal;min-width:140px;">
                    <div style="font-size:0.8rem;" x-text="t.motif || '—'"></div>
                    <div class="row-sub" x-show="t.medecin_nom" x-text="t.medecin_nom"></div>
                    <div class="row-sub" x-show="t.lien_externe"><i class="bx bx-link-external"></i> Lien externe</div>
                  </td>
                  <td>
                    <span class="badge-status" :class="t.badge" x-text="t.statut_label"></span>
                    <div class="row-sub" x-show="t.phase === 'avant'" x-text="'Ouvre à ' + String(t.ouverture).slice(11, 16)"></div>
                    <template x-if="t.pec">
                      <div style="margin-top:0.2rem;font-size:0.75rem;">
                        <a :href="'/api/tiers-payant/pec-receipt/' + t.pec.id" target="_blank" rel="noopener" style="font-weight:600;color:var(--primary-dark);" x-text="t.pec.numero"></a>
                        <span class="badge-status" :class="'badge-' + t.pec.statut" x-text="formatStatut(t.pec.statut)"></span>
                      </div>
                    </template>
                    <template x-for="o in t.ordonnances" :key="o.id">
                      <div class="row-sub"><a href="#" @click.prevent="printOrdonnance(o)" style="color:var(--primary-dark);" x-text="'Ordonnance ' + o.numero"></a></div>
                    </template>
                  </td>
                  <td>
                    <div class="tp-tlc-actions">
                      <button type="button" class="btn btn-primary btn-sm" x-show="t.peut.demarrer" @click="startCall(t)" :disabled="tlcBusy" data-tp="tlc-demarrer">
                        <i class="bx bx-video"></i> <span x-text="t.statut === 'en_cours' ? 'Rejoindre' : 'Démarrer'"></span>
                      </button>
                      <button type="button" class="btn btn-outline-primary btn-sm" x-show="t.lien_patient" @click="copyLink(t)" data-tp="tlc-copier">
                        <i class="bx bx-link"></i> Lien patient
                      </button>
                      <button type="button" class="btn btn-outline-primary btn-sm" x-show="t.statut === 'terminee'" @click="openCloture(t)" data-tp="tlc-cloture-btn">
                        <i class="bx bx-notepad"></i> <span x-text="t.pec ? 'Compte rendu' : 'Clôturer'"></span>
                      </button>
                      <button type="button" class="btn btn-outline-secondary btn-sm" x-show="t.peut.terminer && !t.peut.demarrer" @click="tlcAction(t, 'terminer')">
                        <i class="bx bx-stop-circle"></i> Terminer
                      </button>
                      <button type="button" class="btn btn-light btn-sm" x-show="t.peut.absent" @click="tlcAction(t, 'absent')">Patient absent</button>
                      <button type="button" class="action-btn delete" title="Annuler la t&eacute;l&eacute;consultation" x-show="t.peut.annuler" @click="tlcAction(t, 'annuler')"><i class="bx bx-x-circle"></i></button>
                    </div>
                  </td>
                </tr>
              </template>
            </tbody>
          </table>
        </div>
      </template>
      <div class="tp-tlc-help" style="margin-top:0.75rem;">
        <i class="bx bx-info-circle"></i> Le patient rejoint avec le lien envoy&eacute; ou depuis son espace adh&eacute;rent, de <span x-text="config.teleconsultations.ouvertureAvant"></span> minutes avant
        l'heure jusqu'&agrave; la fin de la consultation. La vid&eacute;o passe directement entre les deux navigateurs et n'est jamais enregistr&eacute;e.
      </div>
    </div>

    <!-- ── Call panel (built-in video + chat, or the external link) ── -->
    <template x-if="tlcCall">
      <div class="ik-modal-overlay tp-tlc-overlay" data-tp="tlc-call-panel">
        <div class="ik-modal tp-tlc-modal">
          <div class="ik-modal-header" style="gap:0.75rem;flex-wrap:wrap;">
            <div style="flex:1;min-width:180px;">
              <h3><i class="bx bx-video" style="color:#1565c0;"></i> <span class="tp-tlc-num" x-text="tlcCall.numero"></span></h3>
              <div class="row-sub" style="font-size:0.78rem;color:#888;"
                   x-text="(tlcCall.adherent.nom || '').toUpperCase() + ' ' + (tlcCall.adherent.prenom || '') + ' · ' + tlcCall.adherent.matricule + ' · ' + tlcWhen(tlcCall)"></div>
            </div>
            <button type="button" class="btn btn-outline-primary btn-sm" @click="copyLink(tlcCall)" x-show="tlcCall.lien_patient"><i class="bx bx-link"></i> Lien patient</button>
            <button type="button" class="btn btn-danger btn-sm" @click="endCall()" :disabled="tlcBusy" data-tp="tlc-terminer"><i class="bx bx-stop-circle"></i> Terminer la consultation</button>
            <button type="button" class="close-btn" title="Quitter l'appel (la t&eacute;l&eacute;consultation reste ouverte)" aria-label="Quitter l'appel" @click="closeCall()">&times;</button>
          </div>
          <div class="ik-modal-body">
            <div x-ignore id="tp-tlc-call" data-tp="tlc-call"></div>
          </div>
        </div>
      </div>
    </template>

    <!-- ── Closing: compte rendu, prise en charge (once), ordonnance ── -->
    <template x-if="tlcCloture">
      <div class="ik-modal-overlay" @click.self="tlcCloture = null" @keydown.escape.window="tlcCloture = null" data-tp="tlc-cloture">
        <div class="ik-modal" style="max-width:640px;">
          <div class="ik-modal-header">
            <h3>Cl&ocirc;ture de la t&eacute;l&eacute;consultation <span class="tp-tlc-num" x-text="tlcCloture.numero"></span></h3>
            <button type="button" class="close-btn" @click="tlcCloture = null">&times;</button>
          </div>
          <div class="ik-modal-body">
            <div style="background:#f8f9fa;border-radius:8px;padding:0.6rem 0.9rem;font-size:0.85rem;margin-bottom:1rem;display:flex;gap:0.5rem;flex-wrap:wrap;align-items:center;">
              <strong x-text="(tlcCloture.adherent.nom || '').toUpperCase() + ' ' + (tlcCloture.adherent.prenom || '')"></strong>
              <span class="row-sub" x-text="tlcCloture.adherent.matricule + ' · ' + tlcWhen(tlcCloture)"></span>
              <span class="badge-status" :class="tlcCloture.badge" x-text="tlcCloture.statut_label"></span>
            </div>

            <label class="form-label">Compte rendu</label>
            <textarea class="form-control" rows="5" x-model="tlcCR" :maxlength="config.teleconsultations.maxCompteRendu" :disabled="!tlcCloture.peut.compte_rendu"
                      placeholder="Observations, diagnostic, conduite &agrave; tenir..." data-tp="tlc-cr"></textarea>
            <div style="display:flex;justify-content:flex-end;margin-top:0.5rem;">
              <button type="button" class="btn btn-outline-primary btn-sm" @click="saveCompteRendu()" :disabled="tlcCRSaving || !tlcCloture.peut.compte_rendu">
                <i class="bx bx-save"></i> Enregistrer le compte rendu
              </button>
            </div>

            <div class="tp-tlc-section">
              <h6 style="font-weight:600;color:#1a3a3a;"><i class="bx bx-file-blank" style="color:#1565c0;"></i> Prise en charge</h6>
              <template x-if="tlcCloture.pec">
                <div class="alert alert-success py-2 px-3 small mb-0" data-tp="tlc-pec-creee">
                  Prise en charge <a :href="'/api/tiers-payant/pec-receipt/' + tlcCloture.pec.id" target="_blank" rel="noopener" style="font-weight:600;" x-text="tlcCloture.pec.numero"></a>
                  cr&eacute;&eacute;e (<span x-text="formatStatut(tlcCloture.pec.statut)"></span>).
                </div>
              </template>
              <template x-if="!tlcCloture.pec && tlcCloture.statut !== 'terminee'">
                <div class="row-sub" style="font-size:0.8rem;color:#888;">Terminez la t&eacute;l&eacute;consultation pour cr&eacute;er sa prise en charge.</div>
              </template>
              <template x-if="!tlcCloture.pec && tlcCloture.statut === 'terminee'">
                <form @submit.prevent="submitTlcPec()" data-tp="tlc-pec-form">
                  <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(200px, 1fr));gap:0 1rem;">
                    <div class="mb-3">
                      <label class="form-label">Acte</label>
                      <select class="form-select" x-model="tlcPecForm.acte_id" @change="onTlcActeChange()">
                        <option value="">Autre (hors nomenclature)</option>
                        <template x-for="a in tlcActes" :key="a.id">
                          <option :value="String(a.id)" x-text="acteOption(a)" :selected="String(a.id) === String(tlcPecForm.acte_id)"></option>
                        </template>
                      </select>
                    </div>
                    <div class="mb-3">
                      <label class="form-label">Montant (FCFA)</label>
                      <input type="number" class="form-control" min="1" step="1" x-model.number="tlcPecForm.montant_total" required @input="scheduleTlcPreview()" data-tp="tlc-pec-montant">
                    </div>
                  </div>
                  <div class="mb-3">
                    <label class="form-label">Motif</label>
                    <input type="text" class="form-control" maxlength="500" x-model="tlcPecForm.motif" :placeholder="'Téléconsultation ' + tlcCloture.numero" @change="scheduleTlcPreview()">
                  </div>
                  <div x-show="tlcPecForm.montant_total > 0" x-cloak style="background:#f8f9fa;border-radius:8px;padding:0.6rem 0.9rem;margin-bottom:1rem;font-size:0.85rem;">
                    <div style="display:flex;gap:1.25rem;flex-wrap:wrap;align-items:center;">
                      <span class="row-sub" x-text="'Soins du ' + fmtDay(tlcCloture.date_soins)"></span>
                      <template x-if="tlcPreview">
                        <span style="display:flex;gap:1.25rem;flex-wrap:wrap;">
                          <span><span style="color:#888;">Taux :</span> <strong x-text="tlcPreview.taux + ' %'"></strong></span>
                          <span><span style="color:#888;">Part <?= e(term('payeur')) ?> :</span> <strong style="color:#1565c0;" x-text="fmtMoney(tlcPreview.part_ipm)"></strong></span>
                          <span><span style="color:#888;">Part adh&eacute;rent :</span> <strong style="color:#e65100;" x-text="fmtMoney(tlcPreview.part_adherent)"></strong></span>
                        </span>
                      </template>
                      <span x-show="tlcPreviewLoading" x-cloak style="color:#888;"><i class="bx bx-loader-alt bx-spin"></i></span>
                    </div>
                    <template x-for="(alerte, i) in (tlcPreview ? tlcPreview.alertes : [])" :key="i">
                      <div style="margin-top:0.5rem;padding:0.4rem 0.7rem;background:#fff3e0;color:#9a5b00;border-radius:6px;font-size:0.8rem;"><i class="bx bx-error-circle"></i> <span x-text="alerte"></span></div>
                    </template>
                    <div x-show="tlcPreviewError" x-cloak style="margin-top:0.5rem;color:#c62828;font-size:0.8rem;" x-text="tlcPreviewError"></div>
                  </div>
                  <div x-show="tlcPecError" x-cloak class="alert alert-danger py-2 px-3 small mb-3" x-text="tlcPecError"></div>
                  <button type="submit" class="btn btn-primary btn-sm" :disabled="tlcPecSubmitting || !config.agree || !(tlcPecForm.montant_total > 0)">
                    <span x-show="!tlcPecSubmitting"><i class="bx bx-check"></i> Cr&eacute;er la prise en charge</span>
                    <span x-show="tlcPecSubmitting"><i class="bx bx-loader-alt bx-spin"></i> Cr&eacute;ation...</span>
                  </button>
                </form>
              </template>
            </div>

            <div class="tp-tlc-section">
              <h6 style="font-weight:600;color:#1a3a3a;"><i class="bx bx-capsule" style="color:#2e7d32;"></i> Ordonnance</h6>
              <template x-for="o in tlcCloture.ordonnances" :key="o.id">
                <div style="font-size:0.82rem;margin-bottom:0.25rem;">
                  <span class="tp-tlc-num" x-text="o.numero"></span>
                  <button type="button" class="action-btn" title="Imprimer" @click="printOrdonnance(o)"><i class="bx bx-printer"></i></button>
                </div>
              </template>
              <button type="button" class="btn btn-outline-primary btn-sm" @click="tlcOrdonnance(tlcCloture)" :disabled="!config.agree" data-tp="tlc-ordonnance">
                <i class="bx bx-capsule"></i> R&eacute;diger une ordonnance
              </button>
            </div>
          </div>
          <div class="ik-modal-footer">
            <button type="button" class="btn btn-light" @click="tlcCloture = null">Fermer</button>
          </div>
        </div>
      </div>
    </template>
  </div><!-- /module teleconsultations -->
<?php endif; ?>

  <!-- ══════ Module: Facturation ══════ -->
  <div x-show="module === 'facturation'" x-cloak>
    <!-- After a submission: the invoices created, and where to follow their payment -->
    <template x-if="lastSubmit">
      <div class="alert alert-success py-2 px-3 small mb-3" data-tp="submit-done"
           style="display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap;">
        <i class="bx bx-check-circle" style="font-size:1.1rem;"></i>
        <span style="flex:1;min-width:200px;" x-text="lastSubmitText()"></span>
        <button type="button" class="btn btn-success btn-sm" @click="openFactures()">
          <i class="bx bx-wallet"></i> Voir mes factures
        </button>
        <button type="button" class="btn-close" style="font-size:0.7rem;" aria-label="Fermer" @click="lastSubmit = null"></button>
      </div>
    </template>
    <div class="ik-card mb-4">
      <h5 style="font-weight:600;margin-bottom:1rem;">
        <i class="bx bx-receipt" style="color:var(--primary);"></i> G&eacute;n&eacute;rer une facture
      </h5>
      <div style="display:flex;gap:0.75rem;flex-wrap:wrap;align-items:flex-end;">
        <div>
          <label class="form-label" style="font-size:0.75rem;">P&eacute;riode du</label>
          <input type="date" class="form-control form-control-sm" x-model="factDateDebut">
        </div>
        <div>
          <label class="form-label" style="font-size:0.75rem;">Au</label>
          <input type="date" class="form-control form-control-sm" x-model="factDateFin">
        </div>
        <button class="btn btn-primary btn-sm" @click="loadFacturation()" :disabled="factLoading"
                style="display:flex;align-items:center;gap:0.3rem;">
          <i class="bx bx-search"></i> Rechercher
        </button>
        <template x-if="factData && factData.nb_pec_total > 0">
          <button class="btn btn-outline-primary btn-sm" @click="printFacture()"
                  style="display:flex;align-items:center;gap:0.3rem;">
            <i class="bx bx-printer"></i> Imprimer
          </button>
        </template>
        <template x-if="factData && factData.nb_pec_total > 0">
          <button class="btn btn-primary btn-sm" @click="openSubmitModal()"
                  style="display:flex;align-items:center;gap:0.3rem;">
            <i class="bx bx-send"></i> Soumettre la facture
          </button>
        </template>
      </div>
      <div style="margin-top:0.5rem;font-size:0.72rem;color:#888;">
        <i class="bx bx-info-circle"></i> Seules les prestations <strong>approuv&eacute;es</strong> peuvent &ecirc;tre factur&eacute;es. Une facture sera cr&eacute;&eacute;e <?= e(term('par_entreprise')) ?>.
      </div>
    </div>

    <!-- Submit facture modal with file upload -->
    <template x-if="showSubmitModal">
      <div class="ik-modal-overlay" @click.self="confirmCloseModal('showSubmitModal', $data)">
        <div class="ik-modal" style="max-width:600px;">
          <div class="ik-modal-header">
            <h3>Soumettre la facture</h3>
            <button class="close-btn" @click="showSubmitModal = false">&times;</button>
          </div>
          <div class="ik-modal-body">
            <div style="background:#e3f2fd;border-radius:8px;padding:0.75rem 1rem;margin-bottom:1rem;font-size:0.82rem;">
              <i class="bx bx-info-circle" style="color:#1565c0;"></i>
              Une facture sera cr&eacute;&eacute;e <strong><?= e('pour chaque ' . term('entreprise_min')) ?></strong>. Les prestations associ&eacute;es seront marqu&eacute;es comme &laquo; factur&eacute;es &raquo;.
            </div>

            <!-- Enterprise checklist -->
            <label class="form-label" style="font-weight:600;"><?= e(term('entreprises')) ?> &agrave; facturer</label>
            <div style="border:1px solid #e0e0e0;border-radius:8px;max-height:200px;overflow-y:auto;margin-bottom:1rem;">
              <template x-for="ent in (factData ? factData.entreprises : [])" :key="ent.entreprise_id">
                <label style="display:flex;align-items:center;gap:0.5rem;padding:0.5rem 0.75rem;border-bottom:1px solid #f0f0f0;cursor:pointer;font-size:0.85rem;">
                  <input type="checkbox" :value="ent.entreprise_id" x-model="submitForm.entreprises" :checked="true">
                  <span style="flex:1;font-weight:500;" x-text="ent.entreprise_nom"></span>
                  <span style="color:var(--primary-dark);font-weight:600;" x-text="fmtMoney(ent.total_ipm)"></span>
                </label>
              </template>
            </div>

            <!-- File upload zone -->
            <label class="form-label" style="font-weight:600;">Pi&egrave;ces justificatives <span style="color:#888;font-weight:400;">(factures originales, ordonnances, bulletins...)</span></label>
            <div style="border:2px dashed #d5d9dd;border-radius:8px;padding:1.5rem;text-align:center;cursor:pointer;"
                 @click="$refs.factFiles.click()"
                 @dragover.prevent="$el.style.borderColor='var(--primary)'"
                 @dragleave="$el.style.borderColor='#d5d9dd'"
                 @drop.prevent="handleFactDrop($event); $el.style.borderColor='#d5d9dd'">
              <i class="bx bx-cloud-upload" style="font-size:2rem;color:#aaa;"></i>
              <p style="margin:0.5rem 0 0;font-size:0.82rem;color:#888;">
                Cliquez ou glissez vos fichiers ici<br>
                <span style="font-size:0.72rem;">JPEG, PNG, PDF &mdash; max 5 Mo par fichier</span>
              </p>
            </div>
            <input type="file" x-ref="factFiles" multiple accept="image/jpeg,image/png,application/pdf"
                   @change="submitForm.files = Array.from($event.target.files)" style="display:none;">

            <template x-if="submitForm.files.length > 0">
              <div style="margin-top:0.75rem;">
                <template x-for="(f, idx) in submitForm.files" :key="idx">
                  <div style="display:flex;align-items:center;justify-content:space-between;padding:0.4rem 0.5rem;background:#f8f9fa;border-radius:4px;margin-bottom:0.25rem;font-size:0.78rem;">
                    <span><i class="bx bx-file" style="color:var(--primary);"></i> <span x-text="f.name"></span> <span style="color:#888;" x-text="'(' + (f.size / 1024).toFixed(0) + ' Ko)'"></span></span>
                    <button type="button" @click="submitForm.files.splice(idx, 1)" style="background:none;border:none;color:#c62828;cursor:pointer;font-size:1rem;">&times;</button>
                  </div>
                </template>
              </div>
            </template>
          </div>
          <div class="ik-modal-footer">
            <button class="btn btn-light" @click="showSubmitModal = false">Annuler</button>
            <button class="btn btn-primary" @click="submitFacture()" :disabled="submittingFact">
              <span x-show="submittingFact" class="spinner-border spinner-border-sm me-1"></span>
              Soumettre <span x-show="submitForm.entreprises.length > 0" x-text="'(' + submitForm.entreprises.length + ' facture' + (submitForm.entreprises.length > 1 ? 's' : '') + ')'"></span>
            </button>
          </div>
        </div>
      </div>
    </template>

    <!-- Facturation results -->
    <template x-if="factLoading">
      <div style="text-align:center;padding:3rem;color:#888;">
        <i class="bx bx-loader-alt bx-spin" style="font-size:2rem;"></i>
      </div>
    </template>

    <template x-if="!factLoading && factData && factData.nb_pec_total === 0">
      <div class="ik-card empty-state">
        <i class="bx bx-receipt"></i>
        <p>Aucune prestation pour cette p&eacute;riode</p>
      </div>
    </template>

    <template x-if="!factLoading && factData && factData.nb_pec_total > 0">
      <div>
        <!-- Summary -->
        <div style="display:flex;gap:1rem;flex-wrap:wrap;margin-bottom:1rem;">
          <div class="stat-card" style="flex:1;min-width:140px;">
            <div class="stat-label"><?= e(term('entreprises')) ?></div>
            <div class="stat-value" x-text="factData.entreprises.length"></div>
          </div>
          <div class="stat-card" style="flex:1;min-width:140px;">
            <div class="stat-label">Total PEC</div>
            <div class="stat-value" x-text="factData.nb_pec_total"></div>
          </div>
          <div class="stat-card" style="flex:1;min-width:140px;">
            <div class="stat-label">Montant total</div>
            <div class="stat-value" x-text="fmtMoney(factData.grand_total)"></div>
          </div>
          <div class="stat-card" style="flex:1;min-width:140px;">
            <div class="stat-label"><?= e(term('part_payeur')) ?> (ch&egrave;ques)</div>
            <div class="stat-value" style="color:var(--primary-dark);" x-text="fmtMoney(factData.grand_total_ipm)"></div>
          </div>
        </div>

        <!-- Per-enterprise breakdown -->
        <template x-for="ent in factData.entreprises" :key="ent.entreprise_id">
          <div class="ik-card mb-3" style="padding:0;overflow:hidden;">
            <div style="background:#1a3a3a;color:#fff;padding:0.6rem 1rem;display:flex;justify-content:space-between;align-items:center;">
              <span style="font-weight:600;" x-text="ent.entreprise_nom"></span>
              <span style="font-size:0.78rem;" x-text="ent.nb_pec + ' prestation(s) — ' + fmtMoney(ent.total_ipm) + ' (cheque)'"></span>
            </div>
            <table class="ik-table" style="margin:0;">
              <thead><tr>
                <th>N&deg;</th><th>Date</th><th>Adh&eacute;rent</th><th>Acte</th>
                <th style="text-align:right;">Montant</th><th style="text-align:right;"><?= e(term('part_payeur')) ?></th>
              </tr></thead>
              <tbody>
                <template x-for="p in ent.pecs" :key="p.id">
                  <tr>
                    <td><span class="row-sub" x-text="p.numero"></span></td>
                    <td x-text="fmtDate(p.date_soins)"></td>
                    <td class="row-name" x-text="p.adherent_nom + ' ' + p.adherent_prenom"></td>
                    <td>
                      <span x-text="formatTypeActe(p.type_acte)"></span>
                      <template x-if="acteText(p)"><div class="row-sub" x-text="acteText(p)"></div></template>
                      <template x-if="p.ordonnance_numero"><div class="row-sub" x-text="'Ordonnance ' + p.ordonnance_numero"></div></template>
                    </td>
                    <td style="text-align:right;" x-text="fmtMoney(p.montant_total)"></td>
                    <td style="text-align:right;color:var(--primary-dark);font-weight:600;" x-text="fmtMoney(p.part_ipm)"></td>
                  </tr>
                </template>
              </tbody>
            </table>
          </div>
        </template>
      </div>
    </template>
  </div><!-- /module facturation -->

  <!-- ══════ Module: Mes factures — status and payment of the invoices this provider submitted ══════
       GET /api/tiers-payant/factures (read-only, scoped to the provider's session; no staff notes). Labels of the
       statuses: Invoices::STATUT_LABELS (config.factureStatuts). Documents open through /api/tiers-payant/facture-doc/{id},
       which checks the owner. -->
  <div x-show="module === 'factures'" x-cloak id="tp-mes-factures">
    <style>
      .tp-fact-chips { display:flex; gap:0.4rem; flex-wrap:wrap; margin-bottom:0.75rem; }
      .tp-fact-chip { border:1px solid #dfe3e6; background:#fff; color:#555; border-radius:999px; padding:0.25rem 0.75rem;
                      font-size:0.78rem; cursor:pointer; display:inline-flex; align-items:center; gap:0.4rem; }
      .tp-fact-chip:hover { border-color:var(--primary); }
      .tp-fact-chip.active { background:var(--primary-dark); border-color:var(--primary-dark); color:#fff; }
      .tp-fact-chip .n { font-weight:700; }
      /* #tp-mes-factures: outranks .ik-table thead th / .ik-table tbody td */
      #tp-mes-factures .tp-fact-table th, #tp-mes-factures .tp-fact-table td { white-space:nowrap; padding-left:0.75rem; padding-right:0.75rem; vertical-align:top; }
      #tp-mes-factures .tp-fact-table .num { text-align:right; }
      #tp-mes-factures .tp-fact-table .tp-fact-wrap { white-space:normal; min-width:130px; max-width:220px; overflow-wrap:anywhere; }
      .tp-fact-line { font-size:0.78rem; }
      .tp-fact-table tr.is-new td { background:#f0fdf8; }
      .tp-fact-new { display:inline-block; margin-top:0.2rem; padding:0 0.45rem; border-radius:999px; background:#e6f9f1;
                     color:#15803d; font-size:0.68rem; font-weight:600; }
      .tp-fact-paid { color:#15803d; font-weight:600; }
      .tp-fact-due { color:#e65100; font-weight:600; }
      .tp-fact-zero { color:#888; }
      .tp-fact-doc { display:flex; align-items:center; gap:0.5rem; padding:0.6rem 0.75rem; background:#f8f9fa; border:1px solid #e0e0e0;
                     border-radius:6px; text-decoration:none; color:#333; font-size:0.85rem; }
      .tp-fact-doc:hover { border-color:#2dd4a8; background:#e6f9f1; color:#333; }
      /* Phone: one block per invoice (labels from data-label), nothing to scroll sideways */
      @media (max-width: 576px) {
        #tp-mes-factures .stat-card .stat-value { font-size:1.15rem; }
        #tp-mes-factures .tp-fact-table thead { display:none; }
        #tp-mes-factures .tp-fact-table, #tp-mes-factures .tp-fact-table tbody, #tp-mes-factures .tp-fact-table tr,
        #tp-mes-factures .tp-fact-table td { display:block; width:100%; }
        #tp-mes-factures .tp-fact-table tr { padding:0.6rem 0; }
        #tp-mes-factures .tp-fact-table td, #tp-mes-factures .tp-fact-table .tp-fact-wrap { padding:0.2rem 0.9rem; white-space:normal; max-width:none; min-width:0; text-align:left; }
        #tp-mes-factures .tp-fact-table td.num { text-align:left; }
        #tp-mes-factures .tp-fact-table td.num > div { display:inline-block; margin-right:0.75rem; }
        #tp-mes-factures .tp-fact-table td[data-label]::before { content:attr(data-label) " : "; color:#888; font-size:0.75rem; }
      }
    </style>

    <div class="ik-card mb-3">
      <div style="display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap;">
        <div style="width:40px;height:40px;background:#e6f9f1;border-radius:8px;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
          <i class="bx bx-wallet" style="font-size:1.2rem;color:#15803d;"></i>
        </div>
        <div style="flex:1;min-width:200px;">
          <h5 style="font-weight:600;margin:0;color:#1a3a3a;">Mes factures</h5>
          <p style="font-size:0.78rem;color:#888;margin:0;">Statut et r&egrave;glement des factures que vous avez soumises</p>
        </div>
        <div style="display:flex;align-items:center;gap:0.5rem;">
          <span x-show="facturesUpdatedAt" x-cloak style="font-size:0.72rem;color:#888;" x-text="'Mis à jour à ' + facturesUpdatedAt"></span>
          <button type="button" class="btn btn-outline-primary btn-sm" @click="loadFactures()" :disabled="facturesLoading"
                  style="display:flex;align-items:center;gap:0.3rem;">
            <i class="bx bx-refresh" :class="facturesLoading && 'bx-spin'"></i> Actualiser
          </button>
        </div>
      </div>
    </div>

    <template x-if="facturesError">
      <div class="alert alert-danger py-2 px-3 small mb-3" data-tp="factures-error" style="display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap;">
        <span style="flex:1;min-width:200px;" x-text="facturesError"></span>
        <template x-if="facturesSessionExpired">
          <a href="/login" class="btn btn-sm btn-outline-danger">Se reconnecter</a>
        </template>
        <template x-if="!facturesSessionExpired">
          <button type="button" class="btn btn-sm btn-outline-danger" @click="loadFactures()">R&eacute;essayer</button>
        </template>
      </div>
    </template>

    <template x-if="facturesLoading && !facturesLoaded">
      <div style="text-align:center;padding:3rem;color:#888;">
        <i class="bx bx-loader-alt bx-spin" style="font-size:2rem;"></i>
      </div>
    </template>

    <template x-if="facturesLoaded && factures.length === 0">
      <div class="ik-card empty-state" data-tp="factures-empty">
        <i class="bx bx-wallet"></i>
        <p style="margin-bottom:0.25rem;">Aucune facture soumise pour le moment.</p>
        <p style="font-size:0.8rem;">Vos factures apparaissent ici d&egrave;s que vous les soumettez depuis l'onglet &laquo;&nbsp;Facturation&nbsp;&raquo;.</p>
        <button type="button" class="btn btn-primary btn-sm" @click="module = 'facturation'; loadFacturation()">Aller &agrave; la facturation</button>
      </div>
    </template>

    <template x-if="facturesLoaded && factures.length > 0">
      <div>
        <!-- Totals of the invoices shown (they follow the status filter) -->
        <div style="display:flex;gap:1rem;flex-wrap:wrap;margin-bottom:1rem;">
          <div class="stat-card" style="flex:1;min-width:140px;">
            <div class="stat-label">Factures</div>
            <div class="stat-value" x-text="facturesTotaux.nb"></div>
          </div>
          <div class="stat-card" style="flex:1;min-width:140px;">
            <div class="stat-label">Montant factur&eacute;</div>
            <div class="stat-value" x-text="fmtMoney(facturesTotaux.montant)"></div>
          </div>
          <div class="stat-card" style="flex:1;min-width:140px;">
            <div class="stat-label">D&eacute;j&agrave; r&eacute;gl&eacute;</div>
            <div class="stat-value" style="color:#15803d;" x-text="fmtMoney(facturesTotaux.paye)"></div>
          </div>
          <div class="stat-card" style="flex:1;min-width:140px;">
            <div class="stat-label">Reste &agrave; percevoir</div>
            <div class="stat-value" style="color:#e65100;" x-text="fmtMoney(facturesTotaux.reste)"></div>
          </div>
        </div>

        <!-- Status filter -->
        <div class="tp-fact-chips">
          <template x-for="c in factureFiltres" :key="c.key">
            <button type="button" class="tp-fact-chip" :class="factureFiltre === c.key && 'active'"
                    :aria-pressed="factureFiltre === c.key ? 'true' : 'false'" @click="factureFiltre = c.key">
              <span x-text="c.label"></span><span class="n" x-text="c.count"></span>
            </button>
          </template>
        </div>

        <template x-if="facturesVisibles.length === 0">
          <div class="ik-card" style="text-align:center;color:#888;padding:1.5rem;font-size:0.85rem;">Aucune facture avec ce statut.</div>
        </template>

        <template x-if="facturesVisibles.length > 0">
          <div class="ik-card" style="padding:0;overflow:hidden;">
            <div style="overflow-x:auto;">
              <!-- Five columns so that status and amounts fit the portal width (paid / left under the amount, as in
                   the back-office list; the period under the number). -->
              <table class="ik-table tp-fact-table" style="margin:0;">
                <thead>
                  <tr>
                    <th>N&deg; facture</th>
                    <th><?= e(term('entreprise')) ?></th>
                    <th class="num">Montant</th>
                    <th>Statut</th>
                    <th>Docs</th>
                  </tr>
                </thead>
                <tbody>
                  <template x-for="f in facturesVisibles" :key="f.id">
                    <tr :class="isNewFacture(f) && 'is-new'">
                      <td>
                        <div class="row-name" x-text="f.numero"></div>
                        <div class="row-sub" x-show="f.date_facture" x-text="'Facture du ' + fmtDay(f.date_facture)"></div>
                        <div class="row-sub" data-tp="periode" x-text="'Période : ' + periodeText(f)"></div>
                        <template x-if="isNewFacture(f)"><span class="tp-fact-new">Nouvelle</span></template>
                      </td>
                      <td class="tp-fact-wrap" data-label="<?= e(term('entreprise')) ?>" x-text="f.entreprise_nom || '—'"></td>
                      <td class="num" data-label="Montant">
                        <div style="font-weight:600;" data-tp="montant" x-text="fmtMoney(f.montant_total)"></div>
                        <div class="tp-fact-line" data-tp="paye" :class="f.montant_paye > 0 ? 'tp-fact-paid' : 'tp-fact-zero'" x-text="'Payé : ' + fmtMoney(f.montant_paye)"></div>
                        <div class="tp-fact-line" data-tp="reste" :class="f.reste > 0 ? 'tp-fact-due' : 'tp-fact-zero'" x-text="'Reste : ' + fmtMoney(f.reste)"></div>
                        <div class="row-sub" x-show="f.reste > 0 && f.date_echeance" x-text="'Échéance le ' + fmtDay(f.date_echeance)"></div>
                      </td>
                      <td data-label="Statut">
                        <span class="badge-status" :class="'badge-' + f.statut" x-text="f.statut_label || formatFactureStatut(f.statut)"></span>
                        <div class="row-sub" x-show="f.date_paiement" x-text="'Réglée le ' + fmtDay(f.date_paiement)"></div>
                        <div class="row-sub tp-fact-motif" data-tp="motif" x-show="f.statut === 'rejetee' && f.motif_rejet" style="color:#c62828;white-space:normal;max-width:22rem;"
                             x-text="'Motif : ' + (f.motif_rejet || '')"></div>
                      </td>
                      <td data-label="Documents">
                        <template x-if="f.nb_docs > 0">
                          <button type="button" class="action-btn" title="Voir les pi&egrave;ces justificatives" @click="factureDocs = f"
                                  style="display:inline-flex;align-items:center;gap:0.2rem;color:var(--primary-dark);font-weight:600;">
                            <i class="bx bx-paperclip"></i> <span x-text="f.nb_docs"></span>
                          </button>
                        </template>
                        <template x-if="!(f.nb_docs > 0)">
                          <span style="color:#ccc;">&mdash;</span>
                        </template>
                      </td>
                    </tr>
                  </template>
                </tbody>
              </table>
            </div>
            <div style="padding:0.6rem 1rem;font-size:0.72rem;color:#888;border-top:1px solid #f0f0f0;white-space:normal;">
              <i class="bx bx-info-circle"></i>
              <strong>En attente</strong> : en cours de traitement &middot;
              <strong>Valid&eacute;e</strong> : valid&eacute;e par le gestionnaire, en attente de r&egrave;glement &middot;
              <strong>Partiellement pay&eacute;e</strong> : une partie du montant est r&eacute;gl&eacute;e &middot;
              <strong>Pay&eacute;e</strong> : r&eacute;gl&eacute;e en totalit&eacute;.
            </div>
          </div>
        </template>
      </div>
    </template>

    <!-- Documents of an invoice -->
    <template x-if="factureDocs">
      <div class="ik-modal-overlay" @click.self="factureDocs = null" @keydown.escape.window="factureDocs = null">
        <div class="ik-modal" style="max-width:520px;">
          <div class="ik-modal-header">
            <h3>Pi&egrave;ces justificatives</h3>
            <button type="button" class="close-btn" @click="factureDocs = null">&times;</button>
          </div>
          <div class="ik-modal-body">
            <div style="background:#f8f9fa;border-radius:8px;padding:0.75rem 1rem;margin-bottom:1rem;font-size:0.82rem;">
              <strong x-text="factureDocs.numero"></strong>
              <template x-if="factureDocs.entreprise_nom">
                <span> &mdash; <span x-text="factureDocs.entreprise_nom"></span></span>
              </template>
            </div>
            <template x-if="!(factureDocs.documents || []).length">
              <div style="text-align:center;padding:1.5rem;color:#888;">Aucun document</div>
            </template>
            <div style="display:flex;flex-direction:column;gap:0.4rem;">
              <template x-for="d in (factureDocs.documents || [])" :key="d.id">
                <a class="tp-fact-doc" :href="'/api/tiers-payant/facture-doc/' + encodeURIComponent(d.id)" target="_blank" rel="noopener">
                  <i class="bx bx-file" style="font-size:1.25rem;color:var(--primary);"></i>
                  <span style="flex:1;word-break:break-all;" x-text="d.nom_fichier"></span>
                  <i class="bx bx-link-external" style="color:#888;"></i>
                </a>
              </template>
            </div>
          </div>
          <div class="ik-modal-footer">
            <button type="button" class="btn btn-light" @click="factureDocs = null">Fermer</button>
          </div>
        </div>
      </div>
    </template>
  </div><!-- /module factures -->

</div>

<?php if ($tlcEnabled): ?>
<script src="<?= e($tlcScript . '?v=' . $tlcVersion) ?>"></script>
<?php endif; ?>
<script>
function tiersPayantPortal() {
  const config = window.TP_CONFIG || { typesActe: {}, sousTypes: {}, tariffPolicy: 'signaler', agree: true, today: '', factureStatuts: {}, terms: {} };
  config.ordonnances = config.ordonnances || { role: null, validiteJours: 90, maxLignes: 30, maxQuantite: 999 };
  const newOrdForm = () => ({ prescripteur_nom: '', observations: '', teleconsultation_id: null, lignes: [] });
  config.teleconsultations = config.teleconsultations || { enabled: false, durees: [15, 20, 30, 45, 60], dureeDefaut: 30, ouvertureAvant: 30, maxCompteRendu: 20000 };
  // Next quarter of an hour on the SERVER's clock and time zone (the default time of a new teleconsultation): the
  // browser's own clock may be off or in another time zone.
  const tlcSkew = config.teleconsultations.serverTime ? config.teleconsultations.serverTime * 1000 - Date.now() : 0;
  const nextQuarter = () => {
    const d = new Date(Date.now() + tlcSkew + (config.teleconsultations.utcOffset || 0) * 1000); // read with the UTC getters
    d.setUTCMinutes(Math.ceil((d.getUTCMinutes() + 1) / 15) * 15, 0, 0);
    return { date: d.getUTCFullYear() + '-' + String(d.getUTCMonth() + 1).padStart(2, '0') + '-' + String(d.getUTCDate()).padStart(2, '0'),
      heure: String(d.getUTCHours()).padStart(2, '0') + ':' + String(d.getUTCMinutes()).padStart(2, '0') };
  };
  const newTlcForm = () => {
    const q = nextQuarter();
    return { date: q.date, heure: q.heure, duree_minutes: config.teleconsultations.dureeDefaut, medecin_nom: '', motif: '', lien_externe: '' };
  };
  // The running call (public/js/teleconsultation.js): kept outside Alpine's reactive data (RTCPeerConnection, streams).
  let tlcController = null;
  // Whole number typed in a field ('' / text / decimals → NaN).
  const toInt = v => (typeof v === 'number' ? (Number.isInteger(v) ? v : NaN) : (/^\s*\d+\s*$/.test(String(v ?? '')) ? parseInt(String(v), 10) : NaN));
  const newPecForm = () => ({
    type_acte: 'consultation',
    sous_type_acte: 'maternite_simple',
    acte_id: '',
    date_soins: config.today || new Date().toISOString().split('T')[0],
    motif: '',
    montant_total: 0
  });
  return {
    config,
    today: config.today,

    // Module tab
    module: 'tiers-payant',

    // Search
    searchQuery: '',
    searchResults: [],
    showDropdown: false,
    searching: false,

    // Facturation
    factDateDebut: '',
    factDateFin: '',
    factLoading: false,
    factData: null,
    showSubmitModal: false,
    submittingFact: false,
    submitForm: { entreprises: [], files: [] },
    lastSubmit: null,          // {count, numeros} of the last submission (banner of the Facturation tab)

    // Mes factures (GET /api/tiers-payant/factures): status, paid / remaining, payment date, documents
    factures: [],
    facturesLoaded: false,
    facturesLoading: false,
    facturesError: '',
    facturesSessionExpired: false,
    facturesUpdatedAt: '',
    factureFiltre: '',         // '' = every status
    facturesNouvelles: [],     // ids created by the last submission (highlighted)
    factureDocs: null,         // invoice whose documents are shown
    _facturesSeq: 0,
    _initDone: false,

    // Selected adherent
    selectedAdherent: null,
    coverage: { plafond: 0, consomme: 0, disponible: 0, taux: 70 },
    historique: [],
    loadingCoverage: false,

    // PEC form
    pecForm: newPecForm(),
    pecLoading: false,
    pecError: '',
    pecSuccess: '',

    // Acts of the nomenclature for the chosen type of care (GET /api/tiers-payant/actes), cached per type
    actes: [],
    actesCache: {},
    actesLoading: false,
    acteFilter: '',

    // Ordonnances (tab for prescribers and pharmacies; config.ordonnances.role)
    ordRole: config.ordonnances.role || null,
    ordonnances: [],           // prescriber: the ordonnances it wrote; pharmacy: its dispensings
    ordLoaded: false,
    ordLoading: false,
    ordListError: '',
    _ordSeq: 0,
    ordScope: 'adherent',      // prescriber list: the selected member's, or all
    ordSearch: '',
    ordForm: newOrdForm(),
    _ordKey: 0,
    ordSubmitting: false,
    ordFormError: '',
    ordLast: null,             // last ordonnance created {id, numero, date_expiration}
    medQuery: '',
    medResults: [],
    medSearching: false,
    medDropdown: false,
    _medSeq: 0,
    // Pharmacy: dispensing
    delivNumero: '',
    delivLoading: false,
    delivError: '',
    deliv: null,               // GET /api/tiers-payant/ordonnances/lookup
    delivLignes: {},           // ligne id → {quantite, prix} (fields of the form)
    delivPreview: null,
    delivPreviewLoading: false,
    delivPreviewError: '',
    _delivPreviewTimer: null,
    _delivPreviewSeq: 0,
    delivSubmitting: false,
    delivSubmitError: '',
    delivDone: null,           // last dispensing {pec, ordonnance, receipt_url}

    // Téléconsultation (clinics and hospitals; config.teleconsultations.enabled)
    tlcEnabled: !!config.teleconsultations.enabled,
    tlcList: [],
    tlcLoaded: false,
    tlcLoading: false,
    tlcListError: '',
    _tlcSeq: 0,
    tlcFiltre: '',             // aujourdhui | a_venir | passees | toutes ('' until the first load chooses)
    tlcSearch: '',
    tlcForm: newTlcForm(),
    tlcSubmitting: false,
    tlcFormError: '',
    tlcLast: null,             // last teleconsultation scheduled
    tlcCall: null,             // teleconsultation of the call panel
    tlcBusy: false,
    tlcCloture: null,          // teleconsultation of the closing panel
    tlcCR: '',
    tlcCRSaving: false,
    tlcPecForm: { acte_id: '', montant_total: 0, motif: '' },
    tlcActes: [],
    tlcPreview: null,
    tlcPreviewLoading: false,
    tlcPreviewError: '',
    _tlcPreviewTimer: null,
    _tlcPreviewSeq: 0,
    tlcPecSubmitting: false,
    tlcPecError: '',

    // Exact preview of the shares (GET /api/tiers-payant/lookup)
    preview: null,
    previewLoading: false,
    previewError: '',
    _previewTimer: null,
    _previewSeq: 0,

    get coveragePercent() {
      if (!this.coverage.plafond) return 0;
      return Math.min(100, Math.round(this.coverage.consomme / this.coverage.plafond * 100));
    },

    init() {
      // Alpine calls init() by itself and x-init="init()" calls it again: run it once.
      if (this._initDone) return;
      this._initDone = true;
      this.loadActes();
      // /tiers-payant#factures opens "Mes factures", #ordonnances the Ordonnances tab; the address follows these tabs, so
      // a reload stays on them.
      const hashTabs = ['factures'].concat(this.ordRole ? ['ordonnances'] : [], this.tlcEnabled ? ['teleconsultations'] : []);
      if (location.hash === '#factures') this.openFactures();
      else if (location.hash === '#ordonnances' && this.ordRole) this.openOrdonnances();
      else if (location.hash === '#teleconsultations' && this.tlcEnabled) this.openTeleconsultations();
      // Teleconsultation tab open: the list refreshes every minute (a link that opens shows "Démarrer"), not during a call.
      if (this.tlcEnabled) {
        setInterval(() => {
          if (this.module === 'teleconsultations' && !document.hidden && !this.tlcCall && !this.tlcCloture && !this.tlcLoading) this.loadTeleconsultations();
        }, 60000);
      }
      this.$watch('module', m => {
        try {
          const current = location.hash.replace(/^#/, '');
          if (hashTabs.includes(m) && current !== m) history.replaceState(null, '', '#' + m);
          else if (!hashTabs.includes(m) && hashTabs.includes(current)) history.replaceState(null, '', location.pathname + location.search);
        } catch (e) { /* no history API: the tabs still work */ }
      });
    },

    // ── Acts of the nomenclature ──
    async loadActes() {
      const type = this.pecForm.type_acte;
      if (this.actesCache[type]) { this.actes = this.actesCache[type]; return; }
      this.actes = [];
      this.actesLoading = true;
      try {
        const res = await api('/api/tiers-payant/actes?type_acte=' + encodeURIComponent(type));
        this.actesCache[type] = res.data || [];
        if (this.pecForm.type_acte === type) this.actes = this.actesCache[type];
      } catch (e) {
        this.actes = [];
      }
      this.actesLoading = false;
    },

    // Maternité sub-type sent with the prise en charge: online-contract members only (company plans: none, as before).
    sousTypeEnvoye() {
      return this.pecForm.type_acte === 'maternite' && this.coverage.contrat ? (this.pecForm.sous_type_acte || 'maternite_simple') : '';
    },

    get actesVisibles() {
      const st = this.sousTypeEnvoye();
      const f = (this.acteFilter || '').trim().toLowerCase();
      return this.actes.filter(a => (!st || !a.sous_type_acte || a.sous_type_acte === st)
        && (!f || (a.code + ' ' + a.libelle).toLowerCase().includes(f) || String(a.id) === String(this.pecForm.acte_id)));
    },

    get acteChoisi() {
      return this.actes.find(a => String(a.id) === String(this.pecForm.acte_id)) || null;
    },

    get tarifDepasse() {
      const a = this.acteChoisi;
      return !!(a && a.montant > 0 && (this.pecForm.montant_total || 0) > a.montant);
    },

    get tarifMessage() {
      const a = this.acteChoisi;
      if (!a) return '';
      const base = 'Montant supérieur au tarif de la nomenclature (' + this.fmtMoney(a.montant) + ')';
      if (this.config.tariffPolicy === 'refuser') return base + ' : la prise en charge sera refusée.';
      if (this.config.tariffPolicy === 'plafonner') return base + ' : il sera ramené au tarif.';
      return base + ' : la prise en charge sera signalée au gestionnaire.';
    },

    acteOption(a) {
      return a.code + ' — ' + a.libelle + (a.montant > 0 ? ' — ' + this.fmtMoney(a.montant) : '');
    },

    acteText(p) {
      const code = (p.acte_code || '').trim(), lib = (p.acte_libelle || '').trim();
      return code && lib ? code + ' — ' + lib : (code || lib);
    },

    onTypeChange() {
      this.pecForm.acte_id = '';
      this.acteFilter = '';
      this.loadActes();
      this.schedulePreview();
    },

    onSousTypeChange() {
      const a = this.acteChoisi;
      if (a && a.sous_type_acte && a.sous_type_acte !== this.sousTypeEnvoye()) this.pecForm.acte_id = '';
      this.schedulePreview();
    },

    onActeChange() {
      const a = this.acteChoisi;
      if (a) {
        if (a.sous_type_acte && this.pecForm.type_acte === 'maternite' && this.coverage.contrat) this.pecForm.sous_type_acte = a.sous_type_acte;
        if (a.montant > 0) this.pecForm.montant_total = a.montant;
      }
      this.schedulePreview();
    },

    // ── Exact preview ──
    schedulePreview() {
      clearTimeout(this._previewTimer);
      this._previewTimer = setTimeout(() => this.loadPreview(), 300);
    },

    async loadPreview() {
      if (!this.selectedAdherent || !this.config.agree) { this.preview = null; return; }
      if (!(this.pecForm.montant_total > 0)) { this.preview = null; this.previewError = ''; return; }
      const seq = ++this._previewSeq;
      const params = new URLSearchParams({
        adherent_id: this.selectedAdherent.id,
        type_acte: this.pecForm.type_acte,
        sous_type_acte: this.sousTypeEnvoye(),
        date_soins: this.pecForm.date_soins || '',
        montant: String(Math.round(this.pecForm.montant_total || 0)),
        acte_id: this.pecForm.acte_id || '',
        motif: this.pecForm.motif || ''
      });
      this.previewLoading = true;
      try {
        const res = await api('/api/tiers-payant/lookup?' + params.toString());
        if (seq !== this._previewSeq) return;
        this.preview = res;
        this.previewError = '';
      } catch (e) {
        if (seq !== this._previewSeq) return;
        this.preview = null;
        this.previewError = e.error || 'Aperçu indisponible';
      } finally {
        if (seq === this._previewSeq) this.previewLoading = false;
      }
    },

    async doSearch() {
      const q = this.searchQuery.trim();
      if (q.length < 2) {
        this.searchResults = [];
        this.showDropdown = false;
        return;
      }
      this.searching = true;
      try {
        const res = await api('/api/tiers-payant/search?q=' + encodeURIComponent(q));
        this.searchResults = res.data || [];
        this.showDropdown = true;
      } catch (e) {
        this.searchResults = [];
      }
      this.searching = false;
    },

    async selectAdherent(a) {
      // Another member: the ordonnance being written was for the previous one.
      if (!this.selectedAdherent || Number(this.selectedAdherent.id) !== Number(a.id)) {
        this.ordForm = newOrdForm();
        this.ordFormError = '';
        this.ordLast = null;
        this.ordScope = 'adherent';
      }
      this.showDropdown = false;
      this.searchQuery = a.nom.toUpperCase() + ' ' + a.prenom + ' (' + a.matricule + ')';
      this.selectedAdherent = a;
      this.coverage = { plafond: 0, consomme: 0, disponible: 0, taux: 70 }; // never keep the previous member's contract while this one loads
      this.historique = []; // nor the previous member's history (a failed load would leave it on screen)
      this.loadingCoverage = true;
      this.pecError = '';
      this.pecSuccess = '';
      this.preview = null;
      this.previewError = '';
      this._previewSeq++;

      // Reset form
      this.pecForm = newPecForm();
      this.acteFilter = '';
      this.loadActes();

      try {
        const res = await api('/api/tiers-payant/couverture/' + a.id);
        this.coverage = {
          plafond: res.plafond || 0,
          consomme: res.consomme || 0,
          disponible: res.disponible || 0,
          taux: res.taux || 70,
          contrat: res.contrat || null,
          alertes: res.alertes || []
        };
        this.historique = res.historique || [];
      } catch (e) {
        toast(e.error || 'Erreur lors du chargement', 'error');
      }
      this.loadingCoverage = false;
    },

    async submitPec() {
      this.pecError = '';
      this.pecSuccess = '';

      if (!this.selectedAdherent) {
        this.pecError = "Veuillez d'abord sélectionner un adhérent";
        return;
      }
      if (this.pecForm.montant_total <= 0) {
        this.pecError = 'Le montant doit être supérieur à 0';
        return;
      }
      if (this.pecForm.date_soins && this.today && this.pecForm.date_soins > this.today) {
        this.pecError = 'La date des soins ne peut pas être dans le futur';
        return;
      }

      this.pecLoading = true;
      try {
        const res = await api('/api/tiers-payant/pec', {
          method: 'POST',
          body: {
            adherent_id: this.selectedAdherent.id,
            type_acte: this.pecForm.type_acte,
            // Sub-type only for maternité of online-contract members (delivery or pre/post-natal care: separate lines
            // of the contract); company-plan prises en charge are sent without one, as before.
            sous_type_acte: this.sousTypeEnvoye(),
            acte_id: this.pecForm.acte_id ? Number(this.pecForm.acte_id) : 0,
            date_soins: this.pecForm.date_soins,
            montant_total: this.pecForm.montant_total,
            motif: this.pecForm.motif
          }
        });
        this.pecSuccess = 'Prise en charge ' + res.numero + ' créée avec succès!';
        toast(this.pecSuccess, 'success');
        if (res.signale) toast('Prise en charge signalée au gestionnaire (voir les observations)', 'warning');

        // Open receipt for signature in new window
        if (res.id) {
          window.open('/api/tiers-payant/pec-receipt/' + res.id, '_blank');
        }

        // Refresh coverage and history (also resets the form)
        const success = this.pecSuccess;
        await this.selectAdherent(this.selectedAdherent);
        this.pecSuccess = success;
      } catch (e) {
        this.pecError = e.error || 'Erreur lors de la création';
      }
      this.pecLoading = false;
    },

    formatCategorie(c) {
      const map = { titulaire: 'Titulaire', conjoint: 'Conjoint', enfant: 'Enfant' };
      return map[c] || c;
    },

    formatTypeActe(t) {
      return this.config.typesActe[t] || t;
    },

    formatStatut(s) {
      const map = {
        en_attente: 'En attente', approuvee: 'Approuvée', reglee: 'Réglée',
        rejetee: 'Rejetée', facturee: 'Facturée'
      };
      return map[s] || s;
    },

    fmtMoney(n) { return window.fmtMoney ? fmtMoney(n) : (n || 0).toLocaleString('fr-FR') + ' F'; },
    fmtDate(d) { return window.fmtDate ? fmtDate(d) : d; },

    // ── Facturation ──
    async loadFacturation() {
      this.factLoading = true;
      this.factData = null;
      try {
        const params = new URLSearchParams();
        if (this.factDateDebut) params.set('date_debut', this.factDateDebut);
        if (this.factDateFin) params.set('date_fin', this.factDateFin);
        this.factData = await api('/api/tiers-payant/facturation?' + params.toString());
      } catch(e) {
        toast('Erreur chargement facturation', 'error');
      }
      this.factLoading = false;
    },

    printFacture() {
      const params = new URLSearchParams();
      if (this.factDateDebut) params.set('date_debut', this.factDateDebut);
      if (this.factDateFin) params.set('date_fin', this.factDateFin);
      params.set('format', 'print');
      window.open('/api/tiers-payant/facturation?' + params.toString(), '_blank');
    },

    openSubmitModal() {
      // Pre-select all enterprises by default
      this.submitForm = {
        entreprises: (this.factData?.entreprises || []).map(e => e.entreprise_id),
        files: [],
      };
      this.showSubmitModal = true;
    },

    handleFactDrop(e) {
      const files = Array.from(e.dataTransfer.files);
      this.submitForm.files = [...this.submitForm.files, ...files];
    },

    async submitFacture() {
      if (this.submitForm.entreprises.length === 0) {
        toast((config.terms && config.terms.selectEntreprise) || 'Sélectionnez au moins une entreprise', 'error');
        return;
      }

      if (!confirm('Confirmer la creation de ' + this.submitForm.entreprises.length + ' facture(s) ? Les prestations seront marquees comme facturees.')) {
        return;
      }

      this.submittingFact = true;
      try {
        const fd = new FormData();
        if (this.factDateDebut) fd.append('date_debut', this.factDateDebut);
        if (this.factDateFin) fd.append('date_fin', this.factDateFin);
        for (const eid of this.submitForm.entreprises) {
          fd.append('entreprises[]', eid);
        }
        for (const f of this.submitForm.files) {
          fd.append('documents[]', f);
        }

        const res = await api('/api/tiers-payant/facture-submit', {
          method: 'POST',
          body: fd,
        });

        toast(res.total_factures + ' facture(s) cree(s) avec ' + res.total_documents + ' document(s)', 'success');
        this.showSubmitModal = false;
        this.submitForm = { entreprises: [], files: [] };
        // The new invoices: announced in this tab, highlighted in "Mes factures" (reloaded now)
        const created = Array.isArray(res.factures) ? res.factures : [];
        this.facturesNouvelles = created.map(f => Number(f.id));
        this.lastSubmit = { count: Number(res.total_factures) || created.length, numeros: created.map(f => f.numero).filter(Boolean) };
        this.loadFactures();
        // Refresh facturation data
        this.loadFacturation();
      } catch(e) {
        toast(e.error || 'Erreur', 'error');
      }
      this.submittingFact = false;
    },

    lastSubmitText() {
      const s = this.lastSubmit;
      if (!s) return '';
      const several = s.count > 1;
      const shown = s.numeros.slice(0, 3).join(', ') + (s.numeros.length > 3 ? '…' : '');
      return s.count + (several ? ' factures soumises' : ' facture soumise') + (shown ? ' (' + shown + ')' : '')
        + '. Suivez ' + (several ? 'leur' : 'son') + ' règlement dans « Mes factures ».';
    },

    // ── Ordonnances ──
    openOrdonnances() {
      if (!this.ordRole) return;
      this.module = 'ordonnances';
      this.loadOrdonnances(this.ordLoaded);
    },

    /**
     * Opens the ordonnance form for a member (other modules, e.g. the end of a teleconsultation): `adherent` as the
     * member search returns it ({id, nom, prenom, matricule, entreprise_nom, categorie, statut}), optional
     * teleconsultation id sent with the ordonnance.
     */
    async startOrdonnance(adherent, teleconsultationId = null) {
      if (this.ordRole !== 'prescripteur' || !adherent) return;
      if (!this.selectedAdherent || Number(this.selectedAdherent.id) !== Number(adherent.id)) await this.selectAdherent(adherent);
      this.ordForm = newOrdForm();
      this.ordForm.teleconsultation_id = teleconsultationId ? Number(teleconsultationId) : null;
      this.ordLast = null;
      this.ordFormError = '';
      this.openOrdonnances();
    },

    async loadOrdonnances(force = true) {
      if (!this.ordRole || (this.ordLoaded && !force)) return;
      const seq = ++this._ordSeq;
      this.ordLoading = true;
      this.ordListError = '';
      try {
        const res = await api('/api/tiers-payant/ordonnances');
        if (seq !== this._ordSeq) return;
        this.ordonnances = Array.isArray(res.data) ? res.data : [];
        this.ordLoaded = true;
      } catch (e) {
        if (seq !== this._ordSeq) return;
        this.ordListError = e.status === 401 ? 'Votre session a expiré : reconnectez-vous.' : (e.error || 'Impossible de charger les ordonnances.');
      } finally {
        if (seq === this._ordSeq) this.ordLoading = false;
      }
    },

    get ordonnancesVisibles() {
      const a = this.selectedAdherent;
      const f = (this.ordSearch || '').trim().toLowerCase();
      return this.ordonnances.filter(o => (this.ordScope !== 'adherent' || !a || Number(o.adherent.id) === Number(a.id))
        && (!f || [o.numero, o.adherent.nom, o.adherent.prenom, o.adherent.matricule].join(' ').toLowerCase().includes(f)));
    },

    async searchMedicaments() {
      const q = this.medQuery.trim();
      if (q.length < 2) { this.medResults = []; this.medDropdown = false; return; }
      const seq = ++this._medSeq;
      this.medSearching = true;
      this.medDropdown = true;
      try {
        const res = await api('/api/tiers-payant/medicaments?q=' + encodeURIComponent(q));
        if (seq !== this._medSeq) return;
        this.medResults = res.data || [];
      } catch (e) {
        if (seq !== this._medSeq) return;
        this.medResults = [];
      } finally {
        if (seq === this._medSeq) this.medSearching = false;
      }
    },

    _pushLigne(line) {
      if (this.ordForm.lignes.length >= this.config.ordonnances.maxLignes) {
        toast('Une ordonnance compte ' + this.config.ordonnances.maxLignes + ' lignes au plus', 'error');
        return false;
      }
      this.ordForm.lignes.push(Object.assign({ key: ++this._ordKey, posologie: '', quantite: 1 }, line));
      this.medQuery = '';
      this.medResults = [];
      this.medDropdown = false;
      this.ordFormError = '';
      return true;
    },

    addMedicament(m) {
      if (this.ordForm.lignes.some(l => l.medicament_id === m.id)) {
        toast('Ce médicament est déjà sur l\'ordonnance : modifiez sa quantité', 'warning');
        return;
      }
      this._pushLigne({ medicament_id: m.id, code: m.code, libelle: m.libelle, prix: m.prix || 0 });
    },

    addFreeText() {
      const text = this.medQuery.trim().replace(/\s+/g, ' ');
      if (text.length < 2) return;
      this._pushLigne({ medicament_id: null, code: '', libelle: text.slice(0, 255), prix: 0 });
    },

    addFirstMedicament() {
      if (this.medSearching) return;
      if (this.medResults.length) this.addMedicament(this.medResults[0]);
      else this.addFreeText();
    },

    removeLigne(i) {
      this.ordForm.lignes.splice(i, 1);
    },

    async submitOrdonnance() {
      this.ordFormError = '';
      if (!this.selectedAdherent) { this.ordFormError = "Veuillez d'abord sélectionner un adhérent"; return; }
      if (!this.ordForm.lignes.length) { this.ordFormError = 'Ajoutez au moins un médicament'; return; }
      const max = this.config.ordonnances.maxQuantite;
      const bad = this.ordForm.lignes.find(l => !(toInt(l.quantite) >= 1 && toInt(l.quantite) <= max));
      if (bad) { this.ordFormError = '« ' + bad.libelle + ' » : quantité invalide (1 à ' + max + ')'; return; }
      this.ordSubmitting = true;
      try {
        const res = await api('/api/tiers-payant/ordonnances', {
          method: 'POST',
          body: {
            adherent_id: this.selectedAdherent.id,
            prescripteur_nom: this.ordForm.prescripteur_nom,
            observations: this.ordForm.observations,
            teleconsultation_id: this.ordForm.teleconsultation_id || 0,
            lignes: this.ordForm.lignes.map(l => (l.medicament_id
              ? { medicament_id: l.medicament_id, posologie: l.posologie, quantite: toInt(l.quantite) }
              : { libelle: l.libelle, posologie: l.posologie, quantite: toInt(l.quantite) }))
          }
        });
        this.ordLast = { id: res.id, numero: res.numero, date_expiration: res.date_expiration };
        toast(res.message || ('Ordonnance ' + res.numero + ' créée'), 'success');
        this.printOrdonnance(res);
        this.ordForm = newOrdForm();
        this.loadOrdonnances(true);
      } catch (e) {
        this.ordFormError = e.error || "Erreur lors de la création de l'ordonnance";
      }
      this.ordSubmitting = false;
    },

    printOrdonnance(o) {
      if (o && o.id) window.open('/api/tiers-payant/ordonnance-print/' + encodeURIComponent(o.id), '_blank');
    },

    async cancelOrdonnance(o) {
      if (!confirm('Annuler l\'ordonnance ' + o.numero + ' ? La pharmacie ne pourra plus la délivrer.')) return;
      const motif = prompt('Motif de l\'annulation (facultatif) :', '');
      if (motif === null) return;
      try {
        const res = await api('/api/tiers-payant/ordonnances/' + encodeURIComponent(o.id) + '/annuler', { method: 'POST', body: { motif } });
        toast(res.message || 'Ordonnance annulée', 'success');
      } catch (e) {
        toast(e.error || "Impossible d'annuler l'ordonnance", 'error');
      }
      this.loadOrdonnances(true);
    },

    // ── Téléconsultation ──
    openTeleconsultations() {
      if (!this.tlcEnabled) return;
      this.module = 'teleconsultations';
      this.loadTeleconsultations();
    },

    // From the member card: the scheduling form for this member.
    planTeleconsultation() {
      this.tlcForm = newTlcForm();
      this.tlcFormError = '';
      this.tlcLast = null;
      this.openTeleconsultations();
    },

    async loadTeleconsultations() {
      if (!this.tlcEnabled) return;
      const seq = ++this._tlcSeq;
      this.tlcLoading = true;
      this.tlcListError = '';
      try {
        const res = await api('/api/tiers-payant/teleconsultations');
        if (seq !== this._tlcSeq) return;
        this.tlcList = Array.isArray(res.data) ? res.data : [];
        this.tlcLoaded = true;
        if (!this.tlcFiltre) {
          const c = this.tlcCounts;
          this.tlcFiltre = c.aujourdhui ? 'aujourdhui' : (c.a_venir ? 'a_venir' : 'toutes');
        }
        if (this.tlcCloture) {
          const fresh = this.tlcList.find(t => t.id === this.tlcCloture.id);
          if (fresh) this.tlcCloture = fresh;
        }
      } catch (e) {
        if (seq !== this._tlcSeq) return;
        this.tlcListError = e.status === 401 ? 'Votre session a expiré : reconnectez-vous.' : (e.error || 'Impossible de charger les téléconsultations.');
      } finally {
        if (seq === this._tlcSeq) this.tlcLoading = false;
      }
    },

    // Today / upcoming / past, by the day of the appointment (server date).
    tlcBucket(t) {
      const day = String(t.date_rdv || '').slice(0, 10);
      return day === this.today ? 'aujourdhui' : (day > this.today ? 'a_venir' : 'passees');
    },

    get tlcCounts() {
      const c = { aujourdhui: 0, a_venir: 0, passees: 0, toutes: this.tlcList.length };
      for (const t of this.tlcList) c[this.tlcBucket(t)]++;
      return c;
    },

    get tlcFiltres() {
      const c = this.tlcCounts;
      return [{ key: 'aujourdhui', label: "Aujourd'hui", count: c.aujourdhui }, { key: 'a_venir', label: 'À venir', count: c.a_venir },
        { key: 'passees', label: 'Passées', count: c.passees }, { key: 'toutes', label: 'Toutes', count: c.toutes }];
    },

    get tlcVisibles() {
      const f = (this.tlcSearch || '').trim().toLowerCase();
      const filtre = this.tlcFiltre || 'toutes';
      const rows = this.tlcList.filter(t => (filtre === 'toutes' || this.tlcBucket(t) === filtre)
        && (!f || [t.numero, t.adherent.nom, t.adherent.prenom, t.adherent.matricule, t.medecin_nom, t.motif].join(' ').toLowerCase().includes(f)));
      // Today and upcoming: soonest first; past: most recent first.
      return filtre === 'passees' || filtre === 'toutes' ? rows : rows.slice().sort((a, b) => String(a.date_rdv).localeCompare(String(b.date_rdv)));
    },

    tlcWhen(t) {
      const d = String((t && t.date_rdv) || '');
      return this.fmtDay(d) + (d.length >= 16 ? ' à ' + d.slice(11, 16) : '');
    },

    replaceTlc(row) {
      if (!row) return;
      const i = this.tlcList.findIndex(x => x.id === row.id);
      if (i >= 0) this.tlcList.splice(i, 1, row); else this.tlcList.unshift(row);
      if (this.tlcCloture && this.tlcCloture.id === row.id) this.tlcCloture = row;
      if (this.tlcCall && this.tlcCall.id === row.id) this.tlcCall = row;
    },

    async submitTlc() {
      this.tlcFormError = '';
      if (!this.selectedAdherent) { this.tlcFormError = "Veuillez d'abord sélectionner un adhérent"; return; }
      if (!this.tlcForm.date || !/^\d{2}:\d{2}$/.test(this.tlcForm.heure || '')) { this.tlcFormError = 'Indiquez la date et l\'heure du rendez-vous'; return; }
      const lien = (this.tlcForm.lien_externe || '').trim();
      if (lien && !/^https:\/\/\S+$/i.test(lien)) { this.tlcFormError = 'Le lien externe doit commencer par https://'; return; }
      this.tlcSubmitting = true;
      try {
        const res = await api('/api/tiers-payant/teleconsultations', {
          method: 'POST',
          body: {
            adherent_id: this.selectedAdherent.id,
            date_rdv: this.tlcForm.date + ' ' + this.tlcForm.heure,
            duree_minutes: Number(this.tlcForm.duree_minutes) || this.config.teleconsultations.dureeDefaut,
            motif: this.tlcForm.motif,
            medecin_nom: this.tlcForm.medecin_nom,
            lien_externe: lien
          }
        });
        this.tlcLast = res.teleconsultation || { numero: res.numero };
        toast(res.message || ('Téléconsultation ' + res.numero + ' planifiée'), 'success');
        this.tlcForm = newTlcForm();
        if (res.teleconsultation) {
          this.replaceTlc(res.teleconsultation);
          this.tlcFiltre = this.tlcBucket(res.teleconsultation);
        }
        this.loadTeleconsultations();
      } catch (e) {
        this.tlcFormError = e.error || 'Erreur lors de la planification';
      }
      this.tlcSubmitting = false;
    },

    // The member's link (https://<this site>/visio/<token>) to the clipboard, else shown to be copied by hand.
    async copyLink(t) {
      if (!t || !t.lien_patient) return;
      const url = location.origin + t.lien_patient;
      try {
        await navigator.clipboard.writeText(url);
        toast('Lien patient copié : envoyez-le au patient (SMS, WhatsApp, e-mail)', 'success');
      } catch (e) {
        window.prompt('Copiez le lien du patient :', url);
      }
    },

    async tlcAction(t, action) {
      const questions = {
        annuler: 'Annuler la téléconsultation ' + t.numero + ' ? Le lien du patient ne fonctionnera plus.',
        absent: 'Déclarer le patient absent pour la téléconsultation ' + t.numero + ' ? Elle sera close.',
        terminer: 'Terminer la téléconsultation ' + t.numero + ' ? Le patient ne pourra plus la rejoindre.'
      };
      if (questions[action] && !confirm(questions[action])) return;
      this.tlcBusy = true;
      try {
        const res = await api('/api/tiers-payant/teleconsultations/' + encodeURIComponent(t.id), { method: 'POST', body: { action } });
        this.replaceTlc(res.teleconsultation);
        toast(res.message || 'Enregistré', 'success');
        if (action === 'terminer' && res.teleconsultation) this.openCloture(res.teleconsultation);
      } catch (e) {
        toast(e.error || 'Action impossible', 'error');
        this.loadTeleconsultations();
      }
      this.tlcBusy = false;
    },

    // "Démarrer" / "Rejoindre": marks it started, then opens the call panel (shared call screen).
    async startCall(t) {
      if (!window.TeleconsultCall) { toast('Module vidéo indisponible : rechargez la page', 'error'); return; }
      if (this.tlcCall) return;
      this.tlcBusy = true;
      try {
        const res = await api('/api/tiers-payant/teleconsultations/' + encodeURIComponent(t.id), { method: 'POST', body: { action: 'demarrer' } });
        if (res.teleconsultation) { this.replaceTlc(res.teleconsultation); t = res.teleconsultation; }
      } catch (e) {
        toast(e.error || 'Impossible de démarrer la téléconsultation', 'error');
        this.tlcBusy = false;
        this.loadTeleconsultations();
        return;
      }
      this.tlcBusy = false;
      this.tlcCall = t;
      await this.$nextTick();
      const box = document.getElementById('tp-tlc-call');
      if (!box) return;
      const name = ((t.adherent.prenom || '') + ' ' + (t.adherent.nom || '')).trim();
      tlcController = window.TeleconsultCall.mount(box, {
        signalUrl: '/api/tiers-payant/teleconsultations/' + encodeURIComponent(t.id) + '/signal',
        role: 'prestataire',
        csrf: () => window.CSRF,
        peerLabel: name || 'le patient',
        selfLabel: 'Vous',
        lienExterne: t.lien_externe || null,
        showLeave: false,
        onEnded: () => this.loadTeleconsultations()
      });
    },

    // × of the panel: leaves the call (camera stopped); the teleconsultation stays open, "Rejoindre" comes back to it.
    closeCall() {
      if (tlcController) { tlcController.destroy(); tlcController = null; }
      this.tlcCall = null;
      this.loadTeleconsultations();
    },

    async endCall() {
      const t = this.tlcCall;
      if (!t || !confirm('Terminer la téléconsultation ' + t.numero + ' ? Le patient ne pourra plus la rejoindre.')) return;
      this.tlcBusy = true;
      try {
        const res = await api('/api/tiers-payant/teleconsultations/' + encodeURIComponent(t.id), { method: 'POST', body: { action: 'terminer' } });
        if (tlcController) { tlcController.finish(); tlcController = null; } // ended on the server: no bye to send
        this.tlcCall = null;
        this.replaceTlc(res.teleconsultation);
        toast(res.message || 'Téléconsultation terminée', 'success');
        if (res.teleconsultation) this.openCloture(res.teleconsultation);
      } catch (e) {
        toast(e.error || 'Impossible de terminer la téléconsultation', 'error');
      }
      this.tlcBusy = false;
    },

    // Closing panel: compte rendu, prise en charge (acts of type consultation), ordonnance.
    async openCloture(t) {
      this.tlcCloture = t;
      this.tlcCR = t.compte_rendu || '';
      this.tlcPecForm = { acte_id: '', montant_total: 0, motif: '' };
      this.tlcPecError = '';
      this.tlcPreview = null;
      this.tlcPreviewError = '';
      this._tlcPreviewSeq++;
      if (!this.actesCache.consultation) {
        try {
          const res = await api('/api/tiers-payant/actes?type_acte=consultation');
          this.actesCache.consultation = res.data || [];
        } catch (e) { /* no act list: "Autre (hors nomenclature)" only */ }
      }
      this.tlcActes = this.actesCache.consultation || [];
    },

    async saveCompteRendu() {
      const t = this.tlcCloture;
      if (!t) return;
      this.tlcCRSaving = true;
      try {
        const res = await api('/api/tiers-payant/teleconsultations/' + encodeURIComponent(t.id), { method: 'POST', body: { action: 'compte_rendu', compte_rendu: this.tlcCR } });
        this.replaceTlc(res.teleconsultation);
        toast('Compte rendu enregistré', 'success');
      } catch (e) {
        toast(e.error || "Impossible d'enregistrer le compte rendu", 'error');
      }
      this.tlcCRSaving = false;
    },

    onTlcActeChange() {
      const a = this.tlcActes.find(x => String(x.id) === String(this.tlcPecForm.acte_id));
      if (a && a.montant > 0) this.tlcPecForm.montant_total = a.montant;
      this.scheduleTlcPreview();
    },

    scheduleTlcPreview() {
      clearTimeout(this._tlcPreviewTimer);
      this._tlcPreviewTimer = setTimeout(() => this.loadTlcPreview(), 300);
    },

    // Exact shares (GET /api/tiers-payant/lookup: same computation as the creation, date of care of the consultation).
    async loadTlcPreview() {
      const t = this.tlcCloture;
      if (!t || !this.config.agree || !(this.tlcPecForm.montant_total > 0)) { this.tlcPreview = null; this.tlcPreviewError = ''; return; }
      const seq = ++this._tlcPreviewSeq;
      this.tlcPreviewLoading = true;
      try {
        const params = new URLSearchParams({ adherent_id: t.adherent.id, type_acte: 'consultation', date_soins: t.date_soins || this.today,
          montant: String(Math.round(this.tlcPecForm.montant_total || 0)), acte_id: this.tlcPecForm.acte_id || '',
          motif: this.tlcPecForm.motif || ('Téléconsultation ' + t.numero) });
        const res = await api('/api/tiers-payant/lookup?' + params.toString());
        if (seq !== this._tlcPreviewSeq) return;
        this.tlcPreview = res;
        this.tlcPreviewError = '';
      } catch (e) {
        if (seq !== this._tlcPreviewSeq) return;
        this.tlcPreview = null;
        this.tlcPreviewError = e.error || 'Aperçu indisponible';
      } finally {
        if (seq === this._tlcPreviewSeq) this.tlcPreviewLoading = false;
      }
    },

    async submitTlcPec() {
      const t = this.tlcCloture;
      if (!t) return;
      this.tlcPecError = '';
      if (!(Number.isInteger(this.tlcPecForm.montant_total) && this.tlcPecForm.montant_total > 0)) { this.tlcPecError = 'Le montant doit être un nombre entier supérieur à 0'; return; }
      this.tlcPecSubmitting = true;
      try {
        const res = await api('/api/tiers-payant/teleconsultations/' + encodeURIComponent(t.id), {
          method: 'POST',
          body: { action: 'prise_en_charge', acte_id: this.tlcPecForm.acte_id ? Number(this.tlcPecForm.acte_id) : 0,
            montant_total: this.tlcPecForm.montant_total, motif: this.tlcPecForm.motif }
        });
        toast(res.message || 'Prise en charge créée', 'success');
        if (res.signale) toast('Prise en charge signalée au gestionnaire (voir les observations)', 'warning');
        this.replaceTlc(res.teleconsultation);
        if (res.receipt_url) window.open(res.receipt_url, '_blank');
      } catch (e) {
        this.tlcPecError = e.error || 'Erreur lors de la création de la prise en charge';
        if (e.status === 409) this.loadTeleconsultations();
      }
      this.tlcPecSubmitting = false;
    },

    // "Rédiger une ordonnance": B2's form, for this member, linked to the teleconsultation.
    tlcOrdonnance(t) {
      if (!t) return;
      this.tlcCloture = null;
      this.startOrdonnance(t.adherent, t.id);
    },

    // ── Pharmacy: dispensing ──
    async lookupOrdonnance(keepDone = false) {
      const numero = this.delivNumero.trim();
      if (!numero) return;
      this.delivLoading = true;
      this.delivError = '';
      this.delivSubmitError = '';
      if (!keepDone) this.delivDone = null;
      this.deliv = null;
      this.delivPreview = null;
      this.delivPreviewError = '';
      this._delivPreviewSeq++;
      try {
        const res = await api('/api/tiers-payant/ordonnances/lookup?numero=' + encodeURIComponent(numero));
        const lines = {};
        for (const l of (res.lignes || [])) lines[l.id] = { quantite: String(l.reste), prix: l.prix_reference ? String(l.prix_reference) : '' };
        this.delivLignes = lines; // before deliv: the inputs bind to it
        this.deliv = res;
        this.delivNumero = res.numero;
        this.loadDelivPreview();
      } catch (e) {
        this.delivError = e.status === 401 ? 'Votre session a expiré : reconnectez-vous.' : (e.error || 'Ordonnance introuvable');
      }
      this.delivLoading = false;
    },

    lineTotal(l) {
      const d = this.delivLignes[l.id] || {};
      const q = toInt(d.quantite), p = toInt(d.prix);
      return q > 0 && p > 0 ? q * p : 0;
    },

    get delivTotal() {
      return this.deliv ? this.deliv.lignes.reduce((t, l) => t + this.lineTotal(l), 0) : 0;
    },

    // Price note of a line being dispensed (the server flags the same cases for staff).
    lineFlag(l) {
      const d = this.delivLignes[l.id] || {};
      const q = toInt(d.quantite), p = toInt(d.prix);
      if (!(q > 0)) return '';
      if (!l.prix_reference) return p > 0 ? 'Hors catalogue : prix saisi signalé au gestionnaire' : 'Hors catalogue : saisissez le prix unitaire';
      if (p > l.prix_reference) return 'Supérieur au prix catalogue (' + this.fmtMoney(l.prix_reference) + ') : signalé au gestionnaire';
      return '';
    },

    get delivInvalid() {
      if (!this.deliv) return '';
      let any = false;
      for (const l of this.deliv.lignes) {
        const d = this.delivLignes[l.id] || {};
        const raw = String(d.quantite ?? '').trim();
        const q = raw === '' ? 0 : toInt(raw);
        if (!(q >= 0) || q > l.reste) return '« ' + l.libelle + ' » : quantité à délivrer entre 0 et ' + l.reste;
        if (q > 0) {
          any = true;
          if (!(toInt(d.prix) >= 1)) return '« ' + l.libelle + ' » : prix unitaire requis (montant entier en FCFA)';
        }
      }
      return any ? '' : 'Indiquez au moins une quantité à délivrer';
    },

    scheduleDelivPreview() {
      clearTimeout(this._delivPreviewTimer);
      this._delivPreviewTimer = setTimeout(() => this.loadDelivPreview(), 300);
    },

    async loadDelivPreview() {
      if (!this.deliv || !this.config.agree) { this.delivPreview = null; return; }
      const total = this.delivTotal;
      if (!(total > 0) || this.delivInvalid) { this.delivPreview = null; this.delivPreviewError = ''; return; }
      const seq = ++this._delivPreviewSeq;
      this.delivPreviewLoading = true;
      try {
        const params = new URLSearchParams({ adherent_id: this.deliv.adherent.id, type_acte: 'pharmacie', date_soins: this.today || '',
          montant: String(total), motif: 'Ordonnance ' + this.deliv.numero });
        const res = await api('/api/tiers-payant/lookup?' + params.toString());
        if (seq !== this._delivPreviewSeq) return;
        this.delivPreview = res;
        this.delivPreviewError = '';
      } catch (e) {
        if (seq !== this._delivPreviewSeq) return;
        this.delivPreview = null;
        this.delivPreviewError = e.error || 'Aperçu indisponible';
      } finally {
        if (seq === this._delivPreviewSeq) this.delivPreviewLoading = false;
      }
    },

    async submitDelivrance() {
      const o = this.deliv;
      if (!o || this.delivInvalid) return;
      const lignes = o.lignes.map(l => {
        const d = this.delivLignes[l.id] || {};
        const raw = String(d.quantite ?? '').trim();
        return { ligne_id: l.id, quantite: raw === '' ? 0 : toInt(raw), prix_unitaire: toInt(d.prix) };
      }).filter(x => x.quantite > 0);
      const name = (o.adherent.nom || '').toUpperCase() + ' ' + (o.adherent.prenom || '');
      if (!confirm('Valider la délivrance de ' + lignes.length + ' médicament(s) pour ' + name + ' (' + this.fmtMoney(this.delivTotal) + ') ?')) return;
      this.delivSubmitting = true;
      this.delivSubmitError = '';
      try {
        const res = await api('/api/tiers-payant/ordonnances/' + encodeURIComponent(o.id) + '/delivrer', { method: 'POST', body: { lignes } });
        this.delivDone = res;
        toast(res.message || 'Délivrance enregistrée', 'success');
        if (res.signale) toast('Délivrance signalée au gestionnaire (voir les observations)', 'warning');
        if (res.receipt_url) window.open(res.receipt_url, '_blank');
        this.loadOrdonnances(true);
        if (res.ordonnance && res.ordonnance.statut === 'partiellement_delivree') {
          await this.lookupOrdonnance(true); // what is left, for a later dispensing
        } else {
          this.deliv = null;
          this.delivNumero = '';
        }
      } catch (e) {
        this.delivSubmitError = e.error || 'Erreur lors de la délivrance : rien n\'a été enregistré.';
      }
      this.delivSubmitting = false;
    },

    // ── Mes factures ──
    openFactures() {
      this.module = 'factures';
      this.loadFactures();
    },

    async loadFactures() {
      const seq = ++this._facturesSeq;
      this.facturesLoading = true;
      this.facturesError = '';
      try {
        const res = await api('/api/tiers-payant/factures');
        if (seq !== this._facturesSeq) return;
        this.factures = Array.isArray(res.data) ? res.data : [];
        this.facturesLoaded = true;
        this.facturesSessionExpired = false;
        this.facturesUpdatedAt = new Date().toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });
      } catch (e) {
        if (seq !== this._facturesSeq) return;
        this.facturesSessionExpired = !!(e && e.status === 401);
        if (this.facturesSessionExpired) { // never leave the list of a session that ended on screen
          this.factures = [];
          this.facturesLoaded = false;
        }
        this.facturesError = this.facturesSessionExpired
          ? 'Votre session a expiré : reconnectez-vous pour voir vos factures.'
          : ((e && e.error) || 'Impossible de charger vos factures. Vérifiez votre connexion puis réessayez.');
      } finally {
        if (seq === this._facturesSeq) this.facturesLoading = false;
      }
    },

    get facturesVisibles() {
      return this.factureFiltre ? this.factures.filter(f => f.statut === this.factureFiltre) : this.factures;
    },

    get facturesTotaux() {
      return this.facturesVisibles.reduce((t, f) => ({
        nb: t.nb + 1,
        montant: t.montant + (f.statut === 'rejetee' ? 0 : (Number(f.montant_total) || 0)), // a rejected invoice is not owed
        paye: t.paye + (Number(f.montant_paye) || 0),
        reste: t.reste + (Number(f.reste) || 0)
      }), { nb: 0, montant: 0, paye: 0, reste: 0 });
    },

    get factureFiltres() {
      const labels = this.config.factureStatuts || {};
      return [{ key: '', label: 'Toutes', count: this.factures.length }].concat(Object.keys(labels).map(s => ({
        key: s, label: labels[s], count: this.factures.filter(f => f.statut === s).length
      })));
    },

    isNewFacture(f) {
      return this.facturesNouvelles.includes(Number(f.id));
    },

    formatFactureStatut(s) {
      return (this.config.factureStatuts || {})[s] || s;
    },

    // 'Y-m-d' → dd/mm/yyyy, without going through Date (no time-zone shift of a calendar date)
    fmtDay(d) {
      const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(d || ''));
      return m ? m[3] + '/' + m[2] + '/' + m[1] : (d ? this.fmtDate(d) : '');
    },

    periodeText(f) {
      const a = this.fmtDay(f.periode_debut), b = this.fmtDay(f.periode_fin);
      if (a && b) return a + ' – ' + b;
      if (a) return 'Depuis le ' + a;
      if (b) return "Jusqu'au " + b;
      return '—';
    }
  };
}
</script>
<?php
}
