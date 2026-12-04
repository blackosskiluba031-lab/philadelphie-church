<?php
// admin/pasteur_messages.php
// Boîte de réception confidentielle du Pasteur — Interface Chat Moderne (Style 2 panneaux)

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_helpers.php';
require_once __DIR__ . '/../includes/pasteur_chat.php';

// Réservé au Pasteur (Responsable) et au Développeur
require_role([ROLE_RESPONSABLE, ROLE_DEVELOPPEUR]);

ensure_pasteur_chat_tables();

$adminHeaderTitle = 'Boîte Pastorale Confidentielle';
$pageTitle = 'Chat Pastoral';

// Traitement POST fallback (suppression ou réponse classique sans JS)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        set_flash('danger', 'Requête invalide.');
    } else {
        $msgId = (int)($_POST['msg_id'] ?? 0);
        $action = $_POST['post_action'] ?? '';

        if ($action === 'repondre' && $msgId > 0) {
            $reponse = trim($_POST['reponse_pasteur'] ?? '');
            if ($reponse !== '') {
                $res = append_pasteur_chat_message($msgId, 'pasteur', $reponse);
                log_admin_action(current_user()['id'], 'Réponse chat pastorale', ['id' => $msgId, 'sms_notified' => $res['sms_notified'] ?? false]);
                $smsTxt = !empty($res['sms_notified']) ? " (Alerte SMS envoyée au fidèle !)" : "";
                set_flash('success', "Votre réponse a été envoyée{$smsTxt}");
            }
            header('Location: ' . ADMIN_URL . '/pasteur_messages.php?conv=' . $msgId);
            exit;
        } elseif ($action === 'delete' && $msgId > 0) {
            db()->prepare("DELETE FROM messages_pasteur_replies WHERE conversation_id = ?")->execute([$msgId]);
            db()->prepare("DELETE FROM messages_pasteur WHERE id = ?")->execute([$msgId]);
            log_admin_action(current_user()['id'], 'Suppression message pastorale', ['id' => $msgId]);
            set_flash('success', "Conversation supprimée.");
            header('Location: ' . ADMIN_URL . '/pasteur_messages.php');
            exit;
        }
    }
    header('Location: ' . ADMIN_URL . '/pasteur_messages.php');
    exit;
}

// Liste des conversations triées par dernier message
$conversations = db()->query("
    SELECT m.*,
           COALESCE(m.last_message_at, m.date_reponse, m.created_at) AS sort_date,
           (SELECT r.message FROM messages_pasteur_replies r WHERE r.conversation_id = m.id ORDER BY r.created_at DESC, r.id DESC LIMIT 1) AS last_reply_text
    FROM messages_pasteur m
    ORDER BY (m.unread_for_pastor > 0) DESC, sort_date DESC, m.id DESC
")->fetchAll();

$activeConvId = isset($_GET['conv']) ? (int)$_GET['conv'] : (!empty($conversations) ? (int)$conversations[0]['id'] : 0);
$activeConv = null;
foreach ($conversations as $c) {
    if ((int)$c['id'] === $activeConvId) {
        $activeConv = $c;
        break;
    }
}

$activeMessages = [];
if ($activeConv) {
    // Marque cette conversation comme lue par le Pasteur
    db()->prepare("UPDATE messages_pasteur SET unread_for_pastor = 0, statut = CASE WHEN statut = 'non_lu' THEN 'en_cours' ELSE statut END WHERE id = ?")->execute([$activeConv['id']]);
    $activeMessages = get_pasteur_chat_messages((int)$activeConv['id']);
}

$nbNonLusTotal = (int)db()->query("SELECT COUNT(*) FROM messages_pasteur WHERE unread_for_pastor > 0 OR statut = 'non_lu'")->fetchColumn();
$smsEnabled = get_sms_config()['enabled'];

include __DIR__ . '/../templates/admin_header.php';
?>
<link rel="stylesheet" href="<?= ASSETS_URL ?>/css/pasteur-chat.css?v=<?= APP_VERSION ?>">

<div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 1.25rem;">
    <div>
        <h2 style="font-size: 1.45rem; margin-bottom: 2px;">💬 Messagerie Pastorale Directe</h2>
        <p style="color: var(--text-secondary); margin: 0; font-size: 0.88rem;">
            Échangez en direct avec les fidèles — alerte automatique par SMS &amp; badge dans l'application dès que vous répondez
        </p>
    </div>
    <div style="display: flex; gap: 8px; align-items: center;">
        <?php if ($smsEnabled): ?>
            <span class="badge badge-success" style="font-size: 0.78rem; padding: 5px 12px;">📲 Alerte SMS auto active</span>
        <?php endif; ?>
        <?php if ($nbNonLusTotal > 0): ?>
            <span class="badge badge-warning" style="font-size: 0.8rem; padding: 5px 12px;">
                🔔 <?= $nbNonLusTotal ?> non lu(s)
            </span>
        <?php endif; ?>
    </div>
</div>

<?php if (empty($conversations)): ?>
    <div class="card" style="text-align: center; padding: 3.5rem;">
        <div style="font-size: 3rem; margin-bottom: 1rem;">📬</div>
        <h3>Aucun message pour le Pasteur</h3>
        <p style="color: var(--text-secondary); margin-top: 0.5rem;">
            La boîte pastorale est actuellement vide.
        </p>
    </div>
<?php else: ?>
    <?php $mobileInitialMode = isset($_GET['conv']) ? 'mode-chat' : 'mode-list'; ?>
    <div class="pchat-shell <?= $mobileInitialMode ?>" id="pchat-shell">
        <!-- PANNEAU GAUCHE : LISTE BLANCHE -->
        <aside class="pchat-sidebar">
            <div class="pchat-sidebar-top">
                <div class="pchat-greet-row">
                    <div>
                        <span class="pchat-greet-sub">Bonjour,</span>
                        <h3 class="pchat-greet-title">Pasteur</h3>
                    </div>
                    <a href="<?= ADMIN_URL ?>/pasteur_messages.php" class="pchat-icon-circle" title="Actualiser">🔄</a>
                </div>

                <input type="text" id="pchat-search" class="pchat-search-input" placeholder="🔍 Rechercher un fidèle ou sujet...">

                <div class="pchat-tabs">
                    <button type="button" class="pchat-tab-btn active" data-filter="all">Tous</button>
                    <button type="button" class="pchat-tab-btn" data-filter="unread">Non lus</button>
                    <button type="button" class="pchat-tab-btn" data-filter="replied">Répondus</button>
                </div>
            </div>

            <div class="pchat-thread-list" id="pchat-thread-list">
                <?php foreach ($conversations as $c): ?>
                    <?php
                        $cid = (int)$c['id'];
                        $isActive = ($activeConv && (int)$activeConv['id'] === $cid);
                        $unreadCount = ((int)$c['unread_for_pastor'] > 0 && !$isActive) ? (int)$c['unread_for_pastor'] : 0;
                        $nom = $c['nom_expediteur'] ?: 'Fidèle Confidentiel';
                        $preview = $c['last_reply_text'] ?: $c['message'];
                        $isReplied = ($c['statut'] === 'repondu');
                        $timeTxt = date('d/m H:i', strtotime($c['sort_date']));
                    ?>
                    <a href="<?= ADMIN_URL ?>/pasteur_messages.php?conv=<?= $cid ?>"
                       class="pchat-thread-item <?= $isActive ? 'active' : '' ?>"
                       data-name="<?= e(mb_strtolower($nom . ' ' . $c['sujet'])) ?>"
                       data-status="<?= $unreadCount > 0 ? 'unread' : ($isReplied ? 'replied' : 'other') ?>">
                        <div class="pchat-avatar">
                            <?= e(mb_strtoupper(mb_substr($nom, 0, 1))) ?>
                            <?php if ($unreadCount > 0): ?><span class="pchat-online-dot"></span><?php endif; ?>
                        </div>
                        <div class="pchat-thread-body">
                            <div class="pchat-thread-name"><?= e($nom) ?></div>
                            <div class="pchat-thread-preview"><?= e(truncate_text($c['sujet'] . ' • ' . $preview, 42)) ?></div>
                        </div>
                        <div class="pchat-thread-meta">
                            <span class="pchat-thread-time"><?= $timeTxt ?></span>
                            <?php if ($unreadCount > 0): ?>
                                <span class="pchat-unread-pill"><?= $unreadCount ?></span>
                            <?php endif; ?>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>
        </aside>

        <!-- PANNEAU DROIT : CONVERSATION BLEU-VIOLET -->
        <section class="pchat-main">
            <?php if ($activeConv): ?>
                <?php
                    $activeNom = $activeConv['nom_expediteur'] ?: 'Fidèle Confidentiel';
                    $telClean = !empty($activeConv['telephone']) ? preg_replace('/[^0-9]/', '', $activeConv['telephone']) : '';
                    $waText = urlencode("Bonjour {$activeNom}, c'est le Pasteur à la suite de votre message : {$activeConv['sujet']}");
                ?>
                <header class="pchat-chat-header">
                    <div class="pchat-chat-user">
                        <button type="button" class="pchat-back-btn" onclick="document.getElementById('pchat-shell').classList.replace('mode-chat','mode-list')" title="Retour aux discussions">←</button>
                        <div class="pchat-avatar" style="background: rgba(255,255,255,0.22);">
                            <?= e(mb_strtoupper(mb_substr($activeNom, 0, 1))) ?>
                            <span class="pchat-online-dot"></span>
                        </div>
                        <div style="min-width: 0;">
                            <div style="font-weight: 700; font-size: 1rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
                                <?= e($activeNom) ?>
                            </div>
                            <div style="font-size: 0.76rem; color: rgba(255,255,255,0.82); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
                                <?= e($activeConv['sujet']) ?>
                                <?= !empty($activeConv['telephone']) ? ' • 📞 ' . e($activeConv['telephone']) : '' ?>
                                <?= !empty($activeConv['access_code']) ? ' • Code : ' . e($activeConv['access_code']) : '' ?>
                            </div>
                        </div>
                    </div>

                    <div class="pchat-chat-actions">
                        <?php if ($telClean !== ''): ?>
                            <a href="tel:<?= e($activeConv['telephone']) ?>" class="pchat-header-btn" title="Appeler">📞</a>
                            <a href="https://wa.me/<?= $telClean ?>?text=<?= $waText ?>" target="_blank" class="pchat-header-btn" title="Ouvrir sur WhatsApp" style="color: #16A34A;">💬</a>
                        <?php endif; ?>
                        <form method="POST" action="<?= ADMIN_URL ?>/pasteur_messages.php" style="margin: 0;" onsubmit="return confirm('Supprimer toute cette conversation ?');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="post_action" value="delete">
                            <input type="hidden" name="msg_id" value="<?= (int)$activeConv['id'] ?>">
                            <button type="submit" class="pchat-header-btn" title="Supprimer la discussion" style="color: #DC2626;">🗑️</button>
                        </form>
                    </div>
                </header>

                <div class="pchat-messages" id="pchat-messages">
                    <?php foreach ($activeMessages as $msg): ?>
                        <?php $isOut = ($msg['sender_type'] === 'pasteur'); ?>
                        <div class="pchat-msg-row <?= $isOut ? 'out' : 'in' ?>">
                            <div class="pchat-bubble"><?= nl2br(e($msg['message'])) ?></div>
                            <span class="pchat-msg-time">
                                <?= $isOut ? 'Vous (Pasteur)' : e($activeNom) ?> • <?= e($msg['time_label']) ?>
                            </span>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="pchat-composer-wrap">
                    <form id="pchat-send-form" method="POST" action="<?= ADMIN_URL ?>/pasteur_messages.php" class="pchat-composer">
                        <?= csrf_field() ?>
                        <input type="hidden" name="post_action" value="repondre">
                        <input type="hidden" name="msg_id" value="<?= (int)$activeConv['id'] ?>">
                        <div class="pchat-input-pill">
                            <textarea name="reponse_pasteur" id="pchat-input" rows="1" required
                                      placeholder="Écrire votre réponse pastorale..."></textarea>
                        </div>
                        <button type="submit" class="pchat-send-btn" title="Envoyer la réponse">➤</button>
                    </form>
                    <?php if ($smsEnabled && !empty($activeConv['telephone'])): ?>
                        <div class="pchat-sms-note" id="pchat-sms-note">
                            📲 Un SMS d'alerte sera envoyé automatiquement au <?= e($activeConv['telephone']) ?> avec votre réponse.
                        </div>
                    <?php elseif (!empty($activeConv['access_code'])): ?>
                        <div class="pchat-sms-note" id="pchat-sms-note">
                            🔔 Le fidèle verra votre réponse en direct ou avec le code <?= e($activeConv['access_code']) ?>.
                        </div>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="pchat-empty-state">
                    <div style="font-size: 3rem; margin-bottom: 1rem;">💬</div>
                    <h3>Sélectionnez une discussion</h3>
                    <p>Cliquez sur un fidèle à gauche pour lire et répondre.</p>
                </div>
            <?php endif; ?>
        </section>
    </div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const msgBox = document.getElementById('pchat-messages');
    const form = document.getElementById('pchat-send-form');
    const input = document.getElementById('pchat-input');
    const activeId = <?= $activeConv ? (int)$activeConv['id'] : 0 ?>;
    const activeNom = <?= json_encode($activeConv ? ($activeConv['nom_expediteur'] ?: 'Fidèle Confidentiel') : '') ?>;
    const csrfToken = <?= json_encode(csrf_token()) ?>;

    if (msgBox) {
        msgBox.scrollTop = msgBox.scrollHeight;
    }

    // Filtre recherche + onglets gauche
    const searchInput = document.getElementById('pchat-search');
    const tabBtns = document.querySelectorAll('.pchat-tab-btn');
    const threadItems = document.querySelectorAll('.pchat-thread-item');
    let activeFilter = 'all';

    function filterThreads() {
        const q = (searchInput ? searchInput.value : '').trim().toLowerCase();
        threadItems.forEach(item => {
            const nameMatch = !q || (item.dataset.name || '').includes(q);
            const status = item.dataset.status || '';
            const tabMatch = activeFilter === 'all' || status === activeFilter;
            item.style.display = (nameMatch && tabMatch) ? 'flex' : 'none';
        });
    }

    if (searchInput) searchInput.addEventListener('input', filterThreads);
    tabBtns.forEach(btn => {
        btn.addEventListener('click', () => {
            tabBtns.forEach(b => b.classList.remove('active'));
            btn.classList.add('active');
            activeFilter = btn.dataset.filter;
            filterThreads();
        });
    });

    function escapeHtml(str) {
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    function renderMessages(messages) {
        if (!msgBox) return;
        const atBottom = (msgBox.scrollHeight - msgBox.scrollTop - msgBox.clientHeight) < 80;
        msgBox.innerHTML = messages.map(m => {
            const isOut = m.sender_type === 'pasteur';
            const who = isOut ? 'Vous (Pasteur)' : escapeHtml(activeNom);
            const body = escapeHtml(m.message).replace(/\n/g, '<br>');
            return `<div class="pchat-msg-row ${isOut ? 'out' : 'in'}">
                <div class="pchat-bubble">${body}</div>
                <span class="pchat-msg-time">${who} • ${escapeHtml(m.time_label)}</span>
            </div>`;
        }).join('');
        if (atBottom) msgBox.scrollTop = msgBox.scrollHeight;
    }

    // Envoi AJAX fluide sans recharger la page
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
                    mode: 'admin',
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
                    if (data.sms_notified) {
                        const note = document.getElementById('pchat-sms-note');
                        if (note) note.textContent = '✅ Réponse envoyée et alerte SMS déclenchée !';
                    }
                }
            } catch (err) {
                console.error(err);
            } finally {
                btn.disabled = false;
                input.focus();
            }
        });

        // Actualisation automatique toutes les 5 secondes
        setInterval(async () => {
            try {
                const res = await fetch(`<?= BASE_URL ?>/api/pasteur_chat.php?mode=admin&action=messages&conversation_id=${activeId}`);
                const data = await res.json();
                if (data.success && data.messages) {
                    renderMessages(data.messages);
                }
            } catch (err) {}
        }, 5000);
    }
});
</script>

<?php include __DIR__ . '/../templates/admin_footer.php'; ?>
