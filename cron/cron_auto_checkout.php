<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * BESTANDSNAAM: cron_auto_checkout.php
 * LOCATIE: /cron/cron_auto_checkout.php
 * BESCHRIJVING: Auto checkout visitors einde van dag. Ook meerdaagse bezoekers: zij checken de
 *   volgende dag weer in (tot en met de einddatum). Wie van een eerdere dag nog op BINNEN staat
 *   (bijvoorbeeld door een gemiste cronrun) wordt ook uitgecheckt.
 * CRONJOB: Elke dag om 23:55
 * 
 * Cron instelling (cron-job.org of server crontab):
 * 55 23 * * * /usr/bin/php /path/to/peopledisplay/cron/cron_auto_checkout.php
 */

require_once __DIR__ . '/../includes/db.php';

// Security: CLI, or a web call with the installation's cron key (Beheer > Automatische taken)
require_once __DIR__ . '/../includes/cron_key.php';
pd_cron_require_key('cron_auto_checkout');

try {
    // Alle bezoekers die nog BINNEN staan: een bezoek van vandaag of eerder, en elk meerdaags bezoek
    // (dat gaat per dag). Een bezoek dat pas morgen begint kan niet BINNEN staan; dat laten we met rust.
    $stmt = $db->prepare("
        UPDATE visitors 
        SET status = 'VERTROKKEN',
            checked_out_at = NOW()
        WHERE status = 'BINNEN'
        AND (
            (is_multi_day = 0 AND bezoek_datum <= CURDATE())
            OR is_multi_day = 1
        )
    ");
    
    $stmt->execute();
    $affected = $stmt->rowCount();
    
    echo date('Y-m-d H:i:s') . " - Auto checkout: $affected visitors uitgecheckt\n";
    
} catch (PDOException $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
}
