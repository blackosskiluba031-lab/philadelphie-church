<?php
// communaute.php
// Le Mur Fraternel « Vivre Ensemble » — Style Church X

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/constants.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/db_helpers.php';

$pageTitle = 'Publications | Vivre Ensemble & Partages';
$isHeroPage = true;
$errors = [];

// Traitement POST : Commentaire, Like/Amen ou Nouvelle publication
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        $errors[] = "Session expirée ou requête invalide.";
    } else {
        $action = $_POST['action'] ?? '';

        // 1. Dépôt d'un commentaire
        if ($action === 'comment') {
            $pubId = (int) ($_POST['publication_id'] ?? 0);
            $auteurNom = trim($_POST['auteur_nom'] ?? 'Un fidèle');
            $commentaire = trim($_POST['commentaire'] ?? '');

            if ($pubId > 0 && !empty($commentaire)) {
                $stmt = db()->prepare("
                    INSERT INTO commentaires_communaute (publication_id, auteur_nom, commentaire, statut, created_at) 
                    VALUES (?, ?, ?, 'publie', NOW())
                ");
                $stmt->execute([$pubId, $auteurNom, $commentaire]);
                set_flash('success', "Votre encouragement a été publié !");
                header('Location: ' . BASE_URL . '/communaute.php#pub-' . $pubId);
                exit;
            }
        }

        // 2. Réaction Like / Amen
        if ($action === 'amen') {
            $pubId = (int) ($_POST['publication_id'] ?? 0);
            if ($pubId > 0) {
                db()->prepare("UPDATE publications_communaute SET likes_count = likes_count + 1 WHERE id = ?")->execute([$pubId]);
                header('Location: ' . BASE_URL . '/communaute.php#pub-' . $pubId);
                exit;
            }
        }

        // 3. Nouvelle publication sur le mur (public — TEXTE UNIQUEMENT)
        if ($action === 'publish') {
            $nom = trim($_POST['auteur_nom'] ?? 'Membre');
            $titre = trim($_POST['titre'] ?? '');
            $contenu = trim($_POST['contenu'] ?? '');
            $versetRef = trim($_POST['verset_reference'] ?? '');
            $versetTxt = trim($_POST['verset_texte'] ?? '');

            // Restriction serveur : seuls partage et temoignage sont autorisés pour le public
            $typeRaw = $_POST['type'] ?? 'partage';
            $type = in_array($typeRaw, ['partage', 'temoignage'], true) ? $typeRaw : 'partage';

            if (empty($titre)) {
                $errors[] = "Veuillez renseigner un titre pour votre message.";
            }
            if (empty($contenu)) {
                $errors[] = "Veuillez renseigner le contenu de votre message.";
            }
            if (mb_strlen($contenu) > 2000) {
                $errors[] = "Votre message ne peut dépasser 2 000 caractères.";
            }

            if (empty($errors)) {
                $stmt = db()->prepare("
                    INSERT INTO publications_communaute 
                    (auteur_nom, type, titre, contenu, verset_reference, verset_texte, media_url, statut, likes_count, created_at) 
                    VALUES (?, ?, ?, ?, ?, ?, NULL, 'publie', 0, NOW())
                ");
                $stmt->execute([
                    $nom,
                    $type,
                    $titre,
                    $contenu,
                    $versetRef ?: null,
                    $versetTxt ?: null,
                ]);

                set_flash('success', "🙌 Votre témoignage a été publié ! Gloire à Dieu !");
                header('Location: ' . BASE_URL . '/communaute.php');
                exit;
            }
        }
    }
}

// Filtre par type
$filtreType = $_GET['type'] ?? '';
$where = ["p.statut = 'publie'"];
$params = [];

if (!empty($filtreType)) {
    $where[] = "p.type = ?";
    $params[] = $filtreType;
}

$whereSql = implode(' AND ', $where);

// Publications avec compteur de commentaires
$stmtPubs = db()->prepare("
    SELECT p.*, COUNT(c.id) as nb_commentaires 
    FROM publications_communaute p 
    LEFT JOIN commentaires_communaute c ON p.id = c.publication_id AND c.statut = 'publie' 
    WHERE $whereSql 
    GROUP BY p.id 
    ORDER BY p.created_at DESC
");
$stmtPubs->execute($params);
$publications = $stmtPubs->fetchAll();

// Marquer les publications comme lues pour ce visiteur
mark_section_seen('publications');

include __DIR__ . '/templates/header.php';

// Hero cinématique Church X
echo render_church_hero(
    '🌟 Vivre Ensemble & Foi Partagée',
    'Publications de l’Assemblée',
    'Partagez vos actions de grâce, témoignages et découvrez les prestations de la chorale pour vous édifier mutuellement.',
    'https://images.unsplash.com/photo-1469571486292-0ba58a3f068b?auto=format&fit=crop&w=1920&q=80',
    [
        ['label' => '✍️ Partager un témoignage', 'href' => '#form-publier', 'class' => 'btn-church-white'],
        ['label' => 'Prestations chorale', 'href' => BASE_URL . '/communaute.php?type=prestation_chorale', 'class' => 'btn-church-outline']
    ]
);
?>

<div class="container" style="max-width: 900px; margin: 0 auto; padding: 2.5rem 1.25rem 5rem;">

    <?php $flash = get_flash(); if ($flash): ?>
        <div class="alert alert-<?= e($flash['type']) ?>" role="alert" style="margin-bottom: 1.5rem;">
            <span><?= e($flash['message']) ?></span>
            <button type="button" class="alert-close" aria-label="Fermer">&times;</button>
        </div>
    <?php endif; ?>

    <!-- Filtres en boutons Church X -->
    <div class="glass-card" style="margin-bottom: 2rem; padding: 1rem 1.25rem; border-radius: var(--radius-xs);">
        <div style="display: flex; gap: 8px; flex-wrap: wrap; justify-content: center;">
            <a href="<?= BASE_URL ?>/communaute.php"
               class="<?= empty($filtreType) ? 'btn-church-white' : 'btn-church-outline' ?>"
               style="padding: 7px 14px; font-size: 0.82rem;">
                🌟 Tout voir
            </a>
            <a href="<?= BASE_URL ?>/communaute.php?type=prestation_chorale"
               class="<?= $filtreType === 'prestation_chorale' ? 'btn-church-white' : 'btn-church-outline' ?>"
               style="padding: 7px 14px; font-size: 0.82rem;">
                🎤 Prestations Chorale
            </a>
            <a href="<?= BASE_URL ?>/communaute.php?type=exhortation"
               class="<?= $filtreType === 'exhortation' ? 'btn-church-white' : 'btn-church-outline' ?>"
               style="padding: 7px 14px; font-size: 0.82rem;">
                📖 Méditations &amp; Versets
            </a>
            <a href="<?= BASE_URL ?>/communaute.php?type=temoignage"
               class="<?= $filtreType === 'temoignage' ? 'btn-church-white' : 'btn-church-outline' ?>"
               style="padding: 7px 14px; font-size: 0.82rem;">
                ✨ Témoignages
            </a>
            <a href="<?= BASE_URL ?>/communaute.php?type=partage"
               class="<?= $filtreType === 'partage' ? 'btn-church-white' : 'btn-church-outline' ?>"
               style="padding: 7px 14px; font-size: 0.82rem;">
                💬 Partages fraternels
            </a>
        </div>
    </div>

    <!-- Fil des Publications -->
    <?php if (empty($publications)): ?>
        <div class="glass-card" style="text-align: center; padding: 3.5rem 1.5rem; border-radius: var(--radius-xs); margin-bottom: 3rem;">
            <div style="font-size: 2.75rem; margin-bottom: 1rem;">🕊️</div>
            <h3 style="font-size: 1.4rem; margin-bottom: 0.5rem;">Aucune publication pour le moment</h3>
            <p style="color: var(--text-muted); margin-bottom: 1.5rem;">
                Soyez le premier à partager un témoignage d'action de grâce ou un mot d'encouragement !
            </p>
            <a href="#form-publier" class="btn-church-white">Écrire le premier message</a>
        </div>
    <?php else: ?>
        <div style="display: flex; flex-direction: column; gap: 1.75rem; margin-bottom: 3.5rem;">
            <?php foreach ($publications as $pub): ?>
                <?php
                $stmtComm = db()->prepare("SELECT * FROM commentaires_communaute WHERE publication_id = ? AND statut = 'publie' ORDER BY created_at ASC");
                $stmtComm->execute([$pub['id']]);
                $commentaires = $stmtComm->fetchAll();

                $typeLabels = [
                    'prestation_chorale' => ['🎤 Prestation Chorale', 'background: rgba(139, 92, 246, 0.2); color: #A78BFA;'],
                    'exhortation'        => ['📖 Méditation',        'background: rgba(217, 119, 6, 0.2); color: var(--accent-amber);'],
                    'temoignage'         => ['✨ Témoignage',        'background: rgba(16, 185, 129, 0.2); color: #10B981;'],
                    'partage'            => ['💬 Partage',           'background: rgba(59, 130, 246, 0.2); color: #60A5FA;']
                ];
                $typeBadge = $typeLabels[$pub['type']] ?? ['💬 Partage', 'background: rgba(59, 130, 246, 0.2); color: #60A5FA;'];
                ?>

                <article class="glass-card" id="pub-<?= (int)$pub['id'] ?>"
                         style="padding: 1.75rem 1.5rem; border-radius: var(--radius-xs); border-left: 3px solid var(--accent-amber);">

                    <!-- En-tête auteur & badge -->
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 10px; margin-bottom: 1.15rem;">
                        <div style="display: flex; align-items: center; gap: 12px; min-width: 0;">
                            <div style="width: 42px; height: 42px; flex-shrink: 0; border-radius: var(--radius-xs); background: #FFFFFF; color: #111111; display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 1.1rem;">
                                <?= e(mb_strtoupper(mb_substr($pub['auteur_nom'], 0, 1))) ?>
                            </div>
                            <div style="min-width: 0;">
                                <strong style="font-size: 1rem; color: var(--text-main); display: block; word-break: break-word;">
                                    <?= e($pub['auteur_nom']) ?>
                                </strong>
                                <span style="font-size: 0.78rem; color: var(--text-subtle);">
                                    <?= format_date_fr($pub['created_at'], true) ?>
                                </span>
                            </div>
                        </div>

                        <span style="font-size: 0.75rem; font-weight: 700; padding: 4px 10px; border-radius: var(--radius-xs); white-space: nowrap; <?= $typeBadge[1] ?>">
                            <?= $typeBadge[0] ?>
                        </span>
                    </div>

                    <!-- Titre -->
                    <h3 style="font-size: 1.25rem; margin-bottom: 0.75rem; color: var(--text-main); line-height: 1.35;">
                        <?= e($pub['titre']) ?>
                    </h3>

                    <!-- Verset biblique optionnel -->
                    <?php if (!empty($pub['verset_reference'])): ?>
                        <blockquote style="font-style: italic; color: var(--accent-amber); margin-bottom: 1rem; border-left: 3px solid var(--accent-amber); padding: 10px 14px; background: rgba(217, 119, 6, 0.08); border-radius: 0 var(--radius-xs) var(--radius-xs) 0; font-size: 0.95rem;">
                            <?php if (!empty($pub['verset_texte'])): ?>
                                « <?= e($pub['verset_texte']) ?> »
                            <?php endif; ?>
                            <footer style="font-size: 0.82rem; font-weight: 700; font-style: normal; margin-top: 4px; color: var(--text-main);">
                                — <?= e($pub['verset_reference']) ?>
                            </footer>
                        </blockquote>
                    <?php endif; ?>

                    <!-- Image attachée -->
                    <?php if (!empty($pub['image_url'])): ?>
                        <div style="border-radius: var(--radius-xs); overflow: hidden; margin-bottom: 1.25rem; border: 1px solid var(--glass-border); background: #000; text-align: center;">
                            <img src="<?= e(BASE_URL . '/' . ltrim($pub['image_url'], '/')) ?>"
                                 alt="<?= e($pub['titre']) ?>"
                                 style="max-width: 100%; max-height: 440px; width: auto; height: auto; display: inline-block; object-fit: contain;"
                                 class="blur-up-image">
                        </div>
                    <?php endif; ?>

                    <!-- Contenu du message -->
                    <p style="color: var(--text-muted); font-size: 0.98rem; line-height: 1.65; margin-bottom: 1.25rem; word-break: break-word;">
                        <?= nl2br(e($pub['contenu'])) ?>
                    </p>

                    <!-- Vidéo locale ou YouTube -->
                    <?php
                    $hasFichierLocal = !empty($pub['fichier_local'] ?? null);
                    $hasMediaUrl = !empty($pub['media_url']);
                    ?>
                    <?php if ($hasFichierLocal): ?>
                        <div style="border-radius: var(--radius-xs); overflow: hidden; margin-bottom: 1.25rem; background: #000; border: 1px solid var(--glass-border);">
                            <video controls style="width: 100%; display: block; max-height: 360px;" preload="metadata">
                                <source src="<?= e(BASE_URL . '/' . ltrim($pub['fichier_local'], '/')) ?>">
                                Votre navigateur ne prend pas en charge la lecture vidéo.
                            </video>
                        </div>
                    <?php elseif ($hasMediaUrl): ?>
                        <?php $embedUrl = get_youtube_embed_url($pub['media_url']); ?>
                        <?php if ($embedUrl): ?>
                            <div style="position: relative; padding-bottom: 56.25%; height: 0; overflow: hidden; border-radius: var(--radius-xs); margin-bottom: 1.25rem; background: #000; border: 1px solid var(--glass-border);">
                                <iframe src="<?= e($embedUrl) ?>"
                                        title="<?= e($pub['titre']) ?>"
                                        style="position: absolute; top: 0; left: 0; width: 100%; height: 100%; border: 0;"
                                        allowfullscreen loading="lazy"></iframe>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>

                    <!-- Barre de réactions -->
                    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; border-top: 1px solid var(--glass-border); border-bottom: 1px solid var(--glass-border); padding: 10px 0; margin-bottom: 1rem;">
                        <form method="POST" action="<?= BASE_URL ?>/communaute.php" style="margin: 0;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="amen">
                            <input type="hidden" name="publication_id" value="<?= (int)$pub['id'] ?>">
                            <button type="submit" class="btn-church-outline" style="padding: 6px 14px; font-size: 0.84rem;">
                                🙏 Amen / Gloire à Dieu (<?= (int)$pub['likes_count'] ?>)
                            </button>
                        </form>
                        <span style="font-size: 0.84rem; color: var(--text-subtle);">
                            💬 <?= count($commentaires) ?> commentaire(s)
                        </span>
                    </div>

                    <!-- Liste des commentaires -->
                    <?php if (!empty($commentaires)): ?>
                        <div style="display: flex; flex-direction: column; gap: 10px; margin-bottom: 1rem; background: rgba(0, 0, 0, 0.25); padding: 1rem; border-radius: var(--radius-xs);">
                            <?php foreach ($commentaires as $com): ?>
                                <div style="border-bottom: 1px solid rgba(255, 255, 255, 0.06); padding-bottom: 8px;">
                                    <div style="display: flex; justify-content: space-between; flex-wrap: wrap; gap: 4px; margin-bottom: 3px;">
                                        <strong style="font-size: 0.85rem; color: var(--accent-amber);">
                                            <?= e($com['auteur_nom']) ?>
                                        </strong>
                                        <span style="font-size: 0.74rem; color: var(--text-subtle);">
                                            <?= format_date_fr($com['created_at'], true) ?>
                                        </span>
                                    </div>
                                    <p style="margin: 0; font-size: 0.88rem; color: var(--text-muted); word-break: break-word;">
                                        <?= e($com['commentaire']) ?>
                                    </p>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <!-- Formulaire d'ajout de commentaire (Responsive) -->
                    <form method="POST" action="<?= BASE_URL ?>/communaute.php"
                          style="display: flex; flex-wrap: wrap; gap: 8px; align-items: stretch;">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="comment">
                        <input type="hidden" name="publication_id" value="<?= (int)$pub['id'] ?>">

                        <input type="text" name="auteur_nom" placeholder="Votre nom..." required maxlength="100"
                               class="form-control"
                               style="flex: 1 1 130px; min-width: 120px; padding: 8px 12px; font-size: 0.85rem; background: var(--bg-surface); border: 1px solid var(--glass-border); border-radius: var(--radius-xs); color: var(--text-main);">

                        <input type="text" name="commentaire" placeholder="Écrire un encouragement, Amen..." required maxlength="500"
                               class="form-control"
                               style="flex: 2 1 200px; min-width: 160px; padding: 8px 12px; font-size: 0.85rem; background: var(--bg-surface); border: 1px solid var(--glass-border); border-radius: var(--radius-xs); color: var(--text-main);">

                        <button type="submit" class="btn-church-white" style="padding: 8px 18px; font-size: 0.85rem; flex: 0 0 auto;">
                            Envoyer
                        </button>
                    </form>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- Formulaire public (texte uniquement) -->
    <div id="form-publier" class="glass-card" style="padding: 2rem 1.5rem; border-radius: var(--radius-xs); border-top: 3px solid var(--accent-amber);">
        <span class="accent-dash"></span>
        <h2 style="font-size: 1.55rem; margin-bottom: 1rem;">
            ✍️ Partager un Témoignage ou un Message
        </h2>

        <div style="background: rgba(217, 119, 6, 0.08); border-left: 3px solid var(--accent-amber); padding: 1rem 1.25rem; border-radius: var(--radius-xs); margin-bottom: 1.75rem; font-size: 0.88rem; color: var(--text-muted); line-height: 1.55;">
            <strong style="color: var(--accent-amber);">📜 Règles de publication :</strong><br>
            Sur ce mur, chacun peut partager des <strong>témoignages</strong> et des <strong>messages fraternels en texte</strong>.<br>
            Les <em>prestations chorales, prédications vidéos et annonces</em> sont publiées par <strong>l'Équipe Média</strong>.<br>
            <small style="opacity: 0.8;">💡 Seul le texte est accepté dans le formulaire public.</small>
        </div>

        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger" style="margin-bottom: 1.5rem;">
                <ul style="margin: 0; padding-left: 20px;">
                    <?php foreach ($errors as $err): ?>
                        <li><?= e($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <form method="POST" action="<?= BASE_URL ?>/communaute.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="publish">

            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1rem; margin-bottom: 1rem;">
                <div class="form-group" style="margin-bottom: 0;">
                    <label for="auteur_nom" class="form-label" style="color: var(--text-main);">Votre Nom / Ministère *</label>
                    <input type="text" id="auteur_nom" name="auteur_nom" class="form-control" required maxlength="100"
                           placeholder="Ex : Frère David, Sœur Esther..."
                           style="background: var(--bg-surface); border: 1px solid var(--glass-border); border-radius: var(--radius-xs);">
                </div>

                <div class="form-group" style="margin-bottom: 0;">
                    <label for="type" class="form-label" style="color: var(--text-main);">Type de Partage *</label>
                    <select id="type" name="type" class="form-control"
                            style="background: var(--bg-surface); border: 1px solid var(--glass-border); border-radius: var(--radius-xs);">
                        <option value="partage">💬 Partage Fraternel</option>
                        <option value="temoignage">✨ Témoignage d'Action de Grâce</option>
                    </select>
                </div>
            </div>

            <div class="form-group">
                <label for="titre" class="form-label" style="color: var(--text-main);">Titre du Partage *</label>
                <input type="text" id="titre" name="titre" class="form-control" required maxlength="150"
                       placeholder="Ex : Dieu a restauré la santé de mon proche..."
                       style="background: var(--bg-surface); border: 1px solid var(--glass-border); border-radius: var(--radius-xs);">
            </div>

            <div class="form-group">
                <label for="contenu" class="form-label" style="color: var(--text-main);">Votre Message *</label>
                <textarea id="contenu" name="contenu" class="form-control" rows="5" required maxlength="2000"
                          placeholder="Écrivez pour fortifier vos frères et sœurs en Christ..."
                          style="background: var(--bg-surface); border: 1px solid var(--glass-border); border-radius: var(--radius-xs);"></textarea>
                <small style="color: var(--text-subtle); display: block; margin-top: 4px;">Texte uniquement (2 000 caractères max)</small>
            </div>

            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1rem; margin-bottom: 1.5rem;">
                <div class="form-group" style="margin-bottom: 0;">
                    <label for="verset_reference" class="form-label" style="color: var(--text-main);">Référence Biblique <small>(Optionnel)</small></label>
                    <input type="text" id="verset_reference" name="verset_reference" class="form-control" maxlength="80"
                           placeholder="Ex : Psaume 23:1"
                           style="background: var(--bg-surface); border: 1px solid var(--glass-border); border-radius: var(--radius-xs);">
                </div>

                <div class="form-group" style="margin-bottom: 0;">
                    <label for="verset_texte" class="form-label" style="color: var(--text-main);">Texte du Verset <small>(Optionnel)</small></label>
                    <input type="text" id="verset_texte" name="verset_texte" class="form-control" maxlength="400"
                           placeholder="Le Seigneur est mon berger..."
                           style="background: var(--bg-surface); border: 1px solid var(--glass-border); border-radius: var(--radius-xs);">
                </div>
            </div>

            <button type="submit" class="btn-church-white" style="width: 100%; padding: 13px; font-size: 0.98rem;">
                🌟 Publier mon message
            </button>
        </form>

        <p style="text-align: center; margin-top: 1.25rem; font-size: 0.85rem; color: var(--text-subtle);">
            Vous êtes de l'Équipe Média ?
            <a href="<?= ADMIN_URL ?>/communaute_publier.php" style="color: var(--accent-amber); font-weight: 600;">
                Espace de publication médias →
            </a>
        </p>
    </div>

</div>

<?php include __DIR__ . '/templates/footer.php'; ?>
