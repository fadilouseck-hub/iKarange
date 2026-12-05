<?php
/**
 * Nomenclature des actes (permission "nomenclature"): the organization's medical acts with their tariff, used by the
 * "Acte" field of the prises en charge (provider portal and back-office). List / search / filter, add / edit,
 * activate / deactivate (an act used by a prise en charge is never deleted), import from Excel or CSV with a preview,
 * export and template. Rules and file format: src/core/ActesMedicaux.php; APIs: src/api/actes/*.
 */
require_once basePath('src/core/TiersPayant.php');
$user = requirePermission('nomenclature');
$pageTitle = 'Nomenclature des actes';
$activeTab = 'nomenclature';
require basePath('src/views/layout.php');
$jsonFlags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE;
?>

<div x-data="nomenclaturePage()" x-init="load(); loadPolicy()">

  <!-- Toolbar -->
  <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div class="d-flex align-items-center gap-2 flex-wrap" style="flex:1;">
      <div class="ik-search">
        <i class="bx bx-search"></i>
        <input type="text" placeholder="Rechercher par code ou libell&eacute;..." x-model="search" @input.debounce.350ms="page = 1; load()">
      </div>
      <select class="form-select form-select-sm" style="width:auto;min-width:160px;" x-model="filterType" @change="page = 1; load()">
        <option value="">Tous les types d'acte</option>
        <template x-for="(label, key) in types" :key="key">
          <option :value="key" x-text="label"></option>
        </template>
      </select>
      <select class="form-select form-select-sm" style="width:auto;min-width:130px;" x-model="filterStatut" @change="page = 1; load()">
        <option value="actif">Actifs</option>
        <option value="inactif">Inactifs</option>
        <option value="">Tous</option>
      </select>
    </div>
    <div class="d-flex align-items-center gap-2 flex-wrap">
      <label class="btn btn-light btn-sm" style="margin:0;" :class="{ disabled: importing }">
        <i class="bx" :class="importing ? 'bx-loader-alt bx-spin' : 'bx-upload'"></i> Importer un fichier Excel/CSV
        <input type="file" accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv" style="display:none;"
               :disabled="importing" @change="chooseFile($event)">
      </label>
      <template x-if="compteurs.total > 0">
        <span class="d-flex gap-2">
          <a class="btn btn-light btn-sm" href="/api/actes/export?format=xlsx"><i class="bx bx-download"></i> Exporter (Excel)</a>
          <a class="btn btn-light btn-sm" href="/api/actes/export?format=csv" title="Exporter (CSV, s&eacute;parateur ;)"><i class="bx bx-download"></i> CSV</a>
        </span>
      </template>
      <a class="btn btn-light btn-sm" href="/api/actes/export?format=xlsx&amp;modele=1" title="Fichier vide avec les en-t&ecirc;tes attendus, &agrave; remplir puis importer">
        <i class="bx bx-file-blank"></i> T&eacute;l&eacute;charger le mod&egrave;le
      </a>
      <button class="btn btn-primary btn-sm" @click="openCreate()">
        <i class="bx bx-plus"></i> Nouvel acte
      </button>
    </div>
  </div>

  <div class="row-sub mb-2">
    <span x-text="compteurs.actifs + ' acte(s) actif(s)'"></span><span x-show="compteurs.inactifs > 0" x-text="' · ' + compteurs.inactifs + ' inactif(s)'"></span>.
    Formats accept&eacute;s : Excel (.xlsx) ou CSV (s&eacute;parateur ;), colonnes <strong>Code</strong>, <strong>Libell&eacute;</strong>,
    <strong>Type d'acte</strong>, <strong>Sous-type</strong> (maternit&eacute;, facultatif), <strong>Tarif (FCFA)</strong>, <strong>Actif</strong> (facultatif).
    Un code d&eacute;j&agrave; pr&eacute;sent est mis &agrave; jour.
  </div>

  <!-- Fictional test acts (codes TEST-…): switched off once the insurer's list is imported -->
  <template x-if="compteurs.test_actifs > 0">
    <div class="alert alert-warning py-2 px-3 small d-flex flex-wrap align-items-center justify-content-between gap-2" id="actes-test">
      <span><i class="bx bx-test-tube"></i>
        <strong x-text="compteurs.test_actifs + ' acte(s) de test actif(s)'"></strong> (codes <code>TEST-</code>, tarifs fictifs).
        D&eacute;sactivez-les apr&egrave;s l'import de la nomenclature r&eacute;elle de l'assureur.</span>
      <button class="btn btn-sm btn-outline-danger" @click="deactivateTest()" :disabled="deactivatingTest">
        <i class="bx bx-block"></i> D&eacute;sactiver les codes TEST-
      </button>
    </div>
  </template>

  <!-- Staff rule: amount above the act's tariff (every prise en charge form) -->
  <div class="ik-card mb-3" id="nomenclature-politique">
    <div class="d-flex flex-wrap align-items-center gap-2">
      <label for="tp-tariff-policy" style="font-weight:600;font-size:0.88rem;margin:0;">Montant sup&eacute;rieur au tarif de l'acte :</label>
      <select id="tp-tariff-policy" class="form-select form-select-sm" style="width:auto;min-width:260px;" x-model="policy" :disabled="policySaving">
        <template x-for="(label, key) in policyLabels" :key="key">
          <option :value="key" x-text="label" :selected="key === policy"></option>
        </template>
      </select>
      <button class="btn btn-primary btn-sm" @click="savePolicy()" :disabled="policySaving || policy === policySaved">Enregistrer</button>
      <span class="row-sub" x-show="policySetting" x-text="policySetting ? 'Modifi&eacute; par ' + (policySetting.updatedBy || '—') + ' le ' + fmtDateTime(policySetting.updatedAt) : ''"></span>
    </div>
    <div class="row-sub mt-1">S'applique aux prises en charge saisies au back-office, sur le portail prestataire et apr&egrave;s une t&eacute;l&eacute;consultation.
      &laquo; Signaler &raquo; accepte le montant et l'indique au gestionnaire dans les observations.</div>
  </div>

  <!-- Table -->
  <div class="ik-card" style="overflow-x:auto;">
    <template x-if="loading">
      <div class="text-center py-4"><i class="bx bx-loader-alt bx-spin" style="font-size:2rem;color:#aaa;"></i></div>
    </template>

    <template x-if="!loading && items.length === 0">
      <div class="empty-state">
        <i class="bx bx-list-check"></i>
        <p x-show="compteurs.total === 0">
          La nomenclature est vide. Importez la liste des actes (Excel ou CSV, voir le mod&egrave;le) ou ajoutez-les un par un.<br>
          Tant qu'elle est vide, les prestataires choisissent &laquo; Autre (hors nomenclature) &raquo; et saisissent le montant.
        </p>
        <p x-show="compteurs.total > 0">Aucun acte ne correspond &agrave; la recherche.</p>
      </div>
    </template>

    <template x-if="!loading && items.length > 0">
      <table class="ik-table">
        <thead>
          <tr>
            <th>Code</th>
            <th>Libell&eacute;</th>
            <th>Type d'acte</th>
            <th style="text-align:right;">Tarif</th>
            <th style="text-align:right;" title="Prises en charge qui utilisent cet acte">PEC</th>
            <th>Statut</th>
            <th style="width:120px;">Actions</th>
          </tr>
        </thead>
        <tbody>
          <template x-for="item in items" :key="item.id">
            <tr>
              <td><span class="row-name" x-text="item.code"></span></td>
              <td x-text="item.libelle"></td>
              <td>
                <span class="badge-type badge-clinique" x-text="types[item.type_acte] || item.type_acte"></span>
                <template x-if="item.sous_type_acte"><div class="row-sub" x-text="sousTypes[item.sous_type_acte] || item.sous_type_acte"></div></template>
              </td>
              <td style="text-align:right;white-space:nowrap;" x-text="item.montant > 0 ? fmtMoney(item.montant) : 'Non tarifé'"></td>
              <td style="text-align:right;" x-text="item.nb_pec"></td>
              <td>
                <span class="badge-status" :class="item.is_active ? 'badge-actif' : 'badge-inactif'" x-text="item.is_active ? 'Actif' : 'Inactif'"></span>
              </td>
              <td>
                <button class="action-btn edit" title="Modifier" @click="openEdit(item)"><i class="bx bx-edit-alt"></i></button>
                <button class="action-btn" :title="item.is_active ? 'Désactiver' : 'Activer'" @click="toggle(item)">
                  <i class="bx" :class="item.is_active ? 'bx-hide' : 'bx-show'"></i>
                </button>
                <button class="action-btn delete" title="Supprimer" x-show="item.nb_pec === 0" @click="remove(item)"><i class="bx bx-trash"></i></button>
              </td>
            </tr>
          </template>
        </tbody>
      </table>
    </template>

    <div class="d-flex justify-content-between align-items-center mt-3" x-show="!loading && pages > 1" x-cloak>
      <span class="row-sub" x-text="total + ' acte(s) · page ' + page + ' / ' + pages"></span>
      <div class="d-flex gap-2">
        <button class="btn btn-light btn-sm" :disabled="page <= 1" @click="page--; load()"><i class="bx bx-chevron-left"></i> Pr&eacute;c&eacute;dent</button>
        <button class="btn btn-light btn-sm" :disabled="page >= pages" @click="page++; load()">Suivant <i class="bx bx-chevron-right"></i></button>
      </div>
    </div>
  </div>

  <!-- Modal: act -->
  <template x-if="showModal">
    <div class="ik-modal-overlay" @click.self="confirmCloseModal('showModal', $data)">
      <div class="ik-modal" style="max-width:560px;">
        <div class="ik-modal-header">
          <h3 x-text="form.id ? 'Modifier l\'acte' : 'Nouvel acte'"></h3>
          <button class="close-btn" @click="showModal = false"><i class="bx bx-x"></i></button>
        </div>
        <form @submit.prevent="save()">
          <div class="ik-modal-body">
            <div class="row g-3 mb-3">
              <div class="col-md-4">
                <label class="form-label">Code <span style="color:#dc3545;">*</span></label>
                <input type="text" class="form-control" x-model="form.code" maxlength="30" required>
              </div>
              <div class="col-md-8">
                <label class="form-label">Libell&eacute; <span style="color:#dc3545;">*</span></label>
                <input type="text" class="form-control" x-model="form.libelle" maxlength="255" required>
              </div>
            </div>
            <div class="row g-3 mb-3">
              <div :class="form.type_acte === 'maternite' ? 'col-md-6' : 'col-md-12'">
                <label class="form-label">Type d'acte <span style="color:#dc3545;">*</span></label>
                <select class="form-select" x-model="form.type_acte" @change="if (form.type_acte !== 'maternite') form.sous_type_acte = ''">
                  <template x-for="(label, key) in types" :key="key">
                    <option :value="key" x-text="label" :selected="key === form.type_acte"></option>
                  </template>
                </select>
              </div>
              <div class="col-md-6" x-show="form.type_acte === 'maternite'" x-cloak>
                <label class="form-label">Sous-type</label>
                <select class="form-select" x-model="form.sous_type_acte">
                  <option value="">Tous (aucun sous-type)</option>
                  <template x-for="(label, key) in sousTypes" :key="key">
                    <option :value="key" x-text="label" :selected="key === form.sous_type_acte"></option>
                  </template>
                </select>
              </div>
            </div>
            <div class="row g-3 mb-3">
              <div class="col-md-6">
                <label class="form-label">Tarif (FCFA)</label>
                <input type="number" class="form-control" x-model="form.montant" min="0" step="1" placeholder="0 = non tarif&eacute;">
                <div class="row-sub">Pr&eacute;-remplit le montant de la prise en charge (modifiable).</div>
              </div>
              <div class="col-md-6 d-flex align-items-end">
                <label class="d-flex align-items-center gap-2" style="cursor:pointer;">
                  <input type="checkbox" x-model="form.is_active"> Actif (propos&eacute; dans les formulaires)
                </label>
              </div>
            </div>
            <div x-show="formError" x-cloak class="alert alert-danger py-2 px-3 small" x-text="formError"></div>
          </div>
          <div class="ik-modal-footer">
            <button type="button" class="btn btn-light btn-sm" @click="showModal = false">Annuler</button>
            <button type="submit" class="btn btn-primary btn-sm" :disabled="saving">
              <span x-show="!saving" x-text="form.id ? 'Enregistrer' : 'Ajouter'"></span>
              <span x-show="saving"><i class="bx bx-loader-alt bx-spin"></i></span>
            </button>
          </div>
        </form>
      </div>
    </div>
  </template>

  <!-- Modal: import preview -->
  <template x-if="showImport">
    <div class="ik-modal-overlay" @click.self="showImport = false">
      <div class="ik-modal" style="max-width:720px;">
        <div class="ik-modal-header">
          <h3>Importer la nomenclature</h3>
          <button class="close-btn" @click="showImport = false"><i class="bx bx-x"></i></button>
        </div>
        <div class="ik-modal-body">
          <div class="row-name mb-2"><i class="bx bx-file"></i> <span x-text="importFile ? importFile.name : ''"></span></div>
          <template x-if="importing && !importResult">
            <div class="text-center py-3"><i class="bx bx-loader-alt bx-spin" style="font-size:1.5rem;color:#aaa;"></i> Lecture du fichier...</div>
          </template>
          <template x-if="importError">
            <div class="alert alert-danger py-2 px-3 small" style="white-space:pre-wrap;" x-text="importError"></div>
          </template>
          <template x-if="importResult">
            <div>
              <div class="d-flex flex-wrap gap-2 mb-3">
                <div class="stat-card" style="flex:1;min-width:110px;"><div class="stat-label">Lignes lues</div><div class="stat-value" x-text="importResult.lignes"></div></div>
                <div class="stat-card" style="flex:1;min-width:110px;"><div class="stat-label">Nouveaux</div><div class="stat-value" style="color:#15803d;" x-text="importResult.nouveaux"></div></div>
                <div class="stat-card" style="flex:1;min-width:110px;"><div class="stat-label">Modifi&eacute;s</div><div class="stat-value" style="color:#1565c0;" x-text="importResult.modifies"></div></div>
                <div class="stat-card" style="flex:1;min-width:110px;"><div class="stat-label">Inchang&eacute;s</div><div class="stat-value" x-text="importResult.inchanges"></div></div>
                <div class="stat-card" style="flex:1;min-width:110px;" x-show="importDeactivate"><div class="stat-label">&Agrave; d&eacute;sactiver</div><div class="stat-value" style="color:#e65100;" x-text="importResult.desactives"></div></div>
                <div class="stat-card" style="flex:1;min-width:110px;"><div class="stat-label">Erreurs</div><div class="stat-value" :style="importResult.nb_erreurs ? 'color:#c62828;' : ''" x-text="importResult.nb_erreurs"></div></div>
              </div>

              <label class="d-flex align-items-center gap-2 mb-3" style="cursor:pointer;font-size:0.85rem;">
                <input type="checkbox" x-model="importDeactivate" @change="previewImport()">
                D&eacute;sactiver les actes actifs absents du fichier (liste compl&egrave;te : ils ne seront plus propos&eacute;s, sans &ecirc;tre supprim&eacute;s)
              </label>

              <template x-if="importResult.nb_erreurs > 0">
                <div class="mb-3">
                  <div style="color:#c62828;font-weight:600;font-size:0.85rem;" x-text="'Corrigez ces erreurs dans le fichier puis importez-le à nouveau (rien n\'est importé tant qu\'il reste une erreur) :'"></div>
                  <ul style="max-height:200px;overflow:auto;font-size:0.8rem;color:#c62828;margin:0.3rem 0 0;padding-left:1.1rem;">
                    <template x-for="(err, i) in importResult.erreurs" :key="i"><li x-text="err"></li></template>
                  </ul>
                </div>
              </template>

              <template x-if="importResult.apercu.length > 0">
                <div>
                  <div class="row-sub mb-1">Aper&ccedil;u des changements<span x-show="importResult.apercu.length >= 50"> (50 premiers)</span> :</div>
                  <div style="max-height:220px;overflow:auto;">
                    <table class="ik-table" style="font-size:0.8rem;">
                      <thead><tr><th>Ligne</th><th>Code</th><th>Libell&eacute;</th><th>Changement</th></tr></thead>
                      <tbody>
                        <template x-for="(c, i) in importResult.apercu" :key="i">
                          <tr>
                            <td x-text="c.ligne || '—'"></td>
                            <td x-text="c.code"></td>
                            <td x-text="c.libelle"></td>
                            <td x-text="c.action === 'ajout' ? 'Nouvel acte' : (c.action === 'desactivation' ? 'Désactivé (absent du fichier)' : c.changements.join(', '))"></td>
                          </tr>
                        </template>
                      </tbody>
                    </table>
                  </div>
                </div>
              </template>
              <template x-if="importResult.nb_erreurs === 0 && importResult.nouveaux + importResult.modifies + importResult.desactives === 0">
                <div class="row-sub">Aucun changement : la nomenclature est d&eacute;j&agrave; &agrave; jour.</div>
              </template>
            </div>
          </template>
        </div>
        <div class="ik-modal-footer">
          <button type="button" class="btn btn-light btn-sm" @click="showImport = false">Fermer</button>
          <button type="button" class="btn btn-primary btn-sm" @click="applyImport()"
                  :disabled="importing || !importResult || importResult.nb_erreurs > 0 || (importResult.nouveaux + importResult.modifies + importResult.desactives) === 0">
            <span x-show="!importing"><i class="bx bx-check"></i> Importer</span>
            <span x-show="importing"><i class="bx bx-loader-alt bx-spin"></i></span>
          </button>
        </div>
      </div>
    </div>
  </template>

</div>

<script>
function nomenclaturePage() {
  const emptyForm = () => ({ id: null, code: '', libelle: '', type_acte: 'consultation', sous_type_acte: '', montant: '', is_active: true });
  return {
    policy: 'signaler',
    policySaved: 'signaler',
    policyLabels: {},
    policySetting: null,
    policySaving: false,

    async loadPolicy() {
      try {
        const res = await api('/api/actes/politique');
        this.policyLabels = res.labels || {};
        this.policy = this.policySaved = res.policy;
        this.policySetting = res.setting;
      } catch (e) { /* the rule keeps its default; the list still works */ }
    },

    async savePolicy() {
      this.policySaving = true;
      try {
        await api('/api/actes/politique', { method: 'POST', body: { policy: this.policy } });
        toast('Règle enregistrée');
        await this.loadPolicy();
      } catch (e) {
        toast(e.error || 'Erreur', 'error');
      }
      this.policySaving = false;
    },

    fmtDateTime(d) {
      const m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(String(d || ''));
      return m ? m[3] + '/' + m[2] + '/' + m[1] + ' à ' + m[4] + 'h' + m[5] : '';
    },

    types: <?= json_encode(TiersPayant::TYPES_ACTE, $jsonFlags) ?>,
    sousTypes: <?= json_encode(TiersPayant::SOUS_TYPES_MATERNITE, $jsonFlags) ?>,
    loading: true,
    items: [],
    total: 0,
    page: 1,
    pages: 1,
    compteurs: { total: 0, actifs: 0, inactifs: 0, test_actifs: 0 },
    deactivatingTest: false,
    search: '',
    filterType: '',
    filterStatut: 'actif',

    showModal: false,
    saving: false,
    form: emptyForm(),
    formError: '',

    showImport: false,
    importing: false,
    importFile: null,
    importResult: null,
    importError: '',
    importDeactivate: false,

    async load() {
      this.loading = true;
      try {
        const params = new URLSearchParams({ page: String(this.page) });
        if (this.search.trim()) params.set('q', this.search.trim());
        if (this.filterType) params.set('type_acte', this.filterType);
        if (this.filterStatut) params.set('statut', this.filterStatut);
        const res = await api('/api/actes?' + params.toString());
        this.items = res.data || [];
        this.total = res.total || 0;
        this.page = res.page || 1;
        this.pages = res.pages || 1;
        this.compteurs = res.compteurs || this.compteurs;
      } catch (e) {
        toast(e.error || 'Erreur de chargement de la nomenclature', 'error');
      }
      this.loading = false;
    },

    openCreate() {
      this.form = emptyForm();
      this.formError = '';
      this.showModal = true;
    },

    openEdit(item) {
      this.form = { id: item.id, code: item.code, libelle: item.libelle, type_acte: item.type_acte,
        sous_type_acte: item.sous_type_acte || '', montant: item.montant > 0 ? String(item.montant) : '', is_active: !!item.is_active };
      this.formError = '';
      this.showModal = true;
    },

    async save() {
      this.saving = true;
      this.formError = '';
      try {
        const body = { code: this.form.code, libelle: this.form.libelle, type_acte: this.form.type_acte,
          sous_type_acte: this.form.type_acte === 'maternite' ? (this.form.sous_type_acte || '') : '',
          montant: String(this.form.montant ?? '').trim(), is_active: !!this.form.is_active };
        const res = await api(this.form.id ? '/api/actes/' + this.form.id : '/api/actes', { method: 'POST', body });
        toast(res.message || 'Acte enregistré');
        this.showModal = false;
        await this.load();
      } catch (e) {
        this.formError = e.error || "Erreur lors de l'enregistrement";
      }
      this.saving = false;
    },

    async toggle(item) {
      try {
        const res = await api('/api/actes/' + item.id, { method: 'POST', body: { is_active: !item.is_active } });
        toast(res.message || 'Acte mis à jour');
        await this.load();
      } catch (e) {
        toast(e.error || 'Erreur', 'error');
      }
    },

    async remove(item) {
      if (!confirm('Supprimer l\'acte « ' + item.code + ' — ' + item.libelle + ' » ?')) return;
      try {
        const res = await api('/api/actes/' + item.id, { method: 'DELETE' });
        toast(res.message || 'Acte supprimé');
        await this.load();
      } catch (e) {
        toast(e.error || 'Erreur', 'error');
      }
    },

    async deactivateTest() {
      if (!confirm('Désactiver les ' + this.compteurs.test_actifs + ' acte(s) de test (codes TEST-) ? Ils ne seront plus proposés aux prestataires.')) return;
      this.deactivatingTest = true;
      try {
        const res = await api('/api/actes/desactiver-test', { method: 'POST', body: {} });
        toast(res.message || 'Actes de test désactivés', 'success');
        await this.load();
      } catch (e) {
        toast(e.error || 'Erreur', 'error');
      }
      this.deactivatingTest = false;
    },

    // ── Import: preview (nothing written), then apply ──
    chooseFile(event) {
      const file = event.target.files[0];
      event.target.value = '';
      if (!file) return;
      this.importFile = file;
      this.importDeactivate = false;
      this.showImport = true;
      this.previewImport();
    },

    importBody(mode) {
      const body = new FormData();
      body.append('file', this.importFile);
      body.append('mode', mode);
      body.append('desactiver_absents', this.importDeactivate ? '1' : '0');
      return body;
    },

    async previewImport() {
      if (!this.importFile) return;
      this.importing = true;
      this.importResult = null;
      this.importError = '';
      try {
        this.importResult = await api('/api/actes/import', { method: 'POST', body: this.importBody('preview') });
      } catch (e) {
        this.importError = e.status === 413 ? 'Fichier trop volumineux.' : (e.error || 'Fichier illisible');
      }
      this.importing = false;
    },

    async applyImport() {
      if (!this.importResult) return;
      const r = this.importResult;
      let question = 'Importer « ' + this.importFile.name + ' » : ' + r.nouveaux + ' nouvel(s) acte(s), ' + r.modifies + ' modification(s)';
      if (this.importDeactivate && r.desactives) question += ', ' + r.desactives + ' désactivation(s)';
      if (!confirm(question + ' ?')) return;
      this.importing = true;
      try {
        const res = await api('/api/actes/import', { method: 'POST', body: this.importBody('apply') });
        toast(res.message || 'Nomenclature importée', 'success');
        this.showImport = false;
        this.page = 1;
        await this.load();
      } catch (e) {
        this.importError = (e.error || 'Import refusé') + (e.erreurs && e.erreurs.length ? '\n' + e.erreurs.join('\n') : '');
        toast('Import refusé', 'error');
      }
      this.importing = false;
    },
  };
}
</script>

<?php require basePath('src/views/layout-bottom.php'); ?>
