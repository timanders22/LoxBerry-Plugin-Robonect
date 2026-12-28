# LoxBerry-Plugin: Rasenmäher (Robonect)

Bindet einen Mähroboter mit **Robonect-Modul** (HX/Hx+) an Loxone an — und nimmt
dabei vor allem eines aus der Loxone-Projektdatei heraus: **das Passwort**.

Bisher übliche Praxis ist eine URL wie
`http://mäher/xml?user=admin&pass=geheim&cmd=status` direkt im virtuellen Eingang.
Damit steht das Klartext-Passwort in der Projektdatei, in jedem Backup und in
jeder Datei, die man zur Fehlersuche weitergibt. Dieses Plugin hält die
Zugangsdaten lokal (Dateirechte 0600, HTTP-Basic-Auth) — die Werte gehen über MQTT
an das MQTT-Gateway (Virtuelle Eingänge im Miniserver), Befehle über die Befehlsbrücke
(zwei Haken im Reiter MQTT, ab Werk aus). Für bestehende Anlagen bleibt der Weg über
`http://loxberry/plugins/robonect/mower.php` mit Aktionstoken.

Kompatibel mit LoxBerry 3.x und **LoxBerry 4** (reines PHP, PHP 7.4 und 8.x).

Die Bausteine der beiden Baustein-Listen aus dem Reiter *Einbindung in Loxone* stehen fertig verbunden
auf den Seiten „Robonect“ und „Robonect Steuerung“ im [LoxBerry-Plugins Musterprojekt](https://github.com/timanders22/LoxBerry-Plugins-Musterprojekt),
einer gemeinsamen Projektdatei mit allen Plugin-Seiten und Vorlagen.

## Neu in 1.1.47

- **Zeitplan in „Standby“:** Steht der Mäher auf Automatik und wartet auf die nächste Mähzeit, meldet er für den Timer den Wert 2 (`TIMER`, MQTT `timer`). Der Statusbaustein „Betriebsart“ aus der Baustein-Liste kannte nur 0 und 1 und zeigte dann „Automatik, kein Timer aktiv“. Jetzt gibt es eine eigene Zeile: „Automatik, Timer in Standby – wartet auf die nächste Mähzeit“.
- **Zurückgestellte Uhr:** Sprang die Uhr des LoxBerry zurück, hielt das Plugin den letzten Stand des Mähers fest, bis die alte Uhrzeit wieder erreicht war; Loxone bekam so lange alte Werte. Zeitstempel in der Zukunft zählen jetzt nicht mehr, der nächste Minutenlauf fragt den Mäher neu. Auch die Befehlsbrücke (1.0.7) nimmt denselben MQTT-Befehl nach einem solchen Sprung wieder an, statt ihn weiter als „wiederholt“ abzulehnen.
- **Kennwörter in Beanstandungen:** Nennt das Plugin einen ungültigen Eintrag aus der Einstellungsdatei, zeigt es darin auch ein Kennwort innerhalb einer Adresse (`http://name:kennwort@…`) nur noch als `***`. Die eigenen Kennwort- und Tokenfelder waren schon vorher unkenntlich.
- **Importvorlage:** `MOWER_TIMER` ist jetzt ein Analogeingang von -1 bis 2; bisher war er digital und konnte nur 0 und 1 zeigen.
- **Bestehende Anlagen** ändern sich nicht von selbst. Im Statusbaustein die Zeile „V1 = 0 und V2 = 2“ vor „V1 = 0“ ergänzen. Wer die Werte über HTTP holt, stellt den Eingang `MOWER_TIMER` in Loxone Config auf analog um, mit 2 als größtem Wert; über MQTT ist am Eingang nichts zu ändern. Thema, Feldname und die Werte 0, 1 und -1 bedeuten dasselbe wie bisher.
- **Ansagen:** Die Korrektur aus 1.1.46, nach der Sprechtoken und Geräteadresse bei einem ungültigen Eintrag erhalten bleiben, steckt jetzt im gemeinsamen Baustein (1.5.4). Am Verhalten ändert sich dadurch nichts.

## Neu in 1.1.46

**Neu im Reiter „Schaubild“**

- **Letzte 24 Stunden:** eine Zeitleiste je Mäher (mäht, lädt, unterwegs, parkt, Störung, keine Verbindung) mit der Summe der Mähdauer, dazu der Verlauf von Akku und Temperatur. Wo Werte fehlen, bleibt eine Lücke. Der Verlauf liegt nur im Arbeitsspeicher und beginnt nach einem Neustart des LoxBerry neu.
- **Mähdauer der letzten 7 Tage** als Balken, bei mehreren Mähern gestapelt. Dafür muss „Einsätze und Mähdauer mitzählen“ eingeschaltet sein (ab Werk aus). Dann nennt der Ring „Messer“ ab drei Mähtagen auch, wann der nächste Wechsel etwa fällig ist.
- **Zeitplan der nächsten 7 Tage:** die im Mäher eingestellten Zeiten, einmal je Stunde gelesen; ein älterer Stand nennt sein Datum. Meldet der Mäher den nächsten Start, steht er auf der Karte und in `?json=1` als `naechster` (Unixzeit, sonst `null`).
- **Mähauftrag:** Der Mäher mäht ab sofort so viele Minuten, fährt dann zur Ladestation und bleibt dort, bis „Automatik“ kommt. Das geht mit einem Regler im Schaubild (30 bis 240 Minuten, bei höchstens zwei Mähern) und über MQTT mit `<präfix>/befehl/auftrag` (15 bis 480). Der Regler braucht den Haken „Regler im Schaubild dürfen schalten“, der Weg über MQTT die Haken „Befehle über MQTT annehmen“ und „Mäher über MQTT steuern“; alle drei sind ab Werk aus. Wer die beiden MQTT-Haken schon gesetzt hat, kann den Befehl sofort nutzen; in der Vorlage der MQTT-Befehle ist er enthalten. An einem echten Mäher ist er noch nicht erprobt.
- Reiter *Test*: neue Zeilen zum Verlauf und zum Zeitplan.

**Behoben – Zustand und Befehle**

- **Störung mit Umlaut:** Das Modul schickt seine Fehlertexte in einer älteren Zeichenkodierung. Enthielt der Text einen Umlaut, galt der Mäher als nicht erreichbar, und die Störung wurde weder angezeigt noch gemeldet.
- **„Zur Ladestation“ ging verloren:** Kam der Befehl innerhalb einer Minute ein zweites Mal und lag „Starten“, „Anhalten“ oder ein Befehl mit unbekanntem Ausgang dazwischen, auch ein langsam beantwortetes „Starten“, meldete das Plugin „angenommen“, schickte ihn aber nicht.
- **Träge Nebenabfragen:** Antwortete das Modul auf die Fehlerliste oder die Klimawerte zu langsam, galt der Mäher eine Minute lang als nicht erreichbar. Bleiben die Klimawerte zweimal hintereinander aus, fragt das Plugin erst nach zehn Minuten wieder, statt bei jedem Abruf darauf zu warten.
- **Mäher entfernt oder getauscht:** Der nachrückende Mäher erbte Wartezeiten und Sperren des früheren. Jetzt verfallen sie, wenn unter der Nummer ein anderer Mäher steht.
- **Kacheln** zeigen einen Strich, wenn ein Wert fehlt, statt „-1 %“ oder „-999 °C“.
- `?dev=` nimmt keinen angehängten Zeilenumbruch mehr an. `?ptest=1` meldet einen Fehler (HTTP 500, `ERR=SCHREIBFEHLER`), wenn sich der Test nicht auslösen ließ; bisher stand dort OK. `?roh=…` zeigt Kennwörter aus der Antwort des Moduls nur noch als `***`.

**Behoben – Meldungen, Statistik und Einstellungen**

- **SignalBot ohne Loxone-Haken:** Die Haken unter „Meldungen an SignalBot“ wirkten nur, wenn derselbe Anlass auch unter „Meldungen“ gesetzt war. Jetzt gelten sie für sich.
- **Akku genau 0 %** wird gemeldet.
- **Mehrere Mäher:** Einsätze, Mähdauer und das Alter des letzten Fehlers gelten jetzt je Mäher; bisher nannte jeder die Summe aller. Bei einem einzelnen Mäher zählen die Zahlen weiter, bei mehreren beginnen sie mit dieser Fassung je Mäher neu. Viele Fehler eines Mähers verdrängen die der anderen nicht mehr aus der Fehlerliste.
- **Mähdauer bei Verbindungsausfall:** Bricht die Verbindung beim Mähen ab, zählt nur die Zeit bis zum letzten bekannten Mähen; bisher zählte der Ausfall mit.
- **Ungültige Einträge in den Einstellungen,** etwa nach einer Bearbeitung von Hand: Das Plugin arbeitet mit einem sicheren Wert weiter, sagt das jetzt aber in den Einstellungen, im Reiter *Test* und einmal im Protokoll. Die Datei ändert sich erst, wenn Sie die angezeigten Werte mit einem Haken übernehmen. Ein ungültiger Eintrag der Sprachausgabe schaltet die Ansage aus und steht rot im Reiter *Test*; Sprechtoken und Adresse bleiben erhalten. Als Ausgabeart lässt sich jetzt auch „aus“ wählen.
- Eine abgewiesene Sperrzeit unter „Meldungen an SignalBot“ bleibt im Formular stehen und ist markiert. Der Reiter *Test* nennt, ob dieser Weg eingerichtet ist und wann zuletzt etwas hinausging.
- Die Beschriftung von `DAUER` hieß „Dauer des laufenden Einsatzes“; der Mäher meldet dort die Dauer seines aktuellen Zustands, auch beim Laden und Parken. Der Wert ist derselbe.
- Installation und Aktualisierung brechen ab, bevor sie etwas ändern, wenn der angegebene Ordner keine LoxBerry-Installation ist.

**Behoben – Meldungen nach Neustart, Sperre und Ausfall**

- **Alte Störung nach einem Neustart:** Stand der Mäher schon länger mit „Fehler“ oder „Schleifensignal verloren“, meldete das Plugin dieselbe Störung nach jedem Neustart des LoxBerry noch einmal und trug sie ein zweites Mal in die Fehlerliste ein; auch das Alter des letzten Fehlers begann dabei neu. Es merkt sich jetzt dauerhaft, was es gemeldet hat; der Merker übersteht Neustart und Aktualisierung.
- **„Akku schwach“ und „Messerwechsel fällig“ zweimal am Tag:** Beide Meldungen kamen nach einem Neustart am selben Tag erneut. Jetzt gilt auch dann höchstens eine am Tag.
- Eine neue Störung wird wie bisher sofort gemeldet. Zeigt der Mäher zwischendurch nur „Status wird ermittelt“, gilt sie nicht als behoben; bisher kam dieselbe Störung danach noch einmal.
- Lässt sich der Datenordner nicht beschreiben, etwa weil die Speicherkarte voll ist, kommt jede Meldung trotzdem nur einmal. Bis der Ordner wieder beschreibbar ist, merkt sich das Plugin im Zwischenspeicher, was es gemeldet hat.
- **Ansagen und SignalBot:** Steht dieselbe Meldung mehrfach in der Warteliste, geht sie nur einmal hinaus. Was während einer laufenden Ansage dazukommt, geht gleich danach hinaus und bleibt nicht liegen. Tritt dieselbe Störung nach einer Entwarnung bald wieder ein und hält an, kommt die zweite Meldung, sobald die eingestellte Sperre („Dieselbe Meldung frühestens wieder nach“) vorbei ist; bisher blieb sie aus. Wird eine Meldung eingeschaltet, während die Störung schon besteht und weder angesagt noch über SignalBot gemeldet ist, kommt sie nach der üblichen Wartezeit einmal; bisher blieb sie aus. Wer die Ansage ausschaltet, während eine Meldung noch auf das Ende der Sperre wartet, bekommt sie über SignalBot, sofern das eingeschaltet ist.
- **Healthcheck bei voller oder gesperrter Speicherkarte:** Er meldete „Letzter Lauf im Hintergrund vor 60 min“, obwohl der Lauf jede Minute durchging, und verschwieg dabei eine Störung am Mäher. Jetzt nennt er den Datenordner als Grund und zeigt die Störung weiter an.
- **SignalBot ohne Broker:** Eine Meldung an SignalBot wird bei einem Ausfall des MQTT-Brokers jetzt nachgereicht, sobald er wieder da ist und die Störung noch besteht; das gilt auch für „Akku schwach“ und „Messerwechsel fällig“, nicht aber für „ist fertig“. Bisher ging sie verloren.
- **Mäher ausgetauscht oder entfernt:** Steht unter einer Nummer ein anderer Mäher, gilt die Störung des früheren nicht mehr als seine. Bisher blieb die erste Störung des neuen stumm, wenn der alte beim Entfernen gestört war. Bekommt ein Mäher eine andere Nummer, weil darüber ein Eintrag entfernt oder eingefügt wurde, geht seine Meldung mit: Sie kommt nicht noch einmal, und eine noch wartende geht nicht verloren; auch ein laufender Einsatz zählt weiter. Ändert sich nur die Adresse, bleibt es derselbe Mäher; maßgeblich ist der Name, auch wenn zwei Mäher ihre Adressen tauschen. Bleiben alle Adressen, wie sie sind, und ändern sich nur Namen, bleiben die Zahlen bei der Adresse. Wer ein Gerät durch ein anderes ersetzt, ändert deshalb auch den Namen.

## Neu in 1.1.45

- **Neu – Zustand im Healthcheck des LoxBerry:** Das Plugin meldet dem LoxBerry selbst, ob es arbeitet. Geprüft wird: der Lauf im Hintergrund, die Antwort jedes Mähers samt Anmeldung, das MQTT-Gateway und die Haken im Gateway V2. Zu sehen ist das in LoxBerry unter *Healthcheck*.
- Fehlt in der `general.json` die Angabe, ob das MQTT-Gateway von selbst startet (LoxBerry 3.0), gilt es jetzt wie bei LoxBerry selbst als eingeschaltet. Bisher meldete das Plugin dort zu Unrecht, das Gateway sei aus.
- Wird eine abgebrochene Aktualisierung wiederholt, etwa nach einem Stromausfall, kommen Einstellungen und Daten auf den Stand davor zurück.
- Springt die Uhr des LoxBerry während einer Aktualisierung zurück, ruht der Hintergrundlauf trotzdem bis zu ihrem Ende. Bisher konnte er mitten in der Aktualisierung anlaufen.

## Neu in 1.1.44

- **Neuer Reiter „Schaubild“:** Er zeigt je Mäher den Akku und die Messerstunden bis zum nächsten Wechsel als Ring, dazu eine Karte mit Zustand, Betriebsart und letztem Fehler. Starten, Anhalten, die Betriebsarten und „Messerwechsel quittieren“ gehen dort ebenfalls; Schalten ist ab Werk aus. Der Probelauf nennt Thema, Wert und Adresse für Loxone, darunter stehen die letzten 20 Befehle.
- Beschriftungen sind mit ihrem Eingabefeld verbunden: Ein Klick auf den Text setzt den Cursor in das Feld, und ein Vorleseprogramm nennt es.
- Kommt ein Eingabewert als Liste statt als Text, antwortet das Plugin mit „400“ und einer Erklärung statt mit einer PHP-Meldung.
- Reiter *Test*: Ist ein Eintrag der Sprachausgabe ungültig, nennt die Prüfzeile ihn samt Grund. Bisher stand dort nur, dass die Ansage aus ist.

## Neu in 1.1.43

- Gemeinsames Sprachmodul 1.5.1 (Beitrag von Liver64, AWM-Abfuhr PR #4): Ist das Plugin Sonos4Lox auf demselben LoxBerry installiert und sind dort Zonen eingerichtet, wird die Sonos-Zone (Sprachausgabe und weitere Ausgabeziele) aus einer Liste gewählt statt von Hand eingetippt. Ohne Sonos4Lox bleibt das Eingabefeld. Ein gespeicherter Zonenname, den Sonos4Lox nicht mehr kennt, bleibt erhalten und wählbar.

## Neu in 1.1.41

- **Themen-Präfix auf einem gemeinsamen Bereich (Entscheidung des Hausherrn 23.11.2026 „Nur gemeinsame Bereiche“):** Ein MQTT-Präfix, das einer der gemeinsamen Bereiche unter `haus/` ist oder darin beginnt (`haus/<bereich>` bzw. `haus/<bereich>/…` für abfahrt, abfuhr, alarm, ansage, anwesenheit, energie, fahrzeug, kalender, klima, pv, raumklima, sonne, speicher, strompreis, szene, tag, tuer, usv, wetter), weisen Speichern im Reiter *MQTT* und das Zurückspielen einer Sicherung jetzt mit Namen ab: Dort liefern die Plugins einander Zustände ohne eigenes Präfix. `haus` allein und andere Präfixe unter `haus/` (etwa `haus/fenster`) bleiben erlaubt; Groß und Klein zählen wie bei MQTT. Ist ein solches Präfix schon gespeichert, ändert sich am Betrieb nichts – das Plugin sendet weiter darunter, nennt es einmal im Protokoll, und der Reiter *Test* zeigt die Zeile „Liegt das Themen-Präfix außerhalb der gemeinsamen Bereiche unter haus/?“ rot. Liste und Texte kommen aus dem gemeinsamen Modul `haus_bereiche.php`.
- **Statusmeldungen an SignalBot (Auftrag des Hausherrn 23.11.2026):** Im Reiter *Einstellungen* steht unter den Sprachansagen der neue Block „Meldungen an SignalBot“, ab Werk aus. Eingeschaltet schickt das Plugin dieselben Anlässe, die es ansagen kann – je Anlass eigener Haken, auch ohne eingerichtete Ansage – als Nachricht über MQTT an das Plugin SignalBot (Thema `haus/meldung/<ordner>`, nie retained; SignalBot ab 0.9.44 mit „Meldungen unter haus/meldung annehmen“ und diesem Ordner unter „Meldungen anderer Plugins annehmen von“). Dieselbe Meldung frühestens wieder nach der eingestellten Sperre (Vorgabe 60 Minuten), „wieder da“ nur nach einer gemeldeten Störung, höchstens 10 Nachrichten je Stunde, darüber eine Sammelzeile; die Nachtruhe stellt SignalBot. Ein Text, der wie ein Zugangsdatum aussieht, geht nicht hinaus. Der Knopf „Testmeldung senden“ prüft den Weg mit Quittung, die Zeile darunter nennt die letzte. Gemeinsames Modul `meldung.php`, Texte im Abschnitt `[SIGNALMELDUNG]`.
- Gemeinsames Sicherungsmodul auf 1.3.0 nachgezogen (Einheitlichkeit, wie in der Welle Lade-Beanstandungen); am Verhalten von „Einstellungen sichern“ und „Einstellungen zurückspielen“ ändert sich nichts.

## Neu in 1.1.40

- Gemeinsames Sprachmodul 1.5.0 (Entscheidung des Hausherrn 22.11.2026): Die Nachtruhe der Ansagen kann an Nicht-Schultagen (Samstag, Sonntag, Feiertage, Ferien) später enden. Neues Feld „Nachtruhe an Nicht-Schultagen bis“ bei „Wann gesprochen wird“, ab Werk leer: Dann gilt die Zeit, die im Plugin Ferien und Feiertage eingestellt ist (MQTT-Thema `haus/ansage/nachtruhe_frei_bis`); ohne sie endet die Nachtruhe wie an Schultagen. Ob heute ein Schultag ist, sagt `haus/kalender/heute/frei` (nur bei `haus/kalender/datum` = heute); ohne diese Aussage zählen nur Samstag und Sonntag. Dringende Ansagen übergehen die Nachtruhe wie bisher. Ohne Vorgabe und ohne eigene Zeit ändert sich nichts.
- Reiter Test: neue Zeile zum Ende der Nachtruhe an Nicht-Schultagen (Quelle der Zeit, Art des heutigen Tages).

## Neu in 1.1.39

- Die Kopfzeile zeigt jetzt die installierte Fassung, einheitlich in allen Plugins.

## Neu in 1.1.38

- **Geändert – Takt ruht während des Updates schon in der Schale:** Der Minutentakt endet bei laufender Aktualisierung jetzt, bevor PHP startet. Bis 1.1.37 hielt erst `cron.php` an und schrieb dazu eine Zeile in `mower.log`; Daten gingen nicht verloren. Ist die Marke eine Stunde oder älter, liegt sie in der Zukunft oder enthält sie keine Unixzeit, gilt sie nicht, damit eine abgebrochene Aktualisierung den Takt nicht dauerhaft stilllegt. Alle Plugins dieser Reihe fragen die Marke mit demselben Block ab. Es wirkt schon beim Update auf diese Fassung, denn der Installer legt die Takte der neuen Fassung vor der Lücke an, und das `preupgrade.sh` der neuen Fassung legt die Marke an. Gemessen in einer Nachstellung des Update-Ablaufs auf dem Arbeitsrechner (WSL); am Gerät nicht gemessen.
- **Geändert – Upgrade-Marke in der Bibliothek:** Eine Marke aus der Zukunft gilt nicht mehr; bisher galt sie bis 300 s. Auf dem Arbeitsrechner nur auf Syntax geprüft (PHP 7.4 und 8.4, `bash -n`); die Wirkung ist weder dort noch am Gerät gemessen.
- **Geändert – Befehlsbrücke 1.0.3:** Während einer Aktualisierung legen Wächter und Start der Befehlsbrücke nichts mehr an. Bis 1.0.2 entstanden in der Lücke `befehle/`, die Optionsdateien und die Sperrdatei, bevor die Marke den Start abwies. Gemessen in einer Nachstellung auf dem Arbeitsrechner (WSL); am Gerät nicht gemessen.
- **Gemeinsames Sprachmodul 1.4.4:** Das Modul bringt einen gemeinsamen Weg mit, die Einstellungen der Sprachausgabe in der Konfiguration zu prüfen: unbekannte Einträge verwerfen, jeden ungültigen Eintrag einzeln nennen und alles mit denselben Sätzen melden. Dieses Plugin ruft diesen Weg nicht auf; an seinem Verhalten ändert sich dadurch nichts. Gemessen auf dem Arbeitsrechner: Abschrift byte-gleich mit der Stammfassung 1.4.4, Abschnitt [ANSAGE] der Sprachdateien um die drei Sätze dieses Wegs ergänzt und gleich der Textdatei 1.4.4 (317 Schlüssel), Syntax unter PHP 7.4 und 8.4; am Gerät nicht gemessen.

## Neu in 1.1.37

- **Einstellungen sichern und zurückspielen mit dem gemeinsamen Sicherungsmodul 1.2.11 statt 1.2.9:** Neu in 1.2.10 ist, dass ein leerer Wert auch in einem Teil der Sicherung, der nur aus einem einzelnen Wert besteht (etwa einem Zugangsschlüssel in einer eigenen Datei), einen gesetzten Wert nicht mehr überschreibt; er bleibt stehen und wird in der Meldung genannt. Dieses Plugin führt keinen solchen Teil; an seinem Verhalten ändert sich dadurch nichts. Gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4 (3 Vorfassungen zurückgespielt). Am Gerät nicht gemessen.
- **Sicherungsmodul 1.2.11:** Wandelt ein Plugin beim Zurückspielen eine Sicherung aus einer Textdatei um, sagt die Meldung das jetzt mit einem gemeinsamen Satz, und Mängel darin werden in allen Plugins mit denselben Bezeichnungen genannt. Dieses Plugin wandelt keine Textdateien um; an seinem Verhalten ändert sich dadurch nichts. Gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4. Am Gerät nicht gemessen.

## Neu in 1.1.36

- **Verhalten geändert – Einstellungen sichern und zurückspielen mit dem gemeinsamen Sicherungsmodul 1.2.9 statt 1.2.3:**
  - Einträge der geltenden Einstellungen, die diese Fassung nicht kennt (etwa aus einer Bearbeitung von Hand), fallen beim Zurückspielen weiter weg, werden jetzt aber mit ihrem Namen genannt, nie mit ihrem Wert. Bis 1.1.35 fielen sie still weg.
  - Jede unbekannte Einstellung wird in der Meldung genau einmal genannt.
  - Die übrigen Neuerungen der Modulfassungen bis 1.2.9 betreffen Fähigkeiten, die dieses Plugin nicht nutzt; an ihm ändert sich dadurch nichts.
- **Knopf „Dokumentation“:** `plugin.cfg` nennt jetzt `WEBSITE=` mit diesem Repository; LoxBerry übernimmt die Adresse bei der Installation und zeigt sie in der Plugin-Verwaltung als Knopf.
- Sicherungen der früheren Fassungen werden weiter angenommen wie bisher; gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4, der über einen Webserver die echten Knöpfe drückt und 3 Vorfassungen zurückspielt. Am Gerät nicht gemessen.

## Neu in 1.1.35

Am Gerät nicht gemessen.

- **Verhalten geändert – Einstellungen sichern und zurückspielen über das gemeinsame Sicherungsmodul 1.2.3:**
  - Die Sicherungsdatei trägt im Kopf wie bisher das Kennzeichen `_plugin` = `robonect` und neu die Fassung (`_fassung`). Eine Datei eines anderen Plugins und eine Datei ohne Kennzeichen werden als Ganzes abgewiesen; bis 1.1.34 wurden sie gelesen wie eine eigene. Sicherungen ab 1.1.2 tragen das Kennzeichen und werden weiter angenommen (gemessen an allen 33 Fassungen von 1.1.2 bis 1.1.34 im Arbeitsordner, unter PHP 7.4 und 8.4).
  - Eine Einstellung, die diese Fassung nicht kennt, wird nicht übernommen und mit ihrem Namen gemeldet, nie mit ihrem Wert – oben in der Datei, in den Blöcken (Meldungen, Sprachausgabe, Ansageregeln) und in den Einträgen der Mäherliste. Die übrigen Einstellungen werden zurückgespielt. Bisher wies ein unbekannter Name oben oder in einem Block die ganze Datei ab; in einem Mähereintrag fiel er still weg.
  - Ein leerer Wert in der Sicherung überschreibt keinen bestehenden; der bisherige Wert bleibt, und die Meldung nennt den Namen. Bisher galt das nur für das Aktionstoken; ein leeres Themenpräfix etwa wies die Datei ab.
  - Fehlt einer Sicherung aus einer früheren Fassung eine Einstellung, die diese Fassung noch nicht kannte („Befehle über MQTT annehmen“, „Fahrbefehle“, „Wann gesprochen wird“, die weiteren Ausgabeziele der Sprachausgabe), behält sie ihren geltenden Wert, und die Meldung nennt sie. Bis 1.1.34 gingen die ersten drei dabei auf die Werkseinstellung.
  - Nach dem Zurückspielen folgt die Befehlsbrücke sofort den Haken unter MQTT (bisher übernahm das der Wächter im Minutenlauf), und die Meldung sagt, dass der Abruf der Mäher die Einstellungen bei seinem nächsten Lauf liest.
  - Zwischen dem Feld für die Sicherungsdatei und dem Knopf „Einstellungen zurückspielen“ steht ein Haken „Ja, die geltenden Einstellungen durch die Sicherung ersetzen“, ab Werk aus. Ohne ihn wird die Datei nicht gelesen und nichts geändert, und die Meldung sagt es.
  - Unverändert: Eine Datei mit einem unzulässigen Wert ändert gar nichts, alle Beanstandungen werden genannt. Aktionstoken und Zugangsdaten der Mäher gehören in die Datei, die Sprechtoken nicht; eine Datei mit Sprechtoken wird abgewiesen. Die Zweitschrift zieht mit, das MQTT-Präfix wird wie nach dem Speichern nachgeführt. Die Datei darf höchstens 256 KB groß sein.
- **Der Datenordner übersteht ein Update:** Bei jedem Update löscht LoxBerry den Datenordner des Plugins (`data/plugins/<ordner>/`). Bis 1.1.34 brachte das Plugin davon nur das Lebenszeichen (`lauf.json`), die Fehlerhistorie (`fehler.json`) und die Statistik (`statistik.json`) hinüber; verloren gingen unter anderem die Merker, dass alte MQTT-Themen schon geräumt sind (`mqtt_altlast_*`, danach wurde einmal neu nachgefragt), und die Warteliste der Ansagen (`ansage_warte.json`). Jetzt sichert `preupgrade.sh` über den gemeinsamen Baustein `upgrade_daten.sh` (Fassung 1.0.0) den ganzen Datenordner mit Unterordnern, Rechten und Zeitstempeln neben den Ordner (`data/plugins/<ordner>.upgrade_daten/`, Ordner 0700) – ohne Sperr- und PID-Dateien und Sockets – und zählt die Kopie Datei für Datei gegen. `postinstall.sh` spielt als Erstes jede Datei zurück, die nach dem Update fehlt; bei einer Neuinstallation geschieht dort nichts. Was die neue Fassung schon angelegt hat, wird nicht überschrieben; was davon nicht aus dem Archiv stammt, nennt das Installationsprotokoll mit Namen. Danach wird die Sicherung entfernt. Die bisherige Sicherung der drei Dateien bleibt daneben bestehen.
- **Verhalten geändert – lieber kein Update als ein leerer Datenordner:** Lässt sich der Datenordner nicht vollständig sichern (zu wenig Platz, fehlende Rechte, eine unlesbare Datei), meldet `preupgrade.sh` das mit `<FAIL>` und bricht die Aktualisierung ab; die bisherige Fassung bleibt mit ihrem Datenordner installiert.
- Eine Sicherung des Datenordners, die älter als eine Stunde ist, wird nicht eingespielt und bleibt liegen; das Protokoll sagt es. Die Deinstallation räumt eine liegengebliebene Sicherung mit ab.

## Neu in 1.1.34

- Gemeinsames Sprachmodul 1.4.3: Als LoxBerry-Wurzel aus `LBHOMEDIR` gilt für die Sprachausgabe nur noch ein Ordner mit `config/plugins`, `data/plugins` und `config/system/general.json`; bis 1.4.2 genügte `config/system`, und ein Prüfstand oder Rest mit diesem Ordner wurde wie ein LoxBerry gelesen. Auf einem LoxBerry ändert sich nichts.

## Neu in 1.1.33

- **Reiter *Test* meldet nach dem Speichern der Einstellungen keinen Konfigurationsfehler mehr.** Bis 1.1.32 galten die Einstellung der Sprachausgabe „Wann gesprochen wird“ und die Herkunft übernommener Sprechtoken als fremde Schlüssel; sobald sie in der Konfiguration standen, zeigte die Zeile „Konfiguration vollständig“ ein Kreuz, obwohl nichts beschädigt war.
- Beim Zurückspielen einer Sicherung bleiben übernommene Sprechtoken übernommen. Eine Sicherung aus einer früheren Fassung wird weiter angenommen.

## Neu in 1.1.32

- Gemeinsames Sprachmodul 1.4.2: Wird eine Ansage bewusst nicht gesprochen (gerade eben schon gesagt, gesperrt oder Ruhezeit), steht das im Protokoll jetzt so – und nicht mehr als Fehler.

## Neu in 1.1.31

- **Update:** Scheitert die Sicherung oder die Marke, bricht das Update ab und die bisherige Fassung bleibt.
- **Sprechtoken:** Ein von Hand eingetragenes Alexa- oder Google-Token wird nicht mehr vom Token des Nachbar-Plugins überschrieben.
- **Sicherung zurückspielen:** Ungültige Regeln der Sprachausgabe in der Datei werden gemeldet und die Datei wird abgewiesen, statt sie still zu übergehen.
- **Fehler beim Mähen:** Fällt der Mäher beim Mähen aus, kommt nur noch die Fehlermeldung, nicht zugleich „ist mit dem Mähen fertig“, und der abgebrochene Lauf zählt nicht als Einsatz.
- **Formular:** Ein beanstandeter Tafel- oder HomePod-Name bleibt zur Korrektur im Feld stehen. Auch die Nachtruhe bleibt nach einer Beanstandung so stehen, wie Sie sie eingetragen haben.

## Neu in 1.1.30

- Vor einem Download wird jeder offene Ausgabepuffer geleert: PHP-Warnungen oder Reste landen nicht mehr in der heruntergeladenen Vorlage oder Sicherung.

## Neu in 1.1.29

- Die Oberfläche zeigt PHP-Fehler nicht mehr im Browser an: Sie verrieten Serverpfade und hätten heruntergeladene Dateien beschädigt.

## Neu in 1.1.28

* **Ansagen auch auf den offenen Dashboard-Tafeln, ab Werk an.** Mit Dashboard ab 0.9.40 und einer offenen Tafel kommt jede Ansage dieses Plugins auch dort an: Gong, Sprache und der Text groß. Ohne Dashboard oder ohne offene Tafel wird das Ziel ohne Fehler übergangen. Ausschalten: Reiter *Einstellungen*, Haken „Auch auf offenen Dashboard-Tafeln ansagen“; ein gespeichertes Aus bleibt. Es gelten dieselben Regeln wie für die Lautsprecher.
* **Gemeinsame Sprachausgabe 1.4.0.** Einstellungen und ein gespeichertes Aus bleiben, wie sie sind; am Gerät ist nichts einzurichten.

## Neu in 1.1.27

**Ab dieser Fassung sind die Sprachansagen ab Werk an, auch nach einem Update, wenn Sie die Ausgabeart nie gespeichert haben.** Eine gespeicherte Einstellung bleibt, wie sie ist, auch „aus“. **Ausschalten:** Reiter *Einstellungen*, Abschnitt Sprachausgabe, Ausgabeart **„aus“** wählen und speichern; das bleibt auch nach jedem weiteren Update aus.

* **Was angesagt wird:** Fehler, fertig, Messer, Akku und die übrigen Haken unter „Meldungen“ (sie gelten für Benachrichtigung und Ansage gemeinsam). Der Haken „Audioausgabe aktiv“ steht ab Werk an; gespeichert bleibt gespeichert.
* **Wohin:** ab Werk zugleich Loxone Music Server (braucht seine Adresse), Google-Lautsprecher über Chromecast4lox (braucht dort ein Standardgerät oder hier den Namen) und Amazon Echo über Alexa-NG. Ein Ziel, das nicht bereitsteht, wird ohne Fehler übergangen; der Reiter *Test* sagt, was ihm fehlt. Das Sprechtoken der beiden Plugins müssen Sie nicht abschreiben: Es wird übernommen, in der Konfiguration gespeichert und nachgezogen; ein von Hand eingetragenes bleibt.
* **Wann nicht:** Nachtruhe 22 bis 7 Uhr (einstellbar, wird nicht nachgeholt; Dringendes spricht trotzdem), dieselbe Ansage höchstens einmal in 30 Minuten (einstellbar) und solange Loxone das retained MQTT-Thema `haus/ansage/ruhe` auf 1 setzt (das gilt auch für Dringendes). Die Testansage im Reiter *Test* spricht immer.
* **Der Minutenlauf wartet nicht auf Lautsprecher:** Gesprochen wird in einem eigenen Vorgang.
* **Berichtigt:** Die Zeilen der Befehlsbrücke im Protokoll tragen das Wort „Befehlsbruecke“ nur noch einmal. Der Leser der Haus-Themen hat jetzt auch beim Lesen eines Pakets eine feste Frist.


## Neu in 1.1.26

Neues Plugin-Symbol.

## Neu in 1.1.25

Pflegefassung: die gemeinsamen Module auf dem Hausstand, dazu mehrere Lautsprecher gleichzeitig für die Ansagen. Werte,
Themen und Befehle bleiben, wie sie sind.

- **Sonos4Lox und SonoX** als Ausgabeart der Sprachausgabe (ab Werk nicht gewählt, ungemessen – kein Sonos im
  Haus). Das Formular zeigt Zone bzw. Raum, Lautstärke und (SonoX) Sprache; der Reiter Test prüft, ob das Plugin
  installiert ist und die Zone bzw. den Raum kennt. **SonoX schickt den Ansagetext an Google** (Sprachausgabe dort)
  und antwortet erst nach der Wiedergabe (bis 30 s).
- **Gemeinsame Sprachausgabe 1.2.1** (bisher 1.1.2).
* **Mehrere Lautsprecher gleichzeitig (Sprachmodul 1.2.1):** Unter der Ausgabeart (jetzt „Ziel 1“) nimmt die Tabelle
  *Weitere Ausgabeziele (gleichzeitig)* bis zu fünf weitere Ziele auf – etwa Google-Lautsprecher (Chromecast 4 Lox NG)
  in einem Raum und Amazon Echo (Alexa-NG) in einem anderen neben dem Loxone Music Server. Die Ansage geht an alle
  eingeschalteten Ziele zugleich (eine Ansage dauert so lange wie das langsamste Ziel, höchstens 10 s, mit Sonos 30 s);
  scheitert eines, sprechen die anderen. Protokoll und Reiter Test nennen jedes Ziel, im Reiter Test gibt es je Ziel
  eine Testansage. Die bestehende Einstellung ist unverändert Ziel 1; ohne weitere Ziele verhält sich alles wie in
  1.1.24. Antwort an Loxone, MQTT-Themen und Brückenbefehl `ansage` bleiben, wie sie sind.
* **Vor einem Zurückgehen** auf 1.1.24 oder älter die weiteren Ziele entfernen: ältere Fassungen kennen die Liste nicht
  und fielen beim Laden auf die Werkseinstellung der Sprachausgabe zurück.
- **Reiter Test:** *Testansage* spricht wie bisher an alle Ziele; die Knöpfe *Testansage an Ziel n* daneben sprechen
  den Testsatz nur an diesem Ziel.
- **Befehlsbrücke 1.0.2** (bisher 1.0.0): die Vorlage „Rasenmäher MQTT-Befehle“ hat Windows-Zeilenenden wie die
  Ausfuhren der Loxone Config; `stop` legt als root nichts mehr an, `befehle_start.log` wird gekappt, eine leere
  Uhr startet den Dienst nicht, der Befehlsordner ist nur für das Plugin lesbar (0700).
- Der Selbsttest der Haken für Gateway V2 im Reiter Test ist unverändert.

## Neu in 1.1.24

Werte und Befehle laufen über MQTT – so wie im LoxBerry-Plugins Musterprojekt.

- **MQTT ab Werk an** – nur bei neuen Installationen; bestehende behalten ihren Schalter.
- **Befehle über MQTT** (Befehlsbrücke, gemeinsames Modul `bin/befehlsbruecke.php`): `maeher/befehl/starten`,
  `anhalten`, `automatik`, `heim`, `feierabend`, `handbetrieb`, `messer_gewechselt` mit dem Wert 1
  (Mäher 2 bis 9: `maeher/befehl/<n>/…`), Quittung auf `…/quittung`, Lebenszeichen `maeher/status/befehle`.
  Zwei Haken im Reiter MQTT, beide ab Werk aus: „Befehle über MQTT annehmen“ und für die sechs Fahrbefehle
  zusätzlich „Mäher über MQTT steuern“. Derselbe Fahrbefehl wird erst nach 10 s (Starten, Anhalten) bzw. 60 s
  (Betriebsarten) wieder angenommen. Vorlage „Rasenmäher MQTT-Befehle“ im Reiter *Einbindung in Loxone*.
- **-1 heißt „nicht bekannt“**, über HTTP und MQTT: Betriebsstunden, Einsatzdauer, Timer, mäht/lädt (ohne
  Statuscode), Messerwarnung (ohne Betriebsstunden) und – ohne den Haken „Einsätze und Mähdauer mitzählen“ – die
  vier Statistikwerte. Über MQTT steht in Zahlenthemen kein „-“ mehr. Temperatur und WLAN bleiben bei -999 (dort
  wäre -1 ein Messwert). Ohne eingerichteten Mäher geht über MQTT „nicht eingerichtet“ hinaus (ok 0, code -1).
  Ein Messerwechsel wird ohne gemeldete Betriebsstunden nicht quittiert (`GRUND=stunden_fehlt`).
- **Reiter „Einbindung in Loxone“ neu**, Schritt für Schritt über MQTT: Namenstabelle mit Kopierknopf (je Wert
  ein Virtueller Eingang; für Werte gibt es keine Importvorlage), Hakenliste für Gateway V2, Ausfallerkennung am
  Lebenszeichen `maeher_status_zaehler` (ohne Alter aus einem Zeitstempel), Befehle. Dazu die Baustein-Listen der
  beiden Musterseiten (44 und 52 Zeilen, zwei neue Bilder): Frostsperre mit eigenem Schalter „Frostsperre an“ (ab
  Werk aus), Sperre bei und nach der Bewässerung, Trocknungszeit in der App, „Automatik“ nur nach einer Sperre,
  die heimgeschickt hat, und „Ende des Tages“ auch über Mitternacht. Der Weg über HTTP bleibt für bestehende
  Anlagen, zugeklappt.
- **Bestehende HTTP-Anlagen:** In der HTTP-Vorlage tragen sechs Felder MinVal -1, und die vier Statistikfelder
  stehen immer darin. Bereits importierte Eingänge behalten MinVal 0 – wer -1 sehen will, stellt MinVal am
  Eingang auf -1.

## Neu in 1.1.23

Einbindung in Loxone: Eingang En der Analogwertvalidierung nicht negieren (Hinweis und Bild);
ohne diese Korrektur löste die Ausfallmeldung nie aus. Wer die Seite schon gebaut hat: Haken bei
‚En‘ entfernen.

## Neu in 1.1.22

Reiter „Einbindung in Loxone“: Vollausstattung aus dem LoxBerry-Plugins Musterprojekt mit zwei Bildern
und Schritt-für-Schritt-Anleitung – „Werte, Meldungen und Messer“ (42 Zeilen) und „Steuerung, Regen- und
Ruhezeit-Sperre“ (34 Zeilen) statt einer Liste mit 19 Zeilen.

## Neu in 1.1.21

Reiter „Einbindung in Loxone“: Baustein-Liste aus dem LoxBerry-Plugins Musterprojekt mit Bild, eine
Zeile je Baustein (19 statt 28 Zeilen).

## Neu in 1.1.20

Baustein-Liste in der Schreibweise des Leitungswerkzeugs, gemeinsame Sprachausgabe 1.1.2.

* **Baustein-Liste (Reiter Einbindung in Loxone):** Die Spalte „Eingänge verbinden mit“ nennt die
  Quellen in fester Form: `Ausgang von MOWER_BATT (#2)` statt „Eingang = #2 (MOWER_BATT)“,
  `Ausgang von #17`, am Statusbaustein `V1 = …`. Was aus der eigenen Anlage kommt (Regensensor,
  Zeitschaltuhr, Ferien-Plugin), bleibt in Worten. Gleiche Bausteine, gleiche Verbindungen.
* **Sprachausgabe: richtige Werksart.** Ab Werk spricht das Plugin über den Loxone Music Server; die
  Seite sagte bisher „Ab Werk aus“ und „aus (ab Werk)“. Jetzt steht dort der Music Server mit
  „(ab Werk)“ und dem Hinweis, dass erst gesprochen wird, wenn die Angaben eingetragen sind.
* **Sprachausgabe 1.1.2:** gemeinsames Modul und Abschnitt [ANSAGE] mit 157 Sätzen. Den Satz zu einem
  unbekannten Eintrag im Block der Sprachausgabe bringt jetzt das Modul mit; die eigene Umlenkung ist
  gestrichen (gleicher Wortlaut). Dazu aus dem Modul: Zeichenzahl bei kaputtem UTF-8 in Zeichen, die
  Meldung „Port abgewiesen“ nennt das Feld nicht mehr doppelt.
* Gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

## Neu in 1.1.19

Kopf wie alle Hausplugins: Statusübersicht über den Reitern, Zusammenfassung oben im ersten Reiter.

* **Statusübersicht über den Reitern** als Tabelle: Abruf (ohne Dienst, Minutencron), letzter Lauf,
  Zahl der eingerichteten und der erreichbaren Mäher, MQTT ein/aus. Nur Werte, die die Seite schon kennt;
  keine neue Abfrage. Die Kacheln je Mäher darunter bleiben, wie sie sind.
* **Zusammenfassung** des Plugins in einem grünen Kasten oben im Reiter Einstellungen.
* Nur Oberfläche; gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

## Neu in 1.1.13

Sammelnachzug vom 30.09.2026, sonst keine Änderung: `curl_close()` wird nur
noch unter PHP 7 aufgerufen. Ab PHP 8.0 wirkt der Aufruf nicht mehr, und
PHP 8.5 meldet ihn zur Laufzeit als veraltet. Bei eingeschalteter
Fehleranzeige konnte diese Meldung vor einer Antwort an Loxone landen. Am
LoxBerry mit PHP 7.4 ändert sich nichts.

## Neu in 1.1.12

**Ein Update verliert keine Laufdaten mehr.** Zwischen dem Abräumen der alten
Installation und `postupgrade.sh` liegt fast eine Minute, in der der Minutentakt
schon mit den neuen Dateien läuft. Lief er dort, schrieb er in den gerade
geleerten Datenordner ein frisches `lauf.json` (Laufzähler 1), eine
`fehler.json` mit nur dem neuen Eintrag und eine `statistik.json` mit nur dem
neuen Einsatz — und `postupgrade.sh` spielte die Rettung nicht zurück, weil schon
Dateien dalagen. Nachgestellt: Zähler 500 → 1, fünf gespeicherte Fehler → 1,
drei Einsätze des Tages → 1; weil der Takt in der Lücke den Fehler und das
Mähende schon „gesehen" hatte, erkannte auch der nächste Lauf sie nicht mehr.
Jetzt legt `preupgrade.sh` als Erstes die Marke
`data/plugins/<ordner>.upgrade_laeuft` (Unixzeit) an, und `cron.php` setzt aus,
solange sie gilt (höchstens 3600 s alt, bis 300 s „aus der Zukunft", Inhalt als
Zahl geprüft); `postupgrade.sh` räumt sie am Ende weg, auch bei einem Abbruch.
Die Rettung wird **nach Inhalt** zurückgespielt: gültiges JSON ersetzt, was in
der Lücke entstanden ist, eine unbrauchbare Rettung wird nicht eingespielt und
mit `<WARNING>` genannt, und das Protokoll sagt, welche Dateien zurückkamen.

**MQTT: was das Plugin über sich selbst sagt, geht nicht mehr zurückbehalten
hinaus** (Hausregel seit 18./19.09.2026). Betroffen sind vier Themen je Mäher:

| Thema | warum nicht mehr retained |
|---|---|
| `ok` | „Mäher beim letzten Messen erreichbar" — das Plugin schließt es aus seiner eigenen Abfrage. Stirbt der Cron, bliebe eine 1 stehen. |
| `status` | Klartext; bei einem stummen Mäher steht dort, was **das Plugin** festgestellt hat („antwortet gerade nicht", „Benutzer oder Passwort stimmen nicht"). Die Bedeutung bleibt, das Thema geht flüchtig. |
| `ann` | Meldefenster, fällt nach 10 Minuten von selbst auf 0. |
| `ptest` | Test-Push, lebt 5 Minuten; zurückbehalten löste eine 1 nach jedem Neustart von Broker oder Gateway den Test erneut aus. |

**Neu daneben, zurückbehalten: `maeherstatus`** — der Zustand als Klartext, wie
der Mäher ihn meldet („parkt", „mäht" …), nur gesendet, wenn der Mäher
geantwortet hat.

**Antwortet der Mäher nicht, gehen seine Platzhalter flüchtig hinaus**
(`code -1`, `modus -1`, `maeht 0`, `laedt 0`, `fehler 0`, `messer_warn 0`,
`timer 0`). Bisher gingen sie zurückbehalten über den zuletzt gemessenen Stand
— ein Mäher mit Fehler stand nach einem WLAN-Abriss im Broker mit „kein Fehler",
auch nach einem Neustart des Gateways. Jetzt sieht Loxone `code -1` („keine
Verbindung") live wie bisher, und der Broker behält den letzten echten
Gerätestand. `maeherstatus` geht bei stummem Mäher gar nicht hinaus. **In Loxone
ist nichts umzustellen:** wer am MQTT-Thema `code` auf `-1` prüft, bekommt es
weiter. Über HTTP ändert sich nichts. Die Messwerte (`batterie`, `temperatur`,
`wlan` …) gehen wie bisher flüchtig mit ihren Fehlwerten `-1` bzw. `-999` hinaus.

**Alte zurückbehaltene Werte werden abgeräumt, nachgelesen beim Broker.** Vor
einem Vollversand fragt das Plugin den Broker (Anmeldung mit `Brokeruser`/
`Brokerpass` aus der `general.json`; das Kennwort steht nur im Anmeldepaket), ob
unter `ok`, `status`, `ann` oder `ptest` noch ein Altwert steht; wenn ja, geht die
leere Nutzlast unmittelbar vor dem gültigen Wert hinaus, und beim nächsten
Vollversand wird wieder gefragt. Erst wenn der Broker „leer" meldet, entsteht
der Merker `data/plugins/<ordner>/mqtt_altlast_<N>`. Weist der Broker die
Anmeldung ab oder lehnt das Abonnement ab, gilt das als „nicht zu fragen", nie
als „leer": dann wird bei **jedem** Vollversand abgeräumt, und es entsteht kein
Merker. **Grenze:** der UDP-Eingang des Gateways verwirft unter Last
Datagramme; ohne erreichbaren Broker lässt sich nicht bestätigen, dass ein
Altwert fort ist. Was dann stehen bleibt, löscht
`mosquitto_pub -r -n -t <thema>`.

**Die Deinstallation leert die zurückbehaltenen Themen des Plugins** — unter
dem eingestellten Präfix, für alle neun Mäher, höchstens drei Runden, jede vom
Broker nachgelesen. Bisher stand dort nur der Hinweis, die Werte blieben stehen.

**Ein ausgepacktes Archiv fasst die Anlage nicht mehr an.** Die Pfade der Anlage
gelten nur, wenn die Bibliothek dort installiert liegt oder `LBHOMEDIR` **und**
`LBPPLUGINDIR` gesetzt sind. Vorher zählte `cron.php` aus einem Archiv unterhalb
von `<LoxBerry-Wurzel>` das `lauf.json` der Anlage hoch, fragte ihren Mäher und
schrieb in ihren Zwischenspeicher; `mower.php` lieferte ihre Werte, und die
Oberfläche lud mit `LBHOMEDIR` die Bibliothek der Anlage. Jetzt bleibt alles im
eigenen Ordner, und `cron.php` steigt mit einer Meldung aus. `LBHOMEDIR` gilt nur
noch, wenn darunter `config/plugins` und `data/plugins` liegen; die Sprachdateien
fallen nicht mehr auf einen festen Standardort zurück und fragen ohne Wurzel
keinen Pfad ab `/` mehr ab; `mo_fassung()` liest keine `plugin.cfg` außerhalb des
Archivs mehr.

**Die Installationsskripte tun ohne LoxBerry-Wurzel nichts.** `preupgrade.sh`,
`postinstall.sh` und `postupgrade.sh` nahmen `BASE="${5:-$LBHOMEDIR}"` ohne
Prüfung; fehlten beide, arbeiteten sie gegen `/config/plugins/…` und
`/data/plugins/…`. Jetzt: fünftes Argument, `LBHOMEDIR`, sonst Suche nach
`config/system/general.json` — ohne Treffer `<WARNING>` und Rückgabe 1.

**Wertebereiche am Miniserver** stehen jetzt im Abschnitt unten — WLAN und
Temperatur melden `-999`, wenn der Mäher nicht antwortet.

Gemessen in WSL (Ubuntu, PHP 8.3, bash 5.2) mit 81 Prüfzeilen, vorher 55 rot,
nachher 0; jede Behebung einzeln zurückgebaut und an ihren Zeilen rot. Nicht am
Gerät gemessen.

## Neu in 1.1.11

**Die Installationsskripte entscheiden nach Inhalt, nicht nach Größe — und
melden, was sie nachgelesen haben.** Bisher galt eine `mower.json` als
vorhanden, sobald sie nicht leer und nicht `{}` war. Eine abgeschnittene Datei
(Stromausfall, volle Speicherkarte) bestand diese Prüfung:

* Beim Update ging die Kopie von vor dem Update **ungeprüft** über die
  Einstellungen, die `postinstall.sh` gerade aus der Zweitschrift geholt
  hatte; die Zweitschrift wurde danach nicht mehr geholt, und das Protokoll
  meldete `<OK> Aktualisierung abgeschlossen. Die Einstellungen sind erhalten.`
  — auch dann, wenn gar keine Einstellungen mehr lesbar waren.
* Bei einer Neuinstallation wurde eine abgeschnittene Zweitschrift eingespielt
  und als „aus Sicherung wiederhergestellt" gemeldet.

Jetzt gilt als Inhalt nur ein gültiges, nicht leeres JSON-Objekt, bei der
Zweitschrift zusätzlich mit Aktionstoken. Ein verdrängter, beschädigter Stand
bleibt als `mower.json.kaputt` (Rechte 0600) liegen. Die Schlusszeile sagt, was
in `mower.json` steht (Zahl der Mäher, Aktionstoken vorhanden oder nicht); ohne
lesbare Einstellungen lautet sie `<WARNING>`, ohne `php` „ließ sich nicht prüfen".

**`mower.json.kaputt` entsteht auch in der Bibliothek mit 0600.** Bisher legte
`copy()` sie mit den Rechten des Prozesses an (gemessen 644 bei umask 022) —
sie trägt das Kennwort, soweit es vor der Beschädigung steht.

**Die LoxBerry-Wurzel wird nur noch dort erkannt, wo `config/system/general.json`
liegt** — in der Bibliothek (wenn `LBHOMEDIR` fehlt) und im
Deinstallationsskript (wenn der Installer keine Wurzel übergibt). Vorher
genügten `config/plugins` und `webfrontend` bzw. `data/plugins`; auf einem
Prüfrechner legte die Bibliothek dann eine `mower.json` in einem fremden Baum an,
und die Deinstallation löschte dort eine fremde Zweitschrift. Auf einem
LoxBerry ändert sich nichts: er hat die Datei immer.

Gemessen in WSL (Ubuntu, PHP 8.3, bash 5.2) mit 42 Prüfzeilen, vorher 20 rot,
nachher 0; jede Korrektur einzeln zurückgebaut und an ihrer Zeile rot. Nicht am
Gerät gemessen.

## Neu in 1.1.10

Die Einheit der Temperatur heißt jetzt **`°C`** statt `GradC`.

Sie steht an zwei Stellen: im `Comment` der Importvorlage
(„Temperatur am Mäher [°C]") und im Attribut `Unit`
(`Unit="&lt;v.1&gt; °C"`) — dort erscheint sie in Loxone neben dem Wert.

Das ist genau die Form, die Loxone Config selbst ausgibt: die maßgeblichen
Ausfuhren schreiben `&lt;v.1&gt; °C` in UTF-8. **Ohne Wirkung auf eine
laufende Anlage** — Titel und Suchtexte sind unverändert, und eine Einheit ist
eine Eigenschaft des Bausteins; beim erneuten Import entsteht nichts **neben**
dem Bestehenden.

## Neu in 1.1.9

**Temperatur und Feuchte kommen jetzt an.** Bis 1.1.8 stand in der Kachel
`-999 °C`, obwohl der Mäher 34 °C meldete — und dasselbe stand am Miniserver.
Das Modul (Robonect Hx+, Anwendung V1.6) legt beide Werte unter
`health.climate` ab; gelesen wurde `health.temperature`, ein Feld, das es dort
nicht gibt. Beide Schreibweisen werden jetzt angenommen.

Dabei fiel auf, dass die **Statusantwort die Werte längst mitträgt**. Wo sie
das tut, entfällt der zweite HTTP-Abruf — ein Geräteabruf je Mäher und
Durchgang weniger.

**Das Adressfeld ist breiter.** Es war 51 Pixel breit und zeigte von
`192.168.178.34` nur `192.` — als einzige Spalte der Mähertabelle hatte es
keine Breitenangabe bekommen und lebte von dem, was die anderen übrig ließen.

**Umlaute, wo ein Mensch liest.** Der Zustand heißt jetzt „mäht", „lädt" und
„schläft" statt „maeht", „laedt", „schlaeft" — in der Kachel, im
zurückbehaltenen MQTT-Thema `<Präfix>/status` und in `?json=1`. Ebenso fünf
Meldungen der Oberfläche und des Endpunkts. Der **Titel des Plugins** heißt
„Rasenmäher (Robonect)".

Unverändert bleiben die **Feldnamen und MQTT-Themen** (`maeht`, `laedt`,
`zaehler`, Präfix `maeher`) — an ihnen hängen bestehende Anlagen — und die
**Protokollzeilen**.

## Neu in 1.1.8

Der Statustext geht jetzt in die Änderungssignatur ein — und wird dafür
vorher stabil.

Das Plugin sendet den vollen Wertsatz nur, wenn sich etwas geändert hat
(sonst alle 30 Minuten). Woran es „geändert" erkennt, war bis 1.1.7 allein
die Zahlenliste aus `mo_werte()`. Über MQTT geht aber auch ein Thema
`<Präfix>/status` mit einem **Text** hinaus, und der stand nicht darin.

**Am Gerät gemessen** (07.09.2026, sechs Minuten am laufenden Broker): der
Text wechselte im Minutentakt zwischen „antwortet gerade nicht" und
„Connection timed out after 3002/3003 milliseconds", während die Signatur
unverändert stand. Das zurückbehaltene `<Präfix>/status` trug damit den
Wortlaut des letzten **Zahlen**wechsels.

Den Text einfach mit aufzunehmen wäre schlimmer gewesen als der Befund: der
volle Satz aus 26 Datagrammen ginge dann jede Minute hinaus, nur weil `curl`
eine andere Millisekundenzahl nennt. Deshalb zwei Schritte in einem:

* Für den MQTT-Weg wird der Text auf seine **Klasse** zurückgeführt. Alles,
  was „der Mäher antwortet nicht" heißt, sendet denselben Wortlaut.
* **Erst dann** geht er in die Signatur. Ein echter Wechsel — „parkt" auf
  „mäht", erreichbar auf nicht erreichbar, Abriss auf falsches Passwort —
  löst sofort einen Versand aus, die Millisekundenzahl nicht.

Der ausführliche Wortlaut geht nirgends verloren: er steht weiter im
Protokoll und in der Oberfläche, dort, wo ein Mensch nachsieht, wenn er
wissen will, **warum** der Mäher schweigt.

Die Antwortzeile für den Miniserver (`MOWER;OK=…;CODE=…`) ist
**unverändert** — `mo_werte()` wurde nicht angefasst, ein zusätzliches Feld
dort wäre eine Änderung am Suchtext jeder bestehenden Anlage.

Neu im Reiter *Test*: eine Zeile, die das Verhalten misst statt einer Liste
im Quelltext — gleicher Zustand mit anderem Wortlaut muss dieselbe Signatur
ergeben, ein anderer Grund bei gleichen Zahlen eine andere.

## Neu in 1.1.7

Die Feldbeschriftungen tragen jetzt Umlaute.

Spalte 5 der Tabelle in `mo_felder()` wandert als `Comment` in die
Importvorlage, und Loxone Config macht daraus den **Anzeigenamen der Kachel**.
Bis 1.1.6 stand dort ASCII-Umschrift — „1 = Maeher erreichbar", „Maehstunden
gesamt", „WLAN-Signalstaerke". Dieselben Texte erscheinen auch in der
Oberfläche des Plugins, im Reiter *MQTT* und in der Feldtabelle.

Umgestellt sind **elf** Beschriftungen: die neun, die
`Werkzeuge/vorlagen_pruefen.py` meldet, und zusätzlich „maeht" und „laedt" —
die beiden kennt die Wortliste des Werkzeugs nicht, und sie stehenzulassen
hätte dieselbe Tabelle halb umgestellt zurückgelassen. Dazu vier Erklärungen
aus Spalte 6, die ausschließlich in der Oberfläche erscheinen.

**Ohne Wirkung auf eine laufende Anlage.** Ein geänderter `Comment` ist beim
erneuten Import harmlos: Loxone Config legt ohnehin neu an, und der
Anzeigename hängt nicht am Suchtext. Unverändert bleiben die **Titel**
(`MOWER_OK`, `MOWER_CODE`, …), die **Suchtexte** und alle **MQTT-Themen** —
gemessen, 22 von 22 Titeln und 22 von 22 Suchtexten byteweise gleich mit
1.1.6, ebenso die sieben Titel und Adressen der Steuerbefehle.

**Nachgezogen in 1.1.10:** die Einheit heißt jetzt `°C` (siehe dort).

## Neu in 1.1.6

Eine Durchsicht am 06.09.2026 hat dreissig Befunde ergeben, davon keiner neu
in 1.1.5. Diese Fassung behebt sie. Die wichtigsten in der Reihenfolge ihrer
Wirkung:

**Der unangemeldete Endpunkt schreibt nicht mehr.** Gemessen: ein Aufruf ohne
jeden Parameter und ohne Token legte `mower.json` an — 686 Byte, mit Kennwort
und Aktionstoken, aus der Zweitschrift geheilt. Der Kopfkommentar von
`mower.php` wies genau das seit 1.1.4 als behoben aus; behoben war es nur für
die Token-Zweige. `mower.php` legt jetzt als Erstes einen Riegel für den
ganzen Prozess um (`mo_nur_lesen()`). Dasselbe galt für ein abgewiesenes
`?cmd=` bei beschädigter Konfiguration: es legte `mower.json.kaputt` an und
schrieb **je Anfrage** eine Protokollzeile.

**Ein einzelner ausgefallener Abruf verlor einen ganzen Mäheinsatz.** Wurde
mitten im Mähen einmal nicht gemessen, speicherte `mo_events_check()` den
Fehlwert `-1` als letzten Zustand; der Einsatz wurde danach nie als beendet
erkannt, die Statistik zählte ihn nicht, die Meldung „ist fertig" blieb aus —
und die stehengebliebene Uhr machte die Laufzeit des **nächsten** Einsatzes
falsch. Gemessen über vier Cron-Läufe, mit Gegenprobe ohne Abriss.

**Zustände gehen jetzt zurückbehalten (retained) hinaus.** Bis 1.1.5 schrieb
das Plugin ausnahmslos `publish`; am Broker lagen unter `maeher/#` null
zurückbehaltene Themen. Nach einem Neustart des Miniservers oder des Gateways
kam damit bis zu 30 Minuten lang an keinem Wert etwas an. Die Entscheidung
steht je Thema in `mo_mqtt_zustaende()` und `mo_mqtt_messwerte()`; eine neue
Prüfzeile im Reiter *Test* zählt nach, dass **jedes** gesendete Thema eine
Entscheidung trägt. Kein Themenname ändert sich.

**Sechs Werte erreichten MQTT höchstens halbstündlich.** `temperatur`,
`feuchte`, `wlan`, `dauer`, `timer` und `messer_rest` standen nicht in der
Änderungssignatur des Cron-Laufs. Gemessen: Temperatur 21,5 → 33,3, Feuchte
48 → 11, WLAN −55 → −88 — über MQTT gingen drei Datagramme hinaus (nur das
Lebenszeichen), über HTTP im selben Augenblick alle drei Werte. Die Signatur
entsteht jetzt aus dem vollen Wertsatz.

**`maeher/ts` und `maeher/zaehler` blieben stehen.** Sie kamen mit dem vollen
Wertsatz und trugen den Stand *vor* dem Fortschreiben des Laufzählers. Die
Thementabelle verspricht für beide „steht er still, läuft der Cron nicht
mehr". Sie gehen jetzt bei jedem Durchgang mit dem Lebenszeichen hinaus.

**Fehlende und untaugliche Gerätefelder werden benannt statt zu 0 gebogen.**
Fehlte `battery`, meldete die Zeile `BATT=0` bei `OK=1` — und 0 heisst in
Loxone „Akku leer". Kam statt einer Zahl ein Text (`"error_code":"E17"` mit
`"error_message":"Messer blockiert"`), verschwand die gemeldete Blockade
vollständig: `FEHLER=0`.

**`?refresh=1` ist tokenpflichtig geworden.** Es übergeht den
Zwischenspeicher; gemessen kosteten zehn Aufrufe ohne `refresh` null
Geräteabrufe und zehn mit `refresh` zwanzig. Damit liess sich die Bremse, die
Mäher und Webserver schützt, ohne Token von jedem Gerät im Netz abschalten.

**`?json=1` gibt ohne Token keine Klartextfelder mehr aus.** `name`, `text`,
`grundtext` und `fehlertext` trugen Name und **Adresse** des Mähers — genau
das, wofür `?debug=1` seit 1.1.4 ein Token verlangt. Der Zahlensatz und der
Block `werte` bleiben offen; Schritt 7 im Reiter *Einbindung in Loxone*
funktioniert unverändert.

**Eine Beanstandung verhindert das Speichern nicht mehr.** Bis 1.1.5 brach
eine einzige leere Mäheradresse das Speichern aller übrigen Felder ab, und
weil das Formular danach aus dem alten Stand gefüllt wird, waren die
Eingaben auch von der Seite fort. Beanstandete Felder behalten jetzt ihren
bisherigen Wert, alles Übrige wird gespeichert, und die Meldung sagt das.

**Das Protokoll wächst nicht mehr im Minutentakt.** Bei stummem Mäher
wechselte der Wortlaut zwischen „Connection timed out" und „antwortet gerade
nicht"; der Filter „nur bei Änderung" griff deshalb nie. Am Gerät gemessen:
604 Zeilen, alle vom selben Schlüssel, rund 1,3 je Minute — auf einer
Ramdisk. Verglichen wird jetzt die Fehlerklasse, und ein Dauerzustand kostet
höchstens eine Zeile je Stunde. Dasselbe gilt für die Fehlerzeile des
Cron-Skripts.

**Weiter behoben:** eine fehlerhafte Anfrage wurde mit HTTP 502 statt 400
beantwortet (die Art des Fehlschlags wurde aus dem Meldungstext geraten); der
Steuerbefehl `man` fehlte in der Importvorlage; die Vorlage schrieb
`PollingTime="60"`, während drei Textstellen „30 Sekunden" sagten; bei
digitalen Eingängen stand `Analog="false"`, das Loxone Config selbst fortlässt;
der Knopf *Debug* im Reiter *Test* verlinkte ohne Token und antwortete deshalb
mit HTTP 403; eine Protokollzeile liess sich über `?p=` fälschen; jeder
erfolgreiche Abruf erzeugte zwei unterdrückte `unlink`-Warnungen; die
Prüfzeile „Reiter" verglich zwei von drei Stellen, obwohl Beschriftung und
Kommentar drei zusicherten; `postinstall.sh` meldete bei **jeder**
Aktualisierung „Konfiguration aus Sicherung wiederhergestellt" und bat, den
Mäher-Zugang einzutragen; das Deinstallationsskript gab Entwarnung über
Zugangsdaten, die noch dalagen, rechnete eine Verzeichnisebene zu weit und
benutzte `<WARNING>` für einen Aufräumhinweis; `preupgrade.sh` legte seine
Rettung in einen Ordner, den der Installer selbst zurückspielt; dazu eine
doppelte Maskierung, eine einsprachige Spaltenüberschrift, zwei Legenden in
einem Reiter und eine verschluckte Leerstelle.

**Ausdrücklich NICHT geändert:** alle Namen, an denen eine laufende Anlage
hängt — die 22 Titel der Eingänge, die sechs Titel der Steuerbefehle, ihre
Adressen und sämtliche MQTT-Themen. Der Wurzeltitel der Eingangsvorlage steht
wieder auf `Rasenmaeher` wie in 1.1.4; 1.1.5 hatte ihn auf `Rasenmäher`
geändert, und das ist der Gerätename in Loxone Config. Aus demselben Grund
bleiben die drei ASCII-Umschriften in den Titeln der Ausgangsvorlage stehen —
`Werkzeuge/umschrift_pruefen.py` meldet dafür eine Fundstelle, und die ist
gewollt.

## Neu in 1.1.5

Bis 1.1.4 lieferte die Vorlage der Steuerbefehle **sechs Ausgänge ohne
Beschriftung**.

Loxone Config nimmt den `Comment` einer Vorlage als **Anzeigenamen**. Stand
dort nichts, zeigte Config den Titel. Jetzt steht dort ein Name mit
Gerätevorsatz — die Bausteinsuche des Miniservers kennt den Geräteknoten
nicht, und „Automatik" gibt es auch im Batterie-Plugin.

**Die Titel sind unverändert geblieben** — ein geänderter Titel legt beim
erneuten Import neue Ausgänge **neben** die alten. Wer die Vorlage neu
einliest, bekommt dieselben Ausgänge, nur mit Namen.

`Maeher starten` → **Mäher: starten**, `Automatik` → **Mäher: Automatik**.

Gemessen: 6 von 6 Titeln und Befehlen byteweise wie in 1.1.4, 0 Ausgänge ohne
Beschriftung (vorher 6), längster Anzeigename 31 Zeichen. Im Kopf der Vorlage
steht jetzt außerdem, dass Loxone Config beim Import neu anlegt und nichts
überschreibt. In beiden Vorlagenköpfen ist die ASCII-Umschrift berichtigt:
„ueber" und „enthaelt" im Ausgang, „ueberschreibt" im Eingang — diese drei
Wörter standen in Loxone Config auf dem Bildschirm.

**Was NICHT geändert ist:** die Beschriftungen der Eingänge in `mo_felder()`
tragen weiter ASCII-Umschrift („Maeher erreichbar"). Das sind Anzeigenamen
bestehender Eingänge; sie zu berichtigen ist eine eigene Entscheidung.

## Neu in 1.1.4

Diese Fassung behebt neunzehn gemessene Befunde aus einer vollständigen
Durchsicht. Die Messungen stehen in der Befundliste zur Vorfassung.

**Umstiegsfolgen — bitte vor dem Einspielen lesen:**

- **Bei nicht erreichbarem Mäher senden `BATT`, `FEUCHTE` jetzt `-1` und
  `TEMP`, `WLAN` jetzt `-999`** statt einer 0. Eine 0 ist bei diesen vier
  Feldern ein gültiger Messwert: `BATT=0` heißt „Akku leer“, `WLAN=0` bei
  MaxVal 0 heißt „bestes Signal“. Eine Loxone-Regel „Warnung, wenn `BATT`
  unter 20“ sprach deshalb bei jedem Verbindungsabriss an. **Wer solche
  Regeln hat, prüft sie** — und importiert die Vorlage neu, weil `MinVal`
  mitgezogen wurde.
- **`?debug=1` verlangt jetzt ein Token.** Der Aufruf nennt Name und Adresse
  des Mähers, WLAN-Pegel und den Nullpunkt des Messerwechsels; der Endpunkt
  liegt im unangemeldeten Bereich.
- **`?cmd=…&json=1`** wird abgewiesen statt still zu JSON zu werden.
- **Fehlgeschlagene Befehle antworten nicht mehr mit HTTP 200**, sondern mit
  400 (Anfrage taugt nicht), 409 (nicht eingerichtet) oder 502 (Gerät hat
  nicht geliefert).
- **Der `Comment` der Importvorlage ist kürzer.** Loxone Config macht daraus
  den Anzeigenamen der Kachel; sechs davon waren ganze Sätze, der längste 95
  Zeichen. Ein erneuter Import legt **neue** Bausteine an und überschreibt
  nichts — wer die Namen übernehmen will, löscht die alten selbst.

**Neu:**

- **Messerwechsel je Mäher.** Intervall und Nullpunkt stehen jetzt in der
  Mäher-Tabelle, zwei Felder je Zeile. Bleibt ein Feld leer, gilt die
  Vorgabe unter der Tabelle — **bestehende Anlagen ändern sich damit
  nicht**: jeder Mäher erbt den bisherigen globalen Wert, bis Sie etwas
  eintragen. Bis 1.1.3 galt ein einziger Nullpunkt für alle, während Kachel
  und Warnung je Mäher angezeigt wurden; ein Quittieren für Mäher 2
  verschob den Nullpunkt aller anderen mit. Der Knopf „Messerwechsel
  quittieren“ hat ab zwei Mähern eine Auswahl, und
  `?cmd=blade_reset&dev=2&token=…` quittiert gezielt den zweiten.

**Behoben:**

- **`cron.php` war über HTTP ohne Token erreichbar.** Gemessen: ein Aufruf
  aus dem Netz antwortete HTTP 200 und trieb den Laufzähler über fünf
  Aufrufe von 1 auf 6. Damit ließ sich genau die Auskunft fälschen, an der
  der Miniserver einen stehenden Cron erkennt. Der Lauf läuft jetzt nur noch
  auf der Kommandozeile.
- **Ohne `php-curl` folgte das Plugin einer Weiterleitung** und schickte die
  Zugangsdaten des Mähers ein zweites Mal an das Umleitungsziel. Der
  curl-Zweig verbot das seit jeher; der Ersatzweg tut es jetzt auch.
- **`?cmd=blade_reset` setzte den Nullpunkt auf 0, wenn der Mäher schwieg** —
  und meldete `OK=1`. Der echte Nullpunkt war damit fort. Jetzt bleibt er
  stehen, und die Antwort sagt, warum.
- **Die Konfiguration wurde im Aktualisierungsfall nie vervollständigt.** Der
  Reiter Test meldete auf jeder bestehenden Anlage dauerhaft „es fehlen 7 von
  10“, ohne dass die Oberfläche es je behob.
- **Die eigene Sicherung wurde abgelehnt**, sobald die Anlage von der
  Einzelgeräte-Fassung stammte: die Altschlüssel `ip`, `user`, `pass`
  wanderten mit und galten beim Zurückspielen als „unbekannt“.
- **Lebenszeichen, Fehlerhistorie und Einsatzstatistik überstehen jetzt ein
  Update.** Bis 1.1.3 räumte der Installer `data/plugins/<ordner>/` bei jedem
  Upgrade ab, und `preupgrade.sh` sicherte nur `mower.json` und `mower.log`.
  Der Laufzähler fing danach bei 0 an — am Miniserver nicht von einem
  stehengebliebenen Cron zu unterscheiden.
- **Eine tokenlose, abgewiesene Anfrage legte die Konfigurationsdatei an**,
  wenn eine Zweitschrift daneben lag — der Zustand nach jedem Upgrade. Der
  unangemeldete Endpunkt liest jetzt nur.
- **Vier Zeilen der Themen-Tabelle standen ohne Bedeutung da** (`batterie`,
  `messer_rest`, `messer_warn`, `temperatur`): der Feldname wurde aus dem
  Themennamen gerechnet statt zugeordnet.
- **Die Cron-Sperre war eine Vorprüfung**, kein `flock`; die Abschlussfunktion
  löschte die Sperre nach Pfad und traf damit die des anderen Laufs.
- **`cron.01min` warf Ausgabe und Rückgabewert weg.** Ein Fehlschlag geht
  jetzt ins Protokoll des Plugins.
- **Der Selbsttest meldete `FASSUNG=1.1.0`**, seit drei Fassungen. Die Nummer
  kommt jetzt aus der Plugin-Datenbank von LoxBerry.
- **`?dev=` wurde still zurechtgebogen**: `?dev=99999` lieferte unauffällig
  die Werte von Mäher 1.
- Ein **geleertes Adressfeld** verwarf die Mäher-Zeile samt Kennwort, obwohl
  der Hilfetext daneben zusagte, gelöscht werde nur über den Haken.
- `?roh=` und `?ptest=` unterscheiden jetzt „kein Token eingerichtet“ von
  „falsches Token“.
- Der Auftragsparameter `?p=` wird gegen eine Positivliste geprüft und
  abgewiesen statt gefiltert; `&` kam bisher durch.
- `mo_say()` hält eine Verbindungs-Zeitgrenze ein — ohne sie konnte eine
  Ansage an einen stummen Music-Server den Cron über die Minute ziehen.
- MQTT-Zeilen tragen ein Zeilenende; ein kurzer Schreibvorgang gilt nicht
  mehr als Erfolg.
- Der Arbeitsordner heißt jetzt `/tmp/<ordner>` statt fest `/tmp/robonect` —
  bei einer Zweitinstallation teilten sich beide Sperrdatei und Zustand.
- Kleinere Berichtigungen: `mo_kuerzen()` schnitt eine abgeschnittene
  UTF-8-Folge nicht ab, `json_encode()`-Fehlschläge blieben stumm, eine
  `mkdir`-Warnung stand in jedem Prüflauf, die Prüzeile „Themenliste gegen
  den Sendecode“ verglich nichts, tote Reste entfernt.

## Neu in 1.1.1 bis 1.1.3

Zu diesen drei Schritten stand hier nichts. Nachgetragen, gemessen am
Dateibefund — nicht an einer Absicht:

- **1.1.3** ändert genau einen Sprachwert je Sprache: die Überschrift des
  Abo-Kastens heißt „Das Abo im MQTT-Gateway“ statt „Dieses Abo im
  MQTT-Gateway eintragen“. Unter Gateway V2 gibt es nichts einzutragen.
- **1.1.1 und 1.1.2** lassen sich hier nicht mehr belegen: weder die Ordner
  noch die Archive liegen im Arbeitsordner. Was sie geändert haben, steht auf
  ihren Release-Seiten.

## Neu in 1.1.0

Diese Fassung behebt drei Dinge, die **gemessen** wurden, und ergänzt vier
Funktionen. Die vollständige Liste mit den Messwerten steht in der
Vorschlagsdatei zu 1.0.13.

**Der Knopf „Einstellungen sichern" lieferte keine Datei.** Sein Zweig stand
hinter `LBWeb::lbheader()`; der Seitenkopf war damit schon geschrieben, und
`header()` kam zu spät. Statt eines Downloads bekam der Anwender zwei Warnungen
und die vollständige Konfiguration **samt Aktionstoken als sichtbaren Text** in
einer HTML-Seite. Die Reihenfolge in `index.php` ist jetzt Bauvorschrift, und
eine Zeile im Reiter Test prüft sie nach.

**Eine beschädigte Konfigurationsdatei riss die Zweitschrift mit.** Ungültiges
JSON galt stillschweigend als leer; ein einziger Aufruf der Oberfläche genügte,
um Mäher, Passwort, Nullpunkt und MQTT-Einstellung zu verlieren, ein neues
Aktionstoken zu würfeln — womit jede Loxone-Adresse auf 403 lief — und die
Zweitschrift mit der Werkseinstellung zu überschreiben. Ohne eine einzige
Meldung. Jetzt bleibt die beschädigte Datei als `mower.json.kaputt` liegen, es
gibt genau eine Protokollzeile, die Konfiguration wird aus der Zweitschrift
wiederhergestellt, und die Zweitschrift wird nur noch überschrieben, wenn
wirklich eine Konfiguration **mit** Token gespeichert wird.

**Ein Formular von einer fremden Seite konnte das Aktionstoken neu würfeln.**
`htmlauth/` schützt gegen den unangemeldeten Aufruf, nicht dagegen, dass der
Browser eines angemeldeten Bedieners ein untergeschobenes Formular abschickt.
Danach hätten sämtliche Virtuellen Ausgänge HTTP 403 bekommen — still, denn ein
Virtueller Ausgang wertet die Antwort nicht aus. Jedes der Formulare trägt
jetzt ein aus dem Aktionstoken abgeleitetes Merkmal, geprüft von **einem**
Wachposten vor allen Handlern.

Dazu:

- **Ein Lebenszeichen.** Ein virtueller Eingang behält seinen letzten Wert;
  fällt der Cron-Lauf aus, steht in Loxone weiter „parkt, Akku 80 %". Neu sind
  `TS` (Zeitstempel), `ZAEHLER` (läuft 0…999 um) und `FEHLERALTER`, über MQTT
  zusätzlich `<präfix>/status/ts`, `/status/zaehler` und `/status/ok`.
  Baustein 8 der Liste im Reiter „Einbindung in Loxone" wertet das aus.
- **Der MQTT-Gateway wird nach seiner Fassung gefragt.** `Gatewayversion` aus
  `general.json` entscheidet, ob das Abo von Hand einzutragen ist (V1) oder
  nicht (V2). Ist die Fassung nicht lesbar, stehen beide Sätze da. Der Schritt
  „Abo eintragen" fehlte bisher ganz.
- **Bis zu neun Mäher** statt zwei, mit ausgeschriebenem Index und Löschhaken.
- **Einsatzstatistik** (ab Werk aus), **Fehlerhistorie**, **Trockenlauf** für
  die Steuerbefehle und ein Knopf für die **rohe Antwort** des Moduls.
- Der Reiter Test hat eine **Selbstprüfung** mit zwölf Zeilen; bisher standen
  dort nur Knöpfe.
- Der Netzabruf läuft über `curl`, wenn `php-curl` vorhanden ist, sonst über
  `file_get_contents` — beide mit eigener Verbindungs-Zeitgrenze —
  `file_get_contents` deckt mit `timeout` nur das Lesen ab, für den
  Verbindungsaufbau galt `default_socket_timeout` mit 60 Sekunden. Ein falsches
  Passwort wird jetzt als solches gemeldet und nicht mehr als „keine
  Verbindung".
- Der MQTT-Versand kommt ohne `php-sockets` aus. `@socket_create()` fängt einen
  fehlenden Funktionsnamen nicht ab — der Cron-Lauf starb dann mitten in der
  Schleife, und `?ptest=1` antwortete dem Miniserver mit HTTP 500.

**Nicht am Gerät geprüft:** Diese Fassung ist gegen einen Prüfstand gemessen,
nicht gegen ein Robonect-Modul. Die Knöpfe „Rohe Antwort" im Reiter Test sind
genau dafür da, die offenen Fragen an der eigenen Anlage zu beantworten.

## Neu in 1.0.12

**Der MQTT-Weg liefert jetzt alles, was der HTTP-Weg liefert.** Bisher
veröffentlichte das Plugin über MQTT 15 Werte, über HTTP aber 20: es fehlten
`timer` und die vier Melde-Merker `ann` (Meldefenster), `audio` und `push`
(Freigaben aus der Konfiguration) sowie `ptest` (Test-Push). Wer auf MQTT
umstellte, verlor damit genau die Werte, mit denen sich Ansage und
Pushnachricht im Miniserver steuern und **prüfen** lassen — der Test-Push
löste über MQTT schlicht nicht mehr aus.

Drei Änderungen, damit das wirklich wirkt:

- Die vier Merker kommen aus **einer** Funktion (`mo_meldeflags()`), die
  beide Wege benutzen. HTTP und MQTT können nicht mehr auseinanderlaufen.
- Sie stehen jetzt auch in der **Signatur** des Cron-Laufs. Ohne das wären
  sie zwar in der Nachricht gewesen, die Nachricht aber nicht verschickt
  worden: `ann` und `ptest` ändern sich allein durch Zeitablauf, nicht durch
  einen Zustandswechsel — ein gesetzter `ptest` wäre bis zum halbstündlichen
  Lebenszeichen liegengeblieben, sein Fenster ist aber nur fünf Minuten breit.
- `?ptest=1` veröffentlicht **sofort**, statt bis zu eine Minute auf den
  nächsten Cron-Lauf zu warten. Ein Test, der erst eine Minute später wirkt,
  sieht aus wie ein Test, der nicht wirkt.

**`?ptest=1` verlangt jetzt ein Token.** Bisher konnte jedes Gerät im Heimnetz
dem Anwender eine Pushnachricht aufs Telefon schicken — und seit dieser Fassung
hätte es zusätzlich eine MQTT-Meldung ausgelöst. Der Saugroboter verlangt seit
1.0.4 ein Token, hier fehlte es. Die Adresse steht in der Oberfläche mit Token
dabei; wer sie nirgends verdrahtet hatte, merkt nichts.

## Neu in 1.0.11

**Token pruefbar, ohne etwas auszuloesen.** Neuer Aufruf
`?selftest=1&token=…` — antwortet `SELFTEST;OK=1;TOKEN=OK` beziehungsweise
HTTP 403 mit `SELFTEST;OK=0;ERR=TOKEN`. Es wird dabei nichts geschaltet und
nichts angefahren. Hausstandard fuer alle Aktionsendpunkte.

## Neu in 1.1.18

Sprachausgabe in der Hausform aller Plugins (Entscheidung 40, Stufe 2) mit dem gemeinsamen Sprachmodul 1.1.1.
Gemessen unter PHP 7.4 und 8.5 gegen Attrappen (Music Server, Alexa-NG, Chromecast 4 Lox NG); nicht am Gerät,
nicht an einem echten Lautsprecher.

* **Ab Werk unverändert:** angesagt wird nur mit dem Haken „Audioausgabe aktiv“ (ab Werk aus); Ausgabeart
  Loxone Music Server; dieselben sechs Ausgabearten wie bisher. Gespeicherte Einstellungen bleiben.
* **Abschnitt Sprachausgabe im Reiter Einstellungen** in der gemeinsamen Form: dieselben Felder und Texte wie
  in den anderen Plugins, die Felder der gewählten Ausgabeart werden eingeblendet. Eine Beanstandung markiert
  das Feld, behält die Eingabe und speichert nichts.
* **Adresse des Music Servers und eigene Adressvorlage müssen im Heimnetz liegen** (private Adressen, Namen
  ohne Punkt oder auf `.local`, `.lan`, `.home`, `.fritz.box`, `.home.arpa`, `.internal`, `.intranet`,
  `.intern`) – beim Speichern, beim Zurückspielen einer Sicherung und vor jedem Senden. Eine Adresse im
  Internet würde den Ansagetext hinaustragen.
* **Strengere Prüfung:** Sprache zwei Buchstaben, Zonen als Zahlen durch Komma (je wahlweise `~Lautstärke`
  1 bis 100), Lautstärke für Alexa-NG und Google leer oder 1 bis 100 (0 wäre stumm und gälte als gesprochen).
* **Testansage** (Reiter Test) über die gemeinsame Sprachausgabe; Neuladen der Seite spricht nicht erneut.
  Der Satz ist jetzt der gemeinsame Testsatz der Sprachausgabe.
* **Reiter Test:** eine Zeile „Ist die Sprachausgabe eingerichtet?“ für alle Ausgabearten (bisher je eine für
  Alexa-NG und Google). Alexa-NG und Chromecast 4 Lox NG werden nur bei geöffnetem Reiter gefragt, ohne dass
  dort etwas gesprochen wird; der Music Server nie.
* **Protokoll:** eine Ansage steht als Kurzzeile darin (Ausgabeart, Ergebnis, Zeichenzahl, HTTP-Code) – nie
  der Text, nie ein Token. Auch die Zeile „Meldung:“ nennt jetzt nur die Anlässe (Fehler, fertig, Akku,
  Messer) und die Länge; der Satz selbst ist zugleich der Ansagetext.
* Wartezeit beim Music Server 10 s wie in allen Plugins (bisher 5 s); ein Netzfehler nennt seinen Text.
* Die Einstellungen bekommen zwei Felder `tts.sonos_zone` und `tts.sonos_laut` mit Vorgabewerten (Sonos4Lox
  bot dieses Plugin damals noch nicht an). Eine Sicherung aus 1.1.17 und älter wird angenommen.

**In Loxone:** nichts zu tun.

## Was 1.1.17 behebt

Gemeinsame Sprachausgabe (Entscheidung 40, Stufe 1).
Gemessen gegen Attrappen (Music Server, Alexa-NG,
Chromecast 4 Lox NG) unter PHP 7.4 und 8.5 (Windows) und PHP 8.3 mit und ohne curl (WSL), dazu die Oberfläche unter
PHP 7.4 und 8.5. Nicht am Gerät, nicht an einem echten Lautsprecher.

* **Ansagen laufen über die gemeinsame Sprachausgabe des Hauses** (`webfrontend/html/sprachausgabe.php`, Fassung
  1.0.2, in jedem Plugin mit Sprachausgabe dieselbe Datei). Einstellungen, Formular, Texte, Reiter Test und
  Sicherungsdatei bleiben, wie sie sind; eine Sicherung älterer Fassungen lässt sich weiter zurückspielen.
* **Der Ansagetext steht nicht mehr im Protokoll**, nur seine Länge, z. B. `Ansage gesendet (37 Zeichen) -> OK`
  (Music Server, MusicServer4Home, eigene Vorlage; bei Alexa-NG und Google stand schon bisher nur die Länge da).
  Die Länge zählt wie in den übrigen Zeilen dieses Protokolls die Bytes (ein Umlaut zählt zwei).
* **Music Server und eigene Vorlage:** Als gesendet gilt nur eine Antwort 2xx. Bisher galt auch eine Umleitung
  (HTTP 3xx) als gesendet, obwohl die Ansage dort nicht ankam. Die Wartezeit bleibt 5 s.
* **Webport:** Der Port des LoxBerry wird jetzt auch unter `WEBSERVER.Port` in `general.json` gefunden (bisher nur
  `Webserver.Port`). Das betrifft die Adressen von Alexa-NG und Chromecast 4 Lox NG. Ein Eintrag mit Zeichen hinter
  der Zahl (z. B. `8080abc`) gilt jetzt als ungültig, dann wird Port 80 benutzt.

**In Loxone:** nichts zu tun.

## Was 1.1.16 behebt

Baustein-Liste zum Nachbauen (Nachzug B: X-8, Hausregel A4).
Gemessen mit der gerenderten Oberfläche unter PHP 7.4 und 8.5 gegen die mitgelieferten Vorlagen; nicht am Gerät.

* **Baustein-Liste zum Nachbauen:** Schritt 6 im Reiter „Einbindung in Loxone“ ist jetzt EINE nummerierte Liste
  (# | Baustein | Name | Parameter | Eingänge verbinden mit) mit 28 Zeilen statt drei Teiltabellen mit Sammelzeilen
  („S1 / S2“, „U1 + ODER O1“, „S4 + Taster“). Neu vorne: der virtuelle HTTP-Eingang und der virtuelle Ausgang samt
  allen 22 bzw. 7 Befehlen – Titel, Adressen und Befehle so, wie die beiden Vorlagen-Knöpfe sie erzeugen (aus denselben
  Funktionen gelesen; mit eingeschalteter Einsatzstatistik erscheinen die vier zusätzlichen Werte von selbst).
* **Ausdrücklich ausgeschrieben, was vorher nur angedeutet war:** die Ausfallerkennung als Formel
  `I1 + 1230768000 - I2` (Loxone-Zeit, MOWER_TS) mit Schwellwertschalter 300 s; „CODE = 2“ als Wert MOWER_MAEHT;
  die Freigabe nach dem Regen als Einschaltverzögerung auf „Automatik“; beide Sperren (Regen, Ruhezeit) über ein
  ODER auf „Zur Ladestation“ – ein Befehl des virtuellen Ausgangs bekommt nur eine Quelle.
* **In Loxone:** nichts zwingend zu tun. Wer Regen- und Ruhezeitsperre beide direkt an „Zur Ladestation“ gelegt hat,
  führt sie nach der neuen Liste über ein ODER zusammen.

## Was 1.1.15 behebt

Ansage-3: Ausgabe über Google-Lautsprecher. Gemessen an einer Attrappe und am echten Endpunkt aus Chromecast 4 Lox NG 1.3.16 (Dienst-Attrappe) unter PHP 7.4 und 8.5; die Ausgabe über Alexa NG und alle übrigen Ausgabearten messen vorher = nachher gleich. Nicht am Gerät, nicht an echten Lautsprechern.

* **Neue Ausgabeart „Google-Lautsprecher (Chromecast 4 Lox NG)“** für die Ansagen des Mähers (Störung, Mähen beendet, Messerwechsel, Akku), ab Werk nicht gewählt. Voraussetzung ist das Plugin [Chromecast 4 Lox NG](https://github.com/timanders22/LoxBerry-Plugin-Chromecast4lox) ab 1.3.15 mit eingeschalteter „Sprachausgabe für andere Plugins“.
* Eigenes **Sprechtoken** (getrennt vom Alexa-NG-Token), wahlweise Lautsprecher (leer = Standardgerät, auch `alle` oder `gruppe:<Name>`) und Lautstärke (leer = Ansagelautstärke des Chromecast-Plugins). Das Token wird wie ein Kennwort behandelt: nie angezeigt, nie in einer Adresse oder im Protokoll, nicht in „Einstellungen sichern“; eine Sicherung mit Token wird abgewiesen, beim Zurückspielen bleibt das hinterlegte.
* Als gesendet gilt nur HTTP 200 mit `SPRECHEN;OK=1`. Bei einem Ausfall (Plugin fehlt oder zu alt, Sprachausgabe dort aus, Dienst aus, kein Lautsprecher verbunden, falsches Token, Stundengrenze) entfällt die Ansage – kein Wiederholen, kein Wechsel auf einen anderen Lautsprecher.
* Reiter Test: „Testansage sprechen“ zeigt bei dieser Ausgabeart die Antwortzeile; neue Zeile „Antwortet Chromecast 4 Lox NG, passt das Sprechtoken?“ (Selbsttest ohne Ansage, nur bei geöffnetem Reiter).
* Bei dieser Ausgabeart steht vom Ansagetext nur seine Länge im Protokoll.

## Was 1.1.14 behebt

Durchgang mit vier Prüfern (Befunde: `Pruefung-Durchgang-2026-09-29/Robonect_BEFUNDE_UND_VERBESSERUNGEN.md`, Entscheidungen 1, 3, 8, 16, 19, 26 und 28).
Gemessen mit Attrappen für das Robonect-Modul, Broker und Alexa-NG unter PHP 7.4, 8.3, 8.4 und 8.5; nicht am Mäher.

* **Sicherheit:** Ein Mähername oder Schlüssel aus einer Datei konnte im Reiter
  Test als Skript ausgeführt werden – behoben.
* **Ausfall:** Antwortet der Mäher nicht, bleiben Fehler, Modus und Akku auf dem
  letzten Messwert stehen; nur `ok`, `status` und `code -1` gehen hinaus. Bisher sah
  Loxone z. B. „kein Fehler“, obwohl der Mäher in Fehler 17 stand.
* **Befehle:** Ein einzelner verlorener Statusabruf sperrt `stop` nicht mehr
  60 Sekunden. Fehlgeschlagene Befehle nennen den Grund (Anmeldung, Modul, keine
  Antwort). Derselbe Modus innerhalb von 60 s geht nur einmal hinaus
  (`UNVERAENDERT=1`); Start, Stopp, Heim und Aufträge immer.
* **Mehrere Mäher:** Steuerbefehle und Vorlage gibt es für jeden eingerichteten
  Mäher.
* **Neue Ausgabeart „Alexa-NG“** für Ansagen (ab Werk nicht gewählt) mit Knopf
  „Testansage sprechen“.
* **Speichern:** PRG; bei einer Beanstandung wird nichts gespeichert, alle Mängel
  werden genannt, die Eingaben kommen markiert zurück, nichts wird still geklemmt.
  „Einstellungen sichern“ warnt; ein leeres Token in einer Sicherung behält das
  geltende mit Hinweis.
* **Neuinstallation:** Alte Einstellungen werden nach `.alt` gelegt statt
  eingespielt (`preinstall.sh`).
* **MQTT:** Abräumen bei Präfixwechsel und „MQTT aus“ (auch vorgemerkt für die
  Deinstallation), `-` für ausgetragene Mäher und fehlende Felder, nur Änderungen
  mit vollem Satz alle 30 Minuten und 5 ms Abstand, Abodatei, Spalte „retained“ in
  der Themenliste.
* PHP 8.5: keine Verfallsmeldung mehr.

## Was 1.0.4 behebt

Vier Meldungen eines Mitlesers. Alle vier treffen zu — bei der wichtigsten
stimmt allerdings weder die Zahl noch die Begründung, und das ändert die
Abhilfe.

### Zeitgrenze: richtig erkannt, falsch hergeleitet

Gemeldet: zwei offline Mäher kosten 2 × 8 s in `mo_events_check()` und
nochmals 2 × 8 s in der Cron-Schleife, zusammen 32 s. Nachgemessen gegen ein
Gegenstück, das die Verbindung annimmt und dann schweigt:

| | vorher | nachher |
|---|---|---|
| ein einzelner `mo_api()` | 8,0 s | 3,0 s |
| `mo_state()` (ein Mäher) | **16,0 s** | 3,0 s |
| `mo_events_check()`, zwei Mäher | 32,0 s | 6,0 s |
| danach die Cron-Schleife | **0,0 s** | 0,0 s |
| `mower.php` — was Loxone sieht | **16,1 s** | 3,1 s |
| derselbe Aufruf gleich danach | 16,1 s | **0,0 s** |

Zwei Korrekturen an der Herleitung:

Die 16 Sekunden je Mäher kommen **nicht** von einem doppelten Aufruf im Cron,
sondern von **zwei API-Abrufen in `mo_state()`** — `status` und `health`. Die
Cron-Schleife danach kostet gemessene 0,0 s, weil `mo_state()` das Ergebnis
zwischenspeichert, auch das gescheiterte. Die genannte Summe stimmt also
zufällig, der Weg dorthin nicht.

Der eigentliche Schaden steht in der vorletzten Zeile: **16,1 s in
`mower.php`**. Ein Loxone-Miniserver bricht einen virtuellen HTTP-Eingang
nach wenigen Sekunden ab — er bekommt gar nichts, während auf dem LoxBerry
ein Arbeiter blockiert ist.

Drei Änderungen, nicht nur eine:

1. Zeitgrenze 8 → **3 s**, wie vorgeschlagen.
2. `health` wird nur noch versucht, **wenn `status` geklappt hat**. Das halbiert
   die Wartezeit eines stummen Mähers, ohne im Normalfall etwas wegzulassen.
3. Ein **Merker „antwortet gerade nicht"** (60 s). Solange er steht, kehrt
   `mo_api()` sofort zurück. Deshalb die 0,0 s in der letzten Zeile — bei
   Loxone, das im Sekundentakt pollt, ist das der Unterschied zwischen
   „hängt" und „antwortet".

Gegengeprüft mit einem *antwortenden* Mäher: Status, Betriebsart, Batterie,
Betriebsstunden, Temperatur und Feuchte aus dem zweiten Abruf, WLAN und
Messerrestzeit kommen unverändert an.

### Race Condition beim Zwischenspeicher — zutreffend

Vier Sekunden gleichzeitiges Lesen und Schreiben:

| | vollständig | **kaputt** | leer |
|---|---|---|---|
| bisher | 26.558 | **9.039** | 320.934 |
| atomar | 56.636 | **0** | 0 |

Die leeren sind der häufigere Fall: `file_put_contents` kürzt die Datei
zuerst auf null. Jetzt Nebendatei plus `rename()`.

### Protokoll: Speicher ja, `tail` nein

Der Hinweis auf den RAM stimmt. Der empfohlene Weg über das Programm `tail`
ist aber die **langsamere** Lösung — an einer 522-kB-Datei gemessen, 200
Zeilen Ausgabe:

| Verfahren | Zeit | Speicher |
|---|---|---|
| `file()` + `array_reverse` (bisher) | 0,8 ms | 1436 KB |
| `exec("tail -n 200")` (empfohlen) | 1,7 ms | 34 KB |
| rückwärts mit `fseek` (jetzt) | **0,3 ms** | **34 KB** |

Rückwärts lesen ist bei beidem besser und kommt ohne fremden Prozess aus.

### Passwortmaskierung — zutreffend

`str_replace($pw, '***', $msg)` mit einem kurzen Passwort macht die Meldungen
unlesbar: Bei Passwort `at` wird aus „Status=mäht Batterie=80 %" ein
„St\*\*\*us=m\*\*\*eht …". Maskiert wird jetzt erst ab vier Zeichen. Die
Maskierung ist ohnehin nur ein Sicherheitsnetz — in die Meldungen gerät
regulär kein Passwort.

### Hausstandard

Die Reiter waren `<div>` ohne Verweis, `sm-active` vergab allein das
JavaScript — ohne JavaScript war die Seite leer und die Reiter nicht einmal
anklickbar. Jetzt echte Verweise mit serverseitigem `sm-active`, alle vier
über `?form=…` geprüft. Dazu `uninstall` und `prerelease.cfg` ergänzt
(`PRERELEASECFG` war leer bei eingeschaltetem Auto-Update), fünf tote
Sprachschlüssel entfernt — 238 Schlüssel, deutsch und englisch deckungsgleich
— und das Symbol auf das neue Hausmuster gebracht. Beide PHP-Fassungen
liefern in beiden Sprachen zeichengleiche Ausgabe ohne eine Meldung.

## Funktionen

- Status als **Zahl** (parkt, mäht, sucht Ladestation, lädt, Abschluss, Fehler,
  Schleifensignal verloren, abgeschaltet, schläft, wird gewartet) plus Klartext
- Betriebsart, Akku, Fehlercode und Fehlertext, Betriebsstunden, Dauer des
  aktuellen Zustands, Temperatur und Feuchte im Modul, WLAN-Signal
- **Schaubild**: Zeitleiste und Verläufe der letzten 24 Stunden, Mähdauer der
  letzten 7 Tage, Zeitplan der nächsten 7 Tage, Regler für die Befehle (bei mehreren
  Mähern nur die wichtigsten, zusammen höchstens zwölf)
- **Messerwechsel-Überwachung**: Intervall in Betriebsstunden, Restlaufzeit,
  Warnung — Quittieren per Knopf oder `?cmd=blade_reset`
- **Steuerung** über MQTT (Befehlsbrücke: `maeher/befehl/starten`, `anhalten`, `automatik`, `heim`,
  `feierabend`, `handbetrieb`, `auftrag` mit Minuten, `messer_gewechselt`) oder für bestehende Anlagen per
  einfachem GET: `auto`, `man`, `home`, `eod`, `start`, `stop`, `job`
- **Meldungen** als Ansage (TTS) und/oder Push: Störung, Schleifensignal
  verloren, Mähen beendet, Messerwechsel fällig, Akku unter 20 %. Die Ansage
  geht an den Loxone Music Server, Audioserver4Home/MS4H, eine eigene
  URL-Vorlage oder über das Plugin
  [Alexa-NG](https://github.com/timanders22/LoxBerry-Plugin-Alexa-NG) an
  Echo-Geräte (ab Werk nicht gewählt; das Sprechtoken wird wie ein Kennwort
  behandelt und reist nicht in der Sicherung)
- **Ausgabeart „Google-Lautsprecher (Chromecast 4 Lox NG)“** (ab Werk nicht
  gewählt): Ansagen über das Plugin
  [Chromecast 4 Lox NG](https://github.com/timanders22/LoxBerry-Plugin-Chromecast4lox)
  ab 1.3.15 an Chromecast- und Nest-Lautsprecher. Dort „Sprachausgabe für andere
  Plugins“ einschalten und ein Sprechtoken festlegen; hier Lautsprecher (leer =
  Standardgerät), Lautstärke (leer = Ansagelautstärke) und dieses Token eintragen –
  ein eigenes, getrennt vom Alexa-NG-Token. Als gesendet gilt nur HTTP 200 mit
  `SPRECHEN;OK=1`. Fällt das Plugin aus (fehlt oder zu alt, Sprachausgabe dort aus,
  Dienst aus, kein Lautsprecher verbunden, falsches Token), entfällt die Ansage –
  kein Wiederholen, kein Wechsel auf einen anderen Lautsprecher. Testansage,
  Reiter Test („Antwortet Chromecast 4 Lox NG, passt das Sprechtoken?“) und
  Protokoll nennen HTTP-Code und `GRUND`; vom Ansagetext steht nur die Länge im
  Protokoll
- Bis zu **neun Mäher**, MQTT, JSON, Protokoll (Passwörter werden maskiert)
- Reiter: Einstellungen, Schaubild, MQTT, Einbindung in Loxone (mit zwei Baustein-Listen, Bildern
  und Schritt-für-Schritt-Anleitung aus dem LoxBerry-Plugins Musterprojekt), Test, Logdateien

## Endpunkte

| Aufruf | Zweck |
|---|---|
| `/plugins/robonect/mower.php` | Loxone-Zeile `MOWER;OK=..;CODE=..;BATT=..;STUNDEN=..;MESSER=..;…` |
| `/plugins/robonect/mower.php?json=1` | kompletter Zustand als JSON. **Ohne Token ab 1.1.6 ohne die Klartextfelder** `name`, `text`, `grundtext`, `fehlertext` — sie trugen Name und Adresse des Mähers |
| `/plugins/robonect/mower.php?refresh=1&token=…` | Zwischenspeicher übergehen und frisch messen. **Token nötig ab 1.1.6** |
| `/plugins/robonect/mower.php?dev=2` | zweiter Mäher (1 bis 9; unzulässige Nummern werden mit HTTP 400 abgewiesen) |
| `/plugins/robonect/mower.php?debug=1&token=…` | Klartext-Übersicht **(Token nötig ab 1.1.4)** |
| `/plugins/robonect/mower.php?selftest=1&token=…` | prüft nur das Token, löst nichts aus |
| `/plugins/robonect/mower.php?roh=status&token=…` | rohe Antwort des Moduls (Weißliste, nur lesende Befehle) |
| `/plugins/robonect/mower.php?cmd=auto&token=…` | Automatik (auch `man`, `home`, `eod`, `start`, `stop`) |
| `/plugins/robonect/mower.php?cmd=job&p=duration%3D60%26after%3D1&token=…` | Mähauftrag: 60 Minuten ab sofort, danach zur Ladestation. `p` nimmt `start`, `end`, `duration` und `after` des Moduls |
| `/plugins/robonect/mower.php?cmd=blade_reset&token=…` | Messerwechsel quittieren |
| `/plugins/robonect/mower.php?cmd=start&probe=1&token=…` | Trockenlauf: sagt, was gesendet würde |
| `/plugins/robonect/mower.php?ptest=1&token=…` | Test-Pushnachricht auslösen **(Token nötig ab 1.0.12)** |

**Jeder auslösende Aufruf verlangt `&token=…`** — den Wert zeigt der Reiter
*Einbindung in Loxone*. Ohne ihn antwortet der Endpunkt mit HTTP 403, und ein
Virtueller Ausgang meldet das nicht: die Adresse sieht dann aus, als hätte sie
gewirkt. Bis 1.1.3 standen die Befehlszeilen in dieser Tabelle ohne Token — wer
sie abschrieb, bekam 403.

Die Antwort eines Befehls lautet `CMD;OK=1|0|2;BEFEHL=…[;UNVERAENDERT=1;SEIT_S=n][;GRUND=…];INFO=…`.
Derselbe **Modus** (`auto`, `man`, `home`, `eod`, `job`) innerhalb von 60 s geht
nicht noch einmal an den Mäher (`UNVERAENDERT=1`); `start` und `stop` gehen
immer hinaus. Scheitert ein Befehl, nennt `GRUND` die Ursache: `anmeldung`
(Kennwort), `abgewiesen` (HTTP-Fehler des Moduls), `modul` (das Modul lehnt
ab, `INFO` trägt seine Meldung), `kein_json`, `keine_antwort` (Ausgang
unbekannt — der Befehl kann trotzdem gewirkt haben). Ein Befehl fragt das
Modul immer selbst, auch wenn ein Statusabruf eben ohne Antwort blieb.

`?json=1` lässt sich **nicht** mit einem Befehl verbinden: `?cmd=stop&json=1`
wird seit 1.1.4 mit HTTP 400 und `ERR=MEHRDEUTIG` abgewiesen. Bis 1.1.3 gewann
stillschweigend das JSON, und der Befehl geschah nie.


### Wertebereiche am Miniserver

Einige Felder melden einen **Fehlwert**, wenn der Mäher nicht antwortet oder ein
Wert nicht bekannt ist — und zwar einen, der als Messwert nicht vorkommen kann:
eine 0 hieße bei `WLAN` „bestes Signal", bei `TEMP` „0 °C". Der virtuelle
Eingang in Loxone Config muss diesen Fehlwert **zulassen**. Liegt ein Wert
außerhalb von `MinVal`/`MaxVal`, meldet Loxone ihn als außerhalb des
Wertebereichs und zeigt nicht den Fehlwert — an einer Anlage gelesen: ein
Eingang für die WLAN-Signalstärke mit `MinVal -120` zeigte bei stummem Mäher 0,
also „bestes Signal".

Die Importvorlage aus dem Reiter *Einbindung in Loxone* setzt die Grenzen
richtig. Wer Eingänge **von Hand** anlegt oder ältere hat — für die
Befehlserkennung am virtuellen HTTP-Eingang wie für einen virtuellen Eingang
hinter dem MQTT-Gateway —, stellt sie so ein:

| Feld (HTTP) | MQTT-Thema | MinVal | MaxVal | Einheit | nicht bekannt / Mäher stumm |
|---|---|---|---|---|---|
| `OK` | `ok` | 0 | 1 | | 0 |
| `CODE` | `code` | -1 | 99 | | -1 (über MQTT flüchtig) |
| `MODUS` | `modus` | -1 | 99 | | -1 (über MQTT: letzter Messwert bleibt) |
| `BATT` | `batterie` | -1 | 100 | % | -1 |
| `MAEHT`, `LAEDT`, `MESSERWARN` | `maeht`, `laedt`, `messer_warn` | -1 | 1 | | -1 (über MQTT: letzter Messwert bleibt) |
| `TIMER` (0 aus, 1 aktiv, 2 Standby) | `timer` | -1 | 2 | | -1 (über MQTT: letzter Messwert bleibt) |
| `FEHLER` | `fehler` | 0 | 10000 | | 0 (über MQTT: letzter Messwert bleibt) |
| `STUNDEN` | `stunden` | -1 | 100000 | h | -1 |
| `DAUER` | `dauer` | -1 | 10000 | min | -1 |
| `MESSER` | `messer_rest` | -1 | 10000 | h | -1 |
| **`TEMP`** | **`temperatur`** | **-999** | 80 | °C | **-999** |
| `FEUCHTE` | `feuchte` | -1 | 100 | % | -1 |
| **`WLAN`** | **`wlan`** | **-999** | **0** | dBm | **-999** |
| `ANN`, `AUDIO`, `PUSH`, `PTEST` | `ann`, `audio`, `push`, `ptest` | 0 | 1 | | 0 |
| `TS` | `ts` | 0 | 2000000000 | s | — |
| `ZAEHLER` | `zaehler` | 0 | 999 | | — |
| `FEHLERALTER` | `fehleralter` | -1 | 100000 | h | -1 (kein Fehler bekannt) |
| `EINSHEUTE` / `MINHEUTE` | `einsheute` / `minheute` | -1 | 99 / 10000 | — / min | -1 (Statistik aus) |
| `EINSWOCHE` / `MINWOCHE` | `einswoche` / `minwoche` | -1 | 999 / 100000 | — / min | -1 (Statistik aus) |

Antwortet der Mäher nicht, gehen über MQTT nur `ok` (0), `status` und `code`
mit −1 (flüchtig) hinaus, dazu die Werte, die nicht vom Mäher stammen
(Meldeflags, `fehleralter`, Statistik); alle übrigen Themen bleiben auf dem
zuletzt gemessenen Wert — in Loxone gilt ein Zustand nur zusammen mit `ok`.
Liefert ein erfolgreicher Abruf ein Feld nicht, geht der davon abhängige
Zustand über MQTT als `-` hinaus (HTTP behält die Zahl der Tabelle).

Die letzten beiden Zeilen tragen nur bei eingeschalteter Einsatzstatistik Zahlen,
sonst -1. Die Zahlen der Tabelle stehen im Plugin an einer Stelle (`mo_felder()` in `mower_lib.php`); die
Importvorlage und die Beschriftungen im Reiter *Einbindung in Loxone* kommen aus derselben.

### Der Datenordner und die Zweitschrift

`config/plugins/robonect/mower.json` wird bei **jedem** Update von LoxBerry
abgeräumt (`purge_installation`). Gerettet wird sie über `preupgrade.sh` und
über die Zweitschrift `config/plugins/robonect.backup.json`, die **neben**
dem Ordner liegt und deshalb überlebt. Dasselbe gilt für `lauf.json`,
`fehler.json` und `statistik.json` im Datenordner; `endpunkt.json` wird
bewusst nicht gerettet. Seit 1.1.12 setzt der Minutentakt aus, solange
`data/plugins/robonect.upgrade_laeuft` gilt, und die Rettung wird nach
Inhalt zurückgespielt (siehe *Neu in 1.1.12*).

`cron.php` im selben Verzeichnis ist **kein** Endpunkt, sondern der minutliche
Lauf. Er antwortet seit 1.1.4 nur noch auf der Kommandozeile; ein Aufruf über
HTTP wird mit HTTP 403 abgewiesen (siehe *Neu in 1.1.4*).

## Sicherheit

- Zugangsdaten in `config/plugins/robonect/mower.json` **und** in der
  Zweitschrift `config/plugins/robonect.backup.json` daneben (beide mit
  Dateirechten 0600). Übertragung per HTTP-Basic-Auth statt in der URL.
  Bis 1.1.5 stand hier „ausschließlich in mower.json" — das war falsch: die
  Zweitschrift trägt denselben Inhalt samt Kennwort und Aktionstoken und
  überlebt ein Update absichtlich. Bei einer **Neuinstallation** legt
  `preinstall.sh` eine liegengebliebene Zweitschrift nach
  `robonect.backup.json.alt` und meldet das; eingespielt wird sie nicht.
  Entfernt werden beide beim Deinstallieren (`uninstall/uninstall`)
- Das Passwortfeld zeigt den gespeicherten Wert nie an; leer lassen behält ihn
- Die Sprechtoken für Alexa-NG und für Chromecast 4 Lox NG werden wie Kennwörter
  behandelt: nie angezeigt, nie in einer Adresse oder im Protokoll, nicht in
  „Einstellungen sichern“; eine Sicherung, die ein Sprechtoken trägt, wird
  abgewiesen, und beim Zurückspielen bleibt das hinterlegte Token
- Vor dem Schreiben ins Protokoll werden Passwörter maskiert
- **Keine personenbezogenen Daten** im Plugin selbst

## Lizenz

MIT — siehe [LICENSE](LICENSE).
