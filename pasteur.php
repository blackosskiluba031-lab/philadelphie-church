<?php
// pasteur.php
// Chat Confidentiel avec le Pasteur (Interface 2 panneaux + Suivi des réponses & Code d'accès)

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/constants.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/db_helpers.php';
require_once __DIR__ . '/includes/pasteur_chat.php';

ensure_pasteur_chat_tables();
$visitorToken = get_or_create_visitor_chat_token();

$pageTitle = 'Parler au Pasteur | Chat Confidentiel';
$isHeroPage = true;
$church = get_church_info();
$whatsappPasteur = !empty($church['whatsapp']) ? preg_replace('/[^0-9]/', '', $church['whatsapp']) : '243901247908';
$errors = [];

/**
 * Ajoute un ID de conversation au cookie de secours eglise_pasteur_ids
 */
function remember_visitor_conv_id(int $convId): void {
    $raw = trim((string)($_COOKIE['eglise_pasteur_ids'] ?? ''));
    $ids = array_filter(array_map('intval', $raw ? explode(',', $raw) : []));
    if (!in_array($convId, $ids, true)) {
        $ids[] = $convId;
    }
    $val = implode(',', array_slice($ids, -20));
    $_COOKIE['eglise_pasteur_ids'] = $val;
    if (!headers_sent()) {
        $isHttps = defined('BASE_URL') && str_starts_with(BASE_URL, 'https://');
        setcookie('eglise_pasteur_ids', $val, [
            'expires'  => time() + 60 * 60 * 24 * 180,
            'path'     => '/',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        $errors[] = "Requête invalide ou session expirée.";
    } else {
        $formAction = $_POST['form_action'] ?? 'new_chat';

        // 1. Retrouver une conversation via Code d'accès (ex: PH-4829) + optionnel téléphone
        if ($formAction === 'lookup_chat') {
            $codeInput = strtoupper(trim($_POST['access_code'] ?? ''));
            if ($codeInput === '') {
                $errors[] = "Veuillez saisir votre code d'échange (ex : PH-4829).";
            } else {
                $stmtFind = db()->prepare("SELECT id FROM messages_pasteur WHERE UPPER(access_code) = ? LIMIT 1");
                $stmtFind->execute([$codeInput]);
                $foundId = (int)$stmtFind->fetchColumn();
                if ($foundId > 0) {
                    remember_visitor_conv_id($foundId);
                    set_flash('success', "Conversation retrouvée !");
                    header('Location: ' . BASE_URL . '/pasteur.php?conv=' . $foundId . '#chat-pasteur');
                    exit;
                } else {
                    $errors[] = "Aucune conversation trouvée avec le code « {$codeInput} ».";
                }
            }
        }

        // 2. Créer une nouvelle conversation
        if ($formAction === 'new_chat') {
            $nom = trim($_POST['nom_expediteur'] ?? '');
            $telephone = trim($_POST['telephone'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $sujet = trim($_POST['sujet'] ?? '');
            $message = trim($_POST['message'] ?? '');
            $canal = $_POST['canal_prefere'] ?? 'app';

            if (empty($sujet)) {
                $errors[] = "Veuillez indiquer le sujet de votre message.";
            }
            if (empty($message)) {
                $errors[] = "Veuillez rédiger votre message pour le Pasteur.";
            }

            if (empty($errors)) {
                try {
                    $accessCode = 'PH-' . random_int(1000, 9999);
                    $stmt = db()->prepare("
                        INSERT INTO messages_pasteur 
                        (nom_expediteur, telephone, email, sujet, message, canal_prefere, statut, chat_token, access_code, unread_for_user, unread_for_pastor, last_message_at, created_at) 
                        VALUES (?, ?, ?, ?, ?, ?, 'non_lu', ?, ?, 0, 1, NOW(), NOW())
                    ");
                    $stmt->execute([
                        $nom ?: 'Fidèle Confidentiel',
                        $telephone ?: null,
                        $email ?: null,
                        $sujet,
                        $message,
                        $canal,
                        $visitorToken,
                        $accessCode
                    ]);
                    $newId = (int)db()->lastInsertId();
                    remember_visitor_conv_id($newId);

                    if ($canal === 'whatsapp' && !empty($whatsappPasteur)) {
                        $waText = urlencode("Bonjour Pasteur,\n\nObjet : {$sujet}\n\n{$message}\n\n— " . ($nom ?: 'Un fidèle'));
                        header("Location: https://wa.me/{$whatsappPasteur}?text={$waText}");
                        exit;
                    }

                    set_flash('success', "Message envoyé ! Votre code privé de suivi est {$accessCode}. Vous serez alerté(e) dès que le Pasteur répond.");
                    header('Location: ' . BASE_URL . '/pasteur.php?conv=' . $newId . '#chat-pasteur');
                    exit;
                } catch (Exception $e) {
                    $errors[] = "Erreur lors de l'envoi : " . $e->getMessage();
                }
            }
        }
    }
}

// Chargement des conversations appartenant à ce visiteur (token ou cookie IDs)
$extraIdsRaw = trim((string)($_COOKIE['eglise_pasteur_ids'] ?? ''));
$extraIds = array_filter(array_map('intval', $extraIdsRaw ? explode(',', $extraIdsRaw) : []));

if (!empty($extraIds)) {
    $ph = implode(',', array_fill(0, count($extraIds), '?'));
    $stmtMyConvs = db()->prepare("
        SELECT m.*,
               COALESCE(m.last_message_at, m.date_reponse, m.created_at) AS sort_date,
               (SELECT r.message FROM messages_pasteur_replies r WHERE r.conversation_id = m.id ORDER BY r.created_at DESC, r.id DESC LIMIT 1) AS last_reply_text
        FROM messages_pasteur m
        WHERE m.chat_token = ? OR m.id IN ($ph)
        ORDER BY sort_date DESC, m.id DESC
    ");
    $stmtMyConvs->execute(array_merge([$visitorToken], $extraIds));
} else {
    $stmtMyConvs = db()->prepare("
        SELECT m.*,
               COALESCE(m.last_message_at, m.date_reponse, m.created_at) AS sort_date,
               (SELECT r.message FROM messages_pasteur_replies r WHERE r.conversation_id = m.id ORDER BY r.created_at DESC, r.id DESC LIMIT 1) AS last_reply_text
        FROM messages_pasteur m
        WHERE m.chat_token = ?
        ORDER BY sort_date DESC, m.id DESC
    ");
    $stmtMyConvs->execute([$visitorToken]);
}
$myConversations = $stmtMyConvs->fetchAll();

$activeConvId = isset($_GET['conv']) ? (int)$_GET['conv'] : (!empty($myConversations) ? (int)$myConversations[0]['id'] : 0);
$activeConv = null;
foreach ($myConversations as $mc) {
    if ((int)$mc['id'] === $activeConvId) {
        $activeConv = $mc;
        break;
    }
}

$activeMessages = [];
if ($activeConv) {
    // Marquer les réponses du Pasteur comme lues dès que le visiteur ouvre la discussion
    db()->prepare("UPDATE messages_pasteur SET unread_for_user = 0 WHERE id = ?")->execute([$activeConv['id']]);
    $activeMessages = get_pasteur_chat_messages((int)$activeConv['id']);
}

include __DIR__ . '/templates/header.php';

echo render_church_hero(
    '💬 Accompagnement Pastoral',
    'Au Pasteur • Chat Confidentiel',
    'Échangez en privé avec le Pasteur. Recevez une alerte par SMS et dans l’application dès qu’il vous répond.',
    'https://images.unsplash.com/photo-1544717305-2782549b5136?auto=format&fit=crop&w=1920&q=80',
    [
        ['label' => '💬 Ouvrir le Chat', 'href' => '#chat-pasteur', 'class' => 'btn-church-white'],
        ['label' => 'WhatsApp direct', 'href' => "https://wa.me/{$whatsappPasteur}", 'class' => 'btn-church-outline']
    ]
);
?>
<link rel="stylesheet" href="<?= ASSETS_URL ?>/css/pasteur-chat.css?v=<?= APP_VERSION ?>">

<div id="chat-pasteur" class="container" style="max-width: 1120px; margin: 0 auto; padding: 2.5rem 1.25rem 5rem;">

    <?php $flash = get_flash(); if ($flash): ?>
        <div class="alert alert-<?= e($flash['type']) ?>" role="alert" style="margin-bottom: 1.5rem;">
            <span><?= e($flash['message']) ?></span>
            <button type="button" class="alert-close" aria-label="Fermer">&times;</button>
        </div>
    <?php endif; ?>

    <?php if (!empty($errors)): ?>
        <div class="alert alert-danger" style="margin-bottom: 1.5rem;">
            <ul style="margin: 0; padding-left: 20px;">
                <?php foreach ($errors as $err): ?>
                    <li><?= e($err) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <!-- Barre rapide : Retrouver un échange via code ou démarrer un nouveau -->
    <div class="glass-card" style="padding: 1rem 1.35rem; margin-bottom: 1.5rem; border-radius: 14px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px;">
        <form method="POST" action="<?= BASE_URL ?>/pasteur.php#chat-pasteur" style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
            <?= csrf_field() ?>
            <input type="hidden" name="form_action" value="lookup_chat">
            <span style="font-size: 0.85rem; color: var(--text-muted); font-weight: 600;">🔑 Déjà écrit ? Code de suivi :</span>
            <input type="text" name="access_code" placeholder="Ex : PH-4829" required
                   class="form-control" style="width: 135px; padding: 7px 12px; font-size: 0.84rem; text-transform: uppercase;">
            <button type="submit" class="btn-church-outline" style="padding: 7px 14px; font-size: 0.82rem;">Retrouver</button>
        </form>

        <button type="button" class="btn-church-white" style="padding: 8px 18px; font-size: 0.85rem;"
                onclick="document.getElementById('new-chat-panel').style.display='block'; document.getElementById('new-chat-panel').scrollIntoView({behavior:'smooth'});">
            ✍️ Nouvelle discussion
        </button>
    </div>

    <?php if (!empty($myConversations)): ?>
        <?php $mobileMode = isset($_GET['conv']) ? 'mode-chat' : 'mode-list'; ?>
        <div class="pchat-shell <?= $mobileMode ?>" id="pchat-shell" style="margin-bottom: 2.5rem;">
            <!-- PANNEAU GAUCHE : MES DISCUSSIONS -->
            <aside class="pchat-sidebar">
                <div class="pchat-sidebar-top">
                    <div class="pchat-greet-row">
                        <div>
                            <span class="pchat-greet-sub">Mes échanges</span>
                            <h3 class="pchat-greet-title">Pasteur</h3>
                        </div>
                        <button type="button" class="pchat-icon-circle" title="Nouvelle discussion"
                                onclick="document.getElementById('new-chat-panel').style.display='block'; document.getElementById('new-chat-panel').scrollIntoView({behavior:'smooth'});">
                            ✍️
                        </button>
                    </div>
                </div>

                <div class="pchat-thread-list">
                    <?php foreach ($myConversations as $mc): ?>
                        <?php
                            $mcid = (int)$mc['id'];
                            $isAct = ($activeConv && (int)$activeConv['id'] === $mcid);
                            $unreadUser = ((int)$mc['unread_for_user'] > 0 && !$isAct) ? (int)$mc['unread_for_user'] : 0;
                            $preview = $mc['last_reply_text'] ?: $mc['message'];
                            $timeTxt = date('d/m H:i', strtotime($mc['sort_date']));
                        ?>
                        <a href="<?= BASE_URL ?>/pasteur.php?conv=<?= $mcid ?>#chat-pasteur"
                           class="pchat-thread-item <?= $isAct ? 'active' : '' ?>">
                            <div class="pchat-avatar">
                                ✞
                                <span class="pchat-online-dot"></span>
                            </div>
                            <div class="pchat-thread-body">
                                <div class="pchat-thread-name"><?= e($mc['sujet']) ?></div>
                                <div class="pchat-thread-preview"><?= e(truncate_text($preview, 40)) ?></div>
                            </div>
                            <div class="pchat-thread-meta">
                                <span class="pchat-thread-time"><?= $timeTxt ?></span>
                                <?php if ($unreadUser > 0): ?>
                                    <span class="pchat-unread-pill"><?= $unreadUser ?></span>
                                <?php endif; ?>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>

                <button type="button" class="pchat-fab-new" title="Nouveau message au Pasteur"
                        onclick="document.getElementById('new-chat-panel').style.display='block'; document.getElementById('new-chat-panel').scrollIntoView({behavior:'smooth'});">
                    +
                </button>
            </aside>

            <!-- PANNEAU DROIT : CHAT ACTIF AVEC LE PASTEUR -->
            <section class="pchat-main">
                <?php if ($activeConv): ?>
                    <header class="pchat-chat-header">
                        <div class="pchat-chat-user">
                            <button type="button" class="pchat-back-btn" onclick="document.getElementById('pchat-shell').classList.replace('mode-chat','mode-list')">←</button>
                            <div class="pchat-avatar" style="background: rgba(255,255,255,0.22);">
                                ✞
                                <span class="pchat-online-dot"></span>
                            </div>
                            <div style="min-width: 0;">
                                <div style="font-weight: 700; font-size: 1rem;">Pasteur • Philadelphie Church</div>
                                <div style="font-size: 0.76rem; color: rgba(255,255,255,0.85);">
                                    <?= e($activeConv['sujet']) ?> • Code : <strong><?= e($activeConv['access_code'] ?? '') ?></strong>
                                </div>
                            </div>
                        </div>

                        <div class="pchat-chat-actions">
                            <a href="https://wa.me/<?= $whatsappPasteur ?>" target="_blank" class="pchat-header-btn" title="WhatsApp Pasteur" style="color: #16A34A;">💬</a>
                        </div>
                    </header>

                    <div class="pchat-messages" id="pchat-messages">
                        <?php foreach ($activeMessages as $msg): ?>
                            <?php $isOut = ($msg['sender_type'] === 'fidele'); ?>
                            <div class="pchat-msg-row <?= $isOut ? 'out' : 'in' ?>">
                                <div class="pchat-bubble"><?= nl2br(e($msg['message'])) ?></div>
                                <span class="pchat-msg-time">
                                    <?= $isOut ? 'Vous' : 'Pasteur' ?> • <?= e($msg['time_label']) ?>
                                </span>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <div class="pchat-composer-wrap">
                        <form id="pchat-user-send-form" class="pchat-composer">
                            <div class="pchat-input-pill">
                                <textarea id="pchat-user-input" rows="1" required placeholder="Répondre au Pasteur..."></textarea>
                            </div>
                            <button type="submit" class="pchat-send-btn" title="Envoyer">➤</button>
                        </form>
                        <div class="pchat-sms-note">
                            🔑 Conservez votre code <strong><?= e($activeConv['access_code'] ?? '') ?></strong> pour retrouver ce chat depuis n'importe quel téléphone.
                        </div>
                    </div>
                <?php endif; ?>
            </section>
        </div>
    <?php endif; ?>

    <!-- Formulaire Nouvelle Discussion (affiché d'emblée si aucune discussion en cours, sinon pliable) -->
    <div id="new-chat-panel" class="glass-card"
         style="padding: 2.25rem 1.75rem; border-radius: 20px; <?= !empty($myConversations) ? 'display: none;' : '' ?>">
        <span class="accent-dash"></span>
        <h2 style="font-size: 1.55rem; margin-bottom: 0.4rem;">✍️ Démarrer un Échange Confidentiel avec le Pasteur</h2>
        <p style="color: var(--text-muted); font-size: 0.92rem; margin-bottom: 1.75rem;">
            Indiquez votre numéro de téléphone pour recevoir automatiquement une <strong>alerte par SMS</strong> dès que le Pasteur répond à votre message.
        </p>

        <form method="POST" action="<?= BASE_URL ?>/pasteur.php">
            <?= csrf_field() ?>
            <input type="hidden" name="form_action" value="new_chat">

            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 1rem; margin-bottom: 1rem;">
                <div class="form-group">
                    <label class="form-label" style="color: var(--text-main);">Votre Nom / Prénom <small style="color: var(--text-muted);">(Optionnel)</small></label>
                    <input type="text" name="nom_expediteur" class="form-control" placeholder="Ex : Frère Jeph, Sœur Sarah..."
                           style="background: var(--bg-surface); border: 1px solid var(--glass-border); border-radius: var(--radius-xs);">
                </div>

                <div class="form-group">
                    <label class="form-label" style="color: var(--text-main);">Téléphone (pour recevoir l'alerte SMS) *</label>
                    <input type="tel" name="telephone" class="form-control" placeholder="Ex : 0990945558"
                           style="background: var(--bg-surface); border: 1px solid var(--glass-border); border-radius: var(--radius-xs);">
                </div>
            </div>

            <div class="form-group" style="margin-bottom: 1rem;">
                <label class="form-label" style="color: var(--text-main);">Objet / Motif de l'échange *</label>
                <input type="text" name="sujet" class="form-control" required
                       placeholder="Ex : Demande de conseil, entretien spirituel, prière..."
                       style="background: var(--bg-surface); border: 1px solid var(--glass-border); border-radius: var(--radius-xs);">
            </div>

            <div class="form-group" style="margin-bottom: 1.25rem;">
                <label class="form-label" style="color: var(--text-main);">Votre Message au Pasteur *</label>
                <textarea name="message" class="form-control" rows="4" required
                          placeholder="Écrivez librement ce que vous avez sur le cœur..."
                          style="background: var(--bg-surface); border: 1px solid var(--glass-border); border-radius: var(--radius-xs);"></textarea>
            </div>

            <div class="form-group" style="margin-bottom: 1.5rem;">
                <label class="form-label" style="color: var(--text-main);">Comment souhaitez-vous échanger ?</label>
                <div style="display: flex; gap: 18px; flex-wrap: wrap; margin-top: 6px;">
                    <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; color: var(--text-main);">
                        <input type="radio" name="canal_prefere" value="app" checked style="accent-color: #5B4FE9;">
                        <span>💬 Chat privé dans l'application (avec alerte SMS)</span>
                    </label>
                    <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; color: var(--text-main);">
                        <input type="radio" name="canal_prefere" value="whatsapp" style="accent-color: #25D366;">
                        <span>🟢 Ouvrir directement sur WhatsApp</span>
                    </label>
                </div>
            </div>

            <button type="submit" class="btn-church-white" style="width: 100%; padding: 13px; font-size: 0.98rem;">
                Envoyer et ouvrir la discussion
            </button>
        </form>
    </div>

</div>

<?php if ($activeConv): ?>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const msgBox = document.getElementById('pchat-messages');
    const form = document.getElementById('pchat-user-send-form');
    const input = document.getElementById('pchat-user-input');
    const activeId = <?= (int)$activeConv['id'] ?>;
    const csrfToken = <?= json_encode(csrf_token()) ?>;

    if (msgBox) msgBox.scrollTop = msgBox.scrollHeight;

    function escapeHtml(str) {
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    function renderMessages(messages) {
        if (!msgBox) return;
        const atBottom = (msgBox.scrollHeight - msgBox.scrollTop - msgBox.clientHeight) < 80;
        msgBox.innerHTML = messages.map(m => {
            const isOut = m.sender_type === 'fidele';
            const who = isOut ? 'Vous' : 'Pasteur';
            const body = escapeHtml(m.message).replace(/\n/g, '<br>');
            return `<div class="pchat-msg-row ${isOut ? 'out' : 'in'}">
                <div class="pchat-bubble">${body}</div>
                <span class="pchat-msg-time">${who} • ${escapeHtml(m.time_label)}</span>
            </div>`;
        }).join('');
        if (atBottom) msgBox.scrollTop = msgBox.scrollHeight;
    }

    if (form && input && activeId > 0) {
        input.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                form.requestSubmit();
            }
        });

        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            const text = input.value.trim();
            if (!text) return;

            const btn = form.querySelector('.pchat-send-btn');
            btn.disabled = true;
            input.value = '';

            try {
                const body = new URLSearchParams({
                    mode: 'user',
                    action: 'send',
                    conversation_id: String(activeId),
                    message: text,
                    csrf_token: csrfToken
                });
                const res = await fetch('<?= BASE_URL ?>/api/pasteur_chat.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: body.toString()
                });
                const data = await res.json();
                if (data.success && data.messages) {
                    renderMessages(data.messages);
                    msgBox.scrollTop = msgBox.scrollHeight;
                }
            } catch (err) {
                console.error(err);
            } finally {
                btn.disabled = false;
                input.focus();
            }
        });

        setInterval(async () => {
            try {
                const res = await fetch(`<?= BASE_URL ?>/api/pasteur_chat.php?mode=user&action=messages&conversation_id=${activeId}`);
                const data = await res.json();
                if (data.success && data.messages) {
                    renderMessages(data.messages);
                }
            } catch (err) {}
        }, 5000);
    }
});
</script>
<?php endif; ?>

<?php include __DIR__ . '/templates/footer.php'; ?>
