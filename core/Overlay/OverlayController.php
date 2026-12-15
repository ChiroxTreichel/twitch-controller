<?php

declare(strict_types=1);

namespace TwitchController\Core\Overlay;

use TwitchController\Core\App;
use TwitchController\Core\Http\Request;
use TwitchController\Core\Http\Response;

/**
 * Das Overlay: die Flaeche, die in OBS laeuft, und ihre Einstellungen.
 *
 * Zwei Seiten, genau wie beim Aktivitaeten-Feed:
 *
 *   /overlay           die Flaeche selbst, fuer OBS
 *   /account/overlay   die Einstellungen dazu
 *
 * Das Overlay bringt nichts zum Anzeigen mit. Es stellt Plaetze bereit,
 * die Plugins per Hook anmelden, und die Leitung dorthin. Siehe Bus.
 */
final class OverlayController
{
    public function __construct(private readonly App $app)
    {
    }

    /**
     * Die Flaeche fuer OBS. Ohne Layout - kein Menue, keine Navigation,
     * nur ein durchsichtiger Kasten in Streamgroesse.
     *
     * ?view=goals zeigt NUR diesen Platz. Aus dem alten System
     * uebernommen, dort hiess es ebenso (und "only" als Zweitname).
     * Der Sinn ist eine eigene Quelle in OBS je Platz: die Ziele
     * sollen unten links liegen und in jeder Szene sichtbar sein, die
     * Alerts oben und nur in einer - mit einer Flaeche, die alles
     * bringt, geht das nicht.
     */
    public function show(Request $request): Response
    {
        return $this->render($request, 'main');
    }

    /**
     * Die zweite Flaeche: was in OBS UNTER dem Avatar liegt. Dieselbe
     * Seite, nur mit den Plaetzen der Ebene Background - siehe
     * Bus::LAYERS.
     */
    public function showBackground(Request $request): Response
    {
        return $this->render($request, 'background');
    }

    private function render(Request $request, string $ebene): Response
    {
        $wunsch = $this->wunsch($request);

        /*
         * Die Leitung muss wissen, welche Plaetze diese Seite zeigt:
         * sie schickt beim Umstellen das Layout, und die Seite legt fuer
         * jeden Platz darin einen Kasten an. Bekaeme sie alle, stuende
         * ein Background-Platz ploetzlich auch in Main.
         */
        $leitung = $this->app->url('/overlay/stream') . '?' . http_build_query(array_filter([
            'layer' => $ebene,
            'view'  => $wunsch,
        ], static fn (string $w): bool => $w !== ''));

        // Per OBS-Token geladen: Leitung und Plugin-Skripte brauchen ihn
        // auch, die Quelle hat ja kein Cookie.
        $leitung = $this->app->auth->carryToken($leitung);
        $assets = Bus::assets($this->app);
        foreach ($assets as $art => $liste) {
            $assets[$art] = array_map($this->app->auth->carryToken(...), $liste);
        }

        return Response::html(
            $this->app->view->render('overlay/source', [
                'width'   => $this->width(),
                'height'  => $this->height(),
                'slots'   => self::pageSlots(Bus::slots($this->app), $ebene, $wunsch),
                'assets'  => $assets,
                'stream'  => $leitung,
                'debug'   => $this->app->settings->bool('overlay_debug'),
                // Von hier an weiterlesen. Ohne das spielte eine gerade
                // verbundene Quelle alles nach, was in den letzten
                // Minuten passiert ist.
                'startId' => (new Bus($this->app))->latestId(),
                // Woran die Leitung erkennt, dass diese Seite veraltet
                // ist - siehe Bus::invalidate().
                'build'   => (new Bus($this->app))->build(),
            ], null)
        );
    }

    /**
     * Die Leitung: Server-Sent Events.
     *
     * Warum SSE und nicht WebSocket: es ist gewoehnliches HTTP und
     * laeuft damit durch jeden Reverse Proxy ohne eigene Einstellung.
     * Es braucht keinen zweiten Port und keinen Dauerprozess. Den
     * Wiederaufbau der Verbindung macht der Browser von selbst.
     */
    public function stream(Request $request): Response
    {
        // Jede offene Antwort belegt einen PHP-Prozess, solange sie
        // laeuft. Deshalb hoert sie von selbst auf, bevor irgendein
        // Zwischenstueck sie fuer haengend haelt - der Browser
        // verbindet danach neu, es geht nichts verloren.
        $laufzeit = 50;
        $takt = 250_000;    // Mikrosekunden zwischen zwei Nachfragen
        $herzschlag = 15;   // Sekunden bis zum naechsten Lebenszeichen

        // Woher weiterlesen: beim Neuverbinden schickt der Browser die
        // letzte empfangene Nummer im Kopf Last-Event-ID mit.
        $letzte = (int) $request->header('Last-Event-ID');
        if ($letzte <= 0) {
            $letzte = (int) $request->get('since');
        }

        $bus = new Bus($this->app);
        if ($letzte <= 0) {
            $letzte = $bus->latestId();
        }

        // Die Aufbaunummer, mit der die Seite geladen wurde. Aendert
        // sich die aktuelle, ist die Seite veraltet - siehe unten.
        //
        // 0 heisst "hat keine mitgeschickt": eine aeltere Seite im
        // Zwischenspeicher, oder ein Aufruf von Hand. Die wird nicht
        // zum Neuladen aufgefordert, sonst schickte man eine Seite, die
        // die Nummer nicht kennt, in eine Endlosschleife.
        $aufbau = max(0, (int) $request->get('build'));

        // Wie oft die Aufbaunummer nachgefragt wird. Nicht in jedem
        // Takt: das waeren vier Abfragen je Sekunde und offener Quelle,
        // fuer eine Zahl, die sich nur beim Schalten aendert.
        $aufbauTakt = 2;

        $app = $this->app;

        /*
         * Der Stand des Layouts beim Verbinden. Was die Seite gerade
         * anzeigt, hat sie beim Laden bekommen - geschickt wird erst,
         * wenn sich etwas davon aendert.
         *
         * Dazu der Zeitstempel der Einstellungen: solange der steht,
         * kann sich am Layout nichts geaendert haben, und dann muss es
         * auch niemand zusammenbauen.
         */
        $ebene = in_array($request->get('layer'), Bus::LAYERS, true) ? $request->get('layer') : 'main';
        $wunsch = $this->wunsch($request);

        $layoutStand = md5((string) json_encode(self::pageLayout($app, $ebene, $wunsch)));
        $stempel = $app->settings->stamp();

        return Response::stream(
            static function () use ($app, $bus, $letzte, $aufbau, $laufzeit, $takt, $herzschlag, $aufbauTakt, $layoutStand, $stempel, $ebene, $wunsch): void {
                $ende = time() + $laufzeit;
                $zuletzt = time();
                $aufbauGeprueft = time();
                $layoutGeprueft = $aufbauGeprueft;

                // Wie lange der Browser nach einem Abbruch wartet.
                echo "retry: 2000\n\n";
                flush();

                while (time() < $ende) {
                    // Browserquelle geschlossen? Dann Prozess freigeben.
                    if (connection_aborted() !== 0) {
                        return;
                    }

                    foreach ($bus->since($letzte) as $nachricht) {
                        $letzte = $nachricht['id'];

                        printf(
                            "id: %d\nevent: %s\ndata: %s\n\n",
                            $nachricht['id'],
                            $nachricht['slot'],
                            (string) json_encode(
                                $nachricht['payload'],
                                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                            )
                        );

                        $zuletzt = time();
                        flush();
                    }

                    // Ist die Seite veraltet? Dann neu laden lassen.
                    //
                    // Der Name beginnt mit einem Unterstrich, und genau
                    // damit kann kein Platz so heissen: Bus::normalizeSlot()
                    // verlangt als erstes Zeichen einen Buchstaben oder
                    // eine Ziffer. Ein Plugin kann diesen Namen also
                    // nicht belegen.
                    //
                    // Ohne "id:", damit die Nummer der letzten echten
                    // Nachricht stehen bleibt - sonst begaenne die Seite
                    // nach dem Neuladen an der falschen Stelle.
                    if ($aufbau > 0 && time() - $aufbauGeprueft >= $aufbauTakt) {
                        $aufbauGeprueft = time();

                        if ($bus->build() !== $aufbau) {
                            echo "event: __overlay
data: {\"reload\":true}

";
                            flush();

                            // Schluss hier. Die Seite laedt neu und
                            // verbindet dabei von selbst wieder - eine
                            // Leitung zu einer Seite, die es gleich
                            // nicht mehr gibt, muss nicht offen bleiben.
                            return;
                        }
                    }

                    /*
                     * Hat sich Groesse, Stelle oder Reihenfolge
                     * geaendert? Dann die neuen Werte schicken statt
                     * die Seite neu zu laden - ein Alert, der gerade
                     * laeuft, soll nicht abbrechen.
                     *
                     * Im selben Takt wie die Aufbaunummer, und mit
                     * demselben Zeitstempel: beides ist eine Abfrage
                     * und beides aendert sich selten.
                     *
                     * flush() muss sein: dieser Prozess laeuft eine
                     * Minute, und die Einstellungen liegen seit dem
                     * Verbinden im Speicher. Ohne ihn saehe er seine
                     * eigene Startlage bis zum Schluss.
                     */
                    if ($layoutGeprueft !== $aufbauGeprueft) {
                        $layoutGeprueft = $aufbauGeprueft;

                        $app->settings->flush();

                        /*
                         * Erst die billige Frage: hat ueberhaupt
                         * jemand eine Einstellung geschrieben? Das ist
                         * EINE Abfrage. Das Layout zusammenzubauen
                         * waeren vier - Kern, Alerts, Ziele, Musik -,
                         * und die Antwort lautet fast immer "nichts
                         * Neues".
                         *
                         * Ein leerer Stempel heisst "keine Auskunft":
                         * dann wird gebaut wie zuvor.
                         */
                        $jetztStempel = $app->settings->stamp();

                        if ($jetztStempel !== '' && $jetztStempel === $stempel) {
                            $stempelGleich = true;
                        } else {
                            $stempel = $jetztStempel;
                            $stempelGleich = false;
                        }

                        $jetzt = $stempelGleich
                            ? $layoutStand
                            : md5((string) json_encode(self::pageLayout($app, $ebene, $wunsch)));

                        if ($jetzt !== $layoutStand) {
                            $layoutStand = $jetzt;

                            printf(
                                "event: __overlay\ndata: %s\n\n",
                                (string) json_encode(
                                    ['layout' => self::pageLayout($app, $ebene, $wunsch)],
                                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                                )
                            );

                            flush();
                        }
                    }

                    // Lebenszeichen als Kommentarzeile. Ohne das
                    // schliesst mancher Proxy eine stille Verbindung.
                    if (time() - $zuletzt >= $herzschlag) {
                        echo ": ping\n\n";
                        $zuletzt = time();
                        flush();
                    }

                    usleep($takt);
                }
            }
        );
    }

    /**
     * Einstellungen: Groesse der Flaeche, die Adresse fuer OBS und die
     * Plaetze, die die aktiven Plugins angemeldet haben.
     */
    public function settings(Request $request): Response
    {
        // Die Adressen fuer OBS tragen den Token des Benutzers, der die
        // Seite ansieht - siehe Auth::obsToken(). Damit braucht die
        // Quelle keine Anmeldung, die ihr OBS wieder vergisst.
        $token = $this->app->auth->obsToken((string) ($this->app->auth->user()['twitch_id'] ?? ''));

        return Response::html($this->app->view->render('account/overlay', [
            'title'     => translate('overlay.title'),
            'active'    => 'account/overlay',
            'width'     => $this->width(),
            'height'    => $this->height(),
            'debug'     => $this->app->settings->bool('overlay_debug'),
            'sourceUrl' => $this->app->url('/overlay') . '?token=' . rawurlencode($token),
            'sourceUrls' => [
                'main'       => $this->app->url('/overlay'),
                'background' => $this->app->url('/overlay/background'),
            ],
            'token'     => $token,
            'slots'     => Bus::slots($this->app),
            'canManage' => $this->app->auth->can('Account.Overlay.Manage'),
            'csrf'      => $this->app->auth->csrfToken(),
            'notice'    => $request->get('notice'),
            'error'     => $request->get('error'),
        ]));
    }

    public function save(Request $request): Response
    {
        if (!$this->app->auth->checkCsrf($request->input('csrf'))) {
            return $this->back(null, translate('common.error.form_expired'));
        }

        if (!$this->app->auth->can('Account.Overlay.Manage')) {
            return $this->back(null, translate('common.error.no_permission'));
        }

        try {
            switch ($request->input('action')) {
                case 'canvas':
                    $breite = (int) $request->input('width');
                    $hoehe = (int) $request->input('height');

                    if ($breite < 320 || $breite > 7680 || $hoehe < 180 || $hoehe > 4320) {
                        return $this->back(null, translate('overlay.canvas_invalid'));
                    }

                    $this->app->settings->setMany([
                        'overlay_width'  => $breite,
                        'overlay_height' => $hoehe,
                        'overlay_debug'  => $request->input('debug') !== '',
                    ]);

                    return $this->back(translate('overlay.saved'));

                case 'layer':
                    $slot = Bus::normalizeSlot($request->input('slot'));

                    if ($slot === '' || !isset(Bus::slots($this->app)[$slot])) {
                        return $this->back(null, translate('overlay.no_such_slot'));
                    }

                    if (!in_array($request->input('layer'), Bus::LAYERS, true)) {
                        return $this->back(null, translate('common.error.unknown_action'));
                    }

                    Bus::setLayer($this->app, $slot, $request->input('layer'));

                    return $this->back(translate('overlay.layer_saved'));

                case 'move':
                    $slot = Bus::normalizeSlot($request->input('slot'));

                    if ($slot === '' || !isset(Bus::slots($this->app)[$slot])) {
                        return $this->back(null, translate('overlay.no_such_slot'));
                    }

                    Bus::move($this->app, $slot, $request->input('dir') !== 'down');

                    /*
                     * Auch wenn nichts getauscht wurde, ist es keine
                     * Fehlermeldung wert: am Rand gibt es den Pfeil
                     * gar nicht, und wer ihn doch erwischt, hat nichts
                     * falsch gemacht.
                     */
                    return $this->back(translate('overlay.order_saved'));
            }
        } catch (\Throwable $e) {
            return $this->back(null, $e->getMessage());
        }

        return $this->back(null, translate('common.error.unknown_action'));
    }

    /**
     * Welche Plaetze diese Flaeche zeigt.
     *
     * Ohne Angabe alle - eine Quelle, die alles bringt, ist der
     * einfache Fall und bleibt der Normalfall.
     *
     * "view" nimmt auch mehrere, durch Komma getrennt. Das alte System
     * kannte nur "goals" und "alerts" und dazu die Einzahl; hier sind
     * es die Namen der Plaetze, die Plugins anmelden, und die Einzahl
     * gilt weiter mit - wer "alert" tippt, meint "alerts".
     *
     * Ein Name, den es nicht gibt, wird uebergangen. Eine Angabe, von
     * der GAR nichts uebrig bleibt, gilt als Irrtum und zeigt wieder
     * alles: eine leere Flaeche in OBS sieht aus wie ein Ausfall, und
     * man suchte den Fehler an der falschen Stelle.
     *
     * @return array<string, array<string, mixed>>
     */
    private function wunsch(Request $request): string
    {
        $wunsch = trim($request->get('view'));
        if ($wunsch === '') {
            $wunsch = trim($request->get('only'));
        }

        return $wunsch;
    }

    /**
     * Die Plaetze einer Seite: mit ?view= die gewuenschten - ueber BEIDE
     * Ebenen, so wie vor 2.17, damit eingetragene Quellen weiter zeigen,
     * was sie zeigten. Ohne ?view= alle Plaetze der Ebene.
     *
     * Eine leere Background-Seite ist dabei kein Irrtum, sondern der
     * Normalfall, solange dort nichts liegt - durchsichtig wie gewollt.
     *
     * @param array<string, array<string, mixed>> $alle
     * @return array<string, array<string, mixed>>
     */
    public static function pageSlots(array $alle, string $ebene, string $wunsch): array
    {
        if (trim($wunsch) !== '') {
            return self::selectSlots($alle, $wunsch);
        }

        return array_filter($alle, static fn (array $slot): bool => ($slot['layer'] ?? 'main') === $ebene);
    }

    /**
     * Das Layout, wie es die Leitung einer Seite schickt: nur deren
     * Plaetze. Siehe render().
     *
     * @return array{width: int, height: int, slots: array<string, array<string, mixed>>}
     */
    public static function pageLayout(App $app, string $ebene, string $wunsch): array
    {
        $layout = Bus::layout($app);
        $layout['slots'] = self::pageSlots($layout['slots'], $ebene, $wunsch);

        return $layout;
    }

    /**
     * Die Auswahl selbst - ohne App, ohne Request.
     *
     * Getrennt, weil genau hier die Entscheidungen stecken: Mehrzahl,
     * unbekannte Namen, leere Auswahl. Mit App und Request daran haenge
     * waere davon nichts zu pruefen, ohne den halben Server zu bauen.
     *
     * @param array<string, array<string, mixed>> $alle
     * @return array<string, array<string, mixed>>
     */
    public static function selectSlots(array $alle, string $wunsch): array
    {
        $wunsch = trim($wunsch);

        if ($wunsch === '' || strtolower($wunsch) === 'all') {
            return $alle;
        }

        $namen = [];
        foreach (preg_split('/[,\s]+/', strtolower($wunsch)) ?: [] as $name) {
            $name = Bus::normalizeSlot($name);
            if ($name !== '') {
                $namen[] = $name;
            }
        }

        /*
         * Aussen die Plaetze und innen die Wuensche, nicht umgekehrt:
         * so kommen sie in der Reihenfolge heraus, in der sie
         * angemeldet sind, und nicht in der, in der sie jemand in die
         * Adresse getippt hat. Nebenbei kann kein Platz zweimal
         * hineingeraten.
         */
        $gewaehlt = [];

        foreach ($alle as $id => $slot) {
            foreach ($namen as $name) {
                // Die Einzahl gilt mit: "alert" trifft "alerts".
                if ($id === $name || $id === $name . 's') {
                    $gewaehlt[$id] = $slot;
                    break;
                }
            }
        }

        // Nichts getroffen? Dann war es ein Vertipper. Lieber alles
        // zeigen als eine leere Flaeche - die sieht in OBS aus wie ein
        // Ausfall, und man sucht den Fehler an der falschen Stelle.
        return $gewaehlt === [] ? $alle : $gewaehlt;
    }

    private function width(): int
    {
        return max(320, $this->app->settings->int('overlay_width', 1920));
    }

    private function height(): int
    {
        return max(180, $this->app->settings->int('overlay_height', 1080));
    }

    /**
     * Neuer OBS-Token fuer den angemeldeten Benutzer. Alle Adressen
     * mit dem alten gelten danach nicht mehr - fuer den Fall, dass eine
     * in fremde Haende geraten ist.
     */
    public function rotateToken(Request $request): Response
    {
        // Nur diese zwei Seiten zeigen den Token; anderswohin geht es
        // nicht zurueck.
        $zurueck = in_array($request->input('back'), ['/account/overlay', '/account/activities'], true)
            ? $request->input('back')
            : '/account/overlay';

        if (!$this->app->auth->checkCsrf($request->input('csrf'))) {
            return Response::redirect($this->app->url($zurueck) . '?' . http_build_query([
                'error' => translate('common.error.form_expired'),
            ]));
        }

        $this->app->auth->rotateObsToken((string) ($this->app->auth->user()['twitch_id'] ?? ''));

        return Response::redirect($this->app->url($zurueck) . '?' . http_build_query([
            'notice' => translate('obs_token.rotated'),
        ]));
    }

    private function back(?string $notice = null, ?string $error = null): Response
    {
        $query = [];
        if ($notice !== null) {
            $query['notice'] = $notice;
        }
        if ($error !== null) {
            $query['error'] = $error;
        }

        return Response::redirect(
            $this->app->url('/account/overlay') . ($query === [] ? '' : '?' . http_build_query($query))
        );
    }
}
