<?php
$user = requireAuth();
if (!hasPermission('souscriptions')) {
    redirect('/');
}
$applicationId = (int)($_GET['id'] ?? 0);
$pageTitle = 'Demande de souscription';
$activeTab = 'souscriptions';
require basePath('src/views/layout.php');
?>

<style>
  .row-sub { font-size:0.75rem; color:#999; }
  .row-name { font-weight:600; color:#1a3a3a; }
  .sub-banner { border-radius:10px; padding:0.75rem 1rem; font-size:0.85rem; margin-bottom:1rem; display:flex; gap:0.6rem; align-items:flex-start; }
  .sub-banner i { font-size:1.2rem; line-height:1.1; }
  .sub-banner.warn { background:#fff8e1; border:1px solid #ffe082; color:#7a5300; }
  .sub-banner.danger { background:#fce4ec; border:1px solid #f8bbd0; color:#8e1b3a; }
  .sub-banner.info { background:#e3f2fd; border:1px solid #bbdefb; color:#0d47a1; }
  .sub-banner.success { background:#e6f9f1; border:1px solid #b7ebd3; color:#14532d; }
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
  .lvl { display:inline-block; padding:0.1rem 0.5rem; border-radius:12px; font-size:0.72rem; font-weight:600; white-space:nowrap; }
  .lvl-1 { background:#eceff1; color:#546e7a; }
  .lvl-2 { background:#e8f5e9; color:#2e7d32; }
  .lvl-3 { background:#fff3e0; color:#e65100; }
  .lvl-4 { background:#fce4ec; color:#c62828; }
  .lvl-review { background:#e3f2fd; color:#1565c0; }
  .flag-info { background:#eceff1; color:#455a64; }
  .flag-warning { background:#fff3e0; color:#e65100; }
  .flag-alert, .flag-error { background:#fce4ec; color:#c62828; }
  .sub-section-title { font-size:0.78rem; font-weight:700; text-transform:uppercase; letter-spacing:0.04em; color:#78909c; margin:1rem 0 0.5rem; }
  .sub-matrix td, .sub-matrix th { font-size:0.8rem; vertical-align:top; padding:0.4rem 0.55rem !important; }
  .sub-matrix th { font-size:0.68rem !important; }
  .sub-matrix td.q { min-width:150px; }
  .sub-matrix tr.scored td { background:#fffaf2; }
  .sub-matrix tr.group td { background:#f7f9fa; font-weight:700; font-size:0.72rem; text-transform:uppercase; color:#607d8b; letter-spacing:0.04em; }
  .sub-kv { display:grid; grid-template-columns: 140px 1fr; gap:0.25rem 0.75rem; font-size:0.84rem; }
  .sub-kv dt { color:#888; font-weight:500; }
  .sub-kv dd { margin:0; word-break:break-word; }
  .sub-member { border-left:4px solid var(--primary); }
  .sub-member.refused { border-left-color:#c62828; opacity:0.92; }
  .sub-total { font-size:1.6rem; font-weight:700; }
  .sub-sticky { position:sticky; top:1rem; }
  .sub-chip { display:inline-flex; align-items:center; gap:0.3rem; background:#f1f3f5; border-radius:14px; padding:0.15rem 0.55rem; font-size:0.78rem; margin:0 0.3rem 0.3rem 0; }
  .sub-chip button { border:none; background:none; padding:0; line-height:1; color:#999; cursor:pointer; }
  .sub-timeline { list-style:none; padding:0; margin:0; font-size:0.82rem; }
  .sub-timeline li { padding:0.45rem 0; border-bottom:1px solid #f0f0f0; }
  .sub-timeline li:last-child { border-bottom:none; }
  .sub-thumb { width:56px; height:56px; object-fit:cover; border-radius:6px; border:1px solid #eee; }
  @media (max-width: 991px) { .sub-sticky { position:static; } }
</style>

<div x-data="subscriptionDetail(<?= $applicationId ?>)" x-init="load()">

  <div class="mb-3" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:0.5rem;">
    <a href="/souscriptions" style="color:var(--primary);text-decoration:none;font-size:0.9rem;">
      <i class="bx bx-arrow-back"></i> Retour aux demandes
    </a>
    <a href="/baremes-cotation" class="row-sub" style="text-decoration:none;"><i class="bx bx-calculator"></i> Bar&egrave;mes de cotation</a>
  </div>

  <template x-if="loading && !app">
    <div class="text-center py-5"><i class="bx bx-loader-alt bx-spin" style="font-size:2rem;color:#aaa;"></i></div>
  </template>
  <template x-if="!loading && !app">
    <div class="empty-state"><i class="bx bx-error"></i><p x-text="loadError || 'Demande introuvable'"></p></div>
  </template>

  <template x-if="app">
  <div>
    <!-- Header -->
    <div class="ik-card mb-3">
      <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:1rem;">
        <div>
          <h5 style="font-weight:700;margin:0;">
            <span x-text="'Demande ' + app.number"></span>
            <span class="badge-status" style="margin-left:0.5rem;vertical-align:middle;" :class="'badge-st-' + app.status.code" x-text="app.status.label"></span>
            <span class="badge-status" style="margin-left:0.3rem;vertical-align:middle;background:#e8f5e9;color:#2e7d32;" x-show="app.autoApproved"
                  title="Accept&eacute;e d&egrave;s l'envoi par le param&egrave;tre d'acceptation automatique (aucun examen m&eacute;dical n&eacute;cessaire)">
              <i class="bx bx-bolt-circle"></i> Accept&eacute;e automatiquement
            </span>
          </h5>
          <div class="row-sub" style="margin-top:0.3rem;">
            <span x-text="applicantName()"></span> &middot;
            <span x-text="(app.formula ? app.formula.name : 'Formule non choisie') + (app.coverageRate !== null ? ' · ' + app.coverageRate + ' %' : '') + (app.territoriality ? ' · ' + territoryLabel() : '')"></span>
          </div>
          <div class="row-sub" style="margin-top:0.2rem;">
            <span x-text="'Créée le ' + fmtDate(app.createdAt)"></span>
            <span x-show="app.submittedAt" x-text="' · envoyée le ' + fmtDateTime(app.submittedAt)"></span>
            <span x-show="app.decidedAt" x-text="(app.autoApproved ? ' · acceptée automatiquement le ' : ' · décidée le ') + fmtDateTime(app.decidedAt)"></span>
          </div>
        </div>
        <div style="text-align:right;">
          <div class="row-sub">Proposition du moteur</div>
          <span class="badge-status" :class="'badge-dec-' + result.decision" x-text="decisionLabels[result.decision] || result.decision"></span>
        </div>
      </div>
    </div>

    <!-- Banners -->
    <template x-if="!app.matrix.loaded && !frozen()">
      <div class="sub-banner danger"><i class="bx bx-error"></i>
        <div><strong>Matrice de tarification non charg&eacute;e : les demandes partent toutes en &eacute;tude.</strong>
          Fixez les niveaux et taux vous-m&ecirc;me ou <a href="/baremes-cotation#matrice">chargez la matrice</a>.</div>
      </div>
    </template>
    <template x-if="result.provisionalPricing">
      <div class="sub-banner warn"><i class="bx bx-info-circle"></i>
        <div><strong>Tarif provisoire :</strong> la formule utilise un bar&egrave;me provisoire (en attente des bar&egrave;mes de l'assureur).</div>
      </div>
    </template>
    <template x-if="app.message">
      <div class="sub-banner" :class="{ warning: 'warn', error: 'danger', success: 'success' }[app.message.level] || 'info'">
        <i class="bx bx-message-detail"></i>
        <div><strong x-text="{ warning: 'Informations demandées au demandeur :', error: 'Motif du refus :', success: 'Note d\'acceptation :' }[app.message.level] || 'Message :'"></strong>
          <span style="white-space:pre-wrap;" x-text="app.message.text"></span></div>
      </div>
    </template>
    <template x-if="result.reviewReasons && result.reviewReasons.length && !frozen()">
      <div class="sub-banner info"><i class="bx bx-search-alt"></i>
        <div><strong>&Eacute;tude n&eacute;cessaire :</strong>
          <ul style="margin:0.25rem 0 0;padding-left:1.1rem;">
            <template x-for="(reason, i) in result.reviewReasons" :key="i"><li x-text="reason"></li></template>
          </ul></div>
      </div>
    </template>

    <div class="row g-3">
      <!-- ── Left: beneficiaries ── -->
      <div class="col-lg-8">
        <template x-for="m in app.members" :key="m.ref">
          <div class="ik-card mb-3 sub-member" :class="{ refused: !memberResult(m.ref).accepted }">
            <!-- Member header -->
            <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:0.75rem;">
              <div>
                <h6 style="font-weight:700;margin:0;">
                  <span x-text="[m.firstName, m.lastName].filter(Boolean).join(' ') || m.relationLabel"></span>
                  <span class="badge-type" style="background:#eef7f4;color:#1a7f64;margin-left:0.4rem;" x-text="m.relationLabel"></span>
                </h6>
                <div class="row-sub" style="margin-top:0.2rem;">
                  <span x-text="m.age !== null ? m.age + ' ans' : 'Âge inconnu'"></span> &middot;
                  <span x-text="m.gender === 'F' ? 'Femme' : (m.gender === 'M' ? 'Homme' : 'Sexe non précisé')"></span> &middot;
                  <span x-text="m.birthDate ? 'né(e) le ' + fmtDate(m.birthDate) : ''"></span>
                </div>
                <div style="margin-top:0.35rem;display:flex;gap:0.35rem;flex-wrap:wrap;">
                  <template x-if="!memberResult(m.ref).eligible">
                    <span class="badge-status badge-dec-ineligible" x-text="memberResult(m.ref).ineligibleReason || 'Inéligible'"></span>
                  </template>
                  <template x-if="memberResult(m.ref).needsReview && memberResult(m.ref).accepted">
                    <span class="badge-status badge-dec-review">&Agrave; &eacute;tudier</span>
                  </template>
                  <template x-if="memberResult(m.ref).refusedByStaff || (!memberResult(m.ref).accepted)">
                    <span class="badge-status badge-rejetee">Non retenu(e)</span>
                  </template>
                  <template x-if="memberResult(m.ref).priceMissing">
                    <span class="badge-status badge-dec-ineligible">Tarif manquant</span>
                  </template>
                </div>
              </div>
              <div style="text-align:right;min-width:180px;">
                <div class="row-sub">Prime du b&eacute;n&eacute;ficiaire</div>
                <div style="font-size:1.25rem;font-weight:700;" x-text="fmtMoney(memberResult(m.ref).premium)"></div>
                <div class="row-sub" x-show="memberResult(m.ref).accepted">
                  <span x-text="'Base ' + fmtMoney(memberResult(m.ref).basePremium)"></span>
                  <span x-show="memberResult(m.ref).surchargeRate" x-text="' + ' + memberResult(m.ref).surchargeRate + ' %'"></span>
                </div>
              </div>
            </div>

            <!-- Surcharges and exclusions (current proposal / decision) -->
            <div style="margin-top:0.6rem;" x-show="memberResult(m.ref).accepted && (memberResult(m.ref).surcharges.length || memberResult(m.ref).exclusions.length)">
              <template x-for="(s, si) in memberResult(m.ref).surcharges" :key="si">
                <span class="sub-chip"><i class="bx bx-trending-up" style="color:#e65100;"></i><span x-text="s.label + ' ' + signed(s.rate) + ' %'"></span></span>
              </template>
              <template x-for="(ex, ei) in memberResult(m.ref).exclusions" :key="'x' + ei">
                <span class="sub-chip" style="background:#fce4ec;color:#8e1b3a;"><i class="bx bx-block"></i><span x-text="'Exclusion : ' + ex"></span></span>
              </template>
            </div>

            <!-- Biometrics flags and checks -->
            <div class="sub-section-title">Biom&eacute;trie et contr&ocirc;les automatiques</div>
            <div>
              <template x-for="(f, fi) in memberResult(m.ref).flags" :key="'f' + fi">
                <span class="lvl" style="margin:0 0.3rem 0.3rem 0;" :class="'flag-' + f.level" x-text="f.label"></span>
              </template>
              <template x-if="!memberResult(m.ref).flags.length"><span class="row-sub">Taille, poids ou tension non renseign&eacute;s.</span></template>
            </div>
            <template x-if="memberResult(m.ref).checks.length">
              <ul style="margin:0.4rem 0 0;padding-left:1.1rem;font-size:0.82rem;">
                <template x-for="(c, ci) in memberResult(m.ref).checks" :key="'c' + ci">
                  <li><span class="lvl" :class="'flag-' + c.level" x-text="checkLevel(c.level)"></span> <span x-text="c.text"></span></li>
                </template>
              </ul>
            </template>

            <!-- Questionnaire + matrix proposal -->
            <div style="display:flex;justify-content:space-between;align-items:baseline;flex-wrap:wrap;gap:0.5rem;">
              <div class="sub-section-title">Questionnaire m&eacute;dical et proposition de la matrice</div>
              <label class="row-sub" style="display:flex;gap:0.3rem;align-items:center;cursor:pointer;">
                <input type="checkbox" class="form-check-input" style="margin:0;" x-model="hideNo"> Masquer les r&eacute;ponses &laquo; Non &raquo;
              </label>
            </div>
            <div style="overflow-x:auto;">
              <table class="ik-table sub-matrix">
                <thead><tr><th>Question</th><th>R&eacute;ponse</th><th>Affection</th><th>Pr&eacute;cisions</th><th>Niveau propos&eacute;</th><th>Taux</th><th>Famille</th></tr></thead>
                <tbody>
                  <template x-for="(row, ri) in matrixRows(m)" :key="ri">
                    <tr :class="{ group: row.group, scored: row.scored }">
                      <template x-if="row.group"><td colspan="7" x-text="row.group"></td></template>
                      <td x-show="!row.group" class="q" x-text="row.question"></td>
                      <td x-show="!row.group" style="white-space:nowrap;" x-text="row.answer"></td>
                      <td x-show="!row.group" x-text="row.item"></td>
                      <td x-show="!row.group" style="max-width:220px;white-space:pre-wrap;" x-text="row.detail"></td>
                      <td x-show="!row.group">
                        <span x-show="row.level !== null && row.level !== undefined" class="lvl" :class="'lvl-' + row.level" x-text="levelLabel(row.level)"></span>
                        <div x-show="row.note" class="row-sub" x-text="row.note"></div>
                      </td>
                      <td x-show="!row.group" style="white-space:nowrap;" x-text="row.rate"></td>
                      <td x-show="!row.group" x-text="row.family"></td>
                    </tr>
                  </template>
                  <template x-if="!m.answers.length"><tr><td colspan="7" class="row-sub">Questionnaire non rempli.</td></tr></template>
                </tbody>
              </table>
            </div>

            <!-- Decision editor -->
            <template x-if="app.canApprove && editor[m.ref]">
              <div style="margin-top:0.75rem;padding:0.75rem;border:1px dashed #cfd8dc;border-radius:10px;background:#fbfcfc;">
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:0.5rem;">
                  <div class="sub-section-title" style="margin:0;">D&eacute;cision pour ce b&eacute;n&eacute;ficiaire</div>
                  <button class="btn btn-sm btn-light" @click="resetMember(m.ref)" x-show="memberEdited(m.ref)"><i class="bx bx-reset"></i> Revenir &agrave; la proposition</button>
                </div>
                <div style="display:flex;gap:1rem;flex-wrap:wrap;margin-top:0.5rem;font-size:0.85rem;">
                  <label style="display:flex;gap:0.35rem;align-items:center;cursor:pointer;">
                    <input type="radio" :name="'acc-' + m.ref" :checked="memberResult(m.ref).accepted" @change="setAccepted(m.ref, true)"> Accepter
                  </label>
                  <label style="display:flex;gap:0.35rem;align-items:center;cursor:pointer;">
                    <input type="radio" :name="'acc-' + m.ref" :checked="!memberResult(m.ref).accepted" @change="setAccepted(m.ref, false)"> Refuser ce b&eacute;n&eacute;ficiaire
                  </label>
                </div>

                <template x-if="memberResult(m.ref).accepted">
                  <div>
                    <div style="overflow-x:auto;margin-top:0.5rem;">
                      <table class="ik-table sub-matrix">
                        <thead><tr><th>Famille de pathologies</th><th>Proposition</th><th style="width:190px;">Niveau d&eacute;cid&eacute;</th><th>Effet</th></tr></thead>
                        <tbody>
                          <template x-for="f in memberResult(m.ref).families" :key="f.family">
                            <tr>
                              <td>
                                <div class="row-name" x-text="f.label"></div>
                                <div class="row-sub" x-text="familyItems(m.ref, f.family)"></div>
                              </td>
                              <td style="white-space:nowrap;">
                                <span class="lvl" :class="'lvl-' + (f.review && f.proposedLevel === 1 ? 'review' : f.proposedLevel)" x-text="f.review && f.proposedLevel === 1 ? 'À évaluer' : levelLabel(f.proposedLevel)"></span>
                              </td>
                              <td>
                                <select class="form-select form-select-sm" :value="familyLevel(m.ref, f)" @change="setFamilyLevel(m.ref, f, $event.target.value)">
                                  <option value="1">1 · Standard</option>
                                  <option value="2">2 · Faible (sans majoration)</option>
                                  <option value="3">3 · Mod&eacute;r&eacute; (surprime forfaitaire)</option>
                                  <option value="4">4 · &Eacute;lev&eacute; (souscription refus&eacute;e)</option>
                                </select>
                              </td>
                              <td>
                                <span x-show="Number(f.finalLevel) === 3" class="lvl lvl-3">cas 3 · surprime</span>
                                <span x-show="Number(f.finalLevel) === 4" class="lvl lvl-4">cas 4 · refus (exclue si accept&eacute;)</span>
                              </td>
                            </tr>
                          </template>
                          <template x-if="!memberResult(m.ref).families.length">
                            <tr><td colspan="4" class="row-sub">Aucune famille de pathologies d&eacute;clar&eacute;e.</td></tr>
                          </template>
                        </tbody>
                      </table>
                    </div>
                    <div style="display:flex;gap:0.5rem;align-items:center;flex-wrap:wrap;margin-top:0.4rem;">
                      <select class="form-select form-select-sm" style="width:auto;" x-model="editor[m.ref].addFamily">
                        <option value="">Ajouter une famille&hellip;</option>
                        <template x-for="o in availableFamilies(m.ref)" :key="o.id"><option :value="o.id" x-text="o.label"></option></template>
                      </select>
                      <button class="btn btn-sm btn-outline-secondary" :disabled="!editor[m.ref].addFamily" @click="addFamily(m.ref)"><i class="bx bx-plus"></i> Ajouter</button>
                      <span class="row-sub">Quand vous modifiez une famille, toutes les familles au niveau 3 sont major&eacute;es (la limite de familles ne s'applique qu'&agrave; la proposition automatique).</span>
                    </div>

                    <div class="row g-2" style="margin-top:0.5rem;">
                      <div class="col-md-4">
                        <label class="form-label">Majoration compl&eacute;mentaire (points de %)</label>
                        <input type="number" class="form-control form-control-sm" min="-100" max="500" step="1"
                               :value="editor[m.ref].extraRate" @input.debounce.400ms="setExtraRate(m.ref, $event.target.value)">
                        <div class="row-sub" style="margin-top:0.2rem;">N&eacute;gatif pour une r&eacute;duction. Âge : <span x-text="memberResult(m.ref).ageSurchargeRate ? '+' + memberResult(m.ref).ageSurchargeRate + ' % (automatique)' : 'aucune majoration'"></span></div>
                      </div>
                      <div class="col-md-8">
                        <label class="form-label">Exclusions (conditions particuli&egrave;res)</label>
                        <div>
                          <template x-for="(ex, xi) in displayedExclusions(m.ref)" :key="xi">
                            <span class="sub-chip" style="background:#fce4ec;color:#8e1b3a;"><span x-text="ex"></span>
                              <button type="button" title="Retirer" @click="removeExclusion(m.ref, xi)"><i class="bx bx-x"></i></button></span>
                          </template>
                          <span class="row-sub" x-show="!displayedExclusions(m.ref).length">Aucune exclusion.</span>
                        </div>
                        <div style="display:flex;gap:0.4rem;margin-top:0.3rem;">
                          <input type="text" class="form-control form-control-sm" maxlength="255" placeholder="Ajouter une exclusion (ex. Drépanocytose)"
                                 x-model="editor[m.ref].newExclusion" @keydown.enter.prevent="addExclusion(m.ref)">
                          <button class="btn btn-sm btn-outline-secondary" @click="addExclusion(m.ref)" :disabled="!editor[m.ref].newExclusion.trim()"><i class="bx bx-plus"></i></button>
                        </div>
                      </div>
                    </div>
                  </div>
                </template>
              </div>
            </template>

            <!-- Frozen decision (after approval) -->
            <template x-if="frozen() && memberResult(m.ref).accepted && memberResult(m.ref).families.length">
              <div style="margin-top:0.6rem;">
                <div class="sub-section-title">Niveaux retenus</div>
                <template x-for="f in memberResult(m.ref).families" :key="'z' + f.family">
                  <span class="sub-chip"><span x-text="f.label"></span> <span class="lvl" :class="'lvl-' + f.finalLevel" x-text="levelLabel(f.finalLevel)"></span>
</span>
                </template>
              </div>
            </template>
          </div>
        </template>

        <!-- General questions -->
        <div class="ik-card mb-3">
          <div class="sub-section-title" style="margin-top:0;">Questions g&eacute;n&eacute;rales</div>
          <table class="ik-table sub-matrix">
            <tbody>
              <template x-for="g in app.general" :key="g.questionId">
                <tr><td x-text="g.label"></td><td style="white-space:nowrap;font-weight:600;" x-text="g.valueLabel"></td><td style="white-space:pre-wrap;" x-text="g.detail || ''"></td></tr>
              </template>
              <template x-if="!app.general.length"><tr><td class="row-sub">Non renseign&eacute;es.</td></tr></template>
            </tbody>
          </table>
          <template x-if="result.checks && result.checks.length">
            <ul style="margin:0.5rem 0 0;padding-left:1.1rem;font-size:0.82rem;">
              <template x-for="(c, ci) in result.checks" :key="ci"><li><span class="lvl" :class="'flag-' + c.level" x-text="checkLevel(c.level)"></span> <span x-text="c.text"></span></li></template>
            </ul>
          </template>
          <div class="row-sub" style="margin-top:0.6rem;">
            D&eacute;claration <span x-text="app.versions.declaration || '—'"></span>
            <span x-show="app.versions.declarationAcceptedAt" x-text="'acceptée le ' + fmtDateTime(app.versions.declarationAcceptedAt)"></span>
            &middot; questionnaire <span x-text="app.versions.questionnaire || '—'"></span>
            &middot; matrice <span x-text="app.versions.matrix || (app.matrix.version ? app.matrix.version + ' (active)' : 'non chargée')"></span>
          </div>
        </div>

        <!-- AI note -->
        <template x-if="app.aiReview">
          <div class="ik-card mb-3">
            <div class="sub-section-title" style="margin-top:0;"><i class="bx bx-bot"></i> Note de relecture automatique (IA, indicative)</div>
            <template x-if="app.aiReview.note"><p style="white-space:pre-wrap;font-size:0.85rem;margin:0;" x-text="app.aiReview.note"></p></template>
            <template x-if="!app.aiReview.note"><p class="row-sub" style="margin:0;" x-text="'Relecture indisponible' + (app.aiReview.error ? ' : ' + app.aiReview.error : '')"></p></template>
            <div class="row-sub" style="margin-top:0.4rem;">Donn&eacute;es pseudonymis&eacute;es. L'IA ne d&eacute;cide rien. <span x-text="app.aiReview.createdAt ? fmtDateTime(app.aiReview.createdAt) : ''"></span></div>
          </div>
        </template>
      </div>

      <!-- ── Right column ── -->
      <div class="col-lg-4">
        <div class="sub-sticky">
          <!-- Premium and actions -->
          <div class="ik-card mb-3">
            <div style="display:flex;justify-content:space-between;align-items:baseline;">
              <div class="row-sub" x-text="frozen() ? 'Prime annuelle du contrat' : (app.canApprove ? 'Prime recalculée' : 'Estimation')"></div>
              <span class="row-sub" x-show="previewing"><i class="bx bx-loader-alt bx-spin"></i> calcul&hellip;</span>
            </div>
            <div class="sub-total" x-text="fmtMoney(result.totalPremium)"></div>
            <table class="ik-table" style="font-size:0.8rem;margin-top:0.4rem;">
              <tbody>
                <template x-for="mr in result.members" :key="'p' + mr.ref">
                  <tr>
                    <td><span x-text="mr.fullName"></span><div class="row-sub" x-text="mr.relationLabel + (mr.surchargeRate ? ' · +' + mr.surchargeRate + ' %' : '')"></div></td>
                    <td style="text-align:right;white-space:nowrap;" x-text="mr.accepted ? fmtMoney(mr.premium) : 'refusé(e)'"></td>
                  </tr>
                </template>
                <template x-for="(fee, fi) in result.fees" :key="'fee' + fi">
                  <tr x-show="fee.amount"><td x-text="fee.label"></td><td style="text-align:right;" x-text="fmtMoney(fee.amount)"></td></tr>
                </template>
              </tbody>
            </table>
            <div class="row-sub" x-show="dirty && app.canApprove" style="margin-top:0.3rem;">D&eacute;cision modifi&eacute;e : pas encore enregistr&eacute;e.</div>

            <template x-if="app.canApprove || app.canReject">
              <div style="display:flex;flex-direction:column;gap:0.5rem;margin-top:0.75rem;">
                <button class="btn btn-primary" @click="openModal('approve')" x-show="app.canApprove" :disabled="busy || previewing"><i class="bx bx-check-circle"></i> Accepter la demande</button>
                <button class="btn btn-outline-secondary" @click="openModal('info')" x-show="app.canRequestInfo" :disabled="busy"><i class="bx bx-help-circle"></i> Demander des informations</button>
                <button class="btn btn-outline-danger" @click="openModal('reject')" x-show="app.canReject" :disabled="busy"><i class="bx bx-x-circle"></i> Refuser la demande</button>
              </div>
            </template>
            <template x-if="app.status.code === 'info_requested'">
              <div class="row-sub" style="margin-top:0.5rem;">En attente des compl&eacute;ments du demandeur (il modifie et renvoie sa demande depuis l'application).
                La demande pourra &ecirc;tre accept&eacute;e quand il l'aura renvoy&eacute;e.</div>
            </template>
          </div>

          <!-- Payment before the decision (held) and refund owed -->
          <template x-if="app.heldAmount > 0 || app.refund">
            <div class="ik-card mb-3">
              <div class="sub-section-title" style="margin-top:0;">Paiement avant d&eacute;cision</div>
              <template x-if="app.heldAmount > 0">
                <div class="row-sub" x-text="'Paiement de ' + fmtMoney(app.heldAmount) + ' reçu et mis en attente. Accepter la demande active le contrat (à la date d\'acceptation) ; un complément est demandé si la prime acceptée est plus élevée, un remboursement est dû si elle est plus basse ou si la demande est refusée.'"></div>
              </template>
              <template x-if="app.refund">
                <div style="margin-top:0.4rem;">
                  <template x-if="!app.refund.refundedAt">
                    <div>
                      <span class="badge-status" style="background:#fce4ec;color:#c62828;" x-text="'Remboursement à effectuer : ' + fmtMoney(app.refund.amount)"></span>
                      <div class="row-sub" x-text="'Dû depuis le ' + fmtDateTime(app.refund.dueAt)"></div>
                      <button class="btn btn-sm btn-outline-danger mt-2" x-show="app.canMarkRefunded" @click="openModal('refund')" :disabled="busy"><i class="bx bx-undo"></i> Marquer rembours&eacute;</button>
                    </div>
                  </template>
                  <template x-if="app.refund.refundedAt">
                    <div class="row-sub" x-text="'Remboursé : ' + fmtMoney(app.refund.amount) + ' le ' + fmtDateTime(app.refund.refundedAt) + (app.refund.refundedBy ? ' par ' + app.refund.refundedBy : '') + ' — réf. ' + (app.refund.reference || '')"></div>
                  </template>
                </div>
              </template>
            </div>
          </template>

          <!-- Contract (after approval) -->
          <template x-if="app.policy && app.policy.status !== 'pending_review'">
            <div class="ik-card mb-3">
              <div class="sub-section-title" style="margin-top:0;">Contrat</div>
              <dl class="sub-kv">
                <dt>N&deg; de contrat</dt><dd style="font-weight:700;" x-text="app.policy.number"></dd>
                <dt>Montant</dt><dd x-text="fmtMoney(app.policy.totalPremium)"></dd>
                <dt>Statut</dt><dd><span class="badge-status" :class="app.policy.status === 'active' ? 'badge-active' : (app.policy.status === 'pending_payment' ? 'badge-en_attente' : 'badge-inactif')" x-text="policyLabel(app.policy.status)"></span></dd>
                <template x-if="app.policy.startDate"><dt>P&eacute;riode</dt></template>
                <template x-if="app.policy.startDate"><dd x-text="fmtDate(app.policy.startDate) + ' → ' + fmtDate(app.policy.endDate)"></dd></template>
                <template x-if="app.paymentLink && app.policy.status === 'pending_payment'"><dt>Lien de paiement</dt></template>
                <template x-if="app.paymentLink && app.policy.status === 'pending_payment'"><dd>
                  <span x-text="'envoyé à ' + (app.paymentLink.sent_to || 'adresse inconnue')"></span>
                  <div class="row-sub" x-text="app.paymentLink.revoked_at ? 'remplacé' : 'valable jusqu\'au ' + fmtDateTime(app.paymentLink.expires_at)"></div>
                </dd></template>
              </dl>

              <template x-if="app.payments.length">
                <div style="margin-top:0.5rem;">
                  <div class="row-sub" style="font-weight:600;">Paiements</div>
                  <template x-for="p in app.payments" :key="p.id">
                    <div style="font-size:0.8rem;margin-top:0.2rem;">
                      <span class="badge-status" :class="paymentBadge(p.status)" x-text="paymentLabel(p.status)"></span>
                      <span x-text="methodLabel(p.method) + ' · ' + fmtMoney(p.amount)"></span>
                      <span class="row-sub" x-text="p.reference"></span>
                    </div>
                  </template>
                </div>
              </template>

              <template x-if="app.canRecordPayment">
                <div style="display:flex;flex-direction:column;gap:0.5rem;margin-top:0.75rem;">
                  <button class="btn btn-outline-primary btn-sm" @click="resendLink()" :disabled="busy"><i class="bx bx-envelope"></i> Renvoyer le lien de paiement</button>
                  <button class="btn btn-primary btn-sm" @click="openModal('payment')" :disabled="busy"><i class="bx bx-money"></i> Enregistrer un paiement re&ccedil;u</button>
                </div>
              </template>

              <template x-if="app.policy.status === 'active'">
                <div style="margin-top:0.75rem;">
                  <template x-if="app.invoice">
                    <div class="row-sub" style="margin-bottom:0.4rem;" x-text="'Facture ' + app.invoice.number + ' · payée le ' + fmtDate(app.invoice.paid_at) + ' (' + methodLabel(app.invoice.payment_method) + ' ' + (app.invoice.payment_reference || '') + ')'"></div>
                  </template>
                  <div style="display:flex;gap:0.5rem;flex-wrap:wrap;">
                    <a class="btn btn-sm btn-light" :href="'/api/souscriptions/' + app.id + '/facture'"><i class="bx bx-download"></i> Facture (PDF)</a>
                    <a class="btn btn-sm btn-light" :href="'/api/souscriptions/' + app.id + '/contrat'"><i class="bx bx-download"></i> Conditions particuli&egrave;res (PDF)</a>
                  </div>
                  <template x-if="app.policy.snapshot && app.policy.snapshot.beneficiaries">
                    <table class="ik-table" style="font-size:0.78rem;margin-top:0.5rem;">
                      <tbody>
                        <template x-for="b in app.policy.snapshot.beneficiaries" :key="b.ref">
                          <tr><td x-text="b.fullName"></td><td style="text-align:right;font-weight:600;" x-text="b.memberNumber || '—'"></td></tr>
                        </template>
                      </tbody>
                    </table>
                  </template>
                  <template x-if="app.policy.snapshot && app.policy.snapshot.waitingPeriods">
                    <div class="row-sub" style="margin-top:0.4rem;">
                      D&eacute;lais d'attente :
                      <template x-for="w in app.policy.snapshot.waitingPeriods" :key="w.code">
                        <span x-text="w.label + ' jusqu\'au ' + fmtDate(w.endDate) + ' ; '"></span>
                      </template>
                    </div>
                  </template>
                </div>
              </template>
            </div>
          </template>

          <!-- Applicant -->
          <div class="ik-card mb-3">
            <div class="sub-section-title" style="margin-top:0;">Demandeur</div>
            <dl class="sub-kv">
              <dt>Nom</dt><dd x-text="applicantName()"></dd>
              <dt>Naissance</dt><dd x-text="fmtDate(app.applicant.birthDate) + ' (' + (app.applicant.gender === 'F' ? 'F' : 'M') + ')'"></dd>
              <dt>E-mail</dt><dd><a :href="'mailto:' + (app.applicant.email || '')" x-text="app.applicant.email || '—'"></a></dd>
              <dt>T&eacute;l&eacute;phone</dt><dd><a :href="'tel:' + (app.applicant.phone || '')" x-text="app.applicant.phone || '—'"></a></dd>
              <dt>Adresse</dt><dd x-text="[app.applicant.address, app.applicant.city].filter(Boolean).join(', ') || '—'"></dd>
              <dt>Matricule</dt><dd x-text="app.applicant.matricule"></dd>
            </dl>
          </div>

          <!-- Documents -->
          <div class="ik-card mb-3">
            <div class="sub-section-title" style="margin-top:0;">Pi&egrave;ces justificatives</div>
            <template x-for="d in app.documents" :key="d.id">
              <div style="display:flex;gap:0.6rem;align-items:center;padding:0.35rem 0;border-bottom:1px solid #f3f3f3;">
                <template x-if="d.mimeType && d.mimeType.startsWith('image/')">
                  <a :href="docUrl(d, true)" target="_blank" rel="noopener"><img class="sub-thumb" :src="docUrl(d, true)" :alt="d.label" loading="lazy"></a>
                </template>
                <template x-if="!(d.mimeType && d.mimeType.startsWith('image/'))">
                  <div class="sub-thumb" style="display:flex;align-items:center;justify-content:center;background:#f7f7f7;"><i class="bx bxs-file-pdf" style="font-size:1.5rem;color:#c62828;"></i></div>
                </template>
                <div style="flex:1;min-width:0;">
                  <div class="row-name" style="font-size:0.82rem;" x-text="d.label + ' — ' + memberName(d.memberRef)"></div>
                  <div class="row-sub" style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" x-text="d.fileName + ' · ' + fmtSize(d.size)"></div>
                </div>
                <a class="action-btn download" :href="docUrl(d, false)" title="T&eacute;l&eacute;charger"><i class="bx bx-download"></i></a>
              </div>
            </template>
            <template x-if="!app.documents.length"><p class="row-sub" style="margin:0;">Aucun document.</p></template>
            <template x-if="missingDocuments().length">
              <div style="margin-top:0.5rem;font-size:0.8rem;color:#c62828;">
                <strong>Manquants :</strong>
                <template x-for="(r, ri) in missingDocuments()" :key="ri"><div x-text="r.label"></div></template>
              </div>
            </template>
          </div>

          <!-- History -->
          <div class="ik-card mb-3">
            <div class="sub-section-title" style="margin-top:0;">Historique</div>
            <ul class="sub-timeline">
              <template x-for="ev in app.events" :key="ev.id">
                <li>
                  <div style="display:flex;justify-content:space-between;gap:0.5rem;">
                    <strong x-text="eventLabel(ev.event)"></strong>
                    <span class="row-sub" style="white-space:nowrap;" x-text="fmtDateTime(ev.created_at, true)"></span>
                  </div>
                  <div class="row-sub" x-text="actorLabel(ev)"></div>
                  <div x-show="ev.note" style="white-space:pre-wrap;" x-text="ev.note"></div>
                </li>
              </template>
            </ul>
          </div>

          <!-- Mail log -->
          <div class="ik-card mb-3">
            <div class="sub-section-title" style="margin-top:0;">E-mails</div>
            <ul class="sub-timeline">
              <template x-for="mail in app.mails" :key="mail.id">
                <li>
                  <div style="display:flex;justify-content:space-between;gap:0.5rem;">
                    <span x-text="mailLabel(mail.event)"></span>
                    <span class="badge-status" :class="mail.status === 'failed' ? 'badge-rejetee' : (mail.status === 'sent' ? 'badge-active' : 'badge-en_attente')" x-text="mailStatus(mail.status)"></span>
                  </div>
                  <div class="row-sub" x-text="mail.recipient + ' · ' + fmtDateTime(mail.created_at, true)"></div>
                  <div x-show="mail.error" style="color:#c62828;" x-text="mail.error"></div>
                </li>
              </template>
              <template x-if="!app.mails.length"><li class="row-sub">Aucun e-mail.</li></template>
            </ul>
          </div>
        </div>
      </div>
    </div>
  </div>
  </template>

  <!-- ── Modals ── -->
  <template x-if="modal">
    <div class="ik-modal-overlay" @click.self="modal = null">
      <div class="ik-modal" style="max-width:560px;">
        <div class="ik-modal-header">
          <h3 x-text="{ approve: 'Accepter la demande', info: 'Demander des informations', reject: 'Refuser la demande', payment: 'Enregistrer un paiement reçu', refund: 'Remboursement effectué' }[modal]"></h3>
          <button class="close-btn" @click="modal = null">&times;</button>
        </div>
        <div class="ik-modal-body" style="font-size:0.85rem;">
          <template x-if="modal === 'approve'">
            <div>
              <p>Un contrat <strong>en attente de paiement</strong> sera cr&eacute;&eacute; et le demandeur recevra le lien de paiement
                par e-mail et dans l'application.</p>
              <table class="ik-table" style="font-size:0.82rem;">
                <tbody>
                  <template x-for="mr in result.members" :key="'a' + mr.ref">
                    <tr>
                      <td><span x-text="mr.fullName"></span>
                        <div class="row-sub" x-show="mr.accepted && (mr.surchargeRate || mr.exclusions.length)"
                             x-text="(mr.surchargeRate ? '+' + mr.surchargeRate + ' %' : '') + (mr.exclusions.length ? ' · exclusions : ' + mr.exclusions.join(', ') : '')"></div></td>
                      <td style="text-align:right;white-space:nowrap;" x-text="mr.accepted ? fmtMoney(mr.premium) : 'refusé(e)'"></td>
                    </tr>
                  </template>
                  <tr><td><strong>Total annuel</strong></td><td style="text-align:right;"><strong x-text="fmtMoney(result.totalPremium)"></strong></td></tr>
                </tbody>
              </table>
              <label class="form-label" style="margin-top:0.75rem;">Note pour le demandeur (facultative)</label>
              <textarea class="form-control" rows="3" maxlength="2000" x-model="form.note" placeholder="Ex. : exclusion de la drépanocytose conformément au questionnaire."></textarea>
            </div>
          </template>
          <template x-if="modal === 'info'">
            <div>
              <p>Le demandeur pourra modifier sa demande, ajouter des pi&egrave;ces puis la renvoyer.</p>
              <label class="form-label">Message au demandeur <span style="color:#c62828;">*</span></label>
              <textarea class="form-control" rows="4" maxlength="2000" x-model="form.message" placeholder="Ex. : merci de joindre le compte rendu de votre hospitalisation de 2024."></textarea>
            </div>
          </template>
          <template x-if="modal === 'reject'">
            <div>
              <p>Le demandeur est inform&eacute; par e-mail et dans l'application. Cette d&eacute;cision est d&eacute;finitive.</p>
              <label class="form-label">Motif du refus <span style="color:#c62828;">*</span></label>
              <textarea class="form-control" rows="4" maxlength="2000" x-model="form.reason"></textarea>
            </div>
          </template>
          <template x-if="modal === 'payment'">
            <div>
              <p>Paiement re&ccedil;u hors application. Le contrat est activ&eacute; imm&eacute;diatement : num&eacute;ros d'adh&eacute;rent,
                facture et conditions particuli&egrave;res envoy&eacute;es par e-mail.</p>
              <div class="row g-2">
                <div class="col-6">
                  <label class="form-label">Moyen de paiement</label>
                  <select class="form-select" x-model="form.method">
                    <template x-for="(label, code) in app.manualMethods" :key="code"><option :value="code" x-text="label"></option></template>
                  </select>
                </div>
                <div class="col-6">
                  <label class="form-label">Date du paiement</label>
                  <input type="date" class="form-control" x-model="form.date" :min="app.paymentDateMin" :max="app.today">
                  <div class="row-sub" x-show="app.paymentDateMin" x-text="'Entre le ' + fmtDate(app.paymentDateMin) + ' (acceptation) et aujourd\'hui : début du contrat.'"></div>
                </div>
                <div class="col-6">
                  <label class="form-label">R&eacute;f&eacute;rence</label>
                  <input type="text" class="form-control" maxlength="40" x-model="form.reference" placeholder="N° de reçu, de virement…">
                </div>
                <div class="col-6">
                  <label class="form-label">Montant (F CFA)</label>
                  <input type="number" class="form-control" x-model.number="form.amount" min="0" step="1">
                  <div class="row-sub" x-text="'Montant dû : ' + fmtMoney(app.policy ? app.policy.amountDue : 0) + (app.policy && app.policy.paid ? ' (déjà reçu : ' + fmtMoney(app.policy.paid) + ')' : '')"></div>
                </div>
              </div>
            </div>
          </template>
          <template x-if="modal === 'refund'">
            <div>
              <p>Remboursement de <strong x-text="fmtMoney(app.refund ? app.refund.amount : 0)"></strong> effectu&eacute; hors plateforme (Wave, Orange Money,
                virement, esp&egrave;ces). Aucun mouvement d'argent n'est fait ici : la demande est seulement marqu&eacute;e rembours&eacute;e.</p>
              <label class="form-label">R&eacute;f&eacute;rence du remboursement</label>
              <input type="text" class="form-control" maxlength="60" x-model="form.reference" placeholder="N° de transaction, de virement, de reçu…">
            </div>
          </template>
          <template x-if="formError"><div style="margin-top:0.6rem;color:#c62828;" x-text="formError"></div></template>
        </div>
        <div class="ik-modal-footer">
          <button class="btn btn-light" @click="modal = null">Annuler</button>
          <button class="btn" :class="modal === 'reject' ? 'btn-danger' : 'btn-primary'" @click="submitModal()" :disabled="busy">
            <span x-show="busy" class="spinner-border spinner-border-sm me-1"></span>
            <span x-text="{ approve: 'Accepter', info: 'Envoyer la demande', reject: 'Refuser', payment: 'Enregistrer et activer', refund: 'Marquer remboursé' }[modal]"></span>
          </button>
        </div>
      </div>
    </div>
  </template>
</div>

<script>
function subscriptionDetail(id) {
  return {
    id,
    loading: true,
    loadError: '',
    app: null,
    result: { members: [], fees: [], totalPremium: 0, decision: '', checks: [], reviewReasons: [] },
    editor: {},
    hideNo: false,
    previewing: false,
    previewSeq: 0,
    dirty: false,
    busy: false,
    modal: null,
    form: {},
    formError: '',
    decisionLabels: { standard: 'Standard', surcharge: 'Majoration / exclusion', review: 'Étude nécessaire', ineligible: 'Inéligible' },
    sectionLabels: { lifestyle: 'Mode de vie', biometrics: 'Paramètres biologiques', history: 'Antécédents', diseases: 'Maladies', vaccines: 'Vaccinations' },
    sectionOrder: ['lifestyle', 'biometrics', 'history', 'diseases', 'vaccines'],

    async load() {
      this.loading = true;
      try {
        const res = await api('/api/souscriptions/' + this.id);
        this.setApp(res.data);
      } catch (e) {
        this.loadError = e.error || 'Erreur de chargement';
      }
      this.loading = false;
    },

    setApp(data) {
      this.app = data;
      this.result = data.assessment;
      this.dirty = false;
      this.editor = {};
      if (data.canApprove) {
        for (const m of data.assessment.members) {
          this.editor[m.ref] = { accepted: null, families: {}, extraRate: 0, exclusions: [], exclusionsEdited: false, newExclusion: '', addFamily: '' };
        }
      }
    },

    frozen() { return this.app && ['approved', 'active'].includes(this.app.status.code); },

    memberResult(ref) {
      return this.result.members.find(x => x.ref === ref)
        || { accepted: true, eligible: true, families: [], flags: [], checks: [], items: [], surcharges: [], exclusions: [], premium: 0, basePremium: 0 };
    },
    memberName(ref) {
      const m = (this.app.members || []).find(x => x.ref === ref);
      return m ? ([m.firstName, m.lastName].filter(Boolean).join(' ') || m.relationLabel) : ref;
    },
    applicantName() { return [this.app.applicant.firstName, this.app.applicant.lastName].filter(Boolean).join(' '); },
    territoryLabel() {
      const t = (this.app.formula && this.app.formula.territorialities || []).find(x => x.code === this.app.territoriality);
      return t ? t.label : this.app.territoriality;
    },

    /** Questionnaire answers with the engine's item levels (one row per declared affection). */
    matrixRows(m) {
      const items = this.memberResult(m.ref).items || [];
      const answers = [...m.answers].sort((a, b) => this.sectionOrder.indexOf(a.section) - this.sectionOrder.indexOf(b.section));
      const rows = [];
      let section = null;
      for (const a of answers) {
        if (this.hideNo && a.value === 'false' && !items.some(i => i.questionId === a.questionId)) continue;
        if (a.section !== section) {
          section = a.section;
          rows.push({ group: this.sectionLabels[section] || section });
        }
        const scored = items.filter(i => i.questionId === a.questionId);
        const base = { question: a.label, answer: a.valueLabel, detail: a.detail || '' };
        if (!scored.length) {
          rows.push({ ...base, item: a.items.map(i => i.label).join(', '), level: null, rate: '', family: '', scored: false });
          continue;
        }
        scored.forEach((i, index) => {
          rows.push({
            question: index === 0 ? base.question : '', answer: index === 0 ? base.answer : '', detail: index === 0 ? base.detail : '',
            item: i.itemId === a.questionId ? '' : i.label, level: i.level, note: i.note,
            rate: i.level === 3 ? '+' + i.rate + ' %' : (i.level3Rate !== null && i.level3Rate !== undefined && i.level === 2 ? '(niv. 3 : ' + i.level3Rate + ' %)' : ''),
            family: i.familyLabel, scored: true,
          });
        });
      }
      return rows;
    },

    levelLabel(level) {
      return { 1: '1 · Standard', 2: '2 · Faible', 3: '3 · Modéré', 4: '4 · Élevé (exclusion)', review: 'À évaluer' }[level] || (level === null ? '' : String(level));
    },
    checkLevel(level) { return { info: 'Info', warning: 'Attention', alert: 'Alerte', error: 'Erreur' }[level] || level; },
    signed(n) { return (n > 0 ? '+' : '') + n; },
    familyItems(ref, family) {
      return (this.memberResult(ref).items || []).filter(i => i.family === family).map(i => i.label + (i.level === 'review' ? ' (à évaluer)' : '')).join(', ');
    },

    // ── Decision editor ──
    familyLevel(ref, f) {
      const o = this.editor[ref] && this.editor[ref].families[f.family];
      return String(o ? o.level : f.finalLevel);
    },
    familyRate(ref, family) {
      const o = this.editor[ref] && this.editor[ref].families[family];
      return o && o.rate !== null && o.rate !== undefined ? o.rate : '';
    },
    setFamilyLevel(ref, f, value) {
      const ed = this.editor[ref];
      const level = Number(value);
      const previous = Number(this.familyLevel(ref, f));
      ed.families[f.family] = { level, rate: level === 3 ? (ed.families[f.family] ? ed.families[f.family].rate : null) : null };
      if (ed.exclusionsEdited) {
        if (level === 4 && !ed.exclusions.includes(f.label)) ed.exclusions.push(f.label);
        if (previous === 4 && level !== 4) ed.exclusions = ed.exclusions.filter(x => x !== f.label);
      }
      this.changed();
    },
    setFamilyRate(ref, f, value) {
      const ed = this.editor[ref];
      const current = ed.families[f.family] || { level: Number(this.familyLevel(ref, f)) };
      current.rate = value === '' ? null : Math.max(0, Math.min(500, parseInt(value, 10) || 0));
      ed.families[f.family] = current;
      this.changed();
    },
    availableFamilies(ref) {
      const present = this.memberResult(ref).families.map(f => f.family);
      return (this.app.familyOptions || []).filter(o => !present.includes(o.id));
    },
    addFamily(ref) {
      const ed = this.editor[ref];
      if (!ed.addFamily) return;
      ed.families[ed.addFamily] = { level: 3, rate: null };
      ed.addFamily = '';
      this.changed();
    },
    setAccepted(ref, accepted) {
      this.editor[ref].accepted = accepted;
      this.changed();
    },
    setExtraRate(ref, value) {
      this.editor[ref].extraRate = value === '' ? 0 : Math.max(-100, Math.min(500, parseInt(value, 10) || 0));
      this.changed();
    },
    displayedExclusions(ref) {
      const ed = this.editor[ref];
      return ed && ed.exclusionsEdited ? ed.exclusions : (this.memberResult(ref).exclusions || []);
    },
    editExclusions(ref) {
      const ed = this.editor[ref];
      if (!ed.exclusionsEdited) {
        ed.exclusions = [...(this.memberResult(ref).exclusions || [])];
        ed.exclusionsEdited = true;
      }
    },
    addExclusion(ref) {
      const ed = this.editor[ref];
      const value = ed.newExclusion.trim();
      if (!value) return;
      this.editExclusions(ref);
      if (!ed.exclusions.includes(value)) ed.exclusions.push(value);
      ed.newExclusion = '';
      this.changed();
    },
    removeExclusion(ref, index) {
      this.editExclusions(ref);
      this.editor[ref].exclusions.splice(index, 1);
      this.changed();
    },
    memberEdited(ref) {
      const ed = this.editor[ref];
      return ed && (ed.accepted !== null || Object.keys(ed.families).length || ed.extraRate || ed.exclusionsEdited);
    },
    resetMember(ref) {
      this.editor[ref] = { accepted: null, families: {}, extraRate: 0, exclusions: [], exclusionsEdited: false, newExclusion: '', addFamily: '' };
      this.changed();
    },

    buildDecision() {
      const members = {};
      for (const [ref, ed] of Object.entries(this.editor)) {
        const o = {};
        if (ed.accepted !== null) o.accepted = ed.accepted;
        const families = {};
        for (const [family, f] of Object.entries(ed.families)) {
          families[family] = { level: f.level };
          if (f.level === 3 && f.rate !== null && f.rate !== undefined && f.rate !== '') families[family].rate = f.rate;
        }
        if (Object.keys(families).length) o.families = families;
        if (ed.extraRate) o.extraRate = ed.extraRate;
        if (ed.exclusionsEdited) o.exclusions = ed.exclusions;
        if (Object.keys(o).length) members[ref] = o;
      }
      return { members };
    },

    changed() {
      this.dirty = true;
      this.previewing = true;
      clearTimeout(this._timer);
      this._timer = setTimeout(() => this.preview(), 300);
    },

    async preview() {
      const seq = ++this.previewSeq;
      this.previewing = true;
      try {
        const res = await api('/api/souscriptions/' + this.id + '/preview', { method: 'POST', body: { decision: this.buildDecision() } });
        if (seq === this.previewSeq) this.result = res.data.assessment;
      } catch (e) {
        toast(e.error || 'Erreur de calcul', 'error');
      }
      if (seq === this.previewSeq) this.previewing = false;
    },

    // ── Actions ──
    openModal(kind) {
      this.modal = kind;
      this.formError = '';
      this.form = kind === 'payment'
        ? { method: Object.keys(this.app.manualMethods)[0], date: this.app.today, reference: '', amount: this.app.policy ? this.app.policy.amountDue : 0 }
        : { note: '', message: '', reason: '', reference: '' };
    },

    async submitModal() {
      const kind = this.modal;
      let path, body, question, done;
      if (kind === 'approve') {
        path = 'approve'; body = { decision: this.buildDecision(), note: this.form.note };
        question = 'Accepter la demande ' + this.app.number + ' pour ' + fmtMoney(this.result.totalPremium) + ' par an ?';
        done = 'Demande acceptée : lien de paiement envoyé';
      } else if (kind === 'info') {
        if (!this.form.message.trim()) { this.formError = 'Le message est obligatoire.'; return; }
        path = 'request-info'; body = { message: this.form.message };
        question = 'Envoyer cette demande d\'informations au demandeur ?';
        done = 'Demande d\'informations envoyée';
      } else if (kind === 'reject') {
        if (!this.form.reason.trim()) { this.formError = 'Le motif est obligatoire.'; return; }
        path = 'reject'; body = { reason: this.form.reason };
        question = 'Refuser définitivement la demande ' + this.app.number + ' ?';
        done = 'Demande refusée';
      } else if (kind === 'payment') {
        if (!this.form.reference.trim()) { this.formError = 'La référence est obligatoire.'; return; }
        path = 'payment'; body = { method: this.form.method, reference: this.form.reference, date: this.form.date, amount: this.form.amount };
        question = 'Enregistrer ce paiement de ' + fmtMoney(this.form.amount) + ' et activer le contrat ?';
        done = 'Paiement enregistré : contrat activé';
      } else if (kind === 'refund') {
        if (!this.form.reference.trim()) { this.formError = 'La référence est obligatoire.'; return; }
        path = 'refunded'; body = { reference: this.form.reference };
        question = 'Confirmer le remboursement de ' + fmtMoney(this.app.refund.amount) + ' au demandeur ?';
        done = 'Remboursement enregistré';
      }
      if (!confirm(question)) return;
      this.busy = true;
      this.formError = '';
      try {
        const res = await api('/api/souscriptions/' + this.id + '/' + path, { method: 'POST', body });
        this.setApp(res.data);
        this.modal = null;
        toast(done, 'success');
      } catch (e) {
        this.formError = e.error || 'Erreur';
        if (e.fields) {
          const details = Object.values(e.fields).filter(v => v && v !== e.error);
          if (details.length) this.formError += ' ' + details.join(' ');
        }
      }
      this.busy = false;
    },

    async resendLink() {
      const to = this.app.applicant.email || 'l\'adresse du demandeur';
      if (!confirm('Envoyer un nouveau lien de paiement à ' + to + ' ? Le lien précédent ne fonctionnera plus.')) return;
      this.busy = true;
      try {
        const res = await api('/api/souscriptions/' + this.id + '/resend-link', { method: 'POST', body: {} });
        this.setApp(res.data);
        toast('Lien de paiement renvoyé', 'success');
      } catch (e) {
        toast(e.error || 'Erreur', 'error');
      }
      this.busy = false;
    },

    // ── Formatting ──
    /** dd/mm/yyyy of a Y-m-d (or "Y-m-d H:i:s") value, without any time-zone shift. */
    fmtDate(d) {
      const m = String(d || '').match(/^(\d{4})-(\d{2})-(\d{2})/);
      return m ? m[3] + '/' + m[2] + '/' + m[1] : '';
    },
    docUrl(d, inline) { return '/api/souscriptions/' + this.id + '/documents/' + d.id + (inline ? '?inline=1' : ''); },
    missingDocuments() { return ((this.app.requirements || {}).requiredDocuments || []).filter(r => r.required && !r.provided); },
    fmtSize(n) { return n >= 1048576 ? (n / 1048576).toFixed(1) + ' Mo' : Math.max(1, Math.round(n / 1024)) + ' Ko'; },
    fmtDateTime(d, local) {
      if (!d) return '';
      const date = new Date(d.replace(' ', 'T') + (local || /[zZ]|[+-]\d\d:?\d\d$/.test(d) ? '' : 'Z'));
      return isNaN(date) ? d : date.toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short' });
    },
    policyLabel(s) { return { pending_review: 'Provisoire (décision attendue)', pending_payment: 'En attente de paiement', active: 'Actif', cancelled: 'Annulé', expired: 'Expiré' }[s] || s; },
    methodLabel(m) { return { ...(this.app.onlineMethods || {}), ...(this.app.manualMethods || {}) }[m] || m || ''; },
    paymentLabel(s) { return { pending: 'En attente', succeeded: 'Payé', failed: 'Échoué', cancelled: 'Annulé', expired: 'Expiré' }[s] || s; },
    paymentBadge(s) { return { succeeded: 'badge-payee', failed: 'badge-rejetee', cancelled: 'badge-inactif', expired: 'badge-inactif' }[s] || 'badge-en_attente'; },
    eventLabel(e) {
      return {
        created: 'Demande créée', submitted: 'Demande envoyée', resubmitted: 'Demande renvoyée avec les compléments', cancelled: 'Annulée par le demandeur',
        info_requested: 'Informations demandées', approved: 'Demande acceptée', auto_approved: 'Demande acceptée automatiquement (aucun examen médical nécessaire)', rejected: 'Demande refusée', payment_link_sent: 'Lien de paiement renvoyé',
        manual_payment: 'Paiement enregistré', activated: 'Contrat activé', payment_held: 'Paiement reçu et mis en attente (avant décision)',
        top_up_due: 'Complément de paiement demandé', refund_due: 'Remboursement à effectuer', refunded: 'Remboursement effectué',
      }[e] || e;
    },
    actorLabel(ev) {
      if (ev.actor === 'staff') return 'Gestionnaire' + (ev.user_name ? ' : ' + ev.user_name : '');
      return { applicant: 'Demandeur', system: 'Système' }[ev.actor] || ev.actor;
    },
    mailLabel(e) {
      return {
        application_submitted: 'Accusé de réception', application_submitted_staff: 'Nouvelle demande (assureur)', information_requested: "Demande d'informations",
        application_approved: 'Acceptation et lien de paiement', application_rejected: 'Refus', payment_received: 'Paiement reçu (facture et contrat)',
        contract_activated_insurer: 'Contrat activé (assureur)',
      }[e] || e;
    },
    mailStatus(s) { return { sent: 'Envoyé', logged: 'Journalisé', failed: 'Échec', skipped: 'Ignoré' }[s] || s; },
  };
}
</script>

<?php require basePath('src/views/layout-bottom.php'); ?>
