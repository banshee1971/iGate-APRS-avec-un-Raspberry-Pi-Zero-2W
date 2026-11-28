<?php
// Configuration (réglages modifiables dans /admin)
require __DIR__ . '/lib/settings.php';
require __DIR__ . '/lib/packets.php';
require __DIR__ . '/lib/map_tracker.php';
require __DIR__ . '/lib/sdr.php';
$S = aprs_load_settings();
aprs_lang();   // choisit la langue (et pose le cookie ?lang=) avant toute sortie
$db_path = APRS_DB_PATH;
$db = new SQLite3($db_path);

// Récupération des paramètres
$tab = isset($_GET['tab']) ? $_GET['tab'] : 'packets';
$filter_date = isset($_GET['date']) ? $_GET['date'] : date('Y-m-d');
$filter_callsign = isset($_GET['callsign']) ? strtoupper(trim($_GET['callsign'])) : '';
$limit = isset($_GET['limit']) ? $_GET['limit'] : 'all';
// Groupe de favoris (choisi dans la page, membres envoyés par le navigateur)
$filter_group = isset($_GET['group']) ? substr(trim((string)$_GET['group']), 0, 30) : '';
$filter_calls = [];
if ($filter_group !== '') {
    foreach (explode(',', strtoupper((string)($_GET['calls'] ?? ''))) as $c) {
        $c = trim($c);
        if (preg_match('/^[A-Z0-9]{1,9}(-[A-Z0-9]{1,2})?\*?$/', $c)) $filter_calls[] = $c;
    }
    $filter_calls = array_slice(array_values(array_unique($filter_calls)), 0, 200);
}
$map_hours = isset($_GET['hours']) ? intval($_GET['hours']) : intval($S['map_default_hours']);

// Statistiques globales
$stats = $db->query("SELECT 
    COUNT(*) as total,
    COUNT(DISTINCT callsign) as unique_calls,
    COUNT(CASE WHEN latitude IS NOT NULL AND longitude IS NOT NULL THEN 1 END) as with_position,
    date(MIN(timestamp), 'localtime') as first_packet,
    date(MAX(timestamp), 'localtime') as last_packet
    FROM packets")->fetchArray();

/** Conditions WHERE des filtres de la liste (date, indicatif, groupe). */
function packets_where($filter_date, $filter_callsign, $filter_group, array $filter_calls) {
    $sql = '';
    $params = [];
    if ($filter_date) {
        $sql .= " AND date(timestamp, 'localtime') = ?";
        $params[] = $filter_date;
    }
    if ($filter_callsign) {
        $sql .= " AND callsign LIKE ?";
        $params[] = '%' . $filter_callsign . '%';
    }
    if ($filter_group !== '') {
        if (!$filter_calls) {
            $sql .= ' AND 0';                    // groupe vide : rien à afficher
        } else {
            $or = [];
            foreach ($filter_calls as $c) {
                if (substr($c, -1) === '*') {    // VE2ABC* = toutes les stations de VE2ABC
                    $or[] = 'callsign LIKE ?';
                    $params[] = substr($c, 0, -1) . '%';
                } else {
                    $or[] = 'callsign = ?';
                    $params[] = $c;
                }
            }
            $sql .= ' AND (' . implode(' OR ', $or) . ')';
        }
    }
    return [$sql, $params];
}

// Fonction pour récupérer les paquets
function get_packets($db, $filter_date, $filter_callsign, $limit, $filter_group = '', array $filter_calls = []) {
    [$where, $params] = packets_where($filter_date, $filter_callsign, $filter_group, $filter_calls);
    $sql = "SELECT id, datetime(timestamp, 'localtime') as timestamp, callsign, raw_packet, decoded_info, latitude, longitude
            FROM packets WHERE 1=1" . $where;

    $sql .= " ORDER BY timestamp DESC";
    
    if ($limit === '10') {
        $sql .= " LIMIT 10";
    }
    
    $stmt = $db->prepare($sql);
    foreach ($params as $i => $param) {
        $stmt->bindValue($i + 1, $param);
    }
    
    return $stmt->execute();
}

// Fonction pour récupérer les positions pour la carte
function get_map_positions($db, $hours) {
    $sql = "SELECT 
                callsign,
                latitude,
                longitude,
                datetime(MAX(timestamp), 'localtime') as last_seen,
                COUNT(*) as packet_count,
                decoded_info
            FROM packets 
            WHERE latitude IS NOT NULL 
                AND longitude IS NOT NULL
                AND timestamp > datetime('now', '-' || ? || ' hours')
            GROUP BY callsign, latitude, longitude
            ORDER BY last_seen DESC";
    
    $stmt = $db->prepare($sql);
    $stmt->bindValue(1, $hours);
    return $stmt->execute();
}

// Récupération des données selon l'onglet
if ($tab === 'packets') {
    $result = get_packets($db, $filter_date, $filter_callsign, $limit, $filter_group, $filter_calls);

    [$count_where, $count_params] = packets_where($filter_date, $filter_callsign, $filter_group, $filter_calls);
    $count_sql = "SELECT COUNT(*) as total FROM packets WHERE 1=1" . $count_where;
    $count_stmt= $db->prepare($count_sql);
    foreach ($count_params as $i => $param) {
        $count_stmt->bindValue($i + 1, $param);
    }
    $total_packets = $count_stmt->execute()->fetchArray()['total'];
}
// Onglet Carte : les positions sont chargées par la page via map-data.php
?>
<!DOCTYPE html>
<html lang="<?php echo h(aprs_lang()); ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo h(aprs_title($S)); ?></title>
    <?php echo aprs_leaflet_tags(); ?>
    <?php echo aprs_i18n_js(); ?>
    <?php echo aprs_map_tracker_css(); ?>
    <script src="/assets/aprs-groups.js?v=1"></script>
    <style>
        .pk-groupbar { margin-top: 12px; display: flex; flex-direction: column; gap: 8px; }
        .pk-chips { display: flex; flex-wrap: wrap; gap: 6px; }
        .pk-chip { background: #e8eaf6; color: #283593; border-radius: 12px; padding: 3px 4px 3px 10px; font-size: 0.9em; font-weight: 600; }
        .pk-chip button { border: none; background: none; color: #5c6bc0; cursor: pointer; font-size: 1.1em; padding: 0 4px; }
        .pk-chip button:hover { color: #c62828; }
        .pk-star { border: none; background: none; cursor: pointer; font-size: 1.15em; color: #9e9e9e; padding: 0 2px; vertical-align: middle; }
        .pk-star.on { color: #f9a825; }
        .pk-star:hover { color: #f57f17; }
    </style>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            padding: 20px;
        }
        
        .container {
            max-width: 1400px;
            margin: 0 auto;
        }
        
        .header {
            background: white;
            padding: 20px 30px;
            border-radius: 10px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.1);
            margin-bottom: 20px;
        }
        
        .header h1 {
            color: #333;
            font-size: 2em;
            margin-bottom: 5px;
        }
        
        .header-top {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 15px;
        }

        .admin-link {
            color: #667eea;
            text-decoration: none;
            font-weight: 500;
            white-space: nowrap;
        }

        .header-links {
            display: flex;
            align-items: center;
            gap: 15px;
            white-space: nowrap;
        }

        .lang-switch {
            font-size: 0.85em;
            color: #888;
        }

        .lang-switch a {
            color: inherit;
            text-decoration: none;
        }

        .lang-switch a:hover {
            text-decoration: underline;
        }

        .setup-banner {
            background: #fff3cd;
            padding: 15px 20px;
            border-radius: 10px;
            margin-bottom: 20px;
            border-left: 4px solid #ffc107;
            color: #856404;
        }

        .setup-banner a {
            color: #667eea;
            font-weight: bold;
        }

        .header .subtitle {
            color: #666;
            font-size: 1.1em;
        }
        
        .stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 15px;
            margin-bottom: 20px;
        }
        
        .stat-card {
            background: white;
            padding: 20px;
            border-radius: 10px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.1);
            text-align: center;
        }
        
        .stat-card .value {
            font-size: 2em;
            font-weight: bold;
            color: #667eea;
            margin-bottom: 5px;
        }
        
        .stat-card .value.sdr-name { font-size: 1.15em; line-height: 1.3; padding: 6px 0; word-break: break-word; }
        .sdr-ok .value.sdr-name { color: #2e7d32; }
        .sdr-bad .value.sdr-name { color: #c62828; }
        .sdr-bad { border: 2px solid #ef9a9a; }
        .sdr-detail { font-size: 0.85em; color: #999; }
        .stat-card .label {
            color: #666;
            font-size: 0.9em;
        }
        
        .tabs {
            background: white;
            padding: 0;
            border-radius: 10px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.1);
            margin-bottom: 20px;
            overflow: hidden;
        }
        
        .tab-buttons {
            display: flex;
            background: #f8f9fa;
            border-bottom: 2px solid #ddd;
        }
        
        .tab-button {
            flex: 1;
            padding: 15px 20px;
            background: transparent;
            border: none;
            font-size: 1em;
            cursor: pointer;
            transition: all 0.3s;
            color: #666;
            font-weight: 500;
            text-decoration: none;
            text-align: center;
        }
        
        .tab-button:hover {
            background: #e9ecef;
        }
        
        .tab-button.active {
            background: white;
            color: #667eea;
            border-bottom: 3px solid #667eea;
        }
        
        .tab-content {
            padding: 20px 30px;
        }
        
        .filters {
            margin-bottom: 20px;
        }
        
        .filters h2 {
            margin-bottom: 15px;
            color: #333;
        }
        
        .filter-row {
            display: flex;
            gap: 15px;
            flex-wrap: wrap;
            align-items: flex-end;
        }
        
        .filter-group {
            flex: 1;
            min-width: 200px;
        }
        
        .filter-group label {
            display: block;
            margin-bottom: 5px;
            color: #555;
            font-weight: 500;
        }
        
        .filter-group input,
        .filter-group select {
            width: 100%;
            padding: 10px;
            border: 2px solid #ddd;
            border-radius: 5px;
            font-size: 1em;
            transition: border-color 0.3s;
        }
        
        .filter-group input:focus,
        .filter-group select:focus {
            outline: none;
            border-color: #667eea;
        }
        
        .btn {
            padding: 10px 25px;
            background: #667eea;
            color: white;
            border: none;
            border-radius: 5px;
            font-size: 1em;
            cursor: pointer;
            transition: background 0.3s;
            text-decoration: none;
            display: inline-block;
        }
        
        .btn:hover {
            background: #5568d3;
        }
        
        .btn-secondary {
            background: #6c757d;
        }
        
        .btn-secondary:hover {
            background: #5a6268;
        }
        
        .packet-count {
            color: #666;
            margin-bottom: 15px;
            font-size: 0.95em;
        }
        
        .packet-list {
            max-height: 600px;
            overflow-y: auto;
        }
        
        .packet-item {
            border-left: 4px solid #667eea;
            padding: 15px;
            margin-bottom: 10px;
            background: #f8f9fa;
            border-radius: 5px;
            transition: transform 0.2s;
        }
        
        .packet-item:hover {
            transform: translateX(5px);
            background: #e9ecef;
        }
        
        .packet-header {
            display: flex;
            justify-content: space-between;
            margin-bottom: 8px;
            font-weight: 500;
        }
        
        .packet-callsign {
            color: #667eea;
            font-size: 1.1em;
            font-weight: bold;
        }
        
        .packet-time {
            color: #666;
            font-size: 0.9em;
        }
        
        .packet-raw {
            font-family: 'Courier New', monospace;
            font-size: 0.85em;
            color: #333;
            background: white;
            padding: 10px;
            border-radius: 3px;
            overflow-x: auto;
            white-space: pre-wrap;
            word-wrap: break-word;
        }
        
        .position-badge {
            display: inline-block;
            background: #28a745;
            color: white;
            padding: 2px 8px;
            border-radius: 3px;
            font-size: 0.8em;
            margin-left: 10px;
        }
        
        .packet-callsign { text-decoration: none; }
        .pk-emoji { font-size: 1.3em; margin-right: 4px; }
        .pk-tag { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 0.78em; font-weight: 600; margin-left: 6px; vertical-align: middle; }
        .pk-type { background: #e8eaf6; color: #3949ab; }
        .pk-direct { background: #e8f5e9; color: #2e7d32; }
        .pk-via { background: #fff3e0; color: #e65100; }
        .pk-lines { line-height: 1.7; color: #333; margin-bottom: 6px; }
        .pk-muted { color: #888; font-size: 0.9em; }
        .pk-msg { font-weight: 600; color: #4a148c; }
        .pk-comment { font-style: italic; color: #444; }
        .pk-maplink { color: #667eea; font-weight: 500; text-decoration: none; white-space: nowrap; }
        .pk-raw summary { cursor: pointer; color: #888; font-size: 0.85em; }
        .pk-raw .packet-raw { margin-top: 6px; }
        .pk-weather { border-left-color: #29b6f6; }
        .pk-message { border-left-color: #ab47bc; }
        .pk-object { border-left-color: #ffa726; }
        .pk-status { border-left-color: #90a4ae; }
        .aprs-sym { display: inline-block; width: 24px; height: 24px; background-size: 384px 144px;
                    background-repeat: no-repeat; vertical-align: middle; position: relative; margin-right: 4px; }
        .aprs-sym i { position: absolute; inset: 0; background-image: url(/vendor/aprs-symbols/aprs-symbols-24-2@2x.png);
                      background-size: 384px 144px; background-repeat: no-repeat; }
        .station-icon .aprs-sym { margin: 0; filter: drop-shadow(0 1px 1px rgba(0,0,0,.4)); }
        .station-emoji { font-size: 22px; line-height: 22px; text-align: center; filter: drop-shadow(0 1px 1px rgba(0,0,0,.5)); }

        .no-packets {
            text-align: center;
            padding: 40px;
            color: #666;
            font-size: 1.1em;
        }
        
        #map {
            width: 100%;
            height: 600px;
            border-radius: 5px;
            margin-top: 20px;
        }
        
        .map-info {
            background: #e7f3ff;
            padding: 15px;
            border-radius: 5px;
            margin-bottom: 15px;
            border-left: 4px solid #2196F3;
        }
        
        .map-info strong {
            color: #1976D2;
        }
        
        #offline-warning {
            display: none;
            background: #fff3cd;
            padding: 15px;
            border-radius: 5px;
            margin-bottom: 15px;
            border-left: 4px solid #ffc107;
            color: #856404;
        }
        
        #offline-warning a {
            color: #667eea;
            font-weight: bold;
            text-decoration: underline;
        }
        
        .offline-mode-btn {
            text-align: center;
            margin-bottom: 15px;
        }
        
        @media (max-width: 768px) {
            .filter-row {
                flex-direction: column;
            }
            
            .filter-group {
                width: 100%;
            }
            
            .tab-buttons {
                flex-direction: column;
            }
        }
    </style>
</head>
<body>
    <div class="container">
        <!-- En-tête -->
        <div class="header">
            <div class="header-top">
                <h1>📡 <?php echo h(aprs_title($S)); ?></h1>
                <div class="header-links">
                    <?php echo aprs_lang_switch(); ?>
                    <a href="/admin/" class="admin-link">⚙️ <?php echo th('Configuration'); ?></a>
                </div>
            </div>
            <div class="subtitle"><?php echo h(t($S['web_subtitle'])); ?></div>
        </div>

        <?php if (!aprs_is_configured($S)): ?>
        <div class="setup-banner">
            👋 <?php echo th('Votre iGate n\'est pas encore configuré.'); ?> <a href="/admin/"><?php echo th('Ouvrez la page de configuration'); ?></a> <?php echo th('pour entrer votre indicatif et votre position.'); ?>
        </div>
        <?php endif; ?>

        <!-- Statistiques -->
        <div class="stats">
            <div class="stat-card">
                <div class="value"><?php echo number_format($stats['total']); ?></div>
                <div class="label"><?php echo th('Paquets totaux'); ?></div>
            </div>
            <div class="stat-card">
                <div class="value"><?php echo number_format($stats['unique_calls']); ?></div>
                <div class="label"><?php echo th('Indicatifs uniques'); ?></div>
            </div>
            <div class="stat-card">
                <div class="value"><?php echo number_format($stats['with_position']); ?></div>
                <div class="label"><?php echo th('Avec position'); ?></div>
            </div>
            <div class="stat-card">
                <div class="value"><?php echo $stats['last_packet']; ?></div>
                <div class="label"><?php echo th('Dernier paquet'); ?></div>
            </div>
            <?php
                // Même information que « Dongle SDR » dans /admin -> Configuration
                $sdr_present = aprs_dongle_present();
                if ($sdr_present === null) {
                    $sdr_ok = null; $sdr_name = '?'; $sdr_detail = '';
                } else {
                    [$sdr_ok, $sdr_name] = aprs_dongle_label();
                    $sdr_devs = aprs_sdr_devices();
                    $sdr_detail = $sdr_devs ? $sdr_devs[0]['chipset'] . ' · ' . $sdr_devs[0]['id'] : t('Branchez un dongle RTL-SDR');
                }
            ?>
            <div class="stat-card sdr-card <?php echo $sdr_ok === null ? 'sdr-unk' : ($sdr_ok ? 'sdr-ok' : 'sdr-bad'); ?>">
                <div class="value sdr-name"><?php echo $sdr_ok === null ? '?' : ($sdr_ok ? '✅ ' : '❌ ') . h($sdr_name); ?></div>
                <div class="label"><?php echo th('Dongle SDR'); ?><?php if ($sdr_detail !== ''): ?><br><span class="sdr-detail"><?php echo h($sdr_detail); ?></span><?php endif; ?></div>
            </div>
        </div>

        <!-- Onglets -->
        <div class="tabs">
            <div class="tab-buttons">
                <a href="?tab=packets" class="tab-button <?php echo $tab === 'packets' ? 'active' : ''; ?>">
                    📦 <?php echo th('Paquets'); ?>
                </a>
                <a href="?tab=map" class="tab-button <?php echo $tab === 'map' ? 'active' : ''; ?>">
                    <?php echo th('🗺️ Carte'); /* clé avec emoji : « Carte » seul = carte réseau ailleurs */ ?>
                </a>
            </div>
            
            <div class="tab-content">
                <?php if ($tab === 'packets'): ?>
                    <!-- Onglet Paquets -->
                    <div class="filters">
                        <h2>🔍 <?php echo th('Filtres'); ?></h2>
                        <form method="GET" action="" id="pk-form">
                            <input type="hidden" name="tab" value="packets">
                            <input type="hidden" name="group" id="pk-group-name" value="<?php echo h($filter_group); ?>">
                            <input type="hidden" name="calls" id="pk-calls" value="<?php echo h(implode(',', $filter_calls)); ?>">
                            <div class="filter-row">
                                <div class="filter-group">
                                    <label for="date">Date:</label>
                                    <input type="date" id="date" name="date" value="<?php echo htmlspecialchars($filter_date); ?>">
                                </div>
                                
                                <div class="filter-group">
                                    <label for="callsign"><?php echo th('Indicatif d\'appel:'); ?></label>
                                    <input type="text" id="callsign" name="callsign" placeholder="<?php echo th('Ex: VE2XXX'); ?>" value="<?php echo htmlspecialchars($filter_callsign); ?>">
                                </div>

                                <div class="filter-group">
                                    <label for="pk-group"><?php echo th('Groupe :'); ?></label>
                                    <select id="pk-group"><option value=""><?php echo th('Toutes les stations'); ?></option></select>
                                </div>

                                <div class="filter-group">
                                    <label for="limit"><?php echo th('Affichage:'); ?></label>
                                    <select id="limit" name="limit">
                                        <option value="all" <?php echo $limit === 'all' ? 'selected' : ''; ?>><?php echo th('Tous les paquets'); ?></option>
                                        <option value="10" <?php echo $limit === '10' ? 'selected' : ''; ?>><?php echo th('10 derniers'); ?></option>
                                    </select>
                                </div>

                                <div class="filter-group">
                                    <button type="submit" class="btn"><?php echo th('Filtrer'); ?></button>
                                    <a href="?tab=packets&amp;group=" class="btn btn-secondary" style="margin-left: 10px;"><?php echo th('Réinitialiser'); ?></a>
                                </div>
                            </div>
                        </form>
                        <!-- Groupes de favoris : les mêmes que sur la carte -->
                        <div class="pk-groupbar" id="pk-groupbar">
                            <div class="mt-row">
                                <button type="button" class="mt-btn" id="pk-new"><?php echo th('＋ Nouveau groupe'); ?></button>
                                <button type="button" class="mt-btn" id="pk-rename" hidden><?php echo th('Renommer'); ?></button>
                                <button type="button" class="mt-btn mt-danger" id="pk-delete" hidden><?php echo th('Supprimer'); ?></button>
                                <label id="pk-target-wrap" hidden><?php echo th('⭐ ajoute au groupe :'); ?> <select id="pk-target"></select></label>
                                <span class="mt-hint" id="pk-hint"></span>
                            </div>
                            <div class="mt-row" id="pk-members-row" hidden>
                                <div class="pk-chips" id="pk-chips"></div>
                                <input type="search" id="pk-add-call" placeholder="<?php echo th('Ajouter un indicatif (ex. VE2ABC-9 ou VE2ABC*)'); ?>">
                                <button type="button" class="mt-btn" id="pk-add"><?php echo th('Ajouter'); ?></button>
                            </div>
                        </div>
                    </div>

                    <div class="packet-count">
                        <?php
                        if ($filter_group !== '') {
                            echo '⭐ ' . th('Groupe « %s »', $filter_group) . ' · ' . th('Total : %s', number_format($total_packets));
                        } elseif ($filter_callsign || $filter_date != date('Y-m-d')) {
                            echo th('Affichage des paquets filtrés - Total: %s', number_format($total_packets));
                        } else {
                            echo th('Affichage des paquets d\'aujourd\'hui - Total: %s', number_format($total_packets));
                        }
                        ?>
                    </div>
                    
                    <div class="packet-list">
                        <?php
                        $packet_count = 0;
                        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
                            $packet_count++;
                            echo aprs_packet_html($row, $S);
                        }
                        
                        if ($packet_count === 0) {
                            echo '<div class="no-packets">' . th('Aucun paquet trouvé pour les critères sélectionnés.') . '</div>';
                        }
                        ?>
                    </div>

                    <script>
                    (function () {
                        var G = window.AprsGroups;
                        if (!G) return;
                        var $ = function (id) { return document.getElementById(id); };
                        var esc = function (s) { return String(s).replace(/[&<>"']/g, function (c) {
                            return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]; }); };
                        var urlGroup = <?php echo json_encode($filter_group); ?>;
                        var hasGroupParam = <?php echo isset($_GET['group']) ? 'true' : 'false'; ?>;

                        // Afficher la liste filtrée par un groupe (ou par aucun) : recharge la page
                        function apply(name) {
                            G.setActive(name);
                            $('pk-group-name').value = name;
                            $('pk-calls').value = name ? (G.all()[name] || []).join(',') : '';
                            $('pk-form').submit();
                        }

                        // Le groupe choisi est partagé avec la carte : l'URL a priorité,
                        // sinon on reprend le groupe actif (choisi ici ou sur la carte)
                        if (hasGroupParam) {
                            G.setActive(urlGroup && G.all()[urlGroup] ? urlGroup : '');
                        } else if (G.active()) {
                            apply(G.active());
                            return;
                        }
                        var active = G.active();

                        function fill() {
                            var groups = G.all(), names = G.names();
                            $('pk-group').innerHTML = '<option value="">' + esc(t('Toutes les stations')) + '</option>' +
                                names.map(function (g) { return '<option value="' + esc(g) + '">⭐ ' + esc(g) + ' (' + groups[g].length + ')</option>'; }).join('');
                            $('pk-group').value = active;
                            $('pk-rename').hidden = $('pk-delete').hidden = !active;
                            $('pk-members-row').hidden = !active;
                            // Sans groupe affiché : les étoiles ajoutent au groupe choisi ici
                            $('pk-target-wrap').hidden = !!active || !names.length;
                            var tgt = G.get('target', '');
                            $('pk-target').innerHTML = names.map(function (g) { return '<option value="' + esc(g) + '">' + esc(g) + '</option>'; }).join('');
                            if (groups[tgt]) $('pk-target').value = tgt;
                            if (active) {
                                $('pk-chips').innerHTML = (groups[active] || []).map(function (c) {
                                    return '<span class="pk-chip">' + esc(c) + ' <button type="button" data-remove="' + esc(c) + '" title="' + esc(t('Retirer')) + '">×</button></span>';
                                }).join('') || '<span class="mt-hint">' + esc(t('Groupe vide : ajoutez des indicatifs.')) + '</span>';
                            }
                            $('pk-hint').textContent = active ? t('Les groupes sont les mêmes que sur la carte.')
                                : (names.length ? t('Cliquez sur ☆ à côté d\'un indicatif pour l\'ajouter au groupe.') : t('Créez un groupe pour ne voir que certaines stations (le même que sur la carte).'));
                            stars();
                        }
                        function target() { return active || $('pk-target').value || ''; }
                        function stars() {
                            var tg = target(), list = tg ? (G.all()[tg] || []) : null;
                            document.querySelectorAll('.pk-star').forEach(function (b) {
                                var call = b.getAttribute('data-call');
                                b.hidden = !list;
                                if (!list) return;
                                var exact = list.indexOf(call) >= 0, wild = !exact && G.matches(call, list);
                                b.textContent = (exact || wild) ? '★' : '☆';
                                b.classList.toggle('on', exact || wild);
                                b.title = wild ? t('Dans le groupe « %s » (par un indicatif avec *)', tg)
                                               : (exact ? t('Retirer du groupe « %s »', tg) : t('Ajouter au groupe « %s »', tg));
                            });
                        }
                        function changed() {
                            // un groupe affiché a changé : recharger la liste filtrée
                            if (active) apply(active); else fill();
                        }

                        $('pk-group').addEventListener('change', function () { apply(this.value); });
                        $('pk-target').addEventListener('change', function () { G.set('target', this.value); stars(); });
                        $('pk-new').addEventListener('click', function () {
                            var name = (prompt(t('Nom du nouveau groupe :'), '') || '').trim().slice(0, 30);
                            if (!name) return;
                            var groups = G.all();
                            if (!groups[name]) { groups[name] = []; G.save(groups); }
                            G.set('target', name);
                            apply(name);
                        });
                        $('pk-rename').addEventListener('click', function () {
                            var groups = G.all(), name = (prompt(t('Nouveau nom du groupe :'), active) || '').trim().slice(0, 30);
                            if (!name || name === active || groups[name]) return;
                            groups[name] = groups[active]; delete groups[active]; G.save(groups);
                            apply(name);
                        });
                        $('pk-delete').addEventListener('click', function () {
                            if (!confirm(t('Supprimer le groupe « %s » ?', active))) return;
                            var groups = G.all(); delete groups[active]; G.save(groups);
                            apply('');
                        });
                        function addTyped() {
                            var c = G.norm($('pk-add-call').value), groups = G.all();
                            if (!active || !G.valid(c)) return;
                            if (groups[active].indexOf(c) < 0) { groups[active].push(c); G.save(groups); }
                            changed();
                        }
                        $('pk-add').addEventListener('click', addTyped);
                        $('pk-add-call').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); addTyped(); } });
                        $('pk-chips').addEventListener('click', function (e) {
                            var c = e.target.getAttribute('data-remove');
                            if (!c) return;
                            var groups = G.all(), i = groups[active].indexOf(c);
                            if (i >= 0) { groups[active].splice(i, 1); G.save(groups); }
                            changed();
                        });
                        document.addEventListener('click', function (e) {
                            if (!e.target.classList || !e.target.classList.contains('pk-star')) return;
                            var call = e.target.getAttribute('data-call'), tg = target(), groups = G.all();
                            if (!tg || !groups[tg]) return;
                            var i = groups[tg].indexOf(call);
                            if (i >= 0) groups[tg].splice(i, 1);
                            else if (!G.matches(call, groups[tg])) groups[tg].push(call);
                            else return;            // déjà inclus par un indicatif avec *
                            G.save(groups);
                            changed();
                        });
                        fill();
                    })();
                    </script>
                    
                <?php elseif ($tab === 'map'): ?>
                    <!-- Onglet Carte -->
                    <div class="filters">
                        <h2>🗺️ <?php echo th('Carte des stations APRS'); ?></h2>
                        <form method="GET" action="">
                            <input type="hidden" name="tab" value="map">
                            <div class="filter-row">
                                <div class="filter-group">
                                    <label for="hours"><?php echo th('Période:'); ?></label>
                                    <select id="hours" name="hours" onchange="this.form.submit()">
                                        <option value="1" <?php echo $map_hours === 1 ? 'selected' : ''; ?>><?php echo th('Dernière heure'); ?></option>
                                        <option value="6" <?php echo $map_hours === 6 ? 'selected' : ''; ?>><?php echo h(ucfirst(t('%d dernières heures', 6))); ?></option>
                                        <option value="12" <?php echo $map_hours === 12 ? 'selected' : ''; ?>><?php echo h(ucfirst(t('%d dernières heures', 12))); ?></option>
                                        <option value="24" <?php echo $map_hours === 24 ? 'selected' : ''; ?>><?php echo h(ucfirst(t('%d dernières heures', 24))); ?></option>
                                        <option value="48" <?php echo $map_hours === 48 ? 'selected' : ''; ?>><?php echo h(ucfirst(t('%d dernières heures', 48))); ?></option>
                                        <option value="168" <?php echo $map_hours === 168 ? 'selected' : ''; ?>><?php echo h(ucfirst(t('%d derniers jours', 7))); ?></option>
                                    </select>
                                </div>
                            </div>
                        </form>
                    </div>

                    <!-- Bouton mode offline -->
                    <div class="offline-mode-btn">
                        <a href="map-offline.php?hours=<?php echo $map_hours; ?>" class="btn btn-secondary">
                            📴 <?php echo th('Mode Offline (sans Internet)'); ?>
                        </a>
                    </div>

                    <!-- Avertissement offline (caché par défaut) -->
                    <div id="offline-warning">
                        <strong>⚠️ <?php echo th('Mode dégradé:'); ?></strong> <?php echo th('Certaines tuiles ne sont ni dans le cache du Pi ni accessibles sur Internet (pas d\'Internet?).'); ?>
                        <a href="map-offline.php?hours=<?php echo $map_hours; ?>">
                            <?php echo th('Cliquez ici pour la carte offline (tuiles en cache seulement)'); ?>
                        </a>
                    </div>

                    <?php aprs_map_tracker($S, $map_hours, '/tiles/{z}/{x}/{y}.png', true); ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</body>
</html>
<?php
$db->close();
?>
