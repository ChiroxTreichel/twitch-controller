# Entwicklung

Technische Unterlagen. Für die Installation als Streamer siehe
[README.md](../README.md).

---

## Aufbau

```
core/        Kern: Login, Benutzer, Aktivitäten, Plugin-Verwaltung, Twitch
plugins/     Funktionserweiterungen, je ein Ordner
public/      DocumentRoot, enthält nur den Front-Controller und Assets
bin/         Hintergrundprozess
docker/      Images und Serverkonfiguration
docs/        diese Unterlagen
```

Der Kern kennt bewusst nur vier Seiten: **Benutzer**, **Aktivitäten**,
**Plugins**, **Einstellungen**. Twitch ist Teil des Kerns, weil ohne
Twitch-Login niemand hineinkommt. Alles andere — Overlay, Alerts, Ziele,
Spenden, Throne — ist Plugin.

Alle Requests laufen über `public/index.php`. Grund: Plugins liegen
außerhalb des DocumentRoots und können keine Dateien darin ablegen, sie
registrieren stattdessen Routen im Router.

### Container

| Service | Aufgabe |
| --- | --- |
| `web` | Apache mit PHP, beantwortet alle Requests |
| `worker` | ruft im Takt den Hook `cron.tick` auf |
| `db` | Postgres, kein Host-Port nach außen |
| `caddy` | TLS und Frontdoor, im Compose-Profil `caddy` |

Der Datenbankdienst heißt `db` und nicht `postgres`, damit er sich auf
einem Server mit weiteren Stacks nicht mit einem vorhandenen Netz-Alias
`postgres` beißt.

### Konfiguration

In der `.env` steht nur, was gebraucht wird, **bevor** die Datenbank
erreichbar ist: `APP_URL`, `APP_KEY`, `DB_*` und die Compose-Schalter.
Alles Fachliche liegt in der Tabelle `settings` und ist über die
Oberfläche änderbar.

Geheimnisse (Twitch-Client-Secret, Webhook-Secret, Tokens) liegen mit
`APP_KEY` verschlüsselt in der Datenbank — siehe `core/Support/Crypto.php`.

---

## Plugins schreiben

Ein Plugin ist ein Ordner unter `plugins/`:

```
plugins/<slug>/
  plugin.json      Manifest
  plugin.php       Einstiegspunkt: registriert Hooks und Routen
  install.php      Tabellen anlegen (idempotent, läuft auch bei Updates)
  uninstall.php    Tabellen abräumen
  views/           eigene Vorlagen        (optional)
  assets/          CSS, JS, Medien        (optional)
  src/             Klassen unter TwitchController\Plugin\<Slug>\  (optional)
```

Das **Beispiel-Plugin** ist ein vollständig kommentiertes, lauffähiges
Plugin und die ausführbare Fassung dieser Dokumentation. Es liegt nicht
in diesem Repository, sondern im Plugin-Repository — genau wie jedes
andere Plugin:

```
github.com/ChiroxTreichel/twitch-controller-plugins
```

Zum Anschauen entweder im Marktplatz unter *Konto → Plugins → Plugins
finden* installieren, oder das Repository auschecken und den Ordner
`example/src/` als Vorlage kopieren.

### Trennung der Repositories

| Repository | Inhalt |
| --- | --- |
| `twitch-controller` | der Kern. `plugins/` ist darin **nicht** verfolgt |
| `twitch-controller-plugins` | die Plugins, ausgeliefert über `plugins.talutah.de` |

Der Grund: ein Plugin bekommt so einen eigenen Lebenszyklus. Es lässt
sich veröffentlichen, ohne den Kern anzufassen, und der Selbst-Update-Pull
des Kerns (`git merge --ff-only`) kann nicht an installierten Plugins
scheitern.

Aufbau eines Plugins im Plugin-Repository — ein Ordner je Slug, darin
`src/` mit dem Quellcode, daneben `plugin.json`, `README.md` (die
Beschreibungsseite im Marktplatz) und das gebaute `<slug>.zip`. Gepackt
wird mit `php bin/pack.php <slug>`; Einzelheiten stehen in der README
dieses Repositories.

### Manifest

```json
{
  "slug": "throne",
  "name": "Throne",
  "version": "1.0.0",
  "description": "Wunschlisten-Spenden als Alert",
  "requires": { "core": ">=1.0.0" },
  "optional": { "alerts": ">=1.0.0" }
}
```

`requires` sind harte Abhängigkeiten — fehlt eine, lässt sich das Plugin
nicht aktivieren, und ein Plugin, von dem andere abhängen, lässt sich nicht
deaktivieren. `optional` sind weiche: das Plugin läuft auch ohne, kann aber
mehr, wenn das andere aktiv ist. Der Schlüssel `core` meint die
Kernversion.

Bedingungen: `*`, `1.2.3`, `>=1.2.3`, `<2.0.0`, `^1.2.3`, `~1.2.3` und
Kombinationen mit Leerzeichen (`>=1.0.0 <2.0.0`).

Der Ordnername muss dem `slug` entsprechen, und `plugin.php` muss
existieren — sonst wird das Plugin beim Einlesen übersprungen und der Grund
protokolliert.

#### Zwei Namen, zwei Orte

`name` im Manifest ist der Name **im Katalog und in der Pluginliste**. Dort
steht die Art vorn, damit man findet, was man sucht: `Chat - Befehle`,
`Alerts - Twitch`, `Tip-Goals - PayPal`. Danach wird auch sortiert
(`Manifest::compareNames()`); der Slug ist der Ordnername und taugt dafür
nicht mehr.

Der Sprachschlüssel `<präfix>.name` ist der Name **im Programm**: Menüpunkt,
Seitenüberschrift, Reiter. Dort ist der kurze gemeint — `Befehle` steht in
der Gruppe `Chat`, und `Chat - Befehle` sagte dasselbe zweimal.

Die beiden dürfen auseinanderlaufen, und sie sollen es. Eine Prüfung in
`audit.py` meldet den Rückfall: ein Menüpunkt, der mit dem Namen seiner
Gruppe anfängt.

### Lebenszyklus

| Aktion | Was passiert |
| --- | --- |
| Installieren | `install.php` mit `$fromVersion = null`, Eintrag in `plugins` |
| Aktivieren | Abhängigkeiten prüfen, `enabled = true`, Hook `plugin.activated` |
| Deaktivieren | prüft, dass kein aktives Plugin hart abhängt |
| Aktualisieren | `install.php` mit der vorher installierten Version |
| Entfernen | `uninstall.php`, dann Einstellungen des Scopes löschen |

`install.php` läuft also mehrfach und muss idempotent sein
(`CREATE TABLE IF NOT EXISTS`, `ADD COLUMN IF NOT EXISTS`). Für gezielte
Schritte zwischen Versionen `$fromVersion` auswerten:

```php
if ($fromVersion !== null && version_compare($fromVersion, '1.1.0', '<')) {
    $db->run('ALTER TABLE throne_ziele ADD COLUMN IF NOT EXISTS farbe TEXT');
}
```

Die Ladereihenfolge ergibt sich aus den Abhängigkeiten (harte wie weiche);
Zyklen werden erkannt und protokolliert. Ein Plugin, das beim Laden eine
Exception wirft, wird übersprungen — die Plugin-Verwaltung bleibt dadurch
immer bedienbar.

### In plugin.php verfügbar

| Variable | Typ |
| --- | --- |
| `$app` | `TwitchController\Core\App` |
| `$plugin` | `TwitchController\Core\Plugin\Manifest` |
| `$hooks` | `TwitchController\Core\Hook\Hooks` |
| `$router` | `TwitchController\Core\Http\Router` |
| `$settings` | `TwitchController\Core\Config\Settings` |
| `$db` | `TwitchController\Core\Database\Db` |

In Vorlagen zusaetzlich: `$e` (Escaping), `$url`, `$asset`, `$app`, `$view`,
`$language`.

Global verfuegbar, ohne `$app` durchzureichen:

```php
translate('nav.users')                        // Text aus der Sprachdatei
permission('Account.Users.Manage')           // darf der Angemeldete das?
```

`permission()` ist die Anzeige-Frage, nicht der Schutz: eine Route
schuetzt ihr `permission` im Router, eine POST-Aktion prueft zusaetzlich
selbst. Wer nur den Knopf ausblendet, hat die Aktion nicht abgesichert.

`plugin.php` soll nur registrieren, nicht arbeiten — sie wird bei jedem
Request geladen.

### Hooks

`dispatch` meldet ein Ereignis, `filter` reicht einen Wert durch alle
Zuhörer und gibt das Ergebnis zurück. Kleinere Priorität läuft früher.

| Hook | Art | Zweck |
| --- | --- | --- |
| `admin.nav` | filter | Menüpunkte anhängen |
| `plugin.settings` | filter | Einstellungsseite in der Plugin-Liste verlinken |
| `permissions.catalog` | filter | eigene Rechte anmelden |
| `core.event.stored` | dispatch | auf ein eingegangenes Event reagieren |
| `core.events.normalize` | filter | eigene Event-Quellen vereinheitlichen |
| `core.events.labels` | filter | Klarnamen für eigene Event-Typen |
| `core.obs.present` | filter | eigene Ereignisse im Feed darstellen (null blendet aus) |
| `core.obs.badges` | filter | eigene Badges samt Standardfarben anmelden |
| `core.obs.filters` | filter | eigene Filterknoten im Feed, auch in vorhandene Zweige |
| `core.chat.message` | dispatch | auf eine Chatnachricht reagieren |
| `core.chat.deleted` | dispatch | eine Chatnachricht wurde entfernt |
| `core.chat.cleared` | dispatch | der Chat wurde geleert |
| `core.chat.keep_hours` | filter | Aufbewahrungsfrist des Chatverlaufs |
| `overlay.slots` | filter | eigenen Platz in der Overlay-Flaeche anmelden (`layer` schlägt Main oder Background vor) |
| `admin.assets` | filter | eigenes CSS und JavaScript in die Verwaltungsseiten |
| `overlay.assets` | filter | eigenes CSS und JavaScript in die Overlay-Flaeche |
| `core.twitch.scope_labels` | filter | Klartext für eigene Twitch-Berechtigungen |
| `core.eventsub.subscriptions` | filter | zusätzliche Twitch-Abos anfordern |
| `core.eventsub.revoked` | dispatch | Twitch hat ein Abo entzogen |
| `core.followers.changed` | dispatch | die Follower-Liste hat sich geändert (Gesamtzahl) – siehe „Follower und Unfollows“ |
| `core.subscribers.changed` | dispatch | die Abo-Liste hat sich geändert (Gesamtzahl, Punkte) – siehe „Abonnenten“ |
| `core.category.changed` | dispatch | die Twitch-Kategorie hat gewechselt (id, name, vorherige id) |
| `core.twitch.broadcaster_scopes` | filter | zusätzliche Twitch-Rechte anfordern |
| `core.twitch.bot_scopes` | filter | Twitch-Rechte für den Chat-Account |
| `core.oauth.callback` | filter | eigenen Login-Flow abschließen |
| `core.landing` | filter | Startseite übernehmen |
| `cron.tick` | dispatch | wiederkehrende Aufgaben |
| `tips.donation` | dispatch | eine Spende ist eingegangen (PayPal, StreamElements, StreamLabs) |
| `tips.providers` | filter | Zahlungsanbieter bei Tip-Goals anmelden (siehe dessen README) |
| `plugin.installed` / `.activated` / `.deactivated` / `.upgraded` / `.uninstalled` | dispatch | Lebenszyklus |
| `plugins.booted` | dispatch | alle Plugins geladen |
| `user.login` / `.created` / `.removed` / `.permissions_changed` | dispatch | Benutzerverwaltung |

`core.event.stored` läuft im Webhook-Request. Twitch erwartet eine schnelle
Antwort, also dort nur notieren und die Arbeit in `cron.tick` erledigen.

### Ein Zuhörer, der abstürzt

Wirft ein Zuhörer eine Exception, wird sie **gemeldet und
übersprungen** — bei `filter()` bleibt der Wert dann unverändert, bei
`dispatch()` laufen die übrigen Zuhörer weiter. Die Meldung nennt Hook,
Plugin und Ursache:

```
Hook "alerts.tabs": Plugin "twitch-alerts" ist gescheitert -
Class "…\Types" not found in …/plugin.php:76
```

Das ist bewusst keine stille Unterdrückung. Ohne diese Isolierung reißt
ein einziges kaputtes Plugin **jede Seite mit, auf der sein Hook
läuft** — und man kommt nicht mehr dorthin, wo man es abschalten
könnte. Der `PluginManager` fängt nur beim *Laden* ab; ein Hook läuft
später, mitten im Request einer beliebigen Seite.

### Klassen eines Plugins

Der Autoloader bildet `TwitchController\Plugin\<Namensraum>\<Klasse>`
auf `plugins/<slug>/src/<Klasse>.php` ab. Ein Slug darf Bindestriche
haben, ein PHP-Namensraum nicht — aus `twitch-alerts` wird also
`TwitchAlerts`. Diese Richtung rechnet der Autoloader zurück und
probiert beide Formen (`twitchalerts`, `twitch-alerts`), weil er nicht
wissen kann, welche gemeint war.

### Bedienelemente des Kerns

Ein Plugin soll für gewöhnliche Bausteine kein eigenes Stylesheet
brauchen — das kann fehlen, und dann sieht die Seite kaputt aus. Im
Kern liegen deshalb:

| Klasse | Zweck |
| --- | --- |
| `.switch` | Kippschalter als Absende-Knopf — wirkt sofort |
| `.switch-field` | Kippschalter als Checkbox — wirkt beim Speichern |
| `.head-row` | Titel links, Bedienelement rechts |
| `.file-field` | Adresse eintippen oder Datei wählen |
| `.case` / `.case-body` | aufklappbarer Block |
| `.tabs` / `.tab` | Reiterleiste |
| `_confirm.php` | Rückfrage als Aufklapp-Kasten (Vorlage) |

Für alles darüber hinaus gibt es `admin.assets`.

### Schnellschalter im Menü

Ein Menüpunkt darf einen Schalter tragen, mit dem sich das Plugin von
**jeder** Seite aus abschalten lässt:

```php
$nav['display'] = [
    'label' => translate('alerts.nav.display'),
    'items' => [[
        'label'      => translate('alerts.name'),
        'href'       => '/display/alerts',
        'permission' => 'Alerts.Global.View',
        'toggle'     => [
            'on'         => Alerts::enabled($app),
            'action'     => '/display/alerts',   // eigene Adresse, POST
            'value'      => 'toggle',            // Wert für "action"
            'permission' => 'Alerts.Global.Toggle',
            'title'      => translate('alerts.toggle_hint'),
        ],
    ]],
];
```

Den CSRF-Wert setzt der Kern. Fehlt das Recht, erscheint kein Schalter
— der Menüpunkt bleibt. Das Ziel muss mit `/` beginnen: der Schalter
steht auf jeder Seite, ein fremdes Ziel wäre ein Formular, das
ungefragt nach draußen schickt.

Die POST-Route sollte danach dorthin zurückführen, wo der Klick kam
(`Referer`, geprüft gegen die eigene Adresse) — sonst wirft der
Schalter einen von der Seite, auf der man gerade war.

### Einstellungen und Daten

Jedes Plugin hat einen eigenen Scope:

```php
$scope = Settings::pluginScope($plugin->slug);   // "plugin:throne"

$app->settings->set('ziel', 250, $scope);
$app->settings->int('ziel', 0, $scope);
$app->settings->setSecret('api_key', $key, $scope);   // verschlüsselt
$app->settings->secret('api_key', '', $scope);
```

Der Scope wird beim Entfernen des Plugins mitgelöscht. Für echte Tabellen
`install.php` benutzen und die Namen mit dem Slug präfixen.

### Routen und Rechte

```php
$router->get('/throne', $handler, [
    'auth'       => true,
    'permission' => 'Throne.Seite.View',
]);
```

Muster kennen `{name}` für ein Segment und `{name*}` für den Rest des
Pfades. Handler-Signatur: `fn(Request $request, array $params): Response`.

**Pfade sind englisch.** `/account/settings`, nicht
`/konto/einstellungen`. Das gilt für Segmente ebenso wie für
Query-Parameter (`?notice=`, `?error=`, `?filter=`, `?range=`, `?page=`,
`?compact=`, `?refresh=`, `?welcome=`) und für den Slug eines
Plugins, weil der im Pfad landet. Ein alter Link mit `?zeitraum=7d`
bleibt gültig — der Parameter greift dann nicht mehr, und es gilt
wieder die Voreinstellung. Sichtbare Texte kommen dagegen aus der
Sprachdatei.

**Rechte-Namen sind englisch.** `Account.Users.Manage`, nicht
`Konto.Benutzer.Manage`. Das ist der einzige Bezeichner, dessen
Umbenennung die Datenbank anfasst: die Namen liegen pro Benutzer als
JSONB-Liste in `users.permissions`, und ein unbekannter Name ist kein
Fehler — er trifft nur nie zu. Ohne Migration hätte nach dem Update
jeder Benutzer außer dem Superadmin still alle Rechte verloren. Die
Migration steht in `core/install.php` und benennt die gespeicherten
Werte mit:

| vorher | jetzt |
| --- | --- |
| `Konto.Aktivitaeten.*` | `Account.Activity.*` |
| `Konto.Benutzer.*` | `Account.Users.*` |
| `Konto.Einstellungen.*` | `Account.Settings.*` |
| `Konto.Overlay.*` / `Konto.Plugins.*` | `Account.Overlay.*` / `Account.Plugins.*` |
| `Overlay.Einstellungen.*` | `Overlay.Settings.*` |
| `Beispiel.Seite.*` | `Example.Page.*` |

Die Reihenfolge der verschachtelten `replace()` ist dort der einzige
Fallstrick: käme `Konto.` vor `Konto.Benutzer.`, entstünde
`Account.Benutzer.Manage` — ein Name, der nirgends existiert, und die
Rechte wären trotz Migration weg.

Rechte folgen dem Schema `Bereich.Funktion.Recht`. Rechte auf `.View`
bekommen neu eingeladene Benutzer automatisch. Superadmin umgeht jede
Prüfung.

Das Schema ist nicht nur Konvention: `Auth::permissionTree()` teilt die
Schlüssel auf und baut daraus die Gliederung der Rechteseite — Bereich
als Kasten, Funktion als Zwischentitel, Rechte nebeneinander. Ein
Plugin meldet seine Rechte weiter flach über `permissions.catalog` an
und bekommt die Gliederung geschenkt, solange es sich an das Schema
hält. Klarnamen der letzten Stufe (`View` → «Anzeigen») liefert
`Auth::rightLabels()`, die der mittleren `Auth::featureLabels()`;
unbekannte Stufen erscheinen unter ihrem Schlüssel. Was dem Schema
gar nicht folgt, landet unter `General` — lieber unsortiert angezeigt
als verschwiegen.

Die Rollenvorlagen (`Auth::rolePresets()`) sind **Regeln**, keine
Listen: `Read-Only` ist alles auf `.View`, `Stream-Helfer` zusätzlich
alles außerhalb von `Account.`, `Editor` alles außer
`Account.Users.*` und `Account.Settings.*`. Eine feste Liste wäre
nach dem ersten installierten Plugin unvollständig — ohne dass es
auffällt.

Statische Plugin-Dateien liegen unter `/plugin/<slug>/assets/<pfad>` und
werden vom Kern ausgeliefert (nur bekannte Dateitypen, kein
Verzeichniswechsel).

### Uebersetzungen

Im Code stehen **englische Schluessel**, nie fertige Texte:

```php
translate('account.users.title')
translate('account.activity.kinds', ['count' => $anzahl])
translate('settings.events.hint', ['url' => $callbackUrl])
```

Vorteil gegenueber Texten als Schluessel: eine Umformulierung im
Deutschen macht nicht alle anderen Sprachen ungueltig.

In Vorlagen immer zusammen mit dem Escaping:

```php
<?= $e(translate('common.save')) ?>
```

Platzhalter sind **benannt** (`%{name}`) und werden als Array
uebergeben. Positionelle (`%s`, `%d`) funktionieren auch, sind aber
schlechter: die Wortstellung ist je Sprache anders, und bei mehreren
Werten muss ein Uebersetzer mitzaehlen.

```json
{ "settings.events.hint": "Twitch schickt Events an %{url}. …" }
```

Steckt im Platzhalter eigenes Markup, wird die Ausgabe bewusst **nicht**
escaped - dann aber nur mit selbst gebauten Werten und mit Kommentar:

```php
<?php // Ohne $e: der Platzhalter ist eigenes Markup. ?>
<?= translate('settings.app.redirect', [
    'url' => '<span class="mono">' . $e($redirectUri) . '</span>',
]) ?>
```

Geladen wird zweistufig: zuerst `de.json` als Grundlage, dann die aktive
Sprache darueber. Fehlt ein Schluessel in der Uebersetzung, erscheint
also der deutsche Text und nicht der nackte Schluessel. Fehlt er auch in
`de.json`, kommt der Schluessel selbst - dann sieht man sofort, wo etwas
nachzutragen ist.

| Ort | Inhalt |
| --- | --- |
| `lang/<code>.json` | Kern |
| `plugins/<slug>/lang/<code>.json` | je Plugin, beim Laden ergaenzt |

Ein Plugin darf Kern-Schluessel mitbenutzen (`common.save`,
`nav.settings`) - die Kerndatei ist beim Laden schon da.

Nicht von Hand pflegen, sondern pruefen lassen:

```bash
php bin/lang.php --all                 # Kern und alle Plugins
php bin/lang.php --plugin throne       # nur ein Plugin
php bin/lang.php --all --fix           # fehlende Schluessel leer anlegen
```

Gemeldet wird, was im Code benutzt wird aber in `de.json` fehlt (das
waere ein sichtbarer Schluessel in der Oberflaeche), was in `de.json`
steht aber nirgends benutzt wird, und wie viel je Uebersetzung noch
offen ist. Der Prueflauf liest die PHP-Tokens, ein `translate()` im
Kommentar zaehlt also nicht mit. Schluessel aus einer Variablen kann er
nicht sehen - im Code deshalb immer ausschreiben.

Die Sprache kommt aus der Einstellung `language`, sonst aus `APP_LANG`,
sonst Deutsch. Umgestellt wird sie unter *Konto > Einstellungen*.


Das `lang`-Attribut gehört ebenfalls dazu. `View::render()` legt
`$language` in jede Vorlage — mit Netz, damit die Fehlerseite auch bei
weggebrochener Datenbank noch rendert:

```php
<html lang="<?= $e($language) ?>">
```

In vier Vorlagen stand dort fest `lang="de"`. Das fällt niemandem auf,
weil die Seite trotzdem richtig aussieht — nur Vorleseprogramme und
Übersetzungshilfen lesen weiter Deutsch.

#### Was der Prüflauf sonst noch findet

Die Schlüsselprüfung beantwortet nur eine Frage: steht jeder benutzte
Schlüssel in der Sprachdatei? Sie kann nicht sehen, was **gar nicht
erst** durch `translate()` geht. Genau dort lagen die letzten Lücken:
eine Beschriftungstabelle aus Substantiven (`'Neues Abo'`, `'Sub Ende'`)
fällt keiner Wortsuche auf, und `<html lang="de">` stand fest in vier
Vorlagen. Ohne `--plugin` läuft darum ein zweiter Abschnitt mit, der
aus drei Richtungen fragt:

| Prüfung | Frage |
| --- | --- |
| Vorlagen | deutscher Text ausserhalb der PHP-Blöcke, also direkt als HTML |
| Anzeigestellen | Zeichenkette in `'label' => …`, `->fail(…)`, `Response::text(…)`, `new RuntimeException(…)` — nach der **Stelle** gefragt, nicht nach der Sprache, damit auch ein englischer Text auffällt |
| Zeichenketten | deutsche Wörter in beliebigen Zeichenketten, für Fälle wie `return 'Alles ist bereits aktuell.';`, die keiner Stelle entsprechen |

Der Vorlagenteil liest die PHP-Tokens und nicht die Zeichen: in
`core/views/_confirm.php` steht ein `?>` mitten in einem Kommentar, und
jeder Regex hält danach den Rest der Datei für HTML.


**Kein deutscher Text im Code.** Auch nicht in Ausnahmen: die landen
über `$e->getMessage()` in der Oberfläche. Die Ausnahmen von der
Ausnahme stehen als Liste in `bin/lang.php` und nicht nur hier:

| Datei | warum |
| --- | --- |
| `Config/Env.php` | liest die `.env`, bevor der Übersetzer gebootet ist |
| `Http/View.php` | fehlende Vorlage ist ein Programmierfehler, kein Benutzertext |
| `Plugin/Manifest.php` | der Aufrufer fängt die Ausnahme und loggt sie |
| `Hook/Hooks.php` | `melde()` baut nur eine Logzeile |
| `I18n/Translator.php` | Sprachnamen stehen in ihrer eigenen Sprache — «Türkçe» zu übersetzen wäre genau falsch, die Liste soll der lesen können, der die Oberfläche noch nicht versteht |
| `bin/*`, `plugins/bin/pack.php` | Kommandozeile, dort läuft kein Übersetzer |

Zwei weitere Gruppen bleiben absichtlich, wie sie sind:

- **Rumpf einer Maschinenantwort.** `Response::text('Not Found', 404)`
  liest kein Mensch: Twitch bekommt es beim Webhook, der Browser beim
  Nachladen einer Plugin-Datei. Sie bleiben bei der Schreibweise aus
  dem HTTP-Standard.
- **Was Twitch selbst so schreibt.** Wer im Stream «Tier 1» sagt, sagt
  es auf Deutsch auch so. Beschreibende Wörter im selben Filterbaum
  («Gesendet», «Empfangen») sind dagegen übersetzt.

Ebenso ausgenommen: Argumente von `$app->log()`. Die gehen ins Log des
Containers, nicht zum Benutzer — und dort ist eine feste Sprache
angenehmer als eine wechselnde.

Ein `translate()` in einem `<script>`-Block wäre ein Laufzeitfehler:
dort gibt es die Funktion nicht. Richtig ist
`<?= json_encode(translate('…')) ?>` — PHP setzt den Text ein,
`json_encode` kümmert sich um die Anführungszeichen.

#### Übersetzen heisst nicht umformulieren

Beim Herausziehen eines festen Textes gehört in `de.json` **genau das
Wort, das vorher im Code stand**. Beim ersten Durchgang hatte ich in
`Obs/Badges.php` aus `'Sub'` ein «Abo» und aus `'Gift erhalten'` ein
«Geschenk erhalten» gemacht — der Feed sah danach anders aus als die
Legacy, und der Vergleichstest fiel zu Recht durch. Der Auftrag ist das
Hardcoding, nicht die Formulierung. Wer die Wortwahl ändern will,
ändert `de.json` — dafür ist sie da.

### Statische Dateien

Immer ueber `$asset()` einbinden, nie ueber `$url()`:

```php
<link rel="stylesheet" href="<?= $e($asset('/plugin/throne/assets/throne.css')) ?>">
```

`$asset()` haengt den Aenderungsstempel der Datei an
(`?v=1788423165`). Damit holt der Browser eine geaenderte Datei sofort
und darf sie ansonsten ein Jahr behalten. Ohne das sehen Nutzer nach
einem Update das alte Aussehen, bis sie von Hand neu laden - und melden
das dann als Fehler.

Es funktioniert fuer `/assets/…` (aus `public/`) und
`/plugin/<slug>/assets/…` (aus dem Plugin-Ordner). Fehlt die Datei,
kommt die Adresse ohne Stempel zurueck - kein Fehler.

### Dateien hochladen

Das Dateifeld (`.file-field`) ist ein Baustein des **Kerns** — Alerts,
Tip-Goals und Throne benutzen alle denselben. Ein Plugin schreibt nur
das Markup:

```html
<div class="file-field">
    <input class="input" type="text" name="video" value="…" placeholder="/uploads/alerts/…">
    <button class="file-field-button" type="button" data-file-trigger="f-1">↑</button>
    <input class="file-field-native" id="f-1" type="file" accept="video/*">
</div>
```

Den Rest macht `layout.php`: die gewählte Datei geht per `fetch()` an
`POST /account/uploads`, landet in `public/uploads/alerts/`, und der
Pfad, der **zurückkommt**, wird ins Textfeld geschrieben. Nicht der
gewünschte Name — `Media::safeName()` baut ihn neu, und `freeName()`
hängt eine Nummer an, wenn es ihn schon gab.

Erlaubt ist, was in `Media::VIDEO` und `Media::AUDIO` steht. Eine
**Erlaubnis**liste, keine Verbotsliste: die Dateien liegen unter
`public/` und werden vom Webserver direkt ausgeliefert, eine `.php`
dort wäre kein Download, sondern ein Programm. Eine Verbotsliste
vergisst immer etwas, und hier hieße „etwas vergessen" fremder Code auf
dem Server.

Die Größe ist auf `Media::MAX_BYTES` begrenzt — derselbe Wert wie
`upload_max_filesize` in `docker/php/uploads.ini`. Größer anzunehmen
wäre eine Lüge: PHP bricht vorher ab, und zwar ohne Datei und ohne
Fehler, `$_FILES` ist dann einfach leer.

Das Recht heißt `Uploads.Media.Manage` und steht **absichtlich nicht**
unter `Account.`: die Rolle *Stream-Helfer* bekommt alles außerhalb von
`Account`, und wer einen Alert einrichten darf, muss auch das Video
dazu hochladen können.

Ohne JavaScript passiert nichts davon — dann bleibt das Textfeld, was
es war: eine Zeile, in die man den Pfad einer Datei schreibt, die schon
auf dem Server liegt.

#### Der zweite Riegel steht im vhost

`docker/apache/000-default.conf` gibt `public/uploads` einen eigenen
Block: PHP ist dort abgeschaltet (`php_admin_flag engine off`), und
`.php`, `.phtml`, `.phar`, `.cgi`, `.pl`, `.py`, `.sh` werden gar nicht
erst ausgeliefert.

Das ist kein Ersatz für die Erlaubnisliste, sondern der zweite Riegel:
er gilt für alles, was dort liegt, **egal wer es hineingeschrieben
hat** — ein Fehler in der ersten Prüfung, ein Plugin, ein Griff auf der
Konsole. Der Unterschied zwischen „eine Datei liegt herum" und „ein
fremdes Programm läuft auf dem Server" ist genau diese Stelle.

Zwei Feinheiten, die beide leicht zu übersehen sind:

- `php_admin_flag` steht in `<IfModule php_module>`. Hieße das Modul
  eines Tages anders, fiele die Zeile lautlos weg und Apache startet
  trotzdem — vertretbar, weil `FilesMatch` ohne jedes Modul greift.
- Der Ausdruck beginnt mit `(?i)`. `FilesMatch` unterscheidet sonst
  Groß und Klein, und `.PHP` käme durch.

Ein `.htaccess` in `uploads/` wäre der naheliegende Weg und greift
**nicht**: der vhost setzt `AllowOverride None`.

Weil die Datei unter `docker/` liegt, setzt eine Änderung daran
`update_needs_shell` — sie kommt erst mit `sudo bash install.sh` an, denn
sie wird ins Image kopiert.

### Formulare ohne Seitenwechsel

`public/assets/admin.js` fängt **jedes POST-Formular** im
Verwaltungsbereich ab: es geht per `fetch()` zum Server, der antwortet
wie immer mit seiner Weiterleitung, und aus der Seite dahinter werden
nur `<main>` und das Menü ausgetauscht.

Für ein Plugin heisst das: **nichts tun**. Kein Controller ändert sich,
kein Formular braucht ein Attribut, es gibt keine zweite Antwortform
neben HTML. Der Server schickt seine Seite; ob sie eingesetzt oder neu
geladen wird, ist seine Sache nicht.

Erhalten bleiben dabei Bildlaufhöhe, Schreibkursor und aufgeklappte
`<details>` — Rückfragen (`details.confirm`) ausgenommen, die sollen
nach der Antwort zu sein.

Ausgenommen sind:

| | |
| --- | --- |
| `data-no-ajax` am `<form>` | nimmt ein einzelnes wieder heraus |
| `method="get"` | eine Suche wechselt die Seite, und das soll sie |
| fremder Server | wird nie abgefangen |
| Weiterleitung auf einen **anderen Pfad** | dann war es ein Seitenwechsel — der Browser geht wirklich dorthin |

Schlägt der Aufruf fehl, schickt das Skript **nicht** von sich aus noch
einmal ab: ob der Server den ersten Versuch schon verarbeitet hat, ist
von aussen nicht zu sehen, und ein zweiter legte im Zweifel denselben
Eintrag ein zweites Mal an. Stattdessen bekommt das Formular
`data-no-ajax`, und der nächste Klick geht den normalen Weg — die
Entscheidung trifft der Benutzer.

#### `overlay:swapped`

Nach jedem Tausch löst das Skript auf `document` das Ereignis
`overlay:swapped` aus. Wer seine Zuhörer an **Elemente** hängt, muss
sich dort wieder einhängen — seine Elemente sind ausgetauscht:

```js
document.addEventListener('overlay:swapped', start);
```

Wer am **Dokument** hängt, darf das **nicht**. Das Dokument bleibt, und
ein zweiter Zuhörer täte jeden Klick doppelt: ein „Neue Nachricht"
hinge zwei Zeilen an, nach dem nächsten Speichern drei. Der Fehler ist
im Browser nicht zu sehen und steht im Code an zwei weit entfernten
Stellen — darum meldet ihn `audit.py`.

Am einfachsten ist die Frage: *hängt mein `start()` etwas an
`document`?* Wenn ja, nichts tun. Wenn nein, die Zeile oben.

Der öffentliche Bereich ist nicht dabei: Spendenseite, Login und das
Dock (`/obs`) haben ihren eigenen Rahmen und laden das Skript nicht.

### Eigene Vorlagen

```php
$app->view->from($plugin->directory . '/views')->render('seite', [
    'title'  => 'Throne',
    'active' => 'throne',
]);
```

In der Vorlage stehen `$e` (Escaping), `$url`, `$app` und die übergebenen
Daten bereit. Ohne dritten Parameter wird das Layout des Kerns benutzt.

---

## Einstellungen

Drei Reiter, weil die Bereiche ganz verschiedene Lebensdauern haben:

| Reiter | Adresse | Inhalt |
| --- | --- | --- |
| **System** | `/account/settings` | Fassung und Update, Zeitzone, Sprache, Reihenfolge im Menü |
| **Kanal** | `/account/settings/channel` | verbundener Kanal, Twitch-Rechte, Event-Abos |
| **Secrets** | `/account/settings/secrets` | Client-ID, Client-Secret, Webhook-Secret |

Eine POST-Route für alle drei: die Aktionen unterscheiden sich im Feld
`action`, nicht in der Adresse. Die Daten holt `settingsData()` einmal
für alle Reiter — sie sind eine Aufteilung der *Anzeige*, nicht drei
verschiedene Seiten. Wer hier trennt, hat dreimal dieselbe Abfrage und
beim nächsten Feld drei Stellen zu pflegen.

### Reihenfolge im Menü

Unter *System*, mit Auf-und-ab-Knöpfen — kein Ziehen: das geht ohne
JavaScript, ist mit der Tastatur bedienbar und auf einem Telefon
zuverlässiger.

Gespeichert wird in `nav_order` als Liste von Bereichs-Schlüsseln.
Verschoben wird auf der Liste der Bereiche, die es **gerade** gibt —
sonst wandert ein Bereich an einem Schlüssel vorbei, der zu einem
entfernten Plugin gehört, und scheinbar passiert nichts. Schlüssel
entfernter Plugins bleiben hinten stehen: wird das Plugin neu
installiert, landet es wieder an seinem Platz.

Ein Bereich, der nicht in der Liste steht, sortiert sich nach seinem
`order` aus dem Plugin und landet hinten. Ein neues Plugin stört die
eingestellte Reihenfolge damit nicht.

**Konto steht immer ganz unten** (`Nav::ACCOUNT`), und seine Punkte
haben die feste Reihenfolge des Kerns. Es taucht in der Karte gar nicht
erst auf: dort liegt die Verwaltung des Systems selbst, und die soll man
immer an derselben Stelle finden — auch nach dem zehnten Plugin. Ein
`konto` in `nav_order` oder ein `order` aus einem Plugin ändert daran
nichts. Weil die Startseite nach dem Login der erste Punkt des ersten
Bereichs ist, landet man dort ohne Plugins in *Konto*, mit Plugins im
ersten Bereich darüber.

#### Die Punkte in einem Bereich

Sie stehen in derselben Karte, eingerückt unter ihrem Bereich — aber
nur, wo es mindestens zwei gibt. Gespeichert wird in `nav_item_order`,
je Bereich eine Liste von Punkt-Schlüsseln (`key` am Menüpunkt, sonst
der Pfad ohne Schrägstriche: `stream/info`).

Ohne diese Liste entschiede die **Ladereihenfolge**, und die geht nach
dem Slug. Ein neues Plugin `mod-chat` stünde in *Stream* über
`streaminfo`, nur weil m vor s kommt — der Punkt, für den man den
Bereich aufklappt, rutschte nach unten, ohne dass jemand etwas getan
hat.

Deshalb merkt sich `Nav::build()` jeden Punkt, wenn er **zum ersten
Mal** auftaucht, und hängt ihn hinten an seinen Bereich. Ein neues
Plugin landet also unten, und was schon da war, bleibt, wo es war —
ohne dass jemand etwas einstellen muss. Geschrieben wird nur, wenn ein
neuer Punkt dazukommt, nicht bei jedem Aufruf.

Zwei Einzelheiten, die man leicht falsch macht:

- Gemerkt wird am **ungefilterten** Menü, vor dem Ausblenden nach
  Rechten. Sonst legte der Erste, der einen Punkt nicht sehen darf,
  ohne ihn dessen Platz fest.
- Verschoben wird mit dem nächsten **sichtbaren** Nachbarn. Punkte,
  die gerade fehlen, behalten ihre Stelle in der Liste — sonst wandert
  der Punkt an ihnen vorbei, und scheinbar passiert nichts.

**Ein Plugin bekommt kein Feld für seinen Platz**, auch kein `order`
am Menüpunkt. Es weiß nicht, was sonst noch im Bereich steht, und wenn
jedes nach oben will, steht keines oben. Dieselbe Überlegung wie bei
der Reihenfolge im Overlay.

---

## Overlay

Die Fläche, die in OBS läuft — eine Kernfähigkeit, kein Plugin. Zwei
Seiten, wie beim Aktivitäten-Feed:

| Adresse | Zweck |
| --- | --- |
| `/overlay` | die Fläche selbst, als Browserquelle in OBS |
| `/overlay/stream` | die Leitung dorthin (Server-Sent Events) |
| `/account/overlay` | Größe, Verbindungsanzeige, Liste der Plätze |

**Größe, Stelle und Reihenfolge ändern sich ohne Neuladen.** Die
Leitung prüft alle zwei Sekunden, ob sich das Layout geändert hat
(`Bus::layoutFingerprint()`), und schickt bei Bedarf `{"layout": …}` auf
dem Kanal `__overlay`. Die Fläche setzt die Werte an den vorhandenen
Kästen, statt neu zu laden — ein Alert, der gerade läuft, soll nicht
abbrechen, und in OBS von Hand zu aktualisieren ist mitten im Stream
das Letzte, was man tun will.

Ein vorhandener Kasten wird dabei **nie** neu gebaut: Plugins halten
eine Referenz darauf. Ein neuer Kasten entsteht, sein Inhalt aber
nicht — dafür fehlen Stylesheet und Skript, die kommen mit dem
Neuladen, das die Aufbaunummer ohnehin auslöst.

Die Leitung ruft dafür `settings->flush()`: sie läuft knapp eine
Minute, und ohne das sähe sie bis zum Schluss ihre eigene Startlage.

Gefragt wird zuerst `Settings::stamp()` — `max(updated_at)` über die
Einstellungen, **eine** Abfrage. Solange die steht, kann sich am Layout
nichts geändert haben. Das Layout selbst zusammenzubauen wären vier
(Kern, Alerts, Ziele, Musik), alle zwei Sekunden und je offener
Browserquelle, für eine Antwort, die fast immer „nichts Neues" lautet.

Ein Vergleich zur Einordnung: die Leitung fragt die Nachrichtentabelle
ohnehin **viermal pro Sekunde** ab. Der Layout-Blick kostet daneben
eine halbe Abfrage pro Sekunde.

**Die Reihenfolge gehört nicht dem Plugin.** Ein `z` im Haken wird
übergangen; sie steht in der Einstellung `overlay_order` (Liste von
Platz-Kennungen, vorne zuerst) und wird unter *Konto → Overlay* mit
Pfeilen getauscht. Ein Plugin weiß nicht, was sonst noch im Overlay
liegt — es kann also gar nicht entscheiden, ob es vor oder hinter etwas
gehört. Das weiß nur, wer beides sieht.

`Bus::slots()` rechnet daraus das `z`: der erste Platz bekommt die
höchste Zahl, in Zehnerschritten. Ein Platz, der noch nicht in der
Liste steht, kommt nach **vorne** — ein frisch eingerichtetes Plugin
soll man sehen; läge es hinten, suchte man den Fehler beim Plugin,
obwohl es nur verdeckt ist.

Das Overlay zeigt **nichts** von sich aus. Es stellt Plätze bereit, in
die Plugins zeichnen, und die Leitung, über die Nachrichten dorthin
kommen. Einen Platz namens `system` bringt der Kern mit — darin
erscheint *Test senden*, damit die Fläche auch ohne ein einziges Plugin
prüfbar ist.

### Zwei Flächen: Main und Background

Seit 2.17 gibt es zwei Flächen mit denselben Fähigkeiten:

| Adresse | Ebene | in OBS |
| --- | --- | --- |
| `/overlay` | `main` | über dem Avatar |
| `/overlay/background` | `background` | unter dem Avatar |

Ein Plugin schlägt die Ebene seines Platzes vor:

```php
$slots['blur-chats'] = [
    'label'    => translate('blur_chats.name'),
    'position' => 'fill',
    'layer'    => 'background',   // ohne Angabe: main
];
```

Das letzte Wort hat, wer beide Flächen sieht: unter *Konto → Overlay* lässt
sich jeder Platz umlegen (Einstellung `overlay_layers`, Platz → Ebene).
`Bus::slots()` liefert die Ebene als `layer`. Die Reihenfolge bleibt die eine
Liste `overlay_order`; die Pfeile tauschen nur mit dem Nachbarn derselben
Ebene.

Ein Umlegen ruft `Bus::invalidate()` auf, denn der Kasten muss auf der einen
Seite entstehen und auf der anderen verschwinden, samt Stylesheet und
Skript. Damit laden beide Quellen neu.

Die Leitung bekommt `?layer=` und `?view=` der Seite mit und schickt beim
Umstellen nur das Layout **dieser** Plätze (`OverlayController::pageLayout()`).
Vor 2.17 bekam jede Seite das ganze Layout und legte für jeden fremden Platz
einen leeren Kasten an, auch eine `?view=`-Quelle.

`?view=` wählt weiterhin über **beide** Ebenen. Eingetragene Quellen zeigen
also nach dem Update dasselbe wie vorher.

### Eine Quelle je Platz: `?view=`

`/overlay?view=goals` zeigt **nur** diesen Platz. Aus dem alten System
übernommen, dort hiess der Parameter ebenso (`only` gilt als Zweitname
mit). Der Sinn ist eine eigene Browserquelle je Platz: die Ziele sollen
unten links liegen und in jeder Szene sichtbar sein, die Alerts oben und
nur in einer — mit einer Fläche, die alles bringt, geht das nicht.

Mehrere durch Komma: `?view=goals,alerts`. Die Einzahl gilt mit
(`?view=alert`), weil sie im alten System galt. Ohne Angabe oder mit
`?view=all` kommt alles.

Die nicht gewählten Plätze werden **gar nicht erst gerendert**, nicht nur
versteckt. Das alte System hat sie mit `is-hidden` weggeblendet — ein
`<video>` in einem unsichtbaren Kasten spielt seinen Ton aber weiter, und
bei zwei Quellen hörte man den Alert doppelt.

Die Leitung wird dabei **nicht** gefiltert: jede Quelle bekommt alle
Nachrichten, und `Overlay.slot()` gibt für einen Platz, den es auf dieser
Seite nicht gibt, `null` zurück. Jedes Overlay-Skript prüft das ohnehin,
bevor es zeichnet — eine zweite Filterung auf dem Server wäre eine
zweite Wahrheit, die mit der ersten auseinanderlaufen kann.

Ein Name, den es nicht gibt, wird übergangen. Bleibt am Ende **gar
nichts** übrig, kommt wieder alles: eine leere Fläche sieht in OBS aus
wie ein Ausfall, und man sucht den Fehler an der falschen Stelle.

### Warum SSE und nicht WebSocket

Server-Sent Events sind gewöhnliches HTTP. Damit laufen sie durch jeden
Reverse Proxy ohne eigene Einstellung, brauchen keinen zweiten Port und
keinen Dauerprozess. Den Wiederaufbau der Verbindung macht der Browser
selbst, und über `Last-Event-ID` holt er dabei das Verpasste nach.

Die Antwort begrenzt sich auf 50 Sekunden und endet dann von selbst —
jede offene Antwort belegt so lange einen PHP-Prozess. Der Browser
verbindet danach neu; verloren geht nichts, weil die Nachricht in der
Tabelle steht.

### Der Weg einer Nachricht

Ein Twitch-Event kommt in einem Webhook-Request an, die Browserquelle
hängt an einem anderen — und PHP hat zwischen zwei Requests kein
gemeinsames Gedächtnis. Dazwischen liegt deshalb die Tabelle
`overlay_messages`:

```
Webhook-Request          Tabelle                offene SSE-Antwort
  Bus::send(…)   ──▶  overlay_messages  ──▶  Bus::since($letzte)  ──▶  Browser
```

`Bus` räumt Zeilen weg, die älter als eine Viertelstunde sind. Lang
genug, dass eine Browserquelle einen Neustart von OBS übersteht — und
lange genug, um nachzusehen, ob ein Alert überhaupt abgeschickt wurde.

Postgres könnte das mit `LISTEN`/`NOTIFY` ohne Nachfragen erledigen. Es
bräuchte aber eine zweite, dauerhaft offene Verbindung, und eine
verpasste Benachrichtigung ist unwiederbringlich.

### Ein Plugin einhängen

Drei Schritte: Platz anmelden, Dateien anmelden, Nachrichten schicken.

```php
// 1. Platz anmelden
$hooks->on('overlay.slots', static function (array $slots): array {
    $slots['alerts'] = [
        'label'    => translate('alerts.name'),
        'position' => 'center',   // siehe Bus::positions()
        'width'    => '900px',    // leer = Vorgabe aus dem CSS
    ];

    return $slots;
});

// 2. Eigenes CSS und JavaScript anmelden
$hooks->on('overlay.assets', static function (array $assets) use ($app): array {
    $assets['css'][] = $app->asset('/plugin/alerts/assets/alerts.css');
    $assets['js'][]  = $app->asset('/plugin/alerts/assets/alerts.js');

    return $assets;
});

// 3. Nachricht schicken, z.B. aus core.event.stored
$hooks->on('core.event.stored', static function (array $event) use ($app): void {
    if (($event['event_type'] ?? '') !== 'twitch.channel.follow') {
        return;
    }

    (new \TwitchController\Core\Overlay\Bus($app))->send('alerts', [
        'kind' => 'follow',
        'name' => (string) ($event['actor_name'] ?? '?'),
    ]);
});
```

Nur eigene Adressen werden eingebunden (`App::ownUrl()`) — ein Plugin
soll nicht ungefragt Code von einem fremden Server in eine Seite holen,
die unbeaufsichtigt im Stream läuft. Erlaubt sind beide Formen:

```
/plugin/alerts/assets/alerts.js
https://meine-domain/plugin/alerts/assets/alerts.js?v=123
```

Die zweite ist wichtig: `$app->asset()` gibt eine **vollständige**
Adresse zurück. Die Prüfung war einmal „beginnt mit `/`" — damit wurde
jedes Plugin-Stylesheet und -JavaScript stillschweigend verworfen, und
es gab keine Fehlermeldung, an der man das gesehen hätte. Wer hier
etwas ändert: `ownUrl()` benutzen, nicht selbst prüfen.

### Im Browser

`public/assets/overlay.js` skaliert die Bühne, hält die Verbindung und
verteilt die Nachrichten. Plugins benutzen davon vier Dinge:

```js
Overlay.slot('alerts')          // der Kasten des Platzes, oder null
Overlay.size()                  // { width, height } der Bühne
Overlay.on('goals', fn)         // jede Nachricht sofort
Overlay.queue('alerts', fn)     // eine nach der anderen
```

`queue` ist für alles, was nicht gleichzeitig laufen darf — ein Alert
mit Video und Ton. Der Handler bekommt `(daten, fertig)` und die
nächste Nachricht wartet, bis er `fertig()` aufruft:

```js
Overlay.queue('alerts', function (daten, fertig) {
    var video = document.createElement('video');
    video.src = daten.video;
    video.onended = fertig;
    Overlay.slot('alerts').appendChild(video);
    video.play();
});
```

Ein Fehler in einem Hörer wird protokolliert und weggesteckt — sonst
stünde das ganze Overlay still, weil eines von fünf Plugins sich
verschluckt hat.

### Die Bühne rechnet in festen Pixeln

Die Bühne ist so groß wie eingestellt (Vorgabe 1920×1080) — und wird
**weder skaliert noch zentriert**. Ein Pixel in den Einstellungen ist
ein Pixel in der Browserquelle, von **oben links** gezählt. Plugins
rechnen in festen Pixeln, und was sie rechnen, kommt genau so an.

Dafür muss die Browserquelle in OBS dieselbe Größe haben wie die
eingestellte Bühne. Kleiner heißt: der Rest ist abgeschnitten. Größer
heißt: unten und rechts bleibt leer. Skalieren lässt sich die Quelle in
der Szene — dort gehört es auch hin.

Früher wurde auf das Fenster gerechnet und der Rest mittig verteilt.
Gut gemeint, aber danach war keine Zahl aus den Einstellungen mehr das,
was in OBS ankam: 40 Pixel Abstand sind bei Faktor 0,9 eben 36, und die
60 Pixel Rand oben verschoben alles noch einmal.

### Anmeldung

`/overlay` und `/obs` verlangen eine Anmeldung. Weil OBS das Cookie
einer Browserquelle immer wieder verliert, geht es auch ohne: die
Adressen auf den Einstellungsseiten tragen `?token=…`, einen persönlichen
Schlüssel des Benutzers (`Auth::obsToken()`).

- Der Token ist aus `users.obs_key` und `APP_KEY` abgeleitet; in der
  Datenbank steht er nicht. „Neuen Schlüssel erzeugen" setzt `obs_key`
  neu und macht alle alten Adressen ungültig.
- Er zählt nur auf Routen, deren Recht in `Auth::TOKEN_PERMISSIONS`
  steht (`Account.Overlay.View`, `Account.Activity.View`), und nie unter
  `/account` — siehe den Wächter in `public/index.php`. Ein Cookie geht
  immer vor.
- Über den Token gibt `can()` nur diese Rechte und alle auf `.Test`
  (für den Wiederholen-Knopf im Feed), und nie mehr, als der Benutzer hat.
- Eine per Token geladene Seite muss ihn an alles weiterreichen, was sie
  nachlädt: `$app->auth->carryToken($url)`. Das Overlay tut es für die
  Leitung und alle Dateien aus `overlay.assets`. Ein Plugin, das aus dem
  Overlay heraus eine eigene Route abfragt, gibt ihr das Recht
  `Account.Overlay.View` und hängt den Token selbst an.

---

## Chat

Eine Kernfähigkeit, keine Seite. Der Kern kann mitlesen, schreiben und
löschen; angezeigt wird der Chat hier nirgends — das gehört einem
Plugin.

### Kein IRC mehr

Der Vorgänger hing an einer dauerhaft offenen IRC-Verbindung, und dafür
mussten Benutzername und Token in einer Datei stehen. Beides ist weg:

| | über IRC | jetzt |
| --- | --- | --- |
| mitlesen | offene Verbindung, `PRIVMSG` empfangen | EventSub `channel.chat.message` per Webhook |
| schreiben | `PRIVMSG` senden | `POST helix/chat/messages` |
| löschen | `/delete` als Chatbefehl | `DELETE helix/moderation/chat` |

Kein Daemon, keine Verbindung, die abreißen kann, und kein Passwort
irgendwo. Chat kommt auf derselben Adresse an wie Follows und Subs.

### Eigene Tabelle, nicht `events`

Chat ist um Größenordnungen mehr als alles andere. Ein lebhafter Stream
schreibt tausende Zeilen pro Stunde — in `events` wären sie Lärm im
Aktivitäten-Feed, und die Tabelle, die den Verlauf des Kanals hält,
würde ohne Grenze wachsen. `chat_messages` hat darum eine eigene
Aufbewahrungsfrist (Voreinstellung ein Tag, anhebbar über
`core.chat.keep_hours`) und wird von sich aus wieder leer.

`Twitch\WebhookController` fragt vor dem Speichern, ob der Abo-Typ in
`Chat::TYPES` steht, und führt ihn dann am Event-Speicher vorbei.

### Die eigene Antwort kommt zurück

Unter IRC bekam man die eigenen Zeilen **nicht** zurück. EventSub
liefert sie aus. Antwortet ein Plugin auf einen Befehl, kommt seine
Antwort also als neue Chatnachricht wieder herein — und fängt sie mit
`!` an, läuft das im Kreis, bis Twitch bremst.

Naheliegend wäre, Nachrichten des eigenen Kontos zu verwerfen. **Das
ist falsch, und zwar auf eine Weise, die sofort auffällt:** ohne
Bot-Konto ist das eigene Konto der Kanalinhaber. Der könnte dann keinen
einzigen Befehl mehr auslösen — und genau er testet es zuerst. Genau
dieser Fehler war beim ersten Anlauf drin, und er war lautlos.

`Chat::send()` legt die gesendete Nachricht deshalb **sofort** in
`chat_messages` ab. Kommt sie über den Webhook wieder herein, greift
`ON CONFLICT DO NOTHING`, `store()` lässt sie liegen und der Hook
feuert nicht. Was ein Mensch von demselben Konto tippt, hat eine andere
`message_id` und löst normal aus. Eine zusätzliche Abfrage kostet das
nicht: die Zeile wäre ohnehin geschrieben worden.

### Doppelte Zustellung

Twitch schickt eine Nachricht **erneut**, wenn unsere Antwort nicht
ankam oder kein 2xx war. `chat_messages.message_id` ist deshalb
eindeutig, und das Einfügen endet auf `ON CONFLICT DO NOTHING`. Bleibt
das `RETURNING` leer, gab es die Zeile schon — dann feuert auch der
Hook nicht, sonst würde aus einem `!würfel` zweimal gewürfelt.

### Benutzung

```php
use TwitchController\Core\Chat\Chat;

$app->chat->send('Moin!');
$app->chat->send('Klar!', $messageId);      // als Antwort
$app->chat->delete($messageId);

$hooks->on('core.chat.message', static function (array $message): void {
    if (str_starts_with($message['text'], '!würfel')) { … }
});
```

`send()` und `delete()` geben `['ok' => bool, 'error' => string]`
zurück und werfen nicht: ein misslungener Chatbeitrag ist ein normaler
Ausgang, kein Programmfehler.

### Wer schreibt

Ist ein Bot-Konto verbunden, schreibt der Bot — sonst der Kanalinhaber
selbst. Ein eigenes Konto ist also möglich, aber nichts, was man erst
einrichten muss. Dieselbe Regel gilt für die Bedingung der Chat-Abos:
`user_id` ist das Konto, dessen Chatfenster mitgelesen wird.

Gelöscht wird immer mit dem Token des Kanalinhabers. Er ist in seinem
eigenen Kanal immer Moderator, ein Bot-Konto dagegen nur, wenn man es
dazu gemacht hat.

### Zwei Grenzen von Twitch beim Löschen

- Die Nachricht darf **nicht älter als sechs Stunden** sein.
- Die **eigenen Nachrichten des Kanalinhabers** lassen sich nicht
  löschen.

Beides kommt als knappe Ablehnung zurück; `Chat::explain()` macht daraus
einen Satz, mit dem man etwas anfangen kann. Ohne das sucht man den
Fehler bei sich.

### Leeren schreibt die Vergangenheit nicht um

`channel.chat.clear` heißt: die Zuschauer sehen den Verlauf nicht mehr.
Es heißt nicht, dass die Nachrichten nie geschrieben wurden. Würden
dabei alle Zeilen als gelöscht vermerkt, wäre eine Nachricht von vor
zwanzig Stunden hinterher als entfernt ausgewiesen — und das Protokoll,
um dessen willen man hinsieht, wäre weg. Ein Moderator kann Aufräumen
nicht zum Vergessen machen. Der Hook sagt einer offenen Ansicht nur,
dass dort ein Trennstrich hingehört.

### Offen: Shared Chat

Nimmt der Kanal an einem gemeinsamen Chat teil, liefert
`channel.chat.message` auch Nachrichten aus den anderen Kanälen — mit
`source_broadcaster_user_id` und `is_source_only` in der Nutzlast. Der
Kern speichert sie derzeit wie eigene und hält die beiden Felder nicht.

Bewusst so gelassen: eine Nachricht wegzuwerfen, weil ein Feld gesetzt
ist, dessen genaue Bedeutung man nicht geprüft hat, verliert im
Zweifelsfall echte Zeilen — und ein Überwachungsprotokoll mit Löchern
ist schlimmer als eines mit zu viel darin. Wer gemeinsamen Chat
benutzt, ergänzt die zwei Spalten und entscheidet dann im Plugin, was
angezeigt wird.

### Berechtigungen

`chat:read` und `chat:edit` gehörten zum IRC-Weg und sind hier nutzlos.
Sie stehen darum nicht mehr im Katalog, damit niemand sie anfordert und
sich wundert, warum der Chat leer bleibt. Gebraucht werden:

| Scope | an welchem Konto |
| --- | --- |
| `user:read:chat`, `user:write:chat`, `user:bot` | dem mitlesenden und schreibenden (Bot oder Kanalinhaber) |
| `channel:bot` | dem Kanal — erlaubt ein Chat-Konto darin |
| `moderator:manage:chat_messages` | dem Kanalinhaber — zum Löschen |

Weil das Abo mit einem App-Token angelegt wird, verlangt Twitch
`user:bot` **und** `channel:bot`; mit einem reinen Benutzer-Token wäre
`user:read:chat` allein genug. Der Kanal fordert alle fünf an, damit es
auch ohne Bot-Konto funktioniert.

**Nach dem Update muss der Kanal einmal neu verbunden werden.** Ohne
die neuen Freigaben lehnt Twitch die Chat-Abos ab — sichtbar unter
*Konto → Einstellungen → Kanal*.

---

## Aktivitaeten-Feed

Zwei Seiten:

| Adresse | Zweck |
| --- | --- |
| `/account/activities` | Einstellungen: Badge-Farben |
| `/obs` | der Feed selbst, gedacht als Browser-Dock in OBS |

Der Feed ist angemeldet-only (`Account.Activity.View`). Das ist kein
Widerspruch zur Nutzung in OBS: ein **eigenes Browser-Dock** teilt die
Cookies mit dem Browser, eine Browserquelle nicht. Als Quelle im Stream
ist der Feed auch nicht gedacht.

Beteiligte Klassen:

| Klasse | Aufgabe |
| --- | --- |
| `core/Obs/Presenter.php` | Event-Zeile -> Badge, Name, Nachricht, Filterschluessel |
| `core/Obs/Badges.php` | Badge-Katalog und Farben |
| `core/Obs/Filters.php` | Filtergruppen und Zeitraeume |
| `core/Obs/Payload.php` | Lesehilfen fuer den Event-Payload (Stufe, Prime, anonym) |
| `core/Obs/FeedController.php` | die Seite und das Nachladen |

Gefiltert wird **nach** dem Aufbereiten, weil sich der Filterschluessel
erst aus dem Payload ergibt (eine Abostufe steht nicht als Spalte in der
Datenbank). Bei aktiver Auswahl liest der Controller deshalb ein
groesseres Fenster und schneidet danach zu.

Nachgeladen wird ueber `/obs/updates?since_id=…`, das nur die neuen
Ereignisse als JSON zurueckgibt; die Seite haengt sie oben an.

Ein Plugin mit eigener Ereignisart braucht drei Hooks:

```php
// 1. Wie es im Feed aussieht
$hooks->on('core.obs.present', function (?array $view, array $row, array $payload) {
    if (($row['event_type'] ?? '') !== 'paypal.send_money') {
        return $view;                    // nicht meins - unveraendert weiter
    }
    return [
        'badge'  => 'EUR ' . number_format((float) $row['amount'], 2, ',', '.'),
        'style'  => 'paypal',            // Schluessel aus core.obs.badges
        'title'  => $row['actor_name'] ?? 'Anonym',
        'filter' => 'paypal.named',      // Schluessel aus core.obs.filters
    ];
});

// 2. Welche Farbe das Badge hat
$hooks->on('core.obs.badges', function (array $badges) {
    $badges['paypal'] = ['label' => 'PayPal', 'bg' => '#0070ba', 'text' => '#ffffff'];
    return $badges;
});

// 3. Wo es im Filter auftaucht
$hooks->on('core.obs.filters', function (array $nodes) {
    $nodes[] = ['key' => 'paypal', 'label' => 'PayPal', 'order' => 35];
    $nodes[] = ['key' => 'paypal.named',     'label' => 'Mit Twitch-Name', 'parent' => 'paypal'];
    $nodes[] = ['key' => 'paypal.anonymous', 'label' => 'Anonym',          'parent' => 'paypal'];
    return $nodes;
});
```

### Der Filterbaum

Knoten werden **flach** angemeldet, mit Verweis auf den Elternknoten. Der
Kern baut daraus den Baum. Damit kann ein Plugin auch in einen
vorhandenen Zweig einhaengen und nicht nur oben etwas anfuegen - das
Follow-Plugin haengt seine Unfollows unter `follows`, ohne dass der Kern
davon wissen muss:

```php
$nodes[] = ['key' => 'follows.unfollow', 'label' => 'Unfollow',
            'parent' => 'follows', 'order' => 20];
```

Ob ein Knoten **Blatt** ist, ergibt sich daraus, ob ihn jemand als
Elternknoten nennt. Ein Plugin kann so aus `bits` nachtraeglich eine
Gruppe machen. Nur Blaetter kommen in die Adresse; Elternknoten sind
Bedienhilfe und schalten beim Anklicken alle Blaetter darunter.

Zwei Zustaende, die man nicht verwechseln darf:

| Adresse | Bedeutung |
| --- | --- |
| `/obs` | kein Filter - alles zeigen |
| `/obs?filter=bits,raids` | nur diese Blaetter |
| `/obs?filter=` | alles abgewaehlt - nichts zeigen |

Deshalb prueft `Filters::selected()` mit `array_key_exists` und nicht auf
"leer". Ist alles angehakt, laesst die Oberflaeche den Parameter weg -
dann bleibt ein gespeicherter Link auch gueltig, wenn spaeter neue
Ereignisarten dazukommen.

Ein Elternknoten in der Adresse wird zu seinen Blaettern aufgeloest,
`?filter=subs` funktioniert also von Hand geschrieben.

Die Schluessel sind bewusst dieselben wie im alten `obs.php`
(`subs.tiered.tier1`, `system.stream`, ...), damit gespeicherte
Feed-Links weiter funktionieren.

`core.obs.present` darf `null` zurueckgeben - dann erscheint das
Ereignis nicht im Feed. So blendet man Zwischenmeldungen aus, etwa den
Fortschritt eines Hype-Trains.

### Zeitzone

Zeitstempel aus Postgres kommen mit Offset, und `format()` uebernimmt
diesen Offset - `date_default_timezone_set()` allein bringt also nichts.
Deshalb laufen alle Anzeigen ueber `core/Support/Dates.php`, das
ausdruecklich in die eingestellte Zone umrechnet. Wer neue Datumsanzeigen
baut, nimmt bitte diese Klasse und nicht `substr()` auf den Rohwert.

---

## Marktplatz

*Konto → Plugins* hat zwei Reiter: **Installierte Plugins** und **Plugins
finden**. Der zweite holt einen Katalog von `plugins.talutah.de`
(einstellbar über `registry_url`), sucht darin und zeigt eine eigene
Detailseite - kein iframe, die Daten werden bei uns gerendert.

Beteiligte Klassen:

| Klasse | Aufgabe |
| --- | --- |
| `core/Registry/Client.php` | Katalog holen, zwischenspeichern, durchsuchen |
| `core/Registry/Installer.php` | Paket herunterladen, prüfen, entpacken, einsetzen |
| `core/Admin/PluginsController.php` | die beiden Reiter und die Detailseite |
| `core/Support/Markdown.php` | Beschreibungstexte, escapt vor dem Umwandeln |

Der Katalog wird bei **jedem** Aufruf des Reiters live geholt, und
gesucht wird auf dem Katalogserver (`?search=`) - er kennt seinen
Bestand. Zwischengespeichert wird nur die letzte vollständige Antwort in
der Einstellung `registry_cache`, als Rückfall für die Liste der
installierten Plugins: die wird bei jedem Seitenaufruf gebraucht und darf
nicht auf einen fremden Server warten. Ein Suchergebnis landet dort
bewusst nicht - es ist ausschnittsweise.

Beim Installieren prüft `Installer` in dieser Reihenfolge: gleicher Host
wie der Katalog, Größenbegrenzungen, `sha256`, optionale Signatur, Pfade
im Archiv, Vorhandensein von `plugin.json` und `plugin.php`, und ob der
Slug im Paket der angeforderte ist. Erst danach werden die Dateien aus
einem Nebenordner an ihren Platz geschoben; scheitert etwas, kommt der
alte Stand zurück.

Weil der Webserver als `www-data` läuft, muss `plugins/` ihm gehören -
`install.sh` setzt das. Ist es nicht beschreibbar, sagt der Reiter das und
bietet nichts zum Installieren an.

### Aktualisieren

Zwei Arten, und die Liste unterscheidet sie:

| | wann | was passiert |
| --- | --- | --- |
| **Katalog** | im Katalog liegt eine neuere Fassung | Dateien holen, danach `install.php` nachziehen |
| **Dateien** | die Dateien sind neuer als der Stand in der Datenbank | nur `install.php` nachziehen |

Der zweite Fall tritt nach einem Update von Hand auf — Dateien
hineinkopiert, aber das Schema fehlt noch.

Die Liste holt den Katalog dafür **live**. Vorher las sie nur den
Zwischenspeicher: war der Marktplatz noch nie offen, stand dort nichts,
und ein vorhandenes Update war unsichtbar. Ist der Katalogserver nicht
erreichbar, gibt es einen Hinweis und keine Fehlerseite — er darf nicht
darüber entscheiden, ob man seine Plugins verwalten kann.

**«Alle aktualisieren»** geht dieselben zwei Fälle durch, in
Abhängigkeitsreihenfolge (`resolveOrder()`): ein Plugin, dessen
Voraussetzung noch alt ist, kann bei seinem `install.php` über eine
fehlende Klasse fallen. Ein gescheitertes Plugin hält die übrigen nicht
auf — sonst bliebe nach dem ersten Fehler alles andere alt, und man
müsste erst herausfinden, welches der Übeltäter war.

### Entfernen

**Ein** Knopf, drei Schritte: ausschalten, Daten abräumen, Dateien
löschen. Vorher waren es zwei Knöpfe — erst «Entfernen» für die Daten,
dann «Dateien löschen» — und das war zweimal Klicken für eine Absicht.

Die Reihenfolge ist zwingend: `PluginManager::uninstall()` führt die
`uninstall.php` des Plugins aus, die muss also noch auf der Platte
liegen. Erst danach `Installer::remove()`.

Verweigert wird das Entfernen, wenn ein **installiertes** Plugin dieses
voraussetzt (`installedDependents()`). Nicht nur ein aktives: wäre die
Voraussetzung weg, ließe sich der Abhängige nie wieder einschalten — und
der Grund dafür wäre dann nicht mehr zu sehen.

Scheitert das Löschen der Dateien, sind die Daten schon weg. Das steht
dann auch in der Meldung: sonst versucht es jemand noch einmal und
wundert sich, dass das Plugin leer wiederkommt.

### Die Gegenseite

Der Katalogserver liegt nicht in diesem Repository. Verlangt werden drei
Endpunkte:

| Adresse | Antwort |
| --- | --- |
| `/index.php` | der Katalog als JSON, `?search=` filtert |
| `/download.php?name=<slug>` | das ZIP |
| `/readme.php?name=<slug>` | die Beschreibung als Markdown |

Ein Katalogeintrag:

```json
{
  "slug": "example",
  "name": "Beispiel",
  "version": "1.0.0",
  "description": "…",
  "author": "Twitch-Controller",
  "tags": ["beispiel"],
  "requires": { "core": ">=1.0.0" },
  "download": "https://plugins.talutah.de/download.php?name=example",
  "readme": "https://plugins.talutah.de/readme.php?name=example",
  "sha256": "7b8ef82d…",
  "size": 6466,
  "updated_at": "2026-09-03T09:37:09+00:00"
}
```

Pflicht sind `slug`, `version` und `download` - fehlt eines, verwirft
der Client den Eintrag. `sha256` braucht er zum Installieren. `summary`
darf fehlen; dann nimmt der Client den ersten Satz aus `description`.

Zwei Formen sind erlaubt: das Objekt mit `format` und `plugins`, oder
eine nackte Liste. Eine leere Liste ist ein gültiger Katalog, kein
Fehler.

Eigene Einstellungen eines Plugins - etwa PayPal-Zugangsdaten - werden
über den Hook `plugin.settings` in der Plugin-Liste verlinkt:

```php
$hooks->on('plugin.settings', function (array $pages) use ($plugin) {
    $pages[$plugin->slug] = [
        'label' => 'PayPal einrichten',
        'href'  => '/donations/settings',
    ];
    return $pages;
});
```

Der Knopf heißt in der Liste bei jedem Plugin gleich („Einstellungen“),
`label` wird dort nicht angezeigt. Meldet ein Plugin mehrere Seiten an
(`$pages[$plugin->slug . ':appearance']`), führt der Knopf zur ersten –
die weiteren verlinkt das Plugin selbst, am besten als Reiter (`.tabs`)
über seinen Einstellungsseiten.

---

## Twitch

Es gibt genau **eine** Redirect-URI: `https://<domain>/auth/callback`. Der
Zweck des Logins steckt im HMAC-signierten `state`-Parameter, das Nonce in
einem kurzlebigen Cookie. Plugins hängen eigene Login-Flows an
`core.oauth.callback` und brauchen keine zweite URI.

### Follower und Unfollows

Twitch meldet einen Follow (`channel.follow`), aber keinen Unfollow.
Der Kern führt darum die Liste aller Follower selbst, in
`twitch_followers` (`user_id`, `login`, `name`, `followed_at`), und
vergleicht sie alle **zehn Sekunden** mit Twitch – im Worker, in eigenem
Takt unabhängig von `WORKER_INTERVAL`. Siehe `core/Twitch/Followers.php`.

Wer fehlt, hat entfolgt. Das wird als Ereignis gespeichert:

| Feld | Wert |
| --- | --- |
| `event_type` | `twitch.channel.unfollow` |
| `external_id` | `unfollow:<user_id>:<followed_at>` – derselbe Unfollow nie zweimal |
| `payload` | `user_id`, `user_login`, `user_name`, `followed_at` (seit wann er folgte) |

Es läuft wie jedes andere Ereignis: Aktivitäten, OBS-Feed (Abzeichen
und Filter „Unfollow“ unter Follows), `core.event.stored`.

Damit das nicht alle zehn Sekunden die ganze Liste kostet, wird zuerst
nur die erste Seite geholt – Twitch liefert sie neueste zuerst, mit der
Gesamtzahl. Erst wenn sich eins von beiden geändert hat, kommt die
ganze Liste; zur Sicherheit zusätzlich einmal die Stunde. Der erste
Abruf legt nur den Stand an, ohne Ereignisse. Passt eine geholte Liste
nicht zur Gesamtzahl (fehlende Seite), wird nicht verglichen.

Für Plugins:

```php
$app->twitch->followers()->total();   // ?int, null vor dem ersten Abgleich

$hooks->on('core.followers.changed', function (int $gesamt) { … });
```

Wer Follower zählen oder auflisten will, nimmt diese Tabelle und
fragt nicht selbst bei Twitch.

### Abonnenten

Dasselbe für Abos, in `twitch_subscribers` (`user_id`, `login`,
`name`, `tier`, `is_gift`, `gifter_name`), im selben Takt und mit
demselben Trick (erste Seite und Gesamtzahl, ganze Liste nur bei
Änderung). Siehe `core/Twitch/Subscribers.php`.

Mit einem Unterschied: **es entstehen keine Ereignisse.** Neues Abo,
Verlängerung, Geschenk und Ende meldet Twitch selbst; ein zweites
„Abo beendet“ aus dem Vergleich wäre dasselbe Abo, zweimal gemeldet.

Der Kanalinhaber steht mit in der Liste – Twitch führt ihn als
Abonnenten seines eigenen Kanals –, aber **nicht** in Gesamtzahl und
Punkten. Die Liste hat also eine Zeile mehr. Wer echte Abonnenten
auflistet, lässt `broadcasterId()` weg.

```php
$app->twitch->subscribers()->total();    // ?int, ohne Kanalinhaber
$app->twitch->subscribers()->points();   // ?int, Abo-Punkte

$hooks->on('core.subscribers.changed', function (int $gesamt, int $punkte) { … });
```

### Zurück, wo man hinwollte

Wer `/overlay` oder `/obs` ohne Anmeldung aufruft, landet danach wieder
dort und nicht auf der Startseite. Das Ziel reist als `?next=` an der
Anmeldeseite mit und von dort im `state` — **nicht** in der Redirect-URI,
die muss bei Twitch Zeichen für Zeichen hinterlegt sein.

Geprüft wird es in `core/Auth/ReturnTo.php`, und zwar **zweimal**: beim
Entgegennehmen und beim Benutzen. Signiert heißt „von uns ausgestellt",
nicht „in Ordnung" — hineingeschrieben wurde, was in der Adresszeile
stand.

Durch geht nur ein Pfad dieses Systems: Schrägstrich am Anfang, kein
zweiter daneben (`//host` ist für den Browser eine fremde Adresse), kein
Rückstrich, kein Doppelpunkt im Pfad, keine Steuerzeichen, höchstens 512
Zeichen. `/login`, `/login/start`, `/auth/callback`, `/logout` und `/`
fallen ebenfalls heraus — die ersten vier wären eine Schleife, die
Startseite passiert ohnehin.

Alles andere wird zu einer leeren Zeichenkette, und leer heißt überall
„nimm die Startseite". Es gibt keinen Fehlerfall: wer eine unsinnige
Adresse mitschickt, bekommt die normale Anmeldung.

Nur GET-Anfragen merken sich ihr Ziel. Ein abgewiesenes Formular lässt
sich nach der Anmeldung nicht wiederholen, und den Browser danach mit GET
auf eine Adresse zu schicken, die nur POST kennt, wäre ein Fehler statt
einer Seite.

EventSub-Events kommen auf `https://<domain>/hooks/twitch` an und werden per
HMAC gegen das Webhook-Secret geprüft, dazu gegen ihr Alter (Replay-Schutz).
Anschließend werden sie normalisiert in `events` geschrieben;
`UNIQUE(source, external_id)` macht Doppelzustellungen harmlos.

### Ein Abo, zwei Meldungen

Läuft ein Abo aus und wird neu abgeschlossen — bei **Prime jeden
Monat**, weil es sich nicht selbst verlängert —, ist das für Twitch ein
neues Abo: `channel.subscribe`. Teilt der Zuschauer dabei seine
Verlängerung im Chat, kommt in derselben Sekunde
`channel.subscription.message` dazu. Bis 2.14 waren das bei uns zwei
Abos: zwei Alerts, zwei Zeilen im Feed, und der Subathon buchte die
Zeit zweimal.

`core/Events/Subscriptions.php` behandelt beide als **dasselbe Abo**,
wenn sie vom selben Zuschauer innerhalb von fünf Minuten kommen. Eines
davon wird als Doppel markiert (`events.suppressed_at`): gespeichert
bleibt es, an die Plugins (`core.event.stored`) geht es nie, und der
Feed blendet es aus.

Gewinnen soll die **Nachricht** — sie kennt die Monate. Darum wartet
ein neues, nicht geschenktes Abo fünf Sekunden (`events.held_until`),
bevor es an die Plugins geht:

| Reihenfolge | Ergebnis |
| --- | --- |
| Abo, Nachricht in der Wartezeit | Nachricht geht hinaus, Abo ist Doppel |
| Abo allein | Abo geht nach der Wartezeit hinaus |
| Abo hinaus, Nachricht später (≤ 5 min) | Nachricht ist Doppel |
| Nachricht zuerst, dann Abo | Abo ist Doppel |
| geschenktes Abo | wie bisher sofort, ohne Wartezeit |

Freigegeben wird bei **jedem** eingehenden Webhook — im Stream kommen
sie im Sekundentakt, Chat eingeschlossen — und im Takt des Workers
(`EventStore::releaseHeld()`). Ob ein wartendes Abo noch abgefangen
werden kann oder schon hinausgeht, entscheidet **eine** Anweisung
(`UPDATE … WHERE held_until IS NOT NULL`); Freigabe und Abfangen
schließen sich damit aus, auch wenn Worker und Webhook im selben
Augenblick zugreifen.

Der Feed zeigt ein wartendes Abo sofort an — er merkt sich die höchste
Nummer, auch von Zeilen, die er ausblendet, und ein verstecktes Abo
käme nach der Freigabe nie mehr im laufenden Feed an. Ausgeblendet wird
nur das Doppel.

Die Paare aus der Zeit davor markiert die Migration nach 2.15.0
nachträglich (das Abo wird zum Doppel). Was damals schon als Alert lief
oder gebucht wurde, lässt sich nicht zurückholen.

Follows bekommen einen berechneten Schlüssel `follow:<user>:<zeit>` statt
der zufälligen Nachrichten-ID. So kann ein Plugin, das von Twitch
unterdrückte Follows über die Follower-Liste nachträgt, denselben
Schlüssel verwenden — die Datenbank dedupliziert dann von selbst.

Welche Abos gebraucht werden, ergibt sich aus der Basisliste des Kerns plus
allem, was Plugins über `core.eventsub.subscriptions` melden. *Konto →
Einstellungen → Abos abgleichen* legt Fehlendes an und entfernt, was auf
unsere Callback-URL zeigt, aber nicht mehr gebraucht wird.

### Die aktuelle Kategorie

Seit 2.16.0 weiß der Kern, in welcher Kategorie der Kanal gerade steht:

```php
$kategorie = $app->twitch->category()->current();
// ['id' => '24241', 'name' => 'FINAL FANTASY XIV ONLINE', 'title' => '…', 'updated_at' => 1794925338]

$hooks->on('core.category.changed', static function (string $id, string $name, string $previousId) use ($app): void {
    // umschalten, Overlay neu schicken, …
});
```

Der Stand liegt in den Kern-Einstellungen (`twitch_category_id`,
`twitch_category_name`, `twitch_title`, `twitch_category_at`). Jeder
Prozess sieht ihn also, ohne Twitch zu fragen. Gefüttert wird er aus dem
Kern-Abo `channel.update` (nach `events->store()`, `core.event.stored`
läuft wie bisher), bei `stream.online` per Nachfrage über Helix `channels`
und im Worker stündlich als Absicherung (`refreshIfDue()`). Weiß der Kern
noch nichts, fragt `current()` selbst einmal nach.

`core.category.changed` feuert nur, wenn sich die **ID** ändert, also nicht
bei einem reinen Titelwechsel und nicht bei einem doppelt zugestellten
Webhook. Offline steht die Kategorie bei Twitch weiter auf der letzten;
eine leere ID heißt „keine Kategorie gesetzt“.

Nach dem Update auf 2.16.0 setzt `core/install.php` den Merker
`eventsub_sync_pending`. Der Worker gleicht daraufhin die Abos einmal ab,
damit `channel.update` auch ohne Knopfdruck bei Twitch ankommt.

### Aufrufe ohne Rumpf

`api()->post()` und `api()->patch()` schicken nur dann einen Rumpf, wenn
einer übergeben wird — ein leeres Array zählt als keiner. Viele Endpunkte
erwarten ihre Angaben allein in der Query (`chat/shoutouts`, `raids`) und
lehnen ein JSON-`[]` mit „Request body was not parsable" ab. Bis 2.15.0
ging genau das raus, sobald man den Rumpf wegließ.

```php
$app->twitch->api()->as(TokenStore::BROADCASTER)->post('raids', [
    'from_broadcaster_id' => $eigene,
    'to_broadcaster_id'   => $ziel,
]);
```

Ein leeres JSON-Objekt `{}` lässt sich über `api()` nicht schicken; bisher
verlangt das kein Endpunkt.

---

## Updates

`core/Update/Updater.php`, sichtbar unter *Konto → Einstellungen → System*.

Der Ablauf ist absichtlich zweistufig:

1. Die Oberfläche schreibt `update_requested_at` in die Einstellungen.
2. Der `worker` sieht das beim nächsten Takt, spult den Checkout per
   `git merge --ff-only` vor, ruft `installCore()` sowie
   `upgradeIfNeeded()` für jedes installierte Plugin auf und beendet sich.
   Docker startet ihn wegen `restart: always` neu — nötig, damit er die
   neuen Plugin-Dateien lädt.
3. Das Ergebnis landet in `update_last_result` und wird angezeigt.

Grund für die Zweistufigkeit: Apache antwortet als `www-data` und darf im
Projektordner (gehört root) nicht schreiben. Der Worker läuft als root.

### Plugins automatisch aktualisieren

`core/Registry/Updates.php`, Schalter unter *Konto → Einstellungen →
System*. **Aus ist die Vorgabe** — ein System, das sich von selbst
verändert, ohne dass jemand danach gefragt hat, ist eine Zumutung.

Ist er an, sieht der Worker einmal pro Stunde (`Updates::EVERY`) nach
und spielt ein, was im Katalog neuer steht. Danach merkt die
Fingerabdruck-Prüfung im Worker die Änderung und beendet den Prozess —
Docker startet ihn neu, damit er die neuen Dateien lädt. Genau wie nach
einer Aktualisierung von Hand.

Zwei Dinge sind dabei wichtig:

* **`Updates::runAll()` ist die einzige Fassung der Schleife.** Der
  Knopf *Alle aktualisieren* in der Plugin-Liste ruft dieselbe Methode
  auf. Zwei Fassungen liefen mit der Zeit auseinander, und dann täte
  die Automatik etwas anderes als der Knopf.
* **Der Zeitstempel wird vor der Arbeit gesetzt.** Bleibt eine
  Aktualisierung hängen, versucht es der nächste Durchlauf sonst sofort
  wieder — im Sekundentakt, solange der Fehler besteht.

Automatisch heißt nicht ungeprüft: Prüfsumme, Signatur und Herkunft
prüft weiterhin `Installer::fetch()`, für beide Wege gleich.

Der Webcontainer bekommt **keinen** Zugriff auf den Docker-Socket. Damit
kann er weder Images bauen noch Container neu starten — das ist Absicht,
denn sonst wäre ein übernommener Admin-Zugang gleichbedeutend mit dem
ganzen Server. Ändert ein Update etwas an

```
docker/  docker-compose.yaml  docker-compose.npm.yaml  install.sh
```

setzt `check()` das Kennzeichen `update_needs_shell`, und die Oberfläche
verlangt stattdessen `sudo bash install.sh` auf dem Server. Die Liste steht
in `Updater::SHELL_PATHS`.

`git` läuft mit `-c safe.directory=<root>`, weil der Ordner root gehört
und git sonst „dubious ownership" meldet.

### Nachsehen macht der Worker

Ob es etwas Neues gibt, prüft der Worker von selbst —
`checkIfDue()` entscheidet, ob gerade etwas zu tun ist. Auf der
Einstellungsseite steht damit ein frisches Ergebnis, ohne dass jemand
einen Knopf drücken muss. Der Knopf bleibt und bedeutet jetzt „jetzt
sofort".

Der Takt kommt aus `UPDATE_CHECK_INTERVAL` in der `.env`, ohne Angabe
sind es `Updater::CHECK_INTERVAL` = 300 Sekunden; die Untergrenze sind
15. **Beim Entwickeln setzt man ihn herunter** — nach einem `git push`
soll die eigene Installation nicht erst in der nächsten Pause davon
erfahren. Aus der `.env` und nicht aus den Einstellungen: es ist eine
Sache dieser Installation und nicht des Kanals.

**Nicht beim Aufbau der Seite.** `git fetch` geht ins Netz, und `exec()`
kennt keine Frist — ist GitHub langsam, hinge sonst die
Einstellungsseite, und zwar genau dann, wenn man wegen eines Problems
dorthin geht. Der Worker hat Zeit, eine Seite nicht.

Der fetch selbst läuft mit `http.lowSpeedLimit=1000` und
`http.lowSpeedTime=10`: eine langsame Leitung darf lange brauchen, eine
tote gibt nach zehn Sekunden auf. Ohne das hinge am stockenden GitHub
der ganze Takt des Workers.

Gezählt wird der **Versuch** (`update_check_attempt_at`), nicht der
Erfolg. Ohne Netz bliebe `update_checked_at` sonst leer, und der Worker
liefe bei jedem Durchlauf erneut in denselben Zeitablauf.

Die Entscheidung selbst steht als `Updater::isDue()` für sich, ohne App
und ohne Netz — dort stecken die Fälle, die man vergisst: noch nie
nachgesehen, gerade eben nachgesehen, und ein Zeitpunkt aus der
**Zukunft** (verstellte Uhr, zurückgespieltes Abbild). Wer nur „jetzt
minus zuletzt" rechnet, bekommt dann eine negative Zahl, die immer
kleiner als jede Frist ist — und es geschähe nie wieder etwas, ohne dass
irgendwo ein Fehler stünde.

Nur vorspulen, nie `reset --hard`: liegen im Ordner eigene Änderungen,
schlägt das Update mit einer Meldung fehl statt sie zu überschreiben.

---

## Notausgang

`/rescue` -- Update pruefen, Update einspielen, Sprache umstellen. Ohne
Navigation, ohne Plugins, ohne Twitch-Abfragen, mit dem `plain`-Layout.

Der Grund fuer die Seite: beides lag ausschliesslich auf
`/account/settings`. Reisst dort eine Zeile die Seite -- eine
Uebersetzung, deren Platzhalter nicht zum Aufruf passen, genuegt --, ist
genau der Knopf unerreichbar, der den Fehler behebt, und es bleibt nur
die Kommandozeile. Die Fehlerseite verlinkt `/rescue` deshalb, sobald
jemand angemeldet ist.

Wer hier etwas ergaenzt, haelt die Seite arm: kein Hook-Aufruf, keine
Netzanfrage, nichts, was eine Datenbanktabelle voraussetzt, die eine
Migration erst noch anlegen muss.

---

## Namen

Das Projekt hiess einmal "Overlays". Was dabei umbenannt wurde und was
absichtlich nicht:

| | jetzt | vorher |
| --- | --- | --- |
| Namensraum | `TwitchController\Core\…` | `Overlays\Core\…` |
| Plugin-Namensraum | `TwitchController\Plugin\<Slug>\…` | `Overlays\Plugin\…` |
| Compose-Projekt | `twitch-controller` | `overlays` |
| Images | `twitch-controller-php`, `twitch-controller-postgres` | `overlays-php`, `overlays-postgres` |
| Anzeigename | `App::NAME` | fest in vier Vorlagen |

**Absichtlich unveraendert:**

- Der **Netz-Alias `overlays`** in `docker-compose.npm.yaml`. Darauf
  zeigt der Proxy-Host in Nginx Proxy Manager; ein neuer Alias hiesse,
  dort ein Feld nachzutragen, und bis dahin waere die Seite offline.

### Mehrere Installationen auf einem Server

`name: twitch-controller` in `docker-compose.yaml` ist nur die Vorgabe.
`install.sh` schreibt `COMPOSE_PROJECT_NAME` in die `.env`: frei ist
`twitch-controller`, sonst `twitch-controller-2`, `-3` ... Belegt ist ein
Name, wenn Container dieses Projekts aus einem **anderen** Ordner
stammen (Label `com.docker.compose.project.working_dir`). Die Images
heissen danach (`<projekt>-php`, `<projekt>-postgres`).

Genauso `PROXY_ALIAS`, der Netz-Alias im Proxy-Netz: Vorgabe `overlays`
bzw. `overlays-<n>`, bei der Einrichtung abgefragt (`--alias`), muss im
Netz eindeutig sein. Bei einer laufenden Instanz ohne Eintrag gilt der
Alias, den ihr Webcontainer schon traegt.
- **`DB_NAME` und `DB_USER`** heissen weiter `overlays`. Sie heissen so
  in bestehenden Datenbanken, und ein Umbenennen waere keine
  Umbenennung, sondern eine Datenmigration.

### Was das fuer Plugins bedeutet

Der Namensraum ist Teil des Plugin-Vertrags: ein Plugin mit
`use Overlays\Core\Http\Response;` laedt nicht mehr. Deshalb steht die
Kernversion auf **2.0.0**, und Plugins fordern `"core": ">=2.0.0"`.

Ein Plugin mit dem alten Namensraum reisst nichts mit: `PluginManager`
faengt pro Plugin ab, protokolliert und ueberspringt es. Die
Plugin-Verwaltung bleibt bedienbar, und der Marktplatz bietet das
Update an.

### Beim Aktualisieren

`docker-compose.yaml` hat sich geaendert, also verlangt das Update die
Konsole (`SHELL_PATHS` im `Updater`). `install.sh` merkt, dass noch
Container des alten Projekts `overlays` laufen, und raeumt sie ab -
sonst halten die Port 80 und den Netz-Alias fest. Daten liegen in
`./pgdata` und `./public/uploads` und bleiben unberuehrt.

---

### Einstellungsseiten eines Plugins

Der Hook `plugin.settings` setzt die Knöpfe in der Plugin-Liste. Ein
Plugin darf **mehrere** anbieten — hinter dem Slug steht dann ein
Doppelpunkt und ein beliebiger Zusatz:

```php
$hooks->on('plugin.settings', static function (array $links): array {
    $links['tip-goals']            = ['label' => 'Zugang',  'href' => '/…/settings'];
    $links['tip-goals:appearance'] = ['label' => 'Aussehen', 'href' => '/…/appearance'];

    return $links;
});
```

Alles bis zum ersten Doppelpunkt ist der Slug. Ein Plugin mit nur einer
Seite schreibt weiter nur den Slug.

> Bis Kern 2.3.0 war genau **eine** Seite je Plugin möglich; eine zweite
> fiel still weg, und der Knopf fehlte einfach.

## Betrieb und Entwicklung

```bash
docker compose logs -f web worker     # Logs mitlesen
docker compose ps                     # Was läuft
docker compose restart worker         # nach Änderungen an Plugin-Dateien
docker compose exec web bash          # in den Container
```

Änderungen am PHP-Code wirken sofort — der Code ist in die Container
gemountet. Nur der `worker` lädt Plugins einmal beim Start: ein
geladenes Plugin lässt sich nicht entladen, und ein zweites `boot()`
hinge dieselben Hooks ein zweites Mal ein.

Beim **Installieren, Abschalten oder Aktualisieren über die Oberfläche**
merkt er das inzwischen selbst. Er vergleicht je Takt
`PluginManager::fingerprint()` — Slug, Fassung und Schalter, frisch aus
der Datenbank — mit dem Stand beim Laden und beendet sich bei einem
Unterschied; Docker startet ihn wieder (`restart: always`), genauso wie
nach einem Update.

> Das war lange ein stiller Fehler: ein über den Marktplatz
> installiertes Plugin bekam nie ein `cron.tick`, bis der Container aus
> einem anderen Grund neu startete. Aufgefallen ist es an
> Live-Benachrichtigungen, die nie kamen; getroffen hat es jedes Plugin
> mit Hintergrundarbeit.

Ein Neustart von Hand bleibt nötig, wenn sich **Dateien** eines Plugins
ändern, ohne dass sich seine Fassung ändert — also beim Entwickeln im
gemounteten Ordner.

Es gibt bewusst kein Composer und keinen Build-Schritt: ein kleiner
PSR-4-Autoloader in `core/Support/Autoloader.php` reicht, damit sich das
Projekt klonen und starten lässt.

### Datenbank

```bash
docker compose exec -T db psql -U overlays overlays
docker compose exec -T db pg_dump -U overlays overlays > backup.sql
```

Das Schema legt die Anwendung selbst an: `core/install.php` für den Kern,
`plugins/<slug>/install.php` je Plugin.
