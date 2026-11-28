<?php
// Détection des dongles SDR branchés (pages /admin et page principale).
require_once __DIR__ . '/settings.php';

// ------------------------------------------------------------ dongle SDR
// Clés USB à puce Realtek RTL2832U reconnues par librtlsdr (rtl_fm)
const APRS_RTL_IDS = [
    '0bda:2832' => 'Realtek RTL2832U (générique)',
    '0bda:2838' => 'Realtek RTL2832U (RTL-SDR / DVB-T)',
    '0413:6680' => 'DigitalNow Quad DVB-T',
    '0413:6f0f' => 'Leadtek WinFast DTV Dongle mini D',
    '0458:707f' => 'Genius TVGo DVB-T03',
    '0ccd:00a9' => 'Terratec Cinergy T Stick Black',
    '0ccd:00b3' => 'Terratec NOXON DAB/DAB+',
    '0ccd:00d3' => 'Terratec Cinergy T Stick RC',
    '0ccd:00e0' => 'Terratec NOXON DAB Stick',
    '185b:0620' => 'Compro Videomate U620F',
    '185b:0650' => 'Compro Videomate U650F',
    '1b80:d393' => 'GIGABYTE GT-U7300',
    '1b80:d394' => 'DIKOM USB-DVBT HD',
    '1b80:d395' => 'Peak 102569AGPK',
    '1b80:d39d' => 'SVEON STV20',
    '1d19:1101' => 'Dexatek DK DVB-T',
    '1d19:1102' => 'Dexatek DK DVB-T',
    '1d19:1103' => 'Dexatek DK 5217 DVB-T',
    '1f4d:b803' => 'GTek T803',
    '1f4d:c803' => 'Lifeview LV5TDeluxe',
];
// Autres SDR reconnus mais NON utilisables par ce kit (rtl_fm)
const APRS_OTHER_SDR_IDS = [
    '1d50:60a1' => 'Airspy',
    '03eb:800c' => 'Airspy HF+',
    '1d50:6089' => 'HackRF One',
    '1df7:2500' => 'SDRplay RSP1',
    '1df7:3000' => 'SDRplay RSP1A',
    '1df7:3010' => 'SDRplay RSP2',
    '1df7:3020' => 'SDRplay RSPduo',
    '1df7:3050' => 'SDRplay RSPdx',
    '1fc9:000c' => 'FUNcube Dongle Pro',
    '04d8:fb31' => 'FUNcube Dongle Pro+',
];

/**
 * Dongles SDR branchés, lus dans /sys/bus/usb (pas besoin de lsusb ni de root).
 * Chaque entrée : id, chipset, model, manufacturer, product, serial, speed,
 * supported, driver (pilote du noyau attaché, ex. dvb_usb_rtl28xxu = problème).
 */
function aprs_sdr_devices() {
    $rd = function ($f) { return is_readable($f) ? trim((string)@file_get_contents($f)) : ''; };
    $found = [];
    foreach (glob('/sys/bus/usb/devices/*/idVendor') ?: [] as $vf) {
        $dir = dirname($vf);
        $id = strtolower($rd($vf) . ':' . $rd("$dir/idProduct"));
        $rtl = array_key_exists($id, APRS_RTL_IDS);
        if (!$rtl && !array_key_exists($id, APRS_OTHER_SDR_IDS)) continue;
        $man = $rd("$dir/manufacturer");
        $prod = $rd("$dir/product");
        $model = t($rtl ? APRS_RTL_IDS[$id] : APRS_OTHER_SDR_IDS[$id]);
        if (stripos($man, 'RTLSDRBlog') !== false || stripos($prod, 'Blog V') !== false) {
            $model = 'RTL-SDR Blog ' . trim(preg_replace('/^Blog\s*/i', '', $prod));
        } elseif (stripos($man . $prod, 'NooElec') !== false) {
            $model = 'NooElec ' . $prod;
        } elseif ($prod !== '' && $rtl && $id === '0bda:2838') {
            $model = 'RTL2832U · ' . $prod;   // ex. RTL2838UHIDIR = dongle générique
        }
        $driver = '';
        foreach (glob("$dir/*:1.0/driver") ?: [] as $drv) {
            $driver = basename((string)@readlink($drv));
        }
        $found[] = [
            'id' => $id, 'chipset' => $rtl ? 'Realtek RTL2832U' : t('non RTL'),
            'model' => $model, 'manufacturer' => $man, 'product' => $prod,
            'serial' => $rd("$dir/serial"), 'speed' => $rd("$dir/speed"),
            'supported' => $rtl, 'driver' => $driver, 'port' => basename($dir),
        ];
    }
    return $found;
}

/** true = un dongle RTL-SDR utilisable est branché ; null = impossible à savoir. */
function aprs_dongle_present() {
    if (!is_dir('/sys/bus/usb/devices')) return null;
    foreach (aprs_sdr_devices() as $d) {
        if ($d['supported']) return true;
    }
    return false;
}

/** Libellé court pour l'état du système : modèle du premier dongle ou « absent ». */
function aprs_dongle_label() {
    $devs = aprs_sdr_devices();
    foreach ($devs as $d) {
        if ($d['supported']) return [true, $d['model']];
    }
    return $devs ? [false, t('%s (non supporté)', $devs[0]['model'])] : [false, t('absent')];
}
