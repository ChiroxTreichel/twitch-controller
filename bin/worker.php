<?php

declare(strict_types=1);

/**
 * Hintergrundprozess. Laeuft als eigener Container und ruft in einem
 * festen Takt den Hook 'cron.tick' auf.
 *
 * Der Kern selbst hat hier nichts zu tun - das ist die Stelle, an der
 * Plugins ihre wiederkehrenden Aufgaben erledigen (Ziele aktualisieren,
 * Timer schicken, Follower nachziehen):
 *
 *   $hooks->on('cron.tick', function () use ($app) { ... });
 *
 * Ein Plugin, das laenger braucht, blockiert die anderen - lange
 * Aufgaben also selbst in Haeppchen aufteilen.
 */

use TwitchController\Core\App;
use TwitchController\Core\Registry\Updates;
use TwitchController\Core\Support\Autoloader;

$root = dirname(__DIR__);

require $root . '/core/Support/Autoloader.php';
Autoloader::register($root);

$app = App::boot($root);

$app->applyTimezone();
$app->applyLanguage();

$interval = max(5, (int) ($app->env->int('WORKER_INTERVAL', 15)));

fwrite(STDOUT, "[worker] Start, Takt {$interval}s\n");

// Sauber beenden, wenn Docker das Signal schickt.
$running = true;
if (function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    $stop = static function () use (&$running): void {
        $running = false;
        fwrite(STDOUT, "[worker] Stoppe...\n");
    };
    pcntl_signal(SIGTERM, $stop);
    pcntl_signal(SIGINT, $stop);
}

$booted = false;
$pluginStand = '';

while ($running) {
    try {
        // Zwischenspeicher zuerst leeren: sonst sieht dieser Durchlauf
        // noch die Einstellungen vom vorigen und bekaeme einen gerade
        // erteilten Update-Auftrag nicht mit.
        //
        // Und zwar VOR der Frage nach der Einrichtung: ein Worker, der
        // vor ihrem Abschluss startete, sah sonst fuer immer
        // installed = false und wartete, waehrend die Seite laengst lief.
        $app->settings->flush();

        if (!$app->isInstalled()) {
            fwrite(STDOUT, "[worker] Warte auf abgeschlossene Einrichtung...\n");
            sleep(10);
            continue;
        }

        // Hat jemand in der Oberflaeche ein Update beauftragt? Der Worker
        // laeuft als root und darf im Projektordner schreiben, der
        // Webserver nicht - deshalb passiert es hier.
        $updater = new TwitchController\Core\Update\Updater($app);
        if ($updater->isRequested()) {
            fwrite(STDOUT, "[worker] Update wird eingespielt...\n");

            if ($updater->applyIfRequested()) {
                // Beenden, damit Docker uns mit dem neuen Code neu
                // startet - sonst liefen die alten Plugin-Dateien weiter.
                fwrite(STDOUT, "[worker] Update fertig, starte neu.\n");
                exit(0);
            }

            fwrite(STDERR, "[worker] Update fehlgeschlagen, Einzelheiten stehen in den Einstellungen.\n");
        }

        // Und von selbst nachsehen, ob es etwas Neues gibt.
        //
        // Vorher passierte das nur auf Knopfdruck. Wer die
        // Einstellungen aufmachte, sah damit die Antwort von seinem
        // letzten Besuch - moeglicherweise Wochen alt - und musste
        // erst einmal fragen.
        //
        // Hier und nicht beim Aufbau der Seite: "git fetch" geht ins
        // Netz, dieser Prozess hat Zeit und eine Seite nicht. Wie oft,
        // steht in Updater::CHECK_INTERVAL; checkIfDue() entscheidet
        // selbst, ob gerade etwas zu tun ist.
        if ($updater->checkIfDue()) {
            fwrite(STDOUT, "[worker] Nach Updates gesehen.\n");
        }

        // Plugins erst laden, wenn eingerichtet ist. Danach einmal: ein
        // geladenes Plugin laesst sich nicht wieder entladen, und
        // zweimal geladen haengt es seine Hooks zweimal ein.
        if (!$booted) {
            $app->plugins->boot();
            $booted = true;
            $pluginStand = $app->plugins->fingerprint();
            fwrite(STDOUT, '[worker] Plugins geladen: '
                . (implode(', ', $app->plugins->bootedSlugs()) ?: 'keine') . "\n");
        }

        // Hat sich seitdem etwas an den Plugins geaendert?
        //
        // Das MUSS hier stehen. Der Webserver installiert, schaltet ab
        // und aktualisiert - dieser Prozess laeuft weiter und merkt
        // nichts davon:
        //
        //   neu installiert    seine Hooks fehlen, also lief seine
        //                      Hintergrundarbeit nie an
        //   abgeschaltet       seine Hooks bleiben, also laeuft sie
        //                      weiter
        //   aktualisiert       die alten Dateien bleiben geladen
        //
        // Woran es gemerkt wird, steht in PluginManager::fingerprint():
        // Slug, Fassung und Schalter, frisch aus der Datenbank. Eine
        // Abfrage je Takt, und die Antwort ist eine Handvoll Zeilen.
        //
        // Die Antwort auf eine Aenderung ist ein Neustart und kein
        // Nachladen: Hooks lassen sich nicht abmelden, und eine zweite
        // Runde boot() haenge dieselben Zuhoerer ein zweites Mal ein.
        // Docker startet uns wieder - genau wie nach einem Update.
        $jetzt = $app->plugins->fingerprint();
        if ($jetzt !== $pluginStand) {
            fwrite(STDOUT, "[worker] Plugins haben sich geaendert, starte neu.\n");
            exit(0);
        }

        // Wartende Abos, deren Zeit um ist, an die Plugins - falls
        // gerade kein Webhook kam, der es erledigt haette. Vor
        // cron.tick, damit Plugins im selben Takt den neuen Stand sehen.
        $app->events->releaseHeld();

        // Abo-Abgleich nach einem Kern-Update (2.16.0). Ein neues Abo des
        // Kerns kommt bei Twitch erst mit dem naechsten Abgleich an - und
        // den macht sonst nur jemand per Knopf. install.php setzt dafuer
        // den Merker; geloescht wird er erst, wenn nichts scheiterte.
        //
        // Eigener Fang: ein Netzfehler hier soll cron.tick nicht
        // verhindern.
        if ($app->settings->bool('eventsub_sync_pending') && $app->twitch->hasChannel()) {
            try {
                $abgleich = $app->twitch->eventSub()->sync();
                if ($abgleich['failed'] === []) {
                    $app->settings->forget('eventsub_sync_pending');
                    fwrite(STDOUT, '[worker] Abos abgeglichen, neu: '
                        . (implode(', ', $abgleich['created']) ?: 'keine') . "\n");
                } else {
                    // Merker bleibt: der naechste Takt versucht es erneut.
                    $app->log('Abo-Abgleich nach Update unvollstaendig: '
                        . json_encode($abgleich['failed'], JSON_UNESCAPED_UNICODE));
                }
            } catch (Throwable $e) {
                $app->log('Abo-Abgleich nach Update fehlgeschlagen: ' . $e->getMessage());
            }
        }

        // Kategorie als Absicherung stuendlich nachfragen, falls ein
        // channel.update-Webhook verloren ging. Vor cron.tick, damit
        // Plugins im selben Takt den neuen Stand sehen.
        $app->twitch->category()->refreshIfDue();

        $app->hooks->dispatch('cron.tick');

        /*
         * Plugins automatisch aktualisieren - wenn der Schalter unter
         * Einstellungen > System das sagt.
         *
         * HIER und nicht im Webserver: eine Aktualisierung laedt
         * Pakete, packt sie aus und laesst install.php laufen. Das
         * dauert laenger als eine Seite, und niemand soll dafuer vor
         * einem drehenden Rad sitzen.
         *
         * Aendert sich dabei etwas, merkt es die Pruefung oben im
         * naechsten Durchlauf und startet diesen Prozess neu - genau
         * wie nach einer Aktualisierung von Hand.
         */
        if (Updates::enabled($app)) {
            $updates = new Updates($app);
            $jetzt = time();

            if ($updates->due($jetzt)) {
                /*
                 * Der Stempel VORHER. Bleibt die Aktualisierung
                 * haengen, versucht es der naechste Durchlauf sonst
                 * sofort wieder - und das im Sekundentakt, solange
                 * der Fehler besteht.
                 */
                $updates->markRun($jetzt);

                $ergebnis = $updates->runAll();

                foreach ($ergebnis['done'] as $eines) {
                    $app->log('Automatische Aktualisierung: ' . $eines);
                    fwrite(STDOUT, '[worker] aktualisiert: ' . $eines . "\n");
                }

                foreach ($ergebnis['failed'] as $grund) {
                    $app->log('Automatische Aktualisierung fehlgeschlagen: ' . $grund);
                    fwrite(STDERR, '[worker] Aktualisierung fehlgeschlagen: ' . $grund . "\n");
                }
            }
        }
    } catch (Throwable $e) {
        fwrite(STDERR, '[worker] Fehler: ' . $e->getMessage() . "\n");
    }

    /*
     * Warten - und dabei alle zehn Sekunden nach Unfollows sehen und
     * die Abo-Liste auffrischen.
     *
     * Eigener Takt statt des Worker-Takts: der steht auf 15 Sekunden
     * und laesst sich je Installation verstellen. Ein Unfollow soll
     * nicht davon abhaengen, was in der .env steht.
     *
     * Erst wenn die Plugins geladen sind: ein Unfollow geht ueber
     * core.event.stored an sie, und vorher hoerte niemand zu.
     */
    $weiterUm = time() + $interval;
    while ($running && time() < $weiterUm) {
        if ($booted) {
            $app->twitch->followers()->checkIfDue();
            $app->twitch->subscribers()->checkIfDue();
        }

        sleep(1);
    }
}

fwrite(STDOUT, "[worker] Beendet.\n");
