<?php
/**
 * edition.php
 * Upload naar: /includes/edition.php
 *
 * Which edition this installation is (2.11.0), stored in config.edition:
 *   'full'       = PeopleDisplay: aanmelden (check-in) + infoscherm (every installation before 2.11.0)
 *   'infoscreen' = alleen infoscherm (narrowcasting): no employees, check-in, visitors, badges or BHV
 * One codebase: pages and menus ask pd_infoscreen_only() what to show.
 */

const PD_EDITIONS = [
    'full'       => ['PeopleDisplay (aanmelden + infoscherm)', 'Medewerkers checken in en uit, met bezoekers, badges, BHV en het infoscherm.'],
    'infoscreen' => ['Alleen infoscherm', 'Narrowcasting: berichten, nieuws, weer, agenda en huisstijl op schermen. Zonder medewerkers en aanmeldscherm.'],
];

function pd_edition(?PDO $db = null): string
{
    static $edition = null;
    if ($edition !== null) return $edition;
    if ($db === null) {
        global $db;
    }
    $edition = 'full';
    if ($db instanceof PDO) {
        try {
            $v = $db->query("SELECT edition FROM config WHERE id = 1")->fetchColumn();
            if (is_string($v) && isset(PD_EDITIONS[$v])) $edition = $v;
        } catch (\Throwable $e) {
            // column not migrated yet: full edition
        }
    }
    return $edition;
}

function pd_infoscreen_only(?PDO $db = null): bool
{
    return pd_edition($db) === 'infoscreen';
}

/**
 * Start page after login in the edition "Alleen infoscherm" (2.18.0). Admins go to the dashboard,
 * users with infoscreen rights (redacteur, hoofdredacteur) to the welcome page with the Infoscherm
 * tile, and every other user is a screen account: straight to the infoscreen of its locations.
 */
function pd_infoscreen_only_start(PDO $db, int $userId, string $role): string
{
    if (in_array($role, ['admin', 'superadmin'], true)) return 'admin/dashboard.php';
    try {
        require_once __DIR__ . '/infoscreen.php';
        if (pd_infoscreen_scope($db, $userId) !== null) return 'frontpage.php';
    } catch (\Throwable $e) {
        return 'frontpage.php';
    }
    return 'infoscherm.php';
}

/** Change the edition (SuperAdmin, Systeemconfiguratie). Nothing is deleted: the modules are only hidden. */
function pd_edition_set(PDO $db, string $edition): bool
{
    if (!isset(PD_EDITIONS[$edition])) return false;
    $db->prepare("UPDATE config SET edition = ? WHERE id = 1")->execute([$edition]);
    return true;
}
