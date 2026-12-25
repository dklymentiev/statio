<?php

declare(strict_types=1);

namespace Statio\Services;

use PDO;
use Statio\Domain\Channel;
use Statio\Domain\Device;
use Statio\Domain\Network;

/**
 * Adds to visits what follows from what is already stored: the network from the shortened address,
 * the device from the user agent. Runs in the background, for new visits and old ones alike, so a
 * missing or broken file can never cost a visit. Each distinct value is worked out once.
 */
final class VisitEnricher
{
    /** Visits changed by one statement: it locks them, and an order must not wait for the whole history. */
    private const VISITS = 5000;

    public function __construct(private readonly PDO $db)
    {
    }

    /** @param callable(string):array{asn:?int, name:?string, type:?string} $lookup */
    public function networks(callable $lookup): int
    {
        $this->db->exec('UPDATE statio.sessions SET network_resolved_at = now() WHERE network_resolved_at IS NULL AND ip_truncated IS NULL');
        return $this->fill(
            'SELECT DISTINCT host(ip_truncated) FROM statio.sessions WHERE network_resolved_at IS NULL AND ip_truncated IS NOT NULL',
            'UPDATE statio.sessions s SET asn = v.a::bigint, network_name = v.b, network_type = v.c, network_resolved_at = now(), visit_label = NULL
               FROM (VALUES %s) v(k, a, b, c, d) WHERE s.ip_truncated = v.k::inet AND s.network_resolved_at IS NULL',
            static fn(string $k): array => [...array_values($lookup($k)), null],
            2000,
        );
    }

    public function devices(): int
    {
        return $this->fill(
            'SELECT DISTINCT user_agent FROM statio.sessions WHERE NOT device_parsed AND user_agent IS NOT NULL',
            'UPDATE statio.sessions s SET device = v.a, os = v.b, browser = v.c, app = v.d, device_parsed = true
               FROM (VALUES %s) v(k, a, b, c, d) WHERE s.user_agent = v.k AND NOT s.device_parsed',
            static fn(string $k): array => array_values(Device::parse($k)),
            100,   // one user agent may stand for thousands of visits
        );
    }

    /**
     * The campaign tag, else the site that linked here, else the app whose built-in browser it was.
     * The site's own pages are not a source: people come back from its shop or delivery subdomain.
     *
     * An order reported by the shop's server lands in a visit of its own that knows no source, so a
     * visit with a sale takes the last known source of the same visitor within 30 days.
     */
    public function sources(): int
    {
        $own = "regexp_replace(st.domain, '^www\\.', '')";
        $done = 0;
        do {
            $done += $some = (int) $this->db->exec("
            UPDATE statio.sessions s
               SET source = COALESCE(CASE WHEN regexp_replace(lower(s.utm_source), '^www\\.', '') <> {$own} THEN NULLIF(s.utm_source, '') END,
                                     CASE WHEN s.referrer_domain = {$own} OR right(s.referrer_domain, length({$own}) + 1) = '.' || {$own} THEN NULL ELSE NULLIF(s.referrer_domain, '') END,
                                     lower(s.app), '(direct)')
              FROM statio.sites st
             WHERE st.id = s.site_id AND s.id IN (SELECT id FROM statio.sessions WHERE source IS NULL AND (device_parsed OR user_agent IS NULL) LIMIT " . self::VISITS . ')');
        } while ($some > 0);
        $done += (int) $this->db->exec("
            WITH sale AS (
                SELECT id, visitor_id, last_activity_at FROM statio.sessions
                 WHERE source = '(direct)'
                   AND (session_token LIKE 'ck-%' OR id IN (SELECT session_id FROM statio.events WHERE event_type = 'purchase'))
            ), brought AS (
                SELECT sale.id, was.id AS source_id, was.source
                  FROM sale CROSS JOIN LATERAL (
                       SELECT id, source FROM statio.sessions
                        WHERE visitor_id = sale.visitor_id AND id <> sale.id
                          AND source <> '(direct)' AND source_session_id IS NULL
                          AND started_at BETWEEN sale.last_activity_at - interval '30 days' AND sale.last_activity_at
                        ORDER BY started_at DESC LIMIT 1) was
            )
            UPDATE statio.sessions s SET source = b.source, source_session_id = b.source_id, channel = NULL FROM brought b WHERE b.id = s.id");
        return $done;
    }

    /** See Domain\Channel. A sale belongs to the channel of the visit that brought the buyer. */
    public function channels(): int
    {
        $key = "concat_ws(chr(31), source, coalesce(utm_medium, ''), coalesce(ad_platform, ''))";
        $done = $this->fill(
            "SELECT DISTINCT {$key} FROM statio.sessions WHERE channel IS NULL AND source IS NOT NULL",
            "UPDATE statio.sessions s SET channel = v.a, origin = v.b
               FROM (VALUES %s) v(k, a, b, c, d) WHERE concat_ws(chr(31), s.source, coalesce(s.utm_medium, ''), coalesce(s.ad_platform, '')) = v.k AND s.channel IS NULL",
            static fn(string $k): array => [...array_values(Channel::of(...explode(chr(31), $k))), null, null],
            500,
        );
        $this->db->exec('UPDATE statio.sessions s SET channel = b.channel, origin = b.origin FROM statio.sessions b
                          WHERE b.id = s.source_session_id AND (s.channel, s.origin) IS DISTINCT FROM (b.channel, b.origin)');
        // The shop's server reported an order of someone the site has never seen: an ad blocker, most likely.
        $this->db->exec("UPDATE statio.sessions s SET channel = 'unknown', origin = 'Unknown'
                          WHERE s.session_token LIKE 'ck-%' AND s.channel = 'direct'
                            AND NOT EXISTS (SELECT 1 FROM statio.sessions v WHERE v.visitor_id = s.visitor_id AND v.id <> s.id)");
        return $done;
    }

    /** A shop may report one checkout_start from the browser and from its server; the browser's knows the visit. */
    public function repeats(): int
    {
        return (int) $this->db->exec("
            WITH pair AS (
                SELECT e.id, min(b.id) AS browser_id
                  FROM statio.events e
                  JOIN statio.sessions s ON s.id = e.session_id
                  JOIN statio.sessions v ON v.visitor_id = s.visitor_id
                  JOIN statio.events b ON b.session_id = v.id AND b.event_type = 'checkout_start'
                       AND b.metadata->>'source' IS DISTINCT FROM 'checkout-pixel'
                       AND b.timestamp BETWEEN e.timestamp - interval '30 minutes' AND e.timestamp + interval '30 minutes'
                 WHERE e.event_type = 'checkout_start' AND e.duplicate_of IS NULL AND e.metadata->>'source' = 'checkout-pixel'
                 GROUP BY e.id
            )
            UPDATE statio.events e SET duplicate_of = p.browser_id FROM pair p WHERE p.id = e.id");
    }

    /**
     * Person, probably a person, unclear or automation, with the reasons. The first rule that fits decides:
     *
     *   says_bot       automation  the user agent names a bot
     *   order          person      the visitor has bought something
     *   driven_browser automation  the browser says a program is driving it, or is headless
     *   server_network automation  the address belongs to a cloud: crawlers, and the scanners that open
     *                              every link of a newsletter and even move the mouse
     *   bot_score      automation  several weaker signs together
     *   acted          person      clicked, touched, typed, scrolled or moved the mouse
     *   crowd          automation  did nothing, like more than ten others from the same network, see crowds()
     *   linux_search   unclear     came from a search on a Linux computer and did nothing: mostly a program that
     *                              checks search results through home addresses
     *   came_by_link   likely      did nothing, but came from a search, an AI, an ad, a mail or a network,
     *                              or from a site that has also sent people here: somebody who left at once.
     *                              A referrer is easy to forge, so a site that sends only silence is no sign
     *   no_action      unclear     opened and left: may be either
     *
     * An action does not make a person of a driven browser, and a lack of one does not make a bot.
     * Someone's own agent in their ordinary browser counts as that person. Visits of the last two
     * days are looked at again, because people come back to a tab they left open.
     */
    public function labels(): int
    {
        $since = (string) $this->db->query("SELECT least(min(started_at), now() - interval '2 days') FROM statio.sessions WHERE visit_label IS NULL")->fetchColumn();
        $done = 0;
        do {
            $done += $some = $this->label('visit_label IS NULL LIMIT ' . self::VISITS);
        } while ($some > 0);
        return $done + $this->label("started_at > now() - interval '2 days'") + $this->crowds($since);
    }

    /**
     * More than ten silent visits from one shortened address within 30 days before and after, and more
     * than five of them for each person there: that is a program. The address alone proves
     * nothing, so an office or a mobile carrier, where people are seen too, stays as it is.
     */
    private function crowds(string $since): int
    {
        $stmt = $this->db->prepare("
            WITH seen AS (
                SELECT id, visit_label, visit_reasons[1] IN ('no_action', 'linux_search', 'came_by_link', 'crowd') AS silent,
                       count(*) FILTER (WHERE visit_reasons[1] IN ('no_action', 'linux_search', 'came_by_link', 'crowd')) OVER around AS silents,
                       count(*) FILTER (WHERE visit_label = 'person') OVER around AS people
                  FROM statio.sessions
                 WHERE ip_truncated IS NOT NULL AND started_at > ?::timestamptz - interval '30 days'
                WINDOW around AS (PARTITION BY site_id, ip_truncated ORDER BY started_at RANGE BETWEEN interval '30 days' PRECEDING AND interval '30 days' FOLLOWING)
            )
            UPDATE statio.sessions s SET visit_label = 'automation', visit_reasons = ARRAY['crowd']
              FROM seen WHERE seen.id = s.id AND seen.silent AND seen.visit_label <> 'automation' AND seen.silents > 10 AND seen.silents > seen.people * 5");
        $stmt->execute([$since]);
        return $stmt->rowCount();
    }

    private function label(string $which): int
    {
        return (int) $this->db->exec("
            WITH due AS (
                SELECT id, visitor_id, site_id, bot_signals, is_bot, network_type, channel, source, visit_reasons, device, os
                  FROM statio.sessions
                 WHERE {$which}
            ), hands AS (
                SELECT session_id FROM statio.behavior
                 WHERE session_id IN (SELECT id FROM due)
                 GROUP BY session_id
                HAVING sum(coalesce(clicks, 0) + coalesce(touches, 0) + coalesce(keystrokes, 0) + coalesce(mouse_distance_px, 0)::bigint + coalesce(scroll_depth, 0)
                           - coalesce(synthetic_events, 0)) > 0
                UNION
                SELECT session_id FROM statio.events WHERE session_id IN (SELECT id FROM due)
            ), buyers AS (
                SELECT DISTINCT s.visitor_id FROM statio.events e JOIN statio.sessions s ON s.id = e.session_id WHERE e.event_type = 'purchase'
            ), senders AS (
                SELECT DISTINCT site_id, source FROM statio.sessions WHERE channel = 'referral' AND visit_label = 'person'
            ), found AS (
                SELECT d.id, array_remove(ARRAY[
                           CASE WHEN (d.bot_signals->>'ua_bot_pattern')::int >= 100 THEN 'says_bot' END,
                           CASE WHEN b.visitor_id IS NOT NULL THEN 'order' END,
                           CASE WHEN d.bot_signals ?| ARRAY['client_webdriver','client_phantom','client_selenium','client_chrome_automation','client_headless_ua'] THEN 'driven_browser' END,
                           CASE WHEN d.network_type = 'cloud' THEN 'server_network' END,
                           CASE WHEN d.is_bot THEN 'bot_score' END,
                           CASE WHEN h.session_id IS NOT NULL THEN 'acted'
                                WHEN d.visit_reasons[1] = 'crowd' THEN 'crowd'
                                WHEN d.channel = 'search' AND d.os = 'Linux' AND d.device = 'computer' THEN 'linux_search'
                                WHEN d.channel IN ('search', 'ai', 'ads', 'social', 'email') OR f.source IS NOT NULL THEN 'came_by_link'
                                ELSE 'no_action' END
                       ], NULL) AS reasons
                  FROM due d
                  LEFT JOIN hands h ON h.session_id = d.id
                  LEFT JOIN buyers b ON b.visitor_id = d.visitor_id
                  LEFT JOIN senders f ON d.channel = 'referral' AND f.site_id = d.site_id AND f.source = d.source
            ), verdict AS (
                SELECT id, reasons, CASE WHEN reasons[1] IN ('order', 'acted') THEN 'person' WHEN reasons[1] = 'came_by_link' THEN 'likely' WHEN reasons[1] IN ('no_action', 'linux_search') THEN 'unclear' ELSE 'automation' END AS label
                  FROM found
            )
            UPDATE statio.sessions s SET visit_label = v.label, visit_reasons = v.reasons
              FROM verdict v
             WHERE v.id = s.id AND (s.visit_label, s.visit_reasons) IS DISTINCT FROM (v.label::varchar, v.reasons)");
    }

    /** @param callable(string):list<int|string|null> $work four values for one key */
    private function fill(string $keys, string $update, callable $work, int $step): int
    {
        $rows = 0;
        foreach (array_chunk($this->db->query($keys)->fetchAll(PDO::FETCH_COLUMN), $step) as $chunk) {
            $values = [];
            foreach ($chunk as $key) {
                array_push($values, $key, ...$work((string) $key));
            }
            $stmt = $this->db->prepare(sprintf($update, implode(',', array_fill(0, count($chunk), '(?::text, ?::text, ?::text, ?::text, ?::text)'))));
            $stmt->execute($values);
            $rows += $stmt->rowCount();
        }
        return $rows;
    }
}
