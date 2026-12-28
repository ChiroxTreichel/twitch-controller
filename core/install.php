<?php

declare(strict_types=1);

/**
 * Schema des Kerns. Wird bei der Erstinstallation und bei jedem
 * Versionswechsel ausgefuehrt und muss deshalb idempotent sein.
 *
 * Verfuegbar:
 *   $db          TwitchController\Core\Database\Db
 *   $fromVersion vorher installierte Version, null bei Erstinstallation
 *
 * Dieselbe Signatur gilt fuer plugins/<slug>/install.php.
 */

/** @var \TwitchController\Core\Database\Db $db */
/** @var string|null $fromVersion */

// --- Einstellungen: Kern und Plugins, JSON-Werte -----------------------
$db->run('
    CREATE TABLE IF NOT EXISTS settings (
        scope      TEXT        NOT NULL,
        key        TEXT        NOT NULL,
        value      JSONB,
        updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
        PRIMARY KEY (scope, key)
    )
');

// --- Benutzer ----------------------------------------------------------
// Identitaet kommt immer von Twitch, es gibt keine eigenen Passwoerter.
// Der erste Login wird automatisch superadmin.
$db->run("
    CREATE TABLE IF NOT EXISTS users (
        twitch_id    TEXT        PRIMARY KEY,
        login        TEXT        NOT NULL,
        display_name TEXT        NOT NULL,
        role         TEXT        NOT NULL DEFAULT 'member',
        permissions  JSONB       NOT NULL DEFAULT '[]'::jsonb,
        preferences  JSONB       NOT NULL DEFAULT '{}'::jsonb,
        created_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
        last_seen_at TIMESTAMPTZ NOT NULL DEFAULT now()
    )
");

// Eigene Vorlieben je Benutzer (2.1.0).
//
// Bisher lag alles Einstellbare in settings, und das gilt fuer die
// ganze Installation - auch die Sprache. Fuer zwei Leute am selben
// Kanal ist das die falsche Ebene, sobald es um die Ansicht geht: ob
// die Plugin-Liste knapp oder ausfuehrlich steht, ist eine Vorliebe und
// keine Einstellung des Kanals.
//
// Ein JSONB-Feld und keine Spalte je Vorliebe: es kommen weitere dazu,
// und jedes Mal eine Spalte anzulegen waere eine Wanderung durch drei
// Dateien fuer ein Ja/Nein.
$db->run("ALTER TABLE users ADD COLUMN IF NOT EXISTS preferences JSONB NOT NULL DEFAULT '{}'::jsonb");

// Die zugewiesene Rolle (2.4.1).
//
// Bisher war eine Rolle nur ein Knopf, der Rechte KOPIERTE: wer
// "Editor" bekam, bekam die Liste, die "Editor" an jenem Tag bedeutete.
// Kam spaeter ein Plugin mit einem neuen Recht dazu, wuchs die Rolle -
// und kein einziger Editor bekam es. Schlimmer noch: die Oberflaeche
// verglich die gespeicherte Liste mit der Rolle und schrieb ab da
// "Angepasst" an den Benutzer, obwohl niemand etwas angepasst hatte.
//
// Jetzt steht hier der NAME. Die Rechte werden bei jeder Pruefung aus
// ihm aufgeloest - eine Rolle ist damit ein Zustand und keine
// Momentaufnahme. Leer heisst "eigene Auswahl", und die steht weiter
// in permissions.
$db->run("ALTER TABLE users ADD COLUMN IF NOT EXISTS permission_role TEXT NOT NULL DEFAULT ''");

// Schluessel fuer den OBS-Zugang per Adresse (2.20.0).
//
// Browserquellen in OBS verlieren ihr Cookie immer wieder, und dann
// steht im Stream die Anmeldeseite. Der Zugang haengt deshalb als
// ?token=… an der Adresse - siehe Auth::obsToken(). Hier steht nur ein
// Zufallswert, aus dem der Token mit APP_KEY abgeleitet wird; ein neuer
// Wert macht alle alten Adressen ungueltig.
$db->run("ALTER TABLE users ADD COLUMN IF NOT EXISTS obs_key TEXT NOT NULL DEFAULT ''");

// Rechte-Namen auf Englisch (2.0.0).
//
// Die Namen standen bis dahin auf Deutsch: "Konto.Benutzer.Manage".
// Sie liegen pro Benutzer als JSONB-Liste in users.permissions, also
// muessen die gespeicherten Werte mitziehen - sonst verliert nach dem
// Update jeder Benutzer ausser dem Superadmin alle Rechte, und zwar
// still: ein unbekannter Name ist kein Fehler, er trifft nur nie zu.
//
// Umbenannt wird auf dem Text der JSON-Liste. Das ist hier gefahrlos,
// weil ein Rechte-Name nur Buchstaben und Punkte enthaelt - es gibt
// nichts, was in JSON anders geschrieben wuerde.
//
// Reihenfolge zaehlt: die zusammengesetzten Namen zuerst, sonst macht
// "Konto." aus "Konto.Benutzer.Manage" ein "Account.Benutzer.Manage",
// und der zweite Schritt findet es nicht mehr.
//
// Idempotent, wie jeder Block hier: nach dem ersten Lauf gibt es kein
// "Konto." mehr, und die WHERE-Bedingung greift nicht mehr.
$db->run("
    UPDATE users
       SET permissions = replace(
               replace(
                   replace(
                       replace(
                           replace(
                               replace(permissions::text, 'Konto.Aktivitaeten.', 'Account.Activity.'),
                               'Konto.Benutzer.', 'Account.Users.'
                           ),
                           'Konto.Einstellungen.', 'Account.Settings.'
                       ),
                       'Konto.', 'Account.'
                   ),
                   'Overlay.Einstellungen.', 'Overlay.Settings.'
               ),
               'Beispiel.Seite.', 'Example.Page.'
           )::jsonb
     WHERE permissions::text LIKE '%Konto.%'
        OR permissions::text LIKE '%Overlay.Einstellungen.%'
        OR permissions::text LIKE '%Beispiel.Seite.%'
");

// --- Sessions ----------------------------------------------------------
// Im Cookie steht ein Zufallstoken, in der Datenbank nur sein Hash.
$db->run('
    CREATE TABLE IF NOT EXISTS sessions (
        token_hash   TEXT        PRIMARY KEY,
        twitch_id    TEXT        NOT NULL REFERENCES users (twitch_id) ON DELETE CASCADE,
        created_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
        last_seen_at TIMESTAMPTZ NOT NULL DEFAULT now(),
        ip           TEXT,
        user_agent   TEXT
    )
');
$db->run('CREATE INDEX IF NOT EXISTS sessions_twitch_id_idx ON sessions (twitch_id)');

// --- Einladungen -------------------------------------------------------
// Wer nicht der erste Login ist, braucht einen Einladungscode.
$db->run('
    CREATE TABLE IF NOT EXISTS invites (
        code       TEXT        PRIMARY KEY,
        created_by TEXT        REFERENCES users (twitch_id) ON DELETE SET NULL,
        created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
        expires_at TIMESTAMPTZ,
        used_by    TEXT,
        used_at    TIMESTAMPTZ
    )
');

// --- Plugin-Register ---------------------------------------------------
$db->run('
    CREATE TABLE IF NOT EXISTS plugins (
        slug         TEXT        PRIMARY KEY,
        version      TEXT        NOT NULL,
        enabled      BOOLEAN     NOT NULL DEFAULT false,
        installed_at TIMESTAMPTZ NOT NULL DEFAULT now(),
        updated_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
        source       TEXT,
        manifest     JSONB
    )
');

// --- Twitch-Tokens -----------------------------------------------------
// purpose trennt die Zwecke: "broadcaster" (Kanal-Scopes), "bot" (Chat).
// Tokens liegen verschluesselt, siehe core/Support/Crypto.php.
$db->run('
    CREATE TABLE IF NOT EXISTS twitch_tokens (
        purpose       TEXT        PRIMARY KEY,
        twitch_id     TEXT,
        login         TEXT,
        access_token  TEXT        NOT NULL,
        refresh_token TEXT        NOT NULL,
        expires_at    TIMESTAMPTZ,
        scopes        JSONB       NOT NULL DEFAULT \'[]\'::jsonb,
        updated_at    TIMESTAMPTZ NOT NULL DEFAULT now()
    )
');

// --- Aktivitaeten ------------------------------------------------------
// Der zentrale Event-Eingang: EventSub schreibt hier hinein, Plugins
// lesen daraus (Alerts, Ziele, Statistik). UNIQUE(source, external_id)
// macht doppelte Zustellung durch Twitch harmlos.
$db->run('
    CREATE TABLE IF NOT EXISTS events (
        id                BIGSERIAL   PRIMARY KEY,
        source            VARCHAR(32) NOT NULL,
        event_type        VARCHAR(128) NOT NULL,
        external_id       VARCHAR(128) NOT NULL,
        occurred_at       TIMESTAMPTZ NOT NULL,
        received_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
        actor_name        VARCHAR(255),
        actor_external_id VARCHAR(255),
        message           TEXT,
        amount            NUMERIC(12,2),
        currency          VARCHAR(16),
        payload           JSONB       NOT NULL,
        raw_payload       TEXT        NOT NULL,
        CONSTRAINT events_source_external_id_unique UNIQUE (source, external_id)
    )
');
$db->run('CREATE INDEX IF NOT EXISTS events_received_at_idx ON events (received_at DESC)');
$db->run('CREATE INDEX IF NOT EXISTS events_source_type_idx ON events (source, event_type)');
$db->run('CREATE INDEX IF NOT EXISTS events_actor_idx       ON events (source, actor_external_id)');

// Ein Abo, zwei Meldungen (2.15.0) - siehe core/Events/Subscriptions.php.
//
//   held_until     ein neues Abo wartet bis dahin auf seine
//                  Verlaengerungsnachricht, bevor es an die Plugins geht
//   suppressed_at  ein Doppel: gespeichert, aber nie an die Plugins und
//                  nicht im Feed
$db->run('ALTER TABLE events ADD COLUMN IF NOT EXISTS held_until    TIMESTAMPTZ');
$db->run('ALTER TABLE events ADD COLUMN IF NOT EXISTS suppressed_at TIMESTAMPTZ');
$db->run('CREATE INDEX IF NOT EXISTS events_held_idx ON events (held_until) WHERE held_until IS NOT NULL');

// Die Paare von frueher nachtraeglich als Doppel markieren - sonst
// stuenden sie im Feed weiter zweimal da. Das Abo wird zum Doppel, die
// Nachricht bleibt: sie kennt die Monate. Was damals schon als Alert
// lief oder als Subathon-Zeit gebucht wurde, laesst sich nicht
// zurueckholen.
if ($fromVersion !== null && version_compare($fromVersion, '2.15.0', '<')) {
    $db->run("
        UPDATE events s SET suppressed_at = now()
         WHERE s.source = 'twitch'
           AND s.event_type = 'twitch.channel.subscribe'
           AND s.suppressed_at IS NULL
           AND COALESCE(s.payload->>'is_gift', 'false') <> 'true'
           AND EXISTS (
               SELECT 1 FROM events m
                WHERE m.source = 'twitch'
                  AND m.event_type = 'twitch.channel.subscription.message'
                  AND m.actor_external_id = s.actor_external_id
                  AND m.suppressed_at IS NULL
                  AND abs(EXTRACT(EPOCH FROM (m.received_at - s.received_at))) <= 300
           )
    ");
}

// --- Overlay -----------------------------------------------------------
// Die Leitung zum Overlay in OBS. Ein Twitch-Event kommt in einem
// Webhook-Request an, die Browserquelle haengt an einem anderen - und
// PHP hat zwischen zwei Requests kein gemeinsames Gedaechtnis. Wer
// etwas anzeigen will, legt deshalb hier eine Nachricht ab, und die
// offene SSE-Antwort liest nach, was seit ihrer letzten Nummer
// dazugekommen ist.
//
// Die Zeilen sind fluechtig: Overlay\Bus raeumt alles weg, was aelter
// als eine Viertelstunde ist. Lang genug, dass eine Browserquelle
// einen Neustart von OBS uebersteht.
$db->run('
    CREATE TABLE IF NOT EXISTS overlay_messages (
        id         BIGSERIAL   PRIMARY KEY,
        slot       VARCHAR(32) NOT NULL,
        payload    JSONB       NOT NULL,
        created_at TIMESTAMPTZ NOT NULL DEFAULT now()
    )
');
$db->run('CREATE INDEX IF NOT EXISTS overlay_messages_created_at_idx ON overlay_messages (created_at)');

// --- Chat --------------------------------------------------------------
// Bewusst nicht in 'events': Chat ist um Groessenordnungen mehr als
// Follows und Subs. Ein lebhafter Stream schreibt tausende Zeilen pro
// Stunde - im Aktivitaeten-Feed waeren sie Laerm, und die Tabelle, die
// den Verlauf des Kanals haelt, wuerde ohne Grenze wachsen.
//
// Diese hier wird von sich aus wieder leer: Chat\Chat raeumt alles weg,
// was aelter als die Aufbewahrungsfrist ist (Voreinstellung ein Tag).
//
// message_id ist die Nummer von Twitch und eindeutig. Das ist kein
// Beiwerk: Twitch schickt eine Nachricht erneut, wenn unsere Antwort
// nicht ankam - ohne den Riegel stuende dieselbe Zeile zweimal da.
$db->run('
    CREATE TABLE IF NOT EXISTS chat_messages (
        id            BIGSERIAL   PRIMARY KEY,
        message_id    TEXT        NOT NULL,
        chatter_id    TEXT        NOT NULL,
        chatter_login TEXT        NOT NULL,
        chatter_name  TEXT        NOT NULL,
        color         VARCHAR(16),
        text          TEXT        NOT NULL,
        fragments     JSONB       NOT NULL DEFAULT \'[]\'::jsonb,
        badges        JSONB       NOT NULL DEFAULT \'[]\'::jsonb,
        message_type  VARCHAR(48) NOT NULL DEFAULT \'text\',
        bits          INTEGER     NOT NULL DEFAULT 0,
        reply_to      TEXT,
        deleted_at    TIMESTAMPTZ,
        sent_at       TIMESTAMPTZ NOT NULL,
        received_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
        CONSTRAINT chat_messages_message_id_unique UNIQUE (message_id)
    )
');
$db->run('CREATE INDEX IF NOT EXISTS chat_messages_received_at_idx ON chat_messages (received_at)');
$db->run('CREATE INDEX IF NOT EXISTS chat_messages_chatter_idx     ON chat_messages (chatter_id)');

// --- Follower (2.18.0) -------------------------------------------------
// Die Liste aller Follower, wie Twitch sie zuletzt geliefert hat. Ein
// Unfollow meldet Twitch nicht - er faellt nur auf, wenn jemand hier
// steht und bei Twitch nicht mehr. Siehe core/Twitch/Followers.php.
$db->run('
    CREATE TABLE IF NOT EXISTS twitch_followers (
        user_id     VARCHAR(32)  PRIMARY KEY,
        login       VARCHAR(64)  NOT NULL,
        name        VARCHAR(255) NOT NULL,
        followed_at TIMESTAMPTZ  NOT NULL,
        seen_at     TIMESTAMPTZ  NOT NULL DEFAULT now()
    )
');
$db->run('CREATE INDEX IF NOT EXISTS twitch_followers_since_idx ON twitch_followers (followed_at DESC)');
$db->run('CREATE INDEX IF NOT EXISTS twitch_followers_login_idx ON twitch_followers (lower(login))');

// --- Abonnenten (2.19.0) ----------------------------------------------
// Wer ein Abo hat, wie Twitch es zuletzt geliefert hat - damit nicht
// jedes Plugin selbst fragt. Ereignisse entstehen daraus keine; die
// meldet Twitch selbst. Siehe core/Twitch/Subscribers.php.
$db->run('
    CREATE TABLE IF NOT EXISTS twitch_subscribers (
        user_id     VARCHAR(32)  PRIMARY KEY,
        login       VARCHAR(64)  NOT NULL,
        name        VARCHAR(255) NOT NULL,
        tier        VARCHAR(8)   NOT NULL DEFAULT \'1000\',
        is_gift     BOOLEAN      NOT NULL DEFAULT false,
        gifter_name VARCHAR(255) NOT NULL DEFAULT \'\',
        seen_at     TIMESTAMPTZ  NOT NULL DEFAULT now()
    )
');
$db->run('CREATE INDEX IF NOT EXISTS twitch_subscribers_login_idx ON twitch_subscribers (lower(login))');

// --- Abo-Abgleich nach dem Update (2.16.0) -----------------------------
// Der Kern abonniert jetzt channel.update (Kategorie mitfuehren). Eine
// bestehende Installation bekommt das Abo erst beim naechsten Abgleich,
// und den macht sonst nur jemand per Knopf. Der Merker sagt dem Worker,
// dass er einmal abgleichen soll - siehe bin/worker.php.
//
// Hier steht nur $db zur Verfuegung, nicht $app - also direkt in
// settings, im selben Format wie Settings::set() (JSON-Wert, Scope core).
if ($fromVersion !== null && version_compare($fromVersion, '2.16.0', '<')) {
    $db->run("
        INSERT INTO settings (scope, key, value, updated_at)
        VALUES ('core', 'eventsub_sync_pending', 'true'::jsonb, now())
        ON CONFLICT (scope, key) DO UPDATE
           SET value = EXCLUDED.value, updated_at = now()
    ");
}

// --- Prime aus dem Chat (2.21.0) ---------------------------------------
// channel.chat.notification verraet als einziges, ob ein Abo mit Prime
// bezahlt wurde. Die Meldungen liegen hier kurz, bis das wartende Abo
// freigegeben wird - siehe core/Events/SubNotices.php.
$db->run('
    CREATE TABLE IF NOT EXISTS twitch_sub_notices (
        id          BIGSERIAL    PRIMARY KEY,
        user_id     VARCHAR(64)  NOT NULL,
        is_prime    BOOLEAN      NOT NULL DEFAULT false,
        sub_tier    VARCHAR(8)   NOT NULL DEFAULT \'\',
        received_at TIMESTAMPTZ  NOT NULL DEFAULT now()
    )
');
$db->run('CREATE INDEX IF NOT EXISTS twitch_sub_notices_user_idx ON twitch_sub_notices (user_id, received_at)');

// Das neue Abo channel.chat.notification kommt wie 2.16.0 ueber den
// Merker fuer den Worker.
if ($fromVersion !== null && version_compare($fromVersion, '2.21.0', '<')) {
    $db->run("
        INSERT INTO settings (scope, key, value, updated_at)
        VALUES ('core', 'eventsub_sync_pending', 'true'::jsonb, now())
        ON CONFLICT (scope, key) DO UPDATE
           SET value = EXCLUDED.value, updated_at = now()
    ");
}
