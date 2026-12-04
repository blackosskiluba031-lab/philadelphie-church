<?php
// includes/pasteur_chat.php
// Gestion du Chat Bidirectionnel Confidentiel avec le Pasteur + Notifications SMS & Badges

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/db_helpers.php';
require_once __DIR__ . '/sms_gateway.php';

/**
 * Met à niveau automatiquement les tables messages_pasteur et messages_pasteur_replies
 * Compatible MySQL 8 (Laragon) et TiDB Cloud (Render)
 */
function ensure_pasteur_chat_tables(): void {
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;

    try {
        $pdo = db();

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `messages_pasteur_replies` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `conversation_id` INT NOT NULL,
                `sender_type` ENUM('fidele','pasteur') NOT NULL,
                `message` TEXT NOT NULL,
                `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_conv_created` (`conversation_id`, `created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $stmtCols = $pdo->query("
            SELECT COLUMN_NAME 
            FROM information_schema.COLUMNS 
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'messages_pasteur'
        ");
        $existingCols = $stmtCols->fetchAll(PDO::FETCH_COLUMN);

        $alterParts = [];
        if (!in_array('chat_token', $existingCols, true)) {
            $alterParts[] = "ADD COLUMN `chat_token` VARCHAR(64) DEFAULT NULL";
        }
        if (!in_array('access_code', $existingCols, true)) {
            $alterParts[] = "ADD COLUMN `access_code` VARCHAR(16) DEFAULT NULL";
        }
        if (!in_array('unread_for_user', $existingCols, true)) {
            $alterParts[] = "ADD COLUMN `unread_for_user` INT UNSIGNED NOT NULL DEFAULT 0";
        }
        if (!in_array('unread_for_pastor', $existingCols, true)) {
            $alterParts[] = "ADD COLUMN `unread_for_pastor` INT UNSIGNED NOT NULL DEFAULT 1";
        }
        if (!in_array('last_message_at', $existingCols, true)) {
            $alterParts[] = "ADD COLUMN `last_message_at` DATETIME DEFAULT NULL";
        }

        if (!empty($alterParts)) {
            $pdo->exec("ALTER TABLE `messages_pasteur` " . implode(', ', $alterParts));
            $pdo->exec("UPDATE `messages_pasteur` SET `last_message_at` = COALESCE(`date_reponse`, `created_at`), `unread_for_pastor` = CASE WHEN `statut` = 'non_lu' THEN 1 ELSE 0 END WHERE `last_message_at` IS NULL");
        }

        // Génère des codes d'accès manquants pour les anciens messages et migre d'éventuelles réponses legacy
        $legacyRows = $pdo->query("SELECT id, reponse_pasteur, date_reponse, created_at, access_code, chat_token FROM messages_pasteur WHERE access_code IS NULL OR (reponse_pasteur IS NOT NULL AND TRIM(reponse_pasteur) <> '')")->fetchAll();
        foreach ($legacyRows as $lr) {
            $cid = (int)$lr['id'];
            if (empty($lr['access_code'])) {
                $code = 'PH-' . random_int(1000, 9999);
                $tok  = !empty($lr['chat_token']) ? $lr['chat_token'] : bin2hex(random_bytes(16));
                $pdo->prepare("UPDATE messages_pasteur SET access_code = ?, chat_token = ? WHERE id = ?")->execute([$code, $tok, $cid]);
            }
            if (!empty($lr['reponse_pasteur'])) {
                $cnt = (int)$pdo->query("SELECT COUNT(*) FROM messages_pasteur_replies WHERE conversation_id = {$cid} AND sender_type = 'pasteur'")->fetchColumn();
                if ($cnt === 0) {
                    $dt = $lr['date_reponse'] ?: $lr['created_at'] ?: date('Y-m-d H:i:s');
                    $pdo->prepare("INSERT INTO messages_pasteur_replies (conversation_id, sender_type, message, created_at) VALUES (?, 'pasteur', ?, ?)")
                        ->execute([$cid, $lr['reponse_pasteur'], $dt]);
                }
            }
        }
    } catch (Exception $e) {
        error_log('Erreur ensure_pasteur_chat_tables: ' . $e->getMessage());
    }
}

/**
 * Récupère ou crée le token visiteur stocké dans le cookie navigateur
 */
function get_or_create_visitor_chat_token(): string {
    $token = trim((string)($_COOKIE['eglise_pasteur_token'] ?? ''));
    if ($token !== '' && preg_match('/^[a-f0-9]{16,64}$/', $token)) {
        return $token;
    }
    try {
        $token = bin2hex(random_bytes(16));
    } catch (Exception $e) {
        $token = hash('sha256', uniqid('pchat_', true));
    }

    $_COOKIE['eglise_pasteur_token'] = $token;
    if (!headers_sent()) {
        $isHttps = defined('BASE_URL') && str_starts_with(BASE_URL, 'https://');
        setcookie('eglise_pasteur_token', $token, [
            'expires'  => time() + 60 * 60 * 24 * 180,
            'path'     => '/',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    return $token;
}

/**
 * Compte les réponses non lues du Pasteur pour le visiteur courant (badge dans la navbar)
 */
function get_visitor_pasteur_unread_count(): int {
    try {
        ensure_pasteur_chat_tables();
        $token = trim((string)($_COOKIE['eglise_pasteur_token'] ?? ''));
        $extraIdsRaw = trim((string)($_COOKIE['eglise_pasteur_ids'] ?? ''));
        $extraIds = array_filter(array_map('intval', $extraIdsRaw ? explode(',', $extraIdsRaw) : []));

        $pdo = db();
        if ($token !== '' && !empty($extraIds)) {
            $ph = implode(',', array_fill(0, count($extraIds), '?'));
            $stmt = $pdo->prepare("SELECT COALESCE(SUM(unread_for_user), 0) FROM messages_pasteur WHERE chat_token = ? OR id IN ($ph)");
            $stmt->execute(array_merge([$token], $extraIds));
            return (int)$stmt->fetchColumn();
        } elseif ($token !== '') {
            $stmt = $pdo->prepare("SELECT COALESCE(SUM(unread_for_user), 0) FROM messages_pasteur WHERE chat_token = ?");
            $stmt->execute([$token]);
            return (int)$stmt->fetchColumn();
        } elseif (!empty($extraIds)) {
            $ph = implode(',', array_fill(0, count($extraIds), '?'));
            $stmt = $pdo->prepare("SELECT COALESCE(SUM(unread_for_user), 0) FROM messages_pasteur WHERE id IN ($ph)");
            $stmt->execute($extraIds);
            return (int)$stmt->fetchColumn();
        }
    } catch (Exception $e) {
        error_log('Erreur get_visitor_pasteur_unread_count: ' . $e->getMessage());
    }
    return 0;
}

/**
 * Retourne tous les messages d'une conversation dans l'ordre chronologique
 */
function get_pasteur_chat_messages(int $conversationId): array {
    ensure_pasteur_chat_tables();
    $pdo = db();

    $stmtConv = $pdo->prepare("SELECT * FROM messages_pasteur WHERE id = ?");
    $stmtConv->execute([$conversationId]);
    $conv = $stmtConv->fetch();
    if (!$conv) {
        return [];
    }

    $timeline = [
        [
            'id'          => 0,
            'sender_type' => 'fidele',
            'message'     => $conv['message'],
            'created_at'  => $conv['created_at'],
            'time_label'  => date('H:i', strtotime($conv['created_at'])),
        ],
    ];

    $stmtReplies = $pdo->prepare("
        SELECT id, sender_type, message, created_at 
        FROM messages_pasteur_replies 
        WHERE conversation_id = ? 
        ORDER BY created_at ASC, id ASC
    ");
    $stmtReplies->execute([$conversationId]);
    foreach ($stmtReplies->fetchAll() as $r) {
        $timeline[] = [
            'id'          => (int)$r['id'],
            'sender_type' => $r['sender_type'],
            'message'     => $r['message'],
            'created_at'  => $r['created_at'],
            'time_label'  => date('H:i', strtotime($r['created_at'])),
        ];
    }

    return $timeline;
}

/**
 * Ajoute un message dans une conversation existante et notifie l'autre partie
 */
function append_pasteur_chat_message(int $conversationId, string $senderType, string $messageText): array {
    ensure_pasteur_chat_tables();
    $pdo = db();

    $stmtConv = $pdo->prepare("SELECT * FROM messages_pasteur WHERE id = ?");
    $stmtConv->execute([$conversationId]);
    $conv = $stmtConv->fetch();
    if (!$conv) {
        return ['success' => false, 'error' => 'Conversation introuvable.'];
    }

    $stmtIns = $pdo->prepare("
        INSERT INTO messages_pasteur_replies (conversation_id, sender_type, message, created_at) 
        VALUES (?, ?, ?, NOW())
    ");
    $stmtIns->execute([$conversationId, $senderType, $messageText]);
    $replyId = (int)$pdo->lastInsertId();

    $smsNotified = false;

    if ($senderType === 'pasteur') {
        $pdo->prepare("
            UPDATE messages_pasteur 
            SET reponse_pasteur = ?, statut = 'repondu', date_reponse = NOW(), 
                unread_for_user = unread_for_user + 1, unread_for_pastor = 0, last_message_at = NOW() 
            WHERE id = ?
        ")->execute([$messageText, $conversationId]);

        // Notification SMS automatique si la personne a laissé son téléphone et que la passerelle est active
        if (!empty($conv['telephone'])) {
            $cfg = get_sms_config();
            if ($cfg['enabled']) {
                $phone = normalize_phone_e164((string)$conv['telephone'], $cfg['country_code']);
                if ($phone !== '') {
                    $excerpt = trim(preg_replace('/\s+/', ' ', $messageText));
                    if (mb_strlen($excerpt) > 130) {
                        $excerpt = rtrim(mb_substr($excerpt, 0, 127)) . '...';
                    }
                    $code = $conv['access_code'] ?: ('#' . $conversationId);
                    $smsBody = "[Philadelphie Church] Le Pasteur vous a répondu : \"{$excerpt}\" — Voir dans l'app > Au Pasteur (Code: {$code})";

                    ensure_sms_tables();
                    $pdo->prepare("
                        INSERT INTO sms_queue (annonce_id, fidele_id, destinataire_nom, telephone, message, provider, statut, created_at) 
                        VALUES (NULL, ?, ?, ?, ?, ?, 'en_attente', NOW())
                    ")->execute([
                        $conv['fidele_id'] ?: null,
                        $conv['nom_expediteur'] ?: 'Fidèle',
                        $phone,
                        $smsBody,
                        $cfg['provider'],
                    ]);
                    trigger_sms_background_worker();
                    $smsNotified = true;
                }
            }
        }
    } else {
        $pdo->prepare("
            UPDATE messages_pasteur 
            SET statut = 'non_lu', unread_for_pastor = unread_for_pastor + 1, unread_for_user = 0, last_message_at = NOW() 
            WHERE id = ?
        ")->execute([$conversationId]);
    }

    return [
        'success'      => true,
        'reply_id'     => $replyId,
        'sms_notified' => $smsNotified,
        'time_label'   => date('H:i'),
    ];
}
