<?php
/**
 * Rasenmaeher (Robonect) - gemeinsame Bibliothek
 *
 * Spricht das Robonect-Modul (HX/Hx+) ueber dessen JSON-Schnittstelle an und
 * liefert an Loxone fertige Zahlenwerte: Status, Betriebsart, Batterie, Fehler,
 * Betriebsstunden, Messerlaufzeit, Temperatur/Feuchte und WLAN-Signal.
 *
 * WICHTIG - Datenschutz und Sicherheit:
 * Benutzername und Passwort des Maehers stehen AUSSCHLIESSLICH in der
 * Plugin-Konfiguration (Datei mit Rechten 0600) und werden per HTTP-Basic-Auth
 * uebertragen. In der Loxone-Projektdatei taucht kein Passwort mehr auf - das
 * ist der Hauptgrund fuer dieses Plugin.
 *
 * Kompatibel mit PHP 7.4 und PHP 8.x (LoxBerry 3.x/4.x).
 */

error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
date_default_timezone_set('Europe/Berlin');


/* Gemeinsame Sprachausgabe (Abschrift von Werkzeuge/gemeinsam/sprachausgabe.php,
 * Nr. 36 b; seit 1.1.18 Stufe 2 mit Modul 1.1.1, seit 1.1.25 Stamm 1.2.1 mit weiteren Ausgabezielen, mo_mit_zielen(),
 * Welle Mehrfach-Ziele). Liegt neben dieser Datei; sie legt
 * beim Einbinden nur Funktionen an und schuetzt sich selbst gegen doppeltes Laden. */
require_once __DIR__ . '/sprachausgabe.php';
require_once __DIR__ . '/meldung.php';     // Statusmeldungen an SignalBot (seit 1.1.41)

/* 1.1.35: Gemeinsames Sicherungsmodul (Abschrift von Werkzeuge/gemeinsam/sicherung.php, Modul 1.2.3) fuer
 * "Einstellungen sichern" und "Einstellungen zurueckspielen" - mo_sicherung_beschreibung(). Liegt neben dieser
 * Datei, legt beim Einbinden nur Funktionen an und schuetzt sich selbst gegen doppeltes Laden. */
require_once __DIR__ . '/sicherung.php';
require_once __DIR__ . '/schaubild.php';
require_once __DIR__ . '/haus_bereiche.php';     // gemeinsame Bereiche unter haus/ (seit 1.1.41, Regeln/07)
require_once __DIR__ . '/gesund.php';


/* Den LoxBerry-Wurzelordner ohne festen Systempfad bestimmen.
 *
 * Vom eigenen Ablageort aufwaerts, bis ein Verzeichnis gefunden ist, das
 * config/plugins UND data/plugins UND config/system/general.json enthaelt
 * (Regeln/06). Bis 18.09.2026 genuegten config/plugins und webfrontend; auf
 * einem Pruefrechner trifft das das Laufwerk selbst, und die Bibliothek
 * legte dort eine mower.json an (gemessen, Pruefung-Robonect-1.1.11 Fall
 * P1). Ein LoxBerry hat die general.json immer. Das trifft die uebliche
 * Installation genauso wie eine an einem anderen Ort - und es trifft auch
 * den Fall, dass das Plugin noch als entpacktes Archiv daliegt (dann findet
 * es nichts und gibt einen Leerstring zurueck, was der Aufrufer ohnehin
 * abfangen muss).
 *
 * Der Name traegt kein Plugin-Kuerzel und ist deshalb abgesichert: zwei
 * Bibliotheken landen nie im selben Prozess, aber die Pruefung kostet nichts.
 */
if (!function_exists('lb_wurzel_ermitteln')) {
    function lb_wurzel_ermitteln()
    {
        $d = __DIR__;
        for ($i = 0; $i < 8; $i++) {
            if (is_dir($d . '/config/plugins') && is_dir($d . '/data/plugins')
                && is_file($d . '/config/system/general.json')) {
                return $d;
            }
            $eltern = dirname($d);
            if ($eltern === $d) { break; }
            $d = $eltern;
        }
        return '';
    }
}

/* Die Wurzel in der Reihenfolge der Hausregel: erst die Umgebung, dann die
 * Suche - und DANACH NICHTS MEHR (Regeln/06).
 *
 * Ein gesetztes LBHOMEDIR gilt nur mit config/plugins UND data/plugins
 * darunter; general.json wird hier nicht verlangt, damit die Attrappe der
 * Pruefkette (Werkzeuge/lb) weiter traegt. Bis 1.1.12 galt jedes LBHOMEDIR:
 * auf einen leeren Ordner gesetzt, legte cron.php aus einem Archiv dort
 * config/plugins/robonect/mower.json, data/.../lauf.json und ein Protokoll
 * an (in WSL gemessen, Pruefung-Robonect-1.1.12, Fall W8). Rueckgabe ''
 * heisst "keine Wurzel"; jeder Aufrufer faengt das ab. */
function mo_lbhome()
{
    $h = getenv('LBHOMEDIR');
    if ($h && is_dir($h . '/config/plugins') && is_dir($h . '/data/plugins')) {
        return rtrim($h, '/');
    }
    return lb_wurzel_ermitteln();
}

function mo_paths() {
    static $p = null;
    if ($p !== null) { return $p; }
    $home = mo_lbhome();
    /* Der Ordnername: LBPPLUGINDIR ist die Auskunft von LoxBerry selbst,
     * sonst der eigene Ablageort. Der feste Name 'robonect' greift nur, wo
     * der Ablageort nachweislich kein Pluginordner sein KANN - aus dem
     * ausgepackten Archiv heraus heisst er 'html'.
     *
     * Bis 1.1.12 fiel die Ermittlung auf 'robonect' zurueck, sobald
     * config/plugins/<ordner> fehlte. Aus einem Archiv unter einer echten
     * Wurzel zeigte das auf die Anlage (naechster Absatz); bei einer
     * Zweitinstallation (robonect01) zeigte es, solange deren Konfigordner
     * noch fehlte, auf die ERSTE Installation. */
    $lbp = basename(rtrim((string) getenv('LBPPLUGINDIR'), '/'));
    $kein_ordner = array('', '.', '/', 'html', 'htmlauth', 'webfrontend', 'plugins');
    $lbp_gilt = !in_array($lbp, $kein_ordner, true);
    $pd = $lbp_gilt ? $lbp : basename(__DIR__);
    if (in_array($pd, $kein_ordner, true)) { $pd = 'robonect'; }
    /* Archivmodus. Die Pfade DER ANLAGE gelten nur, wenn diese Bibliothek
     * dort installiert liegt (<Wurzel>/webfrontend/html/plugins/<ordner>,
     * physisch verglichen) oder der Aufrufer Wurzel UND Ordner ausdruecklich
     * nennt ($LBHOMEDIR und $LBPPLUGINDIR - so arbeiten die Pruefwerkzeuge
     * mit ihrer Attrappe und uninstall/uninstall mit der Anlage). Sonst ist
     * das ein ausgepacktes Archiv oder ein Pruefordner, und alles bleibt in
     * dessen eigenem Ordner.
     *
     * Bis 1.1.12 nahm ein Archiv unterhalb einer echten Wurzel diese Wurzel
     * und den Ordner 'robonect': cron.php aus dem Archiv fragte den Maeher
     * der Anlage, zaehlte ihr lauf.json hoch und schrieb in ihren
     * Zwischenspeicher /tmp/robonect; mower.php lieferte ihre Werte (in WSL
     * gemessen, Pruefung-Robonect-1.1.12, Faelle W3, W4). Bauart
     * tb_paths() (Spotpreis-Tibber 0.9.19). */
    $gefunden = $home;
    if ($home !== '') {
        $soll = @realpath($home . '/webfrontend/html/plugins/' . basename(__DIR__));
        $ist = @realpath(__DIR__);
        $installiert = ($soll !== false && $ist !== false && $soll === $ist);
        $ausdruecklich = $lbp_gilt && $home === rtrim((string) getenv('LBHOMEDIR'), '/');
        if (!$installiert && !$ausdruecklich) { $home = ''; }
    }
    if ($home !== '') {
        $p = array('config' => $home . '/config/plugins/' . $pd . '/mower.json',
                   'backup' => $home . '/config/plugins/' . $pd . '.backup.json',
                   'log' => $home . '/log/plugins/' . $pd . '/mower.log',
                   'datadir' => $home . '/data/plugins/' . $pd,
                   /* Die Upgrade-Marke liegt NEBEN dem Datenordner:
                    * purge_installation loescht den Ordner selbst
                    * (Regeln/06). preupgrade.sh legt sie an, postupgrade.sh
                    * raeumt sie weg; cron.php setzt aus, solange sie gilt
                    * (mo_upgrade_marke_gilt()). */
                   'marke' => $home . '/data/plugins/' . $pd . '.upgrade_laeuft',
                   /* Durchgang 01.10.2026: die Einmalmeldung der Oberflaeche
                    * (PRG, Regeln/04: Datenordner, 0600, 120 s) und der
                    * MQTT-Stand (vorgemerkte alte Praefixe, Zahl der
                    * gemeldeten Maeher) - der liegt NEBEN dem Konfigordner wie
                    * die Zweitschrift, damit ihn ein Update nicht abraeumt;
                    * preinstall.sh legt ihn bei einer Neuinstallation nach
                    * .alt, uninstall raeumt ihn ab. */
                   'flash' => $home . '/data/plugins/' . $pd . '/einmalmeldung.json',
                   'mqtt_stand' => $home . '/config/plugins/' . $pd . '.mqtt_stand.json',
                   'tmp' => '/tmp/' . $pd, 'lbhome' => $home,
                   // Der Ordnername wird gebraucht, wo eine Adresse auf das
                   // eigene Plugin zeigt - Endpunkt, Vorlage, Selbstpruefung.
                   'plugin' => $pd, 'archiv' => '');
        return $p;
    }
    /* Keine Wurzel: neben dem Plugin arbeiten, nie an einem festen Ort.
     * Bis 1.1.12 lagen Zwischenspeicher, Daten und Protokoll hier unter
     * sys_get_temp_dir()/<ordner> - mit dem Rueckfallnamen also unter
     * /tmp/robonect, dem Zwischenspeicher der Anlage. cron.php steigt ohne
     * Wurzel ohnehin vorher aus (mo_keine_wurzel_abbruch()). */
    $basis = dirname(dirname(__DIR__));
    $p = array('config' => $basis . '/config/mower.json',
               'backup' => $basis . '/config/mower.backup.json',
               'log' => $basis . '/log/mower.log',
               'datadir' => $basis . '/data',
               'marke' => $basis . '/data.upgrade_laeuft',
               'flash' => $basis . '/data/einmalmeldung.json',
               'mqtt_stand' => $basis . '/config/mower.mqtt_stand.json',
               'tmp' => $basis . '/tmp', 'lbhome' => '',
               'plugin' => $pd,
               // Die gefundene Wurzel, wenn diese Datei NICHT darin
               // installiert liegt - fuer die Meldung; sonst leer.
               'archiv' => $gefunden);
    return $p;
}

/* Fuer cron.php: ohne Wurzel nichts tun, eine Meldung auf stderr,
 * Rueckgabewert 1. Der Aufruf steht VOR allem, was schreibt, misst oder
 * sendet (Bauart tb_keine_wurzel_abbruch(), Spotpreis-Tibber 0.9.19). */
function mo_keine_wurzel_abbruch($programm)
{
    $p = mo_paths();
    if ($p['lbhome'] !== '') { return; }
    if ($p['archiv'] !== '') {
        fwrite(STDERR, $programm . ': Diese Datei liegt nicht in der Installation unter '
            . $p['archiv'] . "\n"
            . '(ausgepacktes Archiv oder Pruefordner). Damit nichts in die Anlage kommt,' . "\n"
            . 'wurde nichts gemessen, nichts gesendet und nichts geschrieben.' . "\n"
            . 'Abhilfe: das installierte Programm aufrufen oder LBHOMEDIR und LBPPLUGINDIR' . "\n"
            . 'ausdruecklich setzen.' . "\n");
        exit(1);
    }
    fwrite(STDERR, $programm . ': Es wurde kein LoxBerry-Wurzelverzeichnis gefunden.' . "\n"
        . '$LBHOMEDIR traegt kein config/plugins und data/plugins, und oberhalb von ' . __DIR__ . "\n"
        . 'traegt kein Verzeichnis config/plugins, data/plugins und config/system/general.json.' . "\n"
        . 'Es wurde nichts gemessen, nichts gesendet und nichts geschrieben.' . "\n");
    exit(1);
}

/**
 * Gilt die Upgrade-Marke aus preupgrade.sh?
 *
 * Zwischen purge_installation und postupgrade.sh liegt fast eine Minute, in
 * der die neue Cron-Datei schon laeuft (Regeln/06, am Geraet gemessen: Cron
 * 03:31:32, postinstall erst 03:32:24). Lief der Takt dort, schrieb er ein
 * frisches lauf.json (Zaehler 1), eine fehler.json mit nur dem neuen Eintrag
 * und eine statistik.json mit nur dem neuen Einsatz in den gerade geleerten
 * Datenordner; postupgrade.sh sah die Dateien und spielte die Rettung nicht
 * zurueck. Gemessen in WSL (Pruefung-Robonect-1.1.12, Fall L1): Zaehler 500
 * -> 1, fuenf Fehler -> 1, drei Einsaetze -> 1; und weil der Takt in der
 * Luecke die Ereignisse schon gesehen hatte, erkannte auch der naechste sie
 * nicht mehr.
 *
 * Die Marke gilt, wenn ihr Inhalt eine Zahl ist und hoechstens 3600 s alt
 * - und bis 300 s "aus der Zukunft": die Uhr kann zwischen preupgrade.sh und
 * hier ein Stueck zurueckspringen (Bauart Sprachsteuerung 0.11.9, Govee
 * 0.9.20). Aelter, weiter in der Zukunft oder ohne Zahl gilt sie nicht - eine
 * abgebrochene Installation darf den Takt nicht fuer immer stilllegen. Der
 * Inhalt wird VOR der Rechnung als Zahl geprueft. time() liefert in PHP
 * immer eine Zahl; der Fall "Uhr nicht lesbar" der Schalen-Bauart entsteht
 * hier nicht.
 */
function mo_upgrade_marke_gilt()
{
    $p = mo_paths();
    if (!is_file($p['marke'])) { return false; }
    $roh = trim((string) @file_get_contents($p['marke']));
    if (preg_match('/^[0-9]{1,12}\z/', $roh) !== 1) { return false; }
    $alter = time() - (int) $roh;
    return $alter >= -300 && $alter < 3600;
}

function mo_vorgaben()
{
    /* Herausgezogen aus mo_config(): die Vorgaben stehen weiterhin an
     * EINER Stelle, jetzt aber an einer abrufbaren. Die Sicherung
     * braucht die Schluesselliste, um Fremdes zu erkennen - ohne sie
     * koennte sie nur alles durchwinken. */
    return array(
    'mowers' => array(),          // [{name, ip, user, pass}]
    'cache_sec' => 20,
    /* Seit 1.1.4 die VORGABE fuer Maeher ohne eigenen Wert; je Maeher
     * stehen dieselben beiden Schluessel im Eintrag unter 'mowers'. Sie
     * bleiben hier, weil sonst jede aeltere Sicherungsdatei als "unbekannte
     * Einstellung" abgewiesen wuerde. */
    'blade_hours' => 200,         // Messerwechsel-Intervall in Betriebsstunden
    'blade_base' => 0,            // Betriebsstunden beim letzten Messerwechsel
    /* Gruppe 2 / MQTT (1.1.24, Entwurf rb E1): MQTT ab Werk AN - das LoxBerry-Plugins Musterprojekt holt Werte
     * und Befehle ueber MQTT. Gilt nur fuer neue Installationen: eine bestehende Konfiguration traegt den
     * Schluessel und behaelt ihren Wert (mo_cfg_vervollstaendigen() ergaenzt nur Fehlendes). */
    'mqtt_enabled' => 1,
    'mqtt_topic' => 'maeher',
    /* Befehlsbruecke (bin/befehlsbruecke.php, Entwurf rb E11): beide Haken ab Werk aus. Eine Sicherung bis 1.1.23
     * kennt sie nicht - mo_spaet_schluessel(). */
    'befehle_mqtt_ein' => 0,      // Befehle ueber MQTT annehmen
    'befehle_mqtt_steuern' => 0,  // zweiter Haken: Fahrbefehle (starten, anhalten, Betriebsarten)
    'notify' => array(),
    'tts' => array(),
    'meldung' => meld_vorgaben(mo_meld_anlaesse(), mo_meld_haken_vorgabe()),     // 1.1.41: Meldungen an SignalBot, ab Werk aus
    'schaubild' => schaubild_vorgaben(),
    'aktionstoken' => '',          // schuetzt ?cmd= (unangemeldeter Endpunkt)
    'stat_ein' => 0,              // Einsatzstatistik fuehren (ab Werk AUS)
    /* 1.1.33: die beiden Schluessel des Sprachmoduls (Regeln "Wann gesprochen wird", Herkunft uebernommener Sprechtoken).
     * Bis 1.1.32 fehlten sie hier: das Formular und mo_ansage_token_pflegen() schrieben sie in mower.json, mo_cfg_lage()
     * nannte sie "fremd", und der Reiter Test zeigte in "Konfiguration vollstaendig" ein Kreuz (am Geraet 07.11.2026:
     * mower.json traegt ansage_token_herkunft). Bauart Saugroboter 1.1.33 / Pumpenwacht 1.0.16. */
    'ansage_regeln' => ansage_regeln_vorgaben(),
    'ansage_token_herkunft' => array(),
);
}

/** Die Grenzen der Zahlen und Schalter - eine Stelle fuer Laden, Formular und Sicherung. */
function mo_grenzen()
{
    return array('cache_sec' => array(5, 300), 'blade_hours' => array(1, 2000), 'blade_base' => array(0, 100000),
        'mqtt_enabled' => array(0, 1), 'befehle_mqtt_ein' => array(0, 1), 'befehle_mqtt_steuern' => array(0, 1), 'stat_ein' => array(0, 1));
}

/** Eine gespeicherte Zahl fuer den Betrieb: ausserhalb der Grenzen gilt die naechste Grenze, ohne Zahl die Vorgabe. */
function mo_zahl_sicher($w, array $grenzen, $vorgabe)
{
    if (is_bool($w)) { $w = $w ? 1 : 0; }
    if ($grenzen === array(0, 1) && ($w === null || (is_string($w) && trim($w) === ''))) { return 0; }
    if (is_float($w) && abs($w) < 1e9) { $w = (int) $w; }
    if (!is_int($w) && !(is_string($w) && preg_match('/^\s*-?[0-9]{1,9}\s*\z/', $w))) { return (int) $vorgabe; }
    return max($grenzen[0], min($grenzen[1], (int) $w));
}

/** Hoechstzahl gefuehrter Maeher. Steht GENAU EINMAL - Formular, Speicher-
 *  Handler, Endpunkt und Vorlage holen sie hier. Bis 1.0.13 stand die 2
 *  zweimal und die 9 dreimal im Code. */
function mo_max_maeher() { return 9; }

/**
 * Die Konfiguration VERVOLLSTAENDIGEN, nicht nur ergaenzen.
 *
 * Ergaenzen heisst: beim Lesen tritt fuer einen fehlenden Schluessel seine
 * Vorgabe ein. Die Datei bleibt dann lueckenhaft, und "fehlt" ist von "steht
 * auf dem Vorgabewert" nicht mehr zu unterscheiden. Vervollstaendigen heisst:
 * fehlt ein Schluessel, wird er EINMAL mit seiner Vorgabe geschrieben.
 *
 * Rueckgabe: die Namen der Schluessel, die gefehlt haben - sonst liesse sich
 * die Pruefzeile im Reiter Test nicht schreiben.
 *
 * array_key_exists() und NICHT isset(): isset() haelt einen leeren Wert fuer
 * nicht vorhanden und wuerde eine bewusst geleerte Angabe jedes Mal
 * zurueckschreiben.
 */
function mo_cfg_vervollstaendigen(&$cfg)
{
    /* A4 (04.09.2026, gemessen): bis 1.1.3 wurde $cfg geprueft - also das
     * Ergebnis von mo_config(), und das ergaenzt die Vorgaben BEREITS
     * ($cfg += mo_vorgaben()). array_key_exists() fand darin nie eine
     * Luecke, die Rueckgabe war strukturell leer, und der Schreibzweig in
     * index.php lief nie an. Gemessen im Aktualisierungsfall: Datei mit drei
     * Schluesseln, Oberflaeche einmal geoeffnet, 177 Byte vorher wie
     * nachher - waehrend der Reiter Test "es fehlen 7 von 10" meldete. Eine
     * rote Zeile bei jedem Oeffnen ist eine abgeschaltete Pruefung.
     *
     * Gemessen wird jetzt, was in der DATEI steht. Ergaenzt wird $cfg
     * weiterhin, damit der erste Lauf nicht stirbt. */
    $p = mo_paths();
    $roh = is_file($p['config'])
        ? json_decode((string) @file_get_contents($p['config']), true) : null;
    if (!is_array($roh)) { $roh = array(); }
    $fehlten = array();
    foreach (mo_vorgaben() as $k => $v) {
        if (!array_key_exists($k, $roh)) { $fehlten[] = $k; }
        if (!array_key_exists($k, $cfg)) { $cfg[$k] = $v; }
    }
    /* Nr. 36 b, Stufe 2 (1.1.18): auch die Eintraege des Blocks tts - eine Konfiguration aus
     * 1.1.17 kennt sonos_zone/sonos_laut nicht. $cfg traegt sie schon (mo_config()); hier
     * werden sie genannt, damit Oberflaeche und Cron sie EINMAL in die Datei schreiben. */
    if (isset($roh['tts']) && is_array($roh['tts'])) {
        list(, $mo_tts_fehlten) = ansage_vervollstaendigen($roh['tts'], 'musicserver');
        foreach ($mo_tts_fehlten as $mo_n) { $fehlten[] = 'tts.' . $mo_n; }
    }
    return $fehlten;
}

/**
 * Die Fassung des Plugins - aus EINER Quelle, und zwar der, die auch
 * LoxBerry benutzt.
 *
 * A8 (04.09.2026, gemessen): der Endpunkt antwortete auf ?selftest=1 mit
 * "FASSUNG=1.1.0", waehrend alle drei .cfg 1.1.3 nannten - die Zahl stand
 * fest im Quelltext. Genau die Zeile, mit der man am Geraet feststellt,
 * welcher Stand antwortet, sagte seit drei Fassungen etwas Falsches.
 *
 * Eine PHP-Konstante waere eine zweite Quelle: das Hauswerkzeug, das die
 * Fassungsnummer setzt, kennt die drei .cfg und die README - eine Konstante
 * zoege es nicht mit, und sie liefe genauso auseinander.
 *
 * Rueckgabe: die Nummer, oder '' wenn sie nicht feststellbar ist. Leer heisst
 * leer und wird nicht durch eine geratene Zahl ersetzt.
 */
function mo_fassung()
{
    static $v = null;
    if ($v !== null) { return $v; }
    $v = '';
    $p = mo_paths();
    if ($p['lbhome'] !== '') {
        /* Der Schluessel der Plugin-Datenbank entsteht aus Autorenname,
         * E-Mail und Plugin-Namen und aendert sich bei einem Fork - gesucht
         * wird deshalb ueber den ORDNERNAMEN, nicht ueber den Schluessel. */
        $db = $p['lbhome'] . '/data/system/plugindatabase.json';
        if (is_file($db)) {
            $j = json_decode((string) @file_get_contents($db), true);
            if (is_array($j) && isset($j['plugins']) && is_array($j['plugins'])) {
                foreach ($j['plugins'] as $e) {
                    if (is_array($e) && isset($e['folder'], $e['version'])
                        && (string) $e['folder'] === (string) $p['plugin']) {
                        $v = (string) $e['version'];
                        break;
                    }
                }
            }
        }
    }
    if ($v === '') {
        /* Ausgepacktes Archiv: die plugin.cfg liegt zwei Ebenen ueber
         * webfrontend/html/. Bis 1.1.12 wurde zuerst DREI Ebenen hoeher
         * gesucht - das ist der Ordner UEBER dem Archiv, und eine fremde
         * plugin.cfg dort lieferte deren Nummer (in WSL gemessen:
         * "6.6.6", Pruefung-Robonect-1.1.12, Fall W9). Installiert gibt es
         * die plugin.cfg nicht (Regeln/06); dort gilt die Plugin-Datenbank
         * oben. */
        $cfg = dirname(dirname(__DIR__)) . '/plugin.cfg';
        if (is_file($cfg)) {
            $roh = (string) @file_get_contents($cfg);
            if (preg_match('/^VERSION=([^\r\n]+)/m', $roh, $m)) { $v = trim($m[1]); }
        }
    }
    return $v;
}

/**
 * Thema (klein, ausgeschrieben) -> Name des Feldes in der Statuszeile.
 *
 * A9 (04.09.2026, gemessen am gerenderten HTML): die Tabelle im Reiter MQTT
 * rechnete den Feldnamen mit strtoupper() aus dem Themennamen. Das geht bei
 * den meisten auf und bei vier nicht - 'batterie' ergibt BATTERIE, das Feld
 * heisst BATT; ebenso messer_rest/MESSER, messer_warn/MESSERWARN,
 * temperatur/TEMP. Vier von 55 Zeilen standen ohne Bedeutung da, und der
 * Ausfall war stumm: die Zeile erschien, nur die Spalte blieb leer.
 *
 * Ausgeschrieben statt gerechnet, und die Themenliste entsteht aus dieser
 * Tafel - damit gibt es die Zuordnung genau einmal. Leerer Wert heisst
 * ausdruecklich "kein Zahlenfeld": 'status' ist der Klartext.
 */
function mo_thema_feld()
{
    return array(
        'ok' => 'OK', 'code' => 'CODE', 'status' => '', 'maeherstatus' => '', 'modus' => 'MODUS',
        'batterie' => 'BATT', 'maeht' => 'MAEHT', 'laedt' => 'LAEDT',
        'fehler' => 'FEHLER', 'stunden' => 'STUNDEN', 'dauer' => 'DAUER',
        'messer_rest' => 'MESSER', 'messer_warn' => 'MESSERWARN',
        'temperatur' => 'TEMP', 'feuchte' => 'FEUCHTE', 'wlan' => 'WLAN',
        'timer' => 'TIMER',
    );
}

/**
 * Beschriftung eines Feldes fuer die Oberflaeche: die kurze Beschriftung,
 * und die lange Erklaerung dahinter, wenn es eine gibt.
 *
 * A11: die fuenfte Spalte von mo_felder() wird als Comment in die
 * Importvorlage geschrieben, und daraus macht Loxone Config den
 * ANZEIGENAMEN der Kachel. Sechs davon waren ganze Saetze (bis 95 Zeichen).
 * Die Beschriftung ist deshalb kurz; was zu erklaeren bleibt, steht in der
 * sechsten Spalte und erscheint nur in der Oberflaeche.
 */
function mo_feld_text($name)
{
    $f = mo_felder();
    if (!isset($f[$name])) { return ''; }
    $t = (string) $f[$name][4];
    if (isset($f[$name][5]) && $f[$name][5] !== '') { $t .= ' (' . $f[$name][5] . ')'; }
    return $t;
}

/**
 * Was steht in der Datei, und was steht darin, das es nicht gibt?
 *
 *   fehlend   in den Vorgaben, nicht in der Datei   -> wird geschrieben
 *   fremd     in der Datei, nicht in den Vorgaben   -> wird GENANNT
 *
 * Fremdes wird nicht geloescht: niemand weiss, ob dort der Rest einer
 * aelteren Fassung steht oder etwas, das der naechsten schon gehoert. Ein
 * wirkungsloser Eintrag, den niemand sieht, ist die stille Sorte Fehler.
 */
function mo_cfg_lage()
{
    $p = mo_paths();
    $vorgaben = mo_vorgaben();
    $datei = is_file($p['config'])
        ? json_decode((string) @file_get_contents($p['config']), true) : array();
    if (!is_array($datei)) { $datei = array(); }
    $fehlend = array_values(array_diff(array_keys($vorgaben), array_keys($datei)));
    $fremd   = array_values(array_diff(array_keys($datei), array_keys($vorgaben)));
    sort($fehlend); sort($fremd);
    return array('fehlend' => $fehlend, 'fremd' => $fremd,
                 'anzahl' => count($vorgaben), 'gesetzt' => count($datei));
}

/* ==================================================================
 * Die Lage der Konfigurationsdatei - und warum das eine eigene Funktion ist
 * ==================================================================
 *
 * GEMESSEN am 26.08.2026 an 1.0.13: eine vorhandene, aber unlesbare
 * Konfigurationsdatei (abgeschnittenes JSON, wie bei vollem Dateisystem oder
 * Stromausfall beim Schreiben) wurde stillschweigend als leer behandelt.
 * Ein einziger Aufruf der Oberflaeche, ohne einen Klick, hatte danach:
 *
 *     Maeher fort, Passwort fort, Nullpunkt auf 0, MQTT aus,
 *     Aktionstoken neu gewuerfelt  -> jede Loxone-Adresse antwortet 403
 *     und die ZWEITSCHRIFT mit der Werkseinstellung ueberschrieben.
 *
 * Keine Fehlermeldung, keine Protokollzeile. Der Anwender sah "Noch kein
 * Maeher eingerichtet". Gegenprobe mit heiler Datei: nichts geschah.
 *
 * Richtig ist: beschaedigte Datei einmalig als .kaputt liegen lassen, GENAU
 * EINE Protokollzeile, die Zweitschrift lesen und die Konfiguration daraus
 * wiederherstellen - und eine Wache, die die Zweitschrift nur ueberschreibt,
 * wenn wirklich eine Konfiguration MIT Token gespeichert wird.
 * ================================================================== */

/* Der Zustand der Konfiguration - ok | leer | zweitschrift | kaputt |
 * kaputt_ohne_zweitschrift - kommt ueber den Referenzparameter von
 * mo_config(). Hier stand bis kurz vor der Freigabe eine bequeme
 * Huelle mo_config_zustand(); sie hat niemand gerufen, und ein zweiter Weg
 * zu derselben Auskunft ist eine zweite Wahrheit. Gefunden von
 * Werkzeuge/tote_helfer.py. */

/**
 * Die Zweitschrift schreiben - mit Wache.
 *
 * Sie wird NUR ueberschrieben, wenn die Konfiguration ein Aktionstoken
 * traegt. Ohne diese Wache genuegt ein Aufruf der Oberflaeche mit
 * beschaedigter Datei, um die letzte gute Sicherung zu vernichten.
 */
function mo_zweitschrift_schreiben($cfg)
{
    if (!is_array($cfg) || trim((string) (isset($cfg['aktionstoken']) ? $cfg['aktionstoken'] : '')) === '') {
        return false;
    }
    $p = mo_paths();
    $js = json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($js === false) { return false; }
    $ok = mo_write_atomic($p['backup'], $js, 0600);
    return $ok;
}

/**
 * Der Nur-Lesen-Riegel fuer den unangemeldeten Endpunkt.
 *
 * A1 (06.09.2026, gemessen): mower.php pruefte das Token ueber mo_cfg_ro()
 * und war damit fuer die Aktionszweige lesend - der OFFENE Statuszweig ging
 * aber ueber mo_state() -> mo_config() mit $erzeugen = true. Gemessen an
 * einem nachgebauten LoxBerry (Konfigordner fort, Zweitschrift daneben):
 * ein Aufruf ohne jeden Parameter und ohne Token legte mower.json an,
 * 686 Byte, mit Kennwort und Aktionstoken. Dasselbe fuer ?refresh=1,
 * ?json=1, ?debug=1 und ?dev=N; die Tokenzweige legten nichts an.
 *
 * Ein Schalter an mo_config() allein reicht nicht: geschrieben wird ueber
 * mo_state(), mo_mowers() und mo_log(), die alle mo_config() ohne Argument
 * rufen. Deshalb ein Riegel fuer den ganzen Prozess - mower.php legt ihn
 * als Erstes um, cron.php und die Oberflaeche nicht.
 *
 * Rueckgabe: der aktuelle Stand. mo_nur_lesen(true) legt ihn um.
 */
function mo_nur_lesen($setzen = null)
{
    static $an = false;
    if ($setzen !== null) { $an = (bool) $setzen; }
    return $an;
}

/**
 * $erzeugen = false: NUR LESEN. Der unangemeldete Endpunkt ruft so.
 *
 * A6 (04.09.2026, gemessen): eine tokenlose, korrekt mit HTTP 403
 * abgewiesene Anfrage an mower.php legte config/plugins/<ordner>/mower.json
 * an - 262 Byte, mit Kennwort und Aktionstoken, aus der Zweitschrift
 * geheilt. Bedingung: Konfigordner fort, Zweitschrift daneben vorhanden.
 * Das ist kein Sonderfall, sondern der Zustand nach JEDEM Upgrade:
 * purge_installation raeumt den Ordner ab, die Zweitschrift daneben
 * ueberlebt. Ohne Zweitschrift entstand nichts - der Schutz selbst greift.
 *
 * Die Selbstheilung ist richtig; sie gehoert nur hinter die Anmeldung.
 */
function mo_config(&$zustand = null, $erzeugen = true) {
    /* A1: der Riegel steht VOR allem anderen. Wer nur lesen darf, schreibt
     * auch dann nicht, wenn ein Aufrufer $erzeugen vergisst. */
    if (mo_nur_lesen()) { $erzeugen = false; }
    static $gemeldet = false;
    /* GEMESSEN beim Bauen dieser Fassung: die Zeile im Reiter Test meldete
     * "in Ordnung", obwohl die Datei beschaedigt war. Grund: der ERSTE
     * Aufruf heilt sie, und jeder spaetere sieht eine heile Datei. Der
     * Anwender haette nie erfahren, dass etwas war - nur das Protokoll
     * wusste es. Ein geheilter Schaden ist aber kein Nicht-Schaden.
     *
     * Deshalb wird der zuerst festgestellte Zustand fuer die Dauer des
     * Prozesses gemerkt. Er wird NICHT ueberschrieben, sobald spaetere
     * Aufrufe 'ok' finden - das ist genau die Auskunft, um die es geht. */
    static $erster_zustand = null;
    $p = mo_paths();
    $zustand = 'ok';
    $cfg = null;

    $roh = is_file($p['config']) ? (string) @file_get_contents($p['config']) : null;
    if (!in_array(trim((string) $roh), array('', '{}', '[]'), true)) {
        $cfg = json_decode($roh, true);
        if (!is_array($cfg)) {
            /* Beschaedigt. Einmal beiseitelegen, damit sie nicht verloren
             * geht und der naechste Lauf nicht wieder daran haengt - und
             * GENAU EINE Protokollzeile je Prozess. */
            $zustand = 'kaputt';
            $cfg = null;
            /* A9 (06.09.2026, gemessen): ein mit HTTP 403 abgewiesener Aufruf
             * legte mower.json.kaputt an und schrieb eine Protokollzeile -
             * je Anfrage eine, denn $gemeldet haelt nur innerhalb EINES
             * Prozesses. Drei Aufrufe von aussen ergaben drei Zeilen.
             * Beiseitelegen ist Schreiben und gehoert hinter $erzeugen; der
             * ZUSTAND 'kaputt' wird weiterhin gemeldet, nur eben still. */
            if ($erzeugen && !$gemeldet) {
                $gemeldet = true;
                $beiseite = $p['config'] . '.kaputt';
                /* Ueber den gemeinsamen Schreibweg, nicht mit copy(): copy()
                 * legt mit den Rechten des Prozesses an (gemessen 644 bei
                 * umask 022, Pruefung-Robonect-1.1.11 Fall K1) - und die
                 * Datei traegt das Kennwort, soweit es vor der Beschaedigung
                 * steht. $roh ist der Inhalt, byteweise. */
                if (!is_file($beiseite)) { mo_write_atomic($beiseite, $roh, 0600); }
                /* mo_log_roh und nicht mo_log: mo_log liest fuer die
                 * Passwortmaskierung die Konfiguration - von hier aus waere
                 * das eine Rekursion. In dieser Meldung steht ohnehin kein
                 * Passwort. */
                mo_log_roh('Die Konfigurationsdatei ist kein gueltiges JSON. Sie liegt jetzt als '
                     . basename($beiseite) . '; es wird die Zweitschrift benutzt.');
            }
        }
    }

    if ($cfg === null) {
        // Fehlend, leer, "{}" oder beschaedigt: die Zweitschrift lesen.
        $bk = is_file($p['backup']) ? json_decode((string) @file_get_contents($p['backup']), true) : null;
        if (is_array($bk) && $bk) {
            $cfg = $bk;
            $zustand = ($zustand === 'kaputt') ? 'kaputt' : 'zweitschrift';
            /* Wiederherstellen, nicht nur lesen: sonst laeuft der Dienst beim
             * naechsten Mal wieder in dieselbe Datei. Bei einer beschaedigten
             * Datei wird sie ueberschrieben - das Original steht als .kaputt
             * daneben. */
            /* A18: is_dir() davor. Ohne die Wache meldete jeder Pruef-
             * lauf unter PHP 7.4 "mkdir(): File exists" - eine Meldung,
             * die keine ist, und die naechste echte geht darin unter.
             * A6: geschrieben wird nur, wenn der Aufrufer es darf. */
            if ($erzeugen) {
                if (!is_dir(dirname($p['config']))) { @mkdir(dirname($p['config']), 0775, true); }
                $js = json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($js !== false) { mo_write_atomic($p['config'], $js, 0600); }
            }
        } else {
            $cfg = array();
            if ($zustand === 'kaputt') { $zustand = 'kaputt_ohne_zweitschrift'; }
            elseif (in_array(trim((string) $roh), array('', '{}', '[]'), true)) { $zustand = 'leer'; }
        }
    }

    if ($erster_zustand === null || $erster_zustand === 'ok') { $erster_zustand = $zustand; }
    $zustand = $erster_zustand;

    if (!is_array($cfg)) { $cfg = array(); }
    $cfg += mo_vorgaben();
    if (!is_array($cfg['mowers'])) { $cfg['mowers'] = array(); }
    if (empty($cfg['mowers']) && !empty($cfg['ip'])) { // Migration Einzelgeraet
        $cfg['mowers'] = array(array('name' => 'Rasenmaeher', 'ip' => (string) $cfg['ip'],
            'user' => (string) (isset($cfg['user']) ? $cfg['user'] : ''), 'pass' => (string) (isset($cfg['pass']) ? $cfg['pass'] : '')));
    }
    /* A5 (04.09.2026, gemessen): die Altschluessel wurden gelesen, aber nicht
     * entfernt. Ueber "$neu = $cfg" beim Speichern wanderten sie zurueck in
     * die Datei, die Sicherung nahm sie mit - und die Lesefunktion wies die
     * EIGENE Sicherung als "Unbekannte Einstellung: ip, user, pass" ab. Der
     * Umzug auf einen zweiten LoxBerry scheiterte damit genau bei den
     * Anlagen, die schon laenger laufen. Die Migration raeumt jetzt auf. */
    unset($cfg['ip'], $cfg['user'], $cfg['pass']);
    if (!is_array($cfg['notify'])) { $cfg['notify'] = array(); }
    if (!is_array($cfg['tts'])) { $cfg['tts'] = array(); }
    $cfg['notify'] += array('audio' => 1, 'push' => 0, 'fehler' => 1, 'fertig' => 1, 'messer' => 1, 'akku' => 0);
    foreach ($cfg['notify'] as $mo_k => $mo_w) { $cfg['notify'][$mo_k] = empty($mo_w) ? 0 : 1; }
    $mo_vor = mo_vorgaben();
    foreach (mo_grenzen() as $mo_k => $mo_g) { $cfg[$mo_k] = mo_zahl_sicher($cfg[$mo_k], $mo_g, $mo_vor[$mo_k]); }
    $cfg['mqtt_topic'] = mo_mqtt_praefix(is_scalar($cfg['mqtt_topic']) ? $cfg['mqtt_topic'] : '');
    if (!is_scalar($cfg['aktionstoken'])) { $cfg['aktionstoken'] = ''; }
    /* Nr. 36 b, Stufe 2 (1.1.18): die Vorgaben des Blocks tts kommen aus der gemeinsamen
     * Sprachausgabe - dieselben Werte wie bis 1.1.17 (ab Werk unveraendert: Music Server ohne
     * IP; eingeschaltet wird mit dem Haken notify.audio), seit Modul 1.1.x dazu sonos_zone und
     * sonos_laut. Vorhandene Werte bleiben; die Sprechtoken sind Geheimnisse. */
    if (!$cfg['tts']) { $cfg['tts'] = ansage_werk_block(); }     // 1.1.27: nie gesetzt = ab Werk EIN; ein gespeicherter bleibt
    list($cfg['tts']) = ansage_vervollstaendigen($cfg['tts'], 'musicserver');
    return $cfg;
}

function mo_mowers() {
    $cfg = mo_config();
    /* Messerwechsel je Maeher (1.1.4): die beiden globalen Schluessel sind
     * jetzt die VORGABE. Traegt ein Maeher eigene Werte, gelten seine.
     * Traegt er keine, erbt er die Vorgabe - und verhaelt sich damit genau
     * wie bisher. Das ist der Aktualisierungsfall, und er darf sich nicht
     * still aendern. */
    $iv_vor = $cfg['blade_hours'];
    $np_vor = $cfg['blade_base'];
    $gr = mo_grenzen();
    $out = array(); $n = 0;
    foreach ((array) $cfg['mowers'] as $m) {
        $m = (array) $m;
        if (trim((string) (isset($m['ip']) ? $m['ip'] : '')) === '') { continue; }
        $n++;
        $eigen_iv = isset($m['blade_hours']) && $m['blade_hours'] !== '';
        $eigen_np = isset($m['blade_base']) && $m['blade_base'] !== '';
        $out[$n] = array('name' => trim((string) (isset($m['name']) ? $m['name'] : '')) !== '' ? trim((string) $m['name']) : ('Rasenmaeher ' . $n),
                         'ip' => trim((string) $m['ip']),
                         'user' => (string) (isset($m['user']) ? $m['user'] : ''),
                         'pass' => (string) (isset($m['pass']) ? $m['pass'] : ''),
                         'blade_hours' => $eigen_iv ? mo_zahl_sicher($m['blade_hours'], $gr['blade_hours'], $iv_vor) : $iv_vor,
                         'blade_base'  => $eigen_np ? mo_zahl_sicher($m['blade_base'], $gr['blade_base'], $np_vor) : $np_vor,
                         /* Damit die Oberflaeche "eigener Wert" von "geerbt"
                          * unterscheiden kann, ohne die Rohdaten ein zweites
                          * Mal auszuwerten. */
                         'blade_eigen' => ($eigen_iv || $eigen_np) ? 1 : 0);
    }
    return $out;
}
/** Steht unter der Nummer noch der Maeher $m? Waehrend eines Abrufs kann er ausgetragen worden sein. */
function mo_noch_da($n, $m) { $x = mo_mower($n); return $x !== null && $x['ip'] === $m['ip']; }
function mo_mower($n) { $m = mo_mowers(); $n = max(1, (int) $n); return isset($m[$n]) ? $m[$n] : null; }

/**
 * Vom gezaehlten Maeher zurueck auf seine Stelle in der Konfigurationsdatei.
 *
 * mo_mowers() ueberspringt Zeilen ohne Adresse und zaehlt die uebrigen ab 1.
 * Wer in die ROHE Konfiguration schreibt, braucht denselben Weg rueckwaerts -
 * und er steht deshalb hier genau einmal. Die Zaehlung noch einmal
 * hinzuschreiben waere eine zweite Wahrheit; laeuft sie auseinander, schreibt
 * ein Quittieren den Nullpunkt des falschen Maehers.
 *
 * Rueckgabe: der Schluessel im Feld $roh['mowers'], oder null.
 */
function mo_mower_pos($roh, $dev)
{
    if (!is_array($roh) || !isset($roh['mowers']) || !is_array($roh['mowers'])) { return null; }
    $k = 0;
    foreach ($roh['mowers'] as $i => $m) {
        $m = (array) $m;
        if (trim((string) (isset($m['ip']) ? $m['ip'] : '')) === '') { continue; }
        $k++;
        if ($k === max(1, (int) $dev)) { return $i; }
    }
    return null;
}

/**
 * Zufallstoken fuer die schaltenden Aufrufe (?cmd=).
 *
 * Der Endpunkt liegt im unangemeldeten Bereich, damit Loxone ihn ohne
 * Zugangsdaten erreicht. Ohne Token koennte jedes Geraet im Netz den
 * Maeher starten oder stoppen.
 */
function mo_token_erzeugen($laenge = 24) {
    $zeichen = 'abcdefghijkmnpqrstuvwxyz23456789';
    $t = '';
    for ($i = 0; $i < $laenge; $i++) {
        $t .= $zeichen[random_int(0, strlen($zeichen) - 1)];
    }
    return $t;
}
function mo_tmpdir() { $p = mo_paths(); if (!is_dir($p['tmp'])) { @mkdir($p['tmp'], 0775, true); } return $p['tmp']; }
/**
 * Die letzten $max Zeilen einer Datei - ohne sie ganz einzulesen.
 *
 * Bis 1.0.3 wurde das Protokoll mit file() vollstaendig in den Speicher
 * geholt, umgedreht und abgeschnitten. Bei den 512 kB, ab denen gekuerzt
 * wird, sind das rund 1,4 MB Spitzenspeicher.
 *
 * Der oft empfohlene Weg ueber das Programm "tail" spart zwar Speicher,
 * ist aber wegen des zusaetzlichen Prozesses LANGSAMER als das, was er
 * ersetzen soll. An einer 522-kB-Datei gemessen (200 Zeilen Ausgabe):
 *
 *     file() + array_reverse   0,8 ms   1436 KB
 *     exec("tail -n 200")      1,7 ms     34 KB
 *     rueckwaerts mit fseek    0,3 ms     34 KB
 *
 * Rueckwaerts lesen ist bei beidem besser und kommt ohne fremdes Programm
 * aus. Rueckgabe in Dateireihenfolge (aelteste zuerst).
 */
function mo_log_tail($datei, $max = 200, $block = 8192) {
    $fp = @fopen($datei, 'rb');
    if (!$fp) { return array(); }
    fseek($fp, 0, SEEK_END);
    $rest = ftell($fp);
    $puffer = '';
    while ($rest > 0 && substr_count($puffer, "\n") <= $max) {
        $lese = (int) min($block, $rest);
        $rest -= $lese;
        fseek($fp, $rest, SEEK_SET);
        $puffer = fread($fp, $lese) . $puffer;
    }
    fclose($fp);
    $zeilen = preg_split('/\R/', $puffer, -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($zeilen)) { return array(); }
    return array_slice($zeilen, -$max);
}

/**
 * Eine Zeile ins Protokoll schreiben, OHNE die Konfiguration zu lesen.
 *
 * mo_log() maskiert Passwoerter und liest dafuer die Konfiguration. Wer aus
 * mo_config() heraus protokollieren will, kann das nicht benutzen - es waere
 * eine Rekursion. Diese Fassung nimmt den Text, wie er ist; sie wird nur mit
 * Meldungen gerufen, in denen kein Geheimnis stehen kann.
 */
function mo_log_roh($msg) {
    $p = mo_paths(); $f = $p['log'];
    if (!is_dir(dirname($f))) { @mkdir(dirname($f), 0775, true); }
    mo_log_kappen($f);
    @file_put_contents($f, '[' . date('Y-m-d H:i:s') . '] ' . mo_zeile_saeubern($msg) . "\n", FILE_APPEND);
}

function mo_log_kappen($f)
{
    clearstatcache(true, $f);
    if (is_file($f) && filesize($f) > 512000) { mo_write_atomic($f, implode("\n", mo_log_tail($f, 200)) . "\n"); }
}

function mo_log($msg) {
    $p = mo_paths(); $f = $p['log'];
    if (!is_dir(dirname($f))) { @mkdir(dirname($f), 0775, true); }
    mo_log_kappen($f);
    // Sicherheitsnetz: falls je ein Passwort in eine Meldung geraet, wird es maskiert
    /* Erst ab vier Zeichen maskieren.
       Ein Passwort wie "a" oder "abc" haette sonst jedes Vorkommen dieser
       Buchstabenfolge in JEDER Meldung durch *** ersetzt - aus
       "Status=maeht Batterie=80%" waere bei Passwort "at" ein
       "St***us=m***eht ..." geworden. Unter vier Zeichen ist die
       Maskierung schaedlicher als der Schutz, den sie bringt; sie ist
       ohnehin nur ein Sicherheitsnetz fuer den Fall, dass ein Passwort je
       in eine Meldung geraet. */
    $cfg = mo_config();
    foreach ((array) $cfg['mowers'] as $m) {
        $pw = (string) (isset($m['pass']) ? $m['pass'] : '');
        if (strlen($pw) >= 4) { $msg = str_replace($pw, '***', $msg); }
    }
    /* A13 (06.09.2026, gemessen): ?cmd=stop&p=%0a[2026-01-01 00:00:00] ...
     * schrieb eine zweite, frei erfundene Zeile ins Protokoll. mo_log() war
     * die einzige Stelle der Linie, an der ungeprueftes Fremdwort in eine
     * Zeile geht - der MQTT-Weg schliesst dieselbe Klasse seit 1.0.13. */
    @file_put_contents($f, '[' . date('Y-m-d H:i:s') . '] ' . mo_zeile_saeubern($msg) . "\n", FILE_APPEND);
}

/* ==================================================================
 * A12 - Ein Dauerzustand gehoert in die gebremste Meldung
 * ==================================================================
 *
 * GEMESSEN am Geraet (06.09.2026): mower.log trug 604 Zeilen, ALLE vom
 * Schluessel status_1, rund 1,3 je Minute, auf einer Ramdisk. Der Filter
 * "nur bei Aenderung" griff nie, weil der Wortlaut abwechselte:
 *
 *     Status=Connection timed out after 3003 milliseconds ...
 *     Status=antwortet gerade nicht ...
 *
 * Das ist derselbe Zustand mit zwei Woertern: der Abruf laeuft in die
 * Zeitgrenze, danach steht 60 s lang der Stumm-Merker. Verglichen wird
 * deshalb die KLASSE (der Grund), nicht der Wortlaut - und zusaetzlich eine
 * Frist, damit ein Dauerzustand hoechstens einmal je Stunde eine Zeile
 * kostet. Wie viele Meldungen dabei zusammengefasst wurden, steht in der
 * Zeile; sonst sieht ein stiller Zeitraum aus wie ein ruhiger.
 *
 * $klasse leer heisst: wie bisher am Wortlaut vergleichen.
 */
function mo_log_if_changed($key, $line, $klasse = '', $frist = 3600) {
    $f = mo_tmpdir() . '/last_' . $key . '.json';
    $alt = mo_json_lesen($f);
    $alt += array('klasse' => null, 'line' => null, 'ts' => 0, 'zahl' => 0);
    $vergleich = ($klasse !== '') ? 'klasse' : 'line';
    $jetzt = ($klasse !== '') ? $klasse : $line;
    $neu = ($alt[$vergleich] === null) || ((string) $alt[$vergleich] !== (string) $jetzt);
    $seit = time() - (int) $alt['ts'];
    $ueberfaellig = $seit < -5 || $seit >= max(60, (int) $frist);
    if (!$neu && !$ueberfaellig) {
        $alt['zahl'] = (int) $alt['zahl'] + 1;
        mo_write_json($f, $alt);
        return false;
    }
    $zusatz = '';
    if (!$neu && (int) $alt['zahl'] > 0) {
        $zusatz = ' (unveraendert, ' . ((int) $alt['zahl'] + 1) . ' gleichartige Meldungen seit '
                . date('H:i', (int) $alt['ts']) . ')';
    }
    mo_log($key . ': ' . $line . $zusatz);
    mo_write_json($f, array('klasse' => ($klasse !== '' ? $klasse : null),
                            'line' => $line, 'ts' => time(), 'zahl' => 0));
    return true;
}

/* ---------------- Zugriff auf das Robonect-Modul ---------------- */

/* ==================================================================
 * Zeitgrenzen - und warum ein stummer Maeher gemerkt wird
 * ==================================================================
 *
 * Bis 1.0.3 wartete jeder Abruf 8 Sekunden. Nachgemessen gegen ein
 * Gegenstueck, das die Verbindung annimmt und dann schweigt (der schlimmste
 * Fall - ein abgeschaltetes Geraet weist die Verbindung sofort ab und kostet
 * nichts):
 *
 *     ein einzelner mo_api()          8,0 s
 *     mo_state() (status + health)   16,0 s   <- ZWEI Abrufe je Maeher
 *     mo_events_check(), 2 Maeher    32,0 s
 *     danach die Schleife im Cron     0,0 s   <- der Cache greift
 *     mower.php mit leerem Cache     16,1 s   <- das sieht Loxone
 *
 * Drei Dinge folgen daraus:
 *
 * 1. Die 16 Sekunden je Maeher kommen nicht von einem langen Abruf, sondern
 *    von ZWEI Abrufen: status und health. Faellt schon status aus, braucht
 *    health gar nicht mehr versucht zu werden.
 *
 * 2. Die 16,1 Sekunden in mower.php sind der eigentliche Schaden. Ein
 *    Loxone-Miniserver bricht einen virtuellen HTTP-Eingang nach wenigen
 *    Sekunden ab - er bekommt also gar nichts, waehrend auf dem LoxBerry
 *    ein Arbeiter blockiert ist.
 *
 * 3. Der Cron ruft NICHT doppelt ab. Die zweite Schleife kostet 0,0 s, weil
 *    mo_state() das Ergebnis zwischenspeichert - auch das gescheiterte.
 *
 * Abhilfe: Zeitgrenze auf 3 Sekunden (ein Maeher im eigenen WLAN antwortet
 * in unter 200 ms), health nur nach erfolgreichem status, und ein Merker
 * fuer "antwortet gerade nicht". Solange der steht, kehrt mo_api sofort
 * zurueck, statt erneut zu warten.
 * ================================================================== */

/** Wie lange ein stummer Maeher als stumm gilt, in Sekunden. */
define('MO_STUMM_SEK', 60);

/** Juenger als $frist Sekunden? Ein Zeitstempel in der Zukunft (Uhr zurueckgestellt) zaehlt nicht. */
function mo_datei_frisch($f, $frist) {
    if (!is_file($f)) { return false; }
    $alter = time() - (int) @filemtime($f);
    return $alter >= -5 && $alter < $frist;
}

/** Merker: antwortet dieser Maeher gerade nicht? */
function mo_stumm($dev) { return mo_datei_frisch(mo_tmpdir() . '/stumm_' . (int) $dev, MO_STUMM_SEK) ? 1 : 0; }
function mo_stumm_setzen($dev) { @touch(mo_tmpdir() . '/stumm_' . (int) $dev); }
/* A24 (06.09.2026, gemessen): ohne die Wache erzeugte JEDER erfolgreiche
 * Abruf zwei Meldungen "unlink(/tmp/robonect/stumm_1): No such file or
 * directory" - zwei, weil mo_api_roh() je Abruf zweimal laeuft (status und
 * health). Unter 7.4 wie unter 8.4. Dieselbe Klasse, die mo_json_lesen()
 * weiter unten ausdruecklich behandelt. */
function mo_stumm_loeschen($dev) {
    $f = mo_tmpdir() . '/stumm_' . (int) $dev;
    if (is_file($f)) { @unlink($f); }
}

/**
 * Ruft die JSON-Schnittstelle auf. Zugangsdaten per HTTP-Basic-Auth
 * (nicht in der URL).
 *
 * $tmo ist die Zeitgrenze in Sekunden. 3 statt 8: siehe oben.
 */
/* ==================================================================
 * D3/D4 (26.08.2026): zwei Befunde an genau dieser Funktion
 * ==================================================================
 *
 * 1. Die Zeitgrenze galt nur fuers LESEN. Bis 1.0.13 stand hier
 *    stream_context_create(... 'timeout' => 3 ...). Diese Angabe deckt den
 *    VERBINDUNGSAUFBAU nicht ab; dafuer gilt default_socket_timeout, ab Werk
 *    SECHZIG Sekunden. Getroffen hat das genau den Fall, fuer den die drei
 *    Sekunden gedacht waren: ein Maeher im Standby, der Pakete verwirft. Ein
 *    abgeschaltetes Geraet weist die Verbindung sofort ab und kostet nichts.
 *    Mit curl gilt CURLOPT_CONNECTTIMEOUT neben CURLOPT_TIMEOUT.
 *
 * 2. 'ignore_errors' => true lieferte auch bei HTTP 401 einen Rumpf. Der
 *    Aufruf war damit nicht false, der Stumm-Merker wurde sogar GELOESCHT,
 *    json_decode scheiterte, und die Oberflaeche schrieb "keine Verbindung".
 *    Ein falsches Passwort war von einem toten Geraet nicht zu unterscheiden.
 *    Der Statuscode wird jetzt ausgewertet und benannt.
 *
 * Rueckgabe von mo_api_roh(): array(Daten|null, Grund, Klartext).
 * Grund ist einer von: '' (alles gut), 'anmeldung', 'abgewiesen',
 * 'keine_antwort', 'kein_json', 'stumm', 'nicht_konfiguriert'.
 * ================================================================== */
/**
 * C1 (Durchgang 01.10.2026, Bauart A): eine Adresse ueber den Datenstrom-Weg
 * abrufen und den HTTP-Code aus den Kopfzeilen des Stroms lesen.
 *
 * Bis 1.1.14 las der Ersatzweg ohne curl den Code aus der alten
 * Kopfzeilen-Variable von PHP. PHP 8.5 meldet sie schon beim Uebersetzen als
 * ueberholt (gemessen: php -l, viermal in dieser Datei); mit eingeschalteter
 * Fehleranzeige stand die Meldung vor der Antwort an Loxone und verdarb das
 * JSON. PHP 9 soll sie abschaffen - dann hiesse jeder Code 0, und ein 401
 * waere von einer leeren Antwort nicht mehr zu unterscheiden.
 *
 * fopen() mit dem Kontext, dann stream_get_meta_data()['wrapper_data']: es
 * gilt die LETZTE Statuszeile. Bauform ap_http_abruf() (APC-UPS 1.2.17).
 * Rueckgabe: array(Inhalt oder false, Code; 0 = kein Code erkennbar).
 */
function mo_http_abruf($url, $ctx)
{
    $fp = @fopen($url, 'rb', false, $ctx);
    if ($fp === false) {
        return array(false, 0);
    }
    $meta = @stream_get_meta_data($fp);
    $t = @stream_get_contents($fp);
    @fclose($fp);
    $code = 0;
    $kopf = (is_array($meta) && isset($meta['wrapper_data']) && is_array($meta['wrapper_data']))
        ? $meta['wrapper_data'] : array();
    foreach ($kopf as $z) {
        if (is_string($z) && preg_match('#^HTTP/\S+\s+([0-9]{3})#', $z, $m)) {
            $code = (int) $m[1];
        }
    }
    if ($t === false) { $t = ''; }
    return array($t, $code);
}

/** Das Modul schreibt Fehlertexte in Latin-1 (am Geraet gemessen): gueltige UTF-8-Folgen bleiben, jedes andere Byte wird umgesetzt. */
function mo_utf8($s)
{
    $s = (string) $s;
    if (preg_match('//u', $s) === 1) { return $s; }
    $neu = preg_replace_callback('/[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]'
        . '|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}|[\x80-\xFF]/', function ($m) {
        $b = ord($m[0]);
        return strlen($m[0]) > 1 ? $m[0] : chr(0xC0 | ($b >> 6)) . chr(0x80 | ($b & 0x3F));
    }, $s);
    return is_string($neu) ? $neu : $s;
}

/** Eine Antwort des Moduls ohne Kennwoerter: cmd=wlan traegt die des WLAN im Klartext (ap.password, station.password). */
function mo_ohne_kennwort($w)
{
    if (!is_array($w)) { return $w; }
    foreach ($w as $k => $v) {
        if (is_array($v)) { $w[$k] = mo_ohne_kennwort($v); }
        elseif ($v !== '' && $v !== null && preg_match('/pass|kennwort|psk|pwd|secret|key/i', (string) $k)) { $w[$k] = '***'; }
    }
    return $w;
}

/* C3 (Durchgang 01.10.2026): $stumm_beachten = false fuer Befehle und das
 * Quittieren - sie fragen das Modul immer selbst, auch wenn ein Abruf eben
 * in die Zeitgrenze lief. */
function mo_api_roh($cmd, $dev = 1, $extra = '', $tmo = 3, $stumm_beachten = true) {
    $m = mo_mower($dev);
    if ($m === null) { return array(null, 'nicht_konfiguriert', 'Mäher nicht konfiguriert'); }
    // Antwortet er gerade nicht, gar nicht erst warten.
    if ($stumm_beachten && mo_stumm($dev)) { return array(null, 'stumm', mo_text_nicht_erreichbar()); }

    $url = 'http://' . $m['ip'] . '/json?cmd=' . rawurlencode($cmd) . ($extra !== '' ? '&' . $extra : '');
    $kopf = array('Accept: application/json');
    if ($m['user'] !== '' || $m['pass'] !== '') {
        $kopf[] = 'Authorization: Basic ' . base64_encode($m['user'] . ':' . $m['pass']);
    }

    $r = false; $code = 0; $netzfehler = '';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, max(1, (int) $tmo));
        curl_setopt($ch, CURLOPT_TIMEOUT, max(2, (int) $tmo + 2));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $kopf);
        curl_setopt($ch, CURLOPT_USERAGENT, 'LoxBerry Robonect');
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        $r = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($r === false) { $netzfehler = (string) curl_error($ch); }
        if (PHP_VERSION_ID < 80000) { curl_close($ch); }
    } else {
        /* Ohne curl: die Lesegrenze gilt weiterhin nur fuers Lesen, also
         * wird default_socket_timeout fuer die Dauer des Aufrufs gesetzt und
         * danach zurueckgestellt. Sonst wartet der Aufruf bis zu 60 s. */
        $alt = ini_get('default_socket_timeout');
        @ini_set('default_socket_timeout', (string) max(1, (int) $tmo));
        /* A2 (04.09.2026, gemessen): der curl-Zweig verbietet Weiterleitungen
         * (CURLOPT_FOLLOWLOCATION false), dieser hier tat es nicht.
         * file_get_contents folgt ab Werk bis zu zwanzigmal UND schickt die
         * Kopfzeile "Authorization: Basic" erneut mit. An einer Attrappe
         * gemessen: ohne curl kamen Benutzername und Kennwort des Maehers am
         * Umleitungsziel an, mit curl nicht. Zwei Abrufwege muessen sich
         * gleich verhalten - sonst haengt die Sicherheit daran, welche
         * Erweiterungen zufaellig installiert sind. */
        $ctx = stream_context_create(array('http' => array(
            'timeout' => $tmo, 'header' => implode("\r\n", $kopf) . "\r\n",
            'user_agent' => 'LoxBerry Robonect', 'ignore_errors' => true,
            'follow_location' => 0, 'max_redirects' => 1)));
        /* C1 (Durchgang 01.10.2026): Code aus den Kopfzeilen des Stroms,
         * nicht mehr aus der alten Kopfzeilen-Variable (mo_http_abruf()). */
        list($r, $code) = mo_http_abruf($url, $ctx);
        @ini_set('default_socket_timeout', (string) $alt);
    }

    if ($r === false) {
        /* Nur ein ausgebliebener Status oder Befehl macht den Maeher stumm: health, error und timer beantwortet das Modul zeitweise
         * erst nach mehr als 5 s (am Geraet gemessen), und danach galt er 60 s lang als nicht erreichbar. */
        if (in_array($cmd, array('status', 'mode', 'start', 'stop'), true) && mo_noch_da($dev, $m)) { mo_stumm_setzen($dev); }
        return array(null, 'keine_antwort',
                     $netzfehler !== '' ? $netzfehler : 'keine Antwort in ' . (int) $tmo . ' s');
    }
    if ($code === 401 || $code === 403) {
        /* Erreichbar und hat geantwortet - nur nicht hereingelassen. Das ist
         * KEIN stummer Maeher: der Merker wird nicht gesetzt, sonst wartete
         * die naechste Minute umsonst. */
        return array(null, 'anmeldung', 'Benutzer oder Passwort stimmen nicht (HTTP ' . $code . ')');
    }
    if ($code >= 400) {
        return array(null, 'abgewiesen', 'Das Modul hat abgewiesen (HTTP ' . $code . ')');
    }
    mo_stumm_loeschen($dev);
    $j = @json_decode(mo_utf8($r), true);
    if (!is_array($j)) {
        /* HTML statt JSON heisst: es hat etwas anderes geantwortet als die
         * Schnittstelle - meist die Anmeldeseite oder ein Zwischengeraet. */
        return array(null, 'kein_json', 'Antwort ist kein JSON'
            . (stripos((string) $r, '<html') !== false ? ' (es kam HTML - falsche Adresse?)' : ''));
    }
    return array($j, '', '');
}

/**
 * Eine Datei unteilbar schreiben: Nebendatei, dann umbenennen.
 *
 * Der Cron schreibt den Zwischenspeicher, waehrend Loxone ueber mower.php
 * liest. file_put_contents kuerzt die Datei zuerst auf null - der Leser
 * bekommt dann eine halbe oder leere Datei und damit kaputtes JSON.
 * rename() ist innerhalb eines Dateisystems unteilbar.
 *
 * Die Nebendatei traegt Prozessnummer UND Zufallszahl im Namen: ein fester
 * Name waere derselbe Fehler eine Ebene tiefer, sobald zwei Schreiber
 * gleichzeitig laufen.
 */
function mo_write_atomic($datei, $inhalt, $rechte = 0644) {
    if ($inhalt === false || $inhalt === null) { return false; }
    $inhalt = (string) $inhalt;
    $ordner = dirname($datei);
    if (!is_dir($ordner) && !@mkdir($ordner, 0775, true) && !is_dir($ordner)) { return false; }
    $tmp = $datei . '.' . getmypid() . '.' . mt_rand(1000, 9999) . '.tmp';
    /* Erst leer anlegen, SOFORT schuetzen, dann fuellen. fopen legt nicht mit
     * gewaehlten Rechten an; ein chmod hinterher liesse die Datei fuer die
     * Dauer des Schreibens offen. */
    $fh = @fopen($tmp, 'c');
    if ($fh === false) { return false; }
    @chmod($tmp, $rechte);
    $ok = ftruncate($fh, 0) && @fwrite($fh, $inhalt) === strlen($inhalt);
    fflush($fh);
    fclose($fh);
    if (!$ok) { @unlink($tmp); return false; }
    if (!@rename($tmp, $datei)) { @unlink($tmp); return false; }
    return true;
}
function mo_write_json($datei, $daten) {
    /* B3 (04.09.2026): json_encode() gibt bei ungueltigem UTF-8 false
     * zurueck, mo_write_atomic() bricht dann sauber ab - und der Rueckgabe-
     * wert wurde an sieben Stellen verworfen. Ein einziges Latin-1-Zeichen
     * in einer Fehlermeldung des Moduls haette die Fehlerhistorie ab da
     * stumm nicht mehr geschrieben. JSON_INVALID_UTF8_SUBSTITUTE gibt es
     * seit PHP 7.2; ein ersetztes Zeichen ist besser als eine Datei, die
     * nicht mehr waechst. Scheitert es trotzdem, sagt es das - einmal. */
    $js = json_encode($daten, JSON_INVALID_UTF8_SUBSTITUTE);
    if ($js === false) {
        mo_log_if_changed('json_' . basename($datei),
            'nicht geschrieben - ' . json_last_error_msg());
        return false;
    }
    return mo_write_atomic($datei, $js);
}

/** Robonect-Statuscode -> Klartext. */
function mo_status_text($code) {
    $t = array(0 => 'Status wird ermittelt', 1 => 'parkt', 2 => 'mäht', 3 => 'sucht die Ladestation',
               4 => 'lädt', 5 => 'sucht', 6 => 'Abschluss der Bearbeitung', 7 => 'Fehler',
               8 => 'Schleifensignal verloren', 16 => 'abgeschaltet', 17 => 'schläft', 18 => 'wird gewartet');
    return isset($t[(int) $code]) ? $t[(int) $code] : 'unbekannt (' . (int) $code . ')';
}
/** Betriebsart -> Klartext. */
function mo_mode_text($mode) {
    $t = array(0 => 'Automatik', 1 => 'Manuell', 2 => 'Zuhause', 3 => 'Demo', 4 => 'Auftrag');
    return isset($t[(int) $mode]) ? $t[(int) $mode] : 'unbekannt';
}

/**
 * Einen Zahlenwert aus der Antwort des Moduls holen - oder den Fehlwert.
 *
 * A7 (06.09.2026, gemessen): bis 1.1.5 stand ueberall
 * "isset($s['battery']) ? (int) $s['battery'] : 0". Gemessen an einer
 * Attrappe des Moduls:
 *
 *   fehlt "battery"                 -> BATT=0 bei OK=1
 *   "battery":"voll"                -> BATT=0 bei OK=1
 *   "error_code":"E17" mit Text
 *   "Messer blockiert"              -> FEHLER=0 bei OK=1
 *
 * Eine 0 ist bei diesen Feldern ein GUELTIGER Messwert - genau die
 * Ueberlegung, die der Kommentar A10 weiter unten fuer den
 * Verbindungsabriss anstellt. Fuer das fehlende oder untaugliche Feld fehlte
 * sie. $fehlt sammelt die Namen, damit der Ausfall benannt und nicht
 * stillschweigend zu einer Zahl wird.
 */
function mo_zahl_aus($quelle, $name, $fehlwert, array &$fehlt)
{
    if (!is_array($quelle) || !array_key_exists($name, $quelle)) {
        $fehlt[] = $name;
        return $fehlwert;
    }
    $w = $quelle[$name];
    if (is_bool($w) || is_array($w) || is_object($w) || $w === null || !is_numeric($w) || abs($w + 0) > 2e9) {
        $fehlt[] = $name;
        return $fehlwert;
    }
    return $w + 0;
}

/**
 * Grund -> Klasse fuer die Protokollbremse.
 *
 * A12: 'stumm' ist kein eigener Zustand, sondern die Erinnerung an den
 * vorigen - beide heissen "nicht erreichbar". Ohne diese Zusammenfassung
 * wechselt der Wortlaut im Minutentakt zwischen "Connection timed out" und
 * "antwortet gerade nicht", und die Bremse greift nie.
 */
function mo_grund_klasse($grund)
{
    if ($grund === 'keine_antwort' || $grund === 'stumm') { return 'nicht_erreichbar'; }
    return ((string) $grund !== '') ? (string) $grund : 'ok';
}

/**
 * Temperatur und Feuchte aus einem health-Block holen - egal, wo sie liegen.
 *
 * 1.1.9 (07.09.2026, am Geraet gemessen): das Modul (Robonect Hx+, Anwendung
 * V1.6) legt beide Werte unter 'climate' ab, nicht flach:
 *
 *     cmd=health -> health.alarm, health.voltages, health.climate
 *                   health.temperature           GIBT ES NICHT
 *                   health.climate.temperature = 34
 *
 * Welche aeltere Robonect-Fassung die flache Form liefert, ist NICHT
 * gemessen - deshalb wird sie nicht ausgeschlossen, sondern als zweiter
 * Versuch gelesen. Erst 'climate', dann flach; der erste Block, der
 * wenigstens einen der beiden Werte traegt, gewinnt.
 *
 * Rueckgabe: array('temperatur' => Zahl|null, 'feuchte' => Zahl|null) oder
 * null, wenn nichts zu holen war. Ein null-Wert heisst "nicht geliefert" -
 * der Aufrufer laesst dann seinen Fehlwert stehen und erfindet keine Zahl.
 */
function mo_klima_aus($block)
{
    if (!is_array($block)) { return null; }
    $quellen = array();
    if (isset($block['climate']) && is_array($block['climate'])) { $quellen[] = $block['climate']; }
    $quellen[] = $block;
    foreach ($quellen as $q) {
        $t = (isset($q['temperature']) && is_numeric($q['temperature'])) ? $q['temperature'] : null;
        $f = (isset($q['humidity']) && is_numeric($q['humidity'])) ? $q['humidity'] : null;
        if ($t !== null || $f !== null) {
            return array('temperatur' => $t, 'feuchte' => $f);
        }
    }
    return null;
}

/** Kompletter Zustand eines Maehers (mit Cache). $stumm_beachten = false nur
 *  fuer das Quittieren (C5) - es fragt immer selbst. */
function mo_state($dev = 1, $force = false, $stumm_beachten = true) {
    $cfg = mo_config();
    $dev = max(1, (int) $dev);
    $m = mo_mower($dev);
    $cache = mo_tmpdir() . '/state_' . $dev . '.json';
    if (!$force && mo_datei_frisch($cache, max(5, (int) $cfg['cache_sec']))) {
        $c = json_decode((string) file_get_contents($cache), true);
        if (is_array($c)) { return $c; }
    }
    /* A10 (04.09.2026, gemessen): bis 1.1.3 bekamen batterie, temperatur,
     * feuchte und wlan bei fehlender Verbindung eine 0 - waehrend code,
     * modus und messer_rest richtig -1 bekamen. Eine 0 ist bei diesen vier
     * aber ein GUELTIGER Messwert: BATT=0 heisst in Loxone "Akku leer",
     * WLAN=0 bei MaxVal 0 heisst "bestes Signal", TEMP=0.0 heisst 0 Grad.
     * Eine Loxone-Regel "Warnung, wenn BATT unter 20" sprach damit bei jedem
     * Verbindungsabriss an. Wo die Spanne es hergibt, gilt jetzt -1; wo -1
     * ein gueltiger Messwert waere (Temperatur, Signalstaerke), -999. Die
     * MinVal-Angaben in mo_felder() sind mitgezogen - ein Fehlwert, den die
     * Vorlage abschneidet, wird zu einem falschen Messwert. */
    $st = array('ok' => 0, 'name' => $m ? $m['name'] : '-', 'code' => -1, 'text' => 'keine Verbindung',
                /* Gruppe 2 / MQTT (1.1.24, Entwurf rb E2, -1-Regel ueber HTTP UND MQTT): auch stunden,
                 * dauer, timer, maeht, laedt und messer_warn sind ohne Messung -1 ("nicht bekannt") statt
                 * einer erfundenen 0 - 0 hiesse "maeht nicht", "kein Timer", "kein Messerwechsel". */
                'modus' => -1, 'modus_text' => '-', 'batterie' => -1, 'laedt' => -1,
                'fehler' => 0, 'fehlertext' => '', 'stunden' => -1, 'dauer' => -1,
                'messer_rest' => -1, 'messer_warn' => -1, 'temperatur' => -999, 'feuchte' => -1,
                'wlan' => -999, 'timer' => -1, 'maeht' => -1, 'ts' => time(),
                /* Warum das Nichterreichen einen GRUND braucht (D4, 26.08.2026):
                 * bis 1.0.13 sah ein falsches Passwort genauso aus wie ein
                 * totes Geraet - beide Male stand hier "keine Verbindung",
                 * und der Anwender suchte an der falschen Stelle. */
                'grund' => 'nicht_konfiguriert', 'grundtext' => '',
                /* C10/M5 (Durchgang 01.10.2026): welche Felder ein
                 * ERFOLGREICHER Abruf nicht geliefert hat - unter unseren
                 * Namen (code, modus, stunden, timer). Ueber HTTP bleibt der
                 * dokumentierte Fehlwert stehen; ueber MQTT geht ein
                 * Zustand ohne Aussage als '-' hinaus (Entscheidungen 5/8). */
                'fehlt' => array(), 'naechster' => null);
    if ($m === null) { return $st; }
    list($j, $grund, $gtext) = mo_api_roh('status', $dev, '', 3, $stumm_beachten);
    $st['grund'] = $grund;
    $st['grundtext'] = $gtext;
    if (is_array($j) && isset($j['status'])) {
        /* Das Modul liefert 'successful' nicht in jeder Fassung mit. Eine
         * Antwort, die einen status-Block enthaelt, gilt deshalb als
         * gelungen - bis 1.0.13 stand hier ein Ausdruck, der in BEIDEN
         * Zweigen 1 ergab und deshalb wie ein Fehler aussah. */
        $st['ok'] = 1;
        $st['grund'] = '';
        $s = $j['status'];
        /* A7: jedes Feld ueber mo_zahl_aus(). Wo die Spanne es hergibt, ist
         * der Fehlwert -1 bzw. -999 wie im Abrisszweig; wo MinVal 0 ist
         * (STUNDEN, DAUER, TIMER), bleibt 0 - der Ausfall steht dann im
         * Grund und im Protokoll, nicht in einer erfundenen Zahl. */
        $mo_fehlt = array();
        $st['code'] = (int) mo_zahl_aus($s, 'status', -1, $mo_fehlt);
        $st['text'] = mo_status_text($st['code']);
        $st['batterie'] = (int) mo_zahl_aus($s, 'battery', -1, $mo_fehlt);
        /* E2 (1.1.24): Fehlwert -1 auch fuer STUNDEN und DAUER (bis 1.1.23 eine 0). */
        $st['stunden'] = (int) mo_zahl_aus($s, 'hours', -1, $mo_fehlt);
        $mo_dauer = (int) mo_zahl_aus($s, 'duration', -1, $mo_fehlt);
        $st['dauer'] = ($mo_dauer < 0) ? -1 : (int) round($mo_dauer / 60); // s -> min
        $st['modus'] = (int) mo_zahl_aus($s, 'mode', -1, $mo_fehlt);
        $st['modus_text'] = mo_mode_text($st['modus']);
        /* E2: ohne Statuscode (-1) sind auch maeht und laedt nicht bekannt. */
        $st['maeht'] = ($st['code'] < 0) ? -1 : (($st['code'] === 2) ? 1 : 0);
        $st['laedt'] = ($st['code'] < 0) ? -1 : (($st['code'] === 4) ? 1 : 0);
        if (isset($j['wlan']) && is_array($j['wlan'])) {
            $st['wlan'] = (int) mo_zahl_aus($j['wlan'], 'signal', -999, $mo_fehlt);
        }
        /* C10 (Durchgang 01.10.2026, gemessen G2): ein fehlender Timer-Block
         * stand bisher in keiner Liste - timer 0 ging als Aussage retained
         * hinaus. Er wird jetzt benannt; die Zahl bleibt 0 (HTTP). */
        $mo_fl = array();
        if (isset($j['timer']) && is_array($j['timer'])) {
            $mo_tf = array();
            $st['timer'] = (int) mo_zahl_aus($j['timer'], 'status', -1, $mo_tf);   // E2: -1 statt 0
            if ($mo_tf) { $mo_fehlt[] = 'timer'; $mo_fl[] = 'timer'; }
            $st['naechster'] = mo_modul_zeit(isset($j['timer']['next']) ? $j['timer']['next'] : null);
        } else {
            $mo_fehlt[] = 'timer';
            $mo_fl[] = 'timer';
        }
        foreach (array('status' => 'code', 'mode' => 'modus', 'hours' => 'stunden') as $mo_q => $mo_n) {
            if (!is_array($s) || !isset($s[$mo_q]) || is_bool($s[$mo_q]) || !is_numeric($s[$mo_q])) {
                $mo_fl[] = $mo_n;
            }
        }
        $st['fehlt'] = $mo_fl;
        if (isset($j['error']) && is_array($j['error'])) {
            $st['fehlertext'] = isset($j['error']['error_message']) && is_scalar($j['error']['error_message'])
                ? mo_zeile_saeubern($j['error']['error_message']) : '';
            $mo_ecode = array();
            $st['fehler'] = (int) mo_zahl_aus($j['error'], 'error_code', 0, $mo_ecode);
            /* Ein Fehlercode, der keine Zahl ist, darf nicht zu 0 werden:
             * 0 heisst "kein Fehler". Es GIBT einen, er laesst sich nur
             * nicht beziffern - dafuer steht die 1, wie eine Zeile tiefer
             * fuer den Status 7. Der Klartext bleibt erhalten. */
            if ($mo_ecode && $st['fehlertext'] !== '') { $st['fehler'] = 1; }
            $mo_fehlt = array_merge($mo_fehlt, $mo_ecode);
        }
        if ($st['code'] === 7 && $st['fehler'] === 0) { $st['fehler'] = 1; }
        if ($mo_fehlt) {
            $st['grund'] = 'feld_fehlt';
            $st['grundtext'] = 'Das Modul liefert keine brauchbare Zahl für: '
                             . implode(', ', array_unique($mo_fehlt));
        }
    } elseif ($st['grundtext'] !== '') {
        // Der Grund gehoert in den angezeigten Text, nicht nur ins Protokoll.
        $st['text'] = $st['grundtext'];
    }
    /* 1.1.9 (07.09.2026, am Geraet gemessen): Temperatur und Feuchte kamen
     * NIE an. Der Maeher meldete 34 Grad und 25 % - angezeigt wurden -999
     * und -1, und zwar bis in den Miniserver hinein (Baustein "Maeher
     * Temperatur" = -999, waehrend "Maeher Akku" = 97 stand; am Weg lag es
     * also nicht). Bis 1.1.8 wurde $h['health']['temperature'] gelesen -
     * ein Feld, das dieses Modul nicht hat, siehe mo_klima_aus().
     *
     * Der Fehler ist nicht neu: vor A10 (1.1.4) stand hier eine 0 statt
     * eines Fehlwerts, und eine 0 sieht aus wie ein Messwert. Erst der
     * sichtbare Fehlwert hat ihn verraten.
     *
     * ZUERST die Statusantwort: sie traegt beide Werte laengst mit, und
     * zwar flach (status.health.temperature = 34, gemessen). Der zweite
     * HTTP-Abruf war ihr einziger Verwender - wo die Statusantwort sie hat,
     * faellt er jetzt weg. Das ist ein Geraeteabruf je Maeher und Durchgang
     * weniger; genau die zwei Abrufe, die im Ausfall die 16 Sekunden
     * erzeugten (siehe die Zeitgrenzen weiter oben).
     *
     * Fehlt der Block dort, wird wie bisher health abgerufen - aber nur bei
     * erreichbarem Maeher, sonst kostete ein stummer Maeher die Zeitgrenze
     * doppelt. */
    $klima = mo_klima_aus(isset($j['health']) ? $j['health'] : null);
    $kf = mo_tmpdir() . '/klima_' . $dev;
    $kz = $klima === null && is_file($kf) && abs(time() - filemtime($kf)) < 600 ? (int) file_get_contents($kf) : 0;     // Ausfaelle hintereinander
    if ($klima === null && $st['ok'] === 1 && $kz < 2) {
        list($h, $hg) = mo_api_roh('health', $dev);
        if ($hg === 'keine_antwort') { if (mo_noch_da($dev, $m)) { @file_put_contents($kf, $kz + 1); } } elseif (is_file($kf)) { @unlink($kf); }
        $klima = mo_klima_aus((is_array($h) && isset($h['health'])) ? $h['health'] : null);
    }
    if ($klima !== null) {
        if ($klima['temperatur'] !== null) { $st['temperatur'] = round((float) $klima['temperatur'], 1); }
        if ($klima['feuchte'] !== null) { $st['feuchte'] = round((float) $klima['feuchte'], 1); }
    }
    // Messerlaufzeit seit dem letzten Wechsel
    /* je Maeher, mit Rueckfall auf die Vorgabe - aufgeloest in mo_mowers().
     * Bis 1.1.3 stand hier der globale Wert, waehrend Kachel und Warnung je
     * Maeher angezeigt wurden: fuer jeden Maeher ausser dem zuletzt
     * quittierten war die Restlaufzeit nicht belegt. */
    $iv = ($m !== null) ? max(1, (int) $m['blade_hours']) : max(1, (int) $cfg['blade_hours']);
    $base = ($m !== null) ? max(0, (int) $m['blade_base']) : max(0, (int) $cfg['blade_base']);
    if ($st['stunden'] > 0) {
        $st['messer_rest'] = max(0, $iv - max(0, $st['stunden'] - $base));
        $st['messer_warn'] = $st['messer_rest'] <= 0 ? 1 : 0;
    } else {
        /* E2 (1.1.24): ohne Betriebsstunden (-1) ist auch die Messerwarnung nicht bekannt; 0 Stunden (neuer
         * Maeher) heisst weiter "nicht faellig". */
        $st['messer_warn'] = ($st['stunden'] < 0) ? -1 : 0;
    }
    if (!mo_noch_da($dev, $m)) { return $st; }
    mo_write_json($cache, $st);
    /* A12: solange der Maeher antwortet, wird wie bisher am WORTLAUT
     * verglichen - ein Wechsel von "parkt" auf "maeht" gehoert sofort ins
     * Protokoll. Antwortet er nicht, wird an der KLASSE verglichen und
     * hoechstens einmal je Stunde geschrieben; sonst kostet ein stummer
     * Maeher rund 1,3 Zeilen je Minute auf einer Ramdisk (am Geraet
     * gemessen: 604 Zeilen, alle vom selben Schluessel). */
    mo_log_if_changed('status_' . $dev, 'Status=' . $st['text'] . ' Modus=' . $st['modus_text']
        . ' Batterie=' . $st['batterie'] . '% Fehler=' . $st['fehler'] . ' Stunden=' . $st['stunden'],
        ($st['ok'] === 1 && $st['grund'] === '') ? '' : mo_grund_klasse($st['grund']));
    return $st;
}

/* ---------------- Steuerung ---------------- */

/* ==================================================================
 * C2 (Durchgang 01.10.2026, X-7, Entscheidungen Nr. 19 und 28)
 * Gleichwert-Sperre fuer den MODUS
 * ==================================================================
 *
 * Gemessen an 1.1.14: "cmd=home" zweimal hintereinander ging zweimal an das
 * Modul (die Attrappe zaehlte vier Anfragen fuer start/start/home/home). Ein
 * Virtueller Ausgang in Loxone, der mehrfach ausloest, schickt jeden Befehl
 * erneut.
 *
 * Gesperrt wird nur ein SOLLWERT, und das ist hier der Modus: auto, man,
 * home, eod, job (samt Parametern). Derselbe Modus innerhalb von 60 s geht
 * nicht noch einmal hinaus; die Antwort sagt UNVERAENDERT=1 und SEIT_S.
 * Verglichen wird mit dem zuletzt GESENDETEN Modus (Nr. 28). start und stop
 * sind Auftraege, blade_reset und ptest Ereignisse - sie bleiben ungebremst.
 * Kein 429: ein ANDERER Modus geht sofort hinaus.
 *
 * Der Merker liegt je Maeher im Zwischenordner (gleichwert_<n>.json) und wird
 * unter flock gefuehrt - ueber das Senden hinweg (hoechstens die Zeitgrenze
 * des Befehls, 5 s), damit ein zweiter gleicher Aufruf waehrend des Sendens
 * schon "unveraendert" ist. Geschrieben wird er NUR nach OK=1: ein
 * gescheiterter Befehl darf sofort wiederholt werden. Laesst er sich nicht
 * oeffnen oder sperren, faellt die Sperre geschlossen aus: nichts wird
 * gesendet, die Antwort sagt GRUND=bremse_merker (HTTP 503). Unlesbarer
 * Inhalt gilt als leer - im Zweifel wird gesendet.
 */
define('MO_GLEICHWERT_S', 60);

/** Pfad des Merkers fuer Maeher $dev. */
function mo_gleichwert_datei($dev)
{
    return mo_tmpdir() . '/gleichwert_' . max(1, (int) $dev) . '.json';
}

/** Den Merker oeffnen und sperren - oder false (geschlossen ausfallen). */
function mo_gleichwert_oeffnen($dev)
{
    $fh = @fopen(mo_gleichwert_datei($dev), 'c+');
    if ($fh === false) { return false; }
    if (!@flock($fh, LOCK_EX)) {
        @fclose($fh);
        return false;
    }
    return $fh;
}

/** Seit wie vielen Sekunden ging derselbe Modus hinaus? -1 = nicht gesperrt. */
function mo_gleichwert_seit($fh, $soll, $dev)
{
    @rewind($fh);
    $d = json_decode((string) @stream_get_contents($fh), true);
    if (!is_array($d) || !isset($d['w'], $d['t']) || !is_scalar($d['w']) || !is_numeric($d['t'])) {
        return -1;
    }
    $seit = time() - (int) $d['t'];
    // Uhr zurueckgesprungen: der Merker sagt nichts mehr.
    if ($seit < 0 || $seit >= MO_GLEICHWERT_S) { return -1; }
    $f = mo_auftrag_datei($dev);
    clearstatcache(true, $f);
    if (is_file($f) && filemtime($f) >= (int) $d['t'] && filemtime($f) <= time() + 1) { return -1; }
    return ((string) $d['w'] === (string) $soll) ? $seit : -1;
}

/** Den gesendeten Modus vermerken (nur nach OK=1); $ab: wann er hinausging. */
function mo_gleichwert_merken($fh, $soll, $ab)
{
    $js = json_encode(array('w' => (string) $soll, 't' => (int) $ab));
    return $js !== false && @ftruncate($fh, 0) && @rewind($fh)
        && @fwrite($fh, $js) === strlen($js) && @fflush($fh);
}

/** Wann zuletzt start oder stop hinausging: ein davor vermerkter Modus gilt nicht mehr. */
function mo_auftrag_datei($dev) { return mo_tmpdir() . '/auftrag_' . max(1, (int) $dev); }

function mo_gleichwert_schliessen($fh)
{
    if (is_resource($fh)) {
        @flock($fh, LOCK_UN);
        @fclose($fh);
    }
}

/** Fuer den Trockenlauf: nur lesen, ohne Sperre. -1 = wuerde gesendet. */
function mo_gleichwert_lesen($dev, $soll)
{
    $f = mo_gleichwert_datei($dev);
    if (!is_file($f)) { return -1; }
    $fh = @fopen($f, 'r');
    if ($fh === false) { return -1; }
    $s = mo_gleichwert_seit($fh, $soll, $dev);
    @fclose($fh);
    return $s;
}


/**
 * Einen Befehl an den Maeher geben.
 *
 * C8 - DER TROCKENLAUF. $probe = true laeuft durch DIESELBE Funktion, prueft
 * dieselbe Weissliste und baut dieselbe Adresse - er sendet nur nicht. Ein
 * Trockenlauf, der einen anderen Weg nimmt, ist keiner: er wuerde genau die
 * Fehler nicht finden, wegen derer man ihn baut. Der Rueckgabewert ist 2
 * ("nicht ausgefuehrt"), damit ein Erfolg nie vorgetaeuscht wird.
 *
 * A8 (06.09.2026, gemessen): mower.php leitete den HTTP-Statuscode aus dem
 * MELDUNGSTEXT ab (strpos auf 'unbekannt'). "Unbekannter Auftragsparameter"
 * beginnt mit grossem U und fiel durch - eine fehlerhafte Anfrage wurde mit
 * HTTP 502 beantwortet, also als Geraeteausfall. Deshalb gibt es jetzt ein
 * drittes Rueckgabefeld, das die ART nennt:
 *
 *     'anfrage'  die Anfrage taugt nicht        -> 400
 *     'anlage'   die Anlage ist nicht eingerichtet -> 409
 *     'geraet'   das Geraet hat nicht geliefert -> 502
 *     'probe'    Trockenlauf                    -> 200
 *     ''         alles gut                      -> 200
 *
 * list($ok, $info) bei aelteren Aufrufern bleibt gueltig.
 */
/* Gruppe 2 / MQTT (1.1.24): $quelle 'mqtt' ruft die Befehlsbruecke (bin/befehle_zuordnung.php) - dieselbe
 * Funktion wie der HTTP-Endpunkt, nur die Protokollzeile sagt "(ueber MQTT)"; ohne Wirkung auf den HTTP-Weg. */
function mo_command($cmd, $dev = 1, $param = '', $probe = false, $quelle = 'http') {
    $m = mo_mower($dev);
    if ($m === null) { return array(0, 'Mäher nicht konfiguriert', 'anlage', array('GRUND' => 'nicht_konfiguriert')); }
    $cmd = strtolower(trim((string) $cmd));
    /* A13: bis 1.1.5 wurde ?p= bei jedem Befehl angenommen und ausser bei
     * job wirkungslos verworfen - und ging trotzdem in die Protokollzeile.
     * Abgewiesen und gemeldet statt still ignoriert. */
    if ($cmd !== 'job' && trim((string) $param) !== '') {
        return array(0, 'Der Parameter p gilt nur für den Befehl job', 'anfrage');
    }
    $map = array('auto' => array('mode', 'mode=auto'), 'manuell' => array('mode', 'mode=man'),
                 'man' => array('mode', 'mode=man'), 'home' => array('mode', 'mode=home'),
                 'eod' => array('mode', 'mode=eod'), 'start' => array('start', ''),
                 'stop' => array('stop', ''));
    if ($cmd === 'job') {
        /* B4 (04.09.2026): bis 1.1.3 wurden unzulaessige Zeichen ENTFERNT -
         * aus "start=8:00" wurde still "start=800", und der Anwender erfuhr
         * nichts. Schlimmer: "&" und "=" blieben stehen und gingen roh in die
         * Adresse des Moduls, ein zweites "cmd=" liess sich also anhaengen.
         * Jetzt eine Positivliste je Teil, und was nicht passt, wird
         * abgewiesen und benannt - nicht zurechtgebogen. */
        $p = '';
        $roh = trim((string) $param);
        if ($roh !== '') {
            $erlaubt = array('start', 'end', 'duration', 'after');
            $teile = array();
            foreach (explode('&', $roh) as $stueck) {
                if ($stueck === '') { continue; }
                if (strpos($stueck, '=') === false) {
                    return array(0, 'Unzulaessiger Auftragsparameter: ' . mo_kuerzen($stueck, 40), 'anfrage');
                }
                list($k, $v) = explode('=', $stueck, 2);
                $k = strtolower(trim($k));
                if (!in_array($k, $erlaubt, true)) {
                    return array(0, 'Unbekannter Auftragsparameter: ' . mo_kuerzen($k, 40)
                                  . ' (erlaubt: ' . implode(', ', $erlaubt) . ')', 'anfrage');
                }
                if (preg_match('/^[0-9A-Za-z:.\-]{1,16}\z/', $v) !== 1) {
                    return array(0, 'Unzulässiger Wert für ' . $k . ': ' . mo_kuerzen($v, 40), 'anfrage');
                }
                $teile[] = rawurlencode($k) . '=' . rawurlencode($v);
            }
            $p = implode('&', $teile);
        }
        $ziel = array('mode', 'mode=job' . ($p !== '' ? '&' . $p : ''));
    } elseif (isset($map[$cmd])) {
        $ziel = $map[$cmd];
    } else {
        return array(0, 'unbekannter Befehl', 'anfrage');
    }
    /* C2: der Sollwert dieses Befehls fuer die Gleichwert-Sperre - nur der
     * Modus ('auto', 'man', 'home', 'eod', 'job&<parameter>'); start und
     * stop sind Auftraege und bleiben ungebremst (Nr. 28). 'manuell' und
     * 'man' landen bei derselben Adresse und damit beim selben Sollwert. */
    $soll = ($ziel[0] === 'mode' && strpos($ziel[1], 'mode=') === 0) ? substr($ziel[1], 5) : null;
    $zeile = '"' . $cmd . ($param !== '' ? ' ' . $param : '') . '" an ' . $m['name']
           . ($quelle === 'mqtt' ? ' (ueber MQTT)' : '');
    if ($probe) {
        /* Die Adresse wird gezeigt, das Passwort nicht - es geht ohnehin
         * ueber die Kopfzeile, nicht ueber die Adresse. Der Trockenlauf
         * nennt auch die Gleichwert-Sperre: er geht denselben Weg. */
        $mo_seit = ($soll !== null) ? mo_gleichwert_lesen($dev, $soll) : -1;
        if ($mo_seit >= 0) {
            return array(2, 'Trockenlauf - wuerde NICHT senden: derselbe Modus ging vor ' . $mo_seit
                          . ' s an ' . $m['name'] . ' (Gleichwert-Sperre ' . MO_GLEICHWERT_S . ' s)', 'probe',
                         array('UNVERAENDERT' => 1, 'SEIT_S' => $mo_seit));
        }
        return array(2, 'Trockenlauf - wuerde senden: http://' . $m['ip'] . '/json?cmd='
                      . $ziel[0] . ($ziel[1] !== '' ? '&' . $ziel[1] : '')
                      . ' an ' . $m['name'], 'probe', array());
    }
    $fh = null;
    if ($soll !== null) {
        $fh = mo_gleichwert_oeffnen($dev);
        if ($fh === false) {
            mo_log_if_changed('gleichwert_' . (int) $dev, 'Befehl ' . $zeile . ' NICHT gesendet: der Merker '
                . 'der Gleichwert-Sperre (' . mo_gleichwert_datei($dev) . ') laesst sich nicht oeffnen oder sperren.');
            return array(0, 'nicht gesendet - der Merker der Gleichwert-Sperre ist nicht nutzbar', 'merker',
                         array('GRUND' => 'bremse_merker'));
        }
        $mo_seit = mo_gleichwert_seit($fh, $soll, $dev);
        if ($mo_seit >= 0) {
            mo_gleichwert_schliessen($fh);
            mo_log('Befehl ' . $zeile . ' nicht erneut gesendet - derselbe Modus ging vor ' . $mo_seit
                . ' s hinaus (Gleichwert-Sperre ' . MO_GLEICHWERT_S . ' s).');
            return array(1, 'derselbe Modus ging vor ' . $mo_seit . ' s hinaus - nicht erneut gesendet', '',
                         array('UNVERAENDERT' => 1, 'SEIT_S' => $mo_seit));
        }
    }
    /* C3 (Durchgang 01.10.2026, gemessen): bis 1.1.14 lief ein Befehl ueber
     * mo_api() und damit ueber den Stumm-Merker. EIN verlorener Statusabruf -
     * auch einer des Crons - sperrte 60 s lang jeden Befehl, auch "stop": die
     * Attrappe zaehlte 0 Anfragen, die Antwort hiess nur "fehlgeschlagen".
     * Ein Befehl fragt das Modul jetzt immer selbst (Zeitgrenze 3 s fuer den
     * Aufbau, 5 s gesamt).
     *
     * C4: und er nennt den GRUND. Bis 1.1.14 sahen falsches Kennwort, eine
     * Ablehnung durch das Modul und ein Zeitablauf gleich aus - beim
     * Zeitablauf hatte das Modul den Befehl aber schon empfangen. */
    if ($soll === null) { @touch(mo_auftrag_datei($dev)); }
    $ab = time();
    list($j, $grund, $gtext) = mo_api_roh($ziel[0], $dev, $ziel[1], 3, false);
    if ($soll === null) { @touch(mo_auftrag_datei($dev)); }
    if (is_array($j) && isset($j['successful']) && !$j['successful']) {
        $grund = 'modul';
        $mo_mt = '';
        if (isset($j['error_message']) && is_scalar($j['error_message'])) {
            $mo_mt = mo_zeile_saeubern($j['error_message']);
        } elseif (isset($j['error']['error_message']) && is_scalar($j['error']['error_message'])) {
            $mo_mt = mo_zeile_saeubern($j['error']['error_message']);
        }
        $gtext = 'Das Modul hat den Befehl abgelehnt' . ($mo_mt !== '' ? ': ' . mo_kuerzen($mo_mt, 120) : '');
    }
    $ok = (is_array($j) && $grund === '') ? 1 : 0;
    if ($fh !== null) {
        if ($ok && !mo_gleichwert_merken($fh, $soll, $ab)) {
            mo_log('Befehl ' . $zeile . ': gesendet, aber der Merker der Gleichwert-Sperre liess sich '
                . 'nicht schreiben - ein gleicher Befehl ginge erneut hinaus.');
        }
        if (in_array($grund, array('keine_antwort', 'kein_json'), true)) { @ftruncate($fh, 0); }
        mo_gleichwert_schliessen($fh);
    }
    if (!$ok && $grund === 'keine_antwort') {
        $gtext = 'keine Antwort (' . $gtext . ') - Ausgang unbekannt, der Befehl kann trotzdem gewirkt haben';
    }
    mo_log('Befehl ' . $zeile . ' -> ' . ($ok ? 'OK' : 'FEHLER (' . $grund . ': ' . $gtext . ')'));
    /* Status neu holen. is_file() davor - dieselbe Wache wie A24 an
     * mo_stumm_loeschen(): ein Fehlerbehandler sieht die Warnung trotz @. */
    $mo_sf = mo_tmpdir() . '/state_' . (int) $dev . '.json';
    if (is_file($mo_sf)) { @unlink($mo_sf); }
    if ($ok) { return array(1, 'ausgefuehrt', '', array()); }
    return array(0, $gtext !== '' ? $gtext : 'fehlgeschlagen', 'geraet',
                 array('GRUND' => $grund !== '' ? $grund : 'unbekannt'));
}

/** Messerwechsel quittieren: aktuelle Betriebsstunden als neuen Nullpunkt speichern.
 *
 * C5 (Durchgang 01.10.2026, gemessen): bis 1.1.14 meldete die Oberflaeche bei
 * JEDEM Fehlschlag "Die Einstellungen liessen sich nicht schreiben" - auch
 * wenn der Maeher schlicht nicht antwortete oder gar nicht eingerichtet war.
 * $grund sagt jetzt, welcher Schritt scheiterte: 'nicht_eingerichtet',
 * 'nicht_erreichbar' (mit dem Grund des Abrufs in $text) oder
 * 'schreibfehler'. Der Abruf geht am Stumm-Merker vorbei - wer quittiert,
 * will wissen, ob der Maeher JETZT antwortet. */
function mo_blade_reset($dev = 1, &$grund = null, &$text = null, $quelle = 'http') {
    $grund = '';
    $text = '';
    $p = mo_paths();
    if (mo_mower($dev) === null) { $grund = 'nicht_eingerichtet'; return 0; }
    $st = mo_state($dev, true, false);
    /* A3 (04.09.2026, gemessen): ohne diese Zeile schrieb ein Quittieren bei
     * stummem Maeher den Nullpunkt auf 0 - mo_state() liefert dann
     * 'stunden' => 0 - und meldete trotzdem OK=1. Gemessen: Nullpunkt 830
     * wurde 0; mit erreichbarem Maeher (12 h) wurde er richtig 12. Die
     * Antwort war in beiden Faellen dieselbe. Der echte Nullpunkt steht
     * nirgends sonst; einmal fort, ist er fort. */
    if (empty($st['ok'])) {
        $grund = 'nicht_erreichbar';
        $text = (string) ($st['grundtext'] !== '' ? $st['grundtext'] : $st['text']);
        return 0;
    }
    /* Gruppe 2 / MQTT (1.1.24, Entwurf rb E2): liefert der Maeher keine Betriebsstunden, steht dort -1 - das
     * darf nie zum Nullpunkt werden. Abgewiesen mit eigenem Grund (HTTP 502 wie nicht_erreichbar). */
    if ((int) $st['stunden'] < 0) {
        $grund = 'stunden_fehlt';
        $text = 'Das Modul liefert keine Betriebsstunden';
        return 0;
    }
    $raw = json_decode((string) @file_get_contents($p['config']), true);
    if (!is_array($raw)) { $grund = 'schreibfehler'; return 0; }
    /* Der Nullpunkt gehoert dem Maeher, nicht der Anlage. Ohne die
     * Rueckrechnung ueber mo_mower_pos() traefe eine Zeile ohne Adresse die
     * Zaehlung, und quittiert wuerde der falsche Maeher. */
    $pos = mo_mower_pos($raw, $dev);
    if ($pos === null) { $grund = 'nicht_eingerichtet'; return 0; }
    if (!is_array($raw['mowers'][$pos])) { $raw['mowers'][$pos] = (array) $raw['mowers'][$pos]; }
    $raw['mowers'][$pos]['blade_base'] = (int) $st['stunden'];
    /* Ueber den gemeinsamen Schreibweg: unteilbar, mit Rechten am Anlegen,
     * und die Zweitschrift geht durch die Wache. Bis 1.0.13 stand hier ein
     * file_put_contents() - der Cron konnte gleichzeitig lesen - und ein
     * blankes copy() auf die Zweitschrift. */
    if (!mo_config_speichern($raw)) { $grund = 'schreibfehler'; return 0; }
    /* mo_config_speichern() hat den Zwischenspeicher schon verworfen; is_file()
     * davor wie A24 - ein Fehlerbehandler sieht die Warnung trotz @. */
    $mo_sf = mo_tmpdir() . '/state_' . (int) $dev . '.json';
    if (is_file($mo_sf)) { @unlink($mo_sf); }
    mo_log('Messerwechsel quittiert fuer ' . $st['name'] . ' - neuer Nullpunkt: '
           . (int) $st['stunden'] . ' Betriebsstunden' . ($quelle === 'mqtt' ? ' (ueber MQTT)' : ''));
    return 1;
}

/* ---------------- MQTT ---------------- */

/**
 * Einen Wert fuer den UDP-Eingang des MQTT-Gateways unschaedlich machen.
 *
 * Das Gateway liest ZEILENWEISE. Ein Zeilenumbruch im Wert - aus einer
 * Fehlermeldung des Betriebssystems, einem Geraetenamen oder der Ausgabe
 * eines Systembefehls - zerlegt die Uebertragung, und aus den Bruchstuecken
 * bildet das Gateway erfundene Themen. Ein Tabulator schadet ebenso, weil
 * Leerzeichen Thema und Wert trennt.
 */
function mo_mqtt_wert_saeubern($v)
{
    return mo_zeile_saeubern($v);
}

/**
 * Steuerzeichen aus einem Wert nehmen, der in EINE ZEILE geht.
 *
 * Zwei Verbraucher, eine Stelle: der UDP-Eingang des Gateways liest
 * zeilenweise, und eine Protokollzeile ist ebenfalls eine Zeile. Bis 1.1.5
 * raeumte diese Funktion nur CR, LF und Tabulator weg; gemessen gingen
 * \x01 und \x7f unveraendert durch, und der Protokollweg benutzte sie
 * ueberhaupt nicht (A13).
 */
function mo_zeile_saeubern($v)
{
    $wert = str_replace(array("\r\n", "\r", "\n", "\t"), ' ', (string) $v);
    $wert = preg_replace('/[\x00-\x1F\x7F]/', ' ', $wert);
    return trim(preg_replace('/ {2,}/', ' ', (string) $wert));
}

/**
 * Den Themen-Praefix unschaedlich machen.
 *
 * A5 (26.08.2026): mo_mqtt_wert_saeubern() raeumte die WERTE auf, den
 * Praefix nicht. Das Formular filtert ihn zwar, die zurueckgespielte
 * Sicherung aber ging bis 1.0.13 ungeprueft durch - und das Gateway liest
 * ZEILENWEISE, mit dem Leerzeichen als Trenner zwischen Thema und Wert. Ein
 * Praefix mit Leerzeichen oder Zeilenumbruch erzeugt damit erfundene Themen.
 * Hier steht die Wache ein zweites Mal, weil sie hier NICHTS kostet und den
 * Weg unabhaengig von jedem Aufrufer schliesst.
 */
function mo_mqtt_praefix($roh)
{
    $s = preg_replace('#[^\w/\-]#', '', (string) $roh);
    $s = trim((string) $s, '/');
    return $s !== '' ? $s : 'maeher';
}

/**
 * Eine Zeile an den UDP-Eingang des MQTT-Gateways geben.
 *
 * D1 (26.08.2026): bis 1.0.13 stand hier @socket_create(). Das @ unterdrueckt
 * Warnungen, NICHT einen Error - fehlt die Erweiterung php-sockets, endet der
 * Aufruf mit "Call to undefined function" und Rueckgabewert 255. GEMESSEN:
 * der Cron-Lauf starb dann mitten in der Schleife, die folgenden Maeher
 * wurden nicht mehr abgefragt, und ?ptest=1 beantwortete dem Miniserver einen
 * HTTP 500 statt PTEST;OK=1. Der Cron schreibt nach /dev/null, es fiel also
 * niemandem auf. Das Plugin fordert die Erweiterung nirgends an (kein
 * dpkg/apt), sie ist also nicht zugesichert.
 *
 * fsockopen('udp://...') kommt ohne Erweiterung aus und steht im PHP-Kern.
 * Rueckgabe: Zahl der zugestellten Zeilen (Zustellungen, nicht Durchlaeufe).
 */
function mo_mqtt_senden($port, array $zeilen)
{
    if (!$zeilen) { return 0; }
    $fp = @fsockopen('udp://127.0.0.1', (int) $port, $eno, $etxt, 2);
    if (!$fp) {
        mo_log('MQTT: der UDP-Eingang des Gateways ist nicht erreichbar (Port '
             . (int) $port . '): ' . (string) $etxt);
        return 0;
    }
    stream_set_timeout($fp, 2);
    $n = 0;
    $mo_i = 0;
    foreach ($zeilen as $z) {
        /* M6 (Durchgang 01.10.2026, Regeln/07): 5 ms zwischen zwei
         * Datagrammen. Gemessen bis 1.1.14: Median-Abstand 0,94 ms, und der
         * UDP-Eingang des Gateways verwirft unter Last (Regeln/07: 12,6 %). */
        if ($mo_i++ > 0) { usleep(5000); }
        /* B2 (04.09.2026): ohne Zeilenende. Der Kopfkommentar dieser Datei
         * begruendet die ganze Wertsaeuberung damit, dass das Gateway
         * ZEILENWEISE liest - dann gehoert der Abschluss dazu. Ob der
         * UDP-Eingang ein Datagramm ohne "\n" annimmt, ist an dieser Anlage
         * nicht gemessen; ein angehaengtes Zeilenende schadet in keinem Fall.
         * Gezaehlt wird ausserdem der KURZE Schreibvorgang als Fehlschlag. */
        $z .= "\n";
        if (@fwrite($fp, $z) === strlen($z)) { $n++; }
    }
    fclose($fp);
    return $n;
}

/* ==================================================================
 * A4 - Zustaende zurueckbehalten, Messwerte nicht, das Lebenszeichen nie
 * ==================================================================
 *
 * Hausstandard seit 03.09.2026 (Regeln/07, Abschnitt 3). Bis 1.1.5 schrieb
 * diese Linie ausnahmslos 'publish '.
 *
 * GEMESSEN am 06.09.2026, drei Wege:
 *   Pruefstand (eigener UDP-Horchposten)  32 Zeilen, 32x publish, 0x retain
 *   Broker dieser Anlage, maeher/#        0 zurueckbehaltene Themen
 *   Gegenprobe Weather4Loxone/#           2007  -> die Messung sieht retained
 *   Gegenprobe saugrobo/                  38    -> das Gateway KANN es
 *
 * Der Saugroboter ist die Schwesterlinie derselben Bauart und schon
 * umgestellt (robo_lib.php:1364, am Geraet gelesen). Der UDP-Eingang des
 * Gateways kennt "retain <thema> <wert>" - belegt durch die 38 Themen.
 *
 * FALLE, die MarstekVenus mitgemessen hat: ein 'retain' mit LEEREM Wert
 * LOESCHT das Thema, statt es zu setzen. Ein leerer Wert geht deshalb als
 * 'publish' hinaus.
 *
 * Was ein Zustand ist und was ein Messwert, steht hier - und NUR hier.
 * mo_selbsttest() haelt die Liste gegen die wirklich gesendeten Themen; ein
 * Thema ohne Entscheidung ist ein Befund, kein stilles 'publish'.
 *
 * $schluessel ist das Thema OHNE Praefix: 'ok', 'batterie', 'status/ts'.
 *
 * Nachlese 25.09.2026 (Regeln/07 Abschnitt 3, Entscheidungen 18./19.09.
 * und 24.09.2026): retained bleiben nur Aussagen ueber das GERAET. Bis
 * 1.1.12 gingen hier auch ok, status, ann und ptest retained hinaus - siehe
 * mo_mqtt_dienst(). In WSL am empfangenen Datagramm gemessen
 * (Pruefung-Robonect-1.1.12, Faelle R1-R3).
 */
function mo_mqtt_zustaende()
{
    return array('code', 'maeherstatus', 'modus', 'maeht', 'laedt', 'fehler',
                 'messer_warn', 'timer', 'audio', 'push');
}

/**
 * Nie retained: was der DIENST ueber sich sagt, und was allein durch die Uhr
 * falsch wird.
 *
 *   ok      "Maeher beim letzten Messen erreichbar" - der Dienst schliesst es
 *           aus dem Erfolg seiner EIGENEN Abfrage (mo_api_roh()). Stirbt der
 *           Cron, bliebe eine zurueckbehaltene 1 stehen, und nach einem
 *           Neustart von Broker oder Gateway laese Loxone "erreichbar" von
 *           einem Dienst, der nicht mehr laeuft. Name ok: nie retained
 *           (Entscheidung 18.09.2026).
 *   status  Klartext. Antwortet der Maeher, ist er der Geraetestatus; sonst
 *           sagt der Dienst "antwortet gerade nicht" oder "Benutzer oder
 *           Passwort stimmen nicht (HTTP 401)" - eine Aussage ueber den
 *           eigenen Abruf. Gemischtes Thema: es behaelt seine Bedeutung und
 *           geht fluechtig; der Geraeteteil steht retained daneben als
 *           maeherstatus (Bauart bmsalarm, BatterieBMS 0.9.28).
 *   ann     Meldefenster aktiv - faellt nach 600 s von selbst auf 0
 *           (mo_ann_active()). Zurueckbehalten waere eine 1 nach einem
 *           Ausfall des Crons fuer immer "aktiv".
 *   ptest   Test-Push, lebt 300 s (mo_ptest_active()) - dieselbe Lage;
 *           zurueckbehalten loeste eine 1 nach jedem Neustart von Broker
 *           oder Gateway den Test-Push erneut aus.
 *
 * Die Altwerte dieser vier aus 1.1.6 bis 1.1.12 raeumt mo_mqtt_publish() ab
 * (mo_mqtt_altlast()).
 */
function mo_mqtt_dienst()
{
    return array('ok', 'status', 'ann', 'ptest');
}

/**
 * M1 (Durchgang 01.10.2026, Entscheidungen Nr. 8 und 26): was hinausgeht, wenn
 * der Maeher NICHT antwortet.
 *
 * Bis 1.1.14 gingen dann die Platzhalter aus mo_state() fluechtig hinaus -
 * fehler 0, maeht 0, modus -1, batterie -1 ... Gemessen (Pruefbericht mqtt
 * F4): ein Maeher mit Fehler 17 schwieg, und Loxone bekam "fehler 0",
 * waehrend der Broker 17 behielt; nach einem Neustart des Gateways sprang es
 * zurueck. Die Eingaenge widersprachen sich.
 *
 * Jetzt geht nur hinaus, was der Dienst ueber SICH sagt: ok, status, das
 * Lebenszeichen (mo_mqtt_lebenszeichen()) und die Werte, die nicht vom Maeher
 * stammen (Meldeflags aus der Konfiguration, Alter des letzten Fehlers,
 * Einsatzstatistik). Die Zustaende und Messwerte bleiben auf dem zuletzt
 * gemessenen Stand - in Loxone wie im Broker; ein Zustand gilt in Loxone nur
 * zusammen mit ok. Allein code geht als -1 FLUECHTIG hinaus: an diesem Thema
 * haengen in bestehenden Anlagen ein Zustandsbaustein und ein Vergleicher
 * ("nicht erreichbar", Nr. 26). Ueber HTTP bleibt die Zeile unveraendert
 * (CODE=-1 heisst dort weiter "keine Verbindung").
 */
function mo_mqtt_bei_ausfall()
{
    return array('ok', 'code', 'status', 'ann', 'audio', 'push', 'ptest',
                 'ts', 'zaehler', 'fehleralter', 'einsheute', 'minheute', 'einswoche', 'minwoche');
}

/**
 * Das Gegenstueck: Messwerte mit Zeitbezug. Sie gehen fluechtig hinaus,
 * damit nach einem Ausfall kein alter Wert als aktuell erscheint.
 *
 * Beide Listen zusammen muessen JEDES gesendete Thema abdecken -
 * mo_retainprobe() im Reiter Test zaehlt das nach. Wer ein Feld ergaenzt,
 * muss sich entscheiden; ein Thema ohne Entscheidung ist ein Befund und
 * kein stilles 'publish'.
 */
function mo_mqtt_messwerte()
{
    return array('batterie', 'stunden', 'dauer', 'messer_rest', 'temperatur',
                 'feuchte', 'wlan', 'fehleralter',
                 'einsheute', 'minheute', 'einswoche', 'minwoche');
}

/** Ist fuer dieses Thema ueberhaupt entschieden, ob es retained geht? */
function mo_mqtt_entschieden($schluessel)
{
    $s = (string) $schluessel;
    return in_array($s, mo_mqtt_zustaende(), true)
        || in_array($s, mo_mqtt_messwerte(), true)
        || in_array($s, mo_mqtt_dienst(), true)
        || $s === 'ts' || $s === 'zaehler'
        || strpos($s, 'status/') === 0;
}

function mo_mqtt_retain($schluessel)
{
    /* Das Lebenszeichen nie - retained zeigte es immer "lebt". Es traegt
     * den Zeitstempel, und der Miniserver rechnet daraus das Alter. */
    if (strpos((string) $schluessel, 'status/') === 0
        || $schluessel === 'ts' || $schluessel === 'zaehler') {
        return false;
    }
    return in_array((string) $schluessel, mo_mqtt_zustaende(), true);
}

/**
 * Eine Zeile fuer den UDP-Eingang bauen - EINE Stelle fuer publish und retain.
 */
function mo_mqtt_zeile($thema, $schluessel, $wert)
{
    $w = mo_zeile_saeubern($wert);
    $befehl = (mo_mqtt_retain($schluessel) && $w !== '') ? 'retain' : 'publish';
    return $befehl . ' ' . $thema . ' ' . $w;
}

/**
 * M8 (Durchgang 01.10.2026): der Themensatz eines Maehers - EINE Stelle fuer
 * den Sendecode (mo_mqtt_publish()) und die Pruefzeile im Reiter Test.
 *
 * Bis 1.1.14 stand der Satz nur in mo_mqtt_publish(), und die Pruefzeile
 * "Stimmt die Themenliste mit dem Sendecode ueberein?" hielt die Liste gegen
 * die FELDLISTE der Vorlage. Gemessen (Pruefbericht mqtt G3): ein zusaetzlich
 * gesendetes Thema ging hinaus, und die Zeile blieb gruen.
 *
 * Rueckgabe: Thema (ohne Praefix) => Wert, voller Satz wie bei einem
 * antwortenden Maeher, samt ts und zaehler. M5: liefert ein ERFOLGREICHER
 * Abruf ein Feld nicht ($st['fehlt']), gehen die davon abhaengigen
 * Zustaende als '-' hinaus statt mit einem erfundenen Wert (Entscheidungen
 * 5 und 8): ohne Statuscode code, maeherstatus, maeht und laedt; ohne
 * Betriebsart modus; ohne Timer-Block timer; ohne Betriebsstunden
 * messer_warn. Gemessen (G2): bis 1.1.14 "maeherstatus unbekannt (-1)" und
 * "timer 0" retained.
 */
function mo_mqtt_satz($st, $dev = 1)
{
    $m = array('ok' => (int) $st['ok'], 'code' => $st['code'], 'status' => mo_mqtt_status($st),
               /* Der Geraeteteil von status, retained (mo_mqtt_dienst()). */
               'maeherstatus' => mo_status_text((int) $st['code']),
               'modus' => $st['modus'],
               'batterie' => $st['batterie'], 'maeht' => $st['maeht'], 'laedt' => $st['laedt'],
               'fehler' => $st['fehler'], 'stunden' => $st['stunden'], 'dauer' => $st['dauer'],
               'messer_rest' => $st['messer_rest'], 'messer_warn' => $st['messer_warn'],
               'temperatur' => $st['temperatur'], 'feuchte' => $st['feuchte'], 'wlan' => $st['wlan'],
               'timer' => $st['timer']);
    $m = array_merge($m, mo_meldeflags($dev));
    $m = array_merge($m, mo_zusatzwerte($dev));
    $fehlt = (isset($st['fehlt']) && is_array($st['fehlt'])) ? $st['fehlt'] : array();
    if (!empty($st['ok']) && $fehlt) {
        $strich = array();
        if (in_array('code', $fehlt, true)) { $strich = array('code', 'maeherstatus', 'maeht', 'laedt'); }
        if (in_array('modus', $fehlt, true)) { $strich[] = 'modus'; }
        if (in_array('timer', $fehlt, true)) { $strich[] = 'timer'; }
        if (in_array('stunden', $fehlt, true)) { $strich[] = 'messer_warn'; }
        /* Gruppe 2 / MQTT (1.1.24, Entwurf rb E2): die Zahlenthemen bekommen -1 ("nicht bekannt") statt '-';
         * maeherstatus ist ein Text und behaelt '-'. -1 ist nicht leer und geht bei den Zustaenden retained. */
        foreach ($strich as $k) { $m[$k] = ($k === 'maeherstatus') ? '-' : -1; }
    }
    return $m;
}

/** Ein erfundener, antwortender Maeher fuer die Pruefzeile - ohne Netz. */
function mo_mqtt_probe_zustand()
{
    return array('ok' => 1, 'name' => '-', 'code' => 1, 'text' => mo_status_text(1),
                 'modus' => 0, 'modus_text' => mo_mode_text(0), 'batterie' => 80, 'laedt' => 0,
                 'fehler' => 0, 'fehlertext' => '', 'stunden' => 100, 'dauer' => 0,
                 'messer_rest' => 100, 'messer_warn' => 0, 'temperatur' => 20, 'feuchte' => 50,
                 'wlan' => -60, 'timer' => 1, 'maeht' => 0, 'ts' => time(), 'grund' => '',
                 'grundtext' => '', 'fehlt' => array());
}


/* ==================================================================
 * 1.1.8 (07.09.2026): der Statustext gehoert in die Signatur - und er
 * muss dafuer erst stabil werden
 * ==================================================================
 *
 * Am Geraet gemessen (07.09.2026, sechs Minuten am laufenden Broker): der
 * Text in state_1.json wechselte zwischen "antwortet gerade nicht" und
 * "Connection timed out after 3002/3003 milliseconds", waehrend die
 * Aenderungssignatur unveraendert auf a788abc3... stand. Beides zusammen
 * ist ein Widerspruch:
 *
 *   - Die Signatur entstand aus mo_werte(), und mo_werte() fuehrt nur
 *     Zahlenfelder. Der MQTT-Satz traegt aber ein Thema 'status' mit einem
 *     TEXT. Der konnte sich also aendern, ohne dass etwas hinausging - das
 *     zurueckbehaltene <praefix>/status stand auf dem Wortlaut des letzten
 *     ZAHLENwechsels.
 *   - Den Text einfach mit aufzunehmen waere schlimmer als der Befund
 *     gewesen: der volle Satz aus 26 Datagrammen ginge kuenftig jede
 *     Minute hinaus, nur weil curl eine andere Millisekundenzahl nennt.
 *     Am Geraet gemessen: der UDP-Eingang des Gateways verwirft schon
 *     heute schubweise Datagramme (777 in 120 s) - mehr Verkehr ist dort
 *     das Letzte, was hilft.
 *
 * Deshalb zwei Schritte in einem: der Text wird fuer den MQTT-Weg auf
 * seine KLASSE zurueckgefuehrt - mo_grund_klasse() gibt es seit 1.1.6 fuer
 * die Protokollbremse (A12), dieselbe Ursache, dieselbe Antwort -, und
 * ERST DANN geht er in die Signatur. Ein echter Wechsel ("parkt" auf
 * "maeht", erreichbar auf nicht erreichbar, Abriss auf falsches Passwort)
 * loest damit sofort einen Versand aus, die Millisekundenzahl nicht.
 *
 * Der ausfuehrliche Wortlaut geht nirgends verloren: er steht weiter in
 * $st['grundtext'], im Protokoll und in der Oberflaeche - dort, wo ein
 * Mensch nachsieht, wenn er wissen will, WARUM der Maeher schweigt.
 * ================================================================== */

/** Der eine Wortlaut fuer "der Maeher antwortet nicht" - eine Quelle. */
function mo_text_nicht_erreichbar() { return 'antwortet gerade nicht'; }

/**
 * Der Text, der als Thema <praefix>/status hinausgeht.
 *
 * Nicht $st['text']: der traegt bei einem Verbindungsabriss den Wortlaut
 * von curl samt Millisekundenzahl, und der wechselt von Lauf zu Lauf.
 * Jede andere Klasse - nicht eingerichtet, Anmeldung, abgewiesen, und
 * natuerlich der erreichbare Maeher - behaelt ihren Text unveraendert.
 */
function mo_mqtt_status($st)
{
    if (!is_array($st)) { return ''; }
    $grund = isset($st['grund']) ? $st['grund'] : '';
    if (mo_grund_klasse($grund) === 'nicht_erreichbar') {
        return mo_text_nicht_erreichbar();
    }
    /* Gruppe 2 / MQTT (1.1.24, Entwurf rb E5): ohne eingerichteten Maeher geht fuer Maeher 1 der Satz "nicht
     * eingerichtet" hinaus (cron.php) - der Text sagt es, nicht "keine Verbindung". */
    if ($grund === 'nicht_konfiguriert') {
        return 'nicht eingerichtet';
    }
    return isset($st['text']) ? (string) $st['text'] : '';
}

/**
 * Woraus die Aenderungssignatur entsteht - EINE Stelle fuer cron.php und
 * fuer die Selbstpruefung.
 *
 * TS und ZAEHLER bleiben ausdruecklich draussen: sie aendern sich bei JEDEM
 * Durchgang, und mit ihnen in der Signatur ginge der ganze Wertsatz jede
 * Minute hinaus. Sie gehen ueber mo_mqtt_lebenszeichen(), und zwar
 * ebenfalls jede Minute.
 */
function mo_mqtt_signatur_quelle($dev = 1, $st = null)
{
    if ($st === null) { $st = mo_state($dev); }
    $w = mo_werte($dev, $st);
    unset($w['TS'], $w['ZAEHLER']);
    $w['STATUSTEXT'] = mo_mqtt_status($st);
    /* M2 (Durchgang 01.10.2026): das Praefix gehoert in die Signatur - nach
     * einem Wechsel geht sofort ein Satz hinaus. M5: ein Feld, das der Abruf
     * nicht mehr liefert, aendert den Satz ('-') und damit die Signatur. */
    $mo_c = mo_config();
    $w['PRAEFIX'] = mo_mqtt_praefix(isset($mo_c['mqtt_topic']) ? $mo_c['mqtt_topic'] : '');
    $w['FEHLT'] = (isset($st['fehlt']) && is_array($st['fehlt'])) ? implode(',', $st['fehlt']) : '';
    return $w;
}

/** Dieselbe Quelle als Signatur. */
function mo_mqtt_signatur($dev = 1, $st = null)
{
    $j = json_encode(mo_mqtt_signatur_quelle($dev, $st));
    return ($j === false) ? 'unlesbar' : sha1($j);
}

/**
 * Den Wertsatz eines Maehers ueber den UDP-Eingang des Gateways senden.
 *
 * M6 (Durchgang 01.10.2026, Entscheidung Nr. 26, Regeln/07 "nur Aenderungen,
 * voller Satz im groben Takt"): bis 1.1.14 ging bei jeder Aenderung der
 * VOLLE Satz hinaus - gemessen: WLAN -60 auf -61 ergab 33 Datagramme ohne
 * Pause (Median-Abstand 0,94 ms), neun Maeher rund 255 in einem Stoss an
 * einem Eingang, der unter Last verwirft.
 *
 *   $art 'voll'       jedes Thema - alle 30 min, nach einem Neustart (der
 *                     Merker im Zwischenordner ist dann fort), nach einem
 *                     Wechsel von Praefix oder Schalter; nur hier wird die
 *                     Altlast abgeraeumt (mo_mqtt_altlast()).
 *   $art 'aenderung'  nur die Themen, deren Zeile sich gegen die zuletzt
 *                     gesendete geaendert hat (mqtt_gesendet_<n>.json).
 *
 * Rueckgabe true, wenn alles zugestellt ist (auch: es war nichts zu senden);
 * false, wenn MQTT aus ist, kein Eingang eingetragen ist oder nicht alles
 * hinausging. Dann schreibt der Cron weder Signatur noch Merker (M3,
 * gemessen F6: bei MQTT aus wurden beide trotzdem geschrieben, und nach dem
 * Einschalten stand bis zu 30 min der alte Zustand im Broker).
 */
function mo_mqtt_publish($st = null, $dev = 1, $art = 'voll') {
    $cfg = mo_config();
    if (empty($cfg['mqtt_enabled'])) { return false; }
    $p = mo_paths();
    if ($p['lbhome'] === '') { return false; }
    if ($st === null) { $st = mo_state($dev); }
    $udp = mo_mqtt_udpport();
    if (!$udp) { return false; }
    $wurzel = mo_mqtt_praefix($cfg['mqtt_topic']);
    mo_praefix_haus_melden($cfg);   // 1.1.41: Praefix im gemeinsamen Bereich? melden, nicht anhalten
    $prefix = $wurzel;
    if ((int) $dev > 1) { $prefix .= '/' . (int) $dev; }
    $m = mo_mqtt_satz($st, $dev);
    /* A6: ts und zaehler gehen bei JEDEM Durchgang ueber
     * mo_mqtt_lebenszeichen() hinaus - dort sind sie frisch. Ueber HTTP
     * bleiben die Felder TS und ZAEHLER unveraendert (mo_werte()). */
    unset($m['ts'], $m['zaehler']);
    /* M1: antwortet der Maeher nicht, nur die Dienstaussagen; code -1
     * fluechtig, alle Zustaende und Messwerte bleiben stehen. */
    $ausfall = empty($st['ok']);
    if ($ausfall) {
        $m = array_intersect_key($m, array_flip(mo_mqtt_bei_ausfall()));
    }

    /* Die Altwerte, die der Broker noch haelt (oder alle, wenn er nicht zu
     * fragen war), bekommen eine leere retain-Nutzlast UNMITTELBAR vor ihrem
     * gueltigen Wert - im selben Versand, als Nachbarzeile, und nur im vollen
     * Satz: dort hat jedes der vier Altthemen einen Wert (ok und status aus
     * mo_state(), ann und ptest aus mo_meldeflags()), auch bei Ausfall. */
    $weg = ($art === 'voll') ? array_flip(mo_mqtt_altlast($prefix, (int) $dev)['themen']) : array();
    $merkf = mo_tmpdir() . '/mqtt_gesendet_' . max(1, (int) $dev) . '.json';
    $alt = mo_json_lesen($merkf);
    $neu = $alt;
    $zeilen = array();
    foreach ($m as $k => $v) {
        $z = ($ausfall && $k === 'code')
            ? 'publish ' . $prefix . '/code -1'
            : mo_mqtt_zeile($prefix . '/' . $k, $k, $v);
        if ($art !== 'voll' && isset($alt[$k]) && $alt[$k] === $z) { continue; }
        if (isset($weg[$k])) {
            /* Ein Leerzeichen hinter dem Thema, sonst keine Nutzlast: die
             * Form, die das Gateway als Loeschung liest (Regeln/07,
             * Nachtrag 19.09.2026: mqttgateway.pl:281, :311-315, :357). */
            $zeilen[] = 'retain ' . $prefix . '/' . $k . ' ';
        }
        $zeilen[] = $z;
        $neu[$k] = $z;
    }
    if (!$zeilen) { return true; }
    if (mo_mqtt_senden($udp, $zeilen) !== count($zeilen)) { return false; }
    mo_write_json($merkf, $neu);
    return true;
}

/**
 * Das Lebenszeichen senden - in JEDEM Durchgang, auch unveraendert.
 *
 * C2 (1.0.x): ein virtueller Eingang behaelt seinen letzten Wert, bei MQTT
 * mit Retain sogar ueber einen Neustart des Miniservers hinweg. Faellt der
 * Cron-Lauf aus, steht in Loxone weiter "parkt, Akku 80 %". Die drei Themen
 * unter <wurzel>/status/ gelten fuer die ganze Anlage. Ueber MQTT gibt es
 * kein "Alter", nur einen Zeitstempel. Gruppe 2 / MQTT (1.1.24): die Ausfallerkennung haengt am
 * Zaehler status/zaehler (Analogwertvalidierung), nicht an einem Alter aus ts. Der ZAEHLER beantwortet, was der
 * Zeitstempel nicht kann (Uhrsprung ohne Echtzeituhr).
 *
 * A6 (06.09.2026): <praefix>/ts und <praefix>/zaehler je Maeher gehen hier
 * mit, unter denselben Namen wie bisher.
 *
 * M6 (Durchgang 01.10.2026): dazu ok je Maeher. Der Aenderungsversand
 * schickt es nur beim Wechsel; ein verlorenes Datagramm am Eingang, der
 * unter Last verwirft, liesse ok sonst bis zum naechsten vollen Satz falsch
 * stehen. $stand: die Zustaende dieses Laufs (cron.php) - ohne ihn fragt die
 * Funktion den Zwischenspeicher.
 */
function mo_mqtt_lebenszeichen($stand = null)
{
    $cfg = mo_config();
    if (empty($cfg['mqtt_enabled'])) { return 0; }
    $p = mo_paths();
    if ($p['lbhome'] === '') { return 0; }
    $udp = mo_mqtt_udpport();
    if (!$udp) { return 0; }
    $w = mo_mqtt_praefix($cfg['mqtt_topic']);
    $lauf = mo_lauf_lesen();
    $zeilen = array(
        'publish ' . $w . '/status/ts ' . (int) $lauf['ts'],
        'publish ' . $w . '/status/zaehler ' . (int) $lauf['zaehler'],
        'publish ' . $w . '/status/ok ' . (int) $lauf['ok'],
    );
    foreach (array_keys(mo_mowers()) as $mo_n) {
        $mo_pre = $w . ((int) $mo_n > 1 ? '/' . (int) $mo_n : '');
        $zeilen[] = 'publish ' . $mo_pre . '/ts ' . (int) $lauf['ts'];
        $zeilen[] = 'publish ' . $mo_pre . '/zaehler ' . (int) $lauf['zaehler'];
        $mo_st = (is_array($stand) && isset($stand[$mo_n])) ? $stand[$mo_n] : mo_state($mo_n);
        $zeilen[] = 'publish ' . $mo_pre . '/ok ' . (empty($mo_st['ok']) ? 0 : 1);
    }
    return mo_mqtt_senden($udp, $zeilen);
}

/**
 * M2/M3 (Durchgang 01.10.2026): nach einem Wechsel von Praefix oder Schalter
 * geht im naechsten Lauf der VOLLE Satz hinaus - die Merker im Zwischenordner
 * (Signatur, Zeitpunkt des letzten vollen Satzes, zuletzt gesendete Zeilen)
 * werden verworfen. Gemessen (F5): nach einem Praefixwechsel bekam Loxone bis
 * zu 30 min keinen Wert unter dem neuen Praefix.
 */
function mo_mqtt_vollversand_anstossen()
{
    foreach (array('mqtt_sig_*.txt', 'mqtt_beat_*', 'mqtt_gesendet_*.json') as $mo_g) {
        foreach (glob(mo_tmpdir() . '/' . $mo_g) ?: array() as $mo_f) { @unlink($mo_f); }
    }
}

/* ==================================================================
 * M2/M4 (Durchgang 01.10.2026): der MQTT-Stand neben dem Konfigordner
 * ==================================================================
 *
 * config/plugins/<ordner>.mqtt_stand.json, neben dem Ordner wie die
 * Zweitschrift: ein Update raeumt den Konfig- und den Datenordner ab, der
 * Stand muss es ueberleben. Er traegt zwei Dinge, keine Zugangsdaten:
 *   praefix_alt  frueher benutzte Praefixe, deren retained Themen nicht
 *                bestaetigt abgeraeumt sind - die Deinstallation leert sie mit;
 *   maeher       Praefix und Zahl der Maeher, fuer die zuletzt gemeldet wurde
 *                (ausgetragene Maeher bekommen einmal '-', M4).
 * preinstall.sh legt ihn bei einer Neuinstallation nach .alt, uninstall raeumt
 * ihn ab. Der unangemeldete Endpunkt schreibt ihn nie.
 */
function mo_mqtt_stand_lesen()
{
    $d = mo_json_lesen(mo_paths()['mqtt_stand']);
    $d += array('praefix_alt' => array(), 'maeher' => array());
    if (!is_array($d['praefix_alt'])) { $d['praefix_alt'] = array(); }
    if (!is_array($d['maeher'])) { $d['maeher'] = array(); }
    return $d;
}

function mo_mqtt_stand_schreiben(array $d)
{
    $p = mo_paths();
    if (mo_nur_lesen() || $p['lbhome'] === '') { return false; }
    $js = json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return $js !== false && mo_write_atomic($p['mqtt_stand'], $js . "\n", 0644);
}

/** Die vorgemerkten alten Praefixe - nur zulaessige, ohne Doppel. */
function mo_mqtt_vorgemerkt()
{
    $aus = array();
    foreach (mo_mqtt_stand_lesen()['praefix_alt'] as $v) {
        if (is_string($v) && preg_match('#^[\w\-]+(/[\w\-]+)*$#', $v) === 1 && !in_array($v, $aus, true)) {
            $aus[] = $v;
        }
    }
    return $aus;
}

/** Ein Praefix vormerken ($weg = false) oder aus der Liste nehmen ($weg = true). */
function mo_mqtt_vormerken($praefix, $weg = false)
{
    $praefix = (string) $praefix;
    $d = mo_mqtt_stand_lesen();
    $l = array();
    foreach ($d['praefix_alt'] as $v) {
        if (is_string($v) && $v !== $praefix) { $l[] = $v; }
    }
    if (!$weg) { $l[] = $praefix; }
    $d['praefix_alt'] = array_values(array_slice($l, -10));
    return mo_mqtt_stand_schreiben($d);
}

/**
 * M2/M3 (Durchgang 01.10.2026, Entscheidung Nr. 26): was nach einer Aenderung
 * von Schalter oder Praefix zu tun ist - aus dem Reiter MQTT und nach dem
 * Zurueckspielen einer Sicherung. Bauform bw_mqtt_nach_aenderung()
 * (Beschattungswaechter 0.9.23).
 *
 * War MQTT an und wechselt das Praefix oder wird MQTT abgeschaltet, werden die
 * retained Themen des BISHERIGEN Praefixes (alle neun Maeher) sofort
 * abgeraeumt und beim Broker nachgelesen (mo_mqtt_raeumen()). Gemessen bis
 * 1.1.14: nach einem Praefixwechsel blieben 20 Themen unter dem alten Praefix
 * stehen, auch nach der Deinstallation; nach dem Abschalten alle. Ein
 * gewechseltes Praefix wird vorgemerkt, bis der Broker bestaetigt, dass
 * nichts mehr darunter steht - die Deinstallation leert vorgemerkte mit.
 * Danach geht der volle Satz hinaus, und die Abodatei folgt dem Praefix.
 *
 * Rueckgabe array('ok' => Meldungen, 'fehler' => Meldungen) - uebersetzt,
 * eingesetzte Werte maskiert.
 */
function mo_mqtt_nach_aenderung(array $alt, array $neu)
{
    $aus = array('ok' => array(), 'fehler' => array());
    $pa = mo_mqtt_praefix(isset($alt['mqtt_topic']) ? $alt['mqtt_topic'] : '');
    $pn = mo_mqtt_praefix(isset($neu['mqtt_topic']) ? $neu['mqtt_topic'] : '');
    $an_alt = !empty($alt['mqtt_enabled']);
    $an_neu = !empty($neu['mqtt_enabled']);
    if ($pa !== $pn) {
        mo_mqtt_vormerken($pn, true);
        mo_mqtt_vormerken($pa);
    }
    if ($an_alt && ($pa !== $pn || !$an_neu)) {
        $e = mo_mqtt_raeumen($pa, 3, 1000000);
        foreach ($e['zeilen'] as $z) {
            mo_log('MQTT nach Aenderung: ' . preg_replace('/^<[A-Z]+> /', '', $z));
        }
        if (!$e['eingang']) {
            $aus['fehler'][] = sprintf(mo_t('TEXT.MQTT_RAEUMEN_KEIN_EINGANG'), mw_e($pa));
        } elseif ($e['nachgelesen'] && !$e['offen']) {
            $aus['ok'][] = sprintf(mo_t('TEXT.MQTT_RAEUMEN_OK'), mw_e($pa));
            if ($pa !== $pn) { mo_mqtt_vormerken($pa, true); }
        } elseif ($e['nachgelesen']) {
            $aus['fehler'][] = sprintf(mo_t('TEXT.MQTT_RAEUMEN_OFFEN'), count($e['offen']), mw_e($pa),
                mw_e(implode(', ', array_slice($e['offen'], 0, 5))));
        } else {
            $aus['fehler'][] = sprintf(mo_t('TEXT.MQTT_RAEUMEN_UNGEPRUEFT'), mw_e($pa));
        }
    }
    if ($pa !== $pn || $an_alt !== $an_neu) {
        mo_mqtt_vollversand_anstossen();
    }
    mo_abo_datei($pn, true);
    return $aus;
}

/**
 * M7 (Durchgang 01.10.2026): die Abodatei des MQTT-Gateways,
 * config/plugins/<ordner>/mqtt_subscriptions.cfg mit einer Zeile "<praefix>/#".
 *
 * Das Gateway V1 liest diese Datei jedes installierten Plugins und abonniert
 * daraus (Regeln/07, am Geraet belegt 13.09.2026 an Midea2Lox). Bis 1.1.14
 * lieferte diese Linie keine: unter V1 kam ohne Handeintrag am Miniserver
 * nichts an, nach einem Praefixwechsel zeigte der Eintrag ins Leere.
 * Mitgeliefert wird "maeher/#"; beim Speichern, nach dem Zurueckspielen und in
 * jedem Lauf wird sie nachgefuehrt - NUR, wenn sie abweicht, mit einer
 * Protokollzeile (Bauart bw_abo_datei(), Einspeisebremse 0.9.20). Ob Gateway
 * V2 die Datei liest, ist nicht gemessen. Geschrieben wird nur in einer
 * Anlage und nie vom unangemeldeten Endpunkt.
 *
 * Rueckgabe array(pfad, steht das Abo darin?).
 */
function mo_abo_datei($praefix, $schreiben = false)
{
    $p = mo_paths();
    $pfad = dirname($p['config']) . '/mqtt_subscriptions.cfg';
    $soll = mo_mqtt_praefix($praefix) . '/#';
    $roh = is_readable($pfad) ? (string) @file_get_contents($pfad) : '';
    $da = in_array($soll, array_map('trim', preg_split('/\r?\n/', $roh)), true);
    if ($schreiben && !mo_nur_lesen() && $p['lbhome'] !== '' && $roh !== $soll . "\n"
        && is_dir(dirname($pfad))) {
        if (mo_write_atomic($pfad, $soll . "\n", 0644)) {
            mo_log('MQTT: Abodatei des Gateways gesetzt: ' . $soll . ' (' . $pfad . ').');
            $da = true;
        } else {
            mo_log_if_changed('abo_datei', 'MQTT: die Abodatei ' . $pfad . ' liess sich nicht '
                . 'schreiben - unter Gateway V1 muss das Abo ' . $soll . ' von Hand eingetragen werden.');
        }
    }
    return array($pfad, $da);
}

/**
 * M4 (Durchgang 01.10.2026, Entscheidung Nr. 8, Fehlerklasse 7): ein
 * ausgetragener Maeher bekommt EINMAL '-' retained auf seine zehn
 * Zustandsthemen - statt dass er in Loxone und nach jedem Neustart des
 * Gateways weiter "parkt" meldet (gemessen F7: unter <praefix>/2/ blieben 10
 * Themen retained). Die Deinstallation leert ohnehin alle neun Maeher.
 *
 * Gezaehlt wird gegen den MQTT-Stand (Praefix und Zahl der zuletzt
 * gemeldeten Maeher). Sinkt die Zahl, gehen die '-' fuer die weggefallenen
 * Nummern hinaus; der Stand wird erst fortgeschrieben, wenn der Broker fuer
 * JEDES dieser Themen '-' zurueckliest. Laesst er sich nicht fragen, wird
 * hoechstens einmal je Stunde wiederholt (eine Protokollzeile am Tag).
 * Fuer cron.php, nach dem Senden; nur bei eingeschaltetem MQTT.
 */
function mo_mqtt_ausgetragen()
{
    $cfg = mo_config();
    if (empty($cfg['mqtt_enabled'])) { return; }
    $udp = mo_mqtt_udpport();
    if (!$udp) { return; }
    $w = mo_mqtt_praefix($cfg['mqtt_topic']);
    $zahl = count(mo_mowers());
    $d = mo_mqtt_stand_lesen();
    $mh = $d['maeher'] + array('praefix' => '', 'zahl' => -1, 'versuch' => 0, 'unbekannt' => 0);
    $vorher = (int) $mh['zahl'];
    if ((string) $mh['praefix'] !== $w || $vorher < 0 || $zahl >= $vorher) {
        if ((string) $mh['praefix'] !== $w || $vorher !== $zahl) {
            $d['maeher'] = array('praefix' => $w, 'zahl' => $zahl, 'versuch' => 0, 'unbekannt' => 0);
            mo_mqtt_stand_schreiben($d);
        }
        return;
    }
    if (!empty($mh['unbekannt']) && time() - (int) $mh['versuch'] < 3600 && time() >= (int) $mh['versuch']) {
        return;
    }
    $themen = array();
    $zeilen = array();
    for ($n = $zahl + 1; $n <= min(mo_max_maeher(), $vorher); $n++) {
        $pre = $w . ($n > 1 ? '/' . $n : '');
        foreach (mo_mqtt_zustaende() as $t) {
            $themen[] = $pre . '/' . $t;
            $zeilen[] = 'retain ' . $pre . '/' . $t . ' -';
        }
    }
    mo_mqtt_senden($udp, $zeilen);
    usleep(300000);     // dem Gateway Zeit bis zum Broker lassen
    $f = mo_mqtt_behalten_liste($themen);
    $ok = ($f['lage'] === 'ok');
    foreach ($themen as $t) {
        if (!$ok) { break; }
        if (!isset($f['werte'][$t]) || $f['werte'][$t] !== '-') { $ok = false; }
    }
    if ($ok) {
        $d['maeher'] = array('praefix' => $w, 'zahl' => $zahl, 'versuch' => 0, 'unbekannt' => 0);
        mo_mqtt_stand_schreiben($d);
        mo_log('MQTT: ' . ($vorher - $zahl) . ' ausgetragene(r) Maeher - ' . count($themen)
            . ' Zustandsthemen stehen jetzt auf "-" (vom Broker bestaetigt).');
        return;
    }
    $d['maeher']['versuch'] = time();
    $d['maeher']['unbekannt'] = ($f['lage'] === 'ok') ? 0 : 1;
    mo_mqtt_stand_schreiben($d);
    mo_log_if_changed('mqtt_ausgetragen', 'MQTT: fuer ' . ($vorher - $zahl) . ' ausgetragene(n) Maeher '
        . 'ging "-" auf die Zustandsthemen hinaus, der Broker bestaetigt es noch nicht'
        . ($f['lage'] === 'ok' ? ' - der naechste Lauf versucht es wieder.'
                               : ' (nicht zu befragen) - wiederholt wird hoechstens stuendlich.'),
        '', 86400);
}

/* ==================================================================
 * Nachlese 25.09.2026 - Altwerte abraeumen, NACHGELESEN beim Broker
 * ==================================================================
 *
 * Eine Umstellung von retain auf publish loescht nichts: der alte Wert steht
 * im Broker weiter und wird nach jedem Neustart von Broker oder Gateway
 * wieder ausgeliefert. Abgeraeumt wird mit einer leeren retain-Nutzlast
 * ueber den UDP-Eingang des Gateways - und dort meldet fwrite() auch fuer ein
 * verworfenes Datagramm Erfolg (Regeln/07, "Ein Absender merkt nichts
 * davon", am Geraet belegt: der Eingang verwirft unter Last bis ~70 %).
 * Belegt ist das Abraeumen deshalb erst, wenn der Broker selbst sagt, dass
 * nichts mehr dasteht; erst dann entsteht ein Merker. Bauart
 * bw_mqtt_behalten_liste()/bw_mqtt_altlast() (Beschattungswaechter 0.9.21),
 * dort aus Spotpreis-Tibber 0.9.19.
 * ================================================================== */

/** Die Themen (ohne Praefix), die 1.1.6 bis 1.1.12 retained sendeten und die
 *  jetzt fluechtig gehen - mo_mqtt_dienst(). */
function mo_mqtt_altlast_liste()
{
    return mo_mqtt_dienst();
}

/** Der UDP-Eingangsport des Gateways aus der general.json, 0 = keiner. */
function mo_mqtt_udpport()
{
    $p = mo_paths();
    if ($p['lbhome'] === '') { return 0; }
    $gen = @json_decode((string) @file_get_contents($p['lbhome'] . '/config/system/general.json'), true);
    $udp = 0;
    if (isset($gen['Mqtt']['Udpinport'])) { $udp = (int) $gen['Mqtt']['Udpinport']; }
    if (!$udp && isset($gen['mqtt']['udpinport'])) { $udp = (int) $gen['mqtt']['udpinport']; }
    return $udp;
}

/**
 * Den Broker fragen, welche der Themen $themen er zurueckbehaelt - in EINER
 * Verbindung, ein SUBSCRIBE mit allen Filtern.
 *
 * Rueckgabe array('lage' => 'ok'|'unbekannt', 'belegt' => array(thema => true)).
 * 'ok' heisst: der Broker hat die Anmeldung (CONNACK 0) und JEDEN Filter
 * (SUBACK-Rueckgabe unter 0x80) bestaetigt; was dann nicht unter 'belegt'
 * steht, ist leer. 'unbekannt': er war nicht zu fragen (keine Wurzel, keine
 * general.json, keine Verbindung, Anmeldung abgewiesen, Filter abgelehnt,
 * keine Antwort) - das heisst NIE "nichts belegt" und fuehrt nie zu einem
 * Merker (Muster 11 der Nachlese; in WSL gemessen,
 * Pruefung-Robonect-1.1.12, Faelle R8, R9).
 *
 * MQTT 3.1.1 von Hand, nur CONNECT, SUBSCRIBE (QoS 0) und DISCONNECT - ohne
 * fremde Bibliothek. Belegt ist ein Thema nur am EMPFANGENEN Paket mit
 * Retain-Merkmal und nicht leerer Nutzlast. Die Anmeldung nimmt Brokeruser
 * und Brokerpass aus der general.json (Regeln/07, Abschnitt 2); das Kennwort
 * steht nur im CONNECT-Paket, nie in einem Protokoll und nie auf einer
 * Kommandozeile.
 */
function mo_mqtt_behalten_liste(array $themen)
{
    $aus = array('lage' => 'unbekannt', 'belegt' => array(), 'werte' => array());
    $soll = array();
    foreach ($themen as $t) {
        if ((string) $t !== '') { $soll[(string) $t] = true; }
    }
    if (!$soll) {
        $aus['lage'] = 'ok';
        return $aus;
    }
    $p = mo_paths();
    if ($p['lbhome'] === '') { return $aus; }
    $d = @json_decode((string) @file_get_contents(
             $p['lbhome'] . '/config/system/general.json'), true);
    if (!is_array($d) || !isset($d['Mqtt']) || !is_array($d['Mqtt'])) { return $aus; }
    $m = $d['Mqtt'];
    $hol = function ($k) use ($m) {
        return (isset($m[$k]) && is_scalar($m[$k])) ? (string) $m[$k] : '';
    };
    $host = trim($hol('Brokerhost'));
    if ($host === '' || $host === 'localhost') { $host = '127.0.0.1'; }
    $port = (int) $hol('Brokerport');
    if ($port <= 0 || $port > 65535) { $port = 1883; }
    $benutzer = $hol('Brokeruser');
    $kennwort = $hol('Brokerpass');

    $errno = 0;
    $errstr = '';
    $s = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, 2);
    if (!$s) { return $aus; }
    stream_set_timeout($s, 1);

    $zk = function ($t) { return pack('n', strlen($t)) . $t; };
    $laenge = function ($n) {
        $o = '';
        do {
            $b = $n % 128;
            $n = intdiv($n, 128);
            if ($n > 0) { $b |= 128; }
            $o .= chr($b);
        } while ($n > 0);
        return $o;
    };
    /* Genau $n Bytes lesen oder null - bei Zeitablauf und Verbindungsende. */
    $lies = function ($n) use ($s) {
        $d = '';
        /* bis 1.1.26 ohne Frist: ein Broker, der ein Paket ankuendigt und nur tropfenweise liefert, hielt den Leser fest. Schweigt er ganz, greift schon stream_set_timeout(). */
        $lies_bis = microtime(true) + 5.0;
        while (strlen($d) < $n) {
            if (microtime(true) >= $lies_bis) { return null; }
            $t = @fread($s, $n - strlen($d));
            if ($t === false || $t === '') {
                $meta = stream_get_meta_data($s);
                if (!empty($meta['timed_out']) || !empty($meta['eof']) || feof($s)) { return null; }
                continue;
            }
            $d .= $t;
        }
        return $d;
    };
    /* Ein Paket: array(kopfbyte, rumpf) oder null. */
    $paket = function () use ($lies) {
        $k = $lies(1);
        if ($k === null) { return null; }
        $n = 0;
        $mult = 1;
        for ($i = 0; $i < 4; $i++) {
            $b = $lies(1);
            if ($b === null) { return null; }
            $n += (ord($b) & 127) * $mult;
            $mult *= 128;
            if (!(ord($b) & 128)) { break; }
        }
        $r = ($n > 0) ? $lies($n) : '';
        return ($r === null) ? null : array(ord($k), $r);
    };

    $flags = 0x02;                                  // saubere Sitzung
    $nutz = $zk('morueck' . getmypid());
    if ($benutzer !== '') {
        $flags |= 0x80;
        // Ein Kennwort ohne Benutzer laesst MQTT 3.1.1 nicht zu.
        if ($kennwort !== '') { $flags |= 0x40; }
    }
    $kopf = $zk('MQTT') . chr(4) . chr($flags) . pack('n', 10);
    if ($benutzer !== '') {
        $nutz .= $zk($benutzer);
        if ($kennwort !== '') { $nutz .= $zk($kennwort); }
    }
    if (@fwrite($s, chr(0x10) . $laenge(strlen($kopf . $nutz)) . $kopf . $nutz) !== false) {
        $ack = $paket();
        if ($ack !== null && ($ack[0] >> 4) === 2 && strlen($ack[1]) >= 2 && ord($ack[1][1]) === 0) {
            $sub = pack('n', 1);
            foreach (array_keys($soll) as $t) { $sub .= $zk($t) . chr(0); }
            @fwrite($s, chr(0x82) . $laenge(strlen($sub)) . $sub);
            $bestaetigt = false;
            $abgelehnt = false;
            $ende = microtime(true) + 3.0;
            while (microtime(true) < $ende) {
                $pk = $paket();
                if ($pk === null) { break; }           // Zeitablauf: nichts mehr gekommen
                $art = $pk[0] >> 4;
                if ($art === 9) {
                    /* Je Filter ein Rueckgabebyte hinter der Paketkennung;
                       0x80 heisst abgelehnt. */
                    $rc = (string) substr($pk[1], 2);
                    if (strlen($rc) !== count($soll)) { $abgelehnt = true; }
                    for ($i = 0; $i < strlen($rc); $i++) {
                        if (ord($rc[$i]) >= 0x80) { $abgelehnt = true; }
                    }
                    if ($abgelehnt) { break; }
                    $bestaetigt = true;
                    // Zurueckbehaltenes kommt unmittelbar nach dem SUBACK.
                    $ende = min($ende, microtime(true) + 1.0);
                } elseif ($art === 3 && strlen($pk[1]) >= 2) {
                    $tl = unpack('n', substr($pk[1], 0, 2));
                    $t = substr($pk[1], 2, $tl[1]);
                    $versatz = 2 + $tl[1] + ((($pk[0] >> 1) & 3) > 0 ? 2 : 0);
                    $wert = (string) substr($pk[1], $versatz);
                    // Am empfangenen Paket: nur mit gesetztem Retain-Merkmal.
                    if (isset($soll[$t]) && ($pk[0] & 1) && $wert !== '') {
                        $aus['belegt'][$t] = true;
                        $aus['werte'][$t] = $wert;     // M4: der Wert, fuer die '-'-Bestaetigung
                        if (count($aus['belegt']) === count($soll)) { break; }
                    }
                }
            }
            if ($bestaetigt && !$abgelehnt) {
                $aus['lage'] = 'ok';
            } else {
                $aus['belegt'] = array();
                $aus['werte'] = array();
            }
        }
        @fwrite($s, chr(0xE0) . chr(0));
    }
    fclose($s);
    return $aus;
}

/**
 * Welche Altwerte muessen in diesem Vollversand unter $praefix noch
 * abgeraeumt werden?
 *
 * Rueckgabe array('lage' => 'erledigt'|'belegt'|'unbekannt',
 *                 'themen' => array(<thema ohne praefix>, ...)).
 *
 * Je Vollversand, bis der Merker liegt: den Broker nach allen Themen aus
 * mo_mqtt_altlast_liste() fragen; keines belegt -> Merker schreiben, nichts
 * abraeumen ('erledigt'); einige belegt -> genau diese ('belegt'), kein
 * Merker, der naechste Vollversand fragt wieder; nicht zu fragen -> alle
 * ('unbekannt'), KEIN Merker - dann raeumt jeder Vollversand ab. Der Merker
 * entsteht NUR aus der Antwort des Brokers, nie aus dem Senden.
 *
 * Der Merker liegt je Maeher im Datenordner (mqtt_altlast_<N>) und traegt
 * die Kennung "leer-bestaetigt <praefix>: <Themenliste>": ein anderes
 * Praefix oder eine andere Liste gilt nicht (Fall R10). purge_installation
 * raeumt ihn bei jedem Update mit ab; dann wird einmal nachgefragt.
 *
 * Der unangemeldete Endpunkt (mo_nur_lesen()) raeumt ab, schreibt aber
 * keinen Merker (Fall R12).
 */
function mo_mqtt_altlast($praefix, $dev = 1)
{
    $praefix = (string) $praefix;
    $liste = mo_mqtt_altlast_liste();
    $p = mo_paths();
    $merker = $p['datadir'] . '/mqtt_altlast_' . max(1, (int) $dev);
    $kennung = 'leer-bestaetigt ' . $praefix . ': ' . implode(' ', $liste);
    if (is_file($merker) && trim((string) @file_get_contents($merker)) === $kennung) {
        return array('lage' => 'erledigt', 'themen' => array());
    }
    $voll = array();
    foreach ($liste as $t) { $voll[] = $praefix . '/' . $t; }
    $f = mo_mqtt_behalten_liste($voll);
    if ($f['lage'] === 'ok' && !$f['belegt']) {
        if (!mo_nur_lesen()) {
            if (!is_dir($p['datadir'])) { @mkdir($p['datadir'], 0775, true); }
            if (@file_put_contents($merker, $kennung . "\n") !== false) {
                mo_log('MQTT: unter ' . $praefix . '/ steht keiner der frueher zurueckbehaltenen Werte '
                    . 'mehr im Broker (' . implode(', ', $liste) . '; vom Broker bestaetigt).');
            }
        }
        return array('lage' => 'erledigt', 'themen' => array());
    }
    if ($f['lage'] === 'ok') {
        $l = strlen($praefix) + 1;
        $t = array();
        foreach (array_keys($f['belegt']) as $v) { $t[] = substr($v, $l); }
        mo_log_if_changed('altlast_belegt_' . (int) $dev, 'MQTT: im Broker stehen noch zurueckbehaltene '
            . 'Altwerte unter ' . $praefix . '/ (' . implode(', ', $t) . ') - sie gehen mit leerer '
            . 'Nutzlast unmittelbar vor dem gueltigen Wert hinaus; der naechste Vollversand fragt wieder nach.');
        return array('lage' => 'belegt', 'themen' => $t);
    }
    mo_log_if_changed('altlast_unbekannt_' . (int) $dev, 'MQTT: der Broker liess sich nicht befragen '
        . '(Brokerhost, Brokerport und Zugangsdaten in general.json) - die frueher zurueckbehaltenen '
        . 'Werte unter ' . $praefix . '/ (' . implode(', ', $liste) . ') gehen deshalb in jedem '
        . 'Vollversand mit leerer Nutzlast unmittelbar vor dem gueltigen Wert hinaus. Siehe README.',
        '', 86400);
    return array('lage' => 'unbekannt', 'themen' => $liste);
}

/**
 * Die Themen (ohne Praefix), die die Deinstallation leert: jedes, das eine
 * veroeffentlichte Fassung je retained gesendet hat - die Zustaende von heute
 * und die Altwerte. Was nie retained ging (status/ts, status/zaehler,
 * status/ok, ts, zaehler und die Messwerte), bleibt unberuehrt: eine leere
 * Nachricht darauf loeschte nichts, kaeme aber am Miniserver als leerer Wert
 * an.
 */
function mo_mqtt_leer_themen()
{
    $t = mo_mqtt_zustaende();
    foreach (mo_mqtt_altlast_liste() as $k) {
        if (!in_array($k, $t, true)) { $t[] = $k; }
    }
    return $t;
}

/**
 * Die zurueckbehaltenen Themen EINES Praefixes leeren - alle neun Maeher
 * (auch entfernte), jedes Thema, das eine veroeffentlichte Fassung je
 * retained gesendet hat (mo_mqtt_leer_themen()). Geloescht wird ueber den
 * UDP-Eingang des Gateways, "retain <thema> " mit leerer Nutzlast. VOR der
 * ersten Runde und nach jeder wird der Broker gefragt; hinaus geht nur, was
 * dort noch steht, hoechstens $runden Runden. Ist der Broker nicht zu fragen,
 * gehen alle Themen in jeder Runde hinaus, und die Zeilen sagen, dass nicht
 * nachgelesen wurde. Schreibt kein Protokoll und legt nichts an.
 * Bauart bw_mqtt_raeumen() (Beschattungswaechter 0.9.23).
 *
 * Rueckgabe array('zeilen' => Zeilen mit <OK>/<INFO>/<WARNING>,
 *   'rc' => 0 geleert oder nicht nachpruefbar, 1 es steht noch etwas bzw.
 *           der Eingang war nicht erreichbar, 2 kein Eingang eingetragen,
 *   'eingang' => bool, 'nachgelesen' => bool, 'offen' => Themen).
 */
function mo_mqtt_raeumen($w, $runden = 3, $pause_us = 1000000)
{
    $aus = array('zeilen' => array(), 'rc' => 0, 'eingang' => false, 'nachgelesen' => false, 'offen' => array());
    $udp = mo_mqtt_udpport();
    if (!$udp) {
        $aus['zeilen'][] = '<INFO> MQTT: in der general.json steht kein UDP-Eingangsport des Gateways - '
           . 'zurueckbehaltene Themen unter ' . $w . '/ wurden nicht geleert.';
        $aus['rc'] = 2;
        return $aus;
    }
    $aus['eingang'] = true;
    $alle = array();
    for ($n = 1; $n <= mo_max_maeher(); $n++) {
        $pre = $w . ($n > 1 ? '/' . $n : '');
        foreach (mo_mqtt_leer_themen() as $t) { $alle[] = $pre . '/' . $t; }
    }
    $zahl = count($alle);
    $f = mo_mqtt_behalten_liste($alle);
    $nachgelesen = ($f['lage'] === 'ok');
    $offen = $nachgelesen ? array_keys($f['belegt']) : $alle;
    if ($nachgelesen && !$offen) {
        $aus['zeilen'][] = '<OK> MQTT: der Broker bestaetigt: keines der ' . $zahl . ' Themen unter ' . $w
           . '/ steht zurueckbehalten - nichts zu leeren.';
        $aus['nachgelesen'] = true;
        return $aus;
    }
    $eno = 0;
    $etxt = '';
    $fp = @stream_socket_client('udp://127.0.0.1:' . (int) $udp, $eno, $etxt, 2);
    if (!$fp) {
        $aus['zeilen'][] = '<WARNING> MQTT: der UDP-Eingang des Gateways ist nicht erreichbar (Port '
           . (int) $udp . ') - zurueckbehaltene Themen unter ' . $w . '/ wurden nicht geleert.';
        $aus['rc'] = 1;
        $aus['eingang'] = false;
        $aus['offen'] = $offen;
        return $aus;
    }
    $zu_leeren = count($offen);
    $datagramme = 0;
    $gelaufen = 0;
    for ($r = 1; $r <= max(1, (int) $runden) && $offen; $r++) {
        if ($r > 1) { usleep((int) $pause_us); }
        $gelaufen = $r;
        foreach ($offen as $t) {
            // Ein Leerzeichen hinter dem Thema, sonst keine Nutzlast: die
            // Form, die das Gateway als Loeschung liest.
            if (@fwrite($fp, 'retain ' . $t . ' ') !== false) { $datagramme++; }
        }
        usleep(300000);     // dem Gateway Zeit bis zum Broker lassen
        $f = mo_mqtt_behalten_liste($offen);
        if ($f['lage'] === 'ok') {
            $nachgelesen = true;
            $offen = array_keys($f['belegt']);
        } else {
            $nachgelesen = false;
        }
    }
    fclose($fp);
    $aus['nachgelesen'] = $nachgelesen;
    $aus['offen'] = $offen;
    $aus['zeilen'][] = '<INFO> MQTT: ' . $zu_leeren . ' von ' . $zahl . ' Themen unter ' . $w . '/ mit leerer Nutzlast '
       . 'an den UDP-Eingang ' . (int) $udp . ' des Gateways gesendet (' . $gelaufen
       . ' Runde(n), ' . $datagramme . ' Datagramme).';
    if ($nachgelesen && !$offen) {
        $aus['zeilen'][] = '<OK> MQTT: der Broker bestaetigt: keines der ' . $zahl . ' Themen steht mehr '
           . 'zurueckbehalten.';
        return $aus;
    }
    if ($nachgelesen) {
        $aus['zeilen'][] = '<WARNING> MQTT: ' . count($offen) . ' Themen stehen noch zurueckbehalten im Broker ('
           . implode(', ', array_slice($offen, 0, 5)) . (count($offen) > 5 ? ', ...' : '')
           . '). Von Hand: mosquitto_pub -r -n -t <thema> (mit den Broker-Zugangsdaten).';
        $aus['rc'] = 1;
        return $aus;
    }
    $aus['zeilen'][] = '<INFO> MQTT: der Broker liess sich nicht befragen - nicht nachgelesen. Der UDP-Eingang '
       . 'verwirft unter Last Datagramme; was stehen bleibt, laesst sich mit '
       . 'mosquitto_pub -r -n -t <thema> von Hand loeschen.';
    return $aus;
}

/**
 * Die zurueckbehaltenen Themen der Linie leeren - fuer uninstall/uninstall
 * (cron.php --mqtt-leeren). Schreibt kein Protokoll, keinen Zwischenspeicher
 * und legt nichts an: es laeuft als root.
 *
 * Unter dem eingestellten Praefix UND unter jedem vorgemerkten frueheren
 * (M2, Durchgang 01.10.2026: bis 1.1.14 kannte die Deinstallation nur das
 * aktuelle Praefix; nach einem Wechsel blieben die Themen des alten fuer
 * immer im Broker, gemessen F8).
 *
 * Rueckgabe 0 geleert oder nicht nachpruefbar, 1 es steht noch etwas bzw.
 * der Eingang war nicht erreichbar, 2 nicht moeglich.
 */
function mo_mqtt_leeren($runden = 3, $pause_us = 1000000)
{
    $z = null;
    $c = mo_config($z, false);
    $liste = array(mo_mqtt_praefix(isset($c['mqtt_topic']) ? $c['mqtt_topic'] : ''));
    foreach (mo_mqtt_vorgemerkt() as $v) {
        if (!in_array($v, $liste, true)) { $liste[] = $v; }
    }
    $rc = 0;
    foreach ($liste as $nr => $w) {
        if ($nr > 0) {
            echo '<INFO> MQTT: dazu das vorgemerkte fruehere Praefix ' . $w . '/ (Praefixwechsel).' . "\n";
        }
        $e = mo_mqtt_raeumen($w, $runden, $pause_us);
        foreach ($e['zeilen'] as $zl) { echo $zl . "\n"; }
        if ($e['rc'] === 1) {
            $rc = 1;
        } elseif ($e['rc'] === 2 && $rc === 0) {
            $rc = 2;
        }
        if ($e['rc'] === 2) { break; }     // ohne Eingang fuer kein Praefix moeglich
    }
    return $rc;
}

/* ==================================================================
 * C2 - Das Lebenszeichen des Cron-Laufs
 *
 * Es liegt im DATENverzeichnis, nicht in der Konfiguration: der
 * unangemeldete Endpunkt darf dort nichts schreiben, und die Sicherung soll
 * es nicht mitschleppen.
 * ================================================================== */
/**
 * Eine JSON-Datei lesen - erst fragen, dann oeffnen.
 *
 * Ein @file_get_contents() auf eine fehlende Datei ist stumm, aber nicht
 * folgenlos: ein gesetzter Fehlerbehandler sieht die Warnung trotzdem. Im
 * Pruefstand rendern.py stand sie deshalb als Befund da - dreimal, und alle
 * drei Dateien fehlen vor dem ersten Cron-Lauf regelmaessig.
 *
 * Rueckgabe: das Feld, oder ein leeres Feld. Ein Lesefehler und eine leere
 * Datei sind hier dasselbe - es geht um Zaehlstaende, die neu entstehen
 * duerfen. Fuer die KONFIGURATION gilt das ausdruecklich NICHT, siehe
 * mo_config().
 */
function mo_json_lesen($pfad)
{
    if (!is_file($pfad)) { return array(); }
    $d = json_decode((string) @file_get_contents($pfad), true);
    return is_array($d) ? $d : array();
}

function mo_lauf_datei() { return mo_paths()['datadir'] . '/lauf.json'; }

function mo_lauf_lesen()
{
    $ersatz = meld_merker_ersatz(mo_lauf_datei());
    $d = mo_json_lesen(is_file($ersatz) ? $ersatz : mo_lauf_datei());
    $d += array('ts' => 0, 'zaehler' => 0, 'ok' => 0, 'gut' => array());
    return array('ts' => (int) $d['ts'], 'zaehler' => (int) $d['zaehler'], 'ok' => (int) $d['ok'],
                 'gut' => is_array($d['gut']) ? array_map('intval', $d['gut']) : array());
}

/**
 * Einen Durchlauf vermerken. $ok = 1, wenn wirklich gemessen wurde.
 *
 * "Wirklich gemessen" heisst: mindestens ein eingerichteter Maeher hat
 * geantwortet. Ein Lauf, bei dem alle schweigen, ist ein Lauf - aber keine
 * Messung, und beides gehoert unterschieden.
 * $gut: Nummern der Maeher, die geantwortet haben; 'gut' haelt je Maeher die Zeit der letzten Antwort (Healthcheck).
 */
function mo_lauf_vermerken($ok, array $gut = array())
{
    $a = mo_lauf_lesen();
    $jetzt = time();
    $neu = array('ts' => $jetzt, 'zaehler' => ((int) $a['zaehler'] + 1) % 1000, 'ok' => $ok ? 1 : 0,
                 'gut' => array_fill_keys($gut, $jetzt) + array_map(function ($t) use ($jetzt) { return min($t, $jetzt); }, $a['gut']));
    meld_merker_schreiben(mo_lauf_datei(), (string) json_encode($neu));
    return $neu;
}

/** Alter des letzten Laufs in Sekunden; -1, wenn noch nie einer war. */
function mo_lauf_alter()
{
    $a = mo_lauf_lesen();
    return $a['ts'] > 0 ? max(0, time() - (int) $a['ts']) : -1;
}

/* ==================================================================
 * C6 - Fehlerhistorie
 *
 * Bis 1.0.13 lieferte das Plugin FEHLER nur als Momentanwert. Ein Fehler,
 * der nachts auftritt und sich von selbst loest, ist am Morgen unsichtbar -
 * es sei denn, jemand liest das Protokoll.
 * ================================================================== */
function mo_fehler_datei() { return mo_paths()['datadir'] . '/fehler.json'; }

function mo_fehler_liste()
{
    return mo_json_lesen(mo_fehler_datei());
}

/** Einen Fehler vermerken - nur den WECHSEL, nicht jeden Durchlauf. */
function mo_fehler_vermerken($name, $code, $text, $ip = '')
{
    $l = mo_fehler_liste();
    $l[] = array('ts' => time(), 'name' => (string) $name, 'ip' => (string) $ip,
                 'code' => (int) $code, 'text' => (string) $text);
    // Harte Obergrenze: eine Liste ohne Grenze waechst, bis jemand darueber
    // stolpert. 40 Eintraege sind rund 4 kB.
    // Zuerst weicht, was zu keinem eingerichteten Maeher gehoert, dann der aelteste Eintrag des Maehers mit den meisten.
    $ips = array_column(mo_mowers(), 'ip', 'name');
    $alle = array_column(mo_mowers(), 'ip');
    $wer = array_map(function ($e) use ($ips, $alle) {
        $x = is_array($e) && !empty($e['ip']) && is_string($e['ip']) ? $e['ip'] : '';
        if ($x === '' && isset($e['name']) && is_string($e['name']) && isset($ips[$e['name']])) { $x = $ips[$e['name']]; }
        return in_array($x, $alle, true) ? $x : '';
    }, $l);
    while (count($wer) > 40) {
        $zahl = array_count_values($wer);
        unset($wer[array_search(isset($zahl['']) ? '' : (string) array_search(max($zahl), $zahl, true), $wer, true)]);
    }
    $l = array_values(array_intersect_key($l, $wer));
    mo_write_json(mo_fehler_datei(), $l);
}

/** Die Fehler eines Maehers. Ein Eintrag bis 1.1.45 traegt keine Adresse, dort zaehlt der Name; bei nur einem eingerichteten Maeher ist er seiner. */
function mo_fehler_von($dev)
{
    $l = array_values(array_filter(mo_fehler_liste(), 'is_array'));
    $m = mo_mowers();
    if (!isset($m[$dev])) { return $l; }
    $allein = count($m) < 2;
    $m = $m[$dev];
    return array_values(array_filter($l, function ($e) use ($m, $allein) {
        return !empty($e['ip']) ? $e['ip'] === $m['ip'] : $allein || isset($e['name']) && $e['name'] === $m['name'];
    }));
}

/** Stunden seit dem letzten vermerkten Fehler dieses Maehers; -1 = keiner bekannt. */
function mo_fehler_alter_h($dev = 1)
{
    $l = mo_fehler_von($dev);
    if (!$l) { return -1; }
    $letzt = end($l);
    if (empty($letzt['ts'])) { return -1; }
    return (int) floor(max(0, time() - (int) $letzt['ts']) / 3600);
}

/* ==================================================================
 * C5 - Einsatzstatistik, aus Daten, die ohnehin anfallen
 *
 * mo_events_check() erkennt den Uebergang von "maeht" nach "parkt / laedt /
 * sucht Ladestation" bereits und kennt die Laufzeit des Einsatzes. Es
 * braucht also keinen einzigen zusaetzlichen Netzabruf.
 *
 * Ein Tageswert ist KEIN Momentanwert: der Umlauf um Mitternacht und der
 * Wochenwechsel stehen hier ausgeschrieben. Die Woche ist die ISO-Woche
 * ('oW') - 'YW' laege in der Neujahrswoche daneben.
 * ================================================================== */
function mo_stat_datei() { return mo_paths()['datadir'] . '/statistik.json'; }

function mo_stat_teil($d)
{
    $d = (is_array($d) ? $d : array()) + array('tag' => '', 'woche' => '', 'eins_heute' => 0, 'min_heute' => 0,
                'eins_woche' => 0, 'min_woche' => 0, 'tage' => array());
    // Umlauf beim LESEN, nicht nur beim Schreiben: sonst zeigte die
    // Oberflaeche am Morgen noch die Zahlen von gestern.
    if (!is_array($d['tage'])) { $d['tage'] = array(); }
    // bis 1.1.45 ohne 'tage': der zuletzt gezaehlte Tag bringt seine Zahlen mit
    if ((int) $d['eins_heute'] > 0 && is_string($d['tag']) && preg_match('/^\d{8}\z/', $d['tag']) && !isset($d['tage'][$d['tag']])) { $d['tage'][$d['tag']] = array('eins' => (int) $d['eins_heute'], 'min' => (int) $d['min_heute']); }
    if ($d['tag'] !== date('Ymd'))   { $d['eins_heute'] = 0; $d['min_heute'] = 0; }
    if ($d['woche'] !== date('oW'))  { $d['eins_woche'] = 0; $d['min_woche'] = 0; }
    return $d;
}

/**
 * Ohne $dev: alle Maeher zusammen. Mit $dev: dieser Maeher ('je', nach Adresse). Sind keine Einsaetze eines anderen
 * vermerkt, gilt bei einem einzelnen Maeher die Summe - sie traegt auch, was vor 1.1.46 gezaehlt wurde.
 */
function mo_stat_lesen($dev = null)
{
    $d = mo_json_lesen(mo_stat_datei());
    $je = isset($d['je']) && is_array($d['je']) ? $d['je'] : array();
    $m = $dev === null ? array() : mo_mowers();
    if (isset($m[$dev]) && (count($m) > 1 || array_diff_key($je, array($m[$dev]['ip'] => 1)))) {
        return mo_stat_teil(isset($je[$m[$dev]['ip']]) ? $je[$m[$dev]['ip']] : null);
    }
    unset($d['je']);
    return mo_stat_teil($d);
}

/** Einen abgeschlossenen Einsatz aufnehmen: in die Summe und beim Maeher. */
function mo_stat_einsatz($minuten, $dev = 1)
{
    $cfg = mo_config();
    if (empty($cfg['stat_ein'])) { return; }
    $mw = mo_mowers();
    foreach ($mw as $n => $x) {     // dieselbe Adresse unter zwei Nummern zaehlt einmal
        if (isset($mw[$dev]) && $x['ip'] === $mw[$dev]['ip']) { if ((int) $n !== (int) $dev) { return; } break; }
    }
    $m = max(0, (int) $minuten);
    $dazu = function ($d) use ($m) {
        $d = mo_stat_teil($d);
        $heute = date('Ymd');
        $d['tag'] = $heute;
        $d['woche'] = date('oW');
        foreach (array('eins_heute' => 1, 'eins_woche' => 1, 'min_heute' => $m, 'min_woche' => $m) as $k => $p) { $d[$k] = (int) $d[$k] + $p; }
        $t = isset($d['tage'][$heute]) && is_array($d['tage'][$heute]) ? $d['tage'][$heute] + array('eins' => 0, 'min' => 0) : array('eins' => 0, 'min' => 0);
        $d['tage'][$heute] = array('eins' => (int) $t['eins'] + 1, 'min' => (int) $t['min'] + $m);
        ksort($d['tage']);
        $d['tage'] = array_slice($d['tage'], -14, null, true);
        return $d;
    };
    $d = mo_json_lesen(mo_stat_datei());
    $je = isset($d['je']) && is_array($d['je']) ? $d['je'] : array();
    unset($d['je']);
    if (isset($mw[$dev])) { $je[$mw[$dev]['ip']] = $dazu(isset($je[$mw[$dev]['ip']]) ? $je[$mw[$dev]['ip']] : null); }
    $ips = array_column($mw, 'ip');
    $alt = date('Ymd', time() - 14 * 86400);
    foreach ($je as $ip => $t) {     // ausgetragene Maeher fallen nach zwei Wochen heraus
        if (!in_array((string) $ip, $ips, true) && (!is_array($t) || !isset($t['tag']) || (string) $t['tag'] < $alt)) { unset($je[$ip]); }
    }
    mo_write_json(mo_stat_datei(), $dazu($d) + array('je' => $je));
}

/* ---------------- Verlauf und Zeitplan, nur im Arbeitsspeicher ---------------- */

define('MO_VERLAUF_TAKT', 300);
define('MO_VERLAUF_LUECKE', 900);
define('MO_VERLAUF_PUNKTE', 1500);

function mo_ram_datei($art, $ip) { return mo_paths()['tmp'] . '/' . $art . '_' . substr(sha1((string) $ip), 0, 12) . '.json'; }

/** Lage fuer die Zeitleiste; '' = der Maeher nennt gerade keinen bekannten Zustand. */
function mo_lage(array $st)
{
    if (empty($st['ok'])) { return 'weg'; }
    if (isset($st['fehler']) && (int) $st['fehler'] > 0) { return 'stoerung'; }
    $t = array(1 => 'steht', 2 => 'maeht', 3 => 'unterwegs', 4 => 'laedt', 5 => 'unterwegs', 6 => 'unterwegs',
               7 => 'stoerung', 8 => 'stoerung', 16 => 'steht', 17 => 'steht', 18 => 'steht');
    return isset($t[(int) $st['code']]) ? $t[(int) $st['code']] : '';
}

/** Punkte der letzten 24 Stunden: array(array(ts, lage, akku|null, temperatur|null), ...), aelteste zuerst. */
function mo_verlauf_lesen($ip, $jetzt = null)
{
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $d = mo_json_lesen(mo_ram_datei('verlauf', $ip));
    $zahl = function ($w) { return $w === null || is_int($w) || is_float($w); };
    return array_values(array_filter(isset($d['punkte']) && is_array($d['punkte']) ? $d['punkte'] : array(), function ($p) use ($jetzt, $zahl) {
        return is_array($p) && array_keys($p) === array(0, 1, 2, 3) && is_int($p[0]) && is_string($p[1]) && $zahl($p[2]) && $zahl($p[3])
            && $p[0] <= $jetzt && $p[0] > $jetzt - 86400 - MO_VERLAUF_LUECKE;
    }));
}

/** Alle fuenf Minuten und bei jedem Wechsel der Lage ein Punkt. */
function mo_verlauf_vermerken($dev, array $st, $jetzt = null)
{
    $m = mo_mower($dev);
    if ($m === null) { return false; }
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $p = mo_verlauf_lesen($m['ip'], $jetzt);
    $vor = $p ? $p[count($p) - 1] : null;
    $lage = mo_lage($st);
    if ($lage === '' && $vor !== null && $vor[1] !== 'weg') { $lage = $vor[1]; }
    if ($vor !== null && $vor[1] === $lage && $jetzt - $vor[0] < MO_VERLAUF_TAKT - 15) { return true; }
    $da = !empty($st['ok']);
    $p[] = array($jetzt, $lage, $da && $st['batterie'] >= 0 ? (int) $st['batterie'] : null, $da && $st['temperatur'] > -100 ? (float) $st['temperatur'] : null);
    mo_tmpdir();
    return mo_write_json(mo_ram_datei('verlauf', $m['ip']), array('punkte' => array_slice($p, -MO_VERLAUF_PUNKTE)));
}

/** Zusammenhaengende Strecken gleicher Lage: array(array(von, bis, lage), ...). Ohne Punkte bleibt eine Luecke. */
function mo_verlauf_strecken(array $punkte, $jetzt)
{
    $aus = array();
    foreach ($punkte as $i => $p) {
        $n = isset($punkte[$i + 1]) ? $punkte[$i + 1][0] : (int) $jetzt;
        $bis = $n - $p[0] <= MO_VERLAUF_LUECKE ? $n : $p[0] + MO_VERLAUF_TAKT;
        $l = count($aus) - 1;
        if ($l >= 0 && $aus[$l][1] === $p[0] && $aus[$l][2] === $p[1]) { $aus[$l][1] = $bis; } else { $aus[] = array($p[0], $bis, $p[1]); }
    }
    return $aus;
}

/** Datum und Uhrzeit des Moduls als Unixzeit; sein Feld 'unix' ist die Ortszeit, als waere sie UTC. */
function mo_modul_zeit($x)
{
    if (!is_array($x) || !isset($x['date'], $x['time']) || !is_string($x['date']) || !is_string($x['time'])) { return null; }
    if (preg_match('/^(\d{4})-(\d\d)-(\d\d)\z/', $x['date'], $d) !== 1) {
        if (preg_match('/^(\d\d)\.(\d\d)\.(\d{4}|\d\d)\z/', $x['date'], $e) !== 1) { return null; }
        $d = array('', strlen($e[3]) === 2 ? '20' . $e[3] : $e[3], $e[2], $e[1]);
    }
    if (preg_match('/^(\d\d):(\d\d)(?::(\d\d))?\z/', $x['time'], $z) !== 1 || !checkdate((int) $d[2], (int) $d[3], (int) $d[1])) { return null; }
    return mktime((int) $z[1], (int) $z[2], isset($z[3]) ? (int) $z[3] : 0, (int) $d[2], (int) $d[3], (int) $d[1]);
}

/** Die eingeschalteten Zeiten aus cmd=timer: array(array(von, bis, array(Wochentage 1-7)), ...) in Minuten; null = keine Aussage. */
function mo_zeitplan_aus($j)
{
    if (!is_array($j) || !isset($j['timer']) || !is_array($j['timer'])) { return null; }
    $min = function ($s) { return is_string($s) && preg_match('/^(\d\d):(\d\d)\z/', $s, $m) === 1 && $m[1] < 25 && $m[2] < 60 ? 60 * $m[1] + $m[2] : null; };
    $aus = array();
    $ein = 0;
    foreach ($j['timer'] as $t) {
        if (!is_array($t) || empty($t['enabled'])) { continue; }
        $ein++;
        if (!isset($t['start'], $t['end'], $t['weekdays']) || !is_array($t['weekdays'])) { continue; }
        $von = $min($t['start']);
        $bis = $min($t['end']);
        $tage = array();
        foreach (array('mo', 'tu', 'we', 'th', 'fr', 'sa', 'su') as $i => $k) { if (!empty($t['weekdays'][$k])) { $tage[] = $i + 1; } }
        if ($von === null || $bis === null) { continue; }
        $ein--;
        if ($tage && $von !== $bis) { $aus[] = array($von, $bis < $von ? $bis + 1440 : $bis, $tage); }
    }
    return $aus || $ein === 0 ? $aus : null;
}

/** Den Zeitplan des Maehers hoechstens einmal je Stunde lesen, nach einem Fehlschlag nach zehn Minuten wieder. */
function mo_zeitplan_pflegen($dev, array $st, $jetzt = null)
{
    $m = mo_mower($dev);
    if ($m === null || empty($st['ok'])) { return; }
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $d = mo_zeitplan_lesen($m['ip']);
    $alt = $jetzt - $d['versuch'];
    if ($alt >= 0 && $alt < ($d['grund'] === '' ? 3600 : 600) - 15) { return; }
    list($j, $grund) = mo_api_roh('timer', $dev);
    $z = $grund === '' ? mo_zeitplan_aus($j) : null;
    if ($z !== null) { $d = array('ts' => $jetzt, 'zeiten' => $z); }
    mo_tmpdir();
    mo_write_json(mo_ram_datei('zeitplan', $m['ip']), array('versuch' => $jetzt, 'grund' => $z !== null ? '' : ($grund !== '' ? $grund : 'feld_fehlt')) + $d);
}

function mo_zeitplan_lesen($ip)
{
    $d = mo_json_lesen(mo_ram_datei('zeitplan', $ip));
    foreach (array('versuch' => 0, 'ts' => 0, 'grund' => '') as $k => $w) { if (!isset($d[$k]) || gettype($d[$k]) !== gettype($w)) { $d[$k] = $w; } }
    $d['zeiten'] = $d['ts'] > 0 && isset($d['zeiten']) && is_array($d['zeiten']) ? array_values(array_filter($d['zeiten'], function ($z) {
        return is_array($z) && isset($z[0], $z[1], $z[2]) && is_int($z[0]) && is_int($z[1]) && is_array($z[2]);
    })) : null;
    return $d;
}

function mo_zeitplan_frisch(array $d)
{
    $alter = time() - $d['ts'];
    return $d['zeiten'] !== null && $alter >= 0 && $alter < 7800;
}

/** Der Wochenplan ab heute als Strecken: array(array(von, bis), ...), nach Beginn geordnet. */
function mo_zeitplan_strecken(array $zeiten, $jetzt, $tage = 7)
{
    $aus = array();
    list($j, $m, $t) = array_map('intval', explode('-', date('Y-n-j', $jetzt)));
    for ($i = -1; $i < $tage; $i++) {
        $w = (int) date('N', mktime(12, 0, 0, $m, $t + $i, $j));
        foreach ($zeiten as $z) {
            if (!in_array($w, $z[2], true)) { continue; }
            $aus[] = array(mktime(0, $z[0], 0, $m, $t + $i, $j), mktime(0, $z[1], 0, $m, $t + $i, $j));
        }
    }
    $ab = mktime(0, 0, 0, $m, $t, $j);
    $aus = array_values(array_filter($aus, function ($s) use ($ab) { return $s[1] > $ab; }));
    sort($aus);
    return $aus;
}

/** Voraussichtlicher Tag des Messerwechsels aus der Maehdauer der letzten zwei Wochen; null unter drei Maehtagen. */
function mo_messer_tag($dev, $rest_h, $jetzt = null)
{
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $tage = mo_stat_lesen($dev)['tage'];
    $von = null;
    $summe = 0;
    $mit = 0;
    for ($i = 14; $i >= 1; $i--) {
        $t = date('Ymd', mktime(12, 0, 0, (int) date('n', $jetzt), (int) date('j', $jetzt) - $i, (int) date('Y', $jetzt)));
        if (!isset($tage[$t]['min'])) { continue; }
        if ($von === null) { $von = $i; }
        $summe += (int) $tage[$t]['min'];
        $mit += (int) $tage[$t]['min'] > 0 ? 1 : 0;
    }
    if ($mit < 3 || $rest_h <= 0) { return null; }
    $in = $rest_h * 60 * $von / $summe;
    return $in > 730 ? null : $jetzt + (int) round($in * 86400);
}

/** Parameter eines Maehauftrags ab sofort; danach faehrt der Maeher heim und bleibt dort. */
function mo_auftrag_param($minuten) { return 'duration=' . (int) $minuten . '&after=1'; }

/** Pruefzeile: waechst der Verlauf jedes Maehers? array(1|0|2, Text). */
function mo_pruef_verlauf()
{
    $l = mo_mowers();
    if (!$l) { return array(2, mo_t('TEXT.PRUEF_MAEHER_KEINER')); }
    $a = mo_lauf_alter();
    if ($a < 0 || $a > 300) { return array(2, mo_t('TEXT.PRUEF_VERLAUF_WARTET')); }
    $ok = 1;
    $t = array();
    foreach ($l as $m) {
        $p = mo_verlauf_lesen($m['ip']);
        $alter = $p ? time() - $p[count($p) - 1][0] : null;
        if ($alter === null || $alter > MO_VERLAUF_LUECKE) { $ok = 0; }
        $t[] = mw_e($m['name']) . ': ' . ($alter === null ? mo_t('TEXT.PRUEF_VERLAUF_LEER') : sprintf(mo_t('TEXT.PRUEF_VERLAUF'), count($p), intdiv($alter, 60)));
    }
    return array($ok, implode('; ', $t));
}

/** Pruefzeile: ist der Zeitplan jedes Maehers gelesen? Ein Modul ohne Antwort darauf ist kein Fehler des Plugins. */
function mo_pruef_zeitplan()
{
    $l = mo_mowers();
    if (!$l) { return array(2, mo_t('TEXT.PRUEF_MAEHER_KEINER')); }
    $a = mo_lauf_alter();
    if ($a < 0 || $a > 300) { return array(2, mo_t('TEXT.PRUEF_VERLAUF_WARTET')); }
    $ok = 1;
    $t = array();
    foreach ($l as $m) {
        $d = mo_zeitplan_lesen($m['ip']);
        $da = mo_zeitplan_frisch($d);
        if (!$da) { $ok = 2; }
        $grund = $d['grund'] !== '' ? mw_e($d['grund']) : mo_t('BILD.KEINE_VERBINDUNG');
        $t[] = mw_e($m['name']) . ': ' . ($da ? sprintf(mo_t('TEXT.PRUEF_ZEITPLAN'), count($d['zeiten']), intdiv(time() - $d['ts'], 60))
            : ($d['zeiten'] === null ? sprintf(mo_t('TEXT.PRUEF_ZEITPLAN_OHNE'), $grund) : sprintf(mo_t('TEXT.PRUEF_ZEITPLAN_ALT'), date('d.m.Y H:i', $d['ts']), $grund)));
    }
    return array($ok, implode('; ', $t));
}

/**
 * Die Werte, die zu jedem Maeher zusaetzlich hinausgehen.
 *
 * An EINER Stelle, weil sie ueber HTTP, ueber MQTT und in der Loxone-Vorlage
 * gebraucht werden. Genau dafuer gibt es mo_meldeflags() schon - dies ist
 * dieselbe Bauart fuer die neuen Werte.
 *
 * Die Statistikfelder entfallen, wenn der Haken aus ist. Die Vorlage darf
 * nur Felder anlegen, die auch geliefert werden.
 */
function mo_zusatzwerte($dev = 1)
{
    $cfg = mo_config();
    $lauf = mo_lauf_lesen();
    $out = array(
        'ts'          => (int) $lauf['ts'],
        'zaehler'     => (int) $lauf['zaehler'],
        'fehleralter' => mo_fehler_alter_h($dev),
    );
    /* Gruppe 2 / MQTT (1.1.24, Entwurf rb E4): ohne den Haken "Einsaetze und Maehdauer mitzaehlen" gehen die vier
     * Werte als -1 hinaus (HTTP und MQTT) - bis 1.1.23 gar nicht, und in Loxone stand der letzte Wert. */
    $mo_stat = !empty($cfg['stat_ein']);
    $s = $mo_stat ? mo_stat_lesen($dev) : array();
    $out['einsheute'] = $mo_stat ? (int) $s['eins_heute'] : -1;
    $out['minheute']  = $mo_stat ? (int) $s['min_heute'] : -1;
    $out['einswoche'] = $mo_stat ? (int) $s['eins_woche'] : -1;
    $out['minwoche']  = $mo_stat ? (int) $s['min_woche'] : -1;
    return $out;
}

/* ---------------- Ansage (TTS) ----------------
 *
 * Nr. 36 b, Stufe 2 (1.1.18): gesprochen, geprueft und gezeichnet wird ueber die gemeinsame
 * Sprachausgabe (sprachausgabe.php, Abschrift 1.1.1): ansage_sprechen() fuer alle Ausgabearten
 * (Loxone Music Server, MusicServer4Home, eigene Vorlage, Alexa-NG, Google-Lautsprecher ueber
 * Chromecast 4 Lox NG), ansage_formular_html()/_lesen() im Reiter Einstellungen,
 * ansage_testansage() hinter dem Knopf im Reiter Test, ansage_pruefzeile() fuer die Zeile dort.
 * Bis 1.1.17 (Stufe 1) fuehrte die Linie eigene Zweige (mo_ng_rufen/_bewerten/_sprechen/_pruef,
 * mo_tts_url, eigener Ruf an den Music Server, eigene Wertpruefung); sie sind entfallen.
 *
 * Ab Werk unveraendert: Ausgabeart Music Server ohne IP; gesprochen wird nur mit dem Haken
 * "Audioausgabe aktiv" (notify.audio, ab Werk aus); ohne 'aus' - der Haken ist der Schalter.
 * Seit 1.1.25 (Nachtwelle N2, Modul 1.2.0) dazu Sonos4Lox und SonoX. Neu und gewollt: Adresse und
 * Vorlage muessen im Heimnetz liegen (Speichern, Zurueckspielen und vor jedem Senden); 10 s
 * Zeitgrenze wie in allen Linien (bis 1.1.17 beim Music Server 5 s); ins Protokoll nur die
 * Kurzform ansage_kurz() - nie Text, Token oder die Adresse des Music Servers.
 */

/** Der Webport dieses LoxBerry aus der general.json (Webserver.Port oder WEBSERVER.Port), sonst 80. */
function mo_webport()
{
    $p = mo_paths();
    return ansage_webport($p['lbhome'] !== '' ? $p['lbhome'] . '/config/system/general.json' : '');
}

/** Die Ausgabearten dieser Linie - die sechs von 1.1.17 und seit 1.1.25 (Nachtwelle N2, Pflegewelle 22) Sonos4Lox
 *  und, ab Modul 1.1.4, SonoX (ungemessen, kein Sonos im Haus; das Modul prueft Installation und Zone bzw. Raum).
 *  Weitere Ausgabeziele (Tabelle, 'ziele') seit 1.1.25 mit Stamm 1.2.1 - mo_mit_zielen() unten; ohne Tabelle wie 1.1.4.
 *  Die Fassungspruefung schuetzt vor einer zuerst geladenen aelteren Abschrift (Modul 1.1.4, Kopf "Wer 'sonox'
 *  anbietet"); in dieser Linie laedt nur mower_lib.php das Modul. */
function mo_ansage_modi()
{
    $m = array('aus', 'musicserver', 'ms4h', 'audioserver', 'custom', 'alexang', 'cc4lox', 'sonos4lox');
    if (version_compare(ANSAGE_FASSUNG, '1.1.4', '>=')) { $m[] = 'sonox'; }
    return $m;
}

/** Welle Mehrfach-Ziele (Sprachmodul 1.2.1): bietet diese Linie die Tabelle der weiteren Ausgabeziele an? Nur, wenn die
 *  geladene Abschrift sie kann - laden zwei Abschriften im selben Prozess, gilt die zuerst geladene. */
function mo_mit_zielen() {
    return version_compare(ANSAGE_FASSUNG, '1.2.0', '>=') && function_exists('ansage_ziele_html')
        && function_exists('ansage_ziele_pruefen') && function_exists('ansage_testknoepfe_html');
}

/** Welle Mehrfach-Ziele (1.1.25), X-2: die Felder der Tabelle aus dem POST (name[N], N = 2..9) fuer die Einmalmeldung -
 *  mw_eingaben_sammeln() liest nur flache Felder und die Maeherzeilen. Nur, wenn die geladene Abschrift die Tabelle kann. */
function mo_ziele_x2_werte(array $post)
{
    $w = array();
    if (!mo_mit_zielen()) { return $w; }
    foreach (array('tts_ziel_art', 'tts_ziel_wo', 'tts_ziel_laut', 'tts_ziel_sprache', 'tts_ziel_ein', 'tts_ziel_loeschen') as $n) {
        if (!isset($post[$n]) || !is_array($post[$n])) { continue; }
        foreach ($post[$n] as $i => $v) {
            if (is_string($v) && preg_match('/^[2-9]\z/', (string) $i)) { $w[$n . '[' . $i . ']'] = substr($v, 0, 600); }
        }
    }
    return $w;
}

/** Welle Mehrfach-Ziele (1.1.25), X-2: aus den Eingaben der Einmalmeldung (Schluessel name[N]) wieder das POST der Tabelle
 *  (ziele_post); null, wenn die Tabelle nicht darin steht (die gespeicherten Ziele bleiben sichtbar). */
function mo_ziele_x2_post(array $werte)
{
    $p = array();
    foreach ($werte as $k => $v) {
        if (is_string($v) && preg_match('/^(tts_ziel_[a-z]+)\[([2-9])\]\z/', (string) $k, $m)) { $p[$m[1]][(int) $m[2]] = $v; }
    }
    return isset($p['tts_ziel_art']) ? $p : null;
}

/* 1.1.35: mo_sicherung_spaet() entfaellt. Was sie tat, tut das gemeinsame Sicherungsmodul: die Liste der weiteren
 * Ziele (tts.ziele) behaelt ihren geltenden Wert, wenn sie in der Sicherung fehlt ('fehlt' => 'behalten' in
 * mo_sicherung_beschreibung()), und der Vermerk ansage_token_herkunft kommt nie aus einer Datei ('nie_aus_datei'). */

/** Optionen fuer Formular-Baustein und Formular-Lesen: die Ausgabearten und die POST-Namen der
 *  Loeschhaken, wie sie bis 1.1.17 hiessen (tts_alexa_loeschen, tts_google_loeschen). */
function mo_ansage_opt()
{
    return array('modi' => mo_ansage_modi(),
                 'namen' => array('alexa_token_loeschen' => 'tts_alexa_loeschen',
                                  'google_token_loeschen' => 'tts_google_loeschen'));
}

/**
 * Kontext der gemeinsamen Sprachausgabe: Webport, Kopfzeile, Ordner fuer ansage_regeln.json und
 * <art>_letzte.json (der Datenordner), Texte
 * aus [ANSAGE]. Den Satz zur Kennung TTS_EINTRAG bringt das Modul seit 1.1.2 selbst mit; die
 * eigene Umlenkung (TEXT.SICH_TTS_EINTRAG) ist seit 1.1.20 gestrichen. 'werk': die Werksart
 * dieser Linie ist der Music Server (mo_config()) - ohne den Eintrag sagte die Seite "Ab Werk aus".
 */
/* ---------------- Sprachansagen: Regeln aus dem Stamm (1.1.27, Welle S2, Stamm sprachausgabe.php 1.3.2) ----------------
 *
 * Nachtruhe, Sperre und Schalter "Ansagen aus" stehen im Stamm. Ab Werk EIN: ansage_werk_block() in den Vorgaben, also nur fuer einen
 * nie gespeicherten Block; ein gespeicherter bleibt, auch 'aus'. Ein Minutenlauf und ein Dienst sprechen nie selbst: Sie legen den Anlass
 * in <Daten>/ansage_warte.json, ein abgekoppelter Sender (php -r, eigene Sperre) spricht und wartet auf die Lautsprecher.
 */

/** So alt darf ein wartender Anlass werden (nach einem Update oder Hang wird nichts Aufgestautes angesagt). */
if (!defined('MO_ANSAGE_HOECHSTALTER')) { define('MO_ANSAGE_HOECHSTALTER', 600); }

/** Die Regeln: gespeichert und gueltig, sonst aus einer alten Einstellung dieser Linie, sonst die Vorgabe (mit Nachtruhe). */
function mo_ansage_regeln($cfg = null)
{
    if ($cfg === null) { $cfg = mo_config(); }
    $g = '';
    if (isset($cfg['ansage_regeln'])) {
        $r = ansage_regeln_wert($cfg['ansage_regeln'], $g);
        return $r === null ? ansage_regeln_vorgaben() : $r;
    }
    $r = ansage_regeln_vorgaben();
    $p = ansage_regeln_wert($r, $g);
    return $p === null ? ansage_regeln_vorgaben() : $p;
}

/** Die Warteliste unter einer Dateisperre aendern: $fn(Liste) -> array(neue Liste, Ergebnis). */
function mo_ansage_warte($fn)
{
    $d = mo_paths()['datadir'];
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    $h = meld_auf($d . '/ansage_warte.json');
    if ($h === null) { return null; }
    $alt = json_decode((string) stream_get_contents($h), true);
    list($neu, $erg) = call_user_func($fn, is_array($alt) ? $alt : array());
    meld_fuellen($h, $neu);
    fclose($h);
    return $erg;
}

/**
 * Anlaesse hinlegen und den Sender starten; wartet auf nichts. $l: Eintraege fuer ansage_regel_sprechen() (schluessel, text, dringend,
 * sperre_min, nur_nach). Die Schale schliesst vor dem exec jede Deskriptor-Nummer ueber 2, sonst erbte der Sender die Sperren des Rufers.
 */
function mo_ansage_legen(array $l, $jetzt = null)
{
    if (!$l) { return 'nichts'; }
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    mo_ansage_warte(function ($alt) use ($l, $jetzt) {
        foreach ($l as $e) { $alt[] = $e + array('zeit' => $jetzt); }
        return array(array_slice($alt, -50), null);
    });
    $php = (defined('PHP_BINARY') && PHP_BINARY !== '' && is_executable(PHP_BINARY) && stripos(basename(PHP_BINARY), 'php') === 0 && stripos(basename(PHP_BINARY), 'fpm') === false) ? PHP_BINARY : 'php';
    $befehl = 'for f in /proc/$$/fd/*; do n=${f##*/}; [ "$n" -gt 2 ] 2>/dev/null && eval "exec $n>&-"; done; '
            . 'exec ' . escapeshellarg($php) . ' -r ' . escapeshellarg('chdir(dirname($argv[1])); $_SERVER["SCRIPT_FILENAME"] = $_SERVER["PHP_SELF"] = $argv[1]; require $argv[1]; mo_ansage_senden();') . ' -- ' . escapeshellarg(__FILE__);
    $aus = array();
    $rc = 1;
    @exec('bash -c ' . escapeshellarg($befehl) . ' </dev/null >/dev/null 2>&1 &', $aus, $rc);
    return $rc === 0 ? 'gestartet' : 'kein_start';
}

/** Das Sprechtoken aus Alexa-NG und Chromecast4lox uebernehmen (Stamm 1.3.1). Schreibt NUR bei einer Aenderung, nennt nie das Token. */
function mo_ansage_token_pflegen($cfg = null)
{
    if ($cfg === null) { $cfg = mo_config(); }
    if (mo_tts($cfg)['mode'] === 'aus') { return false; }     // ein ungueltiger Block bleibt, wie er gespeichert ist
    list($neu, $her2, $g) = ansage_token_abgleich(mo_tts($cfg), isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array(), mo_ansage_k());
    if (!$g) { return false; }
    $cfg = mo_config();
    $cfg['tts'] = $neu;
    $cfg['ansage_token_herkunft'] = $her2;
    if (!mo_config_speichern($cfg)) { return false; }
    mo_log('Ansage: Sprechtoken uebernommen (' . implode(', ', $g) . ').');
    return true;
}

/** Der Block fuer Testansage und Pruefzeile: uebernommene Token aufgeloest. Nur im Speicher. */
function mo_ansage_vor_ort($cfg = null)
{
    if ($cfg === null) { $cfg = mo_config(); }
    return ansage_tafel_einreihen(ansage_token_fuer_lauf(mo_tts($cfg), isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array(), mo_ansage_k()), mo_ansage_regeln($cfg), mo_ansage_k(), true);     // Stamm 1.4.0: die Tafel, wenn sie bereitsteht
}

/** Der Block fuer die Pruefzeile: nur die eingerichteten Ziele; ist keines eingerichtet, sagt die Zeile "aus" statt eines Kreuzes. */
function mo_ansage_pruefblock($cfg = null)
{
    if ($cfg === null) { $cfg = mo_config(); }
    $t = mo_tts($cfg);
    if ($t['mode'] === 'aus') { return $t; }
    list($b) = ansage_ziele_bereit(mo_ansage_vor_ort($cfg), mo_ansage_k());
    if ($b === null) { $t['mode'] = 'aus'; return $t; }
    return $b;
}

/** Die Lage im Reiter Test: Ziele, Nachtruhe, Schalter. Nur im geoeffneten Reiter (der Schalter fragt den Broker). */
function mo_ansage_lage_html($cfg = null)
{
    if ($cfg === null) { $cfg = mo_config(); }
    $k = mo_ansage_k();
    $o = array();
    foreach (ansage_regel_lage(mo_tts($cfg), mo_ansage_regeln($cfg), $k, true) as $z) {
        $o[] = '<div class="sm-hilfe">' . htmlspecialchars((string) $z[1], ENT_QUOTES, 'UTF-8') . '</div>';
    }
    return implode("\n", $o) . "\n";
}

/** Die Felder der Regeln fuer die Einmalmeldung (X-2). */
function mo_ansage_regel_felder(array $anlaesse = array())
{
    return ansage_regeln_x2_felder($anlaesse);
}

/**
 * Im Vorgang sprechen, wo der Rufer das Ergebnis braucht (Antwort an Loxone, Befehl): Regeln aus dem Stamm mit "dringend, ohne Sperre" - es zaehlt nur der Schalter.
 * Schalter gesetzt: stand -1, Kennung SCHALTER. Nichts bereit oder Original-Audioserver: wie bisher ansage_sprechen(), damit die Antwort sagt, was fehlt.
 */
function mo_ansage_direkt($text, array $e = array(), $tts = null)
{
    $conf = mo_config();
    $k = mo_ansage_k();
    $t = $tts === null ? mo_tts($conf) : $tts;
    $a = ansage_regel_sprechen(array($e + array('schluessel' => 'direkt', 'text' => (string) $text, 'dringend' => true, 'sperre_min' => 0)), $t, mo_ansage_regeln($conf), $k);
    if ($a['r'] !== null) { return $a['r']; }
    if ($a['regel'] === 'SCHALTER') {
        return array('stand' => -1, 'kennung' => 'SCHALTER', 'art' => isset($t['mode']) ? (string) $t['mode'] : '-', 'http' => 0, 'zeile' => '', 'zeichen' => 0);
    }
    return ansage_sprechen((string) $text, $t, $k);
}

/**
 * Der Sender: eigene Sperre, nimmt die Warteliste und spricht nach den Regeln. "aus" und "kein Ziel eingerichtet" hinterlassen keine Zeile;
 * ein gescheitertes Ziel genau eine je Aenderung (ab Werk EIN darf kein Protokoll vollaufen). Text und Token stehen nie im Protokoll.
 */
function mo_ansage_senden($jetzt = null, $noch = 20)
{
    $d = mo_paths()['datadir'];
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    $fh = @fopen(meld_ort($d . '/ansage_senden.lock'), 'c');
    if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) { return 'laeuft'; }
    $erg = 'nichts';
    $l = mo_ansage_warte(function ($alt) { return array(array(), $alt); });
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $frisch = array();
    foreach (is_array($l) ? $l : array() as $e) {
        if (is_array($e) && isset($e['zeit']) && $jetzt - (int) $e['zeit'] <= MO_ANSAGE_HOECHSTALTER) { $frisch[] = $e; }
    }
    $frisch = meld_ueberholt($frisch);
    if ($frisch) {
        $conf = mo_config();
        mo_ansage_token_pflegen($conf);
        $conf = mo_config();
        mo_meld_senden($frisch, $conf);     // 1.1.41: dieselben Anlaesse an SignalBot (eigene Haken)
        $frisch = mo_meld_nur_ansage($frisch, $conf);     // die Ansage nur mit ihrem eigenen Haken
        $a = ansage_regel_sprechen($frisch, mo_tts($conf), mo_ansage_regeln($conf), mo_ansage_k());
        $erg = $a['regel'] !== '' ? $a['regel'] : 'gesprochen';
        if ($a['r'] !== null) {
            $merk = $d . '/ansage_lage.txt';
            $lage = $a['r']['stand'] === 1 ? 'gesprochen' : ansage_kurz($a['r']);
            if ($a['r']['stand'] === 1 || (string) @file_get_contents($merk) !== $lage) { mo_log('Ansage: ' . ansage_regel_kurz($a)); }
            @file_put_contents($merk, $lage);
        } elseif (!in_array($a['regel'], array('AUS', 'KEIN_ZIEL', 'KEIN_TEXT'), true)) {     // KEIN_TEXT: alles war nur fuer SignalBot
            mo_log('Ansage entfaellt: ' . ansage_regel_kurz($a));
        }
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    // was waehrend des Sendens dazukam, traf auf die Sperre
    if ($noch > 0 && mo_ansage_warte(function ($alt) { return array($alt, count($alt)); })) { mo_ansage_senden($jetzt, $noch - 1); }
    return $erg;
}

function mo_ansage_k()
{
    $d = mo_paths()['datadir'];
    return array(
        'port'   => mo_webport(),
        'kopf'   => array('User-Agent: LoxBerry Robonect'),
        'ordner' => @is_dir($d) ? $d : mo_tmpdir(),
        't'      => function ($s) { return mo_t($s); },
        'werk'   => 'musicserver',
    );
}

/** Der Block tts der geltenden Konfiguration (vervollstaendigt, ab Werk musicserver); ein ungueltiger gilt als aus, seine gueltigen Eintraege bleiben. */
function mo_tts($cfg = null)
{
    if ($cfg === null) { $cfg = mo_config(); }
    list($t) = ansage_unbekannte_verwerfen(isset($cfg['tts']) && is_array($cfg['tts']) ? $cfg['tts'] : array());
    $t += array('mode' => 'musicserver');
    return ansage_block_oder_aus($t, mo_ansage_modi());
}

/**
 * Die Zeile "Sprachausgabe" im Reiter Test: array(Stand 1/0/2, HTML). Alexa-NG und Chromecast 4 Lox
 * NG werden nur bei geoeffnetem Reiter Test gefragt (selftest=1, spricht nicht); der Music Server
 * nie (eine Probe spraeche). Ist "Audioausgabe aktiv" aus, ist die Zeile ein Strich - aus ist eine
 * Entscheidung, kein Fehler.
 */
function mo_pruef_ansage(array $cfg, $offen)
{
    list($st, $html) = ansage_pruefzeile(mo_ansage_pruefblock($cfg), (bool) $offen, mo_ansage_k());
    if (empty($cfg['notify']['audio'])) {
        return array(2, mw_e(mo_t('TEXT.PRUEF_ANSAGE_AUS')) . ' ' . $html);
    }
    return array($st === 1 ? 1 : ($st === 0 ? 0 : 2), $html);
}

function mo_ann_active($dev = 1) {
    return mo_datei_frisch(mo_paths()['tmp'] . '/ann_' . (int) $dev, 600) ? 1 : 0;
}
function mo_ptest_active() {
    return mo_datei_frisch(mo_paths()['tmp'] . '/ptest', 300) ? 1 : 0;
}

/**
 * Die vier Meldeflags an EINER Stelle: ann, audio, push, ptest.
 *
 * Sie standen bisher nur in der HTTP-Antwort - ausgerechnet dort, wo sie
 * das Programm im Miniserver auch ohne MQTT abholen konnte. Wer auf MQTT
 * umstellte, verlor sie ersatzlos: kein Meldefenster, keine Freigaben und
 * vor allem kein PTEST, also keine Moeglichkeit mehr, den Push-Weg zu
 * pruefen, ohne auf ein echtes Ereignis zu warten.
 *
 * Seit 1.0.12 liefert diese Funktion die Werte fuer beide Wege. Sie koennen
 * damit nicht mehr auseinanderlaufen - genau das war der Grund, sie
 * herauszuziehen statt die Rechnung ein zweites Mal hinzuschreiben.
 */
function mo_meldeflags($dev = 1)
{
    $cfg = mo_config();
    return array(
        'ann'   => mo_ann_active($dev),
        'audio' => empty($cfg['notify']['audio']) ? 0 : 1,
        'push'  => empty($cfg['notify']['push']) ? 0 : 1,
        'ptest' => mo_ptest_active(),
    );
}

/**
 * Was je Maeher schon gemeldet ist: fehler (zuletzt gemessener Code 7 oder 8, sonst 0), gesagt (derselbe Code, solange die
 * Meldung eingeschaltet ist), seit (Beginn dieser Stoerung), akku und messer (Tag der Meldung), still (Anlaesse, die noch auf
 * keinem Weg hinausgingen). Diese gelten, wenn der Haken unter "Meldungen" oder der von SignalBot gesetzt ist; lox: dasselbe fuer
 * Loxone (ann_<n>), nur mit dem Haken unter "Meldungen".
 * Im Datenordner, damit es Neustart und Update uebersteht. Ohne die Datei gelten die Merker der Vorfassung aus dem Zwischenordner.
 */
function mo_gemeldet_datei($n) { return mo_paths()['datadir'] . '/gemeldet_' . (int) $n . '.json'; }

function mo_gemeldet_lesen($n)
{
    $n = (int) $n;
    $d = json_decode(meld_merker_lesen(mo_gemeldet_datei($n)), true);
    if (!$d || !is_array($d)) {
        $ev = mo_json_lesen(mo_tmpdir() . '/ev_' . $n . '.json');
        $d = array('fehler' => isset($ev['code']) ? $ev['code'] : 0);
        if (empty(mo_config()['notify']['fehler'])) { $d['gesagt'] = 0; }
        foreach (array('akku', 'messer') as $k) {
            $d[$k] = is_file(mo_tmpdir() . '/' . $k . '_' . $n . '_' . date('Ymd')) ? date('Ymd') : '';
        }
    }
    $fehler = isset($d['fehler']) && in_array((int) $d['fehler'], array(7, 8), true) ? (int) $d['fehler'] : 0;
    $gesagt = isset($d['gesagt']) ? (int) $d['gesagt'] : $fehler;
    $tag = function ($k, $q) { return isset($q[$k]) && is_string($q[$k]) ? $q[$k] : ''; };
    $lox = isset($d['lox']) && is_array($d['lox']) ? $d['lox'] : array('fehler' => $gesagt) + $d;     // bis 1.1.45 gab es nur diesen Weg
    return array('fehler' => $fehler, 'gesagt' => $gesagt, 'seit' => isset($d['seit']) ? (int) $d['seit'] : 0,
                 'still' => isset($d['still']) && is_array($d['still']) ? array_values(array_filter($d['still'], 'is_string')) : array(),
                 'akku' => $tag('akku', $d), 'messer' => $tag('messer', $d),
                 'lox' => array('fehler' => isset($lox['fehler']) ? (int) $lox['fehler'] : 0, 'akku' => $tag('akku', $lox), 'messer' => $tag('messer', $lox)));
}

/** Schreibt nur bei einer Aenderung; danach sind die Merker der Vorfassung weg. */
function mo_gemeldet_schreiben($n, array $neu, array $alt)
{
    $n = (int) $n;
    $f = mo_gemeldet_datei($n);
    if ($neu === $alt && is_file($f)) { return; }
    if (meld_merker_schreiben($f, (string) json_encode($neu)) !== 'daten') {
        mo_log_if_changed('gemeldet_' . $n, 'Merker der Meldungen nicht geschrieben: Rechte und Platz im Datenordner pruefen.');
        return;
    }
    foreach (array_merge(glob(mo_tmpdir() . '/akku_' . $n . '_*') ?: array(), glob(mo_tmpdir() . '/messer_' . $n . '_*') ?: array()) as $g) { @unlink($g); }
}

/** Cron: Ereignisse erkennen und melden. */
function mo_events_check() {
    $cfg = mo_config();
    foreach (mo_mowers() as $n => $mw) {
        $st = mo_state($n);
        if (!mo_noch_da($n, $mw)) { continue; }
        $f = mo_tmpdir() . '/ev_' . $n . '.json';
        $prev = is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: array()) : array();
        $pcode = isset($prev['code']) ? (int) $prev['code'] : -99;
        $maeh_start = isset($prev['maeh_start']) ? (int) $prev['maeh_start'] : 0;
        $maeh_ts = isset($prev['maeh_ts']) ? (int) $prev['maeh_ts'] : 0;
        $gewollt = function ($a) use ($cfg) { return !empty($cfg['notify'][$a]) || meld_anlass_an(mo_meld_block($cfg), $a); };
        $gem_alt = mo_gemeldet_lesen($n);
        $gem = $gem_alt;
        $gem['seit'] = min($gem['seit'], time());     // Uhr zurueckgestellt
        if ($st['code'] > 0) {
            $gem['fehler'] = in_array($st['code'], array(7, 8), true) ? $st['code'] : 0;
            // ausgeschaltet bleibt gemeldet, was gemeldet ist, solange dieselbe Stoerung anhaelt
            $gem['gesagt'] = $gewollt('fehler') || $gem_alt['gesagt'] === $gem['fehler'] ? $gem['fehler'] : 0;
            $gem['lox']['fehler'] = !empty($cfg['notify']['fehler']) || $gem_alt['lox']['fehler'] === $gem['fehler'] ? $gem['fehler'] : 0;
        }
        $meldungen = array();
        $mo_legen = array();
        /* $stand wie bei meld_nachholen(), $seit: Beginn der Stoerung. Merkt sich, was besteht und auf keinem Weg gemeldet wurde. Rueckgabe:
         * womit der Eintrag jetzt noch einmal zu legen ist, null = gar nicht. */
        $nachtrag = function ($a, $stand, $seit) use (&$gem, $gem_alt, $cfg, $n) {
            $will = mo_meld_will($a, $cfg);
            $war = in_array($a, $gem_alt['still'], true);
            $gem['still'] = array_values(array_diff($gem['still'], array($a)));
            $raus = strpos(meld_seither($a . '|' . $n, $seit, mo_paths()['datadir']), 'm') !== false
                || !empty($cfg['notify']['audio']) && ansage_gesprochen($a . '|' . $n, $seit, mo_tts(), mo_ansage_k());
            if ($stand > 0 && !$will && ($war || !$raus)) { $gem['still'][] = $a; }
            $offen = $stand === 1 && $will && $war;
            $weg = mo_meld_nachholen($a . '|' . $n, in_array($a, $gem['still'], true) ? 0 : ($offen ? 2 : $stand), time());
            return $offen ? array() : ($weg !== '' ? array('weg' => $weg) : null);
        };
        /* $neu: auf dem gemeinsamen Weg neu, $lox: fuer Loxone neu (etwa weil der Haken unter "Meldungen" erst jetzt gesetzt ist), $nach: aus $nachtrag. */
        $melden = function ($a, $satz, $neu, $lox, $nach) use (&$meldungen, &$mo_legen) {
            if ($neu) { $mo_legen[$a] = array('text' => $satz); } elseif ($nach !== null) { $mo_legen[$a] = array('text' => $satz) + $nach; }
            if (!$lox) { return; }
            $meldungen[$a] = $satz;
            if (!isset($mo_legen[$a])) { $mo_legen[$a] = array('text' => $satz, 'weg' => 'a'); }
            elseif (isset($mo_legen[$a]['weg']) && strpos($mo_legen[$a]['weg'], 'a') === false) { $mo_legen[$a]['weg'] .= 'a'; }
        };
        // Fehler (Statuswechsel nach 7 oder Schleifensignal verloren)
        $neu = $gem['fehler'] !== 0 && $gem['fehler'] !== $gem_alt['fehler'];
        $stoertext = 'Achtung: ' . $st['name'] . ' meldet '
                   . ($st['code'] === 8 ? 'Schleifensignal verloren' : 'einen Fehler')
                   . ($st['fehlertext'] !== '' ? ': ' . $st['fehlertext'] : '.');
        /* Ohne Antwort (-1) und ohne ermittelten Status (0) ist nicht bekannt, ob die Stoerung anhaelt: Dann bleibt es, wie es war. */
        $jetzt = $gem['gesagt'] !== 0 && $gem['gesagt'] !== $gem_alt['gesagt'];
        $lox = $gem['lox']['fehler'] !== 0 && $gem['lox']['fehler'] !== $gem_alt['lox']['fehler'];
        if ($jetzt) { $gem['seit'] = time(); }
        $nach = $st['code'] > 0 ? $nachtrag('fehler', $gem['gesagt'] === 0 ? 0 : ($jetzt ? 2 : 1), $gem['seit']) : null;
        $melden('fehler', $stoertext, $jetzt, $lox, $nach);
        if ($neu) {
            /* C6: der WECHSEL wird vermerkt, nicht jeder Durchlauf - sonst
             * stuenden bei einem Dauerfehler minuetlich neue Eintraege da.
             * Das geschieht unabhaengig vom Meldehaken: der Haken steuert,
             * ob jemand benachrichtigt wird, nicht ob es aufgeschrieben wird. */
            mo_fehler_vermerken($st['name'], $st['code'],
                $st['fehlertext'] !== '' ? $st['fehlertext']
                                         : ($st['code'] === 8 ? 'Schleifensignal verloren' : 'Fehler'), $mw['ip']);
        }
        /* Maehen beendet (von "maeht" zurueck in die Station).
         *
         * C5: die Dauer wird SELBST gemessen, nicht aus $st['dauer']
         * genommen: das Feld traegt die Dauer des AKTUELLEN Zustands (am Geraet
         * gemessen 28.12.2026), nach dem Ende also die des Parkens. Gemessen wird
         * zwischen dem ersten und dem letzten Durchlauf mit Code 2; war der Maeher
         * am Ende nicht zu erreichen, zaehlt die Luecke nicht mit. */
        /* A21 (05.09.2026, am Wortlaut gemessen): bis 1.1.3 verlangte der
         * Endezweig, dass der NAECHSTE gesehene Code 1, 3 oder 4 ist. Die
         * Statustabelle dieser Datei kennt aber auch 5 (sucht), 6 (Abschluss
         * der Bearbeitung), 8, 16, 17, 18 und -1 bei Verbindungsabriss. Geht
         * der Maeher den regulaeren Weg 2 -> 6 -> 3, ist beim ersten
         * Durchlauf $pcode = 2 und der Code 6 - kein Treffer; beim zweiten
         * ist $pcode = 6 - wieder keiner. Der Einsatz wurde dann NIE als
         * beendet erkannt: die Statistik zaehlte ihn nicht, die Meldung
         * "ist fertig" blieb aus, und $maeh_start blieb stehen, sodass auch
         * der naechste Einsatz keine neue Messung beginnen konnte.
         *
         * Richtig ist: beendet ist, was vorher gemaeht hat und jetzt nicht
         * mehr maeht - solange ueberhaupt gemessen wurde. Bei -1 (keine
         * Verbindung) wissen wir nichts und lassen die Uhr laufen. */
        if ($st['code'] === 2 && $maeh_start === 0) { $maeh_start = time(); }
        if ($st['code'] === 2 || ($st['code'] === 5 && $pcode === 2)) { $maeh_ts = time(); }
        /* Eine stehengebliebene Uhr wird verworfen, statt irgendwann eine
         * Laufzeit von Tagen in die Statistik zu schreiben. */
        if ($maeh_start > 0 && max($maeh_ts, $maeh_ts > 0 ? 0 : time()) - $maeh_start > 86400) { $maeh_start = 0; }
        if ($pcode === 2 && $st['code'] !== 2 && $st['code'] !== 5 && $st['code'] >= 0) {
            $ende = $maeh_ts > 0 && time() - $maeh_ts > 180 ? $maeh_ts : time();
            $min = ($maeh_start > 0) ? max(0, (int) round(($ende - $maeh_start) / 60)) : 0;
            /* 1.1.31 (MO-1): die Uhr geht immer zurueck (A21), "fertig" und der Einsatzzaehler nur beim regulaeren Ende:
             * 1 parkt, 3 sucht die Station, 4 laedt, 6 Abschluss, 17 schlaeft. Bis 1.1.30 hiess es bei 2 -> 7, 2 -> 8,
             * 2 -> 16 und 2 -> 0 zugleich "meldet einen Fehler" und "ist mit dem Maehen fertig", und der abgebrochene
             * Lauf zaehlte als Einsatz. Code 5 (sucht) ist kein Ende: der Merker bleibt auf 2, die Uhr laeuft, das
             * Ende zaehlt beim naechsten Code (2 -> 5 -> 3). */
            if (in_array($st['code'], array(1, 3, 4, 6, 17), true)) {
                mo_stat_einsatz($min, $n);
                if ($gewollt('fertig')) {
                    $melden('fertig', $st['name'] . ' ist mit dem Maehen fertig.' . ($min > 0 ? ' Laufzeit ' . $min . ' Minuten.' : ''),
                        true, !empty($cfg['notify']['fertig']), null);
                }
            }
            $maeh_start = 0;
        }
        // Akku schwach ausserhalb der Ladung und Messerwechsel faellig: hoechstens einmal am Tag. messer_warn -1 = unbekannt (1.1.24)
        $heute = date('Ymd');
        $taeglich = array(
            'akku' => array(($st['batterie'] > 0 || ($st['batterie'] === 0 && $st['code'] > 0)) && $st['batterie'] < 20 && !in_array($st['code'], array(4, 3), true),
                $st['name'] . ': Akku nur noch ' . (int) $st['batterie'] . ' Prozent.'),
            'messer' => array((int) $st['messer_warn'] === 1,
                $st['name'] . ': Messerwechsel faellig - seit dem letzten Wechsel sind '
                    . max(0, (int) $st['stunden'] - (int) $mw['blade_base']) . ' Betriebsstunden vergangen.'));
        foreach ($taeglich as $a => $t) {
            if (!$t[0] || !$gewollt($a)) { continue; }
            $jetzt = $gem[$a] !== $heute;
            $lox = !empty($cfg['notify'][$a]) && $gem['lox'][$a] !== $heute;
            $melden($a, $t[1], $jetzt, $lox, $nachtrag($a, $jetzt ? 2 : 1, strtotime(date('Y-m-d'))));
            $gem[$a] = $heute;
            if ($lox) { $gem['lox'][$a] = $heute; }
        }
        mo_gemeldet_schreiben($n, $gem, $gem_alt);
        /* A20 (05.09.2026, am Wortlaut gemessen): bis 1.1.3 wies jeder der
         * vier Zweige $meldung ZU, statt anzuhaengen - der spaetere gewann.
         * Traten Fehler und schwacher Akku im selben Durchlauf auf, ging die
         * Fehlermeldung verloren. Entscheidend: die Tagesmerker (akku,
         * messer) werden VOR der Zuweisung gesetzt, die unterdrueckte
         * Meldung wurde an diesem Tag also auch nicht wiederholt. */
        if ($meldungen) {
            $meldung = implode(' ', $meldungen);
            @touch(mo_tmpdir() . '/ann_' . $n);
            @file_put_contents(mo_tmpdir() . '/anntext_' . $n, $meldung);
            /* Robonect-k1 (1.1.18, wie Saugroboter-k1; Entscheidung Nr. 18): der Satz ist zugleich
             * der Ansagetext - ins Protokoll kommen nur die Anlaesse und seine Laenge. Der Satz
             * selbst steht weiter in anntext_<n> (Zwischenordner). */
            mo_log('Meldung: ' . implode(', ', array_keys($meldungen)) . ' (' . ansage_zeichen($meldung) . ' Zeichen)');
        }
        if ($mo_legen && (!empty($cfg['notify']['audio']) || mo_meld_aktiv($cfg))) {     /* 1.1.27: je Anlass ein Eintrag (Sperre, Nachtruhe aus dem Stamm), gesprochen in einem eigenen Vorgang; 1.1.41: auch fuer die Meldung an SignalBot */
            $l = array();
            foreach ($mo_legen as $mo_ma => $e) { $l[] = array('schluessel' => $mo_ma . '|' . $n, 'text' => ($l ? '' : 'Hallo! ') . $e['text']) + $e; }
            mo_ansage_token_pflegen($cfg);
            mo_ansage_legen($l);
        }
        /* A3 (06.09.2026, gemessen): bis 1.1.5 wurde hier auch der Fehlwert
         * -1 gespeichert. Vier Cron-Laeufe (parkt, maeht, Abriss, parkt):
         * statistik.json blieb LEER, maeh_start blieb stehen und ging in den
         * naechsten Einsatz; ohne den Abriss zaehlte derselbe Ablauf
         * richtig. Der Kommentar oben sagt "bei -1 wissen wir nichts und
         * lassen die Uhr laufen" - dann darf die -1 auch den zuletzt
         * GEMESSENEN Code nicht ueberschreiben. */
        mo_write_json($f, array('code' => (($st['code'] >= 0 && !($st['code'] === 5 && $pcode === 2)) ? $st['code'] : $pcode),
                                'ts' => time(), 'maeh_start' => $maeh_start, 'maeh_ts' => $maeh_ts));
    }
}

/* ==================================================================
 * Sprache (Pflicht: Deutsch und Englisch)
 *
 * Englisch ist die Rueckfallebene, nicht Deutsch: wer eine dritte Sprache
 * eingestellt hat, versteht eher Englisch. Deshalb muss language_en.ini
 * immer vollstaendig sein.
 * ================================================================== */

function mo_sprache()
{
    $sprache = 'de';
    if (class_exists('LBSystem', false) && method_exists('LBSystem', 'lblanguage')) {
        $sprache = LBSystem::lblanguage();
    } elseif (getenv('LBLANG')) {
        $sprache = getenv('LBLANG');
    }
    $sprache = strtolower(substr((string) $sprache, 0, 2));
    return in_array($sprache, array('de', 'en'), true) ? $sprache : 'en';
}

/**
 * Text zu einem Schluessel "ABSCHNITT.SCHLUESSEL".
 *
 * Ist der Schluessel unbekannt, wird er selbst zurueckgegeben - so faellt
 * beim Durchsehen sofort auf, was noch fehlt, statt dass die Seite leer
 * bleibt.
 */
function mo_t($schluessel)
{
    static $texte = null;
    if ($texte === null) {
        /* Installiert liegen die Dateien unter
         * <home>/templates/plugins/<ordner>/lang/. Wurzel und Ordner kommen
         * aus mo_paths() - ohne festen Standardort dahinter und ohne Pfad ab
         * der Laufwerkswurzel. Bis 1.1.12 folgte hier auf die Suche der
         * feste Pfad des Heimatverzeichnisses von loxberry, und ohne Wurzel
         * wurde /templates/plugins/html/lang ab / abgefragt (in WSL gemessen,
         * Pruefung-Robonect-1.1.12, Faelle W1, W2; Bauart zd_t(),
         * ZendureSolarFlow 0.9.26). Ohne Wurzel NUR die eigenen Dateien. */
        $p = mo_paths();
        $pfad = '';
        if ($p['lbhome'] !== '' && is_dir($p['lbhome'] . '/templates/plugins/' . $p['plugin'] . '/lang')) {
            $pfad = $p['lbhome'] . '/templates/plugins/' . $p['plugin'] . '/lang';
        }
        if ($pfad === '') {
            // Nicht installiert (Entwicklung): neben dem Plugin nachsehen.
            $pfad = dirname(dirname(dirname(__FILE__))) . '/templates/lang';
        }
        $texte = @parse_ini_file($pfad . '/language_' . mo_sprache() . '.ini',
                                 true, INI_SCANNER_RAW);
        if (!is_array($texte)) { $texte = array(); }
        $rueck = @parse_ini_file($pfad . '/language_en.ini', true, INI_SCANNER_RAW);
        if (is_array($rueck)) { $texte = array_replace_recursive($rueck, $texte); }
        // parse_ini_file mit INI_SCANNER_RAW liefert die Werte samt der
        // Anfuehrungszeichen zurueck, in die sie in der Datei stehen muessen.
        // Die gehoeren nicht in die Ausgabe.
        foreach ($texte as $ab => $paare) {
            if (!is_array($paare)) { continue; }
            foreach ($paare as $s => $w) {
                $texte[$ab][$s] = trim((string) $w, '"');
            }
        }
    }
    list($a, $s) = array_pad(explode('.', $schluessel, 2), 2, '');
    return isset($texte[$a][$s]) ? $texte[$a][$s] : $schluessel;
}

/* ==================================================================
 * D6: der Suchtext kommt aus EINER Funktion - auch fuer die ANZEIGE
 * ==================================================================
 *
 * Bis 1.0.13 bildete die Vorlage ihn als '\i' . $name . '=\i\v', und in
 * beiden Sprachdateien standen dieselben Texte noch einmal von Hand
 * ausgeschrieben - 34 Fundstellen. Wer die Tabelle im Reiter abtippte statt
 * die Vorlage zu importieren, bekam damit dieselbe Angabe aus zwei Quellen.
 *
 * Das fuehrende Semikolon ist die eigentliche Aenderung. Ohne es trifft
 * '\iMESSER=' in einer Zeile, die auch MESSERWARN= enthaelt, potenziell die
 * falsche Stelle. Heute geht es gut, weil das Gleichheitszeichen mitgesucht
 * wird - es geht so lange gut, bis jemand ein Feld anlegt, dessen Name
 * mitsamt '=' anderswo in der Zeile vorkommt. Die Antwortzeile beginnt mit
 * 'MOWER;', jedes Feld steht also hinter einem Semikolon.
 * ================================================================== */
function mo_check($feld) { return '\i;' . $feld . '=\i\v'; }

/* ---------------- Loxone-Vorlage (Hausstandard "Alles auf einmal anlegen") ---------------- */
/** name => array(analog, min, max, einheit, kommentar) */
/* D5 (26.08.2026): drei Felder senden -1 und waren als vorzeichenlos
 * angelegt. mo_state() setzt code und modus bei fehlender Verbindung auf -1,
 * und messer_rest bleibt -1, solange keine Betriebsstunden bekannt sind. Aus
 * min = 0 leitete die Vorlage Signed="false" und MinVal="0" ab - in der
 * Visualisierung stuende dann eine 0, und 0 heisst bei MESSER "Wechsel jetzt
 * faellig" statt "nicht bekannt". Eine stille Falschaussage.
 *
 * Wer ein Feld baut, das -1 als "nicht bekannt" sendet, setzt MinVal="-1".
 * NEUE Felder werden HINTEN angehaengt - bestehende Projekte finden sonst
 * nicht mehr, was sie suchen. */
/* ==================================================================
 * 1.1.7 (06.09.2026): Umlaute in den Feldbeschriftungen
 * ==================================================================
 *
 * Spalte 5 wandert als Comment in die Importvorlage; Loxone Config macht
 * daraus den ANZEIGENAMEN der Kachel. Bis 1.1.6 stand dort ASCII-Umschrift
 * ("1 = Maeher erreichbar"), und dieselben Texte erscheinen auch in der
 * Oberflaeche des Plugins - im Reiter MQTT und in der Feldtabelle.
 *
 * Elf Beschriftungen sind umgestellt: die neun, die
 * Werkzeuge/vorlagen_pruefen.py meldet, und zusaetzlich "maeht" und
 * "laedt". Die beiden kennt die Wortliste des Werkzeugs nicht - sie
 * stehenzulassen haette dieselbe Tabelle halb umgestellt zurueckgelassen.
 * Dazu vier Erklaerungen aus Spalte 6, die nur in der Oberflaeche
 * erscheinen.
 *
 * OHNE WIRKUNG AUF EINE LAUFENDE ANLAGE: ein geaenderter Comment ist beim
 * erneuten Import harmlos - Loxone Config legt ohnehin neu an, und der
 * Anzeigename haengt nicht am Suchtext. Die TITEL (MOWER_OK, MOWER_CODE, ...)
 * und die Suchtexte sind unveraendert; ein geaenderter Titel legte neue
 * Bausteine NEBEN die alten.
 *
 * 1.1.10 (07.09.2026, Entscheidung des Hausherrn): die Einheit heisst jetzt
 * '°C' statt 'GradC'. Sie geht an ZWEI Stellen hinaus - in den Comment
 * ("Temperatur am Mäher [°C]") und in das Attribut Unit
 * (Unit="&lt;v.1&gt; °C"), und dort steht sie in Loxone neben dem Wert.
 *
 * Vorher gemessen, damit hier nichts Neues erfunden wird: die massgebliche
 * Ausfuhr aus Loxone Config selbst (XML_Vorlagen_0.9.10,
 * VI_weissware_geraet1_verbrauch.xml) schreibt genau diese Form, in UTF-8
 * (das Gradzeichen als c2 b0), Deklaration encoding="utf-8", ohne BOM. Die
 * erzeugte Vorlage dieses Plugins ist ebenfalls UTF-8.
 *
 * Wie beim Comment gilt: ohne Wirkung auf eine laufende Anlage. Titel und
 * Suchtexte bleiben unangetastet, die Einheit ist eine Eigenschaft des
 * Bausteins und legt beim erneuten Import nichts NEBEN das Bestehende.
 * ================================================================== */
function mo_felder() {
    $cfg = mo_config();
    $f = array(
        /* Aufbau je Feld: analog, MinVal, MaxVal, Einheit,
         *                 KURZE Beschriftung (wird der Kachelname in Loxone),
         *                 lange Erklaerung (nur in der Oberflaeche, optional).
         * Die fuenfte Spalte wandert als Comment in die Importvorlage, und
         * Loxone Config macht daraus den Anzeigenamen - deshalb kurz. */
        'OK'         => array(0, 0, 1,    '',    '1 = Mäher erreichbar'),
        'CODE'       => array(1, -1, 99,  '',    'Statuszahl des Mähers',
                              'Robonect-Status, -1 = keine Verbindung'),
        'MODUS'      => array(1, -1, 99,  '',    'Betriebsmodus',
                              'Auto, Manuell, Zuhause, Auftrag; -1 = unbekannt'),
        'BATT'       => array(1, -1, 100, '%',   'Batterie in Prozent',
                              '-1 = nicht bekannt, der Mäher antwortet nicht'),
        /* Gruppe 2 / MQTT (1.1.24, Entwurf rb E2): MinVal -1 an MAEHT, LAEDT, STUNDEN, DAUER, MESSERWARN und
         * TIMER - die Vorlage wird dort Signed; -1 = nicht bekannt. */
        'MAEHT'      => array(0, -1, 1,   '',    '1 = mäht gerade', '-1 = nicht bekannt'),
        'LAEDT'      => array(0, -1, 1,   '',    '1 = lädt gerade', '-1 = nicht bekannt'),
        'FEHLER'     => array(1, 0, 10000,'',    'Fehlercode (0 = kein Fehler)'),
        'STUNDEN'    => array(1, -1, 100000,'h', 'Mähstunden gesamt', '-1 = nicht bekannt'),
        'DAUER'      => array(1, -1, 10000,'min','Dauer des aktuellen Zustands', 'mäht, lädt, parkt ...; beginnt bei jedem Wechsel neu; -1 = nicht bekannt'),
        'MESSER'     => array(1, -1, 10000,'h',  'Messer: Reststunden',
                              'bis zum Wechsel, -1 = nicht bekannt'),
        'MESSERWARN' => array(0, -1, 1,   '',    '1 = Messerwechsel fällig', '-1 = nicht bekannt'),
        'TEMP'       => array(1, -999, 80, '°C',  'Temperatur am Mäher',
                              '-999 = nicht bekannt; -1 wäre hier ein gültiger Messwert'),
        'FEUCHTE'    => array(1, -1, 100,  '%',  'Luftfeuchte am Mäher',
                              '-1 = nicht bekannt'),
        'WLAN'       => array(1, -999, 0, 'dBm', 'WLAN-Signalstärke',
                              '-999 = nicht bekannt; 0 wäre hier das beste Signal'),
        'TIMER'      => array(1, -1, 2,   '',    'Timer: 0 aus, 1 aktiv, 2 Standby',
                              'Standby = auf Automatik, wartet auf die nächste Mähzeit; -1 = nicht bekannt'),
        'ANN'        => array(0, 0, 1,    '',    'Meldefenster aktiv'),
        'AUDIO'      => array(0, 0, 1,    '',    'Ansage freigegeben'),
        'PUSH'       => array(0, 0, 1,    '',    'Push freigegeben'),
        'PTEST'      => array(0, 0, 1,    '',    'Test-Push auslösen'),
        // --- ab 1.1.0, hinten angehaengt ---
        'TS'          => array(1, 0, 2000000000, 's', 'Zeitstempel des letzten Cron-Laufs',
                               'Unix-Sekunden, nur zur Anzeige - die Ausfallerkennung hängt am Zähler'),
        'ZAEHLER'     => array(1, 0, 999,  '',   'Laufzähler 0...999',
                               'läuft um; steht er still, läuft der Cron nicht mehr'),
        'FEHLERALTER' => array(1, -1, 100000, 'h', 'Stunden seit dem letzten Fehler',
                               '-1 = keiner bekannt'),
    );
    /* Gruppe 2 / MQTT (1.1.24, Entwurf rb E4): die vier Statistikfelder stehen IMMER in der Vorlage (MinVal -1);
     * ohne den Haken "Einsaetze und Maehdauer mitzaehlen" senden sie -1. $cfg bleibt fuer die Bauform stehen. */
    unset($cfg);
    $f['EINSHEUTE'] = array(1, -1, 99,    '',    'Abgeschlossene Mäheinsätze heute', '-1 = Statistik im Plugin aus');
    $f['MINHEUTE']  = array(1, -1, 10000, 'min', 'Mähdauer heute', '-1 = Statistik im Plugin aus');
    $f['EINSWOCHE'] = array(1, -1, 999,   '',    'Abgeschlossene Mäheinsätze diese Woche', '-1 = Statistik im Plugin aus');
    $f['MINWOCHE']  = array(1, -1, 100000,'min', 'Mähdauer diese Woche', '-1 = Statistik im Plugin aus');
    return $f;
}
/** Gepruefter PHP-Nachbau des LoxoneTemplateBuilder - Attributreihenfolge,
 *  CRLF und der Tabulator vor den Kindelementen entsprechen dem Original.
 *  Uebernommen aus LoxBerry-Plugin-APC-UPS, nur das Kuerzel getauscht. */
function mo_xml_virtual_in_http($kopf, $cmds) {
    $crlf = "\r\n";
    $o = '<?xml version="1.0" encoding="utf-8"?>' . $crlf;
    $o .= '<VirtualInHttp HintText="" ';
    $o .= 'Title="' . mo_x($kopf['title']) . '" ';
    $o .= 'Comment="' . mo_x(isset($kopf['comment']) ? $kopf['comment'] : '') . '" ';
    $o .= 'Address="' . mo_x(isset($kopf['address']) ? $kopf['address'] : '') . '" ';
    $o .= 'PollingTime="' . mo_x(isset($kopf['polling']) ? $kopf['polling'] : '60') . '"';
    $o .= '>' . $crlf;
    $o .= "\t" . '<Info templateType="2" minVersion="17010727"/>' . $crlf; // wie Original-Export aus Loxone Config 17.1
    foreach ($cmds as $c) {
        $o .= "\t" . '<VirtualInHttpCmd ';
        $o .= 'Title="' . mo_x($c['title']) . '" ';
        $o .= 'Comment="' . mo_x($c['comment']) . '" ';
        $o .= 'Check="' . mo_x($c['check']) . '" ';
        $o .= 'Signed="' . ($c['min'] < 0 ? 'true' : 'false') . '" ';
        /* A23 (06.09.2026): bis 1.1.5 stand hier bei digitalen Eingaengen
         * Analog="false" - neunmal in der erzeugten Datei, waehrend die
         * massgebliche Ausfuhr aus Loxone Config (VI_Rasenmaeher
         * (LoxBerry-Plugin)_Test.xml, 12.08.2026) das Attribut bei digitalen
         * Werten FORTLAESST. Regeln/07: Analog="false" gehoert an
         * VirtualOutCmd, nicht an VirtualInHttpCmd. Weggelassen statt
         * verneint - das ist, was Config selbst schreibt. */
        if ($c['analog']) { $o .= 'Analog="true" '; }
        $o .= 'SourceValLow="0" DestValLow="0" SourceValHigh="1" DestValHigh="1" DefVal="0" ';
        $o .= 'MinVal="' . (int) $c['min'] . '" ';
        $o .= 'MaxVal="' . (int) $c['max'] . '" ';
        $o .= 'Unit="' . mo_x(isset($c['unit']) ? $c['unit'] : '<v>') . '" ';
        $o .= 'HintText=""';
        $o .= '/>' . $crlf;
    }
    $o .= '</VirtualInHttp>' . $crlf;
    return $o;
}

function mo_x($s) {
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/* ==================================================================
 * B1 - Zustand UND Fassung des MQTT-Gateways
 * ==================================================================
 *
 * Bis 1.0.13 wurde aus general.json ausschliesslich Gatewayautostart
 * gelesen. Der Schluessel Gatewayversion steht unmittelbar daneben und blieb
 * ungelesen - obwohl er zwei Gateways mit VERSCHIEDENER BEDIENUNG
 * unterscheidet:
 *
 *   V1  Das Abo wird von Hand eingetragen. Ohne den Eintrag kommt am
 *       Miniserver nichts an. Das ist die haeufigste Fehlerursache ueberhaupt.
 *   V2  Es ist NICHTS einzutragen. Die Themengruppe erscheint von selbst in
 *       den Abonnements; dort werden die Datenpunkte angehakt.
 *
 * Belegt am LoxBerry-Kern, webfrontend/htmlauth/system/mqtt-gateway.cgi:
 *
 *     $gatewayversion = $generaljson->{Mqtt}->{Gatewayversion} // 1;
 *     $template->param("GATEWAY_V2", $gatewayversion == 2 ? 1 : 0);
 *     $template->param("FORM_DISABLE_BUTTONS", 1) if $gatewayversion == 2;
 *
 * Unter V2 schaltet der Kern auf der Abonnement-Seite die Knoepfe ab - von
 * Hand eintragen kann man dort nichts mehr. Wer den V1-Satz unbedingt
 * hinschreibt, schickt jeden V2-Anwender zu einem Eingabefeld, das es nicht
 * mehr gibt.
 *
 * NICHT selbst gemessen ist, dass V2 die Themengruppe von SELBST erkennt.
 * Das steht in der Oberflaeche eines fremden Plugins (mschlenstedt,
 * LoxBerry-Plugin-MGiSMART) und passt zu den abgeschalteten Knoepfen - es
 * bleibt eine Sekundaerquelle.
 *
 * Diese Funktion liest denselben Block wie die Autostart-Pruefung; es gibt
 * also keinen zweiten Dateizugriff, und beide Aussagen kommen aus einer
 * Quelle.
 *
 * Rueckgabe: null, wenn general.json nicht lesbar ist - sonst autostart
 * (bool) und fassung (int, 0 = unbekannt). Die 0 wird NICHT auf 1
 * vorbelegt: "unbekannt" und "Fassung 1" sind verschiedene Aussagen, und
 * die Oberflaeche behandelt sie verschieden.
 * ================================================================== */
function mo_mqtt_gateway_info() {
    $p = mo_paths();
    /* Kein fest verdrahteter Systempfad mehr: die Wurzel kommt aus
     * mo_paths() (mo_lbhome(), lb_wurzel_ermitteln()) und trifft auch eine
     * Installation, die nicht am Standardort liegt. Der Standardort selbst
     * steht hier seit 1.1.12 nicht mehr: der Pluginpruefer sucht die
     * Zeichenkette auch in Kommentaren (Regeln/06). */
    $home = isset($p['lbhome']) && $p['lbhome'] !== '' ? $p['lbhome'] : '';
    if ($home === '') { return null; }
    $gj = $home . '/config/system/general.json';
    if (!is_file($gj)) { return null; }
    $d = json_decode((string) @file_get_contents($gj), true);
    if (!is_array($d) || !isset($d['Mqtt']) || !is_array($d['Mqtt'])) { return null; }
    return array(
        'autostart' => gesund_autostart(isset($d['Mqtt']['Gatewayautostart']) ? $d['Mqtt']['Gatewayautostart'] : null),
        'fassung'   => isset($d['Mqtt']['Gatewayversion']) ? (int) $d['Mqtt']['Gatewayversion'] : 0,
    );
}

/** Hausstandard: Gateway-Autostart aus general.json. Wortlaut unveraendert. */
function mo_mqtt_gateway_autostart() {
    $m = mo_mqtt_gateway_info();
    return $m === null ? null : $m['autostart'];
}

/**
 * Der Satz zum Abo - an die Fassung gehaengt.
 *
 * Ist die Fassung nicht lesbar, stehen BEIDE Faelle da. Einen von beiden zu
 * behaupten waere fuer die Haelfte der Anlagen falsch - und eine stille
 * Falschaussage in genau der Zeile, die als haeufigste Fehlerursache gilt.
 */
function mo_abo_text() {
    $g = mo_mqtt_gateway_info();
    $f = ($g === null) ? 0 : (int) $g['fassung'];
    if ($f <= 0) { return mo_t('TEXT.ABO_UNBEKANNT'); }
    return mo_t($f >= 2 ? 'TEXT.ABO_V2' : 'TEXT.ABO_PFLICHT')
         . ' <span class="sm-mono">'
         . sprintf(mo_t('TEXT.ABO_GEMESSEN'), $f) . '</span>';
}

/**
 * Der Abfragezyklus des virtuellen Eingangs, in Sekunden - EINE Stelle.
 *
 * A21 (06.09.2026, gemessen): die erzeugte Vorlage trug PollingTime="60",
 * waehrend drei Stellen der Sprachdatei "30 Sekunden" sagten. Wer
 * importierte, bekam 60; wer die Tabelle abschrieb, trug 30 ein.
 *
 * 60 ist die richtige Zahl: der Cron misst im Minutentakt, ein zweiter
 * Abruf dazwischen liefert denselben zwischengespeicherten Wert. Die
 * Reitertexte holen die Zahl jetzt hier ab.
 */
function mo_polling() { return 60; }

/** Titel eines Eingangsbefehls der Vorlage "Rasenmaeher": MOWER_<FELD>, ab Maeher 2 mit _<n>.
 *  Welle Bild 10 VOLL (1.1.22): EINE Stelle fuer mo_vorlage() und die Baustein-Listen im Reiter
 *  "Einbindung in Loxone" - die vier Statistikfelder stehen nur mit dem Haken "Einsaetze und
 *  Maehdauer mitzaehlen" in der Vorlage, die Liste nennt sie trotzdem. Bis 1.1.21 setzte
 *  mo_vorlage() den Titel selbst zusammen (gleiche Form). */
function mo_vi_titel($feld, $dev = 1) {
    return 'MOWER_' . $feld . ((int) $dev > 1 ? '_' . (int) $dev : '');
}

/** Vorlage fuer den Import in Loxone Config. Rueckgabe: array(name, inhalt) */
function mo_vorlage($dev = 1) {
    $host = isset($_SERVER['HTTP_HOST']) && $_SERVER['HTTP_HOST'] !== ''
        ? preg_replace('/[^A-Za-z0-9\.\-:]/', '', (string) $_SERVER['HTTP_HOST'])
        : (gethostname() ?: 'loxberry');
    $ordner = getenv('LBPPLUGINDIR') ?: 'robonect';
    $dev = max(1, min(mo_max_maeher(), (int) $dev));   // die Zahl steht an EINER Stelle
    $cmds = array();
    foreach (mo_felder() as $name => $f) {
        list($analog, $min, $max, $einheit, $text) = $f;
        $cmds[] = array(
            'title' => mo_vi_titel($name, $dev),
            'comment' => $text . ($einheit !== '' ? ' [' . $einheit . ']' : ''),
            'check' => mo_check($name),
            'unit' => ($einheit !== '' ? '<v.1> ' . $einheit : '<v.1>'),
            'analog' => $analog, 'min' => $min, 'max' => $max,
        );
    }
    return array('VI_robonect' . ($dev > 1 ? '_' . $dev : '') . '.xml', mo_xml_virtual_in_http(array(
        /* A19 (06.09.2026, gemessen): in 1.1.5 wurde dieser Titel von
         * 'Rasenmaeher' auf 'Rasenmäher' geaendert - im selben Zug, in dem
         * der Kommentar in mo_vo_vorlage() zusichert, die TITEL blieben
         * unveraendert. Der Wurzeltitel ist der GERAETENAME in Loxone
         * Config; wer die Vorlage neu einliest, bekaeme ein zweites Geraet
         * neben dem bestehenden, und die beiden Vorlagen derselben Linie
         * schrieben den Namen verschieden. Zurueck auf den Stand von
         * 1.1.4. Der Comment darunter traegt die Umlaute - er ist beim
         * erneuten Import harmlos. */
        'title' => 'Rasenmaeher' . ($dev > 1 ? ' ' . $dev : ''),
        'address' => 'http://' . $host . '/plugins/' . $ordner . '/mower.php' . ($dev > 1 ? '?dev=' . $dev : ''),
        'polling' => (string) mo_polling(),
        'comment' => 'Erzeugt vom LoxBerry-Plugin Rasenmäher/Robonect (' . date('d.m.Y') . '). '
                   . 'Loxone Config legt beim Import neu an und überschreibt nichts - '
                   . 'zweimal eingelesen ergibt doppelte Bausteine.',
    ), $cmds));
}

/** Vorlage der Steuerbefehle (Virtueller Ausgang) - Format wie Original-Export aus Loxone Config 17.1.
 *  U9 (Durchgang 01.10.2026): je Maeher. Maeher 1 bleibt unveraendert (Titel,
 *  Adressen, Dateiname); ab Maeher 2 tragen die Befehle &dev=<n>, der
 *  Geraetetitel und die Anzeigenamen die Nummer. Bis 1.1.14 gab es die Vorlage
 *  nur fuer Maeher 1. */
function mo_vo_vorlage($dev = 1) {
    $dev = max(1, min(mo_max_maeher(), (int) $dev));
    $mo_nr = ($dev > 1) ? ' ' . $dev : '';
    $host = isset($_SERVER['HTTP_HOST']) && $_SERVER['HTTP_HOST'] !== ''
        ? preg_replace('/[^A-Za-z0-9\.\-:]/', '', (string) $_SERVER['HTTP_HOST'])
        : (gethostname() ?: 'loxberry');
    $ordner = getenv('LBPPLUGINDIR') ?: 'robonect';
    $cfg = mo_config();
    $tok = isset($cfg['aktionstoken']) ? (string) $cfg['aktionstoken'] : '';
    $crlf = "\r\n";
    $o = '<?xml version="1.0" encoding="utf-8"?>' . $crlf;
    $o .= '<VirtualOut HintText="" Title="Rasenmaeher' . $mo_nr . ' steuern (LoxBerry-Plugin)" Comment="Steuerbefehle über das Plugin ' . mo_x($ordner) . ' - enthält das Aktionstoken. Loxone Config legt beim Import neu an und überschreibt nichts." Address="http://' . mo_x($host) . '" CmdInit="" CloseAfterSend="true" CmdSep="">' . $crlf;
    $o .= "\t" . '<Info templateType="3" minVersion="17010727"/>' . $crlf;
    /* Spalte 4 ist der ANZEIGENAME in Loxone Config (Regeln/07): bis 1.1.4
     * stand dort "", und Config zeigte den Titel. Der Vorsatz nennt das
     * Geraet, weil die Bausteinsuche des Miniservers den Geraeteknoten nicht
     * kennt - "Automatik" gibt es auch im Batterie-Plugin. Die TITEL bleiben
     * unveraendert: ein geaenderter Titel legt beim erneuten Import neue
     * Ausgaenge NEBEN die alten. */
    foreach (array(
        array('Maeher starten', '/mower.php?cmd=start', false, 'Mäher: starten'),
        array('Maeher stoppen', '/mower.php?cmd=stop', false, 'Mäher: stoppen'),
        array('Automatik', '/mower.php?cmd=auto', false, 'Mäher: Automatik'),
        array('Zur Ladestation', '/mower.php?cmd=home', false, 'Mäher: zur Ladestation'),
        array('Ende des Tages', '/mower.php?cmd=eod', false, 'Mäher: Ende des Tages'),
        array('Messerwechsel quittieren', '/mower.php?cmd=blade_reset', false, 'Mäher: Messerwechsel quittieren'),
        /* A20 (06.09.2026, gemessen): der Reiter "Einbindung in Loxone"
         * fuehrt sieben Steuerbefehle, die Vorlage trug sechs - 'man'
         * fehlte, obwohl mo_command() ihn kennt. HINTEN angehaengt: die
         * sechs bestehenden Titel und Adressen bleiben unberuehrt, ein
         * erneuter Import legt keine Bausteine neben die alten. */
        array('Handbetrieb', '/mower.php?cmd=man', false, 'Mäher: Handbetrieb'),
    ) as $c) {
        $mo_kommentar = ($dev > 1) ? str_replace('Mäher:', 'Mäher' . $mo_nr . ':', $c[3]) : $c[3];
        $o .= "\t" . '<VirtualOutCmd Title="' . mo_x($c[0]) . '" Comment="' . mo_x($mo_kommentar) . '" CmdOnMethod="GET" CmdOffMethod="GET" ';
        $o .= 'CmdOn="' . mo_x('/plugins/' . $ordner . $c[1] . ($dev > 1 ? '&dev=' . $dev : '') . '&token=' . $tok) . '" ';
        $o .= 'CmdOnHTTP="" CmdOnPost="" CmdOff="" CmdOffHTTP="" CmdOffPost="" CmdAnswer="" ';
        $o .= 'Analog="' . (!empty($c[2]) ? 'true' : 'false') . '" Repeat="0" RepeatRate="0" HintText=""/>' . $crlf;
    }
    $o .= '</VirtualOut>' . $crlf;
    return array('VQ_robonect_steuern' . ($dev > 1 ? '_' . $dev : '') . '.xml', $o);
}


/**
 * U2 (Durchgang 01.10.2026, Regeln/04, Entscheidung Nr. 19): die Einmalmeldung.
 *
 * Bis 1.1.14 endete kein POST-Handler mit einer Umleitung (gemessen: 8
 * Knoepfe, HTTP 200 ohne Location; Neuladen ohne JavaScript wiederholte
 * Speichern, Quittieren und Protokoll leeren). Jetzt endet jeder POST mit 303,
 * und das Ergebnis reist in data/plugins/<ordner>/einmalmeldung.json - Rechte
 * 0600, hoechstens 120 s alt, gelesen NUR beim GET und dabei geloescht. Sie
 * traegt Meldungen und - nur nach einer Beanstandung - die eingetippten Werte
 * des beanstandeten Formulars (X-2), nie ein Kennwort oder Token.
 */
function mo_flash_schreiben(array $d)
{
    $f = mo_paths()['flash'];
    $d['zeit'] = time();
    $js = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($js === false) { return false; }
    return mo_write_atomic($f, $js, 0600);
}

function mo_flash_lesen()
{
    $f = mo_paths()['flash'];
    if (!is_file($f)) { return null; }
    $roh = (string) @file_get_contents($f);
    @unlink($f);        // vor der Anzeige - sie gilt genau einmal
    $d = json_decode($roh, true);
    if (!is_array($d) || !isset($d['zeit']) || !is_numeric($d['zeit'])
        || abs(time() - (int) $d['zeit']) > 120) {
        return null;
    }
    return $d;
}

/**
 * Den ganzen Konfigurationsstand ablegen - und sagen, ob es geklappt hat.
 *
 * Bisher schrieb diese Linie mitten in index.php. Das Zurueckspielen einer
 * Sicherung braucht aber EINE Stelle, sonst steht die Pruefung "hat es
 * geklappt?" an vier Orten verschieden da.
 *
 * Der Schreibweg ist der, den die Linie ohnehin benutzt - hier wird kein
 * Verhalten geaendert, nur ein vorhandenes zusammengefasst.
 */
function mo_config_speichern($cfg, $lade_behalten = true, $leeren = true)
{
    $p = mo_paths();
    if ($lade_behalten && is_array($cfg)) { $cfg = mo_lade_behalten($cfg); }
    $js = json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
                            | JSON_UNESCAPED_SLASHES);
    if ($js === false) {
        return false;   /* ungueltiges UTF-8 - lieber gar nicht schreiben
                           als eine halbe Datei hinterlassen */
    }
    /* A18: is_dir() davor - dieselbe Bauart wie in mo_config(). Ohne die
     * Wache steht in jedem Prueflauf unter PHP 7.4 "mkdir(): File exists". */
    if (!is_dir(dirname($p['config']))) { @mkdir(dirname($p['config']), 0775, true); }
    $vorher = mo_mowers();
    if (!mo_write_atomic($p['config'], $js, 0600)) { return false; }
    mo_umziehen($vorher, mo_mowers());

    /* A6 (26.08.2026): zwei Dinge, die bis 1.0.13 an dieser Stelle fehlten
     * und deshalb bei jedem Aufrufer einzeln vergessen werden konnten.
     *
     * 1. Die Zweitschrift. Alle anderen Speicherwege kopierten sie
     *    anschliessend, dieser nicht - nach dem Zurueckspielen einer
     *    Sicherung stand darin also der Stand VON VOR dem Zurueckspielen,
     *    und beim naechsten Zwischenfall holte mo_config() genau den zurueck.
     *    Sie geht durch die Wache: ohne Aktionstoken wird nicht geschrieben.
     *
     * 2. Der Zustands-Zwischenspeicher. Sonst zeigen Oberflaeche und
     *    Endpunkt bis zu cache_sec Sekunden lang den Zustand des ALTEN
     *    Maehers.
     *
     * Beides steht hier und nicht beim Aufrufer: einen Aufrufer kann man
     * vergessen, eine gemeinsame Funktion nicht. */
    mo_zweitschrift_schreiben($cfg);
    if ($leeren) { foreach (glob(mo_tmpdir() . '/state_*.json') ?: array() as $g) { @unlink($g); } }
    return true;
}

/**
 * Welcher Maeher steht nach dem Speichern wo? Neue Nummer => alte Nummer. Der Reihe nach: Name und Adresse gleich; Nummer und Name;
 * Nummer und Adresse, wenn alle Adressen dieselben blieben (dann sind Namen berichtigt); Name; Adresse. Ein Name zaehlt fuer sich nur,
 * wenn er eingetragen ist und vorher wie nachher genau einmal vorkommt.
 */
function mo_zuordnung(array $vorher, array $nachher)
{
    $v = array_count_values(array_column($vorher, 'name'));
    $h = array_count_values(array_column($nachher, 'name'));
    $einmal = function ($n, $m) use ($v, $h) { return $m['name'] !== 'Rasenmaeher ' . $n && isset($v[$m['name']]) && $v[$m['name']] === 1 && $h[$m['name']] === 1; };
    $ip = function ($x, $y) { return strtolower($x['ip']) === strtolower($y['ip']); };
    $name = function ($x, $y) { return $x['name'] === $y['name']; };
    $gleich = count($vorher) === count($nachher);
    $adr = function ($l) { $x = array_map('strtolower', array_column($l, 'ip')); sort($x, SORT_STRING); return $x; };
    $fest = $adr($vorher) === $adr($nachher);
    $karte = array();
    foreach (array(
        function ($n, $a, $m, $w) use ($ip, $name) { return $name($m, $w) && $ip($m, $w); },
        function ($n, $a, $m, $w) use ($name, $einmal) { return $n === $a && $name($m, $w) && $einmal($n, $m); },
        function ($n, $a, $m, $w) use ($ip, $fest) { return $fest && $n === $a && $ip($m, $w); },
        function ($n, $a, $m, $w) use ($name, $einmal) { return $name($m, $w) && $einmal($n, $m); },
        function ($n, $a, $m, $w) use ($ip) { return $ip($m, $w); },
        function ($n, $a, $m, $w) use ($name, $gleich) { return $n === $a && $name($m, $w) && $gleich; }) as $passt) {
        foreach ($nachher as $n => $m) {
            foreach (isset($karte[$n]) ? array() : $vorher as $a => $w) {
                if (!in_array($a, $karte, true) && $passt($n, $a, $m, $w)) { $karte[$n] = $a; break; }
            }
        }
    }
    return $karte;
}

/** Was zu einem Maeher gehoert, geht mit ihm an seine neue Nummer und Adresse; was einem ausgetragenen gehoerte, bekommt kein anderer. */
function mo_umziehen(array $vorher, array $nachher)
{
    $karte = mo_zuordnung($vorher, $nachher);
    $um = array();
    foreach ($karte as $n => $a) {
        $x = $vorher[$a]['ip'];
        if (!isset($um[$x]) || $um[$x] !== $x) { $um[$x] = $nachher[$n]['ip']; }
    }
    if (array_diff_assoc($um, array_combine(array_keys($um), array_keys($um)) ?: array())) { mo_adressen_umziehen($um); }
    $stand = array();
    $lauf = array();
    foreach ($vorher as $a => $m) {
        $stand[$a] = json_encode(mo_gemeldet_lesen($a));
        $lauf[$a] = mo_json_lesen(mo_tmpdir() . '/ev_' . $a . '.json');
    }
    $weg = function (array $l) { foreach ($l as $f) { if (is_file(mo_tmpdir() . '/' . $f)) { @unlink(mo_tmpdir() . '/' . $f); } } };
    foreach ($vorher + $nachher as $n => $m) {
        $a = isset($karte[$n]) ? $karte[$n] : 0;
        if ($a === $n && $vorher[$n]['ip'] === $nachher[$n]['ip']) { continue; }
        $weg(array('gleichwert_' . $n . '.json', 'stumm_' . $n, 'klima_' . $n));
        if ($a === $n) { continue; }
        meld_merker_schreiben(mo_gemeldet_datei($n), $a ? $stand[$a] : '');
        $weg(array('ev_' . $n . '.json', 'ann_' . $n, 'anntext_' . $n));
        if ($a && $lauf[$a]) { mo_write_json(mo_tmpdir() . '/ev_' . $n . '.json', $lauf[$a]); }
    }
    $von = array();
    $nach = array();
    foreach ($vorher as $a => $m) { $von[$a] = 'm' . $a; }
    foreach ($nachher as $n => $m) { $nach[$n] = isset($karte[$n]) ? 'm' . $karte[$n] : 'neu' . $n; }
    meld_umziehen($von, $nach, mo_ansage_k());
    if ($von !== $nach) {
        $l = mo_lauf_lesen();
        $gut = array();
        foreach ($karte as $n => $a) { if (isset($l['gut'][$a])) { $gut[$n] = $l['gut'][$a]; } }
        meld_merker_schreiben(mo_lauf_datei(), (string) json_encode(array('gut' => $gut) + $l));
    }
}

/** $um: alte Adresse => neue. Statistik, Fehlerliste, Verlauf und Zeitplan ziehen in einem Zug um; was unter einer neuen Adresse noch von einem frueheren Maeher liegt, weicht. */
function mo_adressen_umziehen(array $um)
{
    $neu = function ($ip) use ($um) { return isset($um[$ip]) ? $um[$ip] : (in_array((string) $ip, $um, true) ? null : (string) $ip); };
    $d = mo_json_lesen(mo_stat_datei());
    if (isset($d['je']) && is_array($d['je'])) {
        $je = array();
        foreach ($d['je'] as $ip => $x) { $je[$neu($ip) === null ? '-' : $neu($ip)] = $x; }
        if ($je !== $d['je']) { mo_write_json(mo_stat_datei(), array('je' => $je) + $d); }
    }
    $l = mo_fehler_liste();
    $vor = $l;
    foreach ($l as $i => $e) {
        if (isset($e['ip']) && is_string($e['ip']) && $e['ip'] !== '') { $l[$i]['ip'] = $neu($e['ip']) === null ? '-' : $neu($e['ip']); }
    }
    if ($l !== $vor) { mo_write_json(mo_fehler_datei(), $l); }
    foreach (array('verlauf', 'zeitplan') as $art) {
        $inhalt = array();
        foreach ($um as $a => $b) {
            if ((string) $a !== $b && is_file(mo_ram_datei($art, $a))) { $inhalt[$b] = file_get_contents(mo_ram_datei($art, $a)); }
        }
        foreach ($um as $a => $b) {
            if ((string) $a === $b) { continue; }
            foreach (array($a, $b) as $x) { if (is_file(mo_ram_datei($art, $x))) { @unlink(mo_ram_datei($art, $x)); } }
        }
        foreach ($inhalt as $b => $x) { mo_write_atomic(mo_ram_datei($art, $b), $x); }
    }
}

/* ---------------- Lade-Beanstandungen (Regeln/05, Sicherungsmodul 1.3.0) ----------------
 * Ein gespeicherter Wert, der im Betrieb nicht so gilt, wie er in mower.json steht, wird gemeldet (Reiter Test, gelber
 * Kasten, einmal im Protokoll) und nie in die Datei zurueckgeschrieben. */

/** Die rohen Werte von mower.json, null = keine lesbare Datei. Schreibt nichts. */
function mo_lade_roh()
{
    $f = mo_paths()['config'];
    clearstatcache(true, $f);
    $d = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    return is_array($d) ? $d : null;
}

function mo_lade_b($maskiert = true)
{
    $b = mo_sicherung_beschreibung();
    $b['geheim'] = array_merge(array('mowers[].pass'), array_map(function ($n) { return 'tts.' . $n; }, ansage_geheim()));
    $b['e'] = $maskiert ? 'mw_e' : function ($s) { return (string) $s; };
    $b['pruefen'] = function ($k, $w) { return mo_sicherung_wert($k, $w, false)[1]; };
    $d = mo_lade_roh();
    if (isset($d['tts']) && !is_array($d['tts'])) { $b['geheim'][] = 'tts'; }
    foreach (isset($d['mowers']) ? (array) $d['mowers'] : array() as $i => $m) {     // keine Liste flacher Eintraege: wo das Kennwort steht, ist offen
        if (!is_int($i) || !is_array($m) || array_filter($m, 'is_array') || array_diff_key($m, array_flip(array('name', 'ip', 'user', 'pass', 'blade_hours', 'blade_base')))
            || strpos((string) (isset($m['ip']) ? $m['ip'] : ''), '@') !== false) { $b['geheim'][] = 'mowers'; break; }
    }
    return $b;
}

/** Der Stand, wie er im Betrieb gilt. */
function mo_lade_verwendet($cfg = null)
{
    $z = null;
    if (!is_array($cfg)) { $cfg = mo_config($z, false); }
    $cfg['tts'] = mo_tts($cfg);
    $cfg['meldung'] = mo_meld_block($cfg);
    $cfg['ansage_regeln'] = mo_ansage_regeln($cfg);
    list($cfg['schaubild']) = schaubild_block($cfg['schaubild']);
    $gr = mo_grenzen();
    foreach ($cfg['mowers'] as $i => $m) {
        foreach (array('blade_hours', 'blade_base') as $k) {
            if (is_array($m) && isset($m[$k]) && $m[$k] !== '') { $cfg['mowers'][$i][$k] = mo_zahl_sicher($m[$k], $gr[$k], $cfg[$k]); }
        }
    }
    return $cfg;
}

function mo_lade_beanstandungen($cfg = null, $maskiert = true)
{
    $d = mo_lade_roh();
    return $d === null ? array() : sicherung_lade_beanstandungen(mo_lade_b($maskiert), $d, mo_lade_verwendet($cfg));
}

/** Vor dem Schreiben: jedes beanstandete Feld, das $cfg nicht geaendert hat, bekommt seinen Dateiwert zurueck. */
function mo_lade_behalten(array $cfg)
{
    $d = mo_lade_roh();
    if ($d === null) { return $cfg; }
    $v = mo_lade_verwendet();
    $tts = isset($cfg['tts']) ? $cfg['tts'] : null;
    list($cfg, ) = sicherung_lade_behalten($cfg, $d, $v, sicherung_lade_beanstandungen(mo_lade_b(false), $d, $v));
    if (empty($d['tts'])) { $cfg['tts'] = $tts; }
    elseif (isset($cfg['tts']) && is_array($cfg['tts'])) { list($cfg['tts']) = ansage_vervollstaendigen($cfg['tts'], 'musicserver'); }
    return $cfg;
}

/** Knopf "Angezeigte Werte uebernehmen": array(neuer Stand, uebernommene Felder, Felder, in denen der gespeicherte Wert schon gilt). */
function mo_lade_uebernehmen(array $d)
{
    $v = mo_lade_verwendet();
    $l = sicherung_lade_beanstandungen(mo_lade_b(false), $d, $v);
    $gleich = array_filter($l, function ($x) use ($d, $v) {
        return is_array($x['pfad']) && sicherung_lade_gleich_tief(sicherung_pfad_holen($d, $x['pfad'])[1], sicherung_pfad_holen($v, $x['pfad'])[1]);
    });
    list($neu, $namen) = sicherung_lade_uebernehmen_stand($d, $v, array_diff_key($l, $gleich));
    return array($neu, $namen, array_values(array_column($gleich, 'feld')));
}

/** Einmal je Aenderung ins Protokoll (nur Namen und Gruende, nie Werte). */
function mo_lade_melden(array $beanst)
{
    $d = mo_paths()['datadir'];
    if (!is_dir($d)) { return; }
    $f = $d . '/lade_beanstandungen.merk';
    if (is_dir($f) || !is_writable(is_file($f) ? $f : $d)) { $f = mo_tmpdir() . '/lade_beanstandungen.merk'; }
    if (sicherung_lade_melden_faellig($beanst, $f)) { mo_log(sicherung_lade_protokollzeile($beanst)); }
}

/** Minutenlauf: fehlende Einstellungen eintragen, dann die Lade-Beanstandungen melden. Rueckgabe: die Konfiguration. */
function mo_dienst_pflege()
{
    $cfg = mo_config();
    $fehlten = mo_cfg_vervollstaendigen($cfg);
    if ($fehlten && mo_config_speichern($cfg)) { mo_log('Konfiguration ergaenzt (Cron): ' . implode(', ', $fehlten)); }
    mo_lade_melden(mo_lade_beanstandungen());
    return $cfg;
}

/**
 * Die Sicherungsdatei erzeugen - Inhalt und Kopf an EINER Stelle.
 *
 * 1.1.35: Kopf (_hinweis, _plugin = 'robonect', _fassung, _stand, bei Bedarf
 * _warnung) und Inhalt baut das gemeinsame Sicherungsmodul
 * (Werkzeuge/gemeinsam/sicherung.php im Arbeitsordner, Abschrift
 * webfrontend/html/sicherung.php; mo_sicherung_daten() -> sicherung_bauen()).
 * In der Datei stehen alle Schluessel der Vorgaben aus der geltenden
 * Konfiguration, ein fremder Schluessel aus einer Handbearbeitung nicht. Der
 * Vermerk ansage_token_herkunft und die Sprechtoken gehen nie mit
 * ('nie_aus_datei', ansage_sicherung_bereinigen()). Bis 1.1.34 stand hier ein
 * eigener Kopf ohne _fassung, und die Datei trug jeden Schluessel der
 * Konfiguration.
 *
 * DER AKTIONSTOKEN GEHOERT IN DIE DATEI - der Formulartoken NICHT. Ohne den
 * Aktionstoken stuenden nach dem Zurueckspielen alle Felder richtig, und das
 * Plugin kaeme trotzdem nicht an die Anlage; die Datei waere wertlos. Der
 * Formulartoken aus mo_formtoken() ist etwas anderes: er lebt eine Sitzung
 * und schuetzt gegen fremde Absender. In einer Datei hat er nichts zu suchen.
 *
 * C7 (X-3) wie bisher: wuerde das eigene Zurueckspielen die Datei abweisen,
 * nennt _warnung die Namen (Satz K_WARNUNG des Moduls), nie Werte; geliefert
 * wird sie trotzdem. Rueckgabe: der Text der Datei oder false.
 */
function mo_sicherung_erzeugen()
{
    $js = sicherung_json(mo_sicherung_daten());
    return $js !== '' ? $js : false;
}

/** 1.1.35: Die Sicherung als Feld (Kopf und Inhalt), gebaut vom gemeinsamen Sicherungsmodul. */
function mo_sicherung_daten($cfg = null)
{
    if (!is_array($cfg)) { $cfg = mo_config(); }
    return sicherung_bauen(mo_sicherung_beschreibung(), $cfg);
}

/** Dateiname der Sicherung - steht genau einmal. */
function mo_sicherung_name()
{
    return 'robonect_einstellungen_' . date('Ymd_His') . '.json';
}


/* ==================================================================
 * A5 - Geprueft wird der WERT, nicht nur der Schluessel
 * ==================================================================
 *
 * Bis 1.0.13 war das Formular strenger als die Sicherung: es filterte den
 * Themen-Praefix und wies eine ungueltige Maeher-Adresse ab, waehrend
 * dieselben Werte ueber eine zurueckgespielte Datei ungeprueft in die
 * Konfiguration gingen. Zwei Wahrheiten ueber zulaessige Werte.
 *
 * Diese Positivliste ist jetzt die EINE Quelle: das Formular ruft sie
 * genauso wie die Sicherung. Wer eine Grenze aendert, aendert sie hier.
 * ================================================================== */

/**
 * Durchgang 01.10.2026 (U4, X-2): die Beschriftung eines Feldes fuer eine
 * Beanstandung. Bis 1.1.14 nannten die Texte den internen Schluessel ("Der
 * Wert fuer cache_sec ...", "Unzulaessiger Wert fuer tts.template.") - einen
 * Namen, der in der Oberflaeche nirgends steht.
 *
 * mo_nennform('formular') - nur die Beschriftung, wie sie am Feld steht;
 * mo_nennform('datei')    - Beschriftung und Schluessel, denn in einer
 *                           Sicherungsdatei sucht man den Schluessel.
 */
function mo_nennform($setzen = null)
{
    static $form = 'datei';
    if ($setzen !== null) { $form = ($setzen === 'formular') ? 'formular' : 'datei'; }
    return $form;
}

function mo_nennen($k)
{
    $karte = array(
        'cache_sec' => 'TEXT.STATUS_CACHE_SEKUNDEN', 'blade_hours' => 'TEXT.MESSERWECHSEL_INTERVALL_BETRIEBSST',
        'blade_base' => 'TEXT.NULLPUNKT_STUNDEN_BEIM_LETZTEN_WEC', 'mqtt_topic' => 'TEXT.TOPIC_PRFIX',
        'mqtt_enabled' => 'TEXT.ZUSTAND_PER_MQTT_VERFFENTLICHEN', 'stat_ein' => 'TEXT.STAT_EIN',
        'befehle_mqtt_ein' => 'BEFEHL.HAKEN_EIN', 'befehle_mqtt_steuern' => 'BEFEHL.HAKEN_STEUERN',
        'aktionstoken' => 'TEXT.H_TOKEN', 'schaubild' => 'SCHAUBILD.REITER', 'mowers' => 'TEXT.NENN_MAEHER', 'notify' => 'TEXT.MELDUNGEN',
        'tts' => 'TEXT.SPRACHAUSGABE', 'tts.mode' => 'TEXT.AUDIO_AUSGABE', 'tts.ip' => 'TEXT.IP_DES_AUDIO_SERVERS',
        'tts.port' => 'TEXT.PORT', 'tts.zones' => 'TEXT.ZONEN', 'tts.volume' => 'TEXT.LAUTSTRKE',
        'tts.lang' => 'TEXT.SPRACHE', 'tts.template' => 'TEXT.URL_VORLAGE_FR_AUDIOSERVER4HOME_MS',
        'tts.alexa_geraet' => 'TEXT.ALEXA_GERAET', 'tts.alexa_laut' => 'TEXT.ALEXA_LAUT',
        'tts.alexa_token' => 'TEXT.ALEXA_TOKEN',
        'tts.google_geraet' => 'TEXT.GOOGLE_GERAET', 'tts.google_laut' => 'TEXT.GOOGLE_LAUT',
        'tts.google_token' => 'TEXT.GOOGLE_TOKEN',
        'm.name' => 'TEXT.NAME_FREI', 'm.ip' => 'TEXT.ADRESSE', 'm.user' => 'TEXT.BENUTZER',
        'm.pass' => 'TEXT.PASSWORT', 'm.blade_hours' => 'TEXT.MESSER_IV_KURZ', 'm.blade_base' => 'TEXT.MESSER_NP_KURZ',
    );
    $t = isset($karte[$k]) ? mo_t($karte[$k]) : (string) $k;
    if (strpos($k, 'tts.') === 0) { $t = mo_t('TEXT.SPRACHAUSGABE') . ': ' . $t; }
    if (mo_nennform() === 'datei' && isset($karte[$k])) {
        $t .= ' (' . (strpos($k, 'm.') === 0 ? substr($k, 2) : $k) . ')';
    }
    return $t;
}

/** Die Beschriftung maskiert - die Beanstandungen werden roh ausgegeben, weil
 *  die Sprachtexte Auszeichnung tragen; jedes Argument wird maskiert (A22). */
function mo_nennen_e($k)
{
    return htmlspecialchars(mo_nennen($k), ENT_QUOTES, 'UTF-8');
}

/** Eine Beanstandung: Feldkennung des Formulars (fuer X-2), Name (fuer X-3, nur
 *  der Schluessel, nie ein Wert) und Text (HTML, Argumente maskiert). */
function mo_mangel($feld, $name, $text)
{
    return array('feld' => (string) $feld, 'name' => (string) $name, 'text' => (string) $text);
}

/** Taugt der Wert ueberhaupt fuer eine Konfiguration? Grundwache. */
function mo_wert_taugt($v)
{
    if (is_array($v) || is_object($v) || is_bool($v) || is_null($v)) { return false; }
    $s = (string) $v;
    if (strlen($s) > 4096) { return false; }
    // Steuerzeichen, Zeilenumbrueche und Tabulatoren: der MQTT-Weg ist
    // zeilenorientiert, und eine Protokollzeile ebenfalls.
    return preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $s) !== 1;
}

/**
 * Eine Maeherzeile pruefen. Rueckgabe: array(Zeile|null, Beanstandungen).
 *
 * U5 (Durchgang 01.10.2026, gemessen): bis 1.1.14 kehrte die Pruefung beim
 * ERSTEN Mangel zurueck - bei zwei falschen Adressen nannte die Oberflaeche
 * nur "Maeher 1", und der Anwender korrigierte eine nach der anderen. Jetzt
 * werden alle Maengel einer Zeile und aller Zeilen gesammelt.
 * '_zeile' (nur aus dem Formular) ist die Zeile der Tabelle, 0-basiert: sie
 * gibt die Nummer, die der Anwender sieht, und die Feldkennung fuer X-2.
 */
function mo_maeher_pruefen($m, $nr)
{
    $i = (is_array($m) && isset($m['_zeile']) && is_int($m['_zeile'])) ? $m['_zeile'] : $nr - 1;
    $zn = $i + 1;
    $liste = array();
    $fehler = function ($feld, $name, $text) use (&$liste, $i, $nr) {
        $liste[] = mo_mangel($feld !== '' ? $feld . '[' . $i . ']' : '',
                             'mowers.' . $nr . ($name !== '' ? '.' . $name : ''), $text);
    };
    if (!is_array($m)) {
        $fehler('', '', sprintf(mo_t('TEXT.SICH_MAEHER_FORM'), $zn));
        return array(null, $liste);
    }
    unset($m['_zeile']);
    $m += array('name' => '', 'ip' => '', 'user' => '', 'pass' => '');
    foreach (array('name' => 'm_name', 'ip' => 'm_ip', 'user' => 'm_user', 'pass' => 'm_pass') as $k => $f) {
        if (!mo_wert_taugt($m[$k])) {
            $fehler($f, $k, sprintf(mo_t('TEXT.SICH_MAEHER_FELD'), $zn, mo_nennen_e('m.' . $k)));
        }
    }
    if ($liste) { return array(null, $liste); }
    /* Messerwechsel je Maeher: beide Felder sind FREIWILLIG. Ein leerer oder
     * fehlender Wert heisst "die Vorgabe gilt" und wird nicht als 0
     * geschrieben - sonst waere aus "erbt den Nullpunkt" stillschweigend
     * "Nullpunkt 0" geworden, und die Warnung stuende dauerhaft an. */
    $blade = array();
    foreach (array('blade_hours' => array(1, 2000, 'm_bhours'), 'blade_base' => array(0, 100000, 'm_bbase')) as $bk => $gr) {
        if (!array_key_exists($bk, $m)) { continue; }
        if (!mo_wert_taugt($m[$bk])) {
            $fehler($gr[2], $bk, sprintf(mo_t('TEXT.SICH_MAEHER_FELD'), $zn, mo_nennen_e('m.' . $bk)));
            continue;
        }
        $bv = trim((string) $m[$bk]);
        if ($bv === '') { continue; }
        if (preg_match('/^[0-9]{1,7}\z/', $bv) !== 1
            || (int) $bv < $gr[0] || (int) $bv > $gr[1]) {
            $fehler($gr[2], $bk, sprintf(mo_t('TEXT.SICH_MAEHER_BLADE'), $zn, mo_nennen_e('m.' . $bk), $gr[0], $gr[1],
                htmlspecialchars(mo_kuerzen($bv, 20), ENT_QUOTES, 'UTF-8')));
            continue;
        }
        $blade[$bk] = (int) $bv;
    }
    $ip = trim((string) $m['ip']);
    if ($ip === '' && !$liste) { return array(null, array()); }   // leere Zeile: weglassen (siehe Handler)
    if ($ip !== '' && !preg_match('/^[\w\.\-]+\z/', $ip)) {
        $fehler('m_ip', 'ip', sprintf(mo_t('TEXT.SICH_MAEHER_IP'), $zn, htmlspecialchars(preg_replace('/^.*@/s', '***@', $ip), ENT_QUOTES, 'UTF-8')));
    }
    if ($liste) { return array(null, $liste); }
    return array(array('name' => trim((string) $m['name']), 'ip' => $ip,
                       'user' => trim((string) $m['user']), 'pass' => (string) $m['pass']) + $blade, array());
}

/**
 * Einen Konfigurationswert pruefen und in seine Sollform bringen.
 *
 * Rueckgabe: array(Wert|null, Beanstandungen[]) - jede Beanstandung aus
 * mo_mangel(). Bis 1.1.14 eine einzige Zeichenkette (die erste).
 *
 * C6 (Durchgang 01.10.2026, Entscheidungen Nr. 16/19, gemessen): bis 1.1.14
 * wurde hier still zurechtgebogen - Port 99999 -> 65535, "abc" -> 1,
 * Lautstaerke 500 -> 100, 0 -> 1, leere Zonen -> "1", leere Sprache -> "de",
 * leeres Thema -> "maeher", "/haus/maeher/" -> "haus/maeher" -, und
 * Formular wie Sicherung meldeten "gespeichert". Jetzt wird beanstandet und
 * nichts gespeichert. Still bleiben nur Leerraum am Rand und das
 * Kleinschreiben des Sprachkuerzels (Nr. 19/21). Ein FEHLENDER Unterschluessel
 * (aeltere Sicherung) bekommt seine Vorgabe - das ist kein Zurechtbiegen
 * einer Eingabe.
 */
function mo_wert_pruefen($k, $v)
{
    if ($k === 'meldung') {     // 1.1.41: Block der Meldungen an SignalBot (gemeinsames Modul meldung.php)
        $f = meld_block_pruefen($v, mo_meld_anlaesse());
        if (!$f) { return array($v, array()); }
        $m = array();
        foreach ($f as $x) { $m[] = mo_mangel('', $k, htmlspecialchars(meld_beanstandung_text($x, mo_meld_k()), ENT_QUOTES, 'UTF-8')); }
        return array(null, $m);
    }
    if ($k === 'schaubild') { return schaubild_block_ok($v) ? array($v, array()) : array(null, array(mo_mangel('', $k, sprintf(mo_t('TEXT.SICH_WERT'), mo_nennen_e($k))))); }
    switch ($k) {
        case 'mowers':
            if (!is_array($v)) { return array(null, array(mo_mangel('', $k, sprintf(mo_t('TEXT.SICH_WERT'), mo_nennen_e($k))))); }
            $out = array(); $liste = array(); $nr = 0;
            foreach ($v as $m) {
                $nr++;
                if ($nr > mo_max_maeher()) {
                    $liste[] = mo_mangel('', $k, sprintf(mo_t('TEXT.SICH_ZU_VIELE'), mo_max_maeher()));
                    break;
                }
                list($z, $l) = mo_maeher_pruefen($m, $nr);
                if ($l) { $liste = array_merge($liste, $l); continue; }
                if ($z !== null) { $out[] = $z; }
            }
            return array($liste ? null : $out, $liste);

        case 'notify':
            if (!is_array($v)) { return array(null, array(mo_mangel('', $k, sprintf(mo_t('TEXT.SICH_WERT'), mo_nennen_e($k))))); }
            $out = array();
            foreach (array('audio', 'push', 'fehler', 'fertig', 'messer', 'akku') as $n) {
                $out[$n] = (isset($v[$n]) && !empty($v[$n])) ? 1 : 0;
            }
            $fremd = array_diff(array_keys($v), array_keys($out));
            /* A22: der Schluesselname kommt aus einer hochgeladenen Datei
             * und geht roh in die Oberflaeche - maskiert einsetzen. */
            if ($fremd) {
                return array(null, array(mo_mangel('', $k, sprintf(mo_t('TEXT.SICH_FREMD'),
                    htmlspecialchars($k . '.' . implode(', ' . $k . '.', $fremd), ENT_QUOTES, 'UTF-8')))));
            }
            return array($out, array());

        case 'tts':
            /* Nr. 36 b, Stufe 2 (1.1.18): gegen die gemeinsame Sprachausgabe - dieselben Regeln wie das
             * Formular (ansage_formular_lesen()) und das Senden: Heimnetz fuer Adresse und Vorlage,
             * Zonen, Sprache aus zwei Buchstaben, Lautstaerken 1 bis 100. Ein Teilblock (Sicherung einer
             * aelteren Fassung) wird angenommen; fehlende Eintraege bekommen ihre Vorgabe. Eine
             * Sicherung dieses Plugins traegt nie ein Sprechtoken - traegt die Datei eines, wird sie
             * abgewiesen (kein Wert in der Meldung); die geltenden setzt der Aufrufer wieder ein. */
            if (!is_array($v)) { return array(null, array(mo_mangel('', $k, sprintf(mo_t('TEXT.SICH_WERT'), mo_nennen_e($k))))); }
            $liste = array();
            foreach (ansage_sicherung_mangel($v) as $n) {
                $liste[] = mo_mangel('', $n, mo_t($n === 'tts.google_token' ? 'TEXT.SICH_GOOGLE_TOKEN_DATEI' : 'TEXT.SICH_ALEXA_TOKEN_DATEI'));
            }
            if ($liste) { return array(null, $liste); }
            $g = '';
            $p = ansage_wert_pruefen($v, $g, mo_ansage_modi());
            if ($p === null) {
                $namen = ansage_sicherung_x3($v, mo_ansage_modi());
                return array(null, array(mo_mangel('', $namen ? implode(', ', $namen) : $k,
                    sprintf(mo_t('TEXT.SICH_TTS'), htmlspecialchars(ansage_kennung_text($g, mo_ansage_k()), ENT_QUOTES, 'UTF-8')))));
            }
            /* Robonect-eigen (C6, Nr. 19): leere Zonen beanstandet wie bis 1.1.17 (das Modul nimmt '' an
             * und spraeche dann still in Zone 1). */
            if (array_key_exists('zones', $p) && trim((string) $p['zones']) === '') {
                return array(null, array(mo_mangel('', 'tts.zones', sprintf(mo_t('TEXT.SICH_LEER_FELD'), mo_nennen_e('tts.zones')))));
            }
            list($p) = ansage_vervollstaendigen($p, 'musicserver');
            return array($p, array());

        case 'mqtt_topic':
            if (!mo_wert_taugt($v)) {
                return array(null, array(mo_mangel('mqtt_topic', $k, sprintf(mo_t('TEXT.SICH_WERT'), mo_nennen_e($k)))));
            }
            // Leerraum am Rand bleibt still (Nr. 19); ein leeres Thema nicht.
            $s = trim((string) $v);
            if ($s === '') {
                return array(null, array(mo_mangel('mqtt_topic', $k, sprintf(mo_t('TEXT.SICH_LEER_FELD'), mo_nennen_e($k)))));
            }
            if ($s[0] === '/' || substr($s, -1) === '/') {
                return array(null, array(mo_mangel('mqtt_topic', $k, sprintf(mo_t('TEXT.SICH_THEMA_RAND'), mo_nennen_e($k)))));
            }
            if (!preg_match('#^[\w/\-]+\z#', $s)) {
                return array(null, array(mo_mangel('mqtt_topic', $k, sprintf(mo_t('TEXT.SICH_WERT'), mo_nennen_e($k)))));
            }
            return array($s, array());

        case 'aktionstoken':
            if (!mo_wert_taugt($v)) { return array(null, array(mo_mangel('', $k, sprintf(mo_t('TEXT.SICH_WERT'), mo_nennen_e($k))))); }
            $s = trim((string) $v);
            // Leer ist zulaessig - das geltende Token bleibt (Handler, C8).
            if ($s !== '' && !preg_match('/^[A-Za-z0-9_\-]{8,128}\z/', $s)) {
                return array(null, array(mo_mangel('', $k, sprintf(mo_t('TEXT.SICH_WERT'), mo_nennen_e($k)))));
            }
            return array($s, array());

        case 'cache_sec':
        case 'blade_hours':
        case 'blade_base':
        case 'mqtt_enabled':
        case 'befehle_mqtt_ein':
        case 'befehle_mqtt_steuern':
        case 'stat_ein':
            $gr = mo_grenzen();
            if (is_bool($v) && $gr[$k] === array(0, 1)) { $v = $v ? 1 : 0; }
            return mo_zahl_pruefen($k, $v, $gr[$k][0], $gr[$k][1]);
        case 'ansage_regeln':     // 1.1.33: gegen den Stamm, wie das Zurueckspielen
            $g = '';
            $r = ansage_regeln_wert($v, $g);
            return $r !== null ? array($r, array())
                : array(null, array(mo_mangel('', $k, sprintf(mo_t('TEXT.SICH_WERT'), mo_nennen_e($k)))));
        case 'ansage_token_herkunft':     // 1.1.33: nur Namen der Sprechtoken mit dem Vermerk 'nachbar'
            if (!is_array($v)) { return array(null, array(mo_mangel('', $k, sprintf(mo_t('TEXT.SICH_WERT'), mo_nennen_e($k))))); }
            foreach ($v as $hk => $hv) {
                if (!in_array((string) $hk, array_values(ansage_token_felder()), true) || $hv !== 'nachbar') {
                    return array(null, array(mo_mangel('', $k, sprintf(mo_t('TEXT.SICH_WERT'), mo_nennen_e($k)))));
                }
            }
            return array($v, array());
    }
    return array(null, array(mo_mangel('', $k, sprintf(mo_t('TEXT.SICH_FREMD'),
        htmlspecialchars((string) $k, ENT_QUOTES, 'UTF-8')))));   // A22
}

/** Eine Zahl im Bereich - abgewiesen, nicht zurechtgebogen. */
function mo_zahl_pruefen($k, $v, $min, $max)
{
    if (!mo_wert_taugt($v)) { return array(null, array(mo_mangel($k, $k, sprintf(mo_t('TEXT.SICH_WERT'), mo_nennen_e($k))))); }
    $s = trim((string) $v);
    if ($s === '' || !preg_match('/^-?[0-9]+\z/', $s)) {
        return array(null, array(mo_mangel($k, $k, sprintf(mo_t('TEXT.SICH_GANZZAHL'), mo_nennen_e($k), $min, $max))));
    }
    $n = (int) $s;
    if ($n < $min || $n > $max) {
        return array(null, array(mo_mangel($k, $k, sprintf(mo_t('TEXT.SICH_BEREICH'), mo_nennen_e($k), $min, $max))));
    }
    return array($n, array());
}

/**
 * A7 - Das Merkmal gegen fremde Absender.
 *
 * htmlauth/ schuetzt gegen den unangemeldeten Aufruf - NICHT dagegen, dass
 * der Browser eines angemeldeten Bedieners ein Formular abschickt, das auf
 * einer fremden Seite steht. Die Anmeldung schickt er dabei automatisch mit.
 *
 * GEMESSEN an 1.0.13: ein POST von einer beliebigen fremden Seite mit
 * 'token_neu=1' wuerfelte das Aktionstoken neu. Danach beantwortete der
 * Endpunkt jeden Virtuellen Ausgang mit 403 - und ein Virtueller Ausgang
 * wertet die Antwort nicht aus, der Ausfall bliebe still.
 *
 * Abgeleitet, nicht gespeichert: es gibt damit keinen zweiten Wert, der
 * verlorengehen oder auseinanderlaufen kann, und es wechselt automatisch mit,
 * wenn das Aktionstoken neu gewuerfelt wird.
 *
 * Fail closed: ohne Aktionstoken gibt es kein Merkmal. Ein aus dem Leerstring
 * abgeleiteter Wert waere fuer jeden ausrechenbar und damit kein Schutz,
 * sondern die Behauptung eines Schutzes.
 */
function mo_formtoken()
{
    $cfg = mo_config();
    $t = trim((string) (isset($cfg['aktionstoken']) ? $cfg['aktionstoken'] : ''));
    if ($t === '') { return ''; }
    return hash_hmac('sha256', 'formular-v1', $t);
}

/** Das versteckte Feld - damit es in jedem Formular gleich aussieht. */
function mo_fmt_feld()
{
    return '<input data-role="none" type="hidden" name="fmt" value="'
         . htmlspecialchars(mo_formtoken(), ENT_QUOTES, 'UTF-8') . '">';
}

/**
 * 1.1.35: Die Beschreibung dieser Linie fuer das gemeinsame Sicherungsmodul
 * (Werkzeuge/gemeinsam/sicherung.php, Auftrag des Hausherrn 12.11.2026).
 * Lesen, Pruefen und Zurueckspielen macht das Modul. Bis 1.1.34 stand hier
 * eine eigene Schleife (mo_sicherung_lesen()): ein unbekannter Schluessel oben
 * und in den Bloecken notify, tts und ansage_regeln wies die ganze Datei ab,
 * ein unbekannter Schluessel in einem Maehereintrag fiel still weg, ein leerer
 * Wert wurde beanstandet, und eine Datei mit fremdem oder ohne Kennzeichen
 * wurde gelesen wie eine eigene (gemessen 15.11.2026 an 1.1.34 mit
 * Werkzeuge/sicherung_pruefstand.py --profil ist).
 *
 * Seither: das Kennzeichen 'robonect' (im Kopf jeder Sicherung seit
 * mindestens 1.1.2, bis 1.1.34 geschrieben, aber nicht gelesen) muss stimmen;
 * eine Datei mit fremdem oder ohne Kennzeichen wird als Ganzes abgewiesen.
 * Unbekannte Schluessel oben, in den Bloecken und in den Maehereintraegen
 * werden verworfen und mit Namen gemeldet, die uebrigen Werte zurueckgespielt.
 * Ein leerer Wert ueberschreibt keinen bestehenden; der bisherige bleibt und
 * wird genannt.
 *
 * Wie bisher: jeder Wert geht durch mo_wert_pruefen() (dieselbe Positivliste
 * wie das Formular, Beanstandung mit Beschriftung und Schluessel) und wird in
 * deren Sollform uebernommen; eine Datei mit Sprechtoken wird abgewiesen; eine
 * halb gueltige Datei aendert nichts, alle Beanstandungen werden gesammelt;
 * der Vermerk ansage_token_herkunft kommt nie aus einer Datei und behaelt
 * seinen geltenden Wert (Modul 1.2.1; bis 1.1.34 mo_sicherung_spaet()).
 *
 * Was fehlen darf (Regeln/05, Entscheidung des Hausherrn 12.11.2026 "Ja,
 * behalten"): die Schluessel aus mo_spaet_schluessel() und die Liste der
 * weiteren Ziele im Block tts behalten ihren geltenden Wert und werden
 * genannt. Bis 1.1.34 gingen befehle_mqtt_ein, befehle_mqtt_steuern und
 * ansage_regeln dabei auf ihre Vorgabe.
 */
function mo_sicherung_beschreibung()
{
    $p = mo_paths();
    $tts_s = array_merge(array_keys(ansage_vorgaben()), ansage_geheim());
    $tts_knoten = array();
    if (mo_mit_zielen()) {
        $tts_s[] = 'ziele';
        $tts_knoten['ziele'] = sicherung_liste(array('art', 'wo', 'laut', 'sprache', 'ein')) + array('fehlt' => 'behalten');
    }
    $schluessel = array(
        'mowers' => sicherung_liste(array('name', 'ip', 'user', 'pass', 'blade_hours', 'blade_base')),
        'notify' => sicherung_block(array('audio', 'push', 'fehler', 'fertig', 'messer', 'akku')),
        'meldung' => meld_sicherung_knoten(mo_meld_anlaesse(), mo_meld_k()),     // 1.1.41
        'schaubild' => schaubild_sicherung_knoten(array('t' => 'mo_t')),
        'tts' => sicherung_block($tts_s, $tts_knoten) + array(
            'sichern' => 'ansage_sicherung_bereinigen',
            'pruefen' => function ($w, $k = '', $neu = null, $roh = null) {
                /* Nr. 36 b (Stufe 2): eine Sicherung dieses Plugins traegt nie ein Sprechtoken - traegt die Datei
                 * eines, wird sie abgewiesen. Gemessen am Block der DATEI, denn Regel 3 des Moduls setzt ein leeres
                 * Feld vorher auf den geltenden Wert. */
                $aus = array();
                foreach (ansage_sicherung_mangel($roh) as $n) {
                    $aus[] = mo_t($n === 'tts.google_token' ? 'TEXT.SICH_GOOGLE_TOKEN_DATEI' : 'TEXT.SICH_ALEXA_TOKEN_DATEI');
                }
                if ($aus) { return $aus; }
                list(, $l) = mo_sicherung_wert('tts', is_array($w) ? ansage_sicherung_bereinigen($w) : $w);
                return $l;
            },
            'wandeln' => function ($w) {
                list($v) = mo_sicherung_wert('tts', ansage_sicherung_bereinigen($w));
                return $v;
            }),
        'ansage_regeln' => sicherung_block(array_keys(ansage_regeln_vorgaben())),
    );
    /* Jeder Wert wird in der Sollform von mo_wert_pruefen() uebernommen (Zahl als Zahl, Thema ohne Leerraum am
     * Rand, Maeherliste ohne leere Zeilen) - wie bis 1.1.34. */
    foreach (array_keys(mo_vorgaben()) as $k) {
        if ($k === 'ansage_token_herkunft') { continue; }
        if (!isset($schluessel[$k])) { $schluessel[$k] = array(); }
        if (!isset($schluessel[$k]['wandeln'])) {
            $schluessel[$k]['wandeln'] = function ($w) use ($k) {
                list($v) = mo_sicherung_wert($k, $w);
                return $v;
            };
        }
    }
    foreach (mo_spaet_schluessel() as $s) { $schluessel[$s]['fehlt'] = 'behalten'; }
    return array(
        'kennzeichen' => 'robonect',
        /* Der Kopftext wie bis 1.1.34. */
        'hinweis' => 'Einstellungen des LoxBerry-Plugins Rasenmaeher (Robonect). '
                   . 'Enthaelt Zugangsdaten des Maehers und das Aktionstoken - '
                   . 'wie ein Passwort behandeln. Die Sprechtoken fuer Alexa-NG '
                   . 'und fuer Chromecast 4 Lox NG (Google-Lautsprecher) sind nicht enthalten.',
        /* Die Fassung im Kopf kommt aus der Plugin-Datenbank bzw. plugin.cfg - keine fuenfte Stelle neben den
         * vier, die Werkzeuge/fassung_setzen.py pflegt. */
        'home' => (string) $p['lbhome'], 'ordner' => (string) $p['plugin'],
        'plugin_cfg' => dirname(dirname(__DIR__)) . '/plugin.cfg',
        'vorgaben' => mo_vorgaben(),
        'schluessel' => $schluessel,
        'nie_aus_datei' => array('ansage_token_herkunft'),
        'pruefen' => function ($k, $w) {
            list(, $l) = mo_sicherung_wert($k, $w);
            return $l;
        },
        'warnung' => function ($cfg) {
            $n = array();
            $d = mo_lade_roh();
            foreach (mo_lade_beanstandungen() as $x) {
                if (!is_array($x['pfad'])) { continue; }
                $s = sicherung_pfad_holen($cfg, $x['pfad']);
                if ($s[0] && !sicherung_lade_gleich_tief(sicherung_pfad_holen($d, $x['pfad'])[1], $s[1])) { $n[] = $x['feld']; }
            }
            return $n ? array(sprintf(mo_t('TEXT.SICH_ERSETZT'), implode(', ', $n))) : array();
        },
        'vorbereiten' => 'mo_sicherung_vorbereiten',
        'jetzt' => function () { return mo_config(); },
        't' => 'mo_t',
        'e' => 'mw_e',
    );
}

/**
 * 1.1.35: Einen Wert einer Sicherungsdatei pruefen - gegen dieselbe
 * Positivliste wie das Formular (mo_wert_pruefen()). In einer Datei werden
 * Beschriftung UND Schluessel genannt (U4, mo_nennform('datei')).
 * Rueckgabe: array(Wert in Sollform | null, Liste der Beanstandungstexte).
 * Die Texte sind fertig maskiert (mo_nennen_e()).
 */
function mo_sicherung_wert($k, $w, $neu = true)
{
    $vorher = mo_nennform();
    mo_nennform('datei');
    list($v, $l) = mo_wert_pruefen($k, $w);
    /* 1.1.41: kein Praefix auf einem gemeinsamen Bereich unter haus/ (Regeln/07) - wie im Formular. */
    if ($neu && !$l && $k === 'mqtt_topic' && is_string($v) && hb_bereich($v) !== '') {
        $l = array(mo_mangel('mqtt_topic', $k, mw_e(sprintf(mo_t('HAUSBEREICH.SICH_W'), hb_bereich($v)))));
    }
    mo_nennform($vorher);
    $texte = array();
    foreach ($l as $e) { $texte[] = $e['text']; }
    return array($v, $texte);
}

/**
 * 1.1.35: Vor dem Speichern (Rueckruf 'vorbereiten' des Moduls): die geltenden
 * Sprechtoken bleiben im Block tts (ansage_sicherung_tokens_behalten(); die
 * Sicherung traegt keine) - wie bis 1.1.34 im Handler.
 */
function mo_sicherung_vorbereiten($neu, $jetzt, $r)
{
    if (isset($neu['tts']) && is_array($neu['tts'])) {
        $neu['tts'] = ansage_sicherung_tokens_behalten($neu['tts'],
            (is_array($jetzt) && isset($jetzt['tts'])) ? $jetzt['tts'] : null);
    }
    return $neu;
}

/**
 * 1.1.35: Nach dem Zurueckspielen nachziehen und sagen, was geschah
 * (Regeln/05, Punkt 6). Rueckgabe array('ok' => ..., 'warn' => ...,
 * 'fehler' => ...), fertig maskiert.
 *
 *  - Das Aktionstoken: traegt die Datei keines, bleibt das geltende (Regel 3
 *    des Moduls); die Seite sagt dazu, dass die Adressen in Loxone weiter
 *    gelten (wie bis 1.1.34).
 *  - MQTT: Praefix oder Schalter koennen sich geaendert haben - dasselbe
 *    Raeumen, Vormerken und Nachfuehren der Abodatei wie bis 1.1.34
 *    (mo_mqtt_nach_aenderung()).
 *  - Die Befehlsbruecke folgt den Haken unter MQTT wie nach dem Speichern des
 *    Reiters MQTT (mo_bruecke_schalten()); bis 1.1.34 geschah das erst im
 *    Minutenlauf.
 *  - Der Abruf der Maeher (cron.php im Minutentakt) liest die Einstellungen
 *    bei jedem Lauf neu; einen Dienst, der dafuer neu zu starten waere, gibt
 *    es nicht.
 */
function mo_sicherung_nachziehen($jetzt, $neu_cfg, $r)
{
    $aus = array('ok' => array(), 'warn' => array(), 'fehler' => array());
    if (in_array('aktionstoken', $r['leer_behalten'], true)) { $aus['ok'][] = mo_t('TEXT.SICH_TOKEN_BLIEB'); }
    $m = mo_mqtt_nach_aenderung(is_array($jetzt) ? $jetzt : array(), is_array($neu_cfg) ? $neu_cfg : array());
    foreach ($m['ok'] as $x) { $aus['ok'][] = $x; }
    foreach ($m['fehler'] as $x) { $aus['fehler'][] = $x; }
    list($bs, $bt) = mo_bruecke_schalten();
    if ($bs === 'ein') { $aus['ok'][] = mo_t('BEFEHL.M_EIN'); }
    elseif ($bs === 'aus') { $aus['ok'][] = mo_t('BEFEHL.M_AUS'); }
    elseif ($bs === 'start_fehl') { $aus['warn'][] = sprintf(mo_t('BEFEHL.M_START_FEHL'), mw_e(mo_kuerzen($bt, 200))); }
    elseif ($bs === 'stop_fehl') { $aus['fehler'][] = sprintf(mo_t('BEFEHL.M_STOP_FEHL'), mw_e(mo_kuerzen($bt, 200))); }
    $aus['ok'][] = mo_t('TEXT.SICH_DIENST_TAKT');
    return $aus;
}

/**
 * C7 (Durchgang 01.10.2026, X-3, gemessen): wuerde die eigene Sicherung beim
 * Zurueckspielen abgewiesen? Bis 1.1.14 lieferte "Einstellungen sichern" eine
 * solche Datei ohne jeden Hinweis (Altschluessel udp_port, von Hand gesetztes
 * cache_sec=3) - der Anwender merkte es erst auf dem neuen Geraet.
 *
 * Seit 1.1.35 dieselbe Pruefung wie beim Zurueckspielen ueber das gemeinsame
 * Sicherungsmodul (sicherung_selbstpruefung()) an genau der Datei, die
 * "Einstellungen sichern" liefert. Rueckgabe: die NAMEN der beanstandeten
 * Schluessel - nie ein Wert (in der Datei steht das Kennwort).
 */
function mo_sicherung_mangel()
{
    $cfg = mo_config();
    $daten = mo_sicherung_daten($cfg);
    unset($daten['_warnung']);
    return sicherung_selbstpruefung(mo_sicherung_beschreibung(), $daten, $cfg);
}

/* ==================================================================
 * C1 - Die Selbstpruefung des Reiters Test
 * ==================================================================
 *
 * Bis 1.0.13 enthielt der Reiter vier Knoepfe, eine Legende und eine
 * Statuscode-Tabelle - aber keine einzige Pruefzeile.
 *
 * ok = 1 Haken, 0 Kreuz, 2 Strich ("nicht feststellbar"). Ein Strich ist
 * ausdruecklich KEIN Haken: was nicht gemessen werden konnte, sagt das.
 *
 * Drei Bedingungen, alle aus vorhandenen Regeln:
 *   - Der Endpunktaufruf wird zwischengespeichert (300 s). Alle Reiter werden
 *     bei jedem Seitenaufbau mitgerendert; ohne Zwischenspeicher riefe sich
 *     der Webserver bei jedem Klick selbst auf.
 *   - Jede Zeile, die ueber eine Menge urteilt, prueft zuerst, ob die Menge
 *     leer ist.
 *   - Jede Zeile, die die eigene Datei liest, meldet die Zahl der
 *     angesehenen Stellen. Eine Null ist kein Haken, sondern der Hinweis,
 *     dass nichts gemessen wurde.
 * ================================================================== */

/**
 * Den eigenen Endpunkt WIRKLICH aufrufen - auf 127.0.0.1.
 *
 * Das findet die getrennten Baeume, die keine Leseprüfung sieht: html/ und
 * htmlauth/ liegen installiert in verschiedenen Verzeichnissen, und ein
 * require ueber '..' trifft nur das ausgepackte Archiv.
 *
 * Drei Ausgaenge, nicht zwei: geantwortet und plausibel, geantwortet und
 * falsch, NICHT FESTSTELLBAR.
 */
function mo_endpunkt_probe($frisch = false)
{
    $cache = mo_paths()['datadir'] . '/endpunkt.json';
    if (!$frisch && mo_datei_frisch($cache, 300)) {
        $c = mo_json_lesen($cache);
        if (isset($c['ok'])) { return $c; }
    }
    $cfg = mo_config();
    $tok = (string) $cfg['aktionstoken'];
    $ordner = mo_paths()['plugin'];
    if ($tok === '') {
        $r = array('ok' => 0, 'text' => mo_t('TEXT.PRUEF_EP_KEIN_TOKEN'));
        mo_write_json($cache, $r);
        return $r;
    }
    $port = (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] > 0)
        ? (int) $_SERVER['SERVER_PORT'] : 80;
    $url = 'http://127.0.0.1:' . $port . '/plugins/' . rawurlencode($ordner)
         . '/mower.php?selftest=1&token=' . rawurlencode($tok);
    $antwort = false; $code = 0;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        $antwort = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (PHP_VERSION_ID < 80000) { curl_close($ch); }
    } else {
        /* Beim Bauen dieser Fassung aufgefallen: ohne curl derselbe Rueckfall
         * wie in mo_api_roh(). Fehlte er, meldete diese Zeile dauerhaft
         * "nicht feststellbar" - auch auf einer Anlage, deren Endpunkt
         * tadellos antwortet. Eine Pruefung, die auf einer ganzen
         * Geraeteklasse nie etwas messen kann, ist keine. */
        $alt = ini_get('default_socket_timeout');
        @ini_set('default_socket_timeout', '2');
        /* C1 (Durchgang 01.10.2026): mo_http_abruf() statt der alten
         * Kopfzeilen-Variable. */
        list($antwort, $code) = mo_http_abruf($url, stream_context_create(
            array('http' => array('timeout' => 5, 'ignore_errors' => true))));
        @ini_set('default_socket_timeout', (string) $alt);
    }
    if ($antwort === false) {
        $r = array('ok' => 2, 'text' => mo_t('TEXT.PRUEF_EP_UNKLAR'));
    } elseif (strpos((string) $antwort, 'SELFTEST;OK=1') !== false) {
        $r = array('ok' => 1, 'text' => sprintf(mo_t('TEXT.PRUEF_EP_JA'), $code));
    } else {
        /* A22: der Rumpf kommt vom Webserver und geht roh in die Prueflzeile.
         * Der haeufige Fall ist harmlos und trotzdem stoerend: eine
         * Apache-Fehlerseite beginnt mit <!DOCTYPE ...> und rendert als
         * NICHTS - ein rotes Kreuz ohne Begruendung. */
        $r = array('ok' => 0, 'text' => sprintf(mo_t('TEXT.PRUEF_EP_NEIN'), $code,
            htmlspecialchars(mo_kuerzen(trim((string) $antwort), 80), ENT_QUOTES, 'UTF-8')));
    }
    mo_write_json($cache, $r);
    return $r;
}

/**
 * ALLE Werte eines Maehers - unter den Namen, die auch die Vorlage traegt.
 *
 * EINE Quelle fuer drei Verbraucher: die Antwortzeile des Endpunkts, die
 * Loxone-Vorlage und die Themenliste im Reiter MQTT. Bis 1.0.13 stand die
 * Antwortzeile als feste printf-Zeichenkette in mower.php und die Feldliste
 * getrennt davon in mo_felder() - wer eines von beiden ergaenzte, musste an
 * das andere denken. Die Pruefzeile im Reiter Test haelt beide gegeneinander.
 */
function mo_werte($dev = 1, $st = null)
{
    if ($st === null) { $st = mo_state($dev); }
    $f = mo_meldeflags($dev);
    $z = mo_zusatzwerte($dev);
    return array(
        'OK' => (int) $st['ok'],                 'CODE' => (int) $st['code'],
        'MODUS' => (int) $st['modus'],           'BATT' => (int) $st['batterie'],
        'MAEHT' => (int) $st['maeht'],           'LAEDT' => (int) $st['laedt'],
        'FEHLER' => (int) $st['fehler'],         'STUNDEN' => (int) $st['stunden'],
        'DAUER' => (int) $st['dauer'],           'MESSER' => (int) $st['messer_rest'],
        'MESSERWARN' => (int) $st['messer_warn'],
        // Die Fliesskommawerte gehen mit einer Nachkommastelle hinaus.
        // number_format() und nicht printf('%.1f'): die Locale-Einstellung
        // koennte sonst ein Komma erzeugen, und Loxone liest dann nichts.
        'TEMP' => number_format((float) $st['temperatur'], 1, '.', ''),
        'FEUCHTE' => number_format((float) $st['feuchte'], 1, '.', ''),
        'WLAN' => (int) $st['wlan'],             'TIMER' => (int) $st['timer'],
        'ANN' => (int) $f['ann'],                'AUDIO' => (int) $f['audio'],
        'PUSH' => (int) $f['push'],              'PTEST' => (int) $f['ptest'],
        'TS' => (int) $z['ts'],                  'ZAEHLER' => (int) $z['zaehler'],
        'FEHLERALTER' => (int) $z['fehleralter'],
    ) + (isset($z['einsheute']) ? array(
        'EINSHEUTE' => (int) $z['einsheute'],    'MINHEUTE' => (int) $z['minheute'],
        'EINSWOCHE' => (int) $z['einswoche'],    'MINWOCHE' => (int) $z['minwoche'],
    ) : array());
}

/**
 * Die Antwortzeile fuer den Miniserver.
 *
 * Sie beginnt mit 'MOWER;', jedes Feld steht hinter einem Semikolon - genau
 * darauf sucht mo_check().
 */
function mo_zeile($dev = 1, $st = null)
{
    $teile = array('MOWER');
    foreach (mo_werte($dev, $st) as $k => $v) { $teile[] = $k . '=' . $v; }
    return implode(';', $teile);
}

/**
 * Text kuerzen, ohne mitten in einem Zeichen zu schneiden.
 *
 * OHNE mbstring. Die Erweiterung ist auf einem LoxBerry nicht zugesichert
 * (REGELN_2: php-mbstring ist auf einem PHP-7.4-LoxBerry das falsche Paket),
 * und diese Funktion wird ausgerechnet im FEHLERZWEIG der Selbstpruefung
 * gerufen: mit mb_substr() starb die Zeile genau dann, wenn sie einen Befund
 * melden sollte. Beim Bauen dieser Fassung gemessen - drei von sechs
 * Eichfaellen brachen mit "Call to undefined function mb_strlen" ab, und alle
 * drei waren die Faelle, fuer die es die Pruefung gibt.
 *
 * Geschnitten wird an einer Zeichengrenze: eine angeschnittene UTF-8-Folge am
 * Ende macht die ganze Ausgabe ungueltig.
 */
function mo_kuerzen($s, $n)
{
    $s = (string) $s;
    if ($s === '') { return '-'; }
    if (strlen($s) <= $n) { return $s; }
    $teil = substr($s, 0, $n);
    /* A17: das Muster stand mit Literalzeichen da und wurde ohne /u
     * BYTEWEISE gelesen. Aus dem ersten Teil wurde die Bytemenge
     * 0x80-0xC3, aus dem zweiten 0x80-0xC2 - alle Fuehrungsbytes ab
     * 0xC4 fielen heraus. Gemessen: eine auf halbem Gedankenstrich
     * (E2 80) abgeschnittene Zeichenkette blieb ungueltiges UTF-8,
     * also genau der Fall, gegen den die Funktion gebaut ist.
     * Jetzt ausgeschrieben - Bytes, keine Literalzeichen. */
    $ohne = preg_replace('/(?:[\xC0-\xFF][\x80-\xBF]*)$/', '', $teil);
    if (is_string($ohne)) { $teil = $ohne; }
    return $teil . '...';
}

/**
 * Passen Reiterleiste, Bereiche und Positivliste zusammen?
 *
 * Verglichen werden die MENGEN, nicht die Anzahlen: ein Bereich mit einem
 * anderen NAMEN laesst die Zahlen stimmen und fuehrt den Reiter trotzdem ins
 * Leere.
 */
function mo_reiterprobe(array $reiter, $datei)
{
    $s = (string) @file_get_contents($datei);
    if ($s === '') {
        return array(2, sprintf(mo_t('TEXT.PRUEF_DATEI_LEER'), basename($datei)));
    }
    $soll = array_keys($reiter);

    $leiste = array();
    if (preg_match_all('/data-ziel="(tab-[a-z0-9]+)"/', $s, $y)) { $leiste = $y[1]; }
    $bereiche = array();
    if (preg_match_all('/class="sm-seite[^"]*"[^>]*id="(tab-[a-z0-9]+)"/', $s, $y)) { $bereiche = $y[1]; }

    if (!$leiste)   { return array(0, mo_t('TEXT.PRUEF_REITER_LEER')); }
    $fehlt = array_values(array_diff($soll, $bereiche));
    $ueber = array_values(array_diff($bereiche, $soll));
    if ($fehlt) { return array(0, sprintf(mo_t('TEXT.PRUEF_REITER_FEHLT'), implode(', ', $fehlt))); }
    if ($ueber) { return array(0, sprintf(mo_t('TEXT.PRUEF_REITER_UEBER'), implode(', ', $ueber))); }
    $fehlt2 = array_values(array_diff($soll, $leiste));
    if ($fehlt2) { return array(0, sprintf(mo_t('TEXT.PRUEF_REITER_LEISTE'), implode(', ', $fehlt2))); }
    return array(1, sprintf(mo_t('TEXT.PRUEF_REITER_JA'), count($soll)));
}

/** Tragen alle Formulare das Merkmal gegen fremde Absender? */
function mo_formularprobe($datei)
{
    $s = (string) @file_get_contents($datei);
    if ($s === '') {
        return array(2, sprintf(mo_t('TEXT.PRUEF_DATEI_LEER'), basename($datei)));
    }
    $gesamt = 0; $ohne = 0;
    if (preg_match_all('/<form\s/', $s, $y, PREG_OFFSET_CAPTURE)) {
        foreach ($y[0] as $f) {
            $gesamt++;
            $ende = strpos($s, '</form>', $f[1]);
            $blk = substr($s, $f[1], ($ende === false ? 400 : $ende - $f[1]));
            if (strpos($blk, 'name="fmt"') === false && strpos($blk, 'mo_fmt_feld') === false) { $ohne++; }
        }
    }
    // Die leere Menge zuerst: "alle 0 von 0 sind in Ordnung" ist kein Haken.
    if ($gesamt === 0) { return array(0, mo_t('TEXT.PRUEF_FORM_LEER')); }
    if ($ohne > 0)     { return array(0, sprintf(mo_t('TEXT.PRUEF_FORM_NEIN'), $ohne, $gesamt)); }
    return array(1, sprintf(mo_t('TEXT.PRUEF_FORM_JA'), $gesamt));
}

/** Steht der Sicherungs-Download VOR dem Seitenkopf? */
function mo_downloadprobe($datei)
{
    $s = (string) @file_get_contents($datei);
    if ($s === '') {
        return array(2, sprintf(mo_t('TEXT.PRUEF_DATEI_LEER'), basename($datei)));
    }
    /* Gesucht wird die AUFRUFFORM, nicht das Wort: 'LBWeb::lbheader' steht
     * auch im erklaerenden Kommentar am Dateikopf, und eine Suche nach dem
     * Namen nimmt dessen erste Fundstelle. Beim Bauen dieser Fassung ist
     * genau das passiert - die Zeile stand auf Rot, obwohl der Zweig richtig
     * sass. Dieselbe Klasse wie die Wache, die auf den eigenen Kommentar
     * anschlaegt (REGELN_1, Abschnitt 6). */
    $dl = strpos($s, "\$_POST['mo_sichern']");
    $kopf = strpos($s, '{ LBWeb::lbheader(');
    if ($dl === false || $kopf === false) { return array(2, mo_t('TEXT.PRUEF_DL_UNKLAR')); }
    return ($dl < $kopf)
        ? array(1, mo_t('TEXT.PRUEF_DL_JA'))
        : array(0, mo_t('TEXT.PRUEF_DL_NEIN'));
}

/** Sind die erzeugbaren Loxone-Vorlagen wohlgeformt? */
function mo_vorlagenprobe()
{
    $n = 0;
    foreach (array_filter(array(mo_vorlage(1), mo_vo_vorlage(), mo_befehle_vorlage())) as $v) {
        $n++;
        $alt = libxml_use_internal_errors(true);
        $x = simplexml_load_string($v[1]);
        libxml_clear_errors();
        libxml_use_internal_errors($alt);
        if ($x === false) { return array(0, sprintf(mo_t('TEXT.PRUEF_XML_NEIN'), $v[0])); }
    }
    return array(1, sprintf(mo_t('TEXT.PRUEF_XML_JA'), $n));
}

/**
 * Stimmt die Themenliste mit dem Sendecode ueberein?
 *
 * Die Tabelle im Reiter MQTT ist die Anleitung. Sie entsteht aus derselben
 * Quelle wie der Sendecode - diese Zeile misst, dass das so bleibt.
 */
function mo_themen()
{
    /* Dieselben Schluessel, die mo_mqtt_publish() sendet - in derselben
     * Reihenfolge. Wer dort etwas ergaenzt (mo_mqtt_satz()), ergaenzt es hier.
     * Die Pruefzeile THEMEN haelt seit dem Durchgang 01.10.2026 (M8) beide
     * wirklich gegeneinander, in beide Richtungen. */
    /* A9: die Liste entsteht aus mo_thema_feld() - eine Stelle statt zwei.
     * Bis 1.1.3 stand sie hier ein zweites Mal von Hand abgeschrieben. */
    $je_maeher = array_keys(mo_thema_feld());
    $je_maeher = array_merge($je_maeher, array_keys(mo_meldeflags(1)));
    $je_maeher = array_merge($je_maeher, array_keys(mo_zusatzwerte(1)));
    return array('maeher' => $je_maeher,
                 /* status/befehle sendet der Waechter der Befehlsbruecke (1.1.24, Entwurf rb 2.2). */
                 'anlage' => array('status/ts', 'status/zaehler', 'status/ok', 'status/befehle'));
}

/**
 * Setzen Leiste UND Bereiche das sm-active serverseitig?
 *
 * Regeln/04: die zusammengesetzte CSS-Klasse ist richtig - sie macht aber
 * hausstandard_pruefen.py blind ("zusammengesetzte CSS-Klasse (nicht
 * pruefbar)"), und ein "nicht pruefbar" liest sich beim Ueberfliegen wie
 * ein Haken. Wer eine Pruefung blind macht, ERSETZT sie.
 *
 * Abweichung von der Hausvorlage: die schreibt "sm-tab<\?=", diese Linie
 * benutzt "<?php echo". Das Muster deckt deshalb beide Schreibweisen ab.
 */
function mo_smactive_probe($datei)
{
    $s = (string) @file_get_contents($datei);
    if ($s === '') {
        return array(2, sprintf(mo_t('TEXT.PRUEF_DATEI_LEER'), basename($datei)));
    }
    $anzahl   = preg_match_all('/data-ziel="tab-[a-z0-9]+"/', $s);
    $leiste   = preg_match_all('/class="sm-tab<\?[^>]*sm-active/', $s);
    $bereiche = preg_match_all('/class="sm-seite<\?[^>]*sm-active/', $s);
    if ($anzahl > 0 && $leiste >= $anzahl && $bereiche >= $anzahl) {
        return array(1, sprintf(mo_t('TEXT.PRUEF_SMACTIVE_JA'), $anzahl));
    }
    return array(0, sprintf(mo_t('TEXT.PRUEF_SMACTIVE_NEIN'), $leiste, $bereiche, $anzahl));
}

/**
 * Traegt JEDES gesendete Thema eine Retain-Entscheidung?
 *
 * A4: die Entscheidung steht in mo_mqtt_zustaende() und
 * mo_mqtt_messwerte(). Ein Feld, das jemand ergaenzt und in keiner der
 * beiden Listen eintraegt, ginge stillschweigend fluechtig hinaus - genau
 * die Sorte Luecke, wegen der die Linie bis 1.1.5 gar nichts
 * zurueckbehalten hat.
 */
function mo_retainprobe()
{
    $th = mo_themen();
    $alle = array_merge($th['maeher'], $th['anlage']);
    if (!$alle) { return array(0, mo_t('TEXT.PRUEF_RETAIN_LEER')); }
    $ohne = array();
    $ret = 0;
    foreach ($alle as $t) {
        if (!mo_mqtt_entschieden($t)) { $ohne[] = $t; continue; }
        if (mo_mqtt_retain($t)) { $ret++; }
    }
    if ($ohne) {
        return array(0, sprintf(mo_t('TEXT.PRUEF_RETAIN_NEIN'), implode(', ', $ohne)));
    }
    return array(1, sprintf(mo_t('TEXT.PRUEF_RETAIN_JA'), count($alle), $ret));
}

/**
 * Die vollstaendige Selbstpruefung.
 *
 * $datei ist die index.php der Oberflaeche; die Zeilen, die die eigene Datei
 * lesen, brauchen sie. $reiter ist die Reiterliste zur Laufzeit - sie ein
 * zweites Mal aus dem Quelltext zu lesen waere eine zweite Wahrheit.
 */
/**
 * Traegt die Aenderungssignatur jeden Wert, der ueber MQTT hinausgeht?
 *
 * Gemessen wird das VERHALTEN, nicht eine Liste - eine Liste im Quelltext
 * waere keine Pruefung. Zwei Faelle, beide Richtungen:
 *
 *   gleicher Zustand, anderer Wortlaut  -> dieselbe Signatur
 *       (sonst ginge der volle Satz jede Minute hinaus)
 *   andere Klasse, gleiche Zahlen       -> andere Signatur
 *       (sonst bliebe ein echter Wechsel liegen; genau der Fall, den
 *        1.1.7 nicht bemerkte)
 *
 * Der zweite Fall unterscheidet sich vom ersten in KEINEM Zahlenfeld -
 * nur im Grund. Er faellt deshalb ohne mo_mqtt_status() in der Signatur
 * durch, und das ist der Sinn dieser Zeile.
 */
function mo_signaturprobe()
{
    $grund = array('ok' => 0, 'name' => '-', 'code' => -1, 'modus' => -1,
                   'modus_text' => '-', 'batterie' => -1, 'laedt' => 0,
                   'fehler' => 0, 'fehlertext' => '', 'stunden' => 0,
                   'dauer' => 0, 'messer_rest' => -1, 'messer_warn' => 0,
                   'temperatur' => -999, 'feuchte' => -1, 'wlan' => -999,
                   'timer' => 0, 'maeht' => 0, 'ts' => time(), 'grundtext' => '');
    /* array_merge und nicht '+': beim '+' behielte die linke Seite ihre
     * Schluessel, und die drei Faelle waeren identisch. */
    $a = array_merge($grund, array('grund' => 'keine_antwort',
        'text' => 'Connection timed out after 3003 milliseconds'));
    $b = array_merge($grund, array('grund' => 'stumm',
        'text' => 'antwortet gerade nicht'));
    $d = array_merge($grund, array('grund' => 'anmeldung',
        'text' => 'Benutzer oder Passwort stimmen nicht (HTTP 401)'));

    $qa = mo_mqtt_signatur_quelle(1, $a);
    $qb = mo_mqtt_signatur_quelle(1, $b);
    if (!$qa || !$qb) { return array(2, mo_t('TEXT.PRUEF_SIGNATUR_LEER')); }

    $unterschied = array();
    foreach ($qa as $k => $v) {
        if (!array_key_exists($k, $qb) || $qb[$k] !== $v) { $unterschied[] = $k; }
    }
    if ($unterschied) {
        if (in_array('STATUSTEXT', $unterschied, true)) {
            return array(0, sprintf(mo_t('TEXT.PRUEF_SIGNATUR_LAUT'),
                                    implode(', ', $unterschied)));
        }
        /* Zwischen den zwei Aufrufen hat sich etwas anderes bewegt - der
         * Fehleralter zaehlt in Sekunden. Das ist kein Befund, aber auch
         * keine Messung. */
        return array(2, sprintf(mo_t('TEXT.PRUEF_SIGNATUR_UNKLAR'),
                                implode(', ', $unterschied)));
    }
    if (mo_mqtt_signatur(1, $d) === mo_mqtt_signatur(1, $a)) {
        return array(0, mo_t('TEXT.PRUEF_SIGNATUR_STUMPF'));
    }
    return array(1, sprintf(mo_t('TEXT.PRUEF_SIGNATUR_JA'), count($qa)));
}

function mo_selbsttest($datei, array $reiter, $test_offen = false)
{
    $cfg = mo_config($zustand);
    $z = array();
    $add = function ($schluessel, $ok, $text) use (&$z) { $z[] = array($schluessel, $ok, $text); };

    // --- Konfiguration
    $texte = array('ok' => 'PRUEF_CFG_OK', 'leer' => 'PRUEF_CFG_LEER',
                   'zweitschrift' => 'PRUEF_CFG_ZWEIT', 'kaputt' => 'PRUEF_CFG_KAPUTT',
                   'kaputt_ohne_zweitschrift' => 'PRUEF_CFG_KAPUTT_OHNE');
    $schl = isset($texte[$zustand]) ? $texte[$zustand] : 'PRUEF_CFG_LEER';
    $add('PRUEF.CFG_HEIL', ($zustand === 'ok' ? 1 : ($zustand === 'zweitschrift' ? 2 : 0)),
         mo_t('TEXT.' . $schl));

    $lage = mo_cfg_lage();
    if ($lage['fehlend']) {
        $add('PRUEF.CFG_VOLL', 0, sprintf(mo_t('TEXT.PRUEF_CFG_FEHLT'),
            count($lage['fehlend']), $lage['anzahl'], implode(', ', $lage['fehlend'])));
    } elseif ($lage['fremd']) {
        // U1: die Schluesselnamen kommen aus der Datei - maskiert einsetzen.
        $add('PRUEF.CFG_VOLL', 0, sprintf(mo_t('TEXT.PRUEF_CFG_FREMD'), mw_e(implode(', ', $lage['fremd']))));
    } else {
        $add('PRUEF.CFG_VOLL', 1, sprintf(mo_t('TEXT.PRUEF_CFG_VOLL'), $lage['anzahl']));
    }

    $mo_lb = mo_lade_b(true);
    $mo_la = mo_lade_beanstandungen($cfg);
    $add('SICHERUNG.K_LADE_FRAGE', $mo_la ? 0 : 1, $mo_la ? implode(' ', sicherung_lade_saetze($mo_lb, $mo_la)) : mw_e(sicherung_t('K_LADE_KEINE', $mo_lb)));

    // --- Maeher
    $liste = mo_mowers();
    if (!$liste) {
        $add('PRUEF.MAEHER', 0, mo_t('TEXT.PRUEF_MAEHER_KEINER'));
    } else {
        $gut = 0; $namen = array();
        foreach ($liste as $n => $mw) {
            $st = mo_state($n);
            if ($st['ok']) { $gut++; }
            /* U1 (Durchgang 01.10.2026, gemessen): der Name ist freier Text -
             * aus dem Formular oder aus einer fremden Sicherung - und ging hier
             * ROH in die Pruefzeile; der Reiter Test gibt die Texte unmaskiert
             * aus. Ein Name "<img src=x onerror=...>" lief damit als Skript im
             * angemeldeten Bereich, sobald der Maeher nicht antwortete. Die
             * Argumente werden maskiert, die Sprachwerte nicht (Regeln/04). */
            else { $namen[] = mw_e($mw['name']) . ' (' . mw_e($st['grundtext'] !== '' ? $st['grundtext'] : $st['text']) . ')'; }
        }
        $add('PRUEF.MAEHER', ($gut === count($liste) ? 1 : ($gut > 0 ? 2 : 0)),
             $gut === count($liste)
                ? sprintf(mo_t('TEXT.PRUEF_MAEHER_JA'), $gut)
                : sprintf(mo_t('TEXT.PRUEF_MAEHER_NEIN'), $gut, count($liste), implode('; ', $namen)));
    }

    // --- Lebenszeichen des Cron-Laufs
    $alter = mo_lauf_alter();
    $lauf = mo_lauf_lesen();
    if ($alter < 0) {
        $add('PRUEF.CRON', 0, mo_t('TEXT.PRUEF_CRON_NIE'));
    } elseif ($alter > 300) {
        $add('PRUEF.CRON', 0, sprintf(mo_t('TEXT.PRUEF_CRON_ALT'), $alter));
    } else {
        $add('PRUEF.CRON', 1, sprintf(mo_t('TEXT.PRUEF_CRON_JA'), $alter, (int) $lauf['zaehler']));
    }

    list($ok, $txt) = mo_pruef_verlauf();                $add('PRUEF.VERLAUF', $ok, $txt);
    list($ok, $txt) = mo_pruef_zeitplan();               $add('PRUEF.ZEITPLAN', $ok, $txt);

    // --- Aktionstoken
    $add('PRUEF.TOKEN', trim((string) $cfg['aktionstoken']) !== '' ? 1 : 0,
         trim((string) $cfg['aktionstoken']) !== ''
            ? mo_t('TEXT.PRUEF_TOKEN_JA') : mo_t('TEXT.PRUEF_TOKEN_NEIN'));

    // --- Der eigene Endpunkt
    $ep = mo_endpunkt_probe();
    $add('PRUEF.ENDPUNKT', (int) $ep['ok'], (string) $ep['text']);

    /* --- Nr. 36 b, Stufe 2 (1.1.18): EINE Zeile fuer die Sprachausgabe (ansage_pruefzeile()) -
     * bis 1.1.17 je eine fuer Alexa-NG und fuer Google. Ein anderes Plugin wird nur bei
     * geoeffnetem Reiter Test gefragt (selftest=1, spricht nicht), der Music Server nie. */
    list($mo_as, $mo_at) = mo_pruef_ansage($cfg, $test_offen);
    $add('PRUEF.ANSAGE', $mo_as, $mo_at);
    list($mo_ms, $mo_mt) = meld_pruefzeile(mo_meld_block($cfg), mo_meld_bean($cfg), mo_meld_k());
    $add('SIGNALMELDUNG.F_TEST', $mo_ms === -1 ? 2 : $mo_ms, mw_e($mo_mt));

    /* --- U6 (Durchgang 01.10.2026, Regeln/04, BatterieBMS 0.9.17): zuerst der
     * Schalter DIESES Plugins, dann das Gateway. Gemessen bis 1.1.14: bei
     * MQTT aus stand ein Kreuz "Es wird gesendet, aber vermutlich hoert
     * niemand zu" - obwohl das Plugin nichts sendet. Aus ist eine
     * Entscheidung, kein Fehler: grauer Strich, und die Gateway-Zeile wird
     * ebenfalls grau. */
    // 1.1.41: faellt das Themen-Praefix auf einen gemeinsamen Bereich unter haus/ (Regeln/07)?
    $mo_hb = mo_pruef_praefix_haus($cfg);
    $add('HAUSBEREICH.F_TEST', $mo_hb[0] === -1 ? 2 : $mo_hb[0], $mo_hb[1]);
    $mo_mqtt_an = !empty($cfg['mqtt_enabled']);
    $add('PRUEF.MQTT_EIN', $mo_mqtt_an ? 1 : 2,
         mo_t($mo_mqtt_an ? 'TEXT.PRUEF_MQTT_EIN_JA' : 'TEXT.PRUEF_MQTT_EIN_AUS'));
    $gw = mo_mqtt_gateway_info();
    if ($gw === null) {
        $add('PRUEF.GATEWAY', 2, mo_t('TEXT.PRUEF_GW_UNKLAR'));
    } elseif (!$mo_mqtt_an) {
        $add('PRUEF.GATEWAY', 2, sprintf(mo_t('TEXT.PRUEF_GW_AUS'),
             mo_t($gw['autostart'] ? 'TEXT.AN' : 'TEXT.AUS'),
             $gw['fassung'] > 0 ? (string) $gw['fassung'] : mo_t('TEXT.PRUEF_GW_UNBEKANNT')));
    } else {
        $add('PRUEF.GATEWAY', $gw['autostart'] ? 1 : 0,
             sprintf(mo_t($gw['autostart'] ? 'TEXT.PRUEF_GW_JA' : 'TEXT.PRUEF_GW_NEIN'),
                     $gw['fassung'] > 0 ? (string) $gw['fassung'] : mo_t('TEXT.PRUEF_GW_UNBEKANNT')));
    }

    /* --- Themenliste gegen die Feldliste
     *
     * Bis 1.1.3 stand hier eine feste 1: die Zeile zaehlte drei Zahlen und
     * verglich nichts, war also unter allen Umstaenden gruen. Jetzt wird
     * jedes Thema gegen mo_felder() aufgeloest; ein Thema ohne Feld ist ein
     * Befund und wird beim Namen genannt. Ein leerer Eintrag in
     * mo_thema_feld() heisst ausdruecklich "kein Zahlenfeld" und zaehlt
     * nicht als Luecke. */
    $th = mo_themen();
    $felder = mo_felder();
    $karte = mo_thema_feld();
    $ohne = array();
    foreach ($th['maeher'] as $mo_t_th) {
        $mo_t_f = isset($karte[$mo_t_th]) ? $karte[$mo_t_th] : strtoupper($mo_t_th);
        if ($mo_t_f === '') { continue; }
        if (!isset($felder[$mo_t_f])) { $ohne[] = $mo_t_th; }
    }
    /* M8 (Durchgang 01.10.2026, gemessen G3): dazu in BEIDE Richtungen gegen
     * den Sendecode - mo_mqtt_satz() ist der Satz, den mo_mqtt_publish()
     * sendet. Bis 1.1.14 blieb die Zeile gruen, obwohl ein zusaetzliches
     * Thema hinausging, und der Kommentar an mo_themen() versprach eine
     * Pruefung, die es nicht gab. */
    $mo_satz = array_keys(mo_mqtt_satz(mo_mqtt_probe_zustand(), 1));
    $mo_nur_gesendet = array_values(array_diff($mo_satz, $th['maeher']));
    $mo_nur_liste = array_values(array_diff($th['maeher'], $mo_satz));
    if ($mo_nur_gesendet || $mo_nur_liste) {
        $add('PRUEF.THEMEN', 0, sprintf(mo_t('TEXT.PRUEF_THEMEN_SENDECODE'),
            $mo_nur_gesendet ? mw_e(implode(', ', $mo_nur_gesendet)) : '-',
            $mo_nur_liste ? mw_e(implode(', ', $mo_nur_liste)) : '-'));
    } else {
        $add('PRUEF.THEMEN', $ohne ? 0 : 1, $ohne
            ? sprintf(mo_t('TEXT.PRUEF_THEMEN_NEIN'), implode(', ', $ohne))
            : sprintf(mo_t('TEXT.PRUEF_THEMEN'),
                      count($th['maeher']), count($th['anlage']), count($felder)));
    }

    /* --- Gruppe 2 / MQTT (1.1.24, Entwurf rb 2.4): Namenstabelle gegen die gesendeten Themen, Haken unter
     * Gateway V2, Befehlsbruecke. */
    list($ok, $txt) = mo_mqtt_namen_probe();             $add('PRUEF.NAMEN', $ok, $txt);
    list($ok, $txt) = mo_mqtt_v2_haken_lage();           $add('PRUEF.V2_HAKEN', $ok, $txt);
    list($ok, $txt) = mo_pruef_bruecke();                $add('PRUEF.BRUECKE', $ok, $txt);

    list($ok, $txt) = schaubild_pruefzeile(require dirname($datei) . '/schaubild_linie.php');
    $add('SCHAUBILD.PRUEFUNG', $ok ? 1 : 0, mw_e($txt));

    // --- Die eigene Datei
    list($ok, $txt) = mo_reiterprobe($reiter, $datei);   $add('PRUEF.REITER', $ok, $txt);
    list($ok, $txt) = mo_formularprobe($datei);          $add('PRUEF.FORMULARE', $ok, $txt);
    list($ok, $txt) = mo_downloadprobe($datei);          $add('PRUEF.DOWNLOAD', $ok, $txt);
    list($ok, $txt) = mo_vorlagenprobe();                $add('PRUEF.VORLAGEN', $ok, $txt);
    list($ok, $txt) = mo_smactive_probe($datei);         $add('PRUEF.SMACTIVE', $ok, $txt);
    list($ok, $txt) = mo_retainprobe();                  $add('PRUEF.RETAIN', $ok, $txt);
    list($ok, $txt) = mo_signaturprobe();                $add('PRUEF.SIGNATUR', $ok, $txt);

    return $z;
}

/* ==================================================================
 * Gruppe 2 / MQTT (1.1.24, 19.10.2026): Namenstabelle, Hakenliste und Befehlsbruecke
 * ==================================================================
 *
 * Grundlage: Musterprojekt/entwurf_gruppe2_rb.txt (E1-E19 wie empfohlen), ENTSCHEIDUNGEN_GRUPPE2_MQTT.md,
 * Bauvorschrift Gruppe 1 Nachtrag 2 (Hausherr 19.10.2026): fuer Werte ueber das MQTT-Gateway gibt es KEINE
 * Importvorlage - man legt je Wert einen einfachen Virtuellen Eingang an (Text: Virtuellen Texteingang), Name
 * genau so, wie das Gateway ihn vergibt. Die Namen kommen aus EINER Funktion (mo_mqtt_gateway_name()) fuer die
 * Namenstabelle im Reiter "Einbindung in Loxone", die Hakenliste unter Gateway V2, die Baustein-Listen und die
 * Selbstpruefung (Regeln/07 "Themennamen aus EINER Funktion").
 * ================================================================== */

/**
 * Der Name, unter dem das MQTT-Gateway ein Thema an den Miniserver gibt: Praefix (aus mo_mqtt_praefix()), ab Maeher 2
 * mit der Nummer, dann das Thema; "/", "%" und Leerzeichen werden "_" (Regeln/07, Umbenennungsregel beider
 * Gateway-Fassungen; Midea2Lox 4.5.17 am Geraet gemessen: jedes "/" im Thema wird "_").
 */
function mo_mqtt_gateway_name($thema, $dev = 1)
{
    $c = mo_config();
    $p = mo_mqtt_praefix(isset($c['mqtt_topic']) ? $c['mqtt_topic'] : '');
    if ((int) $dev > 1) { $p .= '/' . (int) $dev; }
    return str_replace(array('/', '%', ' '), '_', $p . '/' . (string) $thema);
}

/** Datenpunkte, die unter Gateway V2 "Noncached" brauchen: sie gehen jede Minute mit gleichem Wert hinaus (ok, das
 *  Lebenszeichen der Befehlsbruecke) - mit der Doppelt-Sperre des Gateway-Zwischenspeichers fehlten sie nach einem
 *  Neustart des Miniservers (Entwurf rb E9, wie Marstek E18). */
function mo_mqtt_noncached()
{
    return array('ok', 'status/befehle');
}

/** Themen, die das Plugin sendet, die die Musterseiten aber nicht brauchen (Entwurf rb E7): kein Haken unter V2. */
function mo_mqtt_nicht_im_muster()
{
    return array('maeherstatus', 'ts', 'zaehler', 'status/ts', 'status/ok');
}

/**
 * Die Namenstabelle (Reiter "Einbindung in Loxone", Schritt 3) - EINE Liste fuer Tabelle, Hakenliste und
 * Selbstpruefung. Reihenfolge = mo_themen(): die Themen je Maeher, dann die der Anlage (status/...). Rueckgabe je
 * Zeile array('thema', 'name', 'bedeutung', 'art' zahl|text, 'bereich', 'noncached' bool, 'im_muster' bool).
 * $dev > 1: nur die Themen je Maeher, unter seiner Nummer.
 */
function mo_mqtt_namen($dev = 1)
{
    $dev = max(1, (int) $dev);
    $th = mo_themen();
    $felder = mo_felder();
    $karte = mo_thema_feld();
    $nc = mo_mqtt_noncached();
    $ohne = mo_mqtt_nicht_im_muster();
    $texte = array('status' => 'TEXT.TH_STATUS', 'maeherstatus' => 'TEXT.TH_MAEHERSTATUS',
                   'status/ts' => 'TEXT.TH_TS', 'status/zaehler' => 'TEXT.TH_ZAEHLER',
                   'status/ok' => 'TEXT.TH_OK', 'status/befehle' => 'TEXT.TH_BEFEHLE');
    $bereich = array('status/ts' => array(0, 2000000000, 's'), 'status/zaehler' => array(0, 999, ''),
                     'status/ok' => array(0, 1, ''), 'status/befehle' => array(-1, 1, ''));
    $alle = ($dev > 1) ? $th['maeher'] : array_merge($th['maeher'], $th['anlage']);
    $aus = array();
    foreach ($alle as $t) {
        $f = isset($karte[$t]) ? $karte[$t] : strtoupper($t);
        $text = ($t === 'status' || $t === 'maeherstatus');
        if (isset($texte[$t])) {
            $bed = mo_t($texte[$t]);
        } elseif ($f !== '' && isset($felder[$f])) {
            $bed = mo_feld_text($f);
        } else {
            $bed = sprintf(mo_t('TEXT.TH_OHNE'), $t);
        }
        $b = '';
        if (!$text) {
            if (isset($bereich[$t])) {
                list($mi, $ma, $ei) = $bereich[$t];
            } elseif ($f !== '' && isset($felder[$f])) {
                list(, $mi, $ma, $ei) = $felder[$f];
            } else {
                $mi = ''; $ma = ''; $ei = '';
            }
            $b = $mi . ' … ' . $ma . ($ei !== '' ? ' ' . $ei : '');
        }
        $aus[] = array('thema' => $t, 'name' => mo_mqtt_gateway_name($t, $dev), 'bedeutung' => $bed,
                       'art' => $text ? 'text' : 'zahl', 'bereich' => $b,
                       'noncached' => in_array($t, $nc, true), 'im_muster' => !in_array($t, $ohne, true));
    }
    return $aus;
}

/** Hakenliste fuer Gateway V2 (Entwurf rb 2.4): die Zeilen der Namenstabelle mit im_muster - Maeher 1: 27 (26 Zahlen,
 *  1 Text), davon 2 Noncached. Rueckgabe je Zeile array(thema voll, Name in Loxone, Bedeutung, art, noncached). */
function mo_mqtt_hakenliste($dev = 1)
{
    $c = mo_config();
    $p = mo_mqtt_praefix(isset($c['mqtt_topic']) ? $c['mqtt_topic'] : '') . ((int) $dev > 1 ? '/' . (int) $dev : '');
    $aus = array();
    foreach (mo_mqtt_namen($dev) as $z) {
        if (!$z['im_muster']) { continue; }
        $aus[] = array($p . '/' . $z['thema'], $z['name'], $z['bedeutung'], $z['art'], $z['noncached']);
    }
    return $aus;
}

/** Die Hakenliste aller eingerichteten Maeher in der Form von gesund_haken_abgleich(). */
function mo_v2_haken_soll()
{
    $soll = array();
    foreach (array_unique(array_merge(array(1), array_keys(mo_mowers()))) as $n) {
        foreach (mo_mqtt_hakenliste($n) as $z) {
            $soll[] = array('thema' => $z[0], 'name' => $z[1], 'noncached' => (bool) $z[4]);
        }
    }
    return $soll;
}

/** Die Fakten fuer den Healthcheck (gesund.php); schreibt nichts, legt auch den Zwischenordner unter /tmp nicht an. */
function mo_gesund_lage()
{
    $p = mo_paths();
    $cfg = mo_config($zustand, false);
    $liste = mo_mowers();
    $lauf = mo_lauf_lesen();
    $alter = mo_lauf_alter();
    $start = gesund_laufzeit();
    $b = array($liste ? gesund_b_alter('LAUF', $alter, 900, 300) : gesund_b_einrichten(mo_t('GESUND.KEIN_MAEHER')));
    $da = 0; $stumm = array(); $stoerung = array();
    foreach ($alter >= 0 && $alter <= 900 ? $liste : array() as $n => $m) {
        $st = gesund_json($p['tmp'] . '/state_' . $n . '.json');
        $st = ($st === null ? array() : $st) + array('ok' => 0, 'code' => -1, 'grund' => '');
        if (!empty($st['ok'])) {
            $da++;
            if (in_array((int) $st['code'], array(7, 8), true)) { $stoerung[] = $m['name']; }
            continue;
        }
        if ($st['grund'] === 'anmeldung') {
            $b[] = array(4, sprintf(mo_t('GESUND.ANMELDUNG'), $m['name']));
            continue;
        }
        /* Beim Maehen reisst das WLAN ab: Es zaehlt die letzte Antwort, nicht der letzte Versuch. */
        $seit = isset($lauf['gut'][$n]) ? time() - $lauf['gut'][$n] : PHP_INT_MAX;
        if (($start >= 0 ? min($seit, $start) : $seit) <= 3600) { continue; }
        if (in_array($st['grund'], array('abgewiesen', 'kein_json'), true)) { $b[] = array(4, sprintf(mo_t('GESUND.ANTWORT'), $m['name'])); }
        else { $stumm[] = $m['name']; }
    }
    /* Von November bis Maerz steht ein Maeher ueblicherweise ausgeschaltet im Winterlager. */
    $winter = in_array((int) date('n'), array(11, 12, 1, 2, 3), true);
    $b[] = $winter && $stumm ? array(6, sprintf(mo_t('GESUND.WINTER'), gesund_aufzaehlung($stumm))) : gesund_b_stumm($stumm);
    $b[] = $stoerung ? array(6, sprintf(mo_t('GESUND.STOERUNG'), gesund_aufzaehlung($stoerung))) : null;
    $mqtt = !empty($cfg['mqtt_enabled']);
    return array('bereit' => (bool) $liste, 'befunde' => $b,
        'gut' => gesund_gut('LAUF', $alter, sprintf(mo_t('GESUND.ERREICHBAR'), $da, count($liste))),
        'mqtt' => $mqtt ? 'udp' : '', 'haken' => $mqtt ? mo_v2_haken_soll() : null);
}

/**
 * Stehen unter Gateway V2 die Haken? Gelesen wird config/system/subscriptions.json. Rueckgabe array(1|0|2, Klartext): 1 jeder Datenpunkt der
 * Hakenliste (alle eingerichteten Maeher) angehakt, die Noncached-Themen so markiert; 0 es fehlt etwas (genannt);
 * 2 nicht feststellbar (Gateway V1, Fassung oder Datei nicht lesbar).
 */
function mo_mqtt_v2_haken_lage()
{
    $gw = mo_mqtt_gateway_info();
    if ($gw === null || (int) $gw['fassung'] === 0) { return array(2, mo_t('TEXT.PRUEF_V2_UNKLAR')); }
    if ((int) $gw['fassung'] < 2) { return array(2, mo_t('TEXT.PRUEF_V2_V1')); }
    $p = mo_paths();
    $abo = gesund_abos(gesund_json($p['lbhome'] . '/config/system/subscriptions.json'));
    if ($abo === null) { return array(2, mo_t('TEXT.PRUEF_V2_UNKLAR')); }
    $soll = mo_v2_haken_soll();
    $fehlt = array();
    $ohne = array();
    $n_nc = 0;
    foreach ($soll as $z) {
        if ($z['noncached']) { $n_nc++; }
        if (!array_key_exists($z['thema'], $abo)) {
            $fehlt[] = $z['thema'];
        } elseif ($z['noncached'] && !$abo[$z['thema']]) {
            $ohne[] = $z['thema'];
        }
    }
    if (!$fehlt && !$ohne) { return array(1, sprintf(mo_t('TEXT.PRUEF_V2_OK'), count($soll), $n_nc)); }
    $kurz = function ($l) {
        return $l ? mw_e(implode(', ', array_slice($l, 0, 8)) . (count($l) > 8 ? ' ...' : '')) : '-';
    };
    return array(0, sprintf(mo_t('TEXT.PRUEF_V2_FEHLT'), $kurz($fehlt), $kurz($ohne)));
}

/**
 * Pruefzeile "Namenstabelle" (Entwurf rb 2.4, Bauart Abfuhrkalender B58): jeder Name der Tabelle muss ein Name sein,
 * unter dem das Gateway WIRKLICH sendet, und jedes gesendete Thema muss in der Tabelle stehen. Die Gegenseite wird
 * UNABHAENGIG von mo_mqtt_gateway_name() gebildet: aus den Themen, die mo_mqtt_publish() (mo_mqtt_satz()),
 * mo_mqtt_lebenszeichen() und die Befehlsbruecke senden, mit der Umbenennungsregel des Gateways. Rueckgabe
 * array(1|0, Text).
 */
function mo_mqtt_namen_probe()
{
    $c = mo_config();
    $w = mo_mqtt_praefix(isset($c['mqtt_topic']) ? $c['mqtt_topic'] : '');
    $gesendet = array();
    foreach (array_keys(mo_mqtt_satz(mo_mqtt_probe_zustand(), 1)) as $k) { $gesendet[] = $w . '/' . $k; }
    foreach (array('ts', 'zaehler', 'ok') as $k) { $gesendet[] = $w . '/' . $k; }               // Lebenszeichen je Maeher
    foreach (array('status/ts', 'status/zaehler', 'status/ok') as $k) { $gesendet[] = $w . '/' . $k; }
    $gesendet[] = $w . '/status/befehle';                                                       // bb_status_senden()
    $soll = array();
    foreach (array_unique($gesendet) as $t) { $soll[] = str_replace(array('/', '%', ' '), '_', $t); }
    $ist = array();
    foreach (mo_mqtt_namen(1) as $z) { $ist[] = $z['name']; }
    $nur_tabelle = array_values(array_diff($ist, $soll));
    $nur_gesendet = array_values(array_diff($soll, $ist));
    if ($nur_tabelle || $nur_gesendet) {
        return array(0, sprintf(mo_t('TEXT.PRUEF_NAMEN_NEIN'),
            $nur_tabelle ? mw_e(implode(', ', $nur_tabelle)) : '-', $nur_gesendet ? mw_e(implode(', ', $nur_gesendet)) : '-'));
    }
    return array(1, sprintf(mo_t('TEXT.PRUEF_NAMEN_JA'), count($ist)));
}

/* ---------------- Befehlsbruecke (bin/befehlsbruecke.php, Stammfassung Werkzeuge/gemeinsam) ----------------
 * Linieneigen ist nur bin/befehle_zuordnung.php. Die Bruecke ruft dieselben Funktionen wie mower.php - mo_command()
 * und mo_blade_reset() - mit Quelle 'mqtt'; die Token-Pruefung bleibt im HTTP-Endpunkt, auf dem MQTT-Weg ersetzen sie
 * die Anmeldung am Broker und die beiden Haken (Entwurf rb 3.2). */

/** Einstellungen fuer die Zuordnung (Entwurf gemeinsam 2.5): Praefix aus der EINEN Themenfunktion, annehmen = Haken
 *  "Befehle ueber MQTT annehmen" UND MQTT an, eingreifend = zweiter Haken "Maeher ueber MQTT steuern". */
function mo_befehle_einstellungen()
{
    $c = mo_config();
    $mqtt = !empty($c['mqtt_enabled']);
    return array('praefix' => mo_mqtt_praefix(isset($c['mqtt_topic']) ? $c['mqtt_topic'] : ''),
                 'annehmen' => !empty($c['befehle_mqtt_ein']) && $mqtt,
                 'eingreifend' => !empty($c['befehle_mqtt_steuern']), 'mqtt_ein' => $mqtt);
}

/** Die Rueckgabe von mo_command() (array(ok, info, art, zusatz)) fuer die Bruecke: array(bool, Grund). OK=1 heisst
 *  angenommen - auch UNVERAENDERT=1 (Gleichwert-Sperre des Plugins: derselbe Modus ging eben schon hinaus). Der Grund
 *  kommt als Wort aus GRUND bzw. der Art (NICHT_KONFIGURIERT, KEINE_ANTWORT, MODUL, BREMSE_MERKER, ANFRAGE). */
function mo_befehl_ergebnis($r)
{
    if (is_array($r) && isset($r[0]) && (int) $r[0] === 1) { return array(true, ''); }
    $g = (is_array($r) && isset($r[3]['GRUND']) && $r[3]['GRUND'] !== '') ? (string) $r[3]['GRUND']
        : ((is_array($r) && isset($r[2]) && $r[2] !== '') ? (string) $r[2] : 'fehlgeschlagen');
    return array(false, strtoupper(preg_replace('/[^a-z0-9_]/i', '', $g)));
}

/** Messerwechsel ueber die Bruecke: mo_blade_reset() wie ?cmd=blade_reset; Grund NICHT_EINGERICHTET,
 *  NICHT_ERREICHBAR, STUNDEN_FEHLT oder SCHREIBFEHLER. */
function mo_befehl_messer($dev)
{
    $g = '';
    $t = '';
    $ok = mo_blade_reset((int) $dev, $g, $t, 'mqtt');
    return array($ok === 1, $ok === 1 ? '' : strtoupper((string) $g));
}

/** Wo liegt bin/befehlsbruecke.php? Installiert unter bin/plugins/<ordner>, sonst neben dem Arbeitsordner. */
function mo_bruecke_datei()
{
    $p = mo_paths();
    $kand = array();
    if ($p['lbhome'] !== '') { $kand[] = $p['lbhome'] . '/bin/plugins/' . $p['plugin'] . '/befehlsbruecke.php'; }
    $kand[] = dirname(dirname(__DIR__)) . '/bin/befehlsbruecke.php';
    foreach ($kand as $k) {
        if (is_file($k)) { return $k; }
    }
    return '';
}

/** Die Bruecke als Bibliothek laden (BB_NUR_LADEN: kein Hauptteil). Rueckgabe true, wenn sie da ist. */
function mo_bruecke_laden()
{
    if (function_exists('bb_waechter')) { return true; }
    $f = mo_bruecke_datei();
    if ($f === '') { return false; }
    if (!defined('BB_NUR_LADEN')) { define('BB_NUR_LADEN', true); }
    require_once $f;
    return function_exists('bb_waechter');
}

/** Waechter im Minutentakt (cron.php, Bauvorschrift Gruppe 1 Nachtrag: "Linien mit PHP-Minutentakt rufen
 *  bb_waechter()"). Startet, haelt an, misst zustand.json, sendet <praefix>/status/befehle. Der Cron haelt cron.lock;
 *  befehlsbruecke.sh schliesst geerbte Deskriptoren (Brueckenbericht 4 Nr. 3). */
function mo_bruecke_waechter()
{
    if (!mo_bruecke_laden()) { return array(null, 'keine Befehlsbruecke'); }
    return bb_waechter();
}

/**
 * Direktstart bzw. -stopp beim Speichern des Reiters MQTT (Bauart fer_bruecke_schalten(), FerienFeiertage 1.2.27):
 * der Waechter startet nach einem Start hoechstens alle 600 s neu (Neustart-Bremse der Stammfassung) - ohne Direktstart
 * liefe die Bruecke nach dem Einschalten des Hakens bis zu 10 Minuten nicht. befehlsbruecke.sh start startet nur nach
 * --soll, nie als root, nie waehrend eines Updates, nie doppelt. Rueckgabe array(''|'ein'|'aus'|'start_fehl'|
 * 'stop_fehl', Ausgabe).
 */
function mo_bruecke_schalten()
{
    if (!mo_bruecke_laden()) { return array('', ''); }
    $p = bb_pfade();
    if (!$p) { return array('', ''); }
    $e = mo_befehle_einstellungen();
    $laeuft = (bool) bb_dienste();
    if ($e['annehmen']) {
        if ($laeuft) { return array('', ''); }
        list($rc, $aus) = bb_sh($p, 'start');
        if ($rc === 0 && bb_dienste()) {
            mo_log('Befehlsbruecke beim Speichern gestartet.');
            return array('ein', $aus);
        }
        mo_log('Befehlsbruecke: Start beim Speichern gescheitert (Rueckgabe ' . (int) $rc . '): ' . mo_kuerzen($aus, 200));
        return array('start_fehl', $aus);
    }
    if (!$laeuft) { return array('', ''); }
    list($rc, $aus) = bb_sh($p, 'stop');
    if ($rc === 0 && !bb_dienste()) {
        mo_log('Befehlsbruecke beim Speichern angehalten.');
        return array('aus', $aus);
    }
    return array('stop_fehl', $aus);
}

/** Die Befehlsliste der Bruecke (bb_liste(): EINE Quelle fuer Reiter und Vorlage) oder null. */
function mo_befehle_liste()
{
    if (!mo_bruecke_laden()) { return null; }
    list($z) = bb_zuordnung_laden();
    if ($z === null) { return null; }
    list($f) = bb_zuordnung_pruefen($z);
    if ($f) { return null; }
    return bb_liste($z, bb_einstellungen($z));
}

/** Vorlage "Rasenmaeher MQTT-Befehle" (bb_vorlage(), Entwurf rb E18): eigener Virtueller Ausgang an den UDP-Eingang
 *  des Gateways. Rueckgabe array(name, inhalt) oder null. */
function mo_befehle_vorlage()
{
    $l = mo_befehle_liste();
    if ($l === null) { return null; }
    $host = isset($_SERVER['HTTP_HOST']) && $_SERVER['HTTP_HOST'] !== ''
        ? preg_replace('/[^A-Za-z0-9\.\-]/', '', preg_replace('/:\d+\z/', '', (string) $_SERVER['HTTP_HOST']))
        : (gethostname() ?: 'loxberry');
    $port = mo_mqtt_udpport();
    return array('VQ_robonect_mqtt.xml', bb_vorlage($l, $host !== '' ? $host : 'loxberry', $port > 0 ? $port : 11884));
}

/** Zeile "Laeuft die Befehlsbruecke?" (Entwurf gemeinsam 2.11): array(1|0|2, Text). Gemessen wird das Erzeugnis
 *  (zustand.json: ts, abo, Zaehler) und ob ein Dienst argumentweise laeuft - wie der Waechter, nicht die PID. */
function mo_pruef_bruecke()
{
    if (!mo_bruecke_laden()) { return array(0, mo_t('BEFEHL.P_FEHLT')); }
    list($z, $fehler) = bb_zuordnung_laden();
    if ($z === null) { return array(0, sprintf(mo_t('BEFEHL.P_DEFEKT'), mw_e($fehler))); }
    list($f) = bb_zuordnung_pruefen($z);
    if ($f) { return array(0, sprintf(mo_t('BEFEHL.P_DEFEKT'), mw_e($f[0]))); }
    $c = mo_config();
    if (empty($c['befehle_mqtt_ein'])) { return array(2, mo_t('BEFEHL.P_AUS')); }
    if (empty($c['mqtt_enabled'])) { return array(2, mo_t('BEFEHL.P_MQTT_AUS')); }
    $zu = bb_zustand_lesen();
    $alter = ($zu && isset($zu['ts'])) ? time() - (int) $zu['ts'] : null;
    if (!bb_dienste()) { return array(0, mo_t('BEFEHL.P_STEHT')); }
    if ($alter === null || $alter > BB_WACHE_GRENZE) { return array(0, sprintf(mo_t('BEFEHL.P_HAENGT'), (int) $alter)); }
    if (empty($zu['abo'])) {
        return array(0, sprintf(mo_t('BEFEHL.P_OHNE_ABO'), mw_e(isset($zu['fehler']) ? (string) $zu['fehler'] : '')));
    }
    $zl = (isset($zu['zaehler']) && is_array($zu['zaehler'])) ? $zu['zaehler'] : array();
    $t = sprintf(mo_t('BEFEHL.P_LAEUFT'), date('d.m.Y H:i', isset($zu['start']) ? (int) $zu['start'] : time()),
                 isset($zl['angenommen']) ? (int) $zl['angenommen'] : 0, isset($zl['abgelehnt']) ? (int) $zl['abgelehnt'] : 0,
                 isset($zl['verworfen']) ? (int) $zl['verworfen'] : 0);
    if (!empty($zu['letzter']) && is_array($zu['letzter'])) {
        $t .= ' ' . sprintf(mo_t('BEFEHL.P_LETZTER'), mw_e((string) $zu['letzter']['name']),
                            mw_e((string) $zu['letzter']['ergebnis']), max(0, time() - (int) $zu['letzter']['zeit']));
    }
    if (!empty($zl['verworfen'])) { $t .= ' ' . mo_t('BEFEHL.P_VERWORFEN'); }
    return array(1, $t);
}

/** Die Zeilen von "befehlsbruecke.php --pruefen" (bb_pruefen()) fuer den Reiter Test; leer ohne Bruecke. */
function mo_bruecke_pruefzeilen()
{
    if (!mo_bruecke_laden()) { return array(); }
    ob_start();
    bb_pruefen();
    $aus = (string) ob_get_clean();
    return array_values(array_filter(explode("\n", $aus), 'strlen'));
}

/** Schluessel, die eine Sicherung aus einer frueheren Fassung noch nicht kennt: fehlen sie, gilt ihre Vorgabe (beide
 *  Haken der Befehlsbruecke ab Werk aus) - sonst wiese das Zurueckspielen jede Sicherung bis 1.1.23 ab. */
function mo_spaet_schluessel()
{
    /* 1.1.33: ansage_regeln - bis 1.1.32 stand der Schluessel nicht in mo_vorgaben(); eine aeltere Sicherung kennt
     * ihn trotzdem (mo_sicherung_erzeugen() gab die ganze Konfiguration aus). Fehlt er, gelten die Regeln ab Werk. */
    return array('befehle_mqtt_ein', 'befehle_mqtt_steuern', 'ansage_regeln', 'schaubild');
}

/* Der Escape-Helfer gehoert in die Bibliothek, nicht in
 * index.php: sonst steht er dem Endpunkt und jedem weiteren
 * Aufrufer nicht zur Verfuegung (Hausform, REGELN_2). */
function mw_e($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

/**
 * 1.1.41 (Entscheidung des Hausherrn 23.11.2026 "Nur gemeinsame Bereiche", Regeln/07): Zeile im Reiter Test -
 * faellt das gespeicherte Themen-Praefix auf einen gemeinsamen Bereich unter haus/? Speichern und Zurueckspielen
 * weisen ein solches Praefix ab; ein schon gespeichertes bleibt in Betrieb und ist hier rot, grau bei ausgeschaltetem MQTT.
 * Liste und Pruefung aus dem gemeinsamen Modul haus_bereiche.php. Rueckgabe array(stand, html).
 */
function mo_pruef_praefix_haus($cfg)
{
    $p = mo_mqtt_praefix(isset($cfg['mqtt_topic']) ? $cfg['mqtt_topic'] : '');
    $b = hb_bereich($p);
    if ($b !== '') {
        if (!(!empty($cfg['mqtt_enabled']))) {
            return array(-1, sprintf(mo_t('HAUSBEREICH.A_AUS'), mw_e($p), mw_e($b)));
        }
        return array(0, sprintf(mo_t('HAUSBEREICH.A_NEIN'), mw_e($p), mw_e($b)));
    }
    return array(1, sprintf(mo_t('HAUSBEREICH.A_JA'), mw_e($p)));
}

/**
 * 1.1.41: einmal je Aenderung eine Protokollzeile, solange das Praefix auf einen gemeinsamen Bereich faellt; der
 * Versand bleibt, wie er ist. Gemerkt in praefix_haus_gemeldet.txt im Datenordner. Rueckgabe der Bereich oder ''.
 */
function mo_praefix_haus_melden($cfg, $merk = null)
{
    $p = mo_mqtt_praefix(isset($cfg['mqtt_topic']) ? $cfg['mqtt_topic'] : '');
    if ($merk === null) {
        $merk = mo_paths()['datadir'] . '/praefix_haus_gemeldet.txt';
    }
    $b = hb_melden_faellig($p, $merk);
    if ($b !== '') {
        mo_log(hb_logtext($p, $b));
    }
    return $b;
}

if (!function_exists('mo_meld_block')) {

/* ---------------- Statusmeldungen an SignalBot (1.1.41, gemeinsames Modul meldung.php) ----------------
 *
 * Auftrag des Hausherrn 23.11.2026, Entscheidungen 23./24.11.2026: dieselben Anlaesse wie die Ansage, eigener Haken je
 * Anlass, ab Werk aus; Sperre, Bremse und Versand im Modul. Die Erkennung laeuft auch ohne Ausgabeart, wenn eine Meldung
 * eingeschaltet ist (mo_meld_aktiv()), und legt einen Anlass hin, wenn Ansage ODER Meldung ihn will
 * (mo_meld_will()); der Sender trennt die Wege wieder (mo_meld_nur_ansage()).
 */

/** Die meldbaren Anlaesse: Name => Beschriftung (dieselben wie die Ansage). */
function mo_meld_anlaesse()
{
    return array('fehler' => mo_t('TEXT.STRUNG_SCHLEIFENSIGNAL_VERLOREN'), 'fertig' => mo_t('TEXT.MHEN_BEENDET'), 'messer' => mo_t('TEXT.MESSERWECHSEL_FLLIG'), 'akku' => mo_t('TEXT.AKKU_UNTER_20_AUERHALB_DER_STATION'));
}

/** Die ab-Werk-Haken der Ansage dieser Linie: so stehen auch die Haken der Meldung, solange der Block nie gespeichert ist. */
function mo_meld_haken_vorgabe()
{
    return array('fehler' => 1, 'fertig' => 1, 'messer' => 1, 'akku' => 0);
}

/** Ist der Haken dieses Anlasses fuer die ANSAGE gesetzt? */
function mo_ansage_anlass_sprache($a, $cfg = null)
{
    if ($cfg === null) { $cfg = mo_config(); }
    return in_array((string) $a, array('fehler', 'fertig', 'messer', 'akku'), true) && is_array($cfg)
        && isset($cfg['notify']) && is_array($cfg['notify']) && !empty($cfg['notify']['audio']) && !empty($cfg['notify'][(string) $a])
        && ansage_hoerbar(mo_tts($cfg), mo_ansage_regeln($cfg), mo_ansage_k());
}

/** Der wirksame Block 'meldung' fuer den Betrieb (ungueltig gespeichert gilt als aus und wird im Formular genannt). */
function mo_meld_block($cfg = null)
{
    if ($cfg === null) { $cfg = mo_config(); }
    list($b) = meld_block(is_array($cfg) && array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, mo_meld_anlaesse(), mo_meld_haken_vorgabe());
    return $b;
}

/** Die Beanstandungen eines gespeicherten Blocks (leer = gueltig). */
function mo_meld_bean($cfg = null)
{
    if ($cfg === null) { $cfg = mo_config(); }
    list(, $f) = meld_block(is_array($cfg) && array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, mo_meld_anlaesse(), mo_meld_haken_vorgabe());
    return $f;
}

/** Ist irgendein Anlass zur Meldung eingeschaltet? Dann laeuft die Erkennung auch ohne Ausgabeart. */
function mo_meld_aktiv($cfg = null)
{
    return meld_irgendein_an(mo_meld_block($cfg));
}

/** Will die Ansage ODER die Meldung diesen Anlass? */
function mo_meld_will($a, $cfg = null)
{
    if ($cfg === null) { $cfg = mo_config(); }
    return mo_ansage_anlass_sprache($a, $cfg) || meld_anlass_an(mo_meld_block($cfg), (string) $a);
}

/** Der Kontext des Moduls: Datenordner (data/plugins/<ordner>, daraus der Absender) und Texte - wie bei der Ansage. */
function mo_meld_k()
{
    return (function () { $p = mo_paths(); $d = isset($p['datadir']) ? (string) $p['datadir'] : ''; return array('plugin' => basename($d), 'ordner' => ($d !== '' && @is_dir($d)) ? $d : mo_tmpdir()) + mo_ansage_k(); })();
}

/** Fuer die Ansage nur Eintraege, deren Ansage-Haken gesetzt ist; ein Eintrag ohne bekannten Anlass bleibt wie bisher. */
function mo_meld_nur_ansage(array $l, $cfg = null)
{
    if ($cfg === null) { $cfg = mo_config(); }
    $anl = mo_meld_anlaesse();
    $aus = array();
    foreach ($l as $e) {
        if (is_array($e) && array_key_exists(meld_anlass_von($e), $anl) && !mo_ansage_anlass_sprache(meld_anlass_von($e), $cfg)) { continue; }
        $aus[] = $e;
    }
    return $aus;
}

/** Fiel eine Stoerung in die Sperre und haelt sie an: die Wege, auf denen sie jetzt noch einmal zu legen ist (meld_nachholen()). */
function mo_meld_nachholen($s, $stand, $jetzt)
{
    if (!function_exists('meld_nachholen')) { return ''; }
    $d = mo_paths()['datadir'];
    return meld_nachholen($s, $stand, $jetzt, $d, function () use ($d, $s) {
        $c = mo_config();
        $a = strtok($s, '|');
        return array('block' => mo_meld_block($c), 'm' => mo_meld_block($c)['sperre_min'], 'a' => mo_ansage_regeln($c)['sperre_min'], 'ordner' => $d,
            'ansage' => mo_ansage_anlass_sprache($a, $c));
    });
}

/** Die Eintraege an SignalBot melden. Protokoll: eine Zeile, wenn gesendet oder gescheitert (nie der Text). */
function mo_meld_senden(array $l, $cfg = null)
{
    if ($cfg === null) { $cfg = mo_config(); }
    $b = mo_meld_block($cfg);
    if (empty($b['ein']) || !$l) { return null; }
    $a = meld_regel_senden($l, $b, mo_meld_k());
    if ($a['regel'] === '' || in_array($a['regel'], array('BREMSE', 'STAND', 'ORDNER'), true)) {
        mo_log(meld_regel_kurz($a));
    }
    return $a;
}

/** Der Knopf "Testmeldung senden": array(angenommen, Satz). Geht an Haken, Sperre und Bremse vorbei. */
function mo_meld_test()
{
    $r = meld_testmeldung(mo_meld_k());
    mo_log('Testmeldung an SignalBot: ' . ($r[0] ? 'angenommen' : 'nicht angenommen'));
    return $r;
}

/** Der Block im Einstellungsformular (unter den Ansage-Regeln, im selben Formular), mit Lage und Knopf. */
function mo_meld_form_html($cfg = null, array $h = array())
{
    if ($cfg === null) { $cfg = mo_config(); }
    $e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
    $k = mo_meld_k();
    $o = array();
    /* 1.1.41: unsichtbarer Doppel des Speicherknopfs VOR dem Knopf Testmeldung - die Eingabetaste in einem Textfeld
     * loest den ersten Absendeknopf des Formulars aus; sie soll speichern wie bisher, nicht die Testmeldung senden. */
    $o[] = '<button data-role="none" type="submit" tabindex="-1" aria-hidden="true" style="position:absolute;left:-10000px;top:auto;width:1px;height:1px;overflow:hidden"></button>';
    $o[] = '<h3>' . $e(meld_t('TITEL', $k)) . '</h3>';
    $o[] = meld_formular_html(mo_meld_block($cfg), mo_meld_anlaesse(), $h, $k);
    list(, $lage) = meld_pruefzeile(mo_meld_block($cfg), mo_meld_bean($cfg), $k);
    $o[] = '<div class="sm-hilfe">' . $e(meld_t('F_TEST', $k) . ' ' . $lage) . '</div>';
    $o[] = '<div class="sm-knopfreihe"><button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="meld_test" value="1">'
         . $e(meld_t('K_TEST', $k)) . '</button></div>';
    return implode("\n", $o) . "\n";
}
}
