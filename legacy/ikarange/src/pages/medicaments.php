<?php
/**
 * Catalogue des médicaments (permission "medicaments"): the organization's medications with their unit price, used by
 * the ordonnances of the Tiers payant (prescription autocomplete, price check at the pharmacy). List / search, add /
 * edit, activate / deactivate (a medication on an ordonnance is never deleted), import from Excel or CSV with a preview
 * (codes MED-00001… generated when the file has none), export and template. Rules and file format:
 * src/core/Medicaments.php; APIs: src/api/medicaments/*.
 */
$user = requirePermission('medicaments');
$pageTitle = 'Médicaments';
$activeTab = 'medicaments';
require basePath('src/views/layout.php');
?>

<div x-data="medicamentsPage()" x-init="load()" id="b2-medicaments">
  <style>
    /* .row-sub / .row-name are styled by the layout inside .ik-table only */
    #b2-medicaments .row-sub { font-size:0.78rem; color:#888; }
    #b2-medicaments .ik-table .row-sub { font-size:0.75rem; color:#999; }
    #b2-medicaments .b2-code { white-space:nowrap; }
  </style>

  <!-- Toolbar -->
  <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div class="d-flex align-items-center gap-2 flex-wrap" style="flex:1;min-width:340px;">
      <div class="ik-search" style="flex:1;min-width:200px;">
        <i class="bx bx-search"></i>
        <input type="text" placeholder="Rechercher par code, nom ou DCI..." x-model="search" @input.debounce.350ms="page = 1; load()">
      </div>
      <select class="form-select form-select-sm" style="width:auto;min-width:130px;" x-model="filterStatut" @change="page = 1; load()">
        <option value="actif">Actifs</option>
        <option value="inactif">Inactifs</option>
        <option value="">Tous</option>
      </select>
      <select class="form-select form-select-sm" style="width:auto;min-width:170px;" x-model="filterFamille" @change="page = 1; load()" x-show="familles.length > 1"
              aria-label="Famille">
        <option value="">Toutes les familles</option>
        <template x-for="f in familles" :key="f.famille">
          <option :value="f.famille || '-'" x-text="(f.famille || 'Sans famille') + ' (' + f.n + ')'"></option>
        </template>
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
          <a class="btn btn-light btn-sm" href="/api/medicaments/export?format=xlsx"><i class="bx bx-download"></i> Exporter (Excel)</a>
          <a class="btn btn-light btn-sm" href="/api/medicaments/export?format=csv" title="Exporter (CSV, s&eacute;parateur ;)"><i class="bx bx-download"></i> CSV</a>
        </span>
      </template>
      <a class="btn btn-light btn-sm" href="/api/medicaments/export?format=xlsx&amp;modele=1" title="Fichier vide avec les en-t&ecirc;tes attendus, &agrave; remplir puis importer">
        <i class="bx bx-file-blank"></i> T&eacute;l&eacute;charger le mod&egrave;le
      </a>
      <button class="btn btn-primary btn-sm" @click="openCreate()">
        <i class="bx bx-plus"></i> Nouveau m&eacute;dicament
      </button>
    </div>
  </div>

  <div class="row-sub mb-2">
    <span x-text="compteurs.actifs + ' médicament(s) actif(s)'"></span><span x-show="compteurs.inactifs > 0" x-text="' · ' + compteurs.inactifs + ' inactif(s)'"></span>.
    Formats accept&eacute;s : Excel (.xlsx) ou CSV (s&eacute;parateur ;), colonnes <strong>Nom</strong> et <strong>Prix (FCFA)</strong>,
    plus <strong>Code</strong>, <strong>DCI</strong>, <strong>Forme</strong>, <strong>Dosage</strong>, <strong>Conditionnement</strong>, <strong>Famille</strong>, <strong>Actif</strong> (facultatives).
    La liste de l'assureur est accept&eacute;e telle quelle (<strong>NOART</strong>, <strong>LIBART</strong>, <strong>P. PUBLIC</strong>, <strong>Famille d'actes</strong>).
    Un code d&eacute;j&agrave; pr&eacute;sent est mis &agrave; jour ; sans code, le m&eacute;dicament est reconnu par son nom, son dosage, sa forme et son conditionnement,
    et un code MED-00001&hellip; lui est attribu&eacute; s'il est nouveau.
  </div>

  <!-- Table -->
  <div class="ik-card" style="overflow-x:auto;">
    <template x-if="loading">
      <div class="text-center py-4"><i class="bx bx-loader-alt bx-spin" style="font-size:2rem;color:#aaa;"></i></div>
    </template>

    <template x-if="!loading && items.length === 0">
      <div class="empty-state">
        <i class="bx bx-capsule"></i>
        <p x-show="compteurs.total === 0">
          Le catalogue est vide. Importez la liste des m&eacute;dicaments (Excel ou CSV, voir le mod&egrave;le) ou ajoutez-les un par un.<br>
          Tant qu'il est vide, les prescripteurs saisissent le nom du m&eacute;dicament et la pharmacie son prix.
        </p>
        <p x-show="compteurs.total > 0">Aucun m&eacute;dicament ne correspond &agrave; la recherche.</p>
      </div>
    </template>

    <template x-if="!loading && items.length > 0">
      <table class="ik-table">
        <thead>
          <tr>
            <th>Code</th>
            <th>M&eacute;dicament</th>
            <th>DCI</th>
            <th>Conditionnement</th>
            <th>Famille</th>
            <th style="text-align:right;">Prix</th>
            <th style="text-align:right;" title="Lignes d'ordonnance qui prescrivent ce m&eacute;dicament">Ordonnances</th>
            <th>Statut</th>
            <th style="width:120px;">Actions</th>
          </tr>
        </thead>
        <tbody>
          <template x-for="item in items" :key="item.id">
            <tr>
              <td class="b2-code"><span class="row-name" x-text="item.code"></span></td>
              <td>
                <div class="row-name" x-text="item.nom + (item.dosage ? ' ' + item.dosage : '')"></div>
                <div class="row-sub" x-show="item.forme" x-text="item.forme"></div>
              </td>
              <td x-text="item.dci || '—'"></td>
              <td x-text="item.conditionnement || '—'"></td>
              <td x-text="item.famille || '—'"></td>
              <td style="text-align:right;white-space:nowrap;" x-text="item.prix > 0 ? fmtMoney(item.prix) : 'Non tarifé'"></td>
              <td style="text-align:right;" x-text="item.nb_lignes"></td>
              <td>
                <span class="badge-status" :class="item.is_active ? 'badge-actif' : 'badge-inactif'" x-text="item.is_active ? 'Actif' : 'Inactif'"></span>
              </td>
              <td>
                <button class="action-btn edit" title="Modifier" @click="openEdit(item)"><i class="bx bx-edit-alt"></i></button>
                <button class="action-btn" :title="item.is_active ? 'Désactiver' : 'Activer'" @click="toggle(item)">
                  <i class="bx" :class="item.is_active ? 'bx-hide' : 'bx-show'"></i>
                </button>
                <button class="action-btn delete" title="Supprimer" x-show="item.nb_lignes === 0" @click="remove(item)"><i class="bx bx-trash"></i></button>
              </td>
            </tr>
          </template>
        </tbody>
      </table>
    </template>

    <div class="d-flex justify-content-between align-items-center mt-3" x-show="!loading && pages > 1" x-cloak>
      <span class="row-sub" x-text="total + ' médicament(s) · page ' + page + ' / ' + pages"></span>
      <div class="d-flex gap-2">
        <button class="btn btn-light btn-sm" :disabled="page <= 1" @click="page--; load()"><i class="bx bx-chevron-left"></i> Pr&eacute;c&eacute;dent</button>
        <button class="btn btn-light btn-sm" :disabled="page >= pages" @click="page++; load()">Suivant <i class="bx bx-chevron-right"></i></button>
      </div>
    </div>
  </div>

  <!-- Modal: medication -->
  <template x-if="showModal">
    <div class="ik-modal-overlay" @click.self="confirmCloseModal('showModal', $data)">
      <div class="ik-modal" style="max-width:600px;">
        <div class="ik-modal-header">
          <h3 x-text="form.id ? 'Modifier le médicament' : 'Nouveau médicament'"></h3>
          <button class="close-btn" @click="showModal = false"><i class="bx bx-x"></i></button>
        </div>
        <form @submit.prevent="save()">
          <div class="ik-modal-body">
            <div class="row g-3 mb-3">
              <div class="col-md-4">
                <label class="form-label">Code <span x-show="form.id" style="color:#dc3545;">*</span></label>
                <input type="text" class="form-control" x-model="form.code" maxlength="40" :required="!!form.id" :placeholder="form.id ? '' : 'Automatique (MED-…)'">
              </div>
              <div class="col-md-8">
                <label class="form-label">Nom <span style="color:#dc3545;">*</span></label>
                <input type="text" class="form-control" x-model="form.nom" maxlength="255" required placeholder="Nom commercial ou d&eacute;signation">
              </div>
            </div>
            <div class="row g-3 mb-3">
              <div class="col-md-6">
                <label class="form-label">DCI</label>
                <input type="text" class="form-control" x-model="form.dci" maxlength="255" placeholder="Principe actif">
              </div>
              <div class="col-md-3">
                <label class="form-label">Dosage</label>
                <input type="text" class="form-control" x-model="form.dosage" maxlength="100" placeholder="500 mg">
              </div>
              <div class="col-md-3">
                <label class="form-label">Forme</label>
                <input type="text" class="form-control" x-model="form.forme" maxlength="100" placeholder="Comprim&eacute;">
              </div>
            </div>
            <div class="row g-3 mb-3">
              <div class="col-md-3">
                <label class="form-label">Conditionnement</label>
                <input type="text" class="form-control" x-model="form.conditionnement" maxlength="100" placeholder="Bo&icirc;te de 16">
              </div>
              <div class="col-md-3">
                <label class="form-label">Famille</label>
                <input type="text" class="form-control" x-model="form.famille" maxlength="60" list="med-familles" placeholder="PPH - Pharmacie">
                <datalist id="med-familles"><template x-for="f in familles.filter(f => f.famille)" :key="f.famille"><option :value="f.famille"></option></template></datalist>
              </div>
              <div class="col-md-6">
                <label class="form-label">Prix unitaire (FCFA)</label>
                <input type="number" class="form-control" x-model="form.prix" min="0" step="1" placeholder="0 = non tarif&eacute;">
                <div class="row-sub">Pr&eacute;-remplit le prix &agrave; la pharmacie (modifiable, signal&eacute; s'il est d&eacute;pass&eacute;).</div>
              </div>
            </div>
            <label class="d-flex align-items-center gap-2 mb-2" style="cursor:pointer;">
              <input type="checkbox" x-model="form.is_active"> Actif (propos&eacute; sur les ordonnances)
            </label>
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
      <div class="ik-modal" style="max-width:760px;">
        <div class="ik-modal-header">
          <h3>Importer le catalogue des m&eacute;dicaments</h3>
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
                <div class="stat-card" style="flex:1;min-width:110px;" title="Lignes de total de la liste, non import&eacute;es"><div class="stat-label">Ignor&eacute;s</div><div class="stat-value" x-text="importResult.ignores || 0"></div></div>
                <div class="stat-card" style="flex:1;min-width:110px;" x-show="importDeactivate"><div class="stat-label">&Agrave; d&eacute;sactiver</div><div class="stat-value" style="color:#e65100;" x-text="importResult.desactives"></div></div>
                <div class="stat-card" style="flex:1;min-width:110px;"><div class="stat-label">Erreurs</div><div class="stat-value" :style="importResult.nb_erreurs ? 'color:#c62828;' : ''" x-text="importResult.nb_erreurs"></div></div>
              </div>
              <div class="row-sub mb-2" x-show="importResult.codes_generes > 0" x-text="importResult.codes_generes + ' nouveau(x) médicament(s) sans code : un code MED-… leur sera attribué.'"></div>

              <label class="d-flex align-items-center gap-2 mb-3" style="cursor:pointer;font-size:0.85rem;">
                <input type="checkbox" x-model="importDeactivate" @change="previewImport()">
                D&eacute;sactiver les m&eacute;dicaments actifs absents du fichier (liste compl&egrave;te : ils ne seront plus propos&eacute;s, sans &ecirc;tre supprim&eacute;s)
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
                      <thead><tr><th>Ligne</th><th>Code</th><th>M&eacute;dicament</th><th>Changement</th></tr></thead>
                      <tbody>
                        <template x-for="(c, i) in importResult.apercu" :key="i">
                          <tr>
                            <td x-text="c.ligne || '—'"></td>
                            <td><span x-text="c.code"></span><span x-show="c.code_genere" class="row-sub"> (attribu&eacute;)</span></td>
                            <td x-text="c.nom"></td>
                            <td x-text="c.action === 'ajout' ? 'Nouveau médicament' : (c.action === 'desactivation' ? 'Désactivé (absent du fichier)' : c.changements.join(', '))"></td>
                          </tr>
                        </template>
                      </tbody>
                    </table>
                  </div>
                </div>
              </template>
              <template x-if="importResult.nb_erreurs === 0 && importResult.nouveaux + importResult.modifies + importResult.desactives === 0">
                <div class="row-sub">Aucun changement : le catalogue est d&eacute;j&agrave; &agrave; jour.</div>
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
function medicamentsPage() {
  const emptyForm = () => ({ id: null, code: '', nom: '', dci: '', forme: '', dosage: '', conditionnement: '', famille: '', prix: '', is_active: true });
  return {
    loading: true,
    items: [],
    total: 0,
    page: 1,
    pages: 1,
    compteurs: { total: 0, actifs: 0, inactifs: 0 },
    search: '',
    filterStatut: 'actif',
    filterFamille: '',
    familles: [],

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
        if (this.filterStatut) params.set('statut', this.filterStatut);
        if (this.filterFamille) params.set('famille', this.filterFamille);
        const res = await api('/api/medicaments?' + params.toString());
        this.items = res.data || [];
        this.total = res.total || 0;
        this.page = res.page || 1;
        this.pages = res.pages || 1;
        this.compteurs = res.compteurs || this.compteurs;
        this.familles = res.familles || [];
      } catch (e) {
        toast(e.error || 'Erreur de chargement du catalogue', 'error');
      }
      this.loading = false;
    },

    openCreate() {
      this.form = emptyForm();
      this.formError = '';
      this.showModal = true;
    },

    openEdit(item) {
      this.form = { id: item.id, code: item.code, nom: item.nom, dci: item.dci || '', forme: item.forme || '', dosage: item.dosage || '',
        conditionnement: item.conditionnement || '', famille: item.famille || '', prix: item.prix > 0 ? String(item.prix) : '', is_active: !!item.is_active };
      this.formError = '';
      this.showModal = true;
    },

    async save() {
      this.saving = true;
      this.formError = '';
      try {
        const body = { code: this.form.code, nom: this.form.nom, dci: this.form.dci, forme: this.form.forme, dosage: this.form.dosage,
          conditionnement: this.form.conditionnement, famille: this.form.famille, prix: String(this.form.prix ?? '').trim(), is_active: !!this.form.is_active };
        const res = await api(this.form.id ? '/api/medicaments/' + this.form.id : '/api/medicaments', { method: 'POST', body });
        toast(res.message || 'Médicament enregistré');
        this.showModal = false;
        await this.load();
      } catch (e) {
        this.formError = e.error || "Erreur lors de l'enregistrement";
      }
      this.saving = false;
    },

    async toggle(item) {
      try {
        const res = await api('/api/medicaments/' + item.id, { method: 'POST', body: { is_active: !item.is_active } });
        toast(res.message || 'Médicament mis à jour');
        await this.load();
      } catch (e) {
        toast(e.error || 'Erreur', 'error');
      }
    },

    async remove(item) {
      if (!confirm('Supprimer le médicament « ' + item.code + ' — ' + item.libelle + ' » ?')) return;
      try {
        const res = await api('/api/medicaments/' + item.id, { method: 'DELETE' });
        toast(res.message || 'Médicament supprimé');
        await this.load();
      } catch (e) {
        toast(e.error || 'Erreur', 'error');
      }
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
        this.importResult = await api('/api/medicaments/import', { method: 'POST', body: this.importBody('preview') });
      } catch (e) {
        this.importError = e.status === 413 ? 'Fichier trop volumineux.' : (e.error || 'Fichier illisible');
      }
      this.importing = false;
    },

    async applyImport() {
      if (!this.importResult) return;
      const r = this.importResult;
      let question = 'Importer « ' + this.importFile.name + ' » : ' + r.nouveaux + ' nouveau(x) médicament(s), ' + r.modifies + ' modification(s)';
      if (this.importDeactivate && r.desactives) question += ', ' + r.desactives + ' désactivation(s)';
      if (!confirm(question + ' ?')) return;
      this.importing = true;
      try {
        const res = await api('/api/medicaments/import', { method: 'POST', body: this.importBody('apply') });
        toast(res.message || 'Catalogue importé', 'success');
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
