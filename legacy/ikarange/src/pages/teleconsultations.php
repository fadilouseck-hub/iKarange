<?php
/**
 * Téléconsultations (permission "teleconsultations", read-only): the video consultations scheduled by the clinics and
 * hospitals in the Tiers payant portal. List / search (numero, member, matricule, provider, doctor), filters (status with
 * "expirée" computed, provider, dates), detail (no video, no chat): appointment, duration, times, motif, compte rendu,
 * prise en charge and ordonnances written from it. /teleconsultations?id=N opens a detail, ?q=… prefills the search.
 * API: src/api/teleconsultations/index.php; rules: src/core/Teleconsultations.php.
 */
require_once basePath('src/core/Teleconsultations.php');
$user = requirePermission('teleconsultations');
$pageTitle = 'Téléconsultations';
$activeTab = 'teleconsultations';
require basePath('src/views/layout.php');
$jsonFlags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE;
$canPec = hasPermission('pec');
$canOrd = hasPermission('ordonnances');
?>

<div x-data="teleconsultationsPage()" x-init="init()" id="b3-teleconsultations">
  <style>
    #b3-teleconsultations .row-sub { font-size:0.78rem; color:#888; }
    #b3-teleconsultations .ik-table .row-sub { font-size:0.75rem; color:#999; }
    #b3-teleconsultations .row-name { font-weight:600; color:#1a3a3a; }
    #b3-teleconsultations .b3-num { font-family:monospace; letter-spacing:1px; white-space:nowrap; }
    #b3-teleconsultations .b3-box { background:#f8f9fa; border-radius:8px; padding:0.75rem 1rem; font-size:0.85rem; height:100%; }
    #b3-teleconsultations .b3-label { color:#888; font-size:0.75rem; }
    #b3-teleconsultations .b3-text { white-space:pre-wrap; font-size:0.85rem; color:#333; background:#f8f9fa; border-radius:8px; padding:0.75rem 1rem; }
  </style>

  <div class="alert alert-light border small mb-3" style="font-size:0.8rem;">
    <i class="bx bx-info-circle"></i>
    Les cliniques et h&ocirc;pitaux planifient les t&eacute;l&eacute;consultations depuis le portail Tiers payant&nbsp;; le patient les rejoint par le lien re&ccedil;u
    ou son espace adh&eacute;rent. La vid&eacute;o et la messagerie ne sont jamais enregistr&eacute;es ni affich&eacute;es ici.
  </div>

  <!-- Status chips -->
  <div class="d-flex flex-wrap gap-2 mb-3">
    <button type="button" class="btn btn-sm" :class="filterStatut === '' ? 'btn-primary' : 'btn-light'" @click="setStatut('')">
      Toutes <span class="ms-1" style="font-weight:700;" x-text="totalCompteurs"></span>
    </button>
    <template x-for="(label, key) in statuts" :key="key">
      <button type="button" class="btn btn-sm" :class="filterStatut === key ? 'btn-primary' : 'btn-light'" @click="setStatut(key)" :data-statut="key">
        <span x-text="label"></span> <span class="ms-1" style="font-weight:700;" x-text="compteurs[key] || 0"></span>
      </button>
    </template>
  </div>

  <!-- Filters -->
  <div class="d-flex flex-wrap align-items-end gap-2 mb-3">
    <div class="ik-search" style="flex:1;min-width:240px;">
      <i class="bx bx-search"></i>
      <input type="text" placeholder="N&deg; TLC, adh&eacute;rent, matricule, &eacute;tablissement, m&eacute;decin..." x-model="search" @input.debounce.350ms="page = 1; load()">
    </div>
    <select class="form-select form-select-sm" style="width:auto;min-width:200px;" x-model="filterPrestataire" @change="page = 1; load()">
      <option value="">Tous les &eacute;tablissements</option>
      <template x-for="p in prestataires" :key="p.id">
        <option :value="String(p.id)" x-text="p.nom"></option>
      </template>
    </select>
    <div>
      <label class="form-label mb-0" style="font-size:0.72rem;">Rendez-vous du</label>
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

  <!-- Table -->
  <div class="ik-card" style="overflow-x:auto;">
    <template x-if="loading">
      <div class="text-center py-4"><i class="bx bx-loader-alt bx-spin" style="font-size:2rem;color:#aaa;"></i></div>
    </template>

    <template x-if="!loading && items.length === 0">
      <div class="empty-state">
        <i class="bx bx-video"></i>
        <p x-show="totalCompteurs === 0">Aucune t&eacute;l&eacute;consultation pour le moment.</p>
        <p x-show="totalCompteurs > 0">Aucune t&eacute;l&eacute;consultation ne correspond aux filtres.</p>
      </div>
    </template>

    <template x-if="!loading && items.length > 0">
      <table class="ik-table">
        <thead>
          <tr>
            <th>N&deg; / rendez-vous</th>
            <th>Adh&eacute;rent</th>
            <th>&Eacute;tablissement</th>
            <th>Statut</th>
            <th>Prise en charge</th>
            <th style="width:60px;"></th>
          </tr>
        </thead>
        <tbody>
          <template x-for="item in items" :key="item.id">
            <tr>
              <td>
                <div class="row-name b3-num" x-text="item.numero"></div>
                <div class="row-sub" x-text="fmtDateTime(item.date_rdv) + ' · ' + item.duree_minutes + ' min'"></div>
              </td>
              <td>
                <div class="row-name" x-text="(item.adherent.nom || '') + ' ' + (item.adherent.prenom || '')"></div>
                <div class="row-sub" x-text="(item.adherent.matricule || '') + (item.adherent.entreprise_nom ? ' · ' + item.adherent.entreprise_nom : '')"></div>
              </td>
              <td>
                <div x-text="item.prestataire.nom || '—'"></div>
                <div class="row-sub" x-show="item.medecin_nom" x-text="item.medecin_nom"></div>
              </td>
              <td>
                <span class="badge-status" :class="item.badge" x-text="item.statut_label"></span>
                <div class="row-sub" x-show="item.nb_ordonnances > 0" x-text="item.nb_ordonnances + ' ordonnance(s)'"></div>
              </td>
              <td style="white-space:nowrap;">
                <template x-if="item.pec">
                  <span>
                    <span class="b3-num" x-text="item.pec.numero" style="font-weight:600;"></span>
                    <span class="badge-status ms-1" :class="'badge-' + item.pec.statut" x-text="pecStatut(item.pec.statut)"></span>
                  </span>
                </template>
                <template x-if="!item.pec"><span style="color:#ccc;">&mdash;</span></template>
              </td>
              <td>
                <button class="action-btn view" title="D&eacute;tails" @click="openDetail(item.id)"><i class="bx bx-show"></i></button>
              </td>
            </tr>
          </template>
        </tbody>
      </table>
    </template>

    <div class="d-flex justify-content-between align-items-center mt-3" x-show="!loading && pages > 1" x-cloak>
      <span class="row-sub" x-text="total + ' téléconsultation(s) · page ' + page + ' / ' + pages"></span>
      <div class="d-flex gap-2">
        <button class="btn btn-light btn-sm" :disabled="page <= 1" @click="page--; load()"><i class="bx bx-chevron-left"></i> Pr&eacute;c&eacute;dent</button>
        <button class="btn btn-light btn-sm" :disabled="page >= pages" @click="page++; load()">Suivant <i class="bx bx-chevron-right"></i></button>
      </div>
    </div>
  </div>

  <!-- Detail -->
  <template x-if="detailOpen">
    <div class="ik-modal-overlay" @click.self="closeDetail()" @keydown.escape.window="closeDetail()">
      <div class="ik-modal" style="max-width:820px;">
        <div class="ik-modal-header">
          <h3 x-text="detail ? 'Téléconsultation ' + detail.numero : 'Téléconsultation'"></h3>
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
            <div data-b3="detail">
              <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                <span class="badge-status" :class="detail.badge" x-text="detail.statut_label" style="font-size:0.8rem;padding:0.35rem 0.9rem;"></span>
                <span class="row-sub" x-text="'Rendez-vous le ' + fmtDateTime(detail.date_rdv) + ' · ' + detail.duree_minutes + ' min'"></span>
                <span class="row-sub" x-show="detail.lien_externe" x-cloak>&middot; visioconf&eacute;rence externe</span>
              </div>
              <div class="row g-3 mb-3">
                <div class="col-md-6">
                  <div class="b3-box">
                    <div class="b3-label">Adh&eacute;rent</div>
                    <div class="row-name" x-text="(detail.adherent.nom || '') + ' ' + (detail.adherent.prenom || '')"></div>
                    <div class="row-sub" x-text="detail.adherent.matricule || ''"></div>
                    <div class="row-sub" x-show="detail.adherent.entreprise_nom" x-text="<?= e(termJs('entreprise')) ?> + ' : ' + detail.adherent.entreprise_nom"></div>
                  </div>
                </div>
                <div class="col-md-6">
                  <div class="b3-box">
                    <div class="b3-label">&Eacute;tablissement</div>
                    <div class="row-name" x-text="detail.prestataire.nom || '—'"></div>
                    <div class="row-sub" x-text="(detail.prestataire.type_label || '') + (detail.medecin_nom ? ' · ' + detail.medecin_nom : '')"></div>
                    <div class="row-sub" x-show="detail.utilisateur" x-text="'Planifiée par ' + detail.utilisateur"></div>
                  </div>
                </div>
              </div>
              <div class="row g-3 mb-3" style="font-size:0.85rem;">
                <div class="col-sm-4"><div class="b3-label">D&eacute;but</div><div x-text="detail.started_at ? fmtDateTime(detail.started_at) : '—'"></div></div>
                <div class="col-sm-4"><div class="b3-label">Fin</div><div x-text="detail.ended_at ? fmtDateTime(detail.ended_at) : '—'"></div></div>
                <div class="col-sm-4"><div class="b3-label">Dur&eacute;e effective</div><div x-text="dureeEffective(detail)"></div></div>
              </div>
              <div class="mb-3" x-show="detail.motif">
                <div class="b3-label">Motif</div>
                <div class="b3-text" x-text="detail.motif"></div>
              </div>
              <div class="mb-3">
                <div class="b3-label">Compte rendu</div>
                <div class="b3-text" x-show="detail.compte_rendu" x-text="detail.compte_rendu"></div>
                <div class="row-sub" x-show="!detail.compte_rendu">Aucun compte rendu saisi.</div>
              </div>
              <div class="row g-3">
                <div class="col-md-6">
                  <div class="b3-label mb-1">Prise en charge</div>
                  <template x-if="detail.pec">
                    <span>
<?php if ($canPec): ?>
                      <a :href="'/prises-en-charge/' + detail.pec.id" x-text="detail.pec.numero" style="color:var(--primary-dark);font-weight:600;"></a>
<?php else: ?>
                      <span x-text="detail.pec.numero" style="font-weight:600;"></span>
<?php endif; ?>
                      <span class="badge-status ms-1" :class="'badge-' + detail.pec.statut" x-text="pecStatut(detail.pec.statut)"></span>
                    </span>
                  </template>
                  <div class="row-sub" x-show="!detail.pec">Aucune prise en charge cr&eacute;&eacute;e.</div>
                </div>
                <div class="col-md-6">
                  <div class="b3-label mb-1">Ordonnances</div>
                  <template x-for="o in detail.ordonnances" :key="o.id">
                    <div>
<?php if ($canOrd): ?>
                      <a :href="'/ordonnances?id=' + o.id" class="b3-num" x-text="o.numero" style="color:var(--primary-dark);font-weight:600;"></a>
<?php else: ?>
                      <span class="b3-num" x-text="o.numero" style="font-weight:600;"></span>
<?php endif; ?>
                      <span class="badge-status ms-1" :class="o.badge" x-text="o.statut_label"></span>
                    </div>
                  </template>
                  <div class="row-sub" x-show="detail.ordonnances.length === 0">Aucune ordonnance.</div>
                </div>
              </div>
            </div>
          </template>
        </div>
        <div class="ik-modal-footer">
          <button type="button" class="btn btn-light btn-sm" @click="closeDetail()">Fermer</button>
        </div>
      </div>
    </div>
  </template>
</div>

<script>
function teleconsultationsPage() {
  return {
    statuts: <?= json_encode(Teleconsultations::STATUT_LABELS, $jsonFlags) ?>,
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
      if (id > 0) this.openDetail(id);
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
        const res = await api('/api/teleconsultations?' + params.toString());
        if (seq !== this._seq) return;
        this.items = res.data || [];
        this.total = res.total || 0;
        this.page = res.page || 1;
        this.pages = res.pages || 1;
        this.compteurs = res.compteurs || {};
        this.prestataires = res.prestataires || [];
      } catch (e) {
        if (seq !== this._seq) return;
        toast(e.error || 'Erreur de chargement des téléconsultations', 'error');
      }
      if (seq === this._seq) this.loading = false;
    },

    async openDetail(id) {
      this.detailOpen = true;
      this.detail = null;
      this.detailError = '';
      this.detailLoading = true;
      try {
        this.detail = await api('/api/teleconsultations/' + encodeURIComponent(id));
      } catch (e) {
        this.detailError = e.error || 'Téléconsultation introuvable';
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

    // 'Y-m-d H:i:s' → dd/mm/yyyy HH:MM without going through Date (no time-zone shift)
    fmtDateTime(d) {
      const m = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/.exec(String(d || ''));
      if (!m) return '';
      return m[3] + '/' + m[2] + '/' + m[1] + (m[4] ? ' ' + m[4] + ':' + m[5] : '');
    },

    dureeEffective(t) {
      const parse = s => { const m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2}):(\d{2})/.exec(String(s || '')); return m ? Date.UTC(+m[1], m[2] - 1, +m[3], +m[4], +m[5], +m[6]) : null; };
      const a = parse(t.started_at), b = parse(t.ended_at);
      if (a === null || b === null || b < a) return '—';
      const min = Math.round((b - a) / 60000);
      return min < 1 ? 'moins d\'une minute' : min + ' min';
    },
  };
}
</script>

<?php require basePath('src/views/layout-bottom.php'); ?>
