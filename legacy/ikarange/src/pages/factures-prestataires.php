<?php
$user = requireAuth();
$pageTitle = 'Factures prestataires';
$activeTab = 'factures-prest';
require basePath('src/views/layout.php');
?>

<div x-data="facturesPrestPage()" x-init="load()">

  <!-- Header: Search + Buttons -->
  <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-4">
    <div class="ik-search" style="flex:1;max-width:380px;">
      <i class="bx bx-search"></i>
      <input type="text" placeholder="Rechercher par n&deg; facture, prestataire..."
             x-model="search" @input.debounce.400ms="load()">
    </div>
    <div class="d-flex gap-2">
      <button class="btn btn-outline-secondary btn-sm" @click="openEtatGlobal()">
        <i class="bx bx-printer"></i> Imprimer tout
      </button>
      <button class="btn btn-outline-primary btn-sm" @click="openGenerate()">
        <i class="bx bx-cog"></i> G&eacute;n&eacute;rer factures
      </button>
      <button class="btn btn-primary btn-sm" @click="openCreate()">
        <i class="bx bx-plus"></i> Nouvelle facture
      </button>
    </div>
  </div>

  <!-- Table -->
  <div class="ik-card">
    <template x-if="loading">
      <div class="text-center py-4"><i class="bx bx-loader-alt bx-spin" style="font-size:2rem;color:#aaa;"></i></div>
    </template>

    <template x-if="!loading && items.length === 0">
      <div class="empty-state">
        <i class="bx bx-receipt"></i>
        <p>Aucune facture prestataire</p>
      </div>
    </template>

    <template x-if="!loading && items.length > 0">
      <div style="overflow-x:auto;">
        <table class="ik-table">
          <thead>
            <tr>
              <th>N&deg; Facture</th>
              <th>Prestataire</th>
              <th><?= e(term('entreprise')) ?></th>
              <th>Date</th>
              <th>Montant</th>
              <th>Docs</th>
              <th>Statut</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <template x-for="item in items" :key="item.id">
              <tr>
                <td>
                  <span class="row-name" x-text="item.numero"></span>
                </td>
                <td>
                  <span style="font-weight:600;" x-text="item.prestataire_nom || '—'"></span>
                </td>
                <td>
                  <span x-text="item.entreprise_nom || '—'"></span>
                </td>
                <td x-text="fmtDate(item.date_facture)"></td>
                <td>
                  <div style="font-weight:600;" x-text="fmtMoney(item.montant_total)"></div>
                  <template x-if="paidOf(item) > 0">
                    <div class="row-sub" x-text="'Pay&eacute;: ' + fmtMoney(paidOf(item))"></div>
                  </template>
                  <template x-if="item.statut !== 'payee' && paidOf(item) > 0 && restOf(item) > 0">
                    <div class="row-sub" x-text="'Reste: ' + fmtMoney(restOf(item))"></div>
                  </template>
                </td>
                <td>
                  <template x-if="item.nb_docs > 0">
                    <button class="action-btn" title="Voir les justificatifs" @click="viewDocs(item)"
                            style="display:inline-flex;align-items:center;gap:0.2rem;color:var(--primary-dark);font-weight:600;">
                      <i class="bx bx-paperclip"></i> <span x-text="item.nb_docs"></span>
                    </button>
                  </template>
                  <template x-if="item.nb_docs == 0">
                    <span style="color:#ccc;">—</span>
                  </template>
                </td>
                <td>
                  <span class="badge-status"
                        :class="'badge-' + item.statut"
                        x-text="formatStatut(item.statut)"></span>
                  <template x-if="item.statut === 'payee' && item.date_paiement">
                    <div class="row-sub" x-text="'R&eacute;gl&eacute;e le ' + fmtDate(item.date_paiement)"></div>
                  </template>
                  <template x-if="item.statut === 'rejetee' && item.motif_rejet">
                    <div class="row-sub" style="color:#c62828;white-space:normal;max-width:18rem;" x-text="'Motif : ' + item.motif_rejet"></div>
                  </template>
                </td>
                <td>
                  <button class="action-btn download" title="État de remboursement" @click="openEtat(item)">
                    <i class="bx bx-download"></i>
                  </button>
                  <button class="action-btn edit" title="Modifier" @click="openEdit(item)">
                    <i class="bx bx-pencil"></i>
                  </button>
                  <button class="action-btn delete" title="Supprimer" @click="remove(item)">
                    <i class="bx bx-trash"></i>
                  </button>
                </td>
              </tr>
            </template>
          </tbody>
        </table>
      </div>
    </template>
  </div>

  <!-- Modal: Nouvelle / Modifier facture prestataire -->
  <template x-if="showModal">
    <div class="ik-modal-overlay" @click.self="confirmCloseModal('showModal', $data)">
      <div class="ik-modal" style="max-width:600px;">
        <div class="ik-modal-header">
          <h3 x-text="editing ? 'Modifier facture prestataire' : 'Nouvelle facture prestataire'"></h3>
          <button class="close-btn" @click="showModal = false"><i class="bx bx-x"></i></button>
        </div>
        <form @submit.prevent="save()">
          <div class="ik-modal-body">

            <!-- N° Facture (disabled) -->
            <div class="mb-3">
              <label class="form-label">N&deg; Facture</label>
              <input type="text" class="form-control" value="Auto-g&eacute;n&eacute;r&eacute;" disabled
                     style="background:#f8f9fa;" x-show="!editing">
              <input type="text" class="form-control" :value="form.numero" disabled
                     style="background:#f8f9fa;" x-show="editing">
            </div>

            <!-- Prestataire -->
            <div class="mb-3">
              <label class="form-label">Prestataire <span style="color:#dc3545;">*</span></label>
              <select class="form-select" x-model="form.prestataire_id" required>
                <option value="">-- S&eacute;lectionner --</option>
                <template x-for="p in prestataires" :key="p.id">
                  <option :value="p.id" x-text="p.nom"></option>
                </template>
              </select>
            </div>

            <!-- Montant total + Montant payé -->
            <div class="row g-3 mb-3">
              <div class="col-md-6">
                <label class="form-label">Montant total F CFA <span style="color:#dc3545;">*</span></label>
                <input type="number" class="form-control" x-model.number="form.montant_total" min="0" required
                       @change="onTotalChange()">
              </div>
              <div class="col-md-6">
                <label class="form-label">Montant pay&eacute;</label>
                <input type="number" class="form-control" x-model.number="form.montant_paye" min="0" :disabled="form.statut === 'rejetee'"
                       :max="form.montant_total || null" @change="onPaidChange()">
              </div>
            </div>

            <!-- Date facture + Date échéance -->
            <div class="row g-3 mb-3">
              <div class="col-md-6">
                <label class="form-label">Date facture</label>
                <input type="date" class="form-control" x-model="form.date_facture">
              </div>
              <div class="col-md-6">
                <label class="form-label">Date &eacute;ch&eacute;ance</label>
                <input type="date" class="form-control" x-model="form.date_echeance">
              </div>
            </div>

            <!-- Statut -->
            <div class="mb-3">
              <label class="form-label">Statut</label>
              <select class="form-select" x-model="form.statut" @change="onStatutChange()" :disabled="statutBefore === 'rejetee'">
                <option value="en_attente">En attente</option>
                <option value="validee">Valid&eacute;e</option>
                <option value="partiel">Partiel</option>
                <option value="payee">Pay&eacute;e</option>
                <option value="rejetee" x-show="editing && ['en_attente', 'validee', 'rejetee'].includes(statutBefore)">Rejet&eacute;e</option>
              </select>
              <div class="form-text" x-show="form.statut === 'rejetee' && statutBefore !== 'rejetee'" style="color:#c62828;">
                Le motif est affich&eacute; au prestataire (Mes factures). La facture ne pourra plus changer de statut et ses prises en charge
                redeviennent &agrave; facturer : le prestataire soumet une facture corrig&eacute;e.
              </div>
              <div class="form-text" x-show="statutBefore === 'rejetee'">Facture rejet&eacute;e : statut d&eacute;finitif.</div>
              <div class="form-text" x-show="form.statut === 'payee'">
                Facture pay&eacute;e : le montant pay&eacute; est &eacute;gal au montant total.
              </div>
              <div class="form-text" x-show="form.statut === 'partiel' && !(form.montant_paye > 0)" style="color:#e65100;">
                Indiquez le montant d&eacute;j&agrave; pay&eacute;.
              </div>
            </div>

            <!-- Motif du rejet (facture rejetée), shown to the provider -->
            <div class="mb-3" x-show="form.statut === 'rejetee'">
              <label class="form-label" for="fp-motif-rejet">Motif du rejet <span style="color:#dc3545;">*</span></label>
              <textarea id="fp-motif-rejet" class="form-control" rows="2" maxlength="500" x-model="form.motif_rejet"
                        placeholder="Ex. : pi&egrave;ces justificatives manquantes, montant non conforme&hellip;"></textarea>
            </div>

            <!-- Date de paiement (facture payée) -->
            <div class="mb-3" x-show="form.statut === 'payee'">
              <label class="form-label">Date de paiement</label>
              <input type="date" class="form-control" x-model="form.date_paiement" :max="today()">
            </div>

            <!-- Observations -->
            <div class="mb-3">
              <label class="form-label">Observations</label>
              <textarea class="form-control" rows="3" x-model="form.observations"></textarea>
            </div>

          </div>
          <div class="ik-modal-footer">
            <button type="button" class="btn btn-light btn-sm" @click="showModal = false">Annuler</button>
            <button type="submit" class="btn btn-primary btn-sm" :disabled="saving">
              <span x-show="!saving" x-text="editing ? 'Mettre &agrave; jour' : 'Cr&eacute;er'"></span>
              <span x-show="saving"><i class="bx bx-loader-alt bx-spin"></i></span>
            </button>
          </div>
        </form>
      </div>
    </div>
  </template>

  <!-- Modal: Générer les factures prestataires -->
  <template x-if="showGenerateModal">
    <div class="ik-modal-overlay" @click.self="showGenerateModal = false">
      <div class="ik-modal" style="max-width:520px;">
        <div class="ik-modal-header">
          <h3>G&eacute;n&eacute;rer les factures prestataires</h3>
          <button class="close-btn" @click="showGenerateModal = false"><i class="bx bx-x"></i></button>
        </div>
        <form @submit.prevent="generate()">
          <div class="ik-modal-body">

            <!-- Date de début + Date de fin -->
            <div class="row g-3 mb-3">
              <div class="col-md-6">
                <label class="form-label">Date de d&eacute;but <span style="color:#dc3545;">*</span></label>
                <input type="date" class="form-control" x-model="genForm.date_debut" required>
              </div>
              <div class="col-md-6">
                <label class="form-label">Date de fin <span style="color:#dc3545;">*</span></label>
                <input type="date" class="form-control" x-model="genForm.date_fin" required>
              </div>
            </div>

            <!-- Prestataire (optionnel) -->
            <div class="mb-3">
              <label class="form-label">Prestataire (optionnel)</label>
              <select class="form-select" x-model="genForm.prestataire_id">
                <option value="">Tous les prestataires</option>
                <template x-for="p in prestataires" :key="p.id">
                  <option :value="p.id" x-text="p.nom"></option>
                </template>
              </select>
            </div>

            <!-- Info box -->
            <div style="background:#e3f2fd;border-radius:8px;padding:0.85rem 1rem;font-size:0.82rem;color:#1565c0;">
              <i class="bx bx-info-circle" style="margin-right:0.25rem;"></i>
              Les factures seront g&eacute;n&eacute;r&eacute;es automatiquement &agrave; partir des prises en charge approuv&eacute;es dans la p&eacute;riode s&eacute;lectionn&eacute;e. Une facture par prestataire sera cr&eacute;&eacute;e avec le total des <?= e(term('parts_payeur')) ?>.
            </div>

          </div>
          <div class="ik-modal-footer">
            <button type="button" class="btn btn-light btn-sm" @click="showGenerateModal = false">Annuler</button>
            <button type="submit" class="btn btn-primary btn-sm" :disabled="generating">
              <span x-show="!generating">G&eacute;n&eacute;rer</span>
              <span x-show="generating"><i class="bx bx-loader-alt bx-spin"></i></span>
            </button>
          </div>
        </form>
      </div>
    </div>
  </template>

  <!-- Documents modal -->
  <template x-if="showDocsModal && docsItem">
    <div class="ik-modal-overlay" @click.self="showDocsModal = false">
      <div class="ik-modal" style="max-width:520px;">
        <div class="ik-modal-header">
          <h3>Pi&egrave;ces justificatives</h3>
          <button class="close-btn" @click="showDocsModal = false">&times;</button>
        </div>
        <div class="ik-modal-body">
          <div style="background:#f8f9fa;border-radius:8px;padding:0.75rem 1rem;margin-bottom:1rem;font-size:0.82rem;">
            <strong x-text="docsItem.numero"></strong> &mdash;
            <span x-text="docsItem.prestataire_nom"></span>
            <template x-if="docsItem.entreprise_nom">
              <span> | <span x-text="docsItem.entreprise_nom"></span></span>
            </template>
          </div>
          <template x-if="!docsItem.documents || docsItem.documents.length === 0">
            <div style="text-align:center;padding:1.5rem;color:#888;">Aucun document</div>
          </template>
          <template x-if="docsItem.documents && docsItem.documents.length > 0">
            <div style="display:flex;flex-direction:column;gap:0.4rem;">
              <template x-for="d in docsItem.documents" :key="d.id">
                <a :href="'/api/tiers-payant/facture-doc/' + d.id" target="_blank"
                   style="display:flex;align-items:center;gap:0.5rem;padding:0.6rem 0.75rem;background:#f8f9fa;border:1px solid #e0e0e0;border-radius:6px;text-decoration:none;color:#333;font-size:0.85rem;transition:all .15s;"
                   onmouseover="this.style.borderColor='#2dd4a8';this.style.background='#e6f9f1';"
                   onmouseout="this.style.borderColor='#e0e0e0';this.style.background='#f8f9fa';">
                  <i class="bx bx-file" style="font-size:1.25rem;color:var(--primary);"></i>
                  <span style="flex:1;" x-text="d.nom_fichier"></span>
                  <i class="bx bx-link-external" style="color:#888;"></i>
                </a>
              </template>
            </div>
          </template>
        </div>
        <div class="ik-modal-footer">
          <button class="btn btn-light" @click="showDocsModal = false">Fermer</button>
        </div>
      </div>
    </div>
  </template>

</div>

<script>
function facturesPrestPage() {
  return {
    loading: true,
    items: [],
    prestataires: [],
    showModal: false,
    showGenerateModal: false,
    showDocsModal: false,
    docsItem: null,
    editing: false,
    editId: null,
    saving: false,
    generating: false,
    search: '',

    form: {
      numero: '',
      prestataire_id: '',
      montant_total: 0,
      montant_paye: 0,
      date_facture: '',
      date_echeance: '',
      statut: 'en_attente', motif_rejet: '',
      date_paiement: '',
      observations: '',
    },
    // Status and paid amount of the invoice when the modal opened (to leave "Payée" cleanly)
    statutBefore: 'en_attente',
    paidBefore: 0,

    genForm: {
      date_debut: '',
      date_fin: '',
      prestataire_id: '',
    },

    resetForm() {
      this.form = {
        numero: '',
        prestataire_id: '',
        montant_total: 0,
        montant_paye: 0,
        date_facture: '',
        date_echeance: '',
        statut: 'en_attente', motif_rejet: '',
        date_paiement: '',
        observations: '',
      };
      this.statutBefore = 'en_attente';
      this.paidBefore = 0;
    },

    async load() {
      this.loading = true;
      try {
        let url = '/api/factures-prestataires?';
        if (this.search) url += 'search=' + encodeURIComponent(this.search) + '&';

        const res = await api(url);
        this.items = res.data || [];
      } catch (e) {
        toast('Erreur chargement des factures', 'error');
      }
      this.loading = false;
    },

    async loadPrestataires() {
      try {
        const res = await api('/api/prestataires');
        this.prestataires = res.data || [];
      } catch (e) {
        // silent
      }
    },

    openCreate() {
      this.editing = false;
      this.editId = null;
      this.resetForm();
      this.loadPrestataires();
      this.showModal = true;
    },

    openEdit(item) {
      this.editing = true;
      this.editId = item.id;
      this.form = {
        numero: item.numero || '',
        prestataire_id: item.prestataire_id || '',
        montant_total: parseInt(item.montant_total) || 0,
        montant_paye: parseInt(item.montant_paye_effectif ?? item.montant_paye) || 0,
        date_facture: item.date_facture || '',
        date_echeance: item.date_echeance || '',
        statut: item.statut || 'en_attente',
        date_paiement: item.date_paiement || '',
        motif_rejet: item.motif_rejet || '',
        observations: item.observations || '',
      };
      this.statutBefore = this.form.statut;
      this.paidBefore = this.form.montant_paye;
      this.loadPrestataires();
      this.showModal = true;
    },

    openGenerate() {
      this.genForm = { date_debut: '', date_fin: '', prestataire_id: '' };
      this.loadPrestataires();
      this.showGenerateModal = true;
    },

    async save() {
      this.saving = true;
      try {
        const body = {
          prestataire_id: this.form.prestataire_id,
          montant_total: this.form.montant_total,
          montant_paye: this.form.montant_paye,
          date_facture: this.form.date_facture,
          date_echeance: this.form.date_echeance,
          statut: this.form.statut,
          date_paiement: this.form.statut === 'payee' ? this.form.date_paiement : '',
          observations: this.form.observations,
        };
        if (this.form.statut === 'rejetee') {
          if ((this.form.motif_rejet || '').trim().length < 3) {
            toast('Indiquez le motif du rejet', 'error');
            this.saving = false;
            return;
          }
          body.motif_rejet = this.form.motif_rejet;
          body.montant_paye = 0;
        }

        let res;
        if (this.editing) {
          res = await api('/api/factures-prestataires/' + this.editId, { method: 'POST', body });
          toast('Facture mise à jour');
        } else {
          res = await api('/api/factures-prestataires', { method: 'POST', body });
          toast('Facture créée');
        }
        if (res && res.statut && res.statut !== body.statut) {
          toast('Statut enregistré : ' + this.formatStatut(res.statut), 'info');
        }
        if (res && res.pec_liberees > 0) {
          toast(res.pec_liberees + ' prise(s) en charge redevenue(s) à facturer', 'info');
        }
        this.showModal = false;
        await this.load();
      } catch (e) {
        toast(e.error || 'Erreur lors de l’enregistrement', 'error');
      }
      this.saving = false;
    },

    async generate() {
      if (!this.genForm.date_debut || !this.genForm.date_fin) {
        toast('Veuillez renseigner les dates', 'error');
        return;
      }
      this.generating = true;
      try {
        const body = {
          date_debut: this.genForm.date_debut,
          date_fin: this.genForm.date_fin,
        };
        if (this.genForm.prestataire_id) {
          body.prestataire_id = this.genForm.prestataire_id;
        }
        const res = await api('/api/factures-prestataires/generate', { method: 'POST', body });
        toast(res.count + ' facture(s) générée(s)');
        this.showGenerateModal = false;
        await this.load();
      } catch (e) {
        toast(e.error || 'Erreur lors de la génération', 'error');
      }
      this.generating = false;
    },

    async remove(item) {
      if (!window.confirm('Supprimer la facture « ' + item.numero + ' » ?')) return;
      try {
        await api('/api/factures-prestataires/' + item.id, { method: 'DELETE' });
        toast('Facture supprimée');
        this.load();
      } catch (e) {
        toast(e.error || 'Erreur lors de la suppression', 'error');
      }
    },

    openEtat(item) {
      window.open('/api/factures-prestataires/' + item.id + '/etat', '_blank');
    },

    openEtatGlobal() {
      const ids = this.items.map(i => i.id).join(',');
      window.open('/api/factures-prestataires/etat-global' + (ids ? '?ids=' + ids : ''), '_blank');
    },

    viewDocs(item) {
      this.docsItem = item;
      this.showDocsModal = true;
    },

    // Paid amount and balance as displayed: a "Payée" invoice is fully paid (src/core/Invoices.php)
    paidOf(item) {
      return parseInt(item.montant_paye_effectif ?? item.montant_paye) || 0;
    },
    restOf(item) {
      return item.reste_a_payer !== undefined ? (parseInt(item.reste_a_payer) || 0)
        : Math.max(0, (parseInt(item.montant_total) || 0) - this.paidOf(item));
    },

    today() {
      const d = new Date();
      return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    },

    // Status ↔ paid amount in the modal, same rules as the server (Invoices::normalisePayment)
    onStatutChange() {
      const total = Number(this.form.montant_total) || 0;
      const paid = Number(this.form.montant_paye) || 0;
      if (this.form.statut === 'rejetee') {
        this.form.montant_paye = 0;
      } else if (this.form.statut === 'payee') {
        this.form.montant_paye = total;
        if (!this.form.date_paiement) this.form.date_paiement = this.today();
      } else if (total > 0 && paid >= total) {
        // Leaving "Payée": back to the partial amount paid before, else nothing paid
        this.form.montant_paye = this.paidBefore < total ? this.paidBefore : 0;
      }
    },
    onPaidChange() {
      const total = Number(this.form.montant_total) || 0;
      const paid = Number(this.form.montant_paye) || 0;
      const before = ['en_attente', 'validee'].includes(this.statutBefore) ? this.statutBefore : 'validee';
      if (total > 0 && paid >= total) {
        this.form.statut = 'payee';
        if (!this.form.date_paiement) this.form.date_paiement = this.today();
      } else if (paid > 0 && this.form.statut !== 'partiel') {
        this.form.statut = 'partiel';
      } else if (paid === 0 && ['partiel', 'payee'].includes(this.form.statut)) {
        this.form.statut = before;
      }
    },
    onTotalChange() {
      if (this.form.statut === 'payee') this.form.montant_paye = Number(this.form.montant_total) || 0;
    },

    formatStatut(s) {
      const map = {
        en_attente: 'En attente',
        validee: 'Validée',
        partiel: 'Partiel',
        payee: 'Payée',
        rejetee: 'Rejetée',
      };
      return map[s] || s;
    },
  };
}
</script>

<?php require basePath('src/views/layout-bottom.php'); ?>
