<?php
// templates/navbar.php
// Barre de navigation publique Church X (Blur 14px, badges nouveautés non lues, menu plein écran mobile)

$currentUri = $_SERVER['REQUEST_URI'] ?? '';
$isPage = function ($pattern) use ($currentUri) {
    return str_contains($currentUri, $pattern) ? 'active' : '';
};

$unread = function_exists('get_public_unread_counts') ? get_public_unread_counts() : [
    'annonces' => 0,
    'publications' => 0,
    'videos' => 0,
    'evenements' => 0,
    'pasteur' => 0,
    'has_live' => false,
    'total' => 0,
];
?>
<header class="church-header blur-nav">
    <div class="container church-navbar" style="padding: 0 1.25rem; max-width: 1280px; margin: 0 auto;">
        <!-- Logo & Titre de l'Église -->
        <a href="<?= BASE_URL ?>/" class="church-brand">
            <div class="church-logo-icon"
                style="background:#0E0E0E; color:#FFFFFF; border:1px solid rgba(255,255,255,0.2);">
                ⛪
            </div>
            <div style="display: flex; flex-direction: column;">
                <span class="church-brand-name" style="line-height: 1.1;">Philadelphie Church</span>
                <span
                    style="font-size: 0.68rem; font-weight: 700; color: #EF4444; letter-spacing: 0.08em; text-transform: uppercase;">CFCG
                    GARENGANZE</span>
            </div>
        </a>

        <!-- Menu Desktop -->
        <nav>
            <ul class="nav-desktop-menu">
                <li>
                    <a href="<?= BASE_URL ?>/"
                        class="nav-item-link <?= ($currentUri === '/' || str_ends_with($currentUri, 'index.php')) ? 'active' : '' ?>">
                        Accueil
                    </a>
                </li>
                <li>
                    <a href="<?= BASE_URL ?>/communaute.php" class="nav-item-link <?= $isPage('communaute') ?>">
                        Publications
                        <?php if ($unread['publications'] > 0): ?>
                            <span class="nav-unread-badge"
                                title="<?= $unread['publications'] ?> nouvelle(s) publication(s) non lue(s)">
                                <?= $unread['publications'] > 99 ? '99+' : $unread['publications'] ?>
                            </span>
                        <?php endif; ?>
                    </a>
                </li>
                <li>
                    <a href="<?= BASE_URL ?>/evenements.php" class="nav-item-link <?= $isPage('evenements') ?>">
                        Programme
                        <?php if ($unread['evenements'] > 0): ?>
                            <span class="nav-unread-badge" title="<?= $unread['evenements'] ?> nouvel(s) événement(s)">
                                <?= $unread['evenements'] > 99 ? '99+' : $unread['evenements'] ?>
                            </span>
                        <?php endif; ?>
                    </a>
                </li>
                <li>
                    <a href="<?= BASE_URL ?>/annonces.php" class="nav-item-link <?= $isPage('annonces') ?>">
                        Annonces
                        <?php if ($unread['annonces'] > 0): ?>
                            <span class="nav-unread-badge" title="<?= $unread['annonces'] ?> annonce(s) non lue(s)">
                                <?= $unread['annonces'] > 99 ? '99+' : $unread['annonces'] ?>
                            </span>
                        <?php endif; ?>
                    </a>
                </li>
                <li>
                    <a href="<?= BASE_URL ?>/videos.php" class="nav-item-link <?= $isPage('videos') ?>">
                        Médias &amp; Direct
                        <?php if ($unread['has_live']): ?>
                            <span class="nav-live-badge">LIVE</span>
                        <?php elseif ($unread['videos'] > 0): ?>
                            <span class="nav-unread-badge" title="<?= $unread['videos'] ?> nouveau(x) média(s)">
                                <?= $unread['videos'] > 99 ? '99+' : $unread['videos'] ?>
                            </span>
                        <?php endif; ?>
                    </a>
                </li>
                <li><a href="<?= BASE_URL ?>/priere.php" class="nav-item-link <?= $isPage('priere') ?>">Prières</a></li>
                <li><a href="<?= BASE_URL ?>/entraide.php" class="nav-item-link <?= $isPage('entraide') ?>">Entraide</a>
                </li>
                <li>
                    <a href="<?= BASE_URL ?>/pasteur.php" class="nav-item-link <?= $isPage('pasteur') ?>">
                        Au Pasteur
                        <?php if (!empty($unread['pasteur'])): ?>
                            <span class="nav-live-badge" title="<?= (int)$unread['pasteur'] ?> réponse(s) du Pasteur">
                                <?= (int)$unread['pasteur'] ?>
                            </span>
                        <?php endif; ?>
                    </a>
                </li>
                <li><a href="<?= BASE_URL ?>/don.php" class="nav-item-link <?= $isPage('don') ?>">Dons</a></li>
            </ul>
        </nav>

        <!-- Actions droite : Sélecteur thème 3 modes + Espace Staff + Hamburger -->
        <div class="nav-actions-group">
            <!-- Bascule 3 modes (Clair / Sombre / Auto) -->
            <div class="theme-mode-switch" title="Choisir le thème (Clair / Sombre / Auto)">
                <button type="button" class="theme-mode-btn" data-mode="light" title="Mode Clair">☀️</button>
                <button type="button" class="theme-mode-btn" data-mode="dark" title="Mode Sombre">🌙</button>
                <button type="button" class="theme-mode-btn" data-mode="auto" title="Automatique (Système)">⚙️</button>
            </div>

            <!-- Bouton Espace Staff / Pasteur / Déconnexion -->
            <?php if (function_exists('is_logged_in') && is_logged_in()): ?>
                <div style="display: flex; align-items: center; gap: 6px;">
                    <a href="<?= ADMIN_URL ?>/index.php" class="btn-staff-pill" title="Tableau de bord Staff connecté">
                        👑 <?= e(current_user()['username'] ?? 'Staff') ?>
                    </a>
                    <a href="<?= ADMIN_URL ?>/logout.php" class="btn-logout-pill" title="Se déconnecter de la session">
                        🚪
                    </a>
                </div>
            <?php else: ?>
                <a href="<?= ADMIN_URL ?>/login.php" class="btn-staff-pill" title="Connexion Pasteur & Équipe Média">
                    🔐 Staff
                </a>
            <?php endif; ?>

            <!-- Hamburger mobile (avec badge total des nouveautés non lues) -->
            <button type="button" class="hamburger-btn" aria-label="Menu de navigation" aria-expanded="false">
                <span class="hamburger-line"></span>
                <span class="hamburger-line"></span>
                <span class="hamburger-line"></span>
                <?php if ($unread['total'] > 0): ?>
                    <span class="hamburger-badge"><?= $unread['total'] > 99 ? '99+' : $unread['total'] ?></span>
                <?php endif; ?>
            </button>
        </div>
    </div>
</header>

<!-- Menu Latéral / Plein Écran Mobile (Toutes les options + Compteurs non lus) -->
<div class="mobile-fullscreen-menu" aria-hidden="true">
    <button type="button" class="mobile-menu-close" aria-label="Fermer le menu"
        style="position: absolute; top: 1.25rem; right: 1.5rem; background: none; border: none; color: var(--text-main); font-size: 2.2rem; cursor: pointer; line-height: 1;">&times;</button>

    <div style="margin-bottom: 1.25rem; padding-bottom: 0.75rem; border-bottom: 1px solid var(--glass-border);">
        <span
            style="font-size: 0.75rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.1em; color: var(--accent-amber);">
            Menu Philadelphie Church
        </span>
    </div>

    <ul class="mobile-nav-list">
        <li>
            <a href="<?= BASE_URL ?>/"
                class="mobile-nav-link <?= ($currentUri === '/' || str_ends_with($currentUri, 'index.php')) ? 'active' : '' ?>">
                <span>🏠 Accueil</span>
            </a>
        </li>
        <li>
            <a href="<?= BASE_URL ?>/annonces.php" class="mobile-nav-link <?= $isPage('annonces') ?>">
                <span>📢 Annonces</span>
                <?php if ($unread['annonces'] > 0): ?>
                    <span class="mobile-nav-badge">
                        <?= $unread['annonces'] ?> non lue<?= $unread['annonces'] > 1 ? 's' : '' ?>
                    </span>
                <?php endif; ?>
            </a>
        </li>
        <li>
            <a href="<?= BASE_URL ?>/communaute.php" class="mobile-nav-link <?= $isPage('communaute') ?>">
                <span>💬 Publications</span>
                <?php if ($unread['publications'] > 0): ?>
                    <span class="mobile-nav-badge">
                        <?= $unread['publications'] ?> nouvelle<?= $unread['publications'] > 1 ? 's' : '' ?>
                    </span>
                <?php endif; ?>
            </a>
        </li>
        <li>
            <a href="<?= BASE_URL ?>/videos.php" class="mobile-nav-link <?= $isPage('videos') ?>">
                <span>▶️ Médias &amp; Direct</span>
                <?php if ($unread['has_live']): ?>
                    <span class="mobile-nav-badge mobile-nav-badge-live">🔴 EN DIRECT</span>
                <?php elseif ($unread['videos'] > 0): ?>
                    <span class="mobile-nav-badge">
                        <?= $unread['videos'] ?> nouveau<?= $unread['videos'] > 1 ? 'x' : '' ?>
                    </span>
                <?php endif; ?>
            </a>
        </li>
        <li>
            <a href="<?= BASE_URL ?>/evenements.php" class="mobile-nav-link <?= $isPage('evenements') ?>">
                <span>📅 Programme des Cultes</span>
                <?php if ($unread['evenements'] > 0): ?>
                    <span class="mobile-nav-badge">
                        <?= $unread['evenements'] ?> nouveau<?= $unread['evenements'] > 1 ? 'x' : '' ?>
                    </span>
                <?php endif; ?>
            </a>
        </li>
        <li><a href="<?= BASE_URL ?>/priere.php" class="mobile-nav-link <?= $isPage('priere') ?>"><span>🙏 Demandes de
                    Prière</span></a></li>
        <li><a href="<?= BASE_URL ?>/entraide.php" class="mobile-nav-link <?= $isPage('entraide') ?>"><span>🤝 Entraide
                    &amp; Social</span></a></li>
        <li>
            <a href="<?= BASE_URL ?>/pasteur.php" class="mobile-nav-link <?= $isPage('pasteur') ?>">
                <span>✉️ Parler au Pasteur</span>
                <?php if (!empty($unread['pasteur'])): ?>
                    <span class="mobile-nav-badge mobile-nav-badge-live">
                        <?= (int)$unread['pasteur'] ?> réponse<?= (int)$unread['pasteur'] > 1 ? 's' : '' ?>
                    </span>
                <?php endif; ?>
            </a>
        </li>
        <li><a href="<?= BASE_URL ?>/don.php" class="mobile-nav-link <?= $isPage('don') ?>"><span>💛 Faire un
                    Don</span></a></li>

        <?php if (function_exists('is_logged_in') && is_logged_in()): ?>
            <li
                style="border-top: 1px solid var(--glass-border); padding-top: 1rem; margin-top: 0.5rem; display: flex; flex-direction: column; gap: 10px;">
                <a href="<?= ADMIN_URL ?>/index.php" class="mobile-nav-link" style="color: var(--accent-amber);">
                    <span>👑 Tableau de bord Staff (<?= e(current_user()['username'] ?? 'Connecté') ?>)</span>
                </a>
                <a href="<?= ADMIN_URL ?>/logout.php" class="mobile-nav-link" style="color: #EF4444; font-size: 1.15rem;">
                    <span>🚪 Se déconnecter</span>
                </a>
            </li>
        <?php else: ?>
            <li style="border-top: 1px solid var(--glass-border); padding-top: 1rem; margin-top: 0.5rem;">
                <a href="<?= ADMIN_URL ?>/login.php" class="mobile-nav-link" style="color: var(--accent-amber);">
                    <span>🔐 Espace Staff &amp; Pasteur</span>
                </a>
            </li>
        <?php endif; ?>
    </ul>

    <div style="margin-top: 1.75rem; padding-bottom: 2rem;">
        <a href="<?= BASE_URL ?>/evenements.php" class="btn-church-white" style="width: 100%; text-align: center;">
            Nous rejoindre au culte
        </a>
    </div>
</div>