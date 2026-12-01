<?php
// scripts/sms_worker.php
// Worker CLI pour l'envoi des SMS en file d'attente en arrière-plan

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("Accès CLI uniquement.\n");
}

@set_time_limit(0);
@ignore_user_abort(true);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/db_helpers.php';
require_once __DIR__ . '/../includes/sms_gateway.php';

$batchLimit = 50;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--batch=')) {
        $batchLimit = max(10, min(200, (int)substr($arg, 8)));
    }
}

$maxIterations = 40; // Jusqu'à 2000+ SMS par lancement
$totalSent = 0;
$totalFailed = 0;

for ($i = 0; $i < $maxIterations; $i++) {
    $res = process_sms_queue($batchLimit);
    $totalSent += $res['sent'];
    $totalFailed += $res['failed'];

    if ($res['remaining'] <= 0 || $res['processed'] === 0) {
        break;
    }
    usleep(100000); // 100ms entre chaque lot
}

echo "SMS Worker terminé : envoyés={$totalSent}, échecs={$totalFailed}\n";
