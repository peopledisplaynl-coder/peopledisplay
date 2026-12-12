<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * Database migrations executed on admin dashboard load.
 *
 * This script is intentionally silent and idempotent. If a schema change is already
 * applied it will do nothing and will not display errors to end users.
 *
 * It is safe to include on every admin page load.
 */

// Only run when a database connection is available.
if (!isset($db) || !($db instanceof \PDO)) {
    return;
}

// Oude en onveilige bestanden opruimen (eenmalig per update; zie includes/obsolete_files.php).
// Draait voor elk verzoek, dus ook zonder dat een admin het dashboard opent.
$pd_obsolete_file = __DIR__ . '/obsolete_files.php';
if (is_file($pd_obsolete_file)) {
    require_once $pd_obsolete_file;
    try {
        pd_remove_obsolete_files(dirname(__DIR__));
    } catch (\Throwable $e) {
        error_log('obsolete_files cleanup failed: ' . $e->getMessage());
    }
}

// Only run for admin/superadmin users.
$role = $_SESSION['role'] ?? null;
if (!in_array($role, ['admin', 'superadmin'], true)) {
    return;
}

// Expose a small status indicator for admin UI.
$pd_migrations_status = 'Database schema gecontroleerd';
$pd_migrations_changes = [];

try {
    // Ensure the user_groups table exists.
    $db->exec("CREATE TABLE IF NOT EXISTS `user_groups` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `name` varchar(100) NOT NULL,
        `description` varchar(255) DEFAULT NULL,
        `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
        PRIMARY KEY (`id`),
        KEY `idx_name` (`name`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pd_migrations_changes[] = 'user_groups table ensured';

    // Ensure license_tiers table exists (used for tier-based licensing/configuration).
    $db->exec("CREATE TABLE IF NOT EXISTS `license_tiers` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `tier_code` varchar(10) NOT NULL,
        `tier_name` varchar(100) NOT NULL,
        `tier_description` text DEFAULT NULL,
        `max_users` int(11) NOT NULL DEFAULT 0,
        `max_employees` int(11) NOT NULL DEFAULT 0,
        `max_locations` int(11) NOT NULL DEFAULT 0,
        `max_departments` int(11) NOT NULL DEFAULT 0,
        `features` longtext DEFAULT NULL,
        `price_eur` decimal(10,2) DEFAULT NULL,
        `sort_order` int(11) DEFAULT 0,
        `active` tinyint(1) NOT NULL DEFAULT 1,
        PRIMARY KEY (`id`),
        UNIQUE KEY `tier_code` (`tier_code`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pd_migrations_changes[] = 'license_tiers table ensured';

    // Ensure users.group_id column exists.
    $col = $db->query("SHOW COLUMNS FROM `users` LIKE 'group_id'")->fetch();
    if (!$col) {
        $db->exec("ALTER TABLE `users` ADD COLUMN `group_id` int(11) DEFAULT NULL AFTER `role`");
        $pd_migrations_changes[] = 'Added users.group_id column';
    }

    // Ensure users.linked_employee_id column exists (koppeling gebruiker -> eigen medewerkerskaart).
    $col = $db->query("SHOW COLUMNS FROM `users` LIKE 'linked_employee_id'")->fetch();
    if (!$col) {
        $db->exec("ALTER TABLE `users` ADD COLUMN `linked_employee_id` varchar(100) DEFAULT NULL COMMENT 'Koppeling naar employees.employee_id — toont standaard alleen eigen kaart (alleen rol user)' AFTER `group_id`");
        $pd_migrations_changes[] = 'Added users.linked_employee_id column';
    }

    // Beveiliging (2.2.0): tabel login_attempts en de kolommen users.must_change_password,
    // users.password_changed_at en users.last_login. De definitie staat in includes/security.php,
    // want het inlogscherm moet dit ook kunnen aanmaken als er nog geen beheerder is langs geweest.
    require_once __DIR__ . '/security.php';
    if (pd_security_ensure_schema($db)) {
        $pd_migrations_changes[] = 'security schema (login_attempts, must_change_password) ensured';
    }

    // Tweestapsverificatie (2.3.0): tabellen user_2fa, user_2fa_recovery, user_trusted_devices en de
    // kolommen users.twofa_required en users.twofa_grace_until (definitie in includes/twofa.php).
    require_once __DIR__ . '/twofa.php';
    if (pd_2fa_ensure_schema($db)) {
        $pd_migrations_changes[] = '2FA schema (user_2fa, user_2fa_recovery, user_trusted_devices) ensured';
    }

    // Infoscherm (2.4.0): tabellen infoscreen_messages, infoscreen_sources, infoscreen_items,
    // infoscreen_settings en de kolom users.screen_mode (definitie in includes/infoscreen.php).
    require_once __DIR__ . '/infoscreen.php';
    if (pd_infoscreen_ensure_schema($db)) {
        $pd_migrations_changes[] = 'infoscreen schema (messages, sources, items, settings) ensured';
    }

    // Ensure foreign key constraint exists.
    $fkStmt = $db->prepare("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'users'
          AND COLUMN_NAME = 'group_id'
          AND REFERENCED_TABLE_NAME = 'user_groups'");
    $fkStmt->execute();
    $fkExists = (int)$fkStmt->fetchColumn();

    if ($fkExists === 0) {
        $db->exec("ALTER TABLE `users` ADD CONSTRAINT `fk_users_group_id` FOREIGN KEY (`group_id`) REFERENCES `user_groups` (`id`) ON DELETE SET NULL");
        $pd_migrations_changes[] = 'Added fk_users_group_id constraint';
    }

    // Ensure employees table has the new columns introduced in recent updates.
    $empCols = [
        'visible_locations' => "TEXT DEFAULT NULL",
        'allow_manual_location_change' => "TINYINT(1) NOT NULL DEFAULT 0",
        'sub_status' => "VARCHAR(100) DEFAULT NULL",
        'sub_status_type' => "VARCHAR(100) DEFAULT NULL",
        'sub_status_until' => "DATETIME DEFAULT NULL",
        'home_locatie' => "VARCHAR(100) DEFAULT NULL COMMENT 'Vaste thuislocatie — locatie wordt hiernaar teruggezet bij uitchecken'",
        'verjaardag' => "CHAR(5) DEFAULT NULL COMMENT 'MM-DD, alleen dag en maand (opt-in Vandaag jarig)'",
    ];

    foreach ($empCols as $colName => $definition) {
        $col = $db->query("SHOW COLUMNS FROM `employees` LIKE '$colName'")->fetch();
        if (!$col) {
            $db->exec("ALTER TABLE `employees` ADD COLUMN `$colName` $definition");
            $pd_migrations_changes[] = "Added employees.$colName column";
        }
    }

    // Vul home_locatie voor bestaande medewerkers die het nog niet hebben
    $db->exec("UPDATE `employees` SET `home_locatie` = `locatie` WHERE `home_locatie` IS NULL AND `locatie` IS NOT NULL AND `locatie` != ''");
    $pd_migrations_changes[] = 'Backfilled employees.home_locatie from locatie';

    // Ensure all 6 license tiers exist in the database
    $existingTiers = $db->query("SELECT tier_code FROM `license_tiers`")->fetchAll(\PDO::FETCH_COLUMN);
    $requiredTiers = [
        'enterprise' => ['Enterprise', 'Voor grote organisaties met veel locaties', 50, 300, 25, 50, 250.00, 4],
        'corporate'  => ['Corporate', 'Voor grote organisaties met veel locaties en gebruikers', 100, 500, 50, 100, 500.00, 5],
        'unlimited'  => ['Unlimited', 'Onbeperkt gebruik voor alle functionaliteit', 9999, 9999, 9999, 9999, 999.00, 6],
    ];
    $allFeatures = '{"visitor_management":true,"bhv_print":true,"sub_status":true,"kiosk_mode":true,"badge_generator":true,"bulk_actions":true,"audit_log":true}';
    foreach ($requiredTiers as $code => $tier) {
        if (!in_array($code, $existingTiers)) {
            $stmt = $db->prepare("INSERT INTO `license_tiers` (tier_code, tier_name, tier_description, max_users, max_employees, max_locations, max_departments, features, price_eur, sort_order, active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)");
            $stmt->execute([$code, $tier[0], $tier[1], $tier[2], $tier[3], $tier[4], $tier[5], $allFeatures, $tier[6], $tier[7]]);
            $pd_migrations_changes[] = "Added license tier: $code";
        }
    }

    // Ensure users.role ENUM includes employee_manager and user_manager
    $roleCol = $db->query("SHOW COLUMNS FROM `users` LIKE 'role'")->fetch();
    if ($roleCol && strpos($roleCol['Type'], 'employee_manager') === false) {
        $db->exec("ALTER TABLE `users` MODIFY `role` ENUM('user','admin','superadmin','employee_manager','user_manager') NOT NULL DEFAULT 'user'");
        $pd_migrations_changes[] = 'Added employee_manager and user_manager roles to users.role ENUM';
    }

    // Ensure config table has the continuity-key columns (domain-lock bypass for paid licenses).
    $configCols = [
        'continuity_unlocked'    => "TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Domeincheck permanent uitgeschakeld via continuity-sleutel'",
        'continuity_unlocked_at' => "DATETIME DEFAULT NULL",
        'edition'                => "VARCHAR(20) NOT NULL DEFAULT 'full' COMMENT 'full = aanmelden + infoscherm, infoscreen = alleen infoscherm (2.11.0)'",
        'privacy_org_name'       => "VARCHAR(150) DEFAULT NULL COMMENT 'Organisatie in de privacyverklaring voor bezoekers (2.21.1)'",
        'privacy_org_address'    => "VARCHAR(255) DEFAULT NULL",
        'privacy_contact_email'  => "VARCHAR(255) DEFAULT NULL",
        'privacy_contact_phone'  => "VARCHAR(50) DEFAULT NULL",
    ];
    foreach ($configCols as $colName => $definition) {
        $col = $db->query("SHOW COLUMNS FROM `config` LIKE '$colName'")->fetch();
        if (!$col) {
            $db->exec("ALTER TABLE `config` ADD COLUMN `$colName` $definition");
            $pd_migrations_changes[] = "Added config.$colName column";
        }
    }

    // Ensure the license_log table itself exists — some older installs never got
    // it created (it was introduced alongside the licensing system in 2.0.0 but,
    // on at least one customer's database, apparently never landed). Every write
    // to it already fails silently (see logLicenseAction()'s own try/catch), but
    // the migration below assumes the table exists and would otherwise abort here.
    $db->exec("CREATE TABLE IF NOT EXISTS `license_log` (
        `id`          int(11)      NOT NULL AUTO_INCREMENT,
        `license_key` varchar(100) DEFAULT NULL,
        `action`      enum('activated','deactivated','validated','failed','upgraded','expired','continuity_unlocked') NOT NULL,
        `domain`      varchar(255) DEFAULT NULL,
        `ip_address`  varchar(45)  DEFAULT NULL,
        `user_agent`  text         DEFAULT NULL,
        `details`     text         DEFAULT NULL,
        `created_at`  datetime     DEFAULT current_timestamp(),
        PRIMARY KEY (`id`),
        KEY `idx_license_key` (`license_key`),
        KEY `idx_action`      (`action`),
        KEY `idx_created_at`  (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pd_migrations_changes[] = 'license_log table ensured';

    // Ensure license_log.action ENUM includes continuity_unlocked
    $actionCol = $db->query("SHOW COLUMNS FROM `license_log` LIKE 'action'")->fetch();
    if ($actionCol && strpos($actionCol['Type'], 'continuity_unlocked') === false) {
        $db->exec("ALTER TABLE `license_log` MODIFY `action` ENUM('activated','deactivated','validated','failed','upgraded','expired','continuity_unlocked') NOT NULL");
        $pd_migrations_changes[] = 'Added continuity_unlocked to license_log.action ENUM';
    }

    if (count($pd_migrations_changes) > 0) {
        $pd_migrations_status = 'Migraties toegepast';
    }

    // Log the migration run in the audit log. 2.23.0: once per version (the dashboard runs this on every
    // visit, which used to add a row each time); older "every visit" rows are removed at the same time.
    try {
        if (!defined('PD_CURRENT_VERSION') && is_file(__DIR__ . '/version.php')) require_once __DIR__ . '/version.php';
        $versionTag = defined('PD_CURRENT_VERSION') ? (string)PD_CURRENT_VERSION : 'unknown';
        $seen = $db->prepare("SELECT COUNT(*) FROM employee_audit WHERE action = 'MIGRATION' AND old_value = ?");
        $seen->execute([$versionTag]);
        if ((int)$seen->fetchColumn() === 0) {
            $details = count($pd_migrations_changes) > 0
                ? implode('; ', $pd_migrations_changes)
                : 'No changes needed';

            $stmt = $db->prepare("INSERT INTO employee_audit (employee_id, action, field_changed, old_value, new_value, changed_by, ip_address, user_agent) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                null,
                'MIGRATION',
                'schema',
                $versionTag,
                $details,
                $_SESSION['user_id'] ?? null,
                $_SERVER['REMOTE_ADDR'] ?? null,
                isset($_SERVER['HTTP_USER_AGENT']) ? mb_substr((string)$_SERVER['HTTP_USER_AGENT'], 0, 255) : null,
            ]);
            $db->exec("DELETE FROM employee_audit WHERE action = 'MIGRATION' AND old_value IS NULL");
        }
    } catch (Throwable $e) {
        // Ignore audit failures; keep migrations silent.
    }

} catch (Throwable $e) {
    // Keep migrations silent for end users; log errors for debugging.
    error_log('migrations.php error: ' . $e->getMessage());
    $pd_migrations_status = 'Migratie fout (zie logs)';
}
