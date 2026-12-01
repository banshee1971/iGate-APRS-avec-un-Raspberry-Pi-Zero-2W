<?php
// Répertoire des radioamateurs (liste publique ISDE Canada), téléchargé par
// aprs-apply-config callbook-update dans /var/lib/aprs-igate/callbook.db.
// L'indicatif est cherché sans SSID : VE2ABC-9 -> VE2ABC.
require_once __DIR__ . '/settings.php';

const APRS_CALLBOOK_DB     = APRS_STATE_DIR . '/callbook.db';
const APRS_CALLBOOK_STATUS = APRS_STATE_DIR . '/callbook.json';

/** ['name', 'city', 'prov', 'club'] ou null si l'indicatif n'est pas dans le répertoire. */
function aprs_callbook($call) {
    static $db = false, $cache = [];
    $base = strtoupper(explode('-', trim((string)$call))[0]);
    if (!preg_match('/^[A-Z0-9]{3,8}$/', $base)) return null;
    if (array_key_exists($base, $cache)) return $cache[$base];
    if ($db === false) {
        $db = null;
        if (is_readable(APRS_CALLBOOK_DB)) {
            try {
                $db = new SQLite3(APRS_CALLBOOK_DB, SQLITE3_OPEN_READONLY);
                $db->busyTimeout(2000);
            } catch (Exception $e) {
                $db = null;
            }
        }
    }
    $cache[$base] = null;
    if ($db) {
        $stmt = $db->prepare('SELECT name, city, prov, club FROM hams WHERE call = ?');
        if ($stmt) {
            $stmt->bindValue(1, $base);
            $res = $stmt->execute();
            $row = $res ? $res->fetchArray(SQLITE3_ASSOC) : false;
            if ($row) $cache[$base] = $row;
        }
    }
    return $cache[$base];
}

/** « Jacques Sauvé · Trois-Rivieres (QC) », ou '' si inconnu. */
function aprs_callbook_label($call, $with_city = true) {
    $r = aprs_callbook($call);
    if (!$r) return '';
    $label = ($r['club'] ? '📻 ' : '') . $r['name'];
    if ($with_city) {
        $where = trim($r['city'] . ($r['prov'] !== '' ? ' (' . $r['prov'] . ')' : ''));
        if ($where !== '') $label .= ' · ' . $where;
    }
    return $label;
}

/** HTML : nom en petit à côté d'un indicatif (vide si inconnu). */
function aprs_callbook_html($call, $with_city = true) {
    $label = aprs_callbook_label($call, $with_city);
    return $label === '' ? '' : '<span class="ham-name" title="' . th('Répertoire des radioamateurs (ISDE Canada)') . '">' . h($label) . '</span>';
}

/** État du dernier téléchargement (callbook.json), [] si jamais fait. */
function aprs_callbook_status() {
    $s = is_readable(APRS_CALLBOOK_STATUS) ? json_decode((string)file_get_contents(APRS_CALLBOOK_STATUS), true) : null;
    return is_array($s) ? $s : [];
}
