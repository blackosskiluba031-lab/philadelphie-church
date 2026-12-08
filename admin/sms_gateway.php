<?php
// admin/sms_gateway.php
// Configuration de la Passerelle SMS & Suivi de l'envoi automatique en arrière-plan

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_helpers.php';
require_once __DIR__ . '/../includes/sms_gateway.php';

// Accessible à l'Équipe Média, au Pasteur (Responsable) et au Développeur
require_role([ROLE_MEDIA, ROLE_RESPONSABLE, ROLE_DEVELOPPEUR]);

ensure_sms_tables();

$adminHeaderTitle = 'Passerelle SMS & Diffusion Auto';
$pageTitle = 'Passerelle SMS';
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        $errors[] = "Requête invalide ou jeton expiré.";
    } else {
        $postAction = $_POST['post_action'] ?? 'save_config';

        if ($postAction === 'save_config') {
            $enabled      = isset($_POST['sms_enabled']) ? '1' : '0';
            $autoAnnonces = isset($_POST['sms_auto_annonces']) ? '1' : '0';
            $provider     = $_POST['sms_provider'] ?? 'simulation';
            $senderId     = trim($_POST['sms_sender_id'] ?? '0995239872');
            $countryCode  = trim($_POST['sms_default_country_code'] ?? '+243');
            $apiUrl       = trim($_POST['sms_api_url'] ?? '');
            $apiUser      = trim($_POST['sms_api_user'] ?? '');
            $apiKey       = trim($_POST['sms_api_key'] ?? '');
            $simNumber    = (int)($_POST['sms_sim_number'] ?? 0);

            $allowedProviders = ['simulation', 'smsgate', 'africastalking', 'twilio', 'webhook'];
            if (!in_array($provider, $allowedProviders, true)) {
                $provider = 'simulation';
            }
            if (!in_array($simNumber, [0, 1, 2], true)) {
                $simNumber = 0;
            }

            set_param('sms_enabled', $enabled, 'Activation passerelle SMS');
            set_param('sms_auto_annonces', $autoAnnonces, 'Envoi automatique SMS à chaque nouvelle annonce');
            set_param('sms_provider', $provider, 'Fournisseur passerelle SMS');
            set_param('sms_sender_id', $senderId ?: '0995239872', 'Nom ou numéro expéditeur SMS');
            set_param('sms_default_country_code', $countryCode ?: '+243', 'Indicatif pays par défaut (RDC +243)');
            set_param('sms_api_url', $apiUrl, 'URL Endpoint Webhook / Passerelle Android');
            set_param('sms_api_user', $apiUser, 'Identifiant / Username / Account SID');
            set_param('sms_sim_number', (string)$simNumber, 'Emplacement SIM (0=Auto, 1=SIM1, 2=SIM2)');

            // Ne remplace la clé que si renseignée (ou si bouton vider)
            if ($apiKey !== '') {
                set_param('sms_api_key', $apiKey, 'Clé API / Token Passerelle SMS');
            }

            log_admin_action(current_user()['id'], 'Configuration passerelle SMS', ['provider' => $provider, 'enabled' => $enabled]);
            set_flash('success', "Configuration de la passerelle SMS enregistrée !");
            header('Location: ' . ADMIN_URL . '/sms_gateway.php');
            exit;
        }

        if ($postAction === 'test_sms') {
            $cfg = get_sms_config();
            $testPhoneRaw = trim($_POST['test_phone'] ?? '');
            $testMsg      = trim($_POST['test_message'] ?? '');
            $testPhone    = normalize_phone_e164($testPhoneRaw, $cfg['country_code']);

            if ($testPhone === '') {
                $errors[] = "Numéro de téléphone invalide. Exemple : 0990945558 ou +243990945558.";
            } elseif ($testMsg === '') {
                $errors[] = "Veuillez saisir un message de test.";
            } else {
                $res = send_single_sms($testPhone, $testMsg, $cfg);

                // Enregistre le test dans l'historique sms_queue
                $stmtLog = db()->prepare("
                    INSERT INTO sms_queue (annonce_id, fidele_id, destinataire_nom, telephone, message, provider, statut, tentatives, reponse_api, created_at, sent_at)
                    VALUES (NULL, NULL, 'Test Manuel', ?, ?, ?, ?, 1, ?, NOW(), ?)
                ");
                $stmtLog->execute([
                    $testPhone,
                    $testMsg,
                    $cfg['provider'],
                    $res['success'] ? 'envoye' : 'echoue',
                    $res['response'],
                    $res['success'] ? date('Y-m-d H:i:s') : null,
                ]);

                if ($res['success']) {
                    set_flash('success', "SMS de test envoyé à {$testPhone} ({$res['response']})");
                } else {
                    set_flash('danger', "Échec de l'envoi test à {$testPhone} : {$res['response']}");
                }
                header('Location: ' . ADMIN_URL . '/sms_gateway.php');
                exit;
            }
        }

        if ($postAction === 'process_now') {
            $res = process_sms_queue(100);
            set_flash('success', "Traitement terminé : {$res['sent']} envoyé(s), {$res['failed']} échec(s), {$res['remaining']} restant(s).");
            header('Location: ' . ADMIN_URL . '/sms_gateway.php');
            exit;
        }

        if ($postAction === 'retry_failed') {
            $updated = db()->exec("UPDATE sms_queue SET statut = 'en_attente' WHERE statut = 'echoue'");
            trigger_sms_background_worker();
            set_flash('success', "{$updated} SMS en échec remis en file d'attente pour réessai en arrière-plan.");
            header('Location: ' . ADMIN_URL . '/sms_gateway.php');
            exit;
        }

        if ($postAction === 'sync_smsgate_status') {
            $cfg = get_sms_config();
            $recentRows = db()->query("SELECT id, reponse_api FROM sms_queue WHERE provider = 'smsgate' ORDER BY id DESC LIMIT 15")->fetchAll();
            $checked = 0;
            $updatedFailed = 0;
            $stmtUpd = db()->prepare("UPDATE sms_queue SET statut = ?, reponse_api = ? WHERE id = ?");

            foreach ($recentRows as $r) {
                $smsgateId = '';
                if (preg_match('/"id"\s*:\s*"([^"]+)"/', (string)$r['reponse_api'], $m)) {
                    $smsgateId = $m[1];
                } elseif (preg_match('/\(id=([^\)]+)\)/', (string)$r['reponse_api'], $m)) {
                    $smsgateId = $m[1];
                }

                if ($smsgateId !== '') {
                    $remote = fetch_smsgate_message_status($smsgateId, $cfg);
                    if ($remote && !empty($remote['state'])) {
                        $checked++;
                        $state = $remote['state'];
                        $recInfo = !empty($remote['recipients'][0]) ? json_encode($remote['recipients'][0], JSON_UNESCAPED_UNICODE) : json_encode($remote, JSON_UNESCAPED_UNICODE);
                        $newStatus = ($state === 'Failed' || $state === 'Cancelled') ? 'echoue' : 'envoye';
                        if ($newStatus === 'echoue') {
                            $updatedFailed++;
                        }
                        $stmtUpd->execute([$newStatus, "SMSGate [{$state}] (id={$smsgateId}) : " . mb_substr($recInfo, 0, 220), (int)$r['id']]);
                    }
                }
            }
            set_flash('info', "Synchronisation SMSGate terminée : {$checked} message(s) vérifié(s) auprès du téléphone, {$updatedFailed} échec(s) détecté(s).");
            header('Location: ' . ADMIN_URL . '/sms_gateway.php');
            exit;
        }
    }
}

$cfg = get_sms_config();

// Statistiques de la file d'attente et des membres joignables
$statsQueue = [
    'en_attente' => (int)db()->query("SELECT COUNT(*) FROM sms_queue WHERE statut = 'en_attente'")->fetchColumn(),
    'en_cours'   => (int)db()->query("SELECT COUNT(*) FROM sms_queue WHERE statut = 'en_cours'")->fetchColumn(),
    'envoye'     => (int)db()->query("SELECT COUNT(*) FROM sms_queue WHERE statut = 'envoye'")->fetchColumn(),
    'echoue'     => (int)db()->query("SELECT COUNT(*) FROM sms_queue WHERE statut = 'echoue'")->fetchColumn(),
];
$allRecipients = get_all_sms_recipients($cfg['country_code']);
$membresSmsCount = count($allRecipients);

// Journal des 40 derniers SMS
$smsLogs = db()->query("
    SELECT q.*, a.titre as annonce_titre 
    FROM sms_queue q 
    LEFT JOIN annonces a ON q.annonce_id = a.id 
    ORDER BY q.id DESC 
    LIMIT 40
")->fetchAll();

include __DIR__ . '/../templates/admin_header.php';
?>

<div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem; margin-bottom: 2rem;">
    <div>
        <h2 style="font-size: 1.6rem; margin-bottom: 4px;">📲 Passerelle SMS Automatique</h2>
        <p style="color: var(--text-secondary); margin: 0; font-size: 0.95rem;">
            Envoi automatique d'un SMS en arrière-plan à tous les membres lorsqu'une annonce est publiée
        </p>
    </div>
    <div style="display: flex; gap: 8px; align-items: center;">
        <span class="badge <?= $cfg['enabled'] ? 'badge-success' : 'badge-warning' ?>" style="padding: 6px 14px; font-size: 0.82rem;">
            <?= $cfg['enabled'] ? '🟢 Passerelle Active' : '⏸️ Passerelle Désactivée' ?>
        </span>
        <a href="<?= ADMIN_URL ?>/annonces.php?action=create" class="btn btn-primary btn-sm">
            ➕ Rédiger une Annonce
        </a>
    </div>
</div>

<?php if (!empty($errors)): ?>
    <div class="alert alert-danger">
        <ul style="margin: 0; padding-left: 20px;">
            <?php foreach ($errors as $e): ?>
                <li><?= e($e) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<!-- Cartes Statistiques -->
<div class="grid grid-cols-4" style="margin-bottom: 2rem;">
    <div class="card" style="text-align: center;">
        <div style="font-size: 0.8rem; color: var(--text-muted); text-transform: uppercase;">Numéros Joignables</div>
        <div style="font-size: 2rem; font-weight: 800; color: var(--gold-primary); margin-top: 4px;"><?= $membresSmsCount ?></div>
        <small style="color: var(--text-secondary);">Tous contacts (actifs ou non)</small>
    </div>
    <div class="card" style="text-align: center;">
        <div style="font-size: 0.8rem; color: var(--text-muted); text-transform: uppercase;">En attente</div>
        <div style="font-size: 2rem; font-weight: 800; color: var(--color-warning); margin-top: 4px;"><?= $statsQueue['en_attente'] + $statsQueue['en_cours'] ?></div>
        <small style="color: var(--text-secondary);">File arrière-plan</small>
    </div>
    <div class="card" style="text-align: center;">
        <div style="font-size: 0.8rem; color: var(--text-muted); text-transform: uppercase;">SMS Envoyés</div>
        <div style="font-size: 2rem; font-weight: 800; color: var(--color-success); margin-top: 4px;"><?= $statsQueue['envoye'] ?></div>
        <small style="color: var(--text-secondary);">Transmis avec succès</small>
    </div>
    <div class="card" style="text-align: center;">
        <div style="font-size: 0.8rem; color: var(--text-muted); text-transform: uppercase;">Échecs</div>
        <div style="font-size: 2rem; font-weight: 800; color: var(--color-danger); margin-top: 4px;"><?= $statsQueue['echoue'] ?></div>
        <small style="color: var(--text-secondary);">À vérifier / réessayer</small>
    </div>
</div>

<!-- Actions File d'attente si besoin -->
<?php if ($statsQueue['en_attente'] > 0 || $statsQueue['echoue'] > 0): ?>
    <div class="card" style="margin-bottom: 2rem; border-left: 4px solid var(--gold-primary); display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
        <div>
            <strong>Gestion de la file d'attente SMS</strong>
            <p style="margin: 2px 0 0; font-size: 0.88rem; color: var(--text-secondary);">
                <?= $statsQueue['en_attente'] ?> SMS en attente d'envoi • <?= $statsQueue['echoue'] ?> en échec
            </p>
        </div>
        <div style="display: flex; gap: 8px; flex-wrap: wrap;">
            <?php if ($statsQueue['en_attente'] > 0): ?>
                <form method="POST" action="<?= ADMIN_URL ?>/sms_gateway.php" style="margin: 0;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="post_action" value="process_now">
                    <button type="submit" class="btn btn-primary btn-sm">⚡ Traiter la file maintenant</button>
                </form>
            <?php endif; ?>
            <?php if ($statsQueue['echoue'] > 0): ?>
                <form method="POST" action="<?= ADMIN_URL ?>/sms_gateway.php" style="margin: 0;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="post_action" value="retry_failed">
                    <button type="submit" class="btn btn-outline btn-sm">🔄 Réessayer les échecs</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<div class="grid grid-cols-3" style="gap: 2rem; margin-bottom: 2.5rem;">
    <!-- Configuration Passerelle -->
    <div class="card" style="grid-column: span 2; padding: 2rem; border-top: 4px solid var(--gold-primary);">
        <h3 style="font-size: 1.3rem; margin-bottom: 1.5rem;">⚙️ Paramètres de la Passerelle SMS</h3>

        <form method="POST" action="<?= ADMIN_URL ?>/sms_gateway.php">
            <?= csrf_field() ?>
            <input type="hidden" name="post_action" value="save_config">

            <div style="display: flex; flex-direction: column; gap: 10px; background: var(--bg-surface); padding: 1rem 1.25rem; border-radius: var(--radius-md); border: 1px solid var(--border-color); margin-bottom: 1.5rem;">
                <label style="display: flex; align-items: center; gap: 10px; cursor: pointer;">
                    <input type="checkbox" name="sms_enabled" value="1" <?= $cfg['enabled'] ? 'checked' : '' ?> style="width: 18px; height: 18px; accent-color: var(--gold-primary);">
                    <span><strong>Activer la passerelle SMS</strong></span>
                </label>
                <label style="display: flex; align-items: center; gap: 10px; cursor: pointer;">
                    <input type="checkbox" name="sms_auto_annonces" value="1" <?= $cfg['auto_annonces'] ? 'checked' : '' ?> style="width: 18px; height: 18px; accent-color: var(--gold-primary);">
                    <span>Envoyer automatiquement un SMS en arrière-plan à <strong>toutes les personnes ayant un numéro</strong> (actifs ou non) dès qu'une annonce est publiée</span>
                </label>
            </div>

            <div class="grid grid-cols-2" style="margin-bottom: 1rem;">
                <div class="form-group">
                    <label for="sms_provider" class="form-label">Fournisseur SMS *</label>
                    <select id="sms_provider" name="sms_provider" class="form-control" onchange="toggleProviderFields()">
                        <option value="smsgate" <?= $cfg['provider'] === 'smsgate' ? 'selected' : '' ?>>📱 SMSGate Android (Cloud Server / Téléphone)</option>
                        <option value="simulation" <?= $cfg['provider'] === 'simulation' ? 'selected' : '' ?>>🧪 Simulation / Journal (Test sans crédit)</option>
                        <option value="africastalking" <?= $cfg['provider'] === 'africastalking' ? 'selected' : '' ?>>🌍 Africa's Talking (RDC / Afrique)</option>
                        <option value="twilio" <?= $cfg['provider'] === 'twilio' ? 'selected' : '' ?>>☁️ Twilio SMS</option>
                        <option value="webhook" <?= $cfg['provider'] === 'webhook' ? 'selected' : '' ?>>🔗 Passerelle HTTP générique (Webhook)</option>
                    </select>
                </div>

                <div class="form-group">
                    <label for="sms_default_country_code" class="form-label">Indicatif Pays par défaut</label>
                    <input type="text" id="sms_default_country_code" name="sms_default_country_code" class="form-control"
                           value="<?= e($cfg['country_code']) ?>" placeholder="+243">
                    <small style="color: var(--text-muted);">Convertit 099... en +24399... automatiquement</small>
                </div>
            </div>

            <div class="grid grid-cols-2" style="margin-bottom: 1rem;">
                <div class="form-group">
                    <label for="sms_sender_id" class="form-label">Nom / Numéro Expéditeur (Pasteur : 0995239872)</label>
                    <input type="text" id="sms_sender_id" name="sms_sender_id" class="form-control"
                           value="<?= e($cfg['sender_id']) ?>" placeholder="0995239872 ou Philadelphie">
                </div>

                <div class="form-group" id="field_api_user">
                    <label for="sms_api_user" class="form-label" id="label_api_user">Username / Account SID</label>
                    <input type="text" id="sms_api_user" name="sms_api_user" class="form-control"
                           value="<?= e($cfg['api_user']) ?>" placeholder="Ex : sandbox, ACxxx...">
                </div>
            </div>

            <!-- Aide dédiée SMSGate Cloud Server -->
            <div id="smsgate_help" style="display: none; background: rgba(16, 185, 129, 0.1); border: 1px solid rgba(16, 185, 129, 0.35); border-radius: var(--radius-md); padding: 0.9rem 1.1rem; margin-bottom: 1.25rem; font-size: 0.85rem; line-height: 1.55;">
                <strong style="color: var(--color-success);">📱 Configuration SMSGate (sur votre téléphone Android) :</strong><br>
                1. Dans l'appli SMSGate, activez l'interrupteur <strong>« Cloud server »</strong> (pas besoin du même Wi-Fi, marche en 4G partout !).<br>
                2. Copiez le <strong>Username</strong> et le <strong>Password</strong> affichés sous <em>Cloud server</em> ci-dessous.<br>
                3. Laissez l'URL vide (utilise <code>https://api.sms-gate.app/3rdparty/v1/message</code> par défaut) et choisissez la carte SIM chargée en SMS (SIM 1 ou SIM 2).
            </div>

            <div class="form-group" id="field_sim_number" style="display: none;">
                <label for="sms_sim_number" class="form-label">Carte SIM utilisée sur le téléphone (Double SIM)</label>
                <select id="sms_sim_number" name="sms_sim_number" class="form-control">
                    <option value="0" <?= (int)($cfg['sim_number'] ?? 0) === 0 ? 'selected' : '' ?>>Automatique (SIM par défaut du téléphone)</option>
                    <option value="1" <?= (int)($cfg['sim_number'] ?? 0) === 1 ? 'selected' : '' ?>>SIM 1</option>
                    <option value="2" <?= (int)($cfg['sim_number'] ?? 0) === 2 ? 'selected' : '' ?>>SIM 2</option>
                </select>
            </div>

            <div class="form-group" id="field_api_url">
                <label for="sms_api_url" class="form-label" id="label_api_url">URL de la Passerelle HTTP / Webhook</label>
                <input type="url" id="sms_api_url" name="sms_api_url" class="form-control"
                       value="<?= e($cfg['api_url']) ?>" placeholder="https://api.sms-gate.app/3rdparty/v1/message">
                <small id="hint_api_url" style="color: var(--text-muted);">Reçoit en POST JSON : <code>{"to":"+243...", "message":"...", "sender":"..."}</code></small>
            </div>

            <div class="form-group" id="field_api_key">
                <label for="sms_api_key" class="form-label" id="label_api_key">Clé API / Auth Token / Secret</label>
                <input type="password" id="sms_api_key" name="sms_api_key" class="form-control"
                       placeholder="<?= !empty($cfg['api_key']) ? '•••••••••••• (Laisser vide pour conserver la clé actuelle)' : 'Collez votre clé secrète / Password ici...' ?>">
            </div>

            <button type="submit" class="btn btn-primary btn-lg">
                💾 Sauvegarder la passerelle SMS
            </button>
        </form>
    </div>

    <!-- Test d'envoi SMS -->
    <div class="card" style="padding: 1.75rem;">
        <h3 style="font-size: 1.2rem; margin-bottom: 1rem;">🧪 Tester un Envoi SMS</h3>
        <p style="font-size: 0.875rem; color: var(--text-secondary); margin-bottom: 1.25rem;">
            Vérifiez immédiatement la connexion avec votre fournisseur sur un seul numéro avant une diffusion globale.
        </p>

        <form method="POST" action="<?= ADMIN_URL ?>/sms_gateway.php">
            <?= csrf_field() ?>
            <input type="hidden" name="post_action" value="test_sms">

            <div class="form-group">
                <label for="test_phone" class="form-label">Numéro de destination *</label>
                <input type="text" id="test_phone" name="test_phone" class="form-control" required
                       placeholder="Ex : 0990945558 ou +243...">
            </div>

            <div class="form-group">
                <label for="test_message" class="form-label">Message de test *</label>
                <textarea id="test_message" name="test_message" class="form-control" rows="3" required>Shalom ! Test de la passerelle SMS de Philadelphie Church.</textarea>
            </div>

            <button type="submit" class="btn btn-outline-gold" style="width: 100%;">
                📤 Envoyer le SMS de test
            </button>
        </form>

        <div style="margin-top: 1.5rem; padding-top: 1rem; border-top: 1px solid var(--border-color); font-size: 0.8rem; color: var(--text-muted); line-height: 1.5;">
            <strong>💡 Fonctionnement en arrière-plan :</strong><br>
            Dès que le Pasteur publie une annonce, toutes les personnes ayant un numéro dans la base (actifs ou non) sont mises en file d'attente et un worker en arrière-plan expédie les SMS.<br><br>
            <strong>⚠️ Astuce si « Envoyé » s'affiche sans réception :</strong><br>
            Vérifiez l'onglet <em>MESSAGES</em> dans l'appli SMSGate sur votre téléphone : les numéros fictifs de démonstration (<code>+336...</code>) ou mal formatés sont acceptés par le serveur Cloud puis bloqués par votre carte SIM.
        </div>
    </div>
</div>

<!-- Aperçu des destinataires trouvés dans toute la base -->
<details class="card" style="margin-bottom: 2rem;">
    <summary style="cursor: pointer; font-weight: 700; color: var(--gold-primary); font-size: 0.95rem;">
        👥 Voir la liste des <?= $membresSmsCount ?> numéro(s) ciblé(s) dans la base (actifs ou non)
    </summary>
    <div style="margin-top: 1rem; display: flex; flex-wrap: wrap; gap: 8px;">
        <?php foreach ($allRecipients as $rec): ?>
            <span class="badge badge-outline" style="font-size: 0.78rem; padding: 5px 10px;">
                <?= e($rec['nom']) ?> : <strong><?= e($rec['telephone']) ?></strong>
            </span>
        <?php endforeach; ?>
    </div>
</details>

<!-- Journal des SMS -->
<div class="card">
    <div class="card-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
        <div>
            <h3 class="card-title">📜 Journal des Derniers Envois SMS</h3>
            <span style="font-size: 0.85rem; color: var(--text-muted);">40 derniers enregistrements</span>
        </div>
        <?php if ($cfg['provider'] === 'smsgate'): ?>
            <form method="POST" action="<?= ADMIN_URL ?>/sms_gateway.php" style="margin: 0;">
                <?= csrf_field() ?>
                <input type="hidden" name="post_action" value="sync_smsgate_status">
                <button type="submit" class="btn btn-outline btn-sm">🔍 Vérifier état réel sur le téléphone</button>
            </form>
        <?php endif; ?>
    </div>

    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Destinataire</th>
                    <th>Annonce / Origine</th>
                    <th>Message</th>
                    <th>Fournisseur</th>
                    <th>Statut</th>
                    <th>Réponse Passerelle</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($smsLogs)): ?>
                    <tr>
                        <td colspan="7" style="text-align: center; padding: 2.5rem; color: var(--text-muted);">
                            Aucun SMS dans le journal pour le moment.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($smsLogs as $log): ?>
                        <tr>
                            <td style="font-size: 0.78rem; color: var(--text-muted); white-space: nowrap;">
                                <?= format_date_fr($log['sent_at'] ?: $log['created_at'], true) ?>
                            </td>
                            <td>
                                <strong><?= e($log['destinataire_nom'] ?? 'Membre') ?></strong><br>
                                <small style="color: var(--text-secondary);"><?= e($log['telephone']) ?></small>
                            </td>
                            <td style="font-size: 0.84rem;">
                                <?= !empty($log['annonce_titre']) ? '📢 ' . e(truncate_text($log['annonce_titre'], 32)) : '🧪 Test manuel' ?>
                            </td>
                            <td style="font-size: 0.82rem; color: var(--text-secondary); max-width: 260px;">
                                <?= e(truncate_text($log['message'], 90)) ?>
                            </td>
                            <td>
                                <span class="badge badge-gold" style="font-size: 0.68rem;"><?= e($log['provider']) ?></span>
                            </td>
                            <td>
                                <?php
                                $badgeClass = match ($log['statut']) {
                                    'envoye'     => 'badge-success',
                                    'echoue'     => 'badge-danger',
                                    'en_cours'   => 'badge-warning',
                                    default      => 'badge-outline',
                                };
                                $statutTxt = match ($log['statut']) {
                                    'envoye'     => '✅ Envoyé',
                                    'echoue'     => '❌ Échoué',
                                    'en_cours'   => '⏳ En cours',
                                    default      => '🕒 En attente',
                                };
                                ?>
                                <span class="badge <?= $badgeClass ?>"><?= $statutTxt ?></span>
                            </td>
                            <td style="font-size: 0.76rem; color: var(--text-muted); max-width: 220px; word-break: break-word;">
                                <?= e(truncate_text((string)($log['reponse_api'] ?? '-'), 90)) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
function toggleProviderFields() {
    const provider = document.getElementById('sms_provider').value;
    const urlField = document.getElementById('field_api_url');
    const userField = document.getElementById('field_api_user');
    const keyField = document.getElementById('field_api_key');
    const simField = document.getElementById('field_sim_number');
    const smsgateHelp = document.getElementById('smsgate_help');
    const userLabel = document.getElementById('label_api_user');
    const keyLabel = document.getElementById('label_api_key');
    const urlLabel = document.getElementById('label_api_url');
    const urlHint = document.getElementById('hint_api_url');

    simField.style.display = 'none';
    smsgateHelp.style.display = 'none';
    urlLabel.textContent = 'URL de la Passerelle HTTP / Webhook';
    keyLabel.textContent = 'Clé API / Auth Token / Secret';
    urlHint.innerHTML = 'Reçoit en POST JSON : <code>{"to":"+243...", "message":"...", "sender":"..."}</code>';

    if (provider === 'simulation') {
        urlField.style.display = 'none';
        userField.style.display = 'none';
        keyField.style.display = 'none';
    } else if (provider === 'smsgate') {
        smsgateHelp.style.display = 'block';
        simField.style.display = 'block';
        urlField.style.display = 'block';
        userField.style.display = 'block';
        keyField.style.display = 'block';
        userLabel.textContent = 'Username SMSGate (Cloud Server) *';
        keyLabel.textContent = 'Password SMSGate (Cloud Server) *';
        urlLabel.textContent = 'URL API SMSGate (laisser vide = Cloud officiel)';
        urlHint.textContent = 'Par défaut : https://api.sms-gate.app/3rdparty/v1/message';
    } else if (provider === 'webhook') {
        urlField.style.display = 'block';
        userField.style.display = 'block';
        keyField.style.display = 'block';
        userLabel.textContent = 'Identifiant HTTP Basic (Optionnel)';
    } else if (provider === 'africastalking') {
        urlField.style.display = 'none';
        userField.style.display = 'block';
        keyField.style.display = 'block';
        userLabel.textContent = "Username Africa's Talking *";
    } else if (provider === 'twilio') {
        urlField.style.display = 'none';
        userField.style.display = 'block';
        keyField.style.display = 'block';
        userLabel.textContent = 'Twilio Account SID *';
    }
}
document.addEventListener('DOMContentLoaded', toggleProviderFields);
</script>

<?php include __DIR__ . '/../templates/admin_footer.php'; ?>
