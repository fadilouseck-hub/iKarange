<?php
$user = requireAuth();
if (!hasPermission('souscriptions')) {
    redirect('/');
}
$pageTitle = 'Ajustement annuel';
$activeTab = 'souscriptions';
require basePath('src/views/layout.php');
?>

<style>
  .row-sub { font-size:0.75rem; color:#999; }
  .row-name { font-weight:600; color:#1a3a3a; }
  .sub-nav { display:flex; gap:0.5rem; flex-wrap:wrap; margin-bottom:1rem; }
  .sub-section-title { font-size:0.78rem; font-weight:700; text-transform:uppercase; letter-spacing:0.04em; color:#78909c; margin:0 0 0.5rem; }
  .sub-bracket.current td { background:#fff3e0; font-weight:700; }
  .sub-grid td, .sub-grid th { font-size:0.82rem; padding:0.55rem 0.7rem !important; }
  .sub-grid td.num { white-space:nowrap; }
  .badge-st-pending_payment { background:#fff3e0; color:#e65100; }
  .badge-st-active { background:#e6f9f1; color:#15803d; }
  .badge-st-cancelled, .badge-st-expired { background:#eceff1; color:#78909c; }
</style>

<div x-data="adjustmentPage()" x-init="load()">

  <div class="sub-nav">
    <a class="btn btn-sm btn-light" href="/souscriptions"><i class="bx bx-list-ul"></i> Demandes</a>
    <a class="btn btn-sm btn-light" href="/baremes-cotation"><i class="bx bx-calculator"></i> Bar&egrave;mes de cotation</a>
    <a class="btn btn-sm btn-primary" href="/ajustement-annuel"><i class="bx bx-line-chart"></i> Ajustement annuel</a>
  </div>

  <!-- Period -->
  <div class="ik-card mb-3">
    <div style="display:flex;gap:0.75rem;align-items:flex-end;flex-wrap:wrap;">
      <div><label class="form-label">Du</label><input type="date" class="form-control form-control-sm" x-model="from"></div>
      <div><label class="form-label">Au</label><input type="date" class="form-control form-control-sm" x-model="to"></div>
      <button class="btn btn-primary btn-sm" @click="load()" :disabled="loading"><i class="bx bx-calculator"></i> Calculer</button>
      <button class="btn btn-light btn-sm" @click="preset('last12')">12 derniers mois</button>
      <button class="btn btn-light btn-sm" @click="preset('lastYear')" x-text="'Année ' + (new Date().getFullYear() - 1)"></button>
      <div class="row-sub" style="margin-left:auto;max-width:460px;">
        Portefeuille de la souscription en ligne : primes encaiss&eacute;es (paiements en ligne et paiements enregistr&eacute;s)
        et sinistres (remboursements valid&eacute;s ou pay&eacute;s, prises en charge approuv&eacute;es) des b&eacute;n&eacute;ficiaires, par date de soins.
      </div>
    </div>
  </div>

  <template x-if="data">
    <div>
      <div class="row g-3 mb-3">
        <div class="col-md-3">
          <div class="stat-card">
            <div class="stat-label">Primes encaiss&eacute;es</div>
            <div class="stat-value" style="font-size:1.35rem;" x-text="fmtMoney(data.premiums)"></div>
            <div class="stat-sub" x-text="data.details.payments + ' paiement(s) · en ligne ' + fmtMoney(data.details.onlinePayments) + ' · hors ligne ' + fmtMoney(data.details.manualPayments)"></div>
            <div class="stat-icon" style="background:#e6f9f1;color:#15803d;"><i class="bx bx-wallet"></i></div>
          </div>
        </div>
        <div class="col-md-3">
          <div class="stat-card">
            <div class="stat-label">Sinistres</div>
            <div class="stat-value" style="font-size:1.35rem;" x-text="fmtMoney(data.claims)"></div>
            <div class="stat-sub" x-text="'remboursements ' + fmtMoney(data.details.reimbursements) + ' · tiers payant ' + fmtMoney(data.details.directBilling)"></div>
            <div class="stat-icon" style="background:#fce4ec;color:#c62828;"><i class="bx bx-plus-medical"></i></div>
          </div>
        </div>
        <div class="col-md-3">
          <div class="stat-card">
            <div class="stat-label">Ratio S/P</div>
            <div class="stat-value" style="font-size:1.35rem;" :style="ratioColor(data.ratio)" x-text="data.ratio === null ? '—' : fmtRatio(data.ratio)"></div>
            <div class="stat-sub" x-text="data.details.contracts + ' contrat(s) · ' + data.details.members + ' bénéficiaire(s)'"></div>
            <div class="stat-icon" style="background:#e3f2fd;color:#1565c0;"><i class="bx bx-pie-chart-alt"></i></div>
          </div>
        </div>
        <div class="col-md-3">
          <div class="stat-card">
            <div class="stat-label">Proposition</div>
            <div class="stat-value" style="font-size:1.35rem;"
                 x-text="data.ratio === null ? '—' : (data.revision ? 'Révision tarifaire' : 'Majoration ' + data.proposedRate + ' %')"></div>
            <div class="stat-sub" x-text="data.ratio === null ? 'Aucune prime encaissée sur la période' : 'Tranche ' + (data.bracket ? data.bracket.label : '—')"></div>
            <div class="stat-icon" style="background:#fff3e0;color:#e65100;"><i class="bx bx-trending-up"></i></div>
          </div>
        </div>
      </div>

      <div class="row g-3">
        <div class="col-lg-5">
          <div class="ik-card mb-3">
            <div class="sub-section-title">Tranches S/P</div>
            <table class="ik-table sub-grid">
              <thead><tr><th>S/P</th><th>Majoration propos&eacute;e</th></tr></thead>
              <tbody>
                <template x-for="(b, i) in data.brackets" :key="i">
                  <tr class="sub-bracket" :class="{ current: isCurrent(b) }">
                    <td><i class="bx bx-right-arrow-alt" x-show="isCurrent(b)"></i> <span x-text="b.label"></span></td>
                    <td x-text="b.rate === null ? 'Révision tarifaire' : b.rate + ' %'"></td>
                  </tr>
                </template>
              </tbody>
            </table>
            <div class="row-sub mt-1">Tranches modifiables dans <a href="/baremes-cotation#parametres">Bar&egrave;mes de cotation &rsaquo; Param&egrave;tres</a>.</div>
          </div>

          <div class="ik-card mb-3">
            <div class="sub-section-title">Enregistrer la d&eacute;cision</div>
            <div class="row g-2">
              <div class="col-7">
                <label class="form-label">D&eacute;cision</label>
                <select class="form-select form-select-sm" x-model="form.decision">
                  <template x-for="(label, code) in decisions" :key="code"><option :value="code" x-text="label"></option></template>
                </select>
              </div>
              <div class="col-5" x-show="form.decision === 'majoration'">
                <label class="form-label">Majoration d&eacute;cid&eacute;e (%)</label>
                <input type="number" class="form-control form-control-sm" min="0" max="500" x-model="form.decidedRate">
              </div>
              <div class="col-12">
                <label class="form-label">Note (comit&eacute;, r&eacute;f&eacute;rence&hellip;)</label>
                <textarea class="form-control form-control-sm" rows="2" maxlength="2000" x-model="form.note"></textarea>
              </div>
            </div>
            <div class="row-sub mt-1">Appliqu&eacute;e aux renouvellements (le renouvellement n'est pas encore automatis&eacute;).</div>
            <div style="display:flex;justify-content:flex-end;gap:0.5rem;align-items:center;margin-top:0.5rem;">
              <span style="color:#c62828;font-size:0.82rem;" x-text="formError"></span>
              <button class="btn btn-primary btn-sm" @click="record()" :disabled="saving"><i class="bx bx-save"></i> Enregistrer</button>
            </div>
          </div>
        </div>

        <div class="col-lg-7">
          <div class="ik-card mb-3" style="padding:0;overflow-x:auto;">
            <div class="sub-section-title" style="padding:1rem 1rem 0;">D&eacute;tail par contrat</div>
            <template x-if="!data.contracts.length"><div class="empty-state"><i class="bx bx-file"></i><p>Aucun contrat issu de la souscription en ligne</p></div></template>
            <template x-if="data.contracts.length">
              <table class="ik-table sub-grid">
                <thead><tr><th>Contrat</th><th>Formule</th><th>B&eacute;n&eacute;f.</th><th>Primes</th><th>Sinistres</th><th>S/P</th></tr></thead>
                <tbody>
                  <template x-for="c in data.contracts" :key="c.policyId">
                    <tr>
                      <td>
                        <div class="row-name"><a :href="'/souscriptions/' + c.applicationId" x-text="c.number" style="text-decoration:none;"></a></div>
                        <div class="row-sub" x-text="c.holder"></div>
                        <div class="row-sub">
                          <span class="badge-status" :class="'badge-st-' + c.status" x-text="policyLabel(c.status)"></span>
                          <span x-text="c.startDate ? fmtDate(c.startDate) + ' → ' + fmtDate(c.endDate) : ''"></span>
                        </div>
                      </td>
                      <td x-text="c.formula || '—'"></td>
                      <td x-text="c.members"></td>
                      <td style="white-space:nowrap;" x-text="fmtMoney(c.premiums)"></td>
                      <td style="white-space:nowrap;">
                        <span x-text="fmtMoney(c.claims)"></span>
                        <div class="row-sub" x-show="c.claims" x-text="'R ' + fmtMoney(c.reimbursements) + ' · TP ' + fmtMoney(c.directBilling)"></div>
                      </td>
                      <td class="num" :style="ratioColor(c.ratio)" x-text="c.ratio === null ? '—' : fmtRatio(c.ratio)"></td>
                    </tr>
                  </template>
                  <tr style="font-weight:700;">
                    <td colspan="3">Total du portefeuille</td>
                    <td class="num" x-text="fmtMoney(data.premiums)"></td>
                    <td class="num" x-text="fmtMoney(data.claims)"></td>
                    <td class="num" x-text="data.ratio === null ? '—' : fmtRatio(data.ratio)"></td>
                  </tr>
                </tbody>
              </table>
            </template>
          </div>
        </div>
      </div>

      <div class="ik-card mb-3" style="padding:0;overflow-x:auto;">
        <div class="sub-section-title" style="padding:1rem 1rem 0;">D&eacute;cisions enregistr&eacute;es</div>
        <template x-if="!history.length"><div class="empty-state"><i class="bx bx-history"></i><p>Aucune d&eacute;cision</p></div></template>
        <template x-if="history.length">
          <table class="ik-table sub-grid">
            <thead><tr><th>Date</th><th>P&eacute;riode</th><th>Primes</th><th>Sinistres</th><th>S/P</th><th>Tranche</th><th>Propos&eacute;e</th><th>D&eacute;cision</th><th>Note</th></tr></thead>
            <tbody>
              <template x-for="h in history" :key="h.id">
                <tr>
                  <td style="white-space:nowrap;"><span x-text="fmtDate(h.created_at)"></span><div class="row-sub" x-text="h.user_name || ''"></div></td>
                  <td style="white-space:nowrap;" x-text="fmtDate(h.period_start) + ' → ' + fmtDate(h.period_end)"></td>
                  <td class="num" x-text="fmtMoney(h.premiums)"></td>
                  <td class="num" x-text="fmtMoney(h.claims)"></td>
                  <td class="num" x-text="h.ratio === null ? '—' : fmtRatio(Number(h.ratio))"></td>
                  <td x-text="h.bracket || '—'"></td>
                  <td x-text="h.proposed_rate === null ? (h.bracket ? 'Révision' : '—') : h.proposed_rate + ' %'"></td>
                  <td style="font-weight:600;" x-text="h.decisionLabel + (h.decided_rate !== null ? ' ' + h.decided_rate + ' %' : '')"></td>
                  <td style="max-width:260px;white-space:pre-wrap;" x-text="h.note || ''"></td>
                </tr>
              </template>
            </tbody>
          </table>
        </template>
      </div>
    </div>
  </template>
</div>

<script>
function adjustmentPage() {
  return {
    loading: false,
    saving: false,
    from: '',
    to: '',
    data: null,
    history: [],
    decisions: { majoration: 'Majoration', revision_tarifaire: 'Révision tarifaire' },
    form: { decision: 'majoration', decidedRate: '', note: '' },
    formError: '',

    async load() {
      this.loading = true;
      const query = new URLSearchParams();
      if (this.from) query.set('from', this.from);
      if (this.to) query.set('to', this.to);
      try {
        const res = await api('/api/souscriptions/ajustement' + (query.toString() ? '?' + query : ''));
        this.data = res.data;
        this.history = res.history || [];
        this.decisions = res.decisions || this.decisions;
        this.from = res.data.periodStart;
        this.to = res.data.periodEnd;
        this.form.decision = res.data.revision ? 'revision_tarifaire' : 'majoration';
        this.form.decidedRate = res.data.proposedRate !== null ? res.data.proposedRate : '';
      } catch (e) {
        toast(e.error || 'Erreur de calcul', 'error');
      }
      this.loading = false;
    },

    preset(kind) {
      const pad = n => String(n).padStart(2, '0');
      const iso = d => d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
      const today = new Date();
      if (kind === 'lastYear') {
        const y = today.getFullYear() - 1;
        this.from = y + '-01-01';
        this.to = y + '-12-31';
      } else {
        const start = new Date(today.getFullYear(), today.getMonth() - 12, today.getDate() + 1);
        this.from = iso(start);
        this.to = iso(today);
      }
      this.load();
    },

    isCurrent(b) {
      return !!this.data.bracket && this.data.bracket.min === b.min && this.data.bracket.max === b.max;
    },

    async record() {
      this.formError = '';
      const label = this.decisions[this.form.decision] + (this.form.decision === 'majoration' ? ' de ' + this.form.decidedRate + ' %' : '');
      if (!confirm('Enregistrer la décision « ' + label + ' » pour la période du ' + this.fmtDate(this.data.periodStart) + ' au ' + this.fmtDate(this.data.periodEnd) + ' ?')) return;
      this.saving = true;
      try {
        await api('/api/souscriptions/ajustement', { method: 'POST', body: {
          from: this.data.periodStart, to: this.data.periodEnd, decision: this.form.decision,
          decidedRate: this.form.decision === 'majoration' ? this.form.decidedRate : null, note: this.form.note,
        } });
        toast('Décision enregistrée', 'success');
        this.form.note = '';
        await this.load();
      } catch (e) {
        this.formError = e.error || 'Erreur';
      }
      this.saving = false;
    },

    /** dd/mm/yyyy of a Y-m-d (or "Y-m-d H:i:s") value, without any time-zone shift. */
    fmtDate(d) {
      const m = String(d || '').match(/^(\d{4})-(\d{2})-(\d{2})/);
      return m ? m[3] + '/' + m[2] + '/' + m[1] : '';
    },
    fmtRatio(r) { return new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 1 }).format(r) + ' %'; },
    /** Colour of a ratio from its bracket (same rule as the server: min ≤ ratio < max + 1). */
    ratioColor(r) {
      if (r === null || r === undefined || !this.data) return '';
      const b = (this.data.brackets || []).find(x => r >= Number(x.min) && (x.max === null || r < Number(x.max) + 1));
      if (!b) return '';
      return b.rate === null ? 'color:#c62828' : (Number(b.rate) === 0 ? 'color:#15803d' : 'color:#e65100');
    },
    policyLabel(s) { return { pending_payment: 'Paiement attendu', active: 'Actif', cancelled: 'Annulé', expired: 'Expiré' }[s] || s; },
  };
}
</script>

<?php require basePath('src/views/layout-bottom.php'); ?>
