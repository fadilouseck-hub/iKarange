<?php

/**
 * GET /api/tiers-payant/ordonnance-print/{id}
 * Printable ordonnance (brand header, prescriber, member, numero in large print for the pharmacy, lines, validity,
 * signature box). Who: the prescribing provider (active portal account), a pharmacy of the organization that dispensed
 * part of it, or staff of the organization. No prices (the patient's copy).
 */

require_once basePath('src/core/Ordonnances.php');

$presta = prestaUser();
if ($presta && !TiersPayant::providerRow(db(), $presta)) {
    unset($_SESSION['prestataire_user']);
    $presta = null;
}
$admin = authUser();
if (!$presta && !$admin) {
    http_response_code(401);
    echo 'Non autorisé';
    exit;
}

$id = (int)($_GET['id'] ?? 0);
$pdo = db();
$o = false;
if ($id > 0 && $presta) {
    $stmt = $pdo->prepare('SELECT o.* FROM ordonnances o WHERE o.id = ? AND o.org_id = ? AND (o.prestataire_id = ?
        OR EXISTS (SELECT 1 FROM ordonnance_delivrances d WHERE d.ordonnance_id = o.id AND d.pharmacie_id = ?))');
    $stmt->execute([$id, prestaOrgId(), (int)$presta['prestataire_id'], (int)$presta['prestataire_id']]);
    $o = $stmt->fetch();
}
if (!$o && $id > 0 && $admin) {
    $stmt = $pdo->prepare('SELECT * FROM ordonnances WHERE id = ? AND org_id = ?');
    $stmt->execute([$id, orgId()]);
    $o = $stmt->fetch();
}
if (!$o) {
    http_response_code(404);
    echo 'Ordonnance introuvable';
    exit;
}

$oid = (int)$o['org_id'];
$stmt = $pdo->prepare('SELECT a.nom, a.prenom, a.matricule, a.sexe, a.date_naissance, a.categorie, e.raison_sociale AS entreprise_nom
    FROM adherents a LEFT JOIN entreprises e ON e.id = a.entreprise_id WHERE a.id = ? AND a.org_id = ?');
$stmt->execute([(int)$o['adherent_id'], $oid]);
$a = $stmt->fetch() ?: [];
$stmt = $pdo->prepare('SELECT nom, type, adresse, telephone, ville FROM prestataires WHERE id = ? AND org_id = ?');
$stmt->execute([(int)$o['prestataire_id'], $oid]);
$p = $stmt->fetch() ?: [];
$stmt = $pdo->prepare('SELECT name FROM organizations WHERE id = ?');
$stmt->execute([$oid]);
$orgName = orgDisplayName((string)($stmt->fetchColumn() ?: brand('name')));
$lignes = Ordonnances::lignesFor($pdo, [(int)$o['id']])[(int)$o['id']] ?? [];

$shown = Ordonnances::statutAffiche($o);
$age = '';
if (!empty($a['date_naissance']) && ($birth = strtotime((string)$a['date_naissance']))) {
    $years = (int)((time() - $birth) / (365.25 * 86400));
    if ($years >= 0 && $years < 130) $age = $years . ' an' . ($years > 1 ? 's' : '');
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Ordonnance <?= e($o['numero']) ?></title>
<style>
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body { font-family: Arial, sans-serif; font-size: 12px; color: #333; padding: 20px; }
  @media print { body { padding: 10px; } @page { size: A4; margin: 15mm; } .no-print { display: none; } }

  .header { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 3px solid #1a3a3a; padding-bottom: 12px; margin-bottom: 15px; gap: 20px; }
  .header .logo { font-size: 20px; font-weight: 700; color: #2dd4a8; }
  .header .org { font-size: 14px; font-weight: 600; color: #1a3a3a; }
  .header .subtitle { font-size: 10px; color: #888; }
  .header .right { text-align: right; }
  .header .doc-title { font-size: 18px; font-weight: 700; color: #1a3a3a; letter-spacing: 1px; }
  .header .doc-date { font-size: 11px; color: #555; margin-top: 4px; }

  .numero-box { border: 2px dashed #1a3a3a; border-radius: 10px; padding: 12px 16px; margin: 12px 0 16px; display: flex; align-items: center; justify-content: space-between; gap: 16px; }
  .numero-box .label { font-size: 11px; color: #555; }
  .numero-box .numero { font-family: 'Courier New', monospace; font-size: 30px; font-weight: 700; letter-spacing: 4px; color: #1a3a3a; }
  .numero-box .validite { font-size: 11px; color: #555; text-align: right; }

  h2 { font-size: 13px; color: #1a3a3a; margin: 12px 0 6px; padding-bottom: 4px; border-bottom: 1px solid #e0e0e0; }
  .cols { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
  .info-grid { display: grid; grid-template-columns: auto 1fr; gap: 4px 14px; font-size: 11px; }
  .info-grid .label { color: #888; }
  .info-grid .value { font-weight: 600; }

  table.lines { width: 100%; border-collapse: collapse; margin-top: 8px; }
  table.lines th { text-align: left; font-size: 10px; color: #fff; background: #1a3a3a; padding: 6px 8px; text-transform: uppercase; }
  table.lines td { padding: 8px; border-bottom: 1px solid #e5e5e5; vertical-align: top; font-size: 12px; }
  table.lines td.qty { text-align: center; font-weight: 700; width: 70px; }
  table.lines td.num { width: 28px; color: #888; }
  .poso { color: #555; font-size: 11px; margin-top: 2px; }
  .delivered { color: #2e7d32; font-size: 10px; margin-top: 2px; }

  .obs { margin-top: 12px; font-size: 11px; color: #555; white-space: pre-wrap; }
  .signature { display: flex; justify-content: flex-end; margin-top: 30px; }
  .sig-box { border: 1px solid #d0d0d0; border-radius: 8px; padding: 15px; min-height: 120px; width: 50%; }
  .sig-box .sig-title { font-weight: 700; font-size: 11px; color: #1a3a3a; margin-bottom: 5px; text-transform: uppercase; }
  .sig-box .sig-name { font-size: 11px; color: #555; margin-bottom: 40px; }
  .sig-box .sig-line { border-top: 1px solid #999; padding-top: 5px; font-size: 9px; color: #888; text-align: center; }
  .stamp { display: inline-block; padding: 3px 12px; border-radius: 12px; font-size: 11px; font-weight: 700; }
  .stamp-annulee, .stamp-expiree { background: #fce4ec; color: #c62828; }
  .stamp-delivree { background: #e8f5e9; color: #2e7d32; }
  .stamp-partiellement_delivree { background: #fff8e1; color: #f57f17; }
  .stamp-emise { background: #e3f2fd; color: #1565c0; }
  .footer { margin-top: 30px; text-align: center; font-size: 9px; color: #aaa; border-top: 1px solid #e0e0e0; padding-top: 8px; }
  .no-print { margin-bottom: 15px; text-align: center; }
</style>
</head>
<body>

<div class="no-print">
  <button onclick="window.print()" style="padding:8px 24px;background:#2dd4a8;color:#fff;border:none;border-radius:6px;font-size:13px;cursor:pointer;font-weight:600;">
    Imprimer / Sauvegarder PDF
  </button>
</div>

<div class="header">
  <div>
    <div class="logo"><?= brand('nameHtml') ?></div>
    <div class="org"><?= e($orgName) ?></div>
    <div class="subtitle">Tiers payant &mdash; ordonnance</div>
  </div>
  <div class="right">
    <div class="doc-title">ORDONNANCE</div>
    <div class="doc-date">Prescrite le <?= e(Ordonnances::frDate($o['date_prescription'])) ?></div>
    <div style="margin-top:4px;"><span class="stamp stamp-<?= e($shown) ?>"><?= e(Ordonnances::statutLabel($shown)) ?></span></div>
  </div>
</div>

<div class="numero-box">
  <div>
    <div class="label">N&deg; d'ordonnance &agrave; pr&eacute;senter &agrave; la pharmacie</div>
    <div class="numero"><?= e($o['numero']) ?></div>
  </div>
  <div class="validite">
    <?php if (!empty($o['date_expiration'])): ?>Valable jusqu'au<br><strong style="font-size:13px;"><?= e(Ordonnances::frDate($o['date_expiration'])) ?></strong><?php endif; ?>
  </div>
</div>

<div class="cols">
  <div>
    <h2>Prescripteur</h2>
    <div class="info-grid">
      <span class="label">&Eacute;tablissement</span><span class="value"><?= e($p['nom'] ?? '') ?></span>
      <?php if (!empty($o['prescripteur_nom'])): ?><span class="label">M&eacute;decin</span><span class="value"><?= e($o['prescripteur_nom']) ?></span><?php endif; ?>
      <?php if (!empty($p['adresse']) || !empty($p['ville'])): ?><span class="label">Adresse</span><span class="value"><?= e(trim(($p['adresse'] ?? '') . ' ' . ($p['ville'] ?? ''))) ?></span><?php endif; ?>
      <?php if (!empty($p['telephone'])): ?><span class="label">T&eacute;l&eacute;phone</span><span class="value"><?= e($p['telephone']) ?></span><?php endif; ?>
    </div>
  </div>
  <div>
    <h2>Patient (adh&eacute;rent)</h2>
    <div class="info-grid">
      <span class="label">Nom</span><span class="value"><?= e(trim(($a['nom'] ?? '') . ' ' . ($a['prenom'] ?? ''))) ?></span>
      <span class="label">Matricule</span><span class="value"><?= e($a['matricule'] ?? '') ?></span>
      <?php if ($age !== ''): ?><span class="label">&Acirc;ge</span><span class="value"><?= e($age) ?></span><?php endif; ?>
      <?php if (!empty($a['entreprise_nom'])): ?><span class="label"><?= e(term('entreprise')) ?></span><span class="value"><?= e($a['entreprise_nom']) ?></span><?php endif; ?>
    </div>
  </div>
</div>

<h2>Prescription</h2>
<table class="lines">
  <thead><tr><th></th><th>M&eacute;dicament et posologie</th><th style="text-align:center;">Quantit&eacute;</th></tr></thead>
  <tbody>
  <?php foreach ($lignes as $i => $l): ?>
    <tr>
      <td class="num"><?= $i + 1 ?></td>
      <td>
        <strong><?= e($l['libelle']) ?></strong>
        <?php if (!empty($l['posologie'])): ?><div class="poso"><?= e($l['posologie']) ?></div><?php endif; ?>
        <?php if ($l['quantite_delivree'] > 0): ?><div class="delivered">D&eacute;livr&eacute; : <?= (int)$l['quantite_delivree'] ?> / <?= (int)$l['quantite_prescrite'] ?></div><?php endif; ?>
      </td>
      <td class="qty"><?= (int)$l['quantite_prescrite'] ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>

<?php if (trim((string)$o['observations']) !== ''): ?>
<div class="obs"><strong>Observations :</strong> <?= e((string)$o['observations']) ?></div>
<?php endif; ?>

<div class="signature">
  <div class="sig-box">
    <div class="sig-title">Cachet et signature du prescripteur</div>
    <div class="sig-name"><?= e($o['prescripteur_nom'] ?: ($p['nom'] ?? '')) ?></div>
    <div class="sig-line">Date, cachet et signature</div>
  </div>
</div>

<div class="footer">
  <?= brand('nameHtml') ?> &mdash; <?= e($orgName) ?> | <?= brand('tagline') ?> | Document g&eacute;n&eacute;r&eacute; le <?= date('d/m/Y \a\\ H:i') ?>
</div>

<script>window.onload = function() { window.print(); };</script>
</body>
</html>
