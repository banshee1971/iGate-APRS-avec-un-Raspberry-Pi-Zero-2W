<?php
// Onglet « BBS » : messages et bulletins APRS reçus, dans toute la base.
//
// Une radio réémet un message jusqu'à recevoir un accusé de réception (ack),
// et un même paquet peut arriver par plusieurs digipeaters : les copies sont
// regroupées (même expéditeur, destinataire, numéro et texte). Un message est
// marqué « reçu » quand l'accusé du destinataire a été entendu.
require_once __DIR__ . '/settings.php';

const APRS_BBS_PERIODS = [1 => 'Dernières 24 heures', 3 => '3 derniers jours', 7 => '7 derniers jours',
                          30 => '30 derniers jours', 0 => 'Toute la base'];
const APRS_BBS_MAX_ROWS = 3000;   // paquets lus au maximum (avant regroupement)

/** Indicatif tapé dans un filtre : majuscules, sans espaces ; '' si invalide. */
function aprs_bbs_call($v) {
    $v = strtoupper(preg_replace('/\s+/', '', (string)$v));
    return preg_match('/^[A-Z0-9]{1,9}(-[A-Z0-9]{1,2})?\*?$/', $v) ? $v : '';
}

/**
 * Condition SQL pour un indicatif : « VE2ABC » = VE2ABC et toutes ses stations
 * (VE2ABC-7, -9...), « VE2ABC-9 » = exactement celle-là, « VE2ABC* » = préfixe.
 */
function aprs_bbs_call_sql($expr, $call, array &$params) {
    if (substr($call, -1) === '*') {
        $params[] = substr($call, 0, -1) . '%';
        return "$expr LIKE ?";
    }
    if (strpos($call, '-') !== false) {
        $params[] = $call;
        return "$expr = ?";
    }
    $params[] = $call;
    $params[] = $call . '-%';
    return "($expr = ? OR $expr LIKE ?)";
}

/**
 * Messages regroupés, du plus récent au plus ancien.
 * $kind : 'messages' (personnels), 'bulletins' ou 'all'.
 * $both : avec un expéditeur ET un destinataire, inclure aussi les réponses.
 */
function aprs_bbs_messages(SQLite3 $db, $to, $from, $days, $kind, $both) {
    $mto = "upper(trim(json_extract(decoded_info, '$.message.to')))";
    $where = ["json_extract(decoded_info, '$.type') = 'message'"];
    $params = [];
    if ($days > 0) {
        $where[] = "timestamp > datetime('now', ?)";
        $params[] = '-' . intval($days) . ' days';
    }
    if ($kind === 'bulletins') {
        $where[] = "json_extract(decoded_info, '$.message.kind') = 'bulletin'";
    } elseif ($kind === 'messages') {
        // les accusés sont lus aussi : ils servent à marquer les messages « reçus »
        $where[] = "json_extract(decoded_info, '$.message.kind') IN ('message', 'ack', 'rej')";
    } else {
        $where[] = "json_extract(decoded_info, '$.message.kind') IN ('message', 'ack', 'rej', 'bulletin')";
    }
    if ($to !== '' && $from !== '' && $both) {
        $p1 = []; $p2 = [];
        $a = aprs_bbs_call_sql($mto, $to, $p1) . ' AND ' . aprs_bbs_call_sql('callsign', $from, $p1);
        $b = aprs_bbs_call_sql($mto, $from, $p2) . ' AND ' . aprs_bbs_call_sql('callsign', $to, $p2);
        $where[] = "(($a) OR ($b))";
        $params = array_merge($params, $p1, $p2);
    } else {
        if ($to !== '') {
            // les accusés envoyés PAR le destinataire sont gardés pour marquer ses messages reçus
            $p = [];
            $cond = aprs_bbs_call_sql($mto, $to, $p);
            $p2 = [];
            $ack = "json_extract(decoded_info, '$.message.kind') IN ('ack', 'rej') AND " . aprs_bbs_call_sql('callsign', $to, $p2);
            $where[] = "($cond OR ($ack))";
            $params = array_merge($params, $p, $p2);
        }
        if ($from !== '') {
            $p = [];
            $cond = aprs_bbs_call_sql('callsign', $from, $p);
            $p2 = [];
            $ack = "json_extract(decoded_info, '$.message.kind') IN ('ack', 'rej') AND " . aprs_bbs_call_sql($mto, $from, $p2);
            $where[] = "($cond OR ($ack))";
            $params = array_merge($params, $p, $p2);
        }
    }
    $sql = "SELECT CAST(strftime('%s', timestamp) AS INTEGER) AS ts, datetime(timestamp, 'localtime') AS lt,
                   callsign, decoded_info FROM packets
            WHERE " . implode(' AND ', $where) . " ORDER BY timestamp DESC LIMIT " . APRS_BBS_MAX_ROWS;
    $stmt = $db->prepare($sql);
    if (!$stmt) return [null, 0];
    foreach ($params as $i => $v) $stmt->bindValue($i + 1, $v);
    $res = $stmt->execute();
    if (!$res) return [null, 0];

    $msgs = [];
    $acks = [];      // "expéditeur de l'ack|destinataire de l'ack|numéro" => [heure, 'ack'|'rej']
    $read = 0;
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        $read++;
        $d = json_decode((string)$row['decoded_info'], true);
        $m = $d['message'] ?? null;
        if (!is_array($m)) continue;
        $from_call = strtoupper((string)$row['callsign']);
        $to_call = strtoupper(trim((string)($m['to'] ?? '')));
        $k = (string)($m['kind'] ?? 'message');
        if ($k === 'ack' || $k === 'rej') {
            if (preg_match('/^(ack|rej)([A-Za-z0-9]{1,5})/', (string)($m['text'] ?? ''), $am)) {
                $key = $to_call . '|' . $from_call . '|' . $am[2];   // l'ack remonte vers l'expéditeur du message
                if (!isset($acks[$key])) $acks[$key] = [(string)$row['lt'], $k];
            }
            continue;
        }
        $text = (string)($m['text'] ?? '');
        $id = (string)($m['id'] ?? '');
        $key = $from_call . '|' . $to_call . '|' . $id . '|' . $text;
        if (!isset($msgs[$key])) {
            $msgs[$key] = ['from' => $from_call, 'to' => $to_call, 'text' => $text, 'id' => $id, 'kind' => $k,
                           'first' => (int)$row['ts'], 'first_lt' => (string)$row['lt'], 'last_lt' => (string)$row['lt'],
                           'copies' => 0, 'ack' => null];
        }
        $msgs[$key]['copies']++;
        if ((int)$row['ts'] <= $msgs[$key]['first']) {      // lignes du plus récent au plus ancien
            $msgs[$key]['first'] = (int)$row['ts'];
            $msgs[$key]['first_lt'] = (string)$row['lt'];
        }
    }
    foreach ($msgs as &$msg) {
        if ($msg['id'] !== '' && isset($acks[$msg['from'] . '|' . $msg['to'] . '|' . $msg['id']])) {
            $msg['ack'] = $acks[$msg['from'] . '|' . $msg['to'] . '|' . $msg['id']];
        }
    }
    unset($msg);
    // le plus récent en premier (heure de la première réception de chaque message)
    $list = array_values($msgs);
    usort($list, function ($a, $b) { return $b['first'] - $a['first']; });
    return [$list, $read];
}
