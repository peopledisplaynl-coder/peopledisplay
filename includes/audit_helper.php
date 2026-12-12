<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * Audit log (2.23.0): één plek om een wijziging vast te leggen in de tabel employee_audit.
 *
 * - Wat wordt vastgelegd: wie (changed_by = ingelogde gebruiker), wanneer, welk IP-adres (alleen
 *   REMOTE_ADDR), welk apparaat, en per veld de oude en nieuwe waarde.
 * - Aan wie hoort de regel: bij een medewerker staat zijn employee_id in de kolom employee_id, bij
 *   een gebruiker USER_<id>, bij een locatie LOCATION_<id> en bij een afdeling DEPARTMENT_<id>.
 * - Een mislukte audit-regel mag nooit de eigenlijke actie laten mislukken: alles hier vangt fouten af.
 * - Wachtwoorden en andere geheimen komen NOOIT in oude/nieuwe waarde; log alleen dat het veld is gewijzigd.
 * - Bewaartermijn: statuswijzigingen 90 dagen, alle andere regels 2 jaar (pd_audit_purge).
 */

if (!defined('PD_AUDIT_KEEP_STATUS_DAYS')) define('PD_AUDIT_KEEP_STATUS_DAYS', 90);
if (!defined('PD_AUDIT_KEEP_OTHER_DAYS'))  define('PD_AUDIT_KEEP_OTHER_DAYS', 730);
if (!defined('PD_SESSIONS_KEEP_DAYS'))     define('PD_SESSIONS_KEEP_DAYS', 30);

/** Waarde als korte tekst voor in het logboek (null blijft null). */
function pd_audit_text($value): ?string
{
    if ($value === null) return null;
    if (is_bool($value)) return $value ? '1' : '0';
    if (is_array($value)) $value = json_encode($value, JSON_UNESCAPED_UNICODE);
    $s = (string)$value;
    return mb_strlen($s) > 500 ? mb_substr($s, 0, 497) . '...' : $s;
}

/**
 * Eén regel in het logboek.
 *
 * @param string|null $entityId   employee_id, USER_<id>, LOCATION_<id> of DEPARTMENT_<id>
 * @param int|null|false $by      wie het deed; standaard de ingelogde gebruiker, null = systeem
 */
function pd_audit(PDO $db, ?string $entityId, string $action, ?string $field = null, $old = null, $new = null, $by = false): bool
{
    try {
        if ($by === false) {
            $by = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
        }
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? mb_substr((string)$_SERVER['HTTP_USER_AGENT'], 0, 255) : null;
        $stmt = $db->prepare(
            "INSERT INTO employee_audit (employee_id, action, field_changed, old_value, new_value, changed_by, ip_address, user_agent)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        return $stmt->execute([
            $entityId, $action, $field,
            pd_audit_text($old), pd_audit_text($new),
            $by, $ip !== null ? mb_substr((string)$ip, 0, 45) : null, $ua,
        ]);
    } catch (Throwable $e) {
        error_log('Audit log failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * Vergelijkt twee rijen en logt per gewijzigd veld één regel. Geeft het aantal gelogde velden terug.
 * Waarden worden als tekst vergeleken, zodat 1 en "1" of null en "" niet als wijziging tellen.
 *
 * @param array<string,string> $fields  kolomnaam => leesbare veldnaam in het logboek (of dezelfde)
 */
function pd_audit_diff(PDO $db, string $entityId, array $old, array $new, array $fields, string $action = 'UPDATE'): int
{
    $n = 0;
    foreach ($fields as $col => $label) {
        if (is_int($col)) { $col = $label; }
        $a = $old[$col] ?? null;
        $b = $new[$col] ?? null;
        $sa = $a === null ? '' : (string)$a;
        $sb = $b === null ? '' : (string)$b;
        if ($sa === $sb) continue;
        if (pd_audit($db, $entityId, $action, $label, $a, $b)) $n++;
    }
    return $n;
}

/** Naam van een gebruiker voor in het logboek; 'Systeem' als er geen is. */
function pd_audit_user_label(PDO $db, $userId): string
{
    static $cache = [];
    if (empty($userId)) return 'Systeem';
    $userId = (int)$userId;
    if (!isset($cache[$userId])) {
        try {
            $s = $db->prepare("SELECT display_name, username FROM users WHERE id = ? LIMIT 1");
            $s->execute([$userId]);
            $u = $s->fetch(PDO::FETCH_ASSOC);
            $cache[$userId] = $u ? (($u['display_name'] ?: $u['username'])) : 'Verwijderde gebruiker #' . $userId;
        } catch (Throwable $e) {
            $cache[$userId] = 'Gebruiker #' . $userId;
        }
    }
    return $cache[$userId];
}

/**
 * Ruimt oude regels op: statuswijzigingen na 90 dagen, de rest na 2 jaar, en inactieve sessies in
 * user_sessions na 30 dagen. Geeft de aantallen terug. Veilig om vaak aan te roepen.
 *
 * @return array{status:int,other:int,sessions:int}
 */
function pd_audit_purge(PDO $db): array
{
    $out = ['status' => 0, 'other' => 0, 'sessions' => 0];
    try {
        $s = $db->prepare("DELETE FROM employee_audit WHERE action IN ('STATUS_CHANGE', 'MIGRATION') AND created_at < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT 5000");
        $s->execute([PD_AUDIT_KEEP_STATUS_DAYS]);
        $out['status'] = $s->rowCount();
        $s = $db->prepare("DELETE FROM employee_audit WHERE action NOT IN ('STATUS_CHANGE', 'MIGRATION') AND created_at < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT 5000");
        $s->execute([PD_AUDIT_KEEP_OTHER_DAYS]);
        $out['other'] = $s->rowCount();
    } catch (Throwable $e) {
        error_log('Audit purge failed: ' . $e->getMessage());
    }
    try {
        $s = $db->prepare("DELETE FROM user_sessions WHERE last_activity < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT 5000");
        $s->execute([PD_SESSIONS_KEEP_DAYS]);
        $out['sessions'] = $s->rowCount();
    } catch (Throwable $e) {
        // tabel ontbreekt: niets te wissen
    }
    return $out;
}

/** Af en toe (gemiddeld 1 op 50 aanroepen) opruimen, zodat het ook zonder cronjob gebeurt. */
function pd_audit_purge_sometimes(PDO $db): void
{
    if (mt_rand(1, 50) === 1) pd_audit_purge($db);
}

/** De velden van een medewerker die bij een statuswijziging bijgehouden worden. */
function pd_audit_employee_state(PDO $db, string $employeeId): ?array
{
    try {
        $s = $db->prepare("SELECT status, sub_status, locatie FROM employees WHERE employee_id = ? LIMIT 1");
        $s->execute([$employeeId]);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Legt een statuswijziging vast: per veld dat echt veranderd is (status, sub_status, locatie) één regel.
 * $new heeft dezelfde sleutels als $old; ontbreekt een sleutel, dan telt dat veld niet mee.
 */
function pd_audit_status_change(PDO $db, string $employeeId, ?array $old, array $new, $by = false): int
{
    if ($old === null) return 0;
    $n = 0;
    foreach (['status', 'sub_status', 'locatie'] as $col) {
        if (!array_key_exists($col, $new)) continue;
        $a = $old[$col] ?? null;
        $b = $new[$col];
        if (($a === null ? '' : (string)$a) === ($b === null ? '' : (string)$b)) continue;
        if (pd_audit($db, $employeeId, 'STATUS_CHANGE', $col, $a, $b, $by)) $n++;
    }
    return $n;
}
