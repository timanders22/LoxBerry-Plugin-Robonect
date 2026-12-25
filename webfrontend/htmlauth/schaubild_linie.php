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
    return array('starten' => 'start', 'anhalten' => 'stop', 'automatik' => 'auto', 'heim' => 'home', 'feierabend' => 'eod', 'handbetrieb' => 'man', 'messer_gewechselt' => 'blade_reset');
}

function mo_schaubild_cfg()
{
    $z = null;
    return mo_config($z, false);
}

function mo_schaubild_maeher()
{
    $vorher = mo_nur_lesen();
    mo_nur_lesen(true);
    $m = mo_mowers();
    mo_nur_lesen($vorher);
    return $m;
}

function mo_schaubild_adresse($cmd, $nr, array $c)
{
    $host = isset($_SERVER['HTTP_HOST']) && $_SERVER['HTTP_HOST'] !== '' ? preg_replace('/[^A-Za-z0-9\.\-:]/', '', (string) $_SERVER['HTTP_HOST']) : (gethostname() ?: 'loxberry');
    return 'http://' . $host . '/plugins/' . mo_paths()['plugin'] . '/mower.php?cmd=' . $cmd . '&token=' . rawurlencode((string) $c['aktionstoken']) . ($nr > 1 ? '&dev=' . $nr : '');
}

function mo_schaubild()
{
    $L = mo_schaubild_linie();
    $c = mo_schaubild_cfg();
    $alle = mo_schaubild_maeher();
    $worte = array('starten' => 'STARTEN', 'anhalten' => 'ANHALTEN', 'automatik' => 'AUTOMATIK', 'heim' => 'HEIM', 'feierabend' => 'FEIERABEND', 'handbetrieb' => 'HANDBETRIEB', 'messer_gewechselt' => 'MESSER');
    $stand = null;
    $ringe = array();
    $karten = array();
    $regler = array();
    $fehler = array();
    foreach (mo_fehler_liste() as $f) { if (is_array($f) && isset($f['name'], $f['ts'])) { $fehler[(string) $f['name']] = $f; } }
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
        $ringe[] = array('name' => $vor . mo_t('BILD.MESSER'), 'wert' => $lauf, 'einheit' => 'h', 'min' => 0, 'max' => max($m['blade_hours'], (int) $lauf),
            'unter' => $rest === null ? '' : ($rest > 0 ? sprintf(mo_t('BILD.MESSER_REST'), schaubild_mit($rest, array('einheit' => 'h'), $L)) : mo_t('BILD.MESSER_FAELLIG')),
            'art' => $rest === null || $rest > 0 ? 'plan' : 'warn', 'marken' => array(array('name' => mo_t('BILD.WECHSEL'), 'wert' => $m['blade_hours'])));
        $k = array('name' => $m['name'], 'text' => isset($s['text']) && $da ? (string) $s['text'] : mo_t($s ? 'BILD.KEINE_VERBINDUNG' : 'BILD.NOCH_NICHTS'), 'werte' => array(), 'regler' => array(),
            'lage' => !$da ? 'weg' : (in_array($z('code'), array(7.0, 8.0), true) || $z('fehler') > 0 ? 'fehler' : ($z('messer_warn') === 1.0 ? 'warn' : ($z('maeht') === 1.0 ? 'an' : 'aus'))));
        if ($da) {
            if ($z('modus') !== null) { $k['werte'][] = array(mo_t('BILD.MODUS'), (string) $s['modus_text']); }
            if ($std !== null) { $k['werte'][] = array(mo_t('BILD.STUNDEN'), schaubild_mit($std, array('einheit' => 'h'), $L)); }
            if ($z('temperatur', -100) !== null) { $k['werte'][] = array(mo_t('BILD.TEMPERATUR'), schaubild_mit($z('temperatur', -100), array('einheit' => '°C'), $L)); }
            if ($z('wlan', -150) !== null) { $k['werte'][] = array('WLAN', schaubild_mit($z('wlan', -150), array('einheit' => 'dBm'), $L)); }
            if ($z('fehler') > 0) { $k['werte'][] = array(mo_t('BILD.FEHLER'), $s['fehlertext'] !== '' ? (string) $s['fehlertext'] : (string) (int) $s['fehler']); }
        }
        if (isset($fehler[$m['name']]) && !($z('fehler') > 0)) { $k['werte'][] = array(mo_t('BILD.LETZTER_FEHLER'), date('d.m. H:i', (int) $fehler[$m['name']]['ts']) . ' ' . (string) $fehler[$m['name']]['text']); }
        $namen = array_merge($z('maeht') === null ? array('starten', 'anhalten') : array($z('maeht') === 1.0 ? 'anhalten' : 'starten'), array('automatik', 'heim'));
        if (count($alle) < 3) { $namen = array_merge($namen, count($alle) === 1 ? array('feierabend', 'handbetrieb', 'messer_gewechselt') : array('messer_gewechselt')); }
        foreach (count($regler) + count($namen) > 12 ? array() : $namen as $b) {
            $r = array('id' => $b . '_' . $nr, 'name' => mo_t('BEFEHL.K_' . $worte[$b]), 'befehl' => ($nr > 1 ? '{nr}/' : '') . $b, 'rueckmeldung' => false, 'gefahr' => true,
                'frage' => sprintf(mo_t($b === 'messer_gewechselt' ? 'BILD.F_MESSER' : 'BILD.F_BEFEHL'), $m['name']));
            if ($nr > 1) { $r['teile'] = array('nr' => (string) $nr); }
            if (trim((string) $c['aktionstoken']) !== '') { $r['http'] = mo_schaubild_adresse(mo_schaubild_befehle()[$b], $nr, $c); }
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
    return array('stand' => $stand, 'alt_ab' => 300, 'regler' => $regler, 'teile' => array(
        array('art' => 'ring', 'id' => 'akku', 'titel' => mo_t('BILD.T_RING'), 'ringe' => $ringe, 'leer' => mo_t('BILD.LEER')),
        array('art' => 'karten', 'id' => 'maeher', 'titel' => mo_t('BILD.T_KARTEN'), 'karten' => $karten, 'leer' => mo_t('BILD.LEER')),
    ));
}

function mo_schaubild_speichern($block)
{
    $c = mo_schaubild_cfg();
    $c['schaubild'] = $block;
    return mo_config_speichern($c, false) ? true : mo_t('BILD.F_SPEICHERN');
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
                    $r = mo_command($cmd, $nr, '', false, 'web');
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
