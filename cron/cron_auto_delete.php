<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * BESTANDSNAAM: cron_auto_delete.php
 * LOCATIE: /cron/cron_auto_delete.php
 * BESCHRIJVING: GDPR - Delete visitor data 7 dagen na het bezoek (na de laatste bezoekdag)
 * CRONJOB: Elke dag om 02:00
 * 
 * Cron instelling (cron-job.org of server crontab):
 * 0 2 * * * /usr/bin/php /path/to/peopledisplay/cron/cron_auto_delete.php
 */

require_once __DIR__ . '/../includes/db.php';

// Security: CLI, or a web call with the installation's cron key (Beheer > Automatische taken)
require_once __DIR__ . '/../includes/cron_key.php';
pd_cron_require_key('cron_auto_delete');

try {
    // GDPR: bezoekersgegevens verdwijnen 7 dagen na de (laatste) bezoekdag. Gerekend vanaf het bezoek,
    // niet vanaf de aanmelding: wie zich twee weken vooruit aanmeldt moet de dag zelf nog bestaan.
    $stmt = $db->prepare("
        DELETE FROM visitors 
        WHERE GREATEST(DATE(bezoek_datum), COALESCE(DATE(end_date), DATE(bezoek_datum))) < DATE_SUB(CURDATE(), INTERVAL 7 DAY)
    ");
    
    $stmt->execute();
    $deleted = $stmt->rowCount();
    
    // Het mailverkeer-logboek (naam en e-mailadres van de ontvanger in het onderwerp) gaat mee
    $mailLog = 0;
    try {
        $mailLog = (int)$db->exec("DELETE FROM email_log WHERE created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)");
    } catch (PDOException $e) {
        // tabel ontbreekt: niets te wissen
    }
    
    // 2.23.0: ook de audit log (statuswijzigingen 90 dagen, rest 2 jaar) en oude inlogsessies (30 dagen)
    require_once __DIR__ . '/../includes/audit_helper.php';
    $purged = pd_audit_purge($db);

    echo date('Y-m-d H:i:s') . " - GDPR Auto delete: $deleted visitor records verwijderd (7 dagen na het bezoek), $mailLog e-maillogregels\n";
    echo date('Y-m-d H:i:s') . " - Opgeruimd: {$purged['status']} statuswijzigingen, {$purged['other']} overige auditregels, {$purged['sessions']} oude sessies\n";
    
    // Log voor compliance (alleen aantallen, geen persoonsgegevens)
    $logDir = __DIR__ . '/../logs';
    if (is_dir($logDir) || @mkdir($logDir, 0755, true)) {
        $logEntry = date('Y-m-d H:i:s') . " - GDPR deletion: $deleted records, $mailLog email log rows\n";
        @file_put_contents($logDir . '/gdpr_deletions.log', $logEntry, FILE_APPEND);
    }
    
} catch (PDOException $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
}
