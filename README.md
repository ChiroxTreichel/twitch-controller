# Twitch-Controller

Alerts, Ziele und Overlays für deinen Stream — auf deinem eigenen Server,
ohne Fremdplattform dazwischen.

Du bekommst eine Weboberfläche, in der du deine Follow-, Abo-, Bit- und
Raid-Alerts einstellst und als Browserquelle in OBS einbindest. Deine
Moderatoren kannst du einladen und ihnen genau die Rechte geben, die sie
brauchen. Was du nicht brauchst, installierst du einfach nicht.

---

## Was du dafür brauchst

**Einen kleinen Server mit Linux.** Bei Anbietern wie Hetzner, Netcup oder
Contabo kostet einer ab etwa 4 € im Monat. Es geht auch ein Raspberry Pi
zu Hause, wenn du dich damit auskennst. Nimm Ubuntu oder Debian, wenn du
die Wahl hast.

**Eine Domain.** Also eine Adresse wie `twitch.deinname.de`. Wenn du
schon eine Domain hast, reicht eine Unteradresse davon. Sie muss auf deinen
Server zeigen — bei deinem Domain-Anbieter heißt der passende Eintrag
**A-Record**, dort trägst du die IP-Adresse deines Servers ein.

**Zehn Minuten Zeit** und die Bereitschaft, einen Befehl in ein schwarzes
Fenster zu kopieren. Mehr ist es nicht.

> Warum überhaupt ein eigener Server? Weil damit deine Zuschauerdaten,
> deine Spenden und deine Einstellungen dir gehören und nicht einem
> Anbieter, der morgen die Preise ändert oder zumacht.

---

## Installation

Verbinde dich mit deinem Server. Bei Windows nimmst du dazu
[PuTTY](https://www.putty.org/) oder gibst in der Eingabeaufforderung
`ssh benutzer@server-ip` ein; bei Mac und Linux dasselbe im Terminal.

Dann kopierst du diese eine Zeile hinein und drückst Enter:

```bash
curl -fsSL https://raw.githubusercontent.com/ChiroxTreichel/twitch-controller/main/install.sh | sudo bash
```

Jetzt wirst du ein paar Dinge gefragt. Wo ein Vorschlag in Klammern
steht, reicht Enter:

1. **Zielordner** — wohin installiert wird. Vorschlag:
   `/opt/twitch-controller`.
2. **Deine Domain** — also `twitch.deinname.de`, ohne `https://`
3. **Wie HTTPS laufen soll** — wenn du nicht weißt, was das bedeutet:
   nimm die vorgeschlagene Antwort mit Enter. Sie ist richtig.
   Je nach Antwort kommt noch eine Frage hinterher: entweder eine
   E-Mail-Adresse für Let's Encrypt (darf leer bleiben) oder, wenn auf dem
   Server schon ein Nginx Proxy Manager läuft, der **Name im Proxy-Netz**.
   Den trägst du dort später als *Forward Hostname* ein.

Danach läuft alles von selbst. Beim ersten Mal dauert es ein paar Minuten,
weil einiges heruntergeladen wird. Am Ende steht auf dem Bildschirm, was
noch zu tun ist.

Falls etwas fehlt — zum Beispiel Docker, das Programm, in dem alles läuft —
fragt das Skript, ob es das nachinstallieren soll. Sag ruhig ja.

**Zweite Installation auf demselben Server?** Geht: wähle einfach einen
anderen Zielordner und eine andere Domain. Die beiden kommen sich nicht
in die Quere — das Skript vergibt eigene Namen (`twitch-controller-2`,
`overlays-2` …).

---

## Twitch-Verbindung anlegen

Das ist der einzige Schritt, der etwas Klickarbeit ist. Twitch verlangt,
dass jede Installation sich einmal offiziell anmeldet. Das musst nur du
machen, nicht deine Zuschauer.

1. Öffne [dev.twitch.tv/console/apps/create](https://dev.twitch.tv/console/apps/create)
   und melde dich mit deinem Twitch-Account an.
2. **Name**: irgendwas, zum Beispiel `Meine Overlays`. Sieht niemand außer
   dir.
3. **OAuth Redirect URLs**: hier trägst du genau das ein, mit deiner
   eigenen Domain:

   ```
   https://twitch.deinname.de/auth/callback
   ```

   Achte darauf, dass kein Leerzeichen und kein Schrägstrich am Ende
   dazukommt. Das ist die häufigste Stolperstelle.
4. **Category**: `Website Integration`
5. Auf **Create** klicken.
6. Bei der neuen Anwendung auf **Manage** und dann auf **New Secret**.
   Du siehst jetzt zwei lange Zeichenfolgen: **Client ID** und
   **Client Secret**. Lass die Seite offen.

Das Client Secret bekommst du nur einmal zu sehen. Falls du es verlierst,
klickst du einfach erneut auf *New Secret* — das alte wird dann ungültig.

---

## Einrichtung im Browser

Jetzt öffne deine Adresse im Browser:

```
https://twitch.deinname.de
```

Du landest automatisch in der Einrichtung und wirst durch vier Schritte
geführt:

**1. Prüfung** — Es wird kontrolliert, ob auf dem Server alles vorhanden
ist. Steht überall „in Ordnung", klickst du weiter.

**2. Twitch-Anwendung** — Hier setzt du die Client ID und das Client
Secret aus dem vorigen Abschnitt ein. Das dritte Feld ist schon
ausgefüllt, das lässt du so.

**3. Kanal verbinden** — Ein Klick, dann fragt Twitch, ob du erlauben
willst. **Wichtig:** melde dich hier mit deinem Kanal-Account an, nicht
mit einem Bot- oder Zweitaccount. Dieser Account wird der Besitzer deiner
Installation.

**4. Events** — Hier wird bei Twitch angemeldet, worüber du informiert
werden willst: Follows, Abos, Bits, Raids. Ein Klick, fertig.

Danach bist du drin.

---

## Was du jetzt hast

Links im Menü findest du ganz unten **Konto** mit fünf Punkten:

| Punkt | Wofür |
| --- | --- |
| **Benutzer** | Moderatoren einladen und festlegen, was sie dürfen |
| **Aktivitäten** | Alles, was im Kanal passiert ist — Follows, Unfollows, Abos, Bits, Raids |
| **Overlay** | Die beiden Flächen, die du in OBS einbaust |
| **Plugins** | Zusatzfunktionen an- und abschalten |
| **Einstellungen** | System und Updates, Twitch-Verbindung, Zugangsdaten |

Die Oberfläche funktioniert auch auf dem Handy — das Menü steckt dort
hinter dem Knopf oben rechts.

Unfollows meldet Twitch selbst nicht. Der Server vergleicht deshalb alle
zehn Sekunden deine Follower-Liste und trägt ein, wer fehlt.

Der Kern selbst macht absichtlich wenig. Alles Weitere — Alerts,
Spendenziele, Chat-Befehle — kommt als **Plugin** dazu, und du
installierst nur, was du wirklich willst. Unter *Konto → Plugins* siehst
du, was verfügbar ist. Neue Menüpunkte von Plugins landen unten in ihrem
Bereich; die Reihenfolge änderst du unter *Konto → Einstellungen →
System*.

### Das Overlay in OBS einbauen

Das Overlay ist die durchsichtige Fläche, auf der später deine Alerts und
Ziele erscheinen. Sie zeigt von sich aus nichts — das machen die Plugins.
Einbauen kannst du sie aber schon jetzt, dann ist sie fertig, wenn das
erste Plugin dazukommt.

Es gibt zwei solche Flächen:

- **Main** (`/overlay`) — kommt in der OBS-Szene **über** deine Kamera.
- **Background** (`/overlay/background`) — kommt **unter** deine Kamera,
  für alles, was dich nicht verdecken soll.

Brauchst du nur eine, reicht Main. Welches Plugin auf welcher Fläche
liegt und was was verdeckt, stellst du unter *Konto → Overlay* ein —
Änderungen kommen in OBS von selbst an, ohne Neuladen.

1. Unter *Konto → Overlay* steht die Adresse. Kopiere sie.
2. In OBS: **Quelle hinzufügen → Browser**.
3. Die Adresse einsetzen, Breite **1920**, Höhe **1080** (bzw. die Größe,
   die unter *Konto → Overlay* eingestellt ist).
4. Auf **OK** klicken.
5. Für Background dasselbe noch einmal, mit der zweiten Adresse.

Jetzt kommt der Schritt, der leicht übersehen wird: **einmal anmelden.**
Eine Browserquelle in OBS ist ein eigener kleiner Browser und kennt deine
Anmeldung nicht.

6. Rechtsklick auf die Quelle → **Interagieren**
7. Im Fenster, das aufgeht, mit Twitch anmelden
8. Fenster schließen

Ab jetzt merkt sich OBS das. Ob es geklappt hat, prüfst du so: unter
*Konto → Overlay* **Verbindungsanzeige einblenden** anschalten — in OBS
erscheint unten links ein Punkt. Grün heißt verbunden. Bleibt er rot oder
kommt gar nichts, wiederhole Schritt 6 bis 8. Danach die Anzeige wieder
ausschalten.

> **Tipp:** Aktiviere bei der Quelle *nicht* die Option „Quelle beim
> Ausblenden herunterfahren". Damit vergisst OBS die Anmeldung immer
> wieder.

### Aktivitäten als Dock in OBS

Die Liste der Aktivitäten gibt es auch als schlanke Seite unter
`https://deine-domain/obs`. In OBS über **Ansicht → Docks → Eigenes
Browser-Dock** eintragen, dann hast du sie neben der Vorschau. Ein Dock
teilt die Anmeldung mit deinem Browser, hier musst du dich also nicht
extra anmelden.

Lief ein Alert, während OBS auf der falschen Szene stand? Neben jeder
Zeile mit Alert steht ein **Play-Dreieck**: es spielt den Alert noch
einmal ab — mit dem echten Namen, ohne dass etwas doppelt gezählt wird.

### Moderatoren einladen

Unter *Konto → Benutzer* klickst du auf **Link erstellen** und schickst
den Link an die Person. Sie meldet sich damit über Twitch an und ist
drin — ohne Passwort, ohne dass du ihr Zugangsdaten geben musst.

Standardmäßig darf sie erst mal nur zuschauen. Über **Rechte** legst du
einzeln fest, was sie ändern darf. Jedes Recht ist in normalem Deutsch
erklärt.

Ohne so einen Link kann sich niemand anmelden — auch nicht, wenn er deine
Adresse kennt.

---

## Auf dem neuesten Stand bleiben

Das geht aus der Oberfläche heraus: unter *Konto → Einstellungen* findest
du den Reiter **System**. Dort steht deine Version, und ein Klick auf
**Nach Updates sehen** prüft, ob es etwas Neueres gibt. Wenn ja, erscheint
**Jetzt aktualisieren** — das läuft im Hintergrund und ist meist in unter
einer Minute durch. Danach die Seite neu laden.

Deine Einstellungen, Benutzer, Daten und installierten Plugins bleiben
dabei erhalten.

**Plugins** aktualisierst du unter *Konto → Plugins* (einzeln oder mit
**Alle aktualisieren**). Wenn du dich darum nicht kümmern willst: unter
*Konto → Einstellungen → System* gibt es den Schalter **Plugins
automatisch aktualisieren**. Dann sieht der Server einmal pro Stunde nach.
Er ist absichtlich aus — sonst könnte sich mitten im Stream etwas ändern.

Dieselben Knöpfe liegen zur Sicherheit noch ein zweites Mal unter
`https://deine-domain/rescue` — für den Fall, dass die Einstellungsseite
selbst einmal nicht mehr lädt.

**Manche Updates brauchen doch die Konsole.** Wenn sich am Server selbst
etwas ändert, sagt dir die Oberfläche das und zeigt den passenden Befehl
an. Er sieht so aus:

```bash
cd /opt/twitch-controller && sudo bash install.sh
```

Denselben Befehl kannst du auch sonst jederzeit benutzen — er holt den
neuen Stand und startet alles einmal durch.

> Wer schon länger dabei ist, hat vielleicht noch im alten Standardordner
> `/opt/overlays` installiert. Dann gilt in allen Befehlen hier dieser
> Ordner.

---

## Sicherheitskopie

Drei Dinge solltest du regelmäßig wegsichern — alles liegt im
Installationsordner, standardmäßig `/opt/twitch-controller`:

- die Datei **`.env`** — darin steht der Schlüssel, mit dem deine
  Twitch-Zugangsdaten verschlüsselt sind
- den Ordner **`pgdata`** — darin liegen deine Einstellungen, Benutzer
  und Aktivitäten
- den Ordner **`public/uploads`** — darin liegen hochgeladene Bilder,
  Videos und Sounds, etwa für deine Alerts

Ohne die `.env` ist eine Kopie der Daten wertlos, weil sie sich nicht mehr
entschlüsseln lässt. Am besten sicherst du beides zusammen.

---

## Wenn etwas nicht klappt

**Die Seite lädt nicht.** Zeigt deine Domain wirklich auf den Server? Das
Installationsskript sagt es dir, wenn nicht. Nach einer Änderung am
DNS-Eintrag kann es bis zu einer Stunde dauern, bis sie überall ankommt.

**Twitch sagt „redirect URI does not match".** Dann stimmt die Adresse in
der Twitch-Konsole nicht genau. Sie muss lauten
`https://deine-domain/auth/callback` — mit `https`, ohne Schrägstrich am
Ende, ohne Leerzeichen.

**Die Einrichtung meckert bei Schritt 4.** Twitch ruft deine Adresse
sofort selbst auf, um sie zu prüfen. Das klappt nur, wenn die Seite von
außen über HTTPS erreichbar ist. Öffne deine Adresse einmal von deinem
Handy im Mobilfunknetz — wenn es dort nicht geht, geht es für Twitch auch
nicht.

**Es kommen keine Alerts / keine Aktivitäten.** Schau unter *Konto →
Einstellungen → Kanal* und klicke auf **Abos jetzt abgleichen**. Das ist auch nach jedem
neu aktivierten Plugin nötig.

**Eine Seite in der Verwaltung lädt nicht mehr.** Dafür gibt es den
Notausgang. Rufe ihn direkt auf:

```
https://deine-domain/rescue
```

Diese Seite ist absichtlich fast leer — kein Menü, keine Plugins — und
läuft deshalb auch dann noch, wenn eine andere Seite streikt. Dort kannst
du das System aktualisieren und die Sprache umstellen. Meistens ist damit
alles wieder in Ordnung, ohne dass du auf die Konsole musst.

**`git pull` sagt, lokale Änderungen würden überschrieben — obwohl du
nichts geändert hast.** Sieh nach, was git meint:

```bash
cd /opt/twitch-controller && git diff --stat
```

Steht dort eine lange Liste, aber am Ende `0 insertions(+), 0
deletions(-)`, sind es nur Dateirechte. Das passiert nach einem
`chmod -R`. Setz sie wieder gerade:

```bash
cd /opt/twitch-controller && sudo find . -path ./.git -prune -o -type d -exec chmod 755 {} + && sudo find . -path ./.git -prune -o -type f -exec chmod 644 {} +
```

```bash
cd /opt/twitch-controller && sudo chmod +x install.sh && sudo chmod 600 .env && sudo chown -R 33:33 plugins public/uploads && sudo chmod -R a+rwX plugins public/uploads
```

Danach geht `git pull` durch. **`chmod -R 777` ist keine Lösung**,
sondern ein Risiko: dann darf jeder Benutzer auf dem Server den
Programmcode ändern, den dein Webserver ausführt.

**Irgendwas anderes.** Dieser Befehl zeigt dir, was der Server gerade
macht:

```bash
cd /opt/twitch-controller && sudo docker compose logs -f web
```

Mit `Strg + C` beendest du die Anzeige wieder. Wenn du damit nicht
weiterkommst, kopiere die letzten Zeilen und frag nach — daran ist
meistens direkt zu erkennen, was fehlt.

---

## Für Entwickler

Wie der Kern aufgebaut ist und wie man eigene Plugins schreibt, steht in
[docs/entwicklung.md](docs/entwicklung.md).
