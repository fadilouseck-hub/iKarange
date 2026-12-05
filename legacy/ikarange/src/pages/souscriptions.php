<?php
$user = requireAuth();
if (!hasPermission('souscriptions')) {
    redirect('/');
}
$pageTitle = 'Souscriptions';
$activeTab = 'souscriptions';
require basePath('src/views/layout.php');
?>

<style>
  .row-sub { font-size:0.75rem; color:#999; }
  .row-name { font-weight:600; color:#1a3a3a; }
  .sub-nav { display:flex; gap:0.5rem; flex-wrap:wrap; margin-bottom:1rem; }
  .sub-banner { border-radius:10px; padding:0.75rem 1rem; font-size:0.85rem; margin-bottom:1rem; display:flex; gap:0.6rem; align-items:flex-start; }
  .sub-banner i { font-size:1.2rem; line-height:1.1; }
  .sub-banner.warn { background:#fff8e1; border:1px solid #ffe082; color:#7a5300; }
  .sub-banner.danger { background:#fce4ec; border:1px solid #f8bbd0; color:#8e1b3a; }
  .badge-dec-standard { background:#e6f9f1; color:#15803d; }
  .badge-dec-surcharge { background:#fff3e0; color:#e65100; }
  .badge-dec-review { background:#e3f2fd; color:#1565c0; }
  .badge-dec-ineligible { background:#fce4ec; color:#c62828; }
  .badge-st-draft { background:#eceff1; color:#546e7a; }
  .badge-st-submitted { background:#fff3e0; color:#e65100; }
  .badge-st-info_requested { background:#fff8e1; color:#f57f17; }
  .badge-st-approved { background:#e3f2fd; color:#1565c0; }
  .badge-st-active { background:#e6f9f1; color:#15803d; }
  .badge-st-rejected { background:#fce4ec; color:#c62828; }
  .badge-st-cancelled { background:#eceff1; color:#78909c; }
  .sub-count { padding:1rem; }
  .sub-count.active { outline:2px solid var(--primary); }
  .sub-count .stat-label { padding-right:38px; min-height:2.1em; line-height:1.15; }
  .sub-count .stat-icon { width:32px; height:32px; top:1rem; right:1rem; font-size:1rem; }
  .sub-queue td, .sub-queue th { padding:0.6rem 0.7rem !important; }
  .sub-queue .row-sub { font-size:0.74rem; }
  .sub-row { cursor:pointer; }
</style>

<div x-data="subscriptionsQueue()" x-init="init()">

  <div class="sub-nav">
    <a class="btn btn-sm btn-primary" href="/souscriptions"><i class="bx bx-list-ul"></i> Demandes</a>
    <a class="btn btn-sm btn-light" href="/baremes-cotation"><i class="bx bx-calculator"></i> Bar&egrave;mes de cotation</a>
    <a class="btn btn-sm btn-light" href="/ajustement-annuel"><i class="bx bx-line-chart"></i> Ajustement annuel</a>
  </div>

  <template x-if="loaded && !matrix.loaded">
    <div class="sub-banner danger">
      <i class="bx bx-error"></i>
      <div><strong>Matrice de tarification non charg&eacute;e : les demandes partent toutes en &eacute;tude.</strong>
        Aucune majoration n'est calcul&eacute;e automatiquement.
        <a href="/baremes-cotation#matrice">Charger la matrice</a></div>
    </div>
  </template>
  <template x-if="loaded && provisional">
    <div class="sub-banner warn">
      <i class="bx bx-info-circle"></i>
      <div><strong>Tarifs provisoires.</strong> Au moins une formule active utilise un bar&egrave;me provisoire : les primes
        affich&eacute;es aux demandeurs portent la mention &laquo; Tarif provisoire &raquo;.
        <a href="/baremes-cotation">Saisir les bar&egrave;mes de l'assureur</a></div>
    </div>
  </template>

  <!-- Counts per status -->
  <div class="row g-3 mb-3">
    <template x-for="card in cards" :key="card.status">
      <div class="col-6 col-md-4 col-xl-2">
        <div class="stat-card sub-count" style="cursor:pointer;" :class="{ active: status === card.status }" @click="filterStatus(card.status)">
          <div class="stat-label" x-text="card.label"></div>
          <div class="stat-value" x-text="counts[card.status] || 0" :style="card.alert && counts[card.status] ? 'color:#e65100' : ''"></div>
          <div class="stat-icon" :style="'background:' + card.bg + ';color:' + card.fg"><i :class="card.icon"></i></div>
        </div>
      </div>
    </template>
  </div>

  <!-- Toolbar -->
  <div style="display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap;margin-bottom:1rem;">
    <div class="ik-search" style="flex:1;min-width:260px;max-width:420px;">
      <i class="bx bx-search"></i>
      <input type="text" placeholder="N&deg; de demande, nom, e-mail..." x-model="search" @input.debounce.350ms="load()">
    </div>
    <select class="form-select form-select-sm" style="width:auto;" x-model="status" @change="load()">
      <option value="">Toutes (sauf brouillons)</option>
      <option value="open">&Agrave; traiter (en &eacute;tude, infos demand&eacute;es, paiement attendu)</option>
      <template x-for="(label, code) in statusLabels" :key="code"><option :value="code" x-text="label"></option></template>
    </select>
    <span class="row-sub" style="margin-left:auto;" x-show="loaded" x-text="rows.length + ' demande(s)'"></span>
  </div>

  <div class="ik-card" style="padding:0;overflow-x:auto;">
    <template x-if="loading && !loaded">
      <div class="text-center py-5"><i class="bx bx-loader-alt bx-spin" style="font-size:2rem;color:#aaa;"></i></div>
    </template>
    <template x-if="loaded && rows.length === 0">
      <div class="empty-state"><i class="bx bx-file-find"></i><p>Aucune demande</p></div>
    </template>
    <template x-if="rows.length > 0">
      <table class="ik-table sub-queue">
        <thead>
          <tr>
            <th>Demande</th><th>Demandeur</th><th>B&eacute;n&eacute;f.</th><th>Formule</th><th>Estimation</th>
            <th>Proposition</th><th>Statut</th><th>Dates</th>
          </tr>
        </thead>
        <tbody>
          <template x-for="r in rows" :key="r.id">
            <tr class="sub-row" @click="open(r)">
              <td>
                <a class="row-name" style="white-space:nowrap;text-decoration:none;" :href="'/souscriptions/' + r.id" @click.stop x-text="r.number"></a>
                <div class="row-sub" x-text="'Créée le ' + fmtDate(r.createdAt)"></div>
              </td>
              <td>
                <div class="row-name" x-text="r.applicant"></div>
                <div class="row-sub" x-text="r.email || ''"></div>
              </td>
              <td x-text="r.members"></td>
              <td x-text="r.formula || '—'"></td>
              <td style="font-weight:600;white-space:nowrap;" x-text="r.totalPremium !== null ? fmtMoney(r.totalPremium) : '—'"></td>
              <td>
                <template x-if="r.decision">
                  <span class="badge-status" :class="'badge-dec-' + r.decision" x-text="decisionLabels[r.decision] || r.decision"></span>
                </template>
                <template x-if="!r.decision"><span class="row-sub">—</span></template>
              </td>
              <td><span class="badge-status" :class="'badge-st-' + r.status" x-text="r.statusLabel"></span>
                <template x-if="r.heldAmount > 0"><div><span class="badge-status" style="background:#e3f2fd;color:#1565c0;" x-text="'Paiement en attente : ' + fmtMoney(r.heldAmount)"></span></div></template>
                <template x-if="r.refundDue > 0"><div><span class="badge-status" style="background:#fce4ec;color:#c62828;" x-text="'Remboursement à effectuer : ' + fmtMoney(r.refundDue)"></span></div></template>
              </td>
              <td class="row-sub" style="white-space:nowrap;">
                <div x-show="r.submittedAt" :title="fmtDateTime(r.submittedAt)" x-text="'Envoyée ' + fmtDay(r.submittedAt)"></div>
                <div x-show="r.decidedAt" :title="fmtDateTime(r.decidedAt)" x-text="'Décidée ' + fmtDay(r.decidedAt)"></div>
              </td>
            </tr>
          </template>
        </tbody>
      </table>
    </template>
  </div>
</div>

<script>
function subscriptionsQueue() {
  return {
    loading: false,
    loaded: false,
    rows: [],
    counts: {},
    matrix: { loaded: true, version: null },
    provisional: false,
    search: '',
    status: '',
    statusLabels: {
      submitted: "En cours d'étude", info_requested: 'Informations demandées', approved: 'Acceptée — en attente de paiement',
      active: 'Contrat actif', rejected: 'Refusée', cancelled: 'Annulée', draft: 'Brouillon', refund: 'Remboursement à effectuer',
    },
    decisionLabels: { standard: 'Standard', surcharge: 'Majoration / exclusion', review: 'Étude', ineligible: 'Inéligible' },
    cards: [
      { status: 'submitted',      label: 'À étudier',              icon: 'bx bx-time-five',     bg: '#fff3e0', fg: '#e65100', alert: true },
      { status: 'info_requested', label: 'Infos demandées',        icon: 'bx bx-help-circle',   bg: '#fff8e1', fg: '#f57f17' },
      { status: 'approved',       label: 'Paiement attendu',       icon: 'bx bx-credit-card',   bg: '#e3f2fd', fg: '#1565c0' },
      { status: 'active',         label: 'Contrats actifs',        icon: 'bx bx-check-shield',  bg: '#e6f9f1', fg: '#15803d' },
      { status: 'rejected',       label: 'Refusées',               icon: 'bx bx-x-circle',      bg: '#fce4ec', fg: '#c62828' },
      { status: 'cancelled',      label: 'Annulées',               icon: 'bx bx-minus-circle',  bg: '#eceff1', fg: '#78909c' },
      { status: 'refund',         label: 'Remboursements à effectuer', icon: 'bx bx-undo',      bg: '#fce4ec', fg: '#ad1457', alert: true },
    ],

    init() {
      const params = new URLSearchParams(location.search);
      this.status = params.get('status') || '';
      this.search = params.get('search') || '';
      this.load();
    },

    async load() {
      this.loading = true;
      const query = new URLSearchParams();
      if (this.status) query.set('status', this.status);
      if (this.search.trim()) query.set('search', this.search.trim());
      const qs = query.toString();
      history.replaceState(null, '', '/souscriptions' + (qs ? '?' + qs : ''));
      try {
        const res = await api('/api/souscriptions' + (qs ? '?' + qs : ''));
        this.rows = res.data || [];
        this.counts = res.counts || {};
        this.matrix = res.matrix || { loaded: false };
        this.provisional = !!res.provisionalPricing;
      } catch (e) {
        toast(e.error || 'Erreur de chargement', 'error');
      }
      this.loading = false;
      this.loaded = true;
    },

    filterStatus(status) {
      this.status = this.status === status ? '' : status;
      this.load();
    },

    open(r) { location.href = '/souscriptions/' + r.id; },
    /** dd/mm/yyyy of a Y-m-d (or "Y-m-d H:i:s") value, without any time-zone shift. */
    fmtDate(d) {
      const m = String(d || '').match(/^(\d{4})-(\d{2})-(\d{2})/);
      return m ? m[3] + '/' + m[2] + '/' + m[1] : '';
    },

    fmtDay(d) {
      if (!d) return '';
      const date = new Date(d.replace(' ', 'T') + 'Z');
      return isNaN(date) ? d : date.toLocaleDateString('fr-FR');
    },
    fmtDateTime(d) {
      if (!d) return '';
      const date = new Date(d.replace(' ', 'T') + 'Z');
      return isNaN(date) ? d : date.toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short' });
    },
  };
}
</script>

<?php require basePath('src/views/layout-bottom.php'); ?>
