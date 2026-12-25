<?php

declare(strict_types=1);

namespace Statio\Storage;

use PDO;

final class SessionRepository
{
    public function __construct(private readonly PDO $db) {}

    /**
     * Upsert by (site_id, session_token). On first insert, landing fields and
     * UTM are written. Returns session id.
     *
     * @param array<string,mixed> $session  Keys: session_token, visitor_id, site_id,
     *   landing_page, referrer, referrer_domain, utm_source, utm_medium, utm_campaign,
     *   utm_term, utm_content, ip_truncated, user_agent, bot_score, is_bot, bot_signals.
     */
    public function upsert(array $session): int
    {
        // On conflict we also patch UTM/ad fields when the new pageview's URL
        // carries attribution that the existing session lacks (e.g., visitor
        // arrived direct, then clicked an ad within the 30-min session window).
        // COALESCE keeps the first-touch value where one exists; new data only
        // fills previously-NULL columns.
        $stmt = $this->db->prepare(
            'INSERT INTO statio.sessions (
                session_token, visitor_id, site_id,
                landing_page, referrer, referrer_domain,
                utm_source, utm_medium, utm_campaign, utm_term, utm_content,
                ad_platform, ad_network, ad_placement,
                click_id, click_id_type,
                ad_matchtype, ad_device, ad_creative,
                ip_truncated, user_agent, bot_score, is_bot, bot_signals,
                language, timezone, screen_class
             ) VALUES (
                :session_token, :visitor_id, :site_id,
                :landing_page, :referrer, :referrer_domain,
                :utm_source, :utm_medium, :utm_campaign, :utm_term, :utm_content,
                :ad_platform, :ad_network, :ad_placement,
                :click_id, :click_id_type,
                :ad_matchtype, :ad_device, :ad_creative,
                :ip_truncated, :user_agent, :bot_score, :is_bot, :bot_signals,
                :language, :timezone, :screen_class
             )
             ON CONFLICT (site_id, session_token) DO UPDATE SET
                last_activity_at = NOW(),
                duration_seconds = EXTRACT(EPOCH FROM (NOW() - statio.sessions.started_at))::int,
                utm_source   = COALESCE(statio.sessions.utm_source,   EXCLUDED.utm_source),
                utm_medium   = COALESCE(statio.sessions.utm_medium,   EXCLUDED.utm_medium),
                utm_campaign = COALESCE(statio.sessions.utm_campaign, EXCLUDED.utm_campaign),
                utm_term     = COALESCE(statio.sessions.utm_term,     EXCLUDED.utm_term),
                utm_content  = COALESCE(statio.sessions.utm_content,  EXCLUDED.utm_content),
                ad_platform  = COALESCE(statio.sessions.ad_platform,  EXCLUDED.ad_platform),
                ad_network   = COALESCE(statio.sessions.ad_network,   EXCLUDED.ad_network),
                ad_placement = COALESCE(statio.sessions.ad_placement, EXCLUDED.ad_placement),
                -- First touch, for the same reason as the utm columns above: the click that
                -- brought this visitor is the one that paid, not the empty URL of a later pageview.
                click_id      = COALESCE(statio.sessions.click_id,      EXCLUDED.click_id),
                click_id_type = COALESCE(statio.sessions.click_id_type, EXCLUDED.click_id_type),
                ad_matchtype  = COALESCE(statio.sessions.ad_matchtype,  EXCLUDED.ad_matchtype),
                ad_device     = COALESCE(statio.sessions.ad_device,     EXCLUDED.ad_device),
                ad_creative   = COALESCE(statio.sessions.ad_creative,   EXCLUDED.ad_creative)
             RETURNING id'
        );

        $stmt->execute([
            'session_token'   => $session['session_token'],
            'visitor_id'      => $session['visitor_id'],
            'site_id'         => $session['site_id'],
            'landing_page'    => $session['landing_page']    ?? null,
            'referrer'        => $session['referrer']        ?? null,
            'referrer_domain' => $session['referrer_domain'] ?? null,
            'utm_source'      => $session['utm_source']      ?? null,
            'utm_medium'      => $session['utm_medium']      ?? null,
            'utm_campaign'    => $session['utm_campaign']    ?? null,
            'utm_term'        => $session['utm_term']        ?? null,
            'utm_content'     => $session['utm_content']     ?? null,
            'ad_platform'     => $session['ad_platform']     ?? null,
            'ad_network'      => $session['ad_network']      ?? null,
            'ad_placement'    => $session['ad_placement']    ?? null,
            'click_id'        => $session['click_id']        ?? null,
            'click_id_type'   => $session['click_id_type']   ?? null,
            'ad_matchtype'    => $session['ad_matchtype']    ?? null,
            'ad_device'       => $session['ad_device']       ?? null,
            'ad_creative'     => $session['ad_creative']     ?? null,
            'ip_truncated'    => $session['ip_truncated']    ?? null,
            'user_agent'      => $session['user_agent']      ?? null,
            'bot_score'       => $session['bot_score']       ?? 0,
            'is_bot'          => ($session['is_bot'] ?? false) ? 't' : 'f',
            'bot_signals'     => isset($session['bot_signals']) ? json_encode($session['bot_signals']) : null,
            'language'        => $session['language']        ?? null,
            'timezone'        => $session['timezone']        ?? null,
            'screen_class'    => $session['screen_class']    ?? null,
        ]);

        return (int) $stmt->fetchColumn();
    }
}
