<?php
/**
 * Rasenmaeher (Robonect) - minutlicher Cron-Lauf
 *
 * 1. Konfiguration vervollstaendigen (der Dienst ist die zweite Stelle,
 *    an der ein fehlender Schluessel einmal geschrieben wird).
 * 2. Status aller Maeher aktualisieren (Cache-schonend).
 * 3. Ereignisse melden: Fehler, Schleifensignal verloren, Maehen beendet,
 *    Messerwechsel faellig, schwacher Akku.
 * 4. Das Lebenszeichen fortschreiben.
 * 5. MQTT bei Aenderung (nur die geaenderten Themen), halbstuendlich der volle
 *    Satz, danach das Lebenszeichen; ausgetragene Maeher bekommen einmal '-'.
 *    Ohne eingerichteten Maeher geht fuer Maeher 1 "nicht eingerichtet" hinaus (1.1.24, E5).
 * 6. Der Waechter der Befehlsbruecke (1.1.24, bin/befehlsbruecke.php).
 *
 * Die Reihenfolge 4 vor 5 ist seit 1.1.6 wichtig (A6): mo_mqtt_publish()
 * las lauf.json, bevor mo_lauf_vermerken() es geschrieben hatte.
 */

require_once __DIR__ . '/mower_lib.php';

/* ==================================================================
 * A1 (04.09.2026): DIESER LAUF GEHOERT NICHT INS NETZ
 * ==================================================================
 *
 * Die Datei liegt unter webfrontend/html/ und wird damit unter
 * /plugins/<ordner>/cron.php OHNE Anmeldung ausgeliefert. Gemessen am
 * Pruefstand: ein Aufruf von aussen antwortete HTTP 200 mit
 * "OK;GEMESSEN=1;MAEHER=1;ZAEHLER=1", schrieb lauf.json und trieb den
 * Laufzaehler ueber fuenf weitere Aufrufe von 1 auf 6.
 *
 * Das ist genau die Auskunft, die der Miniserver braucht, um einen
 * STEHENDEN Cron zu erkennen (siehe mower.php, Abschnitt "Warum TS und
 * ZAEHLER dazugehoeren"). Von aussen vorwaerts getrieben ist sie wertlos:
 * ein toter Cron sieht dann aus wie ein lebender. Derselbe Aufruf loeste
 * ausserdem den MQTT-Versand und - bei gesetztem Haken - eine Ansage aus.
 *
 * Der Riegel steht VOR jeder Wirkung. Der Cron ruft "php .../cron.php"
 * und laeuft damit unter der Kommandozeile; er bleibt unberuehrt.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "CRON;OK=0;ERR=NUR_CLI\n";
    exit(1);
}

/* ==================================================================
 * Nachlese 25.09.2026: drei Riegel VOR jeder Wirkung
 * ================================================================== */

/* 1. --mqtt-leeren: nur fuer uninstall/uninstall. Es laeuft als root und
 *    darf deshalb nichts anlegen - kein Protokoll, keinen Zwischenspeicher,
 *    keine Sperrdatei; der Riegel mo_nur_lesen() haelt auch mo_config()
 *    davon ab, eine Konfiguration zu heilen (mo_mqtt_leeren()). */
if (isset($argv[1]) && $argv[1] === '--mqtt-leeren') {
    mo_nur_lesen(true);
    if (mo_paths()['lbhome'] === '') {
        echo '<INFO> MQTT: keine LoxBerry-Wurzel - zurueckbehaltene Themen wurden nicht geleert.' . "\n";
        exit(0);
    }
    exit(mo_mqtt_leeren() === 1 ? 1 : 0);
}

/* 2. Ohne Wurzel, und aus einem Archiv, das nicht in der Anlage liegt,
 *    nichts messen, nichts senden, nichts schreiben (mo_paths(),
 *    Archivmodus). Bis 1.1.12 zaehlte ein cron.php aus einem Archiv unter
 *    einer echten Wurzel das lauf.json der Anlage hoch und fragte ihren
 *    Maeher (in WSL gemessen, Pruefung-Robonect-1.1.12, Fall W3). */
mo_keine_wurzel_abbruch('cron.php');

/* 3. Die Upgrade-Marke (mo_upgrade_marke_gilt()): solange die Installation
 *    laeuft, setzt der Takt aus. Protokolliert wird ueber mo_log_roh():
 *    mo_log() liest fuer die Kennwortmaskierung die Konfiguration, und die
 *    wuerde mo_config() in der Luecke aus der Zweitschrift neu schreiben. */
if (mo_upgrade_marke_gilt()) {
    mo_log_roh('Cron: eine Aktualisierung laeuft (' . basename(mo_paths()['marke'])
        . ') - dieser Lauf wird ausgesetzt.');
    echo "SKIP;GRUND=AKTUALISIERUNG\n";
    exit(0);
}

/* ==================================================================
 * EINE SPERRE, WEIL DIESER LAUF INS NETZ GEHT
 * ==================================================================
 *
 * Der Lauf startet jede Minute. Ein Maeher, der Pakete verwirft, kostet je
 * Abruf bis zur Zeitgrenze - bei mehreren Maehern kann ein Durchgang damit
 * ueber die Minute hinauskommen und auf den naechsten treffen. Zwei Laeufe
 * schreiben dann dieselben Dateien unter /tmp/robonect/.
 *
 * Die Sperrdatei traegt die Prozessnummer, damit im Protokoll steht, WER
 * noch laeuft. Rechte VOR dem Inhalt.
 *
 * Eine verwaiste Sperre (Rechner abgestuerzt) wuerde den Dienst dauerhaft
 * stilllegen - deshalb die Altersgrenze: nach 15 Minuten gilt sie als tot.
 * Der Wert liegt deutlich ueber dem laengsten denkbaren Durchgang.
 */
$mo_sperre = mo_tmpdir() . '/cron.lock';
$mo_fh = @fopen($mo_sperre, 'c');
if ($mo_fh === false) {
    mo_log('Der Cron-Lauf konnte seine Sperrdatei nicht anlegen: ' . $mo_sperre);
    echo "FEHLER;GRUND=SPERRE\n";
    exit(1);
}
@chmod($mo_sperre, 0644);

/* A13 (04.09.2026): flock statt Vorpruefung.
 *
 * Bis 1.1.3 stand hier "is_file() und filemtime() < 900, sonst schreiben".
 * Zwischen der Pruefung und dem Schreiben lag ein Fenster, in dem ein
 * zweiter Lauf dieselbe Pruefung bestand - beide liefen dann parallel und
 * schrieben dieselben Dateien. Die Abschlussfunktion loeschte die Sperre
 * ausserdem nach PFAD: der zweite Lauf raeumte beim Beenden die Sperre des
 * ersten weg, der noch lief.
 *
 * flock() entscheidet ohne dieses Fenster. Die Altersgrenze von 900 s
 * entfaellt damit ersatzlos, und zwar zum Besseren: eine verwaiste Sperre
 * kann es nicht mehr geben. Stirbt der Prozess, gibt das Betriebssystem
 * die Sperre sofort frei - kein Warten auf eine Frist, egal ob der Rechner
 * abgestuerzt ist oder jemand den Lauf abgebrochen hat.
 *
 * Die Datei bleibt liegen: sie unter einer gehaltenen Sperre zu loeschen,
 * ist die naechste Wettlaufstelle. Sie steht auf der Ramdisk und ist nach
 * einem Neustart ohnehin fort.
 */
if (!flock($mo_fh, LOCK_EX | LOCK_NB)) {
    $mo_wer = trim((string) @file_get_contents($mo_sperre));
    $mo_seit = time() - (int) @filemtime($mo_sperre);
    fclose($mo_fh);
    echo 'SKIP;GRUND=LAEUFT_NOCH;SEIT=' . $mo_seit . 's;PID=' . $mo_wer . "\n";
    exit(0);   // Ein uebersprungener Lauf ist KEIN Fehler.
}
ftruncate($mo_fh, 0);
fwrite($mo_fh, (string) getmypid());
fflush($mo_fh);
/* Das Handle bleibt bis zum Ende des Laufs offen - es IST die Sperre.
 * Freigegeben wird das eigene Handle, nicht ein Pfad. */
register_shutdown_function(function () use ($mo_fh) {
    if (is_resource($mo_fh)) { @flock($mo_fh, LOCK_UN); @fclose($mo_fh); }
});

/* Vervollstaendigen: fehlt ein Schluessel, wird er EINMAL geschrieben. Der
 * Dienst muss das koennen, weil er auf einer Anlage laufen kann, deren
 * Oberflaeche seit dem Update niemand geoeffnet hat. */
$mo_cfg = mo_dienst_pflege();

/* M7 (Durchgang 01.10.2026): die Abodatei des Gateways folgt dem Praefix -
 * geschrieben wird nur, wenn sie abweicht (mo_abo_datei()). */
mo_abo_datei(isset($mo_cfg['mqtt_topic']) ? $mo_cfg['mqtt_topic'] : '', true);

mo_events_check();

/* Hat dieser Lauf wirklich GEMESSEN? Ein Lauf, bei dem alle Maeher
 * schweigen, ist ein Lauf - aber keine Messung, und beides gehoert
 * unterschieden. Ohne eingerichteten Maeher gibt es nichts zu messen. */
$mo_gemessen = 0;
$mo_anzahl = 0;
$mo_stand = array();
$mo_gut = array();

/* ERST MESSEN. Der zweite Durchgang unten kostet nichts: mo_state()
 * speichert das Ergebnis zwischen - auch das gescheiterte. */
$mo_liste = mo_mowers();
foreach ($mo_liste as $n => $m) { $mo_stand[$n] = mo_state($n); }
foreach ($mo_stand as $n => $st) {
    if (!mo_noch_da($n, $mo_liste[$n])) { unset($mo_stand[$n]); continue; }
    $mo_anzahl++;
    if (!empty($st['ok'])) { $mo_gemessen = 1; $mo_gut[] = $n; }
}

/* DANN das Lebenszeichen fortschreiben - und ZWAR VOR dem Senden.
 *
 * A6 (06.09.2026, gemessen): bis 1.1.5 stand diese Zeile UNTER der Schleife.
 * mo_mqtt_publish() las lauf.json also noch im alten Stand, und in einem
 * einzigen Lauf gingen erst der alte, dann der neue Zaehler hinaus:
 *
 *     publish maeher/status/ts       0            <- alt
 *     publish maeher/status/zaehler  0
 *     publish maeher/status/ts       1788652847   <- neu
 *     publish maeher/status/zaehler  1
 *
 * Es wird IMMER fortgeschrieben, auch wenn kein Maeher geantwortet hat -
 * genau dann ist es am wichtigsten: es unterscheidet "der Cron laeuft, der
 * Maeher schweigt" von "der Cron laeuft gar nicht mehr". */
$mo_lauf = mo_lauf_vermerken($mo_gemessen, $mo_gut);
foreach ($mo_stand as $n => $st) { mo_verlauf_vermerken($n, $st); }

/* DANN senden.
 *
 * Gruppe 2 / MQTT (1.1.24, Entwurf rb E5): ohne eingerichteten Maeher ging ueber MQTT ausser dem
 * Lebenszeichen nichts hinaus - in Loxone blieb maeher_ok auf 1 stehen, wenn jemand den Maeher austrug. Jetzt
 * geht fuer Maeher 1 derselbe Satz wie ueber HTTP hinaus: ok 0, code -1 (mo_state() ohne Maeher). Gezaehlt
 * und gemessen wird dabei nichts. */
$mo_senden = $mo_stand ? $mo_stand : array(1 => mo_state(1));
foreach ($mo_senden as $n => $st) {
    /* A5 (06.09.2026, gemessen): bis 1.1.5 stand hier eine von Hand
     * geschriebene Liste aus sieben Angaben. temperatur, feuchte, wlan,
     * dauer, timer und messer_rest fehlten darin. Gemessen: Temperatur von
     * 21,5 auf 33,3, Feuchte 48 auf 11, WLAN -55 auf -88 - ueber MQTT
     * gingen DREI Datagramme hinaus (nur das Lebenszeichen), ueber HTTP im
     * selben Augenblick TEMP=33.3;FEUCHTE=11.0;WLAN=-88. Wer auf MQTT
     * umstellte, bekam eine Temperaturkurve mit halbstuendlichen Stufen.
     *
     * Die Signatur entsteht jetzt aus dem VOLLEN Wertsatz, also aus
     * derselben Quelle wie die Antwortzeile - sie steht damit auch bei
     * einem kuenftigen Feld von selbst richtig.
     *
     * TS und ZAEHLER bleiben ausdruecklich draussen: sie aendern sich bei
     * JEDEM Durchgang, und mit ihnen in der Signatur ginge der ganze
     * Wertsatz jede Minute hinaus. Sie gehen ueber mo_mqtt_lebenszeichen(),
     * und zwar ebenfalls jede Minute.
     *
     * Die Meldeflags (ann, audio, push, ptest) stecken in mo_werte() und
     * bleiben damit in der Signatur - ann und ptest aendern sich ohne
     * Zustandswechsel, allein durch Zeitablauf, und das Fenster von ptest
     * ist nur fuenf Minuten breit. */
    /* 1.1.8 (07.09.2026, am Geraet gemessen): bis 1.1.7 entstand die
     * Signatur hier aus mo_werte() allein - also ohne den Statustext,
     * der als Thema <praefix>/status hinausgeht. Sechs Minuten lang
     * wechselte der Text, ohne dass etwas gesendet wurde. Die Quelle
     * steht jetzt an EINER Stelle in der Bibliothek, und der Text geht
     * auf seine Klasse zurueckgefuehrt mit ein. */
    /* M6 (Durchgang 01.10.2026, Entscheidung Nr. 26): bei einer Aenderung
     * gehen nur die geaenderten Themen hinaus, der volle Satz alle 30 min
     * (und nach Neustart, Praefix- oder Schalterwechsel - dann fehlen die
     * Merker). M3: Signatur und Merker werden NUR geschrieben, wenn wirklich
     * gesendet wurde - bis 1.1.14 auch bei MQTT aus, und nach dem
     * Einschalten stand bis zu 30 min der alte Zustand im Broker. */
    $sig = mo_mqtt_signatur($n, $st);
    $sigf = mo_tmpdir() . '/mqtt_sig_' . $n . '.txt';
    $beat = mo_tmpdir() . '/mqtt_beat_' . $n;
    $old = is_file($sigf) ? (string) file_get_contents($sigf) : '';
    $mo_voll = !is_file($beat) || time() - filemtime($beat) > 1800;
    $mo_art = $mo_voll ? 'voll' : ($sig !== $old ? 'aenderung' : '');
    if ($mo_art !== '' && mo_mqtt_publish($st, $n, $mo_art)) {
        @file_put_contents($sigf, $sig);
        if ($mo_voll) { @touch($beat); }
    }
}

/* ZULETZT das Lebenszeichen senden, ohne auf einen Zustandswechsel zu
 * warten: der Zeitstempel aendert sich bei JEDEM Durchgang, und ueber MQTT
 * gibt es kein Alter - nur einen Zeitstempel, der frisch sein muss. Der
 * Doppelt-senden-Filter oben wird dafuer uebergangen. Seit 1.1.6 gehen
 * hier auch <praefix>/ts und <praefix>/zaehler je Maeher mit (A6). */
mo_mqtt_lebenszeichen($mo_stand);

/* M4 (Durchgang 01.10.2026): ist die Zahl der Maeher gesunken, bekommen die
 * weggefallenen einmal '-' auf ihre Zustandsthemen (mo_mqtt_ausgetragen()). */
mo_mqtt_ausgetragen();

/* Gruppe 2 / MQTT (1.1.24): der Waechter der Befehlsbruecke (Bauvorschrift Gruppe 1, Nachtrag: "Linien mit
 * PHP-Minutentakt rufen bb_waechter()"). Er startet und haelt an, misst zustand.json und sendet
 * <praefix>/status/befehle (1 laeuft, 0 aus, -1 gestoert; nie retained). Dieser Lauf haelt cron.lock -
 * befehlsbruecke.sh schliesst geerbte Deskriptoren, der Dienst erbt die Sperre nicht (Brueckenbericht 4 Nr. 3). */
mo_bruecke_waechter();

foreach ($mo_stand as $n => $st) { mo_zeitplan_pflegen($n, $st); }

echo 'OK;GEMESSEN=' . $mo_gemessen . ';MAEHER=' . $mo_anzahl
   . ';ZAEHLER=' . (int) $mo_lauf['zaehler'] . "\n";
