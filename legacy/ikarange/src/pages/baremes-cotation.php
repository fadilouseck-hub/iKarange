<?php
$user = requireAuth();
if (!hasPermission('souscriptions')) {
    redirect('/');
}
$pageTitle = 'Barèmes de cotation';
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
  .sub-banner.big { font-size:0.95rem; padding:1rem 1.25rem; }
  .sub-section-title { font-size:0.78rem; font-weight:700; text-transform:uppercase; letter-spacing:0.04em; color:#78909c; margin:1rem 0 0.5rem; }
  .sub-grid td, .sub-grid th { font-size:0.8rem; vertical-align:middle; padding:0.35rem 0.45rem !important; }
  .sub-grid input.form-control-sm, .sub-grid select.form-select-sm { padding:0.25rem 0.4rem; font-size:0.8rem; }
  .sub-grid tr.group td { background:#f7f9fa; font-weight:700; font-size:0.72rem; text-transform:uppercase; color:#607d8b; letter-spacing:0.04em; }
  .sub-grid tr.disabled td { color:#aaa; }
  .sub-tag { display:inline-block; padding:0.1rem 0.5rem; border-radius:12px; font-size:0.7rem; font-weight:600; }
  .sub-tag.prov { background:#fff3e0; color:#e65100; }
  .sub-tag.off { background:#eceff1; color:#78909c; }
  .sub-tag.hl { background:#e3f2fd; color:#1565c0; }
  .sub-scroll { overflow-x:auto; }
  .sub-guarantees { min-width:1060px; }
  .sub-guarantees thead tr.cols th { text-align:center; font-size:0.7rem; color:#607d8b; border-bottom:1px solid #e9ecef; padding-bottom:0.15rem !important; }
  .sub-guarantees .claims { background:#f5fafa; }
  .sub-guarantees select.form-select-sm { padding-right:1.3rem; background-position:right 0.3rem center; background-size:10px 8px; }
</style>

<div x-data="baremesCotationPage()" x-init="init()">

  <div class="sub-nav">
    <a class="btn btn-sm btn-light" href="/souscriptions"><i class="bx bx-list-ul"></i> Demandes</a>
    <a class="btn btn-sm btn-primary" href="/baremes-cotation"><i class="bx bx-calculator"></i> Bar&egrave;mes de cotation</a>
    <a class="btn btn-sm btn-light" href="/ajustement-annuel"><i class="bx bx-line-chart"></i> Ajustement annuel</a>
  </div>

  <template x-if="provisional">
    <div class="sub-banner warn big">
      <i class="bx bx-error"></i>
      <div><strong>Tarifs provisoires en ligne.</strong> Au moins une formule active est marqu&eacute;e &laquo; provisoire &raquo; :
        les applications affichent &laquo; Tarif provisoire &raquo; et les primes calcul&eacute;es ne sont pas celles de l'assureur.
        Saisissez les bar&egrave;mes re&ccedil;us (prix par b&eacute;n&eacute;ficiaire et tranche d'&acirc;ge), puis d&eacute;cochez &laquo; Provisoire &raquo;.</div>
    </div>
  </template>
  <template x-if="matrixLoaded === false">
    <div class="sub-banner danger">
      <i class="bx bx-error"></i>
      <div><strong>Matrice de tarification non charg&eacute;e : les demandes partent toutes en &eacute;tude.</strong>
        Importez le fichier de l'assureur dans l'onglet &laquo; Matrice m&eacute;dicale &raquo;.</div>
    </div>
  </template>

  <div style="display:flex;gap:0.5rem;flex-wrap:wrap;margin-bottom:1rem;">
    <template x-for="t in tabs" :key="t.key">
      <button class="btn btn-sm" :class="tab === t.key ? 'btn-primary' : 'btn-light'" @click="setTab(t.key)">
        <i :class="t.icon"></i> <span x-text="t.label"></span>
      </button>
    </template>
  </div>

  <!-- ═════════ Formulas ═════════ -->
  <div x-show="tab === 'formules'">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:0.75rem;margin-bottom:0.75rem;">
      <div class="row-sub">Formules propos&eacute;es dans les applications (souscription en ligne). Les prix sont annuels, en F CFA, par b&eacute;n&eacute;ficiaire.</div>
      <button class="btn btn-primary btn-sm" @click="openFormula(null)"><i class="bx bx-plus"></i> Nouvelle formule</button>
    </div>
    <div class="ik-card" style="padding:0;overflow-x:auto;">
      <template x-if="formulas.length === 0 && !loading.formules">
        <div class="empty-state"><i class="bx bx-calculator"></i><p>Aucune formule</p></div>
      </template>
      <template x-if="formulas.length > 0">
        <table class="ik-table">
          <thead><tr><th>Formule</th><th>Couverture</th><th>Prix</th><th>Plafond annuel</th><th>Ayants droit</th><th>&Eacute;tat</th><th>Actions</th></tr></thead>
          <tbody>
            <template x-for="f in formulas" :key="f.id">
              <tr>
                <td>
                  <div class="row-name" x-text="f.name"></div>
                  <div class="row-sub" x-text="f.code + (f.tagline ? ' · ' + f.tagline : '')"></div>
                </td>
                <td>
                  <div x-text="f.coverageRate + ' %'"></div>
                  <div class="row-sub" x-text="f.territorialities.map(t => t.label).join(', ')"></div>
                </td>
                <td>
                  <div x-text="f.prices.length ? 'dès ' + fmtMoney(minPrice(f)) : 'aucun prix'"></div>
                  <div class="row-sub" x-text="f.prices.length + ' ligne(s) · ' + f.guarantees.length + ' garantie(s)'"></div>
                </td>
                <td x-text="limitsText(f)"></td>
                <td x-text="f.maxDependents"></td>
                <td>
                  <span class="sub-tag" :class="f.isActive ? 'hl' : 'off'" x-text="f.isActive ? 'Active' : 'Inactive'"></span>
                  <span class="sub-tag prov" x-show="f.provisional">Provisoire</span>
                  <span class="sub-tag hl" x-show="f.highlight">Mise en avant</span>
                </td>
                <td style="white-space:nowrap;">
                  <button class="action-btn edit" title="Modifier" @click="openFormula(f)"><i class="bx bx-edit"></i></button>
                  <button class="action-btn delete" title="Supprimer" @click="deleteFormula(f)"><i class="bx bx-trash"></i></button>
                </td>
              </tr>
            </template>
          </tbody>
        </table>
      </template>
    </div>
  </div>

  <!-- ═════════ Settings ═════════ -->
  <div x-show="tab === 'parametres'">
    <template x-if="settings">
      <div class="row g-3">
        <div class="col-lg-6">
          <div class="ik-card mb-3">
            <div class="sub-section-title" style="margin-top:0;">R&egrave;gles d'&acirc;ge</div>
            <div class="row g-2">
              <div class="col-6"><label class="form-label">&Acirc;ge maximal &agrave; la souscription</label><input type="number" class="form-control form-control-sm" min="0" max="120" x-model.number="settings.ageRules.maxSubscriptionAge"></div>
              <div class="col-6"><label class="form-label">&Acirc;ge maximal au renouvellement</label><input type="number" class="form-control form-control-sm" min="0" max="120" x-model.number="settings.ageRules.maxRenewalAge"></div>
              <div class="col-4"><label class="form-label">Majoration d&egrave;s (ans)</label><input type="number" class="form-control form-control-sm" min="0" max="120" x-model.number="settings.ageRules.surchargeFromAge"></div>
              <div class="col-4"><label class="form-label">jusqu'&agrave; (ans)</label><input type="number" class="form-control form-control-sm" min="0" max="120" x-model.number="settings.ageRules.surchargeToAge"></div>
              <div class="col-4"><label class="form-label">Taux (%)</label><input type="number" class="form-control form-control-sm" min="0" max="500" x-model.number="settings.ageRules.surchargeRate"></div>
            </div>
          </div>

          <div class="ik-card mb-3">
            <div class="sub-section-title" style="margin-top:0;">Questionnaire m&eacute;dical et acceptation</div>
            <table class="ik-table sub-grid">
              <thead><tr><th style="width:70px;">Cas</th><th>Action</th><th style="width:110px;">Surprime (%)</th></tr></thead>
              <tbody>
                <template x-for="n in ['1', '2', '3', '4']" :key="n">
                  <tr>
                    <td x-text="'Cas ' + n"></td>
                    <td>
                      <select class="form-select form-select-sm" x-model="settings.medicalCases[n].action">
                        <option value="none">Aucune (prime normale)</option>
                        <option value="surcharge">Surprime forfaitaire</option>
                        <option value="review">Examen par l'assureur</option>
                        <option value="refuse">Refus du b&eacute;n&eacute;ficiaire</option>
                      </select>
                    </td>
                    <td><input type="number" class="form-control form-control-sm" min="1" max="500" x-show="settings.medicalCases[n].action === 'surcharge'" x-model.number="settings.medicalCases[n].rate"></td>
                  </tr>
                </template>
              </tbody>
            </table>
            <div class="row-sub mt-1">Le cas d'un b&eacute;n&eacute;ficiaire est le niveau le plus &eacute;lev&eacute; d&eacute;clar&eacute; (matrice). La surprime est
              forfaitaire, une seule fois par b&eacute;n&eacute;ficiaire. Si son cas est refus&eacute; ou examin&eacute; et que vous l'acceptez, la surprime
              du cas inf&eacute;rieur d&eacute;clar&eacute; s'applique.</div>
            <div class="form-check mt-2">
              <input class="form-check-input" type="checkbox" id="setting-auto-approve" x-model="settings.autoApprove">
              <label class="form-check-label" for="setting-auto-approve">Accepter automatiquement les demandes sans examen m&eacute;dical</label>
            </div>
            <div class="form-check mt-2">
              <input class="form-check-input" type="checkbox" id="setting-pay-before-review" x-model="settings.payBeforeReview">
              <label class="form-check-label" for="setting-pay-before-review">Paiement possible avant la d&eacute;cision de l'assureur (paiement mis en attente)</label>
            </div>
            <div class="row-sub mt-1">Le demandeur peut payer le montant estim&eacute; d&egrave;s l'envoi. Accept&eacute;e : le contrat est activ&eacute;
              (compl&eacute;ment demand&eacute; ou remboursement d&ucirc; si la prime change). Refus&eacute;e ou annul&eacute;e : remboursement &agrave; effectuer
              (Souscriptions &rsaquo; Remboursements &agrave; effectuer).</div>
            <div class="row-sub mt-1">La demande est accept&eacute;e d&egrave;s son envoi et le lien de paiement part aussit&ocirc;t, si aucun
              b&eacute;n&eacute;ficiaire ne rel&egrave;ve d'un examen m&eacute;dical et si la matrice est charg&eacute;e. Sinon, elle attend votre d&eacute;cision.</div>
          </div>

          <div class="ik-card mb-3">
            <div class="sub-section-title" style="margin-top:0;">B&eacute;n&eacute;ficiaires</div>
            <div class="row g-2">
              <div class="col-6"><label class="form-label">Nombre maximal de conjoint(e)s</label><input type="number" class="form-control form-control-sm" min="1" max="10" x-model.number="settings.maxSpouses"></div>
              <div class="col-6"><label class="form-label">&Acirc;ge de la majorit&eacute; (souscripteur, documents adulte / mineur)</label><input type="number" class="form-control form-control-sm" min="10" max="25" x-model.number="settings.adultAge"></div>
            </div>
            <div class="row-sub mt-1">Le plafond d'ayants droit de chaque formule s'applique en plus (conjoint(e)s + enfants).
              Le souscripteur doit avoir au moins l'&acirc;ge de la majorit&eacute;. &Agrave; partir de cet &acirc;ge : pi&egrave;ce d'identit&eacute; et
              contr&ocirc;les adulte ; avant : extrait de naissance.
              Les applications appliquent ces valeurs sans mise &agrave; jour.</div>
          </div>

          <div class="ik-card mb-3">
            <div class="sub-section-title" style="margin-top:0;">Documents demand&eacute;s</div>
            <table class="ik-table sub-grid">
              <thead><tr><th>Document</th><th style="width:110px;">Obligatoire</th></tr></thead>
              <tbody>
                <template x-for="d in documentOptions" :key="d.key">
                  <tr>
                    <td><span x-text="d.label"></span> <span class="row-sub" x-show="d.appliesTo === 'adult'">(adultes)</span><span class="row-sub" x-show="d.appliesTo === 'minor'">(mineurs)</span></td>
                    <td><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" x-model="settings.documentRules[d.key].required"></div></td>
                  </tr>
                </template>
              </tbody>
            </table>
            <div class="row-sub mt-1">Un document obligatoire manquant bloque l'envoi de la demande ; les autres sont facultatifs.</div>
          </div>

          <div class="ik-card mb-3">
            <div class="sub-section-title" style="margin-top:0;">Contr&ocirc;les biom&eacute;triques (adultes)</div>
            <div class="row g-2">
              <div class="col-3"><label class="form-label">IMC maigreur &lt;</label><input type="number" step="0.1" class="form-control form-control-sm" x-model.number="settings.biometrics.bmi.underweight"></div>
              <div class="col-3"><label class="form-label">Surpoids d&egrave;s</label><input type="number" step="0.1" class="form-control form-control-sm" x-model.number="settings.biometrics.bmi.overweight"></div>
              <div class="col-3"><label class="form-label">Ob&eacute;sit&eacute; d&egrave;s</label><input type="number" step="0.1" class="form-control form-control-sm" x-model.number="settings.biometrics.bmi.obese"></div>
              <div class="col-3"><label class="form-label">Examen m&eacute;dical d&egrave;s</label><input type="number" step="0.1" class="form-control form-control-sm" x-model.number="settings.biometrics.bmi.review"></div>
            </div>
            <div class="row g-2 mt-1">
              <template x-for="t in [{ k: 'high', l: 'Tension &eacute;lev&eacute;e d&egrave;s' }, { k: 'veryHigh', l: 'Tr&egrave;s &eacute;lev&eacute;e d&egrave;s' }, { k: 'review', l: 'Examen m&eacute;dical d&egrave;s' }]" :key="t.k">
                <div class="col-4">
                  <label class="form-label" x-html="t.l + ' (mmHg)'"></label>
                  <div style="display:flex;gap:0.25rem;align-items:center;">
                    <input type="number" class="form-control form-control-sm" min="60" max="300" x-model.number="settings.biometrics.bloodPressure[t.k][0]" title="Systolique">
                    <span>/</span>
                    <input type="number" class="form-control form-control-sm" min="30" max="200" x-model.number="settings.biometrics.bloodPressure[t.k][1]" title="Diastolique">
                  </div>
                </div>
              </template>
            </div>
            <div class="row-sub mt-1">Seuils croissants. Tension : systolique / diastolique, l'une ou l'autre atteinte suffit. Les seuils
              &laquo; examen m&eacute;dical &raquo; envoient le b&eacute;n&eacute;ficiaire en examen par l'assureur.</div>
          </div>

          <div class="ik-card mb-3">
            <div class="sub-section-title" style="margin-top:0;">D&eacute;lais d'attente (&agrave; compter du d&eacute;but du contrat)</div>
            <table class="ik-table sub-grid">
              <thead><tr><th style="width:130px;">Code</th><th>Libell&eacute;</th><th>Libell&eacute; en anglais</th><th style="width:90px;">Mois</th><th style="width:40px;"></th></tr></thead>
              <tbody>
                <template x-for="(w, i) in settings.waitingPeriods" :key="i">
                  <tr>
                    <td><input type="text" class="form-control form-control-sm" x-model="w.code" maxlength="30"></td>
                    <td><input type="text" class="form-control form-control-sm" x-model="w.label" maxlength="80"></td>
                    <td><input type="text" class="form-control form-control-sm" x-model="w.labelEn" maxlength="80" placeholder="ex. Eyewear"></td>
                    <td><input type="number" class="form-control form-control-sm" min="0" max="60" x-model.number="w.months"></td>
                    <td><button class="action-btn delete" @click="settings.waitingPeriods.splice(i, 1)"><i class="bx bx-trash"></i></button></td>
                  </tr>
                </template>
              </tbody>
            </table>
            <button class="btn btn-sm btn-light mt-2" @click="settings.waitingPeriods.push({ code: '', label: '', labelEn: '', months: 6 })"><i class="bx bx-plus"></i> Ajouter</button>
            <div class="row-sub mt-1">Codes utilis&eacute;s pour signaler les sinistres : optique, maternite, prothese, chronique.
              Le libell&eacute; en anglais s'affiche dans les applications utilis&eacute;es en anglais (sinon le libell&eacute; fran&ccedil;ais).</div>
          </div>

          <div class="ik-card mb-3">
            <div class="sub-section-title" style="margin-top:0;">E-mails et paiement</div>
            <label class="form-label">Destinataires assureur (nouvelle demande, contrat activ&eacute;)</label>
            <textarea class="form-control form-control-sm" rows="2" x-model="notifyEmailsText" placeholder="souscription@assureur.sn, medecin.conseil@assureur.sn"></textarea>
            <div class="row-sub mt-1">S&eacute;par&eacute;s par des virgules. Vide : e-mail de contact de l'organisation.</div>
            <div class="row g-2 mt-1">
              <div class="col-6"><label class="form-label">Validit&eacute; du lien de paiement (jours)</label><input type="number" class="form-control form-control-sm" min="1" max="90" x-model.number="settings.paymentLinkDays"></div>
              <div class="col-6"><label class="form-label">Pr&eacute;fixe des num&eacute;ros d'adh&eacute;rent</label><input type="text" class="form-control form-control-sm" maxlength="6" x-model="settings.memberNumberPrefix" style="text-transform:uppercase;"></div>
            </div>
            <div class="row-sub mt-1">Le pr&eacute;fixe s'applique aux prochains contrats et num&eacute;ros d'adh&eacute;rent (les num&eacute;ros d&eacute;j&agrave; attribu&eacute;s ne changent pas).</div>
          </div>
        </div>

        <div class="col-lg-6">
          <div class="ik-card mb-3">
            <div class="sub-section-title" style="margin-top:0;">Ajustement annuel : tranches S/P (sinistres / primes)</div>
            <table class="ik-table sub-grid">
              <thead><tr><th style="width:80px;">De (%)</th><th style="width:80px;">&Agrave; (%)</th><th style="width:100px;">Majoration (%)</th><th>Libell&eacute;</th><th style="width:40px;"></th></tr></thead>
              <tbody>
                <template x-for="(b, i) in settings.spAdjustment" :key="i">
                  <tr>
                    <td><input type="number" class="form-control form-control-sm" min="0" x-model="b.min"></td>
                    <td><input type="number" class="form-control form-control-sm" min="0" x-model="b.max" placeholder="∞"></td>
                    <td><input type="number" class="form-control form-control-sm" min="0" max="500" x-model="b.rate" placeholder="révision"></td>
                    <td><input type="text" class="form-control form-control-sm" maxlength="80" x-model="b.label"></td>
                    <td><button class="action-btn delete" @click="settings.spAdjustment.splice(i, 1)"><i class="bx bx-trash"></i></button></td>
                  </tr>
                </template>
              </tbody>
            </table>
            <button class="btn btn-sm btn-light mt-2" @click="settings.spAdjustment.push({ min: '', max: '', rate: '', label: '' })"><i class="bx bx-plus"></i> Ajouter une tranche</button>
            <div class="row-sub mt-1">&laquo; &Agrave; &raquo; vide : pas de borne sup&eacute;rieure. Majoration vide : r&eacute;vision tarifaire.</div>
          </div>
          <div style="display:flex;gap:0.5rem;justify-content:flex-end;align-items:center;">
            <span style="color:#c62828;font-size:0.82rem;" x-text="settingsError"></span>
            <button class="btn btn-light" @click="loadSettings()">Annuler les modifications</button>
            <button class="btn btn-primary" @click="saveSettings()" :disabled="saving"><i class="bx bx-save"></i> Enregistrer les param&egrave;tres</button>
          </div>
        </div>
      </div>
    </template>
  </div>

  <!-- ═════════ Matrix ═════════ -->
  <div x-show="tab === 'matrice'">
    <div class="sub-banner warn">
      <i class="bx bx-lock-alt"></i>
      <div><strong>Donn&eacute;es confidentielles de l'assureur.</strong> Taux, niveaux et exclusions par affection : ne les copiez pas hors
        de cet espace. Ils ne sont jamais envoy&eacute;s aux applications.</div>
    </div>

    <div class="ik-card mb-3">
      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:0.75rem;">
        <div>
          <template x-if="matrix.active">
            <div>
              <div class="row-name" x-text="'Version active : ' + matrix.active.version"></div>
              <div class="row-sub" x-text="(matrix.active.source || '') + ' · ' + fmtDateTimeLocal(matrix.active.createdAt) + ' · ' + Object.keys(matrix.active.data.items || {}).length + ' affection(s)'"></div>
            </div>
          </template>
          <template x-if="!matrix.active"><div class="row-name" style="color:#c62828;">Aucune matrice charg&eacute;e</div></template>
        </div>
        <div style="display:flex;gap:0.5rem;flex-wrap:wrap;align-items:center;">
          <label class="btn btn-sm btn-light" style="margin:0;" :class="{ disabled: importing }">
            <i class="bx" :class="importing ? 'bx-loader-alt bx-spin' : 'bx-upload'"></i> Importer un fichier Excel/CSV
            <input type="file" accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv" style="display:none;" :disabled="importing" @change="importMatrix($event)">
          </label>
          <a class="btn btn-sm btn-light" href="/api/baremes-cotation/matrix/export?format=xlsx" x-show="matrix.active"><i class="bx bx-download"></i> Exporter (Excel)</a>
          <a class="btn btn-sm btn-light" href="/api/baremes-cotation/matrix/export?format=xlsx" x-show="!matrix.active" title="Toutes les affections du questionnaire, sans r&egrave;gle : &agrave; remplir puis importer"><i class="bx bx-download"></i> T&eacute;l&eacute;charger le mod&egrave;le</a>
          <a class="btn btn-sm btn-light" href="/api/baremes-cotation/matrix/export?format=csv" :title="matrix.active ? 'Exporter (CSV, s&eacute;parateur ;)' : 'Mod&egrave;le (CSV, s&eacute;parateur ;)'"><i class="bx bx-download"></i> CSV</a>
        </div>
      </div>
      <div class="row-sub" style="margin-top:0.5rem;">
        Formats accept&eacute;s : Excel (.xlsx) ou CSV (s&eacute;parateur ;). Exportez la matrice (ou le mod&egrave;le), modifiez-la dans Excel
        sans changer les en-t&ecirc;tes ni les identifiants, puis importez-la : elle devient une nouvelle version active.
      </div>
      <template x-if="importError">
        <div style="color:#c62828;font-size:0.82rem;white-space:pre-wrap;margin-top:0.5rem;max-height:240px;overflow:auto;" x-text="importError"></div>
      </template>
      <template x-if="importNotes.length">
        <details style="margin-top:0.6rem;font-size:0.8rem;">
          <summary style="cursor:pointer;color:#e65100;" x-text="importNotes.length + ' remarque(s) sur le fichier import&eacute;'"></summary>
          <ul style="margin:0.3rem 0 0;padding-left:1.1rem;"><template x-for="(w, i) in importNotes" :key="i"><li x-text="w"></li></template></ul>
        </details>
      </template>
      <template x-if="matrix.warnings.length">
        <details style="margin-top:0.6rem;font-size:0.8rem;">
          <summary style="cursor:pointer;color:#e65100;" x-text="matrix.warnings.length + ' remarque(s) de validation'"></summary>
          <ul style="margin:0.3rem 0 0;padding-left:1.1rem;"><template x-for="(w, i) in matrix.warnings" :key="i"><li x-text="w"></li></template></ul>
        </details>
      </template>
    </div>

    <template x-if="edit">
      <div>
        <div class="row g-3">
          <div class="col-lg-4">
            <div class="ik-card mb-3">
              <div class="sub-section-title" style="margin-top:0;">Familles de pathologies</div>
              <table class="ik-table sub-grid">
                <thead><tr><th style="width:120px;">Identifiant</th><th>Libell&eacute;</th><th style="width:36px;"></th></tr></thead>
                <tbody>
                  <template x-for="(fam, i) in edit.families" :key="i">
                    <tr>
                      <td><input type="text" class="form-control form-control-sm" x-model="fam.id" maxlength="40"></td>
                      <td><input type="text" class="form-control form-control-sm" x-model="fam.label" maxlength="80"></td>
                      <td><button class="action-btn delete" title="Retirer" @click="removeFamily(i)"><i class="bx bx-trash"></i></button></td>
                    </tr>
                  </template>
                </tbody>
              </table>
              <button class="btn btn-sm btn-light mt-2" @click="edit.families.push({ id: '', label: '' })"><i class="bx bx-plus"></i> Ajouter une famille</button>
              <div class="row-sub mt-2">&laquo; lifestyle &raquo; (mode de vie) et &laquo; history &raquo; (ant&eacute;c&eacute;dents) : leurs taux s'ajoutent sans compter dans la limite de familles major&eacute;es.</div>
              <label class="form-label mt-3">Familles major&eacute;es au maximum (proposition automatique)</label>
              <input type="number" class="form-control form-control-sm" min="0" max="20" x-model.number="edit.maxSurchargedFamilies" style="width:100px;">
            </div>
            <div class="ik-card mb-3">
              <div class="sub-section-title" style="margin-top:0;">Versions</div>
              <ul class="list-unstyled" style="font-size:0.8rem;margin:0;">
                <template x-for="v in matrix.versions" :key="v.id">
                  <li style="display:flex;justify-content:space-between;gap:0.5rem;padding:0.3rem 0;border-bottom:1px solid #f3f3f3;">
                    <div>
                      <strong x-text="v.version"></strong> <span class="sub-tag hl" x-show="v.isActive">active</span>
                      <div class="row-sub" x-text="fmtDateTimeLocal(v.createdAt) + ' · ' + v.items + ' affection(s) · ' + (v.source || '')"></div>
                    </div>
                    <div style="white-space:nowrap;">
                      <a class="action-btn download" title="Exporter (Excel)" :href="'/api/baremes-cotation/matrix/export?format=xlsx&amp;id=' + v.id"><i class="bx bx-download"></i></a>
                      <button class="action-btn edit" title="R&eacute;activer" x-show="!v.isActive" @click="activateVersion(v)"><i class="bx bx-revision"></i></button>
                    </div>
                  </li>
                </template>
                <template x-if="!matrix.versions.length"><li class="row-sub">Aucune version.</li></template>
              </ul>
            </div>
          </div>

          <div class="col-lg-8">
            <div class="ik-card mb-3" style="padding:0;overflow-x:auto;">
              <table class="ik-table sub-grid">
                <thead>
                  <tr>
                    <th>Affection</th><th style="width:50px;" title="R&egrave;gle pr&eacute;sente dans la matrice">R&egrave;gle</th><th style="width:150px;">Famille</th>
                    <th style="width:90px;">Niv. 3 : taux %</th><th style="width:70px;">Niv. 2 possible</th><th style="width:70px;">Exclusion (niv. 4)</th><th style="width:70px;">&Agrave; d&eacute;finir</th>
                  </tr>
                </thead>
                <template x-for="(g, gi) in itemGroups()" :key="gi">
                  <tbody>
                    <tr class="group"><td colspan="7" x-text="g.title"></td></tr>
                    <template x-for="row in g.rows" :key="row.id">
                      <tr :class="{ disabled: !edit.items[row.id].enabled }">
                        <td><span x-text="row.label"></span> <span class="row-sub" x-text="row.id"></span>
                          <span class="sub-tag prov" x-show="row.unknown" title="Absente du questionnaire : ignor&eacute;e">hors questionnaire</span></td>
                        <td><input type="checkbox" class="form-check-input" x-model="edit.items[row.id].enabled"></td>
                        <td>
                          <select class="form-select form-select-sm" x-model="edit.items[row.id].family" :disabled="!edit.items[row.id].enabled">
                            <template x-for="fam in edit.families" :key="fam.id"><option :value="fam.id" x-text="fam.label || fam.id" :selected="fam.id === edit.items[row.id].family"></option></template>
                          </select>
                        </td>
                        <td><input type="number" class="form-control form-control-sm" min="0" max="500" x-model="edit.items[row.id].level3Rate" :disabled="!edit.items[row.id].enabled"></td>
                        <td><input type="checkbox" class="form-check-input" x-model="edit.items[row.id].level2Allowed" :disabled="!edit.items[row.id].enabled"></td>
                        <td><input type="checkbox" class="form-check-input" x-model="edit.items[row.id].exclusion" :disabled="!edit.items[row.id].enabled"></td>
                        <td><input type="checkbox" class="form-check-input" x-model="edit.items[row.id].toDefine" :disabled="!edit.items[row.id].enabled"></td>
                      </tr>
                    </template>
                  </tbody>
                </template>
              </table>
            </div>
            <div class="row-sub mb-2">
              Moteur : exclusion &rarr; niveau 4 (exclue) ; &agrave; d&eacute;finir &rarr; &eacute;tude par l'assureur ; niveau 2 possible &rarr; niveau 2 sans majoration
              (le gestionnaire peut passer au niveau 3) ; sinon niveau 3 au taux indiqu&eacute;. Affection sans r&egrave;gle &rarr; &eacute;tude.
            </div>
            <div style="display:flex;gap:0.5rem;justify-content:flex-end;align-items:center;flex-wrap:wrap;">
              <label class="form-label" style="margin:0;">Nom de la version</label>
              <input type="text" class="form-control form-control-sm" style="width:220px;" maxlength="60" x-model="edit.version">
              <button class="btn btn-light" @click="resetMatrixEditor()">Annuler les modifications</button>
              <button class="btn btn-primary" @click="saveMatrix()" :disabled="saving"><i class="bx bx-save"></i> Enregistrer comme nouvelle version</button>
            </div>
            <template x-if="matrixError"><div style="color:#c62828;font-size:0.82rem;white-space:pre-wrap;margin-top:0.5rem;" x-text="matrixError"></div></template>
          </div>
        </div>
      </div>
    </template>
  </div>

  <!-- ═════════ Formula modal ═════════ -->
  <template x-if="formula">
    <div class="ik-modal-overlay" @click.self="formula = null">
      <div class="ik-modal" style="max-width:1140px;" x-ref="formulaModal">
        <div class="ik-modal-header">
          <h3 x-text="formula.id ? 'Formule ' + formula.name : 'Nouvelle formule'"></h3>
          <button class="close-btn" @click="formula = null">&times;</button>
        </div>
        <div class="ik-modal-body" style="font-size:0.85rem;">
          <div class="row g-2">
            <div class="col-md-5"><label class="form-label">Nom *</label><input type="text" class="form-control form-control-sm" maxlength="120" x-model="formula.name"></div>
            <div class="col-md-3"><label class="form-label">Code</label><input type="text" class="form-control form-control-sm" maxlength="40" x-model="formula.code" placeholder="auto"></div>
            <div class="col-md-2"><label class="form-label">Couverture (%) *</label><input type="number" class="form-control form-control-sm" min="0" max="100" x-model.number="formula.coverageRate"></div>
            <div class="col-md-2"><label class="form-label">Ordre</label><input type="number" class="form-control form-control-sm" x-model.number="formula.sortOrder"></div>
            <div class="col-md-12"><label class="form-label">Accroche</label><input type="text" class="form-control form-control-sm" maxlength="255" x-model="formula.tagline"></div>
            <div class="col-md-12"><label class="form-label">Description</label><textarea class="form-control form-control-sm" rows="2" x-model="formula.description"></textarea></div>
            <div class="col-md-3"><label class="form-label">Plafond annuel par personne (F CFA)</label><input type="number" class="form-control form-control-sm" min="0" x-model="formula.annualLimit" placeholder="sans plafond"></div>
            <div class="col-md-3"><label class="form-label">Plafond annuel par famille (F CFA)</label><input type="number" class="form-control form-control-sm" min="0" x-model="formula.familyLimit" placeholder="sans plafond"></div>
            <div class="col-md-2"><label class="form-label">Frais d'adh&eacute;sion (F CFA)</label><input type="number" class="form-control form-control-sm" min="0" x-model.number="formula.feesAmount"></div>
            <div class="col-md-2"><label class="form-label">Ayants droit max.</label><input type="number" class="form-control form-control-sm" min="0" max="30" x-model.number="formula.maxDependents"></div>
            <div class="col-md-2"><label class="form-label">Franchise (libell&eacute;)</label><input type="text" class="form-control form-control-sm" maxlength="255" x-model="formula.deductibleLabel"></div>
            <div class="col-md-12" style="display:flex;gap:1.25rem;flex-wrap:wrap;margin-top:0.4rem;">
              <label style="display:flex;gap:0.35rem;align-items:center;"><input type="checkbox" class="form-check-input" x-model="formula.isActive"> Active (propos&eacute;e dans les applications)</label>
              <label style="display:flex;gap:0.35rem;align-items:center;"><input type="checkbox" class="form-check-input" x-model="formula.highlight"> Mise en avant</label>
              <label style="display:flex;gap:0.35rem;align-items:center;color:#e65100;"><input type="checkbox" class="form-check-input" x-model="formula.provisional"> Provisoire (bar&egrave;me de l'assureur pas encore saisi)</label>
            </div>
          </div>

          <div class="row g-3 mt-1">
            <div class="col-md-6">
              <div class="sub-section-title">Territorialit&eacute;s *</div>
              <table class="ik-table sub-grid">
                <thead><tr><th style="width:90px;">Code</th><th>Libell&eacute;</th><th style="width:36px;"></th></tr></thead>
                <tbody>
                  <template x-for="(t, i) in formula.territorialities" :key="i">
                    <tr>
                      <td><input type="text" class="form-control form-control-sm" maxlength="20" x-model="t.code"></td>
                      <td><input type="text" class="form-control form-control-sm" maxlength="80" x-model="t.label"></td>
                      <td><button class="action-btn delete" @click="formula.territorialities.splice(i, 1)"><i class="bx bx-trash"></i></button></td>
                    </tr>
                  </template>
                </tbody>
              </table>
              <button class="btn btn-sm btn-light mt-1" @click="formula.territorialities.push({ code: '', label: '' })"><i class="bx bx-plus"></i> Ajouter</button>
            </div>
            <div class="col-md-6">
              <div class="sub-section-title">Exclusions g&eacute;n&eacute;rales (une par ligne)</div>
              <textarea class="form-control form-control-sm" rows="4" x-model="formula.exclusionsText"></textarea>
            </div>
          </div>

          <div class="sub-section-title">Tarifs annuels par b&eacute;n&eacute;ficiaire et tranche d'&acirc;ge (&acirc;ges inclus)</div>
          <table class="ik-table sub-grid">
            <thead><tr><th style="width:170px;">B&eacute;n&eacute;ficiaire</th><th style="width:100px;">&Acirc;ge min.</th><th style="width:100px;">&Acirc;ge max.</th><th style="width:160px;">Montant (F CFA)</th><th style="width:36px;"></th></tr></thead>
            <tbody>
              <template x-for="(p, i) in formula.prices" :key="i">
                <tr>
                  <td><select class="form-select form-select-sm" x-model="p.beneficiary">
                    <option value="principal">Assur&eacute; principal</option><option value="spouse">Conjoint(e)</option><option value="child">Enfant</option>
                  </select></td>
                  <td><input type="number" class="form-control form-control-sm" min="0" max="120" x-model.number="p.ageMin"></td>
                  <td><input type="number" class="form-control form-control-sm" min="0" max="120" x-model.number="p.ageMax"></td>
                  <td><input type="number" class="form-control form-control-sm" min="0" step="500" x-model.number="p.amount"></td>
                  <td><button class="action-btn delete" @click="formula.prices.splice(i, 1)"><i class="bx bx-trash"></i></button></td>
                </tr>
              </template>
              <template x-if="!formula.prices.length"><tr><td colspan="5" class="row-sub">Aucun tarif : les demandes partiront en &eacute;tude (&laquo; Tarif manquant &raquo;).</td></tr></template>
            </tbody>
          </table>
          <button class="btn btn-sm btn-light mt-1" @click="addPrice()"><i class="bx bx-plus"></i> Ajouter une ligne</button>

          <div class="sub-section-title">Garanties</div>
          <div class="sub-scroll">
            <table class="ik-table sub-grid sub-guarantees">
              <thead>
                <tr class="cols"><th colspan="4">Affichage dans les applications</th><th colspan="4" class="claims">Prises en charge (adh&eacute;rents en ligne)</th><th></th></tr>
                <tr>
                  <th>Garantie</th><th style="width:80px;">Taux</th><th style="width:140px;">Plafond</th><th>Description</th>
                  <th class="claims" style="width:160px;">Type d'acte</th><th class="claims" style="width:78px;">Taux %</th>
                  <th class="claims" style="width:112px;">Plafond (F CFA)</th><th class="claims" style="width:132px;">P&eacute;riode</th><th style="width:36px;"></th>
                </tr>
              </thead>
              <tbody>
                <template x-for="(g, i) in formula.guarantees" :key="i">
                  <tr>
                    <td><input type="text" class="form-control form-control-sm" maxlength="255" x-model="g.label"></td>
                    <td><input type="text" class="form-control form-control-sm" maxlength="60" x-model="g.rateLabel" placeholder="80 %"></td>
                    <td><input type="text" class="form-control form-control-sm" maxlength="255" x-model="g.limitLabel" placeholder="500 000 F / an"></td>
                    <td><input type="text" class="form-control form-control-sm" maxlength="2000" x-model="g.description"></td>
                    <td class="claims"><select class="form-select form-select-sm" x-model="g.typeActe">
                      <option value="">&mdash; (affichage seul)</option>
                      <option value="consultation">Consultation</option>
                      <option value="analyse">Analyses</option>
                      <option value="pharmacie">Pharmacie</option>
                      <option value="hospitalisation">Hospitalisation</option>
                      <option value="imagerie">Imagerie</option>
                      <option value="dentaire">Dentaire</option>
                      <option value="chirurgie">Chirurgie</option>
                      <option value="optique">Optique</option>
                      <option value="maternite">Maternit&eacute; (sans sous-type)</option>
                      <option value="maternite_simple">Accouchement simple</option>
                      <option value="maternite_multiple">Accouchement multiple</option>
                      <option value="maternite_chirurgicale">Accouchement chirurgical</option>
                      <option value="maternite_suivi">Suivi pr&eacute;/post-natal</option>
                      <option value="autre">Autre</option>
                    </select></td>
                    <td class="claims"><input type="number" class="form-control form-control-sm" min="0" max="100" x-model="g.rate"
                      :disabled="!g.typeActe" :placeholder="g.typeActe ? String(formula.coverageRate ?? '') : ''" title="Vide : taux de la formule"></td>
                    <td class="claims"><input type="number" class="form-control form-control-sm" min="0" step="1000" x-model="g.ceiling"
                      :disabled="!g.typeActe" :placeholder="g.typeActe ? 'frais réels' : ''" title="Vide : frais r&eacute;els (sans plafond)"></td>
                    <td class="claims"><select class="form-select form-select-sm" x-model="g.ceilingPeriod" :disabled="!g.typeActe || isBlank(g.ceiling)">
                      <option value="">&mdash;</option>
                      <option value="par_evenement">par &eacute;v&eacute;nement</option>
                      <option value="par_an">par an</option>
                      <option value="par_2_ans">tous les 2 ans civils</option>
                    </select></td>
                    <td><button class="action-btn delete" @click="formula.guarantees.splice(i, 1)"><i class="bx bx-trash"></i></button></td>
                  </tr>
                </template>
              </tbody>
            </table>
          </div>
          <button class="btn btn-sm btn-light mt-1" @click="formula.guarantees.push({ code: '', label: '', rateLabel: '', limitLabel: '', description: '', typeActe: '', rate: '', ceiling: '', ceilingPeriod: '' })"><i class="bx bx-plus"></i> Ajouter une garantie</button>
          <div class="row-sub mt-1">Le type d'acte relie la ligne aux prises en charge des adh&eacute;rents en ligne : taux et plafond appliqu&eacute;s automatiquement.
            Taux % vide : taux de la formule ; plafond vide : frais r&eacute;els ; &laquo; &mdash; &raquo; : ligne affich&eacute;e seulement.</div>
          <template x-if="formulaError"><div style="margin-top:0.6rem;color:#c62828;" x-text="formulaError"></div></template>
        </div>
        <div class="ik-modal-footer">
          <button class="btn btn-light" @click="formula = null">Annuler</button>
          <button class="btn btn-primary" @click="saveFormula()" :disabled="saving">
            <span x-show="saving" class="spinner-border spinner-border-sm me-1"></span> Enregistrer
          </button>
        </div>
      </div>
    </div>
  </template>
</div>

<script>
function baremesCotationPage() {
  return {
    tab: 'formules',
    tabs: [
      { key: 'formules',   icon: 'bx bx-calculator', label: 'Formules et tarifs' },
      { key: 'parametres', icon: 'bx bx-cog',        label: 'Paramètres' },
      { key: 'matrice',    icon: 'bx bx-table',      label: 'Matrice médicale' },
    ],
    loading: { formules: true },
    saving: false,
    formulas: [],
    provisional: false,
    formula: null,
    formulaError: '',
    settings: null,
    documentOptions: [],
    notifyEmailsText: '',
    settingsError: '',
    matrix: { active: null, versions: [], items: [], warnings: [] },
    matrixLoaded: null,
    edit: null,
    importing: false,
    importError: '',
    importNotes: [],
    matrixError: '',

    init() {
      const fromHash = () => {
        const hash = location.hash.replace('#', '');
        if (this.tabs.some(t => t.key === hash)) this.tab = hash;
      };
      fromHash();
      window.addEventListener('hashchange', fromHash);
      this.loadFormulas();
      this.loadSettings();
      this.loadMatrix();
    },
    setTab(key) {
      this.tab = key;
      history.replaceState(null, '', '#' + key);
    },

    // ── Formulas ──
    async loadFormulas() {
      this.loading.formules = true;
      try {
        const res = await api('/api/baremes-cotation/formulas');
        this.formulas = res.data || [];
        this.provisional = !!res.provisional;
      } catch (e) {
        toast(e.error || 'Erreur de chargement', 'error');
      }
      this.loading.formules = false;
    },
    minPrice(f) {
      const principal = f.prices.filter(p => p.beneficiary === 'principal').map(p => p.amount);
      const all = principal.length ? principal : f.prices.map(p => p.amount);
      return Math.min(...all);
    },
    /** List column: per-person and per-family annual limits. */
    limitsText(f) {
      const parts = [];
      if (f.annualLimit) parts.push(fmtMoney(f.annualLimit) + ' / pers.');
      if (f.familyLimit) parts.push(fmtMoney(f.familyLimit) + ' / famille');
      return parts.length ? parts.join(' · ') : 'Sans plafond';
    },
    isBlank(v) {
      return v === '' || v === null || v === undefined;
    },
    /** Form value → integer, '' → null (anything not an integer is sent as typed so that the server rejects it). */
    intOrNull(v) {
      if (this.isBlank(v)) return null;
      const n = Number(v);
      return Number.isInteger(n) ? n : v;
    },
    /** True when a number field of the formula modal holds text the browser could not read (e.g. "1 000"): its value is then ''. */
    formulaHasBadNumber() {
      const modal = this.$refs.formulaModal || document.querySelector('.ik-modal');
      if (!modal) return false;
      return Array.from(modal.querySelectorAll('input[type="number"]')).some(input => !input.disabled && input.validity && input.validity.badInput);
    },
    openFormula(f) {
      this.formulaError = '';
      const source = f ? JSON.parse(JSON.stringify(f)) : {
        id: null, code: '', name: '', tagline: '', description: '', coverageRate: 80, territorialities: [{ code: 'SN', label: 'Sénégal' }],
        annualLimit: '', familyLimit: '', feesAmount: 0, maxDependents: 5, exclusions: [], deductibleLabel: '', highlight: false, provisional: true,
        isActive: true, sortOrder: this.formulas.length + 1, prices: [], guarantees: [],
      };
      source.annualLimit = source.annualLimit === null ? '' : source.annualLimit;
      source.familyLimit = source.familyLimit ?? '';
      source.exclusionsText = (source.exclusions || []).join('\n');
      // Claim schedule keys: null (formula rate, frais réels, display only) is shown as an empty field.
      source.guarantees = (source.guarantees || []).map(g => ({
        ...g, typeActe: g.typeActe ?? '', rate: g.rate ?? '', ceiling: g.ceiling ?? '', ceilingPeriod: g.ceilingPeriod ?? '',
      }));
      this.formula = source;
    },
    /** Guarantees for the API: '' → null; a line without type d'acte is display only (no rate / ceiling / period). */
    guaranteesPayload(list) {
      return list.map(g => {
        const typeActe = g.typeActe || null;
        const ceiling = typeActe ? this.intOrNull(g.ceiling) : null;
        return {
          ...g, typeActe, rate: typeActe ? this.intOrNull(g.rate) : null, ceiling,
          ceilingPeriod: ceiling !== null ? (g.ceilingPeriod || null) : null,
        };
      });
    },
    addPrice() {
      const last = this.formula.prices[this.formula.prices.length - 1];
      this.formula.prices.push(last
        ? { beneficiary: last.beneficiary, ageMin: Math.min(120, Number(last.ageMax) + 1), ageMax: 120, amount: last.amount }
        : { beneficiary: 'principal', ageMin: 18, ageMax: 60, amount: 0 });
    },
    async saveFormula() {
      const f = this.formula;
      if (this.formulaHasBadNumber()) {
        this.formulaError = 'Montant invalide : chiffres uniquement, sans espace ni séparateur.';
        return;
      }
      const body = {
        code: f.code, name: f.name, tagline: f.tagline, description: f.description, coverageRate: f.coverageRate,
        territorialities: f.territorialities, annualLimit: f.annualLimit === '' ? null : f.annualLimit,
        familyLimit: f.familyLimit === '' ? null : f.familyLimit, feesAmount: f.feesAmount || 0,
        maxDependents: f.maxDependents, exclusions: f.exclusionsText.split('\n').map(x => x.trim()).filter(Boolean),
        deductibleLabel: f.deductibleLabel, highlight: f.highlight, provisional: f.provisional, isActive: f.isActive, sortOrder: f.sortOrder || 0,
        prices: f.prices, guarantees: this.guaranteesPayload(f.guarantees),
      };
      if (f.id && f.provisional === false && this.formulas.find(x => x.id === f.id)?.provisional
          && !confirm('Retirer la mention « Tarif provisoire » ? Les prix saisis doivent être ceux du barème de l\'assureur.')) return;
      this.saving = true;
      this.formulaError = '';
      try {
        await api('/api/baremes-cotation/formulas' + (f.id ? '/' + f.id : ''), { method: 'POST', body });
        toast('Formule enregistrée', 'success');
        this.formula = null;
        this.loadFormulas();
      } catch (e) {
        this.formulaError = e.error || 'Erreur';
      }
      this.saving = false;
    },
    async deleteFormula(f) {
      if (!confirm('Supprimer la formule « ' + f.name + ' » ? Si des demandes l\'utilisent, elle sera seulement désactivée.')) return;
      try {
        const res = await api('/api/baremes-cotation/formulas/' + f.id, { method: 'DELETE' });
        toast(res.result === 'deactivated' ? 'Formule utilisée par des demandes : désactivée' : 'Formule supprimée', 'success');
        this.loadFormulas();
      } catch (e) {
        toast(e.error || 'Erreur', 'error');
      }
    },

    // ── Settings ──
    async loadSettings() {
      this.settingsError = '';
      try {
        const res = await api('/api/baremes-cotation/settings');
        const s = res.data;
        s.spAdjustment = (s.spAdjustment || []).map(b => ({ min: b.min, max: b.max === null ? '' : b.max, rate: b.rate === null ? '' : b.rate, label: b.label || '' }));
        this.notifyEmailsText = (s.notifyEmails || []).join(', ');
        // One row per document (labels from the questionnaire); a missing rule reads as "facultatif".
        this.documentOptions = res.documents || [];
        s.documentRules = s.documentRules || {};
        for (const d of this.documentOptions) s.documentRules[d.key] = { required: !!(s.documentRules[d.key] && s.documentRules[d.key].required) };
        for (const n of ['1', '2', '3', '4']) s.medicalCases[n] = { action: (s.medicalCases[n] || {}).action || 'none', rate: (s.medicalCases[n] || {}).rate || 25 };
        this.settings = s;
      } catch (e) {
        toast(e.error || 'Erreur de chargement', 'error');
      }
    },
    async saveSettings() {
      const s = this.settings;
      const body = {
        ageRules: s.ageRules,
        medicalCases: Object.fromEntries(Object.entries(s.medicalCases).map(([n, c]) => [n, c.action === 'surcharge' ? { action: c.action, rate: c.rate } : { action: c.action }])),
        autoApprove: !!s.autoApprove,
        payBeforeReview: !!s.payBeforeReview,
        biometrics: s.biometrics,
        documentRules: Object.fromEntries(this.documentOptions.map(d => [d.key, { required: !!s.documentRules[d.key].required }])),
        maxSpouses: s.maxSpouses,
        adultAge: s.adultAge,
        waitingPeriods: s.waitingPeriods,
        spAdjustment: s.spAdjustment.map(b => ({ min: b.min, max: b.max === '' ? null : b.max, rate: b.rate === '' ? null : b.rate, label: b.label })),
        notifyEmails: this.notifyEmailsText,
        paymentLinkDays: s.paymentLinkDays,
        memberNumberPrefix: s.memberNumberPrefix,
      };
      this.saving = true;
      this.settingsError = '';
      try {
        await api('/api/baremes-cotation/settings', { method: 'POST', body });
        toast('Paramètres enregistrés', 'success');
        this.loadSettings();
      } catch (e) {
        this.settingsError = e.error || 'Erreur';
      }
      this.saving = false;
    },

    // ── Matrix ──
    async loadMatrix() {
      try {
        const res = await api('/api/baremes-cotation/matrix');
        this.matrix = res.data;
        this.matrixLoaded = !!res.data.active;
        this.resetMatrixEditor();
      } catch (e) {
        toast(e.error || 'Erreur de chargement', 'error');
      }
    },
    resetMatrixEditor() {
      this.matrixError = '';
      const data = this.matrix.active ? this.matrix.active.data : null;
      const families = [];
      if (data && data.families) {
        for (const [id, label] of Object.entries(data.families)) families.push({ id, label });
      } else {
        const seen = new Set();
        for (const it of this.matrix.items) {
          // One family per pathology question (not the yes/no "grossesse" question, scored in "gynecologie").
          if (it.section === 'diseases' && it.questionId === it.defaultFamily && !seen.has(it.questionId)) { seen.add(it.questionId); families.push({ id: it.questionId, label: it.questionLabel }); }
        }
        families.push({ id: 'lifestyle', label: 'Mode de vie' }, { id: 'history', label: 'Antécédents' });
      }
      // Bulletin order (the database does not keep the key order of JSON objects), then lifestyle / history, then the rest.
      const order = [...new Set(this.matrix.items.filter(it => it.section === 'diseases').map(it => it.questionId)), 'lifestyle', 'history'];
      const rank = id => (order.indexOf(id) === -1 ? order.length : order.indexOf(id));
      families.sort((a, b) => rank(a.id) - rank(b.id));
      const items = {};
      const rules = (data && data.items) || {};
      for (const it of this.matrix.items) {
        const r = rules[it.id];
        items[it.id] = r
          ? { enabled: true, family: r.family, level3Rate: r.level3Rate ?? '', level2Allowed: !!r.level2Allowed, exclusion: !!r.exclusion, toDefine: !!r.toDefine }
          : { enabled: false, family: it.defaultFamily, level3Rate: '', level2Allowed: false, exclusion: false, toDefine: false };
      }
      for (const [id, r] of Object.entries(rules)) {
        if (!items[id]) items[id] = { enabled: true, family: r.family, level3Rate: r.level3Rate ?? '', level2Allowed: !!r.level2Allowed, exclusion: !!r.exclusion, toDefine: !!r.toDefine, unknown: true };
      }
      const now = new Date();
      const pad = n => String(n).padStart(2, '0');
      this.edit = {
        version: 'V-' + now.getFullYear() + '-' + pad(now.getMonth() + 1) + '-' + pad(now.getDate()) + '-' + pad(now.getHours()) + pad(now.getMinutes()),
        maxSurchargedFamilies: data && data.rules && data.rules.maxSurchargedFamilies !== undefined ? data.rules.maxSurchargedFamilies : 2,
        rules: data && data.rules ? { ...data.rules } : {},
        families,
        items,
      };
    },
    /** Questionnaire items grouped like the bulletin (one group per disease question), then items unknown to the questionnaire. */
    itemGroups() {
      const groups = [];
      for (const it of this.matrix.items) {
        const title = it.section === 'diseases' ? it.questionLabel : ({ lifestyle: 'Mode de vie', history: 'Antécédents' }[it.section] || it.section);
        let group = groups[groups.length - 1];
        if (!group || group.title !== title) groups.push(group = { title, rows: [] });
        group.rows.push({ id: it.id, label: it.label });
      }
      const unknown = Object.keys(this.edit.items).filter(id => this.edit.items[id].unknown);
      if (unknown.length) groups.push({ title: 'Hors questionnaire (ignorées par le moteur)', rows: unknown.map(id => ({ id, label: id, unknown: true })) });
      return groups;
    },
    removeFamily(index) {
      const fam = this.edit.families[index];
      const used = Object.values(this.edit.items).some(i => i.enabled && i.family === fam.id);
      if (used) { toast('Famille utilisée par des affections : changez-les d\'abord.', 'warning'); return; }
      this.edit.families.splice(index, 1);
    },
    buildMatrix() {
      const families = {};
      for (const f of this.edit.families) if (f.id.trim()) families[f.id.trim()] = f.label.trim();
      const items = {};
      for (const [id, i] of Object.entries(this.edit.items)) {
        if (!i.enabled) continue;
        const rule = { family: i.family };
        if (i.level3Rate !== '' && i.level3Rate !== null) rule.level3Rate = Number(i.level3Rate);
        if (i.level2Allowed) rule.level2Allowed = true;
        if (i.exclusion) rule.exclusion = true;
        if (i.toDefine) rule.toDefine = true;
        items[id] = rule;
      }
      return {
        version: this.edit.version, confidential: true,
        source: this.matrix.active && this.matrix.active.data.source ? this.matrix.active.data.source : 'back-office',
        rules: { ...this.edit.rules, maxSurchargedFamilies: Number(this.edit.maxSurchargedFamilies) },
        families, items,
      };
    },
    async saveMatrix() {
      if (!confirm('Enregistrer la matrice comme nouvelle version « ' + this.edit.version + ' » ? Elle s\'appliquera aux prochains calculs.')) return;
      this.saving = true;
      this.matrixError = '';
      try {
        const res = await api('/api/baremes-cotation/matrix', { method: 'POST', body: { data: this.buildMatrix(), version: this.edit.version } });
        toast('Matrice enregistrée' + (res.warnings && res.warnings.length ? ' (' + res.warnings.length + ' remarque(s))' : ''), 'success');
        await this.loadMatrix();
      } catch (e) {
        this.matrixError = e.error || 'Erreur';
      }
      this.saving = false;
    },
    async importMatrix(event) {
      const file = event.target.files[0];
      event.target.value = '';
      if (!file) return;
      if (!confirm('Importer « ' + file.name + ' » comme nouvelle version active de la matrice ?')) return;
      const body = new FormData();
      body.append('file', file);
      this.importing = true;
      this.importError = '';
      this.importNotes = [];
      try {
        const res = await api('/api/baremes-cotation/matrix/import', { method: 'POST', body });
        toast('Matrice importée' + (res.warnings && res.warnings.length ? ' (' + res.warnings.length + ' remarque(s))' : ''), 'success');
        // Remarks about the file itself (rows ignored…); the questionnaire remarks are listed above after the reload.
        this.importNotes = (res.warnings || []).filter(w => /^Ligne /.test(w));
        await this.loadMatrix();
      } catch (e) {
        this.importError = (e.status === 413 ? 'Fichier trop volumineux (2 Mo maximum).' : (e.error || 'Erreur')) + '';
        toast('Import refusé', 'error');
      }
      this.importing = false;
    },
    async activateVersion(v) {
      if (!confirm('Réactiver la version « ' + v.version + ' » ?')) return;
      try {
        await api('/api/baremes-cotation/matrix/' + v.id + '/activate', { method: 'POST', body: {} });
        toast('Version réactivée', 'success');
        await this.loadMatrix();
      } catch (e) {
        toast(e.error || 'Erreur', 'error');
      }
    },
    fmtDateTimeLocal(d) {
      if (!d) return '';
      const date = new Date(d.replace(' ', 'T'));
      return isNaN(date) ? d : date.toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short' });
    },
  };
}
</script>

<?php require basePath('src/views/layout-bottom.php'); ?>
