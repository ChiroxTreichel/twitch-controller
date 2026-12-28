<?php

declare(strict_types=1);

namespace TwitchController\Core\Events;

use TwitchController\Core\App;

/**
 * ===================================================================
 *  Prime oder nicht - aus dem Chat nachgetragen
 * ===================================================================
 *
 * channel.subscribe und channel.subscription.message sagen nicht, ob
 * ein Abo mit Prime bezahlt wurde. Beide melden "tier": "1000", ein
 * Prime-Abo sieht dort aus wie Stufe 1. In den gespeicherten Abos
 * stand nie etwas anderes.
 *
 * Twitch verraet es an genau einer Stelle: in der Chat-Meldung
 * channel.chat.notification, die zu jedem neuen Abo ("sub") und jeder
 * geteilten Verlaengerung ("resub") im Chat erscheint. Dort steht
 * is_prime.
 *
 * Diese Meldung wird hier kurz gemerkt (eine Zeile je Abo, einen Tag
 * lang). Abos warten ohnehin ein paar Sekunden, bevor sie an die
 * Plugins gehen (Subscriptions::HOLD_SECONDS); beim Freigeben traegt
 * enrich() is_prime und sub_tier in ihre Nutzlast ein. Obs\Payload::
 * isPrime() liest is_prime schon - die Plugins muessen nichts wissen.
 *
 * Kommt keine Chat-Meldung (Chat-Abo weg, Bot nicht im Kanal), geht
 * das Abo nach der Wartezeit trotzdem hinaus - wie vorher, als
 * gewoehnliches Abo. Kein Alert geht verloren, er ist dann nur nicht
 * als Prime erkannt.
 */
final class SubNotices
{
    public const TABLE = 'twitch_sub_notices';

    /** So weit duerfen Chat-Meldung und Abo auseinanderliegen. */
    public const WINDOW_SECONDS = 60;

    /** So lange bleiben Meldungen liegen. */
    public const KEEP_HOURS = 24;

    /** Die Arten von Chat-Meldungen, die ein selbst bezahltes Abo melden. */
    public const NOTICE_TYPES = ['sub', 'resub'];

    public function __construct(private readonly App $app)
    {
    }

    /**
     * Die Angaben aus einer channel.chat.notification - oder null,
     * wenn sie kein Abo meldet.
     *
     * @param array<string, mixed> $event
     * @return array{user_id: string, is_prime: bool, sub_tier: string}|null
     */
    public static function fromNotification(array $event): ?array
    {
        $art = (string) ($event['notice_type'] ?? '');

        if (!in_array($art, self::NOTICE_TYPES, true)) {
            return null;
        }

        $daten = is_array($event[$art] ?? null) ? $event[$art] : [];
        $wer = trim((string) ($event['chatter_user_id'] ?? ''));

        if ($wer === '' || $daten === []) {
            return null;
        }

        $prime = $daten['is_prime'] ?? false;

        return [
            'user_id'  => $wer,
            'is_prime' => $prime === true || $prime === 'true' || $prime === 1 || $prime === '1',
            'sub_tier' => trim((string) ($daten['sub_tier'] ?? '')),
        ];
    }

    /**
     * Die Nutzlast eines Abos um die Angaben der Chat-Meldung ergaenzen.
     *
     * "tier" bleibt, wie Twitch es geschickt hat; sub_tier kommt nur
     * dazu, wenn die Meldung eines kennt.
     *
     * @param array<string, mixed> $payload
     * @param array{is_prime: bool, sub_tier: string} $notice
     * @return array<string, mixed>
     */
    public static function merge(array $payload, array $notice): array
    {
        $payload['is_prime'] = $notice['is_prime'];

        if ($notice['sub_tier'] !== '') {
            $payload['sub_tier'] = $notice['sub_tier'];
        }

        return $payload;
    }

    /**
     * Eine Chat-Meldung merken.
     *
     * @param array<string, mixed> $event
     */
    public function remember(array $event): bool
    {
        $notice = self::fromNotification($event);

        if ($notice === null) {
            return false;
        }

        $this->app->db->run(
            'INSERT INTO ' . self::TABLE . ' (user_id, is_prime, sub_tier) VALUES (:wer, :prime, :tier)',
            [
                'wer'   => $notice['user_id'],
                'prime' => $notice['is_prime'] ? 'true' : 'false',
                'tier'  => $notice['sub_tier'],
            ]
        );

        $this->app->db->run(
            'DELETE FROM ' . self::TABLE . ' WHERE received_at < now() - (:stunden || \' hours\')::interval',
            ['stunden' => (string) self::KEEP_HOURS]
        );

        return true;
    }

    /**
     * Ein Abo vor dem Freigeben um Prime ergaenzen, wenn eine passende
     * Chat-Meldung da ist. Die naechstliegende zaehlt - davor oder
     * danach, die Reihenfolge der Webhooks ist nicht verlaesslich.
     */
    public function enrich(int $eventId): bool
    {
        $zeile = $this->app->db->first(
            'SELECT e.id, n.is_prime, n.sub_tier
               FROM events e
               JOIN ' . self::TABLE . ' n
                 ON n.user_id = e.actor_external_id
                AND abs(extract(epoch FROM n.received_at - e.received_at)) <= CAST(:fenster AS INTEGER)
              WHERE e.id = :id
                AND e.source = \'twitch\'
                AND e.event_type IN (:abo, :nachricht)
              ORDER BY abs(extract(epoch FROM n.received_at - e.received_at))
              LIMIT 1',
            [
                'id'        => $eventId,
                'fenster'   => (string) self::WINDOW_SECONDS,
                'abo'       => Subscriptions::SUBSCRIBE,
                'nachricht' => Subscriptions::MESSAGE,
            ]
        );

        if ($zeile === null) {
            return false;
        }

        $prime = $zeile['is_prime'];
        $notice = [
            'is_prime' => $prime === true || $prime === 't' || $prime === 'true' || $prime === 1,
            'sub_tier' => (string) ($zeile['sub_tier'] ?? ''),
        ];

        $zusatz = self::merge([], $notice);

        $this->app->db->run(
            'UPDATE events SET payload = payload || CAST(:zusatz AS JSONB) WHERE id = :id',
            ['zusatz' => (string) json_encode($zusatz), 'id' => $eventId]
        );

        return true;
    }
}
