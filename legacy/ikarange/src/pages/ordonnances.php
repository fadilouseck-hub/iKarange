<?php
/**
 * Ordonnances (permission "ordonnances", read-only): the prescriptions written in the Tiers payant portal and their
 * dispensing by the pharmacies. List / search (numero, member, prescriber, doctor), filters (status, prescriber, dates),
 * detail (lines, dispensings with links to their prises en charge), print. /ordonnances?id=N opens a detail,
 * /ordonnances?q=… prefills the search. API: src/api/ordonnances/index.php; rules: src/core/Ordonnances.php.
 */
require_once basePath('src/core/Ordonnances.php');
$user = requirePermission('ordonnances');
$pageTitle = 'Ordonnances';
$activeTab = 'ordonnances';
require basePath('src/views/layout.php');
$jsonFlags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE;
$canPec = hasPermission('pec');
?>

<div x-data="ordonnancesPage()" x-init="init()" id="b2-ordonnances">
  <style>
    /* .row-sub / .row-name are styled by the layout inside .ik-table only */
    #b2-ordonnances .row-sub { font-size:0.78rem; color:#888; }
    #b2-ordonnances .ik-table .row-sub { font-size:0.75rem; color:#999; }
    #b2-ordonnances .row-name { font-weight:600; color:#1a3a3a; }
    #b2-ordonnances .b2-num { font-family:monospace; letter-spacing:1px; white-space:nowrap; }
  </style>

  <!-- Status chips -->
  <div class="d-flex flex-wrap gap-2 mb-3">
    <button type="button" class="btn btn-sm" :class="filterStatut === '' ? 'btn-primary' : 'btn-light'" @click="setStatut('')">
      Toutes <span class="ms-1" style="font-weight:700;" x-text="totalCompteurs"></span>
    </button>
    <template x-for="(label, key) in statuts" :key="key">
      <button type="button" class="btn btn-sm" :class="filterStatut === key ? 'btn-primary' : 'btn-light'" @click="setStatut(key)">
        <span x-text="label"></span> <span class="ms-1" style="font-weight:700;" x-text="compteurs[key] || 0"></span>
      </button>
    </template>
  </div>

  <!-- Filters -->
  <div class="d-flex flex-wrap align-items-end gap-2 mb-3">
    <div class="ik-search" style="flex:1;min-width:240px;">
      <i class="bx bx-search"></i>
      <input type="text" placeholder="N&deg; d'ordonnance, adh&eacute;rent, matricule, prescripteur..." x-model="search" @input.debounce.350ms="page = 1; load()">
    </div>
    <select class="form-select form-select-sm" style="width:auto;min-width:200px;" x-model="filterPrestataire" @change="page = 1; load()">
      <option value="">Tous les prescripteurs</option>
      <template x-for="p in prestataires" :key="p.id">
        <option :value="String(p.id)" x-text="p.nom"></option>
      </template>
    </select>
    <div>
      <label class="form-label mb-0" style="font-size:0.72rem;">Prescrites du</label>
      <input type="date" class="form-control form-control-sm" x-model="dateDebut" @change="page = 1; load()">
    </div>
    <div>
      <label class="form-label mb-0" style="font-size:0.72rem;">au</label>
      <input type="date" class="form-control form-control-sm" x-model="dateFin" @change="page = 1; load()">
    </div>
    <button type="button" class="btn btn-light btn-sm" x-show="search || filterPrestataire || dateDebut || dateFin || filterStatut" x-cloak @click="resetFilters()">
      <i class="bx bx-x"></i> Effacer les filtres
    </button>
  </div>

  <!-- Staff setting: validity of the ordonnances issued from now on -->
  <div class="ik-card mb-3" id="ordonnances-reglages">
    <div class="d-flex flex-wrap align-items-center gap-2">
      <label for="ord-validite" style="font-weight:600;font-size:0.88rem;margin:0;">Validit&eacute; d'une ordonnance :</label>
      <input id="ord-validite" type="number" class="form-control form-control-sm" style="width:6rem;" min="1" :max="validiteMax"
             x-model.number="validite" :disabled="validiteSaving">
      <span style="font-size:0.88rem;">jours</span>
      <button class="btn btn-primary btn-sm" @click="saveValidite()" :disabled="validiteSaving || validite === validiteSaved">Enregistrer</button>
      <span class="row-sub" x-show="validiteSetting" x-text="validiteSetting ? 'Modifi&eacute; par ' + (validiteSetting.updatedBy || '—') + ' le ' + fmtDateTime(validiteSetting.updatedAt) : ''"></span>
    </div>
    <div class="row-sub mt-1">S'applique aux ordonnances &eacute;mises &agrave; partir de maintenant (la date d'expiration est fix&eacute;e &agrave; l'&eacute;mission).</div>
  </div>

  <!-- Table -->
  <div class="ik-card" style="overflow-x:auto;">
    <template x-if="loading">
      <div class="text-center py-4"><i class="bx bx-loader-alt bx-spin" style="font-size:2rem;color:#aaa;"></i></div>
    </template>

    <template x-if="!loading && items.length === 0">
      <div class="empty-state">
        <i class="bx bx-capsule"></i>
        <p x-show="totalCompteurs === 0">Aucune ordonnance pour le moment. Les cliniques, h&ocirc;pitaux et dentistes les r&eacute;digent depuis le portail Tiers payant&nbsp;; les pharmacies les d&eacute;livrent avec leur num&eacute;ro.</p>
        <p x-show="totalCompteurs > 0">Aucune ordonnance ne correspond aux filtres.</p>
      </div>
    </template>

    <template x-if="!loading && items.length > 0">
      <table class="ik-table">
        <thead>
          <tr>
            <th>N&deg; ordonnance</th>
            <th>Adh&eacute;rent</th>
            <th>Prescripteur</th>
            <th style="text-align:center;">D&eacute;livr&eacute;</th>
            <th>Statut</th>
            <th style="width:90px;">Actions</th>
          </tr>
        </thead>
        <tbody>
          <template x-for="item in items" :key="item.id">
            <tr>
              <td>
                <div class="row-name b2-num" x-text="item.numero"></div>
                <div class="row-sub" x-text="'Le ' + fmtDay(item.date_prescription) + (item.date_expiration ? ' · valable jusqu\'au ' + fmtDay(item.date_expiration) : '')"></div>
              </td>
              <td>
                <div class="row-name" x-text="(item.adherent.nom || '') + ' ' + (item.adherent.prenom || '')"></div>
                <div class="row-sub" x-text="(item.adherent.matricule || '') + (item.adherent.entreprise_nom ? ' · ' + item.adherent.entreprise_nom : '')"></div>
              </td>
              <td>
                <div x-text="item.prestataire.nom || '—'"></div>
                <div class="row-sub" x-show="item.prescripteur_nom" x-text="item.prescripteur_nom"></div>
              </td>
              <td style="text-align:center;white-space:nowrap;">
                <span x-text="item.quantite_delivree + ' / ' + item.quantite_prescrite"></span>
                <div class="row-sub" x-text="item.nb_lignes + ' ligne(s)'"></div>
              </td>
              <td><span class="badge-status" :class="item.badge" x-text="item.statut_label"></span></td>
              <td>
                <button class="action-btn view" title="D&eacute;tails" @click="openDetail(item.id)"><i class="bx bx-show"></i></button>
                <a class="action-btn" title="Imprimer" :href="'/api/tiers-payant/ordonnance-print/' + item.id" target="_blank" rel="noopener"><i class="bx bx-printer"></i></a>
              </td>
            </tr>
          </template>
        </tbody>
      </table>
    </template>

    <div class="d-flex justify-content-between align-items-center mt-3" x-show="!loading && pages > 1" x-cloak>
      <span class="row-sub" x-text="total + ' ordonnance(s) · page ' + page + ' / ' + pages"></span>
      <div class="d-flex gap-2">
        <button class="btn btn-light btn-sm" :disabled="page <= 1" @click="page--; load()"><i class="bx bx-chevron-left"></i> Pr&eacute;c&eacute;dent</button>
        <button class="btn btn-light btn-sm" :disabled="page >= pages" @click="page++; load()">Suivant <i class="bx bx-chevron-right"></i></button>
      </div>
    </div>
  </div>

  <!-- Detail -->
  <template x-if="detailOpen">
    <div class="ik-modal-overlay" @click.self="closeDetail()" @keydown.escape.window="closeDetail()">
      <div class="ik-modal" style="max-width:920px;">
        <div class="ik-modal-header">
          <h3 x-text="detail ? 'Ordonnance ' + detail.numero : 'Ordonnance'"></h3>
          <button class="close-btn" @click="closeDetail()"><i class="bx bx-x"></i></button>
        </div>
        <div class="ik-modal-body">
          <template x-if="detailLoading">
            <div class="text-center py-4"><i class="bx bx-loader-alt bx-spin" style="font-size:1.5rem;color:#aaa;"></i></div>
          </template>
          <template x-if="detailError">
            <div class="alert alert-danger py-2 px-3 small" x-text="detailError"></div>
          </template>
          <template x-if="detail && !detailLoading">
            <div>
              <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                <span class="badge-status" :class="detail.badge" x-text="detail.statut_label" style="font-size:0.8rem;padding:0.35rem 0.9rem;"></span>
                <span class="row-sub" x-text="'Prescrite le ' + fmtDay(detail.date_prescription) + (detail.date_expiration ? ' · valable jusqu\'au ' + fmtDay(detail.date_expiration) : '')"></span>
                <span class="row-sub" x-show="detail.teleconsultation_numero" x-text="'· téléconsultation ' + detail.teleconsultation_numero"></span>
              </div>
              <div class="row g-3 mb-3">
                <div class="col-md-6">
                  <div style="background:#f8f9fa;border-radius:8px;padding:0.75rem 1rem;font-size:0.85rem;height:100%;">
                    <div style="color:#888;font-size:0.75rem;">Adh&eacute;rent</div>
                    <div class="row-name" x-text="(detail.adherent.nom || '') + ' ' + (detail.adherent.prenom || '')"></div>
                    <div class="row-sub" x-text="detail.adherent.matricule || ''"></div>
                    <div class="row-sub" x-show="detail.adherent.entreprise_nom" x-text="<?= e(termJs('entreprise')) ?> + ' : ' + detail.adherent.entreprise_nom"></div>
                  </div>
                </div>
                <div class="col-md-6">
                  <div style="background:#f8f9fa;border-radius:8px;padding:0.75rem 1rem;font-size:0.85rem;height:100%;">
                    <div style="color:#888;font-size:0.75rem;">Prescripteur</div>
                    <div class="row-name" x-text="detail.prestataire.nom || '—'"></div>
                    <div class="row-sub" x-text="(detail.prestataire.type_label || '') + (detail.prescripteur_nom ? ' · ' + detail.prescripteur_nom : '')"></div>
                    <div class="row-sub" x-show="detail.utilisateur" x-text="'Saisie par ' + detail.utilisateur"></div>
                  </div>
                </div>
              </div>

              <h6 style="font-weight:600;font-size:0.9rem;">Prescription</h6>
              <div style="overflow-x:auto;" class="mb-3">
                <table class="ik-table" style="font-size:0.82rem;">
                  <thead><tr><th>M&eacute;dicament</th><th>Posologie</th><th style="text-align:center;">Prescrit</th><th style="text-align:center;">D&eacute;livr&eacute;</th><th style="text-align:center;">Reste</th><th style="text-align:right;">Prix catalogue</th></tr></thead>
                  <tbody>
                    <template x-for="l in detail.lignes" :key="l.id">
                      <tr>
                        <td>
                          <div x-text="l.libelle"></div>
                          <div class="row-sub" x-text="l.medicament_code ? l.medicament_code : 'Hors catalogue'"></div>
                        </td>
                        <td x-text="l.posologie || '—'"></td>
                        <td style="text-align:center;" x-text="l.quantite_prescrite"></td>
                        <td style="text-align:center;" x-text="l.quantite_delivree"></td>
                        <td style="text-align:center;" x-text="l.reste"></td>
                        <td style="text-align:right;white-space:nowrap;" x-text="l.prix_unitaire ? fmtMoney(l.prix_unitaire) : '—'"></td>
                      </tr>
                    </template>
                  </tbody>
                </table>
              </div>

              <h6 style="font-weight:600;font-size:0.9rem;">D&eacute;livrances</h6>
              <template x-if="detail.delivrances.length === 0">
                <div class="row-sub mb-3">Aucune d&eacute;livrance pour le moment.</div>
              </template>
              <template x-if="detail.delivrances.length > 0">
                <div style="overflow-x:auto;" class="mb-3">
                  <table class="ik-table" style="font-size:0.82rem;">
                    <thead><tr><th>Date</th><th>Pharmacie</th><th>M&eacute;dicament</th><th style="text-align:right;">Qt&eacute; &times; prix</th><th style="text-align:right;">Montant</th><th>Prise en charge</th></tr></thead>
                    <tbody>
                      <template x-for="d in detail.delivrances" :key="d.id">
                        <tr>
                          <td x-text="fmtDateTime(d.date)"></td>
                          <td>
                            <div x-text="d.pharmacie || '—'"></div>
                            <div class="row-sub" x-show="d.utilisateur" x-text="d.utilisateur"></div>
                          </td>
                          <td x-text="d.libelle"></td>
                          <td style="text-align:right;white-space:nowrap;" x-text="d.quantite + ' × ' + fmtMoney(d.prix_unitaire)"></td>
                          <td style="text-align:right;white-space:nowrap;" x-text="fmtMoney(d.montant)"></td>
                          <td style="white-space:nowrap;">
                            <template x-if="d.pec">
                              <span>
<?php if ($canPec): ?>
                                <a :href="'/prises-en-charge/' + d.pec.id" x-text="d.pec.numero" style="color:var(--primary-dark);font-weight:600;"></a>
<?php else: ?>
                                <span x-text="d.pec.numero" style="font-weight:600;"></span>
<?php endif; ?>
                                <span class="badge-status ms-1" :class="'badge-' + d.pec.statut" x-text="pecStatut(d.pec.statut)"></span>
                              </span>
                            </template>
                          </td>
                        </tr>
                      </template>
                    </tbody>
                  </table>
                </div>
              </template>

              <template x-if="detail.observations">
                <div style="font-size:0.82rem;color:#555;white-space:pre-wrap;"><strong>Observations :</strong> <span x-text="detail.observations"></span></div>
              </template>
            </div>
          </template>
        </div>
        <div class="ik-modal-footer">
          <a class="btn btn-outline-primary btn-sm" x-show="detail" :href="detail ? '/api/tiers-payant/ordonnance-print/' + detail.id : '#'" target="_blank" rel="noopener">
            <i class="bx bx-printer"></i> Imprimer
          </a>
          <button type="button" class="btn btn-light btn-sm" @click="closeDetail()">Fermer</button>
        </div>
      </div>
    </div>
  </template>
</div>

<script>
function ordonnancesPage() {
  return {
    validite: 90,
    validiteSaved: 90,
    validiteMax: 730,
    validiteSetting: null,
    validiteSaving: false,
    statuts: <?= json_encode(Ordonnances::STATUT_LABELS, $jsonFlags) ?>,
    loading: true,
    items: [],
    total: 0,
    page: 1,
    pages: 1,
    compteurs: {},
    prestataires: [],
    search: '',
    filterStatut: '',
    filterPrestataire: '',
    dateDebut: '',
    dateFin: '',
    _seq: 0,
    _initDone: false,

    detailOpen: false,
    detail: null,
    detailLoading: false,
    detailError: '',

    get totalCompteurs() {
      return Object.values(this.compteurs || {}).reduce((s, n) => s + (Number(n) || 0), 0);
    },

    init() {
      if (this._initDone) return; // Alpine calls init() by itself, and x-init calls it again
      this._initDone = true;
      const params = new URLSearchParams(location.search);
      if (params.get('q')) this.search = params.get('q').slice(0, 100);
      const id = parseInt(params.get('id') || '', 10);
      this.load();
      this.loadValidite();
      if (id > 0) this.openDetail(id);
    },

    async loadValidite() {
      try {
        const res = await api('/api/ordonnances/reglages');
        this.validite = this.validiteSaved = res.validiteJours;
        this.validiteMax = res.max;
        this.validiteSetting = res.setting;
      } catch (e) { /* the list still works */ }
    },

    async saveValidite() {
      this.validiteSaving = true;
      try {
        await api('/api/ordonnances/reglages', { method: 'POST', body: { validiteJours: this.validite } });
        toast('Validité enregistrée');
        await this.loadValidite();
      } catch (e) {
        toast(e.error || 'Erreur', 'error');
      }
      this.validiteSaving = false;
    },

    setStatut(key) {
      this.filterStatut = key;
      this.page = 1;
      this.load();
    },

    resetFilters() {
      this.search = '';
      this.filterStatut = '';
      this.filterPrestataire = '';
      this.dateDebut = '';
      this.dateFin = '';
      this.page = 1;
      this.load();
    },

    async load() {
      const seq = ++this._seq;
      this.loading = true;
      try {
        const params = new URLSearchParams({ page: String(this.page) });
        if (this.search.trim()) params.set('q', this.search.trim());
        if (this.filterStatut) params.set('statut', this.filterStatut);
        if (this.filterPrestataire) params.set('prestataire_id', this.filterPrestataire);
        if (this.dateDebut) params.set('date_debut', this.dateDebut);
        if (this.dateFin) params.set('date_fin', this.dateFin);
        const res = await api('/api/ordonnances?' + params.toString());
        if (seq !== this._seq) return;
        this.items = res.data || [];
        this.total = res.total || 0;
        this.page = res.page || 1;
        this.pages = res.pages || 1;
        this.compteurs = res.compteurs || {};
        this.prestataires = res.prestataires || [];
      } catch (e) {
        if (seq !== this._seq) return;
        toast(e.error || 'Erreur de chargement des ordonnances', 'error');
      }
      if (seq === this._seq) this.loading = false;
    },

    async openDetail(id) {
      this.detailOpen = true;
      this.detail = null;
      this.detailError = '';
      this.detailLoading = true;
      try {
        this.detail = await api('/api/ordonnances/' + encodeURIComponent(id));
      } catch (e) {
        this.detailError = e.error || 'Ordonnance introuvable';
      }
      this.detailLoading = false;
    },

    closeDetail() {
      this.detailOpen = false;
      this.detail = null;
    },

    pecStatut(s) {
      return ({ en_attente: 'En attente', approuvee: 'Approuvée', reglee: 'Réglée', rejetee: 'Rejetée', facturee: 'Facturée' })[s] || s;
    },

    // 'Y-m-d' → dd/mm/yyyy without going through Date (no time-zone shift)
    fmtDay(d) {
      const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(d || ''));
      return m ? m[3] + '/' + m[2] + '/' + m[1] : '';
    },

    fmtDateTime(d) {
      const m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(String(d || ''));
      return m ? m[3] + '/' + m[2] + '/' + m[1] + ' ' + m[4] + ':' + m[5] : this.fmtDay(d);
    },
  };
}
</script>

<?php require basePath('src/views/layout-bottom.php'); ?>
