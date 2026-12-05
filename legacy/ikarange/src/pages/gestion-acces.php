<?php
$user = requirePermission('acces');
require_once basePath('src/core/AccessControl.php');
$pageTitle = "Gestion des accès";
$activeTab = 'acces';

// Modules a profile can grant: the same list as the menu (accessModules()), without the super-admin-only ones.
$accesModules = [];
foreach (accessModules() as $moduleKey => $module) {
    if (!empty($module['super'])) continue;
    $accesModules[] = [
        'key' => $moduleKey,
        'icon' => $module['icon'],
        'label' => $module['label'] . (!empty($module['hint']) ? ' (' . $module['hint'] . ')' : ''),
        'short' => $module['label'],
    ];
}
$accesConfig = [
    'modules' => $accesModules,
    'me' => (int)$user['id'],
    'isAdmin' => isOrgAdmin(),
    'canGrantAdmin' => isOrgAdmin(),
    'permissions' => userPermissions(),
    'minPassword' => AccessControl::MIN_PASSWORD_LENGTH,
    'roles' => AccessControl::roleLabels(),
    'journalLimit' => AccessControl::JOURNAL_LIMIT,
];
require basePath('src/views/layout.php');
?>

<style>
  .acces-tab { background:none;border:none;padding:0.75rem 1.25rem;font-size:0.9rem;cursor:pointer;display:flex;align-items:center;gap:0.4rem;margin-bottom:-2px;border-bottom:2px solid transparent;color:#888; }
  .acces-tab.active { border-bottom-color:var(--primary);color:#1a3a3a;font-weight:600; }
  .acces-info { background:#f0f7ff;border:1px solid #d6e8fb;color:#1e4b7a;border-radius:10px;padding:0.75rem 1rem;font-size:0.82rem;margin-bottom:1.25rem;display:flex;gap:0.6rem;align-items:flex-start; }
  .acces-info i { font-size:1.15rem;line-height:1.2; }
  .acces-pill { display:inline-flex;align-items:center;gap:0.3rem;padding:0.2rem 0.65rem;border-radius:20px;font-size:0.72rem;font-weight:600;border:1px solid; }
  .acces-tag { display:inline-block;padding:0.15rem 0.5rem;background:#f0f0f0;border-radius:12px;font-size:0.68rem;color:#666;white-space:nowrap; }
  .acces-self { background:#ede7f6;color:#5e35b1;border-color:#d1c4e9; }
  .acces-grid { display:grid;grid-template-columns:repeat(2, 1fr);gap:1rem; }
  @media (max-width: 768px) { .acces-grid { grid-template-columns:1fr; } }
  .action-btn[disabled] { opacity:0.35;cursor:not-allowed; }
  .acces-journal td { vertical-align:top; }
  .acces-change { font-size:0.75rem;color:#555;line-height:1.45; }
  .acces-change b { font-weight:600;color:#333; }
  .badge-acces-create { background:#e6f9f1;color:#15803d; }
  .badge-acces-update { background:#e3f2fd;color:#1565c0; }
  .badge-acces-deactivate, .badge-acces-delete { background:#fce4ec;color:#c62828; }
  .badge-acces-reactivate { background:#fff3e0;color:#e65100; }
  .acces-module-row { display:flex;align-items:center;justify-content:space-between;padding:0.6rem 1rem;cursor:pointer;font-size:0.85rem; }
  .acces-module-row.locked { cursor:not-allowed;opacity:0.5; }
</style>

<div x-data="gestionAccesPage()" x-init="load()">

  <!-- Who manages access -->
  <div class="acces-info">
    <i class="bx bx-info-circle"></i>
    <div>
      <strong>Administrateur</strong> : acc&egrave;s &agrave; tous les modules et &agrave; la gestion des acc&egrave;s.
      <strong>Gestionnaire</strong> : uniquement les modules de son <em>profil d'acc&egrave;s</em> (onglet &laquo; Profils d'acc&egrave;s &raquo;).
      <template x-if="!cfg.isAdmin">
        <span>Vous pouvez g&eacute;rer les comptes et profils limit&eacute;s &agrave; vos propres modules&nbsp;; seul un administrateur
          cr&eacute;e un administrateur ou accorde &laquo; Gestion des acc&egrave;s &raquo;.</span>
      </template>
    </div>
  </div>

  <!-- Tabs -->
  <div style="display:flex;gap:0;margin-bottom:1.5rem;border-bottom:2px solid #e9ecef;flex-wrap:wrap;">
    <button type="button" class="acces-tab" :class="activeTab === 'users' && 'active'" @click="switchTab('users')">
      <i class="bx bx-group"></i> Utilisateurs
    </button>
    <button type="button" class="acces-tab" :class="activeTab === 'profiles' && 'active'" @click="switchTab('profiles')">
      <i class="bx bx-shield"></i> Profils d'acc&egrave;s
    </button>
    <button type="button" class="acces-tab" :class="activeTab === 'journal' && 'active'" @click="switchTab('journal')">
      <i class="bx bx-history"></i> Journal
    </button>
  </div>

  <!-- ════════════════════════════════════════════ -->
  <!--               UTILISATEURS TAB              -->
  <!-- ════════════════════════════════════════════ -->
  <template x-if="activeTab === 'users'">
    <div>
      <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:1rem;margin-bottom:1.25rem;">
        <div style="font-size:0.85rem;color:#666;">
          <span x-text="users.length"></span> utilisateur(s) enregistr&eacute;(s)
        </div>
        <button class="btn btn-primary" @click="openCreateUser()" style="display:flex;align-items:center;gap:0.4rem;">
          <i class="bx bx-plus"></i> Nouvel utilisateur
        </button>
      </div>

      <template x-if="!loading && users.length === 0">
        <div class="ik-card">
          <div class="empty-state">
            <i class="bx bx-user"></i>
            <p>Aucun utilisateur trouv&eacute;</p>
          </div>
        </div>
      </template>

      <div style="display:flex;flex-direction:column;gap:0.75rem;">
        <template x-for="u in users" :key="u.id">
          <div class="ik-card" style="padding:1rem 1.25rem;">
            <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:1rem;">
              <div style="display:flex;align-items:flex-start;gap:1rem;flex:1;min-width:0;">
                <div style="width:44px;height:44px;border-radius:50%;background:#e3f2fd;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
                  <i class="bx" :class="u.role === 'administrateur' ? 'bx-crown' : 'bx-user'" style="font-size:1.2rem;color:#1565c0;"></i>
                </div>

                <div style="min-width:0;flex:1;">
                  <div style="display:flex;align-items:center;gap:0.5rem;flex-wrap:wrap;margin-bottom:0.2rem;">
                    <span style="font-weight:600;color:#333;font-size:0.95rem;" x-text="u.full_name || u.login"></span>
                    <span class="badge-status" :class="u.is_active == 1 ? 'badge-actif' : 'badge-inactif'" x-text="u.is_active == 1 ? 'Actif' : 'Inactif'"></span>
                    <template x-if="u.is_self"><span class="acces-pill acces-self">Vous</span></template>
                  </div>

                  <div style="font-size:0.8rem;color:#888;margin-bottom:0.1rem;">
                    Login : <span x-text="u.login"></span>
                  </div>
                  <template x-if="u.email">
                    <div style="font-size:0.8rem;color:#888;margin-bottom:0.4rem;" x-text="u.email"></div>
                  </template>

                  <div style="display:flex;align-items:center;gap:0.5rem;flex-wrap:wrap;margin-bottom:0.5rem;">
                    <span class="acces-pill" :style="roleBadgeStyle(u.role)">
                      <span style="width:8px;height:8px;border-radius:50%;border:1.5px solid currentColor;display:inline-block;"></span>
                      <span x-text="u.role === 'administrateur' ? 'Administrateur — tous les modules' : (u.legacy_role ? 'Rôle hérité : ' + roleLabel(u.role) : roleLabel(u.role))"></span>
                    </span>
                    <template x-if="u.role !== 'administrateur'">
                      <span class="acces-pill" :style="profileBadgeStyle(u.profile_name)">
                        <i class="bx bx-shield"></i>
                        <span x-text="u.profile_name ? (u.profile_name + (u.profile_active === 0 ? ' (désactivé)' : '')) : 'Aucun profil : tableau de bord seulement'"></span>
                      </span>
                    </template>
                  </div>

                  <div style="display:flex;flex-wrap:wrap;gap:0.3rem;" x-show="u.role !== 'administrateur' && u.profile_permissions && u.profile_permissions.length > 0">
                    <template x-for="perm in (u.profile_permissions || []).slice(0, 5)" :key="perm">
                      <span class="acces-tag" x-text="permissionLabel(perm)"></span>
                    </template>
                    <template x-if="(u.profile_permissions || []).length > 5">
                      <span class="acces-tag" style="color:#888;" x-text="'+' + ((u.profile_permissions || []).length - 5) + ' autres'"></span>
                    </template>
                  </div>
                </div>
              </div>

              <div style="display:flex;gap:0.25rem;flex-shrink:0;">
                <button class="action-btn edit" :title="u.can_manage ? 'Modifier' : 'Seul un administrateur peut modifier ce compte'"
                        :disabled="!u.can_manage" @click="u.can_manage && openEditUser(u)">
                  <i class="bx bx-pencil"></i>
                </button>
                <button class="action-btn delete" :title="u.is_self ? 'Vous ne pouvez pas supprimer votre propre compte' : (u.can_delete ? 'Supprimer' : 'Seul un administrateur peut supprimer ce compte')"
                        :disabled="!u.can_delete" @click="u.can_delete && removeUser(u)">
                  <i class="bx bx-trash"></i>
                </button>
              </div>
            </div>
          </div>
        </template>
      </div>
    </div>
  </template>

  <!-- ════════════════════════════════════════════ -->
  <!--             PROFILS D'ACCES TAB             -->
  <!-- ════════════════════════════════════════════ -->
  <template x-if="activeTab === 'profiles'">
    <div>
      <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:1rem;margin-bottom:1.25rem;">
        <div style="font-size:0.85rem;color:#666;">
          <span x-text="profiles.length"></span> profil(s) configur&eacute;(s)
        </div>
        <button class="btn btn-primary" @click="openCreateProfile()" style="display:flex;align-items:center;gap:0.4rem;">
          <i class="bx bx-plus"></i> Nouveau profil
        </button>
      </div>

      <template x-if="!loading && profiles.length === 0">
        <div class="ik-card">
          <div class="empty-state">
            <i class="bx bx-shield"></i>
            <p>Aucun profil d'acc&egrave;s trouv&eacute;</p>
          </div>
        </div>
      </template>

      <div class="acces-grid">
        <template x-for="p in profiles" :key="p.id">
          <div class="ik-card" style="padding:1.25rem;">
            <div style="display:flex;align-items:flex-start;justify-content:space-between;margin-bottom:0.3rem;gap:0.5rem;">
              <div style="display:flex;align-items:center;gap:0.5rem;flex-wrap:wrap;">
                <span style="font-weight:700;font-size:1rem;color:#1a3a3a;" x-text="p.name"></span>
                <template x-if="p.is_active != 1"><span class="badge-status badge-inactif">Inactif</span></template>
              </div>
              <div style="display:flex;gap:0.25rem;flex-shrink:0;">
                <button class="action-btn edit" :title="p.can_manage ? 'Modifier' : 'Seul un administrateur peut modifier ce profil'"
                        :disabled="!p.can_manage" @click="p.can_manage && openEditProfile(p)">
                  <i class="bx bx-pencil"></i>
                </button>
                <button class="action-btn delete" :title="p.can_manage ? 'Supprimer' : 'Seul un administrateur peut supprimer ce profil'"
                        :disabled="!p.can_manage" @click="p.can_manage && removeProfile(p)">
                  <i class="bx bx-trash"></i>
                </button>
              </div>
            </div>

            <div style="font-size:0.8rem;color:#888;margin-bottom:0.5rem;" x-text="p.description || 'Aucune description'"></div>

            <div style="font-size:0.75rem;color:#666;margin-bottom:0.75rem;">
              <span x-text="(p.user_count || 0) + ' utilisateur(s)'"></span> &mdash;
              <span x-text="(p.permissions || []).length + ' module(s)'"></span>
            </div>

            <div style="display:flex;flex-wrap:wrap;gap:0.35rem;">
              <template x-for="page in availablePages" :key="page.key">
                <span style="display:inline-flex;align-items:center;gap:0.25rem;padding:0.15rem 0.5rem;border-radius:12px;font-size:0.68rem;font-weight:500;white-space:nowrap;"
                      :style="(p.permissions || []).includes(page.key) ? 'background:#e6f9f1;color:#15803d;' : 'background:#f5f5f5;color:#bbb;'">
                  <span style="width:6px;height:6px;border-radius:50%;display:inline-block;"
                        :style="(p.permissions || []).includes(page.key) ? 'background:#15803d;' : 'background:#ccc;'"></span>
                  <span x-text="page.short"></span>
                </span>
              </template>
            </div>
          </div>
        </template>
      </div>
    </div>
  </template>

  <!-- ════════════════════════════════════════════ -->
  <!--                  JOURNAL TAB                -->
  <!-- ════════════════════════════════════════════ -->
  <template x-if="activeTab === 'journal'">
    <div>
      <div style="font-size:0.85rem;color:#666;margin-bottom:1rem;">
        Derni&egrave;res modifications des comptes et des profils (<span x-text="cfg.journalLimit"></span> au plus).
      </div>
      <template x-if="!loading && journal.length === 0">
        <div class="ik-card">
          <div class="empty-state">
            <i class="bx bx-history"></i>
            <p>Aucune modification enregistr&eacute;e</p>
          </div>
        </div>
      </template>
      <template x-if="journal.length > 0">
        <div class="ik-card" style="padding:0;overflow-x:auto;">
          <table class="ik-table acces-journal">
            <thead>
              <tr><th>Date</th><th>Auteur</th><th>Action</th><th>Compte / profil</th><th>Modifications</th></tr>
            </thead>
            <tbody>
              <template x-for="j in journal" :key="j.id">
                <tr>
                  <td style="white-space:nowrap;" x-text="fmtDateTime(j.created_at)"></td>
                  <td x-text="j.actor"></td>
                  <td><span class="badge-status" :class="'badge-acces-' + j.action" x-text="actionLabel(j.action)"></span></td>
                  <td>
                    <div class="row-name" x-text="j.target || ('#' + j.target_id)"></div>
                    <div class="row-sub" x-text="j.target_type === 'profile' ? 'Profil d\'accès' : 'Utilisateur'"></div>
                  </td>
                  <td>
                    <template x-for="(line, idx) in changeLines(j)" :key="idx">
                      <div class="acces-change"><b x-text="line.label"></b> <span x-text="line.text"></span></div>
                    </template>
                    <template x-if="j.note"><div class="acces-change" style="color:#888;" x-text="j.note"></div></template>
                  </td>
                </tr>
              </template>
            </tbody>
          </table>
        </div>
      </template>
    </div>
  </template>

  <!-- ════════════════════════════════════════════ -->
  <!--          MODAL: UTILISATEUR                 -->
  <!-- ════════════════════════════════════════════ -->
  <div x-show="showUserModal" x-cloak class="ik-modal-overlay"
       @click.self="confirmCloseModal('showUserModal', $data)">

    <div class="ik-modal" @click.stop>
      <div class="ik-modal-header">
        <h3 x-text="editingUser ? 'Modifier l\'utilisateur' : 'Nouvel utilisateur'"></h3>
        <button class="close-btn" @click="showUserModal = false"><i class="bx bx-x"></i></button>
      </div>

      <form @submit.prevent="saveUser()">
        <div class="ik-modal-body">

          <div class="mb-3">
            <label class="form-label">Nom complet *</label>
            <input type="text" class="form-control" x-model="userForm.full_name" maxlength="255" required>
          </div>

          <div class="row g-3 mb-3">
            <div class="col-md-6">
              <label class="form-label">Identifiant (login) *</label>
              <input type="text" class="form-control" x-model="userForm.login" maxlength="100" autocomplete="off" required>
            </div>
            <div class="col-md-6">
              <label class="form-label" x-text="editingUser ? 'Nouveau mot de passe' : 'Mot de passe *'"></label>
              <div style="position:relative;">
                <input :type="showPassword ? 'text' : 'password'" class="form-control" x-model="userForm.password" autocomplete="new-password"
                       :required="!editingUser" :minlength="cfg.minPassword"
                       :placeholder="editingUser ? 'Laisser vide pour ne pas changer' : ''" style="padding-right:2.5rem;">
                <button type="button" @click="showPassword = !showPassword"
                        style="position:absolute;right:0.5rem;top:50%;transform:translateY(-50%);background:none;border:none;color:#888;cursor:pointer;padding:0.25rem;">
                  <i class="bx" :class="showPassword ? 'bx-hide' : 'bx-show'"></i>
                </button>
              </div>
              <div style="display:flex;justify-content:space-between;align-items:center;margin-top:0.25rem;">
                <small class="text-muted" x-text="cfg.minPassword + ' caractères minimum'"></small>
                <button type="button" class="btn btn-link btn-sm p-0" @click="generatePassword()">G&eacute;n&eacute;rer</button>
              </div>
            </div>
          </div>

          <div class="mb-3">
            <label class="form-label">Email</label>
            <input type="email" class="form-control" x-model="userForm.email" maxlength="255">
          </div>

          <div class="mb-3">
            <label class="form-label">T&eacute;l&eacute;phone</label>
            <input type="text" class="form-control" x-model="userForm.phone" maxlength="50">
          </div>

          <div class="mb-3">
            <label class="form-label">R&ocirc;le *</label>
            <select class="form-select" x-model="userForm.role" :disabled="editingSelf">
              <template x-if="userForm.legacyRole">
                <option :value="userForm.originalRole" x-text="roleLabel(userForm.originalRole) + ' (ancien rôle)'"></option>
              </template>
              <option value="gestionnaire">Gestionnaire</option>
              <option value="administrateur" :disabled="!cfg.canGrantAdmin">Administrateur</option>
            </select>
            <small class="text-muted" x-show="editingSelf">Vous ne pouvez pas modifier votre propre r&ocirc;le.</small>
            <small class="text-muted" x-show="!editingSelf && !cfg.canGrantAdmin">Seul un administrateur peut attribuer le r&ocirc;le Administrateur.</small>
          </div>

          <div class="mb-3" x-show="userForm.role === 'administrateur'">
            <div style="background:#e6f9f1;color:#15803d;border-radius:8px;padding:0.6rem 0.85rem;font-size:0.82rem;">
              <i class="bx bx-check-shield"></i> Acc&egrave;s &agrave; tous les modules, y compris la gestion des acc&egrave;s (aucun profil n&eacute;cessaire).
            </div>
          </div>

          <div class="mb-3" x-show="userForm.role !== 'administrateur'">
            <label class="form-label">Profil d'acc&egrave;s</label>
            <select class="form-select" x-model="userForm.profile_id" :disabled="editingSelf && !cfg.isAdmin">
              <option value="">-- Aucun profil : tableau de bord seulement --</option>
              <template x-for="p in profiles" :key="p.id">
                <option :value="String(p.id)" :disabled="!p.can_assign && String(p.id) !== String(userForm.originalProfileId)"
                        x-text="p.name + (p.is_active != 1 ? ' (désactivé)' : (!p.can_manage ? ' (réservé aux administrateurs)' : ''))"></option>
              </template>
            </select>
            <small class="text-muted" x-show="editingSelf && !cfg.isAdmin">Vous ne pouvez pas modifier votre propre profil.</small>
          </div>

          <div class="mb-3">
            <label class="form-label">Notes</label>
            <textarea class="form-control" x-model="userForm.notes" rows="2"></textarea>
          </div>

          <div class="mb-3">
            <div class="form-check form-switch">
              <input class="form-check-input" type="checkbox" role="switch" id="toggleUserActif"
                     :checked="userForm.is_active == 1" :disabled="editingSelf"
                     @change="userForm.is_active = $event.target.checked ? 1 : 0">
              <label class="form-check-label" for="toggleUserActif">Compte actif</label>
            </div>
            <small class="text-muted" x-show="editingSelf">Vous ne pouvez pas d&eacute;sactiver votre propre compte.</small>
          </div>

        </div>

        <div class="ik-modal-footer">
          <button type="button" class="btn btn-light" @click="showUserModal = false">Annuler</button>
          <button type="submit" class="btn btn-primary" :disabled="saving">
            <span x-show="!saving" x-text="editingUser ? 'Mettre à jour' : 'Créer'"></span>
            <span x-show="saving"><i class="bx bx-loader-alt bx-spin"></i></span>
          </button>
        </div>
      </form>
    </div>
  </div>

  <!-- ════════════════════════════════════════════ -->
  <!--          MODAL: PROFIL D'ACCES              -->
  <!-- ════════════════════════════════════════════ -->
  <div x-show="showProfileModal" x-cloak class="ik-modal-overlay"
       @click.self="confirmCloseModal('showProfileModal', $data)">

    <div class="ik-modal" style="max-width:620px;" @click.stop>
      <div class="ik-modal-header">
        <h3 x-text="editingProfile ? 'Modifier le profil' : 'Nouveau profil d\'accès'"></h3>
        <button class="close-btn" @click="showProfileModal = false"><i class="bx bx-x"></i></button>
      </div>

      <form @submit.prevent="saveProfile()">
        <div class="ik-modal-body">

          <div class="mb-3">
            <label class="form-label">Nom du profil *</label>
            <input type="text" class="form-control" x-model="profileForm.name" maxlength="255" required>
          </div>

          <div class="mb-3">
            <label class="form-label">Description</label>
            <textarea class="form-control" x-model="profileForm.description" rows="2"
                      placeholder="Description du profil..."></textarea>
          </div>

          <div class="mb-3">
            <label class="form-label">Modules accessibles</label>

            <div style="display:flex;gap:0.5rem;margin-bottom:0.75rem;">
              <button type="button" class="btn btn-sm btn-outline-secondary" @click="selectAllPermissions()">
                Tout s&eacute;lectionner
              </button>
              <button type="button" class="btn btn-sm btn-outline-secondary" @click="deselectAllPermissions()">
                Tout d&eacute;s&eacute;lectionner
              </button>
            </div>

            <div style="display:flex;flex-direction:column;gap:0;border:1px solid #e0e0e0;border-radius:8px;overflow:hidden;">
              <template x-for="(page, idx) in availablePages" :key="page.key">
                <div class="acces-module-row" :class="!canGrant(page.key) && 'locked'"
                     :style="idx > 0 ? 'border-top:1px solid #f0f0f0;' : ''"
                     :title="canGrant(page.key) ? '' : (page.key === 'acces' ? 'Réservé aux administrateurs' : 'Vous n\'avez pas accès à ce module')"
                     @click="togglePermission(page.key)">
                  <label style="display:flex;align-items:center;gap:0.6rem;cursor:inherit;margin:0;">
                    <input type="checkbox" :value="page.key"
                           :checked="profileForm.permissions.includes(page.key)" :disabled="!canGrant(page.key)"
                           @click.stop="togglePermission(page.key)"
                           style="accent-color:var(--primary);width:16px;height:16px;">
                    <i :class="page.icon" style="color:#888;"></i>
                    <span x-text="page.label" style="color:#333;"></span>
                  </label>
                  <span :style="'width:20px;height:20px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;' + (profileForm.permissions.includes(page.key) ? 'background:#e6f9f1;color:#15803d;' : 'background:#fce4ec;color:#c62828;')">
                    <i class="bx" :class="profileForm.permissions.includes(page.key) ? 'bx-check' : 'bx-x'" style="font-size:0.85rem;"></i>
                  </span>
                </div>
              </template>
            </div>

            <div style="font-size:0.78rem;color:var(--primary);margin-top:0.5rem;font-weight:500;">
              <span x-text="profileForm.permissions.length"></span> module(s) s&eacute;lectionn&eacute;(s)
            </div>
          </div>

          <div class="mb-3">
            <div class="form-check form-switch">
              <input class="form-check-input" type="checkbox" role="switch" id="toggleProfileActif"
                     :checked="profileForm.is_active == 1"
                     @change="profileForm.is_active = $event.target.checked ? 1 : 0">
              <label class="form-check-label" for="toggleProfileActif">Profil actif</label>
            </div>
            <small class="text-muted">Un profil d&eacute;sactiv&eacute; ne donne plus acc&egrave;s &agrave; aucun module.</small>
          </div>

        </div>

        <div class="ik-modal-footer">
          <button type="button" class="btn btn-light" @click="showProfileModal = false">Annuler</button>
          <button type="submit" class="btn btn-primary" :disabled="saving">
            <span x-show="!saving" x-text="editingProfile ? 'Mettre à jour' : 'Créer'"></span>
            <span x-show="saving"><i class="bx bx-loader-alt bx-spin"></i></span>
          </button>
        </div>
      </form>
    </div>
  </div>

</div>

<script>
const ACCES_CONFIG = <?= json_encode($accesConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;

function gestionAccesPage() {
  return {
    cfg: ACCES_CONFIG,
    loading: true,
    activeTab: 'users',
    users: [],
    profiles: [],
    journal: [],
    saving: false,
    showPassword: false,

    // User modal
    showUserModal: false,
    editingUser: false,
    editingSelf: false,
    editUserId: null,
    userForm: {
      full_name: '', login: '', password: '', email: '', phone: '',
      role: 'gestionnaire', originalRole: 'gestionnaire', legacyRole: false,
      profile_id: '', originalProfileId: '', notes: '', is_active: 1,
    },

    // Profile modal
    showProfileModal: false,
    editingProfile: false,
    editProfileId: null,
    profileForm: { name: '', description: '', permissions: [], is_active: 1 },

    // Modules a profile can grant (same list as the menu, server side: accessModules())
    availablePages: ACCES_CONFIG.modules,
    permissionLabels: null,

    init() {
      this.permissionLabels = {};
      this.availablePages.forEach(p => { this.permissionLabels[p.key] = p.short; });
    },

    switchTab(tab) {
      this.activeTab = tab;
      this.load();
    },

    async load() {
      this.loading = true;
      try {
        if (this.activeTab === 'journal') {
          const res = await api('/api/acces/journal');
          this.journal = res.data || [];
        } else {
          const profRes = await api('/api/acces/profiles');
          this.profiles = profRes.data || [];
          if (this.activeTab === 'users') {
            const userRes = await api('/api/acces/users');
            this.users = userRes.data || [];
          }
        }
      } catch (e) {
        toast(e.error || 'Erreur chargement des données', 'error');
      }
      this.loading = false;
    },

    // ── Permission helpers ──
    permissionLabel(key) {
      if (!this.permissionLabels) this.init();
      return this.permissionLabels[key] || key;
    },

    canGrant(key) {
      if (this.cfg.isAdmin) return true;
      return key !== 'acces' && this.cfg.permissions.includes(key);
    },

    togglePermission(key) {
      if (!this.canGrant(key)) return;
      const idx = this.profileForm.permissions.indexOf(key);
      if (idx === -1) this.profileForm.permissions.push(key);
      else this.profileForm.permissions.splice(idx, 1);
    },

    selectAllPermissions() {
      this.profileForm.permissions = this.availablePages.map(p => p.key).filter(k => this.canGrant(k));
    },

    deselectAllPermissions() {
      this.profileForm.permissions = [];
    },

    // ── Labels ──
    roleLabel(role) {
      return this.cfg.roles[role] || role;
    },

    roleBadgeStyle(role) {
      if (role === 'administrateur') return 'background:#e6f9f1;color:#15803d;border-color:#c3e6cb;';
      if (role === 'gestionnaire') return 'background:#e3f2fd;color:#1565c0;border-color:#b8daff;';
      return 'background:#f5f5f5;color:#777;border-color:#ddd;';
    },

    profileBadgeStyle(name) {
      if (!name) return 'background:#f0f0f0;color:#666;border-color:#ddd;';
      const n = (name || '').toLowerCase();
      if (n.includes('admin'))       return 'background:#e6f9f1;color:#15803d;border-color:#c3e6cb;';
      if (n.includes('consult'))     return 'background:#fff3e0;color:#e65100;border-color:#ffcc80;';
      return 'background:#e3f2fd;color:#1565c0;border-color:#b8daff;';
    },

    actionLabel(action) {
      return { create: 'Création', update: 'Modification', deactivate: 'Désactivation', reactivate: 'Réactivation', delete: 'Suppression' }[action] || action;
    },

    fmtDateTime(value) {
      if (!value) return '';
      const d = new Date(String(value).replace(' ', 'T'));
      if (isNaN(d)) return value;
      return d.toLocaleDateString('fr-FR') + ' ' + d.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });
    },

    // One line per changed field of a journal entry (never a password value: the server only records "changed").
    changeLines(entry) {
      const labels = { full_name: 'Nom', login: 'Identifiant', email: 'E-mail', phone: 'Téléphone', role: 'Rôle', profile: 'Profil',
        is_active: 'Actif', notes: 'Notes', password: 'Mot de passe', name: 'Nom du profil', description: 'Description', permissions: 'Modules' };
      const show = (field, v) => {
        if (v === null || v === undefined || v === '') return '—';
        if (field === 'role') return this.roleLabel(v);
        if (field === 'is_active') return String(v) === '1' ? 'oui' : 'non';
        return String(v);
      };
      const lines = [];
      for (const [field, change] of Object.entries(entry.fields || {})) {
        const label = (labels[field] || field) + ' :';
        if (change && change.changed) {
          lines.push({ label, text: 'modifié' });
        } else if (field === 'permissions' && change) {
          const parts = [];
          if ((change.added || []).length) parts.push('+ ' + change.added.map(k => this.permissionLabel(k)).join(', '));
          if ((change.removed || []).length) parts.push('− ' + change.removed.map(k => this.permissionLabel(k)).join(', '));
          lines.push({ label, text: parts.join(' ; ') });
        } else if (change) {
          if (entry.action === 'create') lines.push({ label, text: show(field, change.to) });
          else if (entry.action === 'delete') lines.push({ label, text: show(field, change.from) });
          else lines.push({ label, text: show(field, change.from) + ' → ' + show(field, change.to) });
        }
      }
      return lines;
    },

    // ── User CRUD ──
    resetUserForm() {
      this.userForm = {
        full_name: '', login: '', password: '', email: '', phone: '',
        role: 'gestionnaire', originalRole: 'gestionnaire', legacyRole: false,
        profile_id: '', originalProfileId: '', notes: '', is_active: 1,
      };
      this.showPassword = false;
    },

    openCreateUser() {
      this.editingUser = false;
      this.editingSelf = false;
      this.editUserId = null;
      this.resetUserForm();
      this.showUserModal = true;
    },

    openEditUser(u) {
      this.editingUser = true;
      this.editingSelf = !!u.is_self;
      this.editUserId = u.id;
      this.userForm = {
        full_name: u.full_name || '',
        login: u.login || '',
        password: '',
        email: u.email || '',
        phone: u.phone || '',
        role: u.role || 'gestionnaire',
        originalRole: u.role || 'gestionnaire',
        legacyRole: !!u.legacy_role,
        profile_id: u.profile_id ? String(u.profile_id) : '',
        originalProfileId: u.profile_id ? String(u.profile_id) : '',
        notes: u.notes || '',
        is_active: parseInt(u.is_active) === 0 ? 0 : 1,
      };
      this.showPassword = false;
      this.showUserModal = true;
    },

    generatePassword() {
      const alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
      const bytes = new Uint32Array(16);
      crypto.getRandomValues(bytes);
      this.userForm.password = Array.from(bytes, b => alphabet[b % alphabet.length]).join('');
      this.showPassword = true;
    },

    async saveUser() {
      if (!this.userForm.full_name.trim()) { toast('Le nom complet est obligatoire', 'error'); return; }
      if (!this.userForm.login.trim()) { toast("L'identifiant est obligatoire", 'error'); return; }
      if (!this.editingUser && !this.userForm.password) { toast('Le mot de passe est obligatoire', 'error'); return; }
      if (this.userForm.password && this.userForm.password.length < this.cfg.minPassword) {
        toast('Le mot de passe doit contenir au moins ' + this.cfg.minPassword + ' caractères', 'error');
        return;
      }

      this.saving = true;
      try {
        const f = this.userForm;
        const body = {
          full_name: f.full_name, login: f.login, email: f.email, phone: f.phone, role: f.role,
          profile_id: f.role === 'administrateur' ? f.originalProfileId : f.profile_id,
          notes: f.notes, is_active: f.is_active,
        };
        if (f.password) body.password = f.password;

        if (this.editingUser) {
          await api('/api/acces/users/' + this.editUserId, { method: 'POST', body });
          toast('Utilisateur mis à jour');
        } else {
          await api('/api/acces/users', { method: 'POST', body });
          toast('Utilisateur créé');
        }
        this.showUserModal = false;
        this.load();
      } catch (e) {
        toast(e.error || "Erreur lors de l'enregistrement", 'error');
      }
      this.saving = false;
    },

    async removeUser(u) {
      if (!window.confirm('Supprimer l\'utilisateur « ' + (u.full_name || u.login) + ' » ?')) return;
      try {
        const res = await api('/api/acces/users/' + u.id, { method: 'DELETE' });
        toast(res.deactivated ? res.message : 'Utilisateur supprimé', res.deactivated ? 'info' : 'success');
        this.load();
      } catch (e) {
        toast(e.error || 'Erreur lors de la suppression', 'error');
      }
    },

    // ── Profile CRUD ──
    resetProfileForm() {
      this.profileForm = { name: '', description: '', permissions: [], is_active: 1 };
    },

    openCreateProfile() {
      this.editingProfile = false;
      this.editProfileId = null;
      this.resetProfileForm();
      this.showProfileModal = true;
    },

    openEditProfile(p) {
      this.editingProfile = true;
      this.editProfileId = p.id;
      this.profileForm = {
        name: p.name || '',
        description: p.description || '',
        permissions: Array.isArray(p.permissions) ? [...p.permissions] : [],
        is_active: parseInt(p.is_active) === 0 ? 0 : 1,
      };
      this.showProfileModal = true;
    },

    async saveProfile() {
      if (!this.profileForm.name.trim()) { toast('Le nom du profil est obligatoire', 'error'); return; }
      this.saving = true;
      try {
        if (this.editingProfile) {
          await api('/api/acces/profiles/' + this.editProfileId, { method: 'POST', body: this.profileForm });
          toast('Profil mis à jour');
        } else {
          await api('/api/acces/profiles', { method: 'POST', body: this.profileForm });
          toast('Profil créé');
        }
        this.showProfileModal = false;
        this.load();
      } catch (e) {
        toast(e.error || "Erreur lors de l'enregistrement", 'error');
      }
      this.saving = false;
    },

    async removeProfile(p) {
      if (!window.confirm('Supprimer le profil « ' + p.name + ' » ?')) return;
      try {
        await api('/api/acces/profiles/' + p.id, { method: 'DELETE' });
        toast('Profil supprimé');
        this.load();
      } catch (e) {
        toast(e.error || 'Erreur lors de la suppression', 'error');
      }
    },
  };
}
</script>

<?php require basePath('src/views/layout-bottom.php'); ?>
