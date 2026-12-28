<?php
/** Schaubild der Linie: was gezeigt und bedient wird. Zeichnen, Pruefen und Senden macht schaubild.php. */
if (!function_exists('mo_config')) {
    $mo_sb = basename(dirname(__DIR__)) === 'plugins' ? dirname(__DIR__, 3) . '/html/plugins/' . basename(__DIR__) : dirname(__DIR__) . '/html';
    require_once $mo_sb . '/mower_lib.php';
}
if (PHP_SAPI !== 'cli' && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) { http_response_code(403); exit; }

if (!function_exists('mo_schaubild')) {

/** Befehl der Bruecke => Befehl von mo_command(). */
function mo_schaubild_befehle()
{
    return array('starten' => 'start', 'anhalten' => 'stop', 'automatik' => 'auto', 'heim' => 'home', 'feierabend' => 'eod', 'handbetrieb' => 'man', 'auftrag' => 'job', 'messer_gewechselt' => 'blade_reset');
}

function mo_schaubild_cfg()
{
    $z = null;
    return mo_config($z, false);
}

function mo_schaubild_adresse($cmd, $nr, array $c)
{
    $host = isset($_SERVER['HTTP_HOST']) && $_SERVER['HTTP_HOST'] !== '' ? preg_replace('/[^A-Za-z0-9\.\-:]/', '', (string) $_SERVER['HTTP_HOST']) : (gethostname() ?: 'loxberry');
    return 'http://' . $host . '/plugins/' . mo_paths()['plugin'] . '/mower.php?cmd=' . $cmd . '&token=' . rawurlencode((string) $c['aktionstoken']) . ($nr > 1 ? '&dev=' . $nr : '');
}

/** Zeitleiste, Verlaeufe, Maehdauer und Zeitplan: alles aus gespeicherten Werten. */
function mo_schaubild_verlaeufe(array $alle, array $c, array $L)
{
    $jetzt = time();
    $von = $jetzt - 86400;
    $arten = array('maeht' => 'gut', 'laedt' => 0, 'unterwegs' => 1, 'steht' => 'grau', 'stoerung' => 'schlecht', 'weg' => 'warn');
    $spuren = array();
    $legende = array();
    $akku = array();
    $temp = array();
    $plan = array();
    $ab = mktime(0, 0, 0, (int) date('n', $jetzt), (int) date('j', $jetzt), (int) date('Y', $jetzt));
    $ende = mktime(0, 0, 0, (int) date('n', $jetzt), (int) date('j', $jetzt) + 7, (int) date('Y', $jetzt));
    foreach ($alle as $nr => $m) {
        $p = mo_verlauf_lesen($m['ip'], $jetzt);
        $s = array();
        $summe = 0;
        foreach (mo_verlauf_strecken($p, $jetzt) as $x) {
            if ($x[1] <= $von || !isset($arten[$x[2]])) { continue; }
            $s[] = array('von' => $x[0], 'bis' => $x[1], 'art' => $arten[$x[2]], 'text' => mo_t('BILD.L_' . strtoupper($x[2])));
            $legende[$x[2]] = 1;
            if ($x[2] === 'maeht') { $summe += $x[1] - max($von, $x[0]); }
        }
        if ($s) { $spuren[] = array('name' => $m['name'], 'unter' => sprintf(mo_t('BILD.GEMAEHT'), schaubild_dauer($summe, $L)), 'strecken' => $s); }
        $akku[] = array('name' => $m['name'], 'punkte' => array_map(function ($x) { return array($x[0], $x[2]); }, $p));
        $temp[] = array('name' => $m['name'], 'punkte' => array_map(function ($x) { return array($x[0], $x[3]); }, $p));
        $z = mo_zeitplan_lesen($m['ip']);
        if ($z['zeiten']) {
            $s = array();
            foreach (mo_zeitplan_strecken($z['zeiten'], $jetzt) as $x) { $s[] = array('von' => $x[0], 'bis' => $x[1], 'art' => 'plan'); }
            $st = mo_json_lesen(mo_paths()['tmp'] . '/state_' . $nr . '.json');
            $unter = !empty($st['ok']) && isset($st['modus']) && (int) $st['modus'] > 0 ? array(mo_t('BILD.PLAN_RUHT')) : array();
            if (!mo_zeitplan_frisch($z)) { $unter[] = sprintf(mo_t('BILD.PLAN_STAND'), date('d.m. H:i', $z['ts'])); }
            $plan[] = array('name' => $m['name'], 'strecken' => $s, 'unter' => implode(', ', $unter));
        }
    }
    $l = array();
    foreach ($arten as $lage => $art) { if (isset($legende[$lage])) { $l[$art] = mo_t('BILD.L_' . strtoupper($lage)); } }
    $leer = mo_t('BILD.LEER_VERLAUF');
    $teile = array(
        array('art' => 'zeitleiste', 'id' => 'tag', 'titel' => mo_t('BILD.T_TAG'), 'text' => $spuren ? mo_t('BILD.X_TAG') : '', 'von' => $von, 'bis' => $jetzt, 'spuren' => $spuren, 'legende' => $l, 'leer' => $leer),
        array('art' => 'verlauf', 'id' => 'akkuverlauf', 'titel' => mo_t('BILD.T_AKKU'), 'einheit' => '%', 'min' => 0, 'max' => 100, 'von' => $von, 'bis' => $jetzt, 'luecke' => MO_VERLAUF_LUECKE, 'reihen' => $akku, 'leer' => $leer),
        array('art' => 'verlauf', 'id' => 'temperatur', 'titel' => mo_t('BILD.T_TEMP'), 'einheit' => '°C', 'von' => $von, 'bis' => $jetzt, 'luecke' => MO_VERLAUF_LUECKE, 'reihen' => $temp, 'leer' => $leer),
    );
    if (!empty($c['stat_ein'])) {
        $je = array();
        foreach ($alle as $nr => $m) { $je[$nr] = mo_stat_lesen($nr)['tage']; }
        $erster = array_filter(array_map(function ($t) { return $t ? min(array_keys($t)) : null; }, $je));
        $balken = array();
        for ($i = 6; $i >= 0; $i--) {
            $ts = mktime(12, 0, 0, (int) date('n', $jetzt), (int) date('j', $jetzt) - $i, (int) date('Y', $jetzt));
            $tag = date('Ymd', $ts);
            $b = array('name' => schaubild_wochentag($ts, $L), 'text' => schaubild_wochentag($ts, $L) . ' ' . date('d.m.', $ts), 'wert' => null, 'jetzt' => $i === 0);
            if ($erster && (int) min($erster) <= (int) $tag) {
                $teil = array();
                foreach ($je as $nr => $t) { $teil[] = array($alle[$nr]['name'], isset($t[$tag]['min']) ? (int) $t[$tag]['min'] : 0); }
                $b['wert'] = array_sum(array_column($teil, 1));
                if (count($teil) > 1) { $b['teile'] = $teil; }
            }
            $balken[] = $b;
        }
        $teile[] = array('art' => 'balken', 'id' => 'woche', 'titel' => mo_t('BILD.T_WOCHE'), 'einheit' => 'min', 'balken' => $balken, 'legende' => count($alle) > 1 ? array_values(array_column($alle, 'name')) : array(), 'leer' => mo_t('BILD.LEER_WOCHE'));
    }
    if ($plan) { $teile[] = array('art' => 'zeitleiste', 'id' => 'plan', 'titel' => mo_t('BILD.T_PLAN'), 'text' => mo_t('BILD.X_PLAN'), 'von' => $ab, 'bis' => $ende, 'jetzt' => $jetzt, 'spuren' => $plan); }
    return $teile;
}

function mo_schaubild()
{
    $vorher = mo_nur_lesen();
    mo_nur_lesen(true);
    try { return mo_schaubild_bauen(); } finally { mo_nur_lesen($vorher); }
}

function mo_schaubild_bauen()
{
    $L = mo_schaubild_linie();
    $c = mo_schaubild_cfg();
    $alle = mo_mowers();
    $worte = array('starten' => 'STARTEN', 'anhalten' => 'ANHALTEN', 'automatik' => 'AUTOMATIK', 'heim' => 'HEIM', 'feierabend' => 'FEIERABEND', 'handbetrieb' => 'HANDBETRIEB', 'auftrag' => 'AUFTRAG', 'messer_gewechselt' => 'MESSER');
    $stand = null;
    $ringe = array();
    $karten = array();
    $regler = array();
    foreach ($alle as $nr => $m) {
        $s = mo_json_lesen(mo_paths()['tmp'] . '/state_' . $nr . '.json');
        $da = !empty($s['ok']);
        if (isset($s['ts'])) { $stand = $stand === null ? (int) $s['ts'] : min($stand, (int) $s['ts']); }
        $z = function ($k, $ab = 0) use ($s, $da) { return $da && isset($s[$k]) && is_numeric($s[$k]) && $s[$k] >= $ab ? (float) $s[$k] : null; };
        $vor = count($alle) > 1 ? $m['name'] . ': ' : '';
        $akku = $z('batterie');
        $ringe[] = array('name' => $vor . mo_t('BILD.AKKU'), 'wert' => $akku, 'einheit' => '%', 'min' => 0, 'max' => 100, 'unter' => $z('laedt') === 1.0 ? mo_t('BILD.LAEDT') : '',
            'art' => $akku !== null && $akku < 20 ? 'warn' : 'gut');
        $rest = $z('messer_rest');
        $std = $z('stunden');
        $lauf = $std === null || $rest === null ? null : max(0, $std - $m['blade_base']);
        $tag = $rest === null || empty($c['stat_ein']) ? null : mo_messer_tag($nr, $rest);
        $ringe[] = array('name' => $vor . mo_t('BILD.MESSER'), 'wert' => $lauf, 'einheit' => 'h', 'min' => 0, 'max' => max($m['blade_hours'], (int) $lauf),
            'unter' => $rest === null ? '' : ($rest > 0 ? sprintf(mo_t('BILD.MESSER_REST'), schaubild_mit($rest, array('einheit' => 'h'), $L)) . ($tag === null ? '' : ', ' . sprintf(mo_t('BILD.MESSER_TAG'), date('d.m.Y', $tag))) : mo_t('BILD.MESSER_FAELLIG')),
            'art' => $rest === null || $rest > 0 ? 'plan' : 'warn', 'marken' => array(array('name' => mo_t('BILD.WECHSEL'), 'wert' => $m['blade_hours'])));
        $k = array('name' => $m['name'], 'text' => isset($s['text']) && $da ? (string) $s['text'] : mo_t($s ? 'BILD.KEINE_VERBINDUNG' : 'BILD.NOCH_NICHTS'), 'werte' => array(), 'regler' => array(),
            'lage' => !$da ? 'weg' : (in_array($z('code'), array(7.0, 8.0), true) || $z('fehler') > 0 ? 'fehler' : ($z('messer_warn') === 1.0 ? 'warn' : ($z('maeht') === 1.0 ? 'an' : 'aus'))));
        if ($da) {
            if ($z('modus') !== null) { $k['werte'][] = array(mo_t('BILD.MODUS'), (string) $s['modus_text']); }
            if (isset($s['naechster']) && is_int($s['naechster']) && $s['naechster'] > time()) { $k['werte'][] = array(mo_t('BILD.NAECHSTER'), schaubild_wochentag($s['naechster'], $L) . ' ' . date('d.m. H:i', $s['naechster'])); }
            if ($std !== null) { $k['werte'][] = array(mo_t('BILD.STUNDEN'), schaubild_mit($std, array('einheit' => 'h'), $L)); }
            if ($z('temperatur', -100) !== null) { $k['werte'][] = array(mo_t('BILD.TEMPERATUR'), schaubild_mit($z('temperatur', -100), array('einheit' => '°C'), $L)); }
            if ($z('wlan', -150) !== null) { $k['werte'][] = array('WLAN', schaubild_mit($z('wlan', -150), array('einheit' => 'dBm'), $L)); }
            if ($z('fehler') > 0) { $k['werte'][] = array(mo_t('BILD.FEHLER'), $s['fehlertext'] !== '' ? (string) $s['fehlertext'] : (string) (int) $s['fehler']); }
        }
        $f = mo_fehler_von($nr);
        $f = end($f);
        if (isset($f['ts'], $f['text']) && !($z('fehler') > 0)) { $k['werte'][] = array(mo_t('BILD.LETZTER_FEHLER'), date('d.m. H:i', (int) $f['ts']) . ' ' . (string) $f['text']); }
        $namen = array_merge($z('maeht') === null ? array('starten', 'anhalten') : array($z('maeht') === 1.0 ? 'anhalten' : 'starten'), array('automatik', 'heim'), count($alle) < 3 ? array('auftrag') : array());
        if (count($alle) < 3) { $namen = array_merge($namen, count($alle) === 1 ? array('feierabend', 'handbetrieb', 'messer_gewechselt') : array('messer_gewechselt')); }
        foreach (count($regler) + count($namen) > 12 ? array() : $namen as $b) {
            $r = array('id' => $b . '_' . $nr, 'name' => mo_t('BEFEHL.K_' . $worte[$b]), 'befehl' => ($nr > 1 ? '{nr}/' : '') . $b, 'rueckmeldung' => false, 'gefahr' => true,
                'frage' => sprintf(mo_t($b === 'messer_gewechselt' ? 'BILD.F_MESSER' : 'BILD.F_BEFEHL'), $m['name']));
            if ($nr > 1) { $r['teile'] = array('nr' => (string) $nr); }
            if (trim((string) $c['aktionstoken']) !== '') { $r['http'] = mo_schaubild_adresse(mo_schaubild_befehle()[$b], $nr, $c); }
            if ($b === 'auftrag') {
                $r = array('frage' => sprintf(mo_t('BILD.F_AUFTRAG'), $m['name']), 'min' => 30, 'max' => 240, 'schritt' => 15, 'anfang' => 60, 'einheit' => 'min', 'hilfe' => mo_t('BILD.R_AUFTRAG')) + $r;
                if (isset($r['http'])) { $r['http'] .= '&p=' . str_replace('60', '{w}', rawurlencode(mo_auftrag_param(60))); }
            }
            $regler[] = $r;
            $k['regler'][] = $r['id'];
        }
        $karten[] = $k;
    }
    if ($alle && !empty($c['stat_ein'])) {
        $s = mo_stat_lesen();
        $karten[] = array('name' => mo_t('BILD.EINSAETZE'), 'lage' => 'aus', 'werte' => array(
            array(mo_t('BILD.HEUTE'), sprintf(mo_t('BILD.EINSATZ'), (int) $s['eins_heute'], schaubild_dauer(60 * $s['min_heute'], $L))),
            array(mo_t('BILD.WOCHE'), sprintf(mo_t('BILD.EINSATZ'), (int) $s['eins_woche'], schaubild_dauer(60 * $s['min_woche'], $L)))));
    }
    return array('stand' => $stand, 'alt_ab' => 300, 'regler' => $regler, 'teile' => array_merge(array(
        array('art' => 'ring', 'id' => 'akku', 'titel' => mo_t('BILD.T_RING'), 'ringe' => $ringe, 'leer' => mo_t('BILD.LEER')),
        array('art' => 'karten', 'id' => 'maeher', 'titel' => mo_t('BILD.T_KARTEN'), 'karten' => $karten, 'leer' => mo_t('BILD.LEER')),
    ), $alle ? mo_schaubild_verlaeufe($alle, $c, $L) : array()));
}

function mo_schaubild_speichern($block)
{
    $c = mo_schaubild_cfg();
    $c['schaubild'] = $block;
    return mo_config_speichern($c, true, false) ? true : mo_t('BILD.F_SPEICHERN');
}

function mo_schaubild_linie()
{
    static $L = null;
    if ($L !== null) { return $L; }
    $L = array(
        't' => 'mo_t',
        'titel' => 'Rasenmäher',
        'bild' => 'mo_schaubild',
        'cfg' => 'mo_schaubild_cfg',
        'speichern' => 'mo_schaubild_speichern',
        'befehle' => function () {
            if (!mo_bruecke_laden()) { return array(); }
            $z = require dirname(mo_bruecke_datei()) . '/befehle_zuordnung.php';
            foreach ($z['befehle'] as $b => $x) {
                $z['befehle'][$b]['tun'] = function ($w, $t) use ($b) {
                    $nr = isset($t['nr']) ? (int) $t['nr'] : 1;
                    $cmd = mo_schaubild_befehle()[basename($b)];
                    if ($cmd === 'blade_reset') {
                        $g = '';
                        $s = '';
                        $ok = mo_blade_reset($nr, $g, $s, 'web') === 1;
                        return array($ok, $ok ? '' : ($s !== '' ? $s : strtoupper((string) $g)));
                    }
                    $r = mo_command($cmd, $nr, $cmd === 'job' ? mo_auftrag_param($w) : '', false, 'web');
                    return array((int) $r[0] === 1, (int) $r[0] === 1 ? '' : (string) $r[1]);
                };
            }
            return $z;
        },
    );
    return $L;
}

}
return mo_schaubild_linie();
