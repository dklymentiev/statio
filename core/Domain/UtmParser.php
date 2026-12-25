<?php

declare(strict_types=1);

namespace Statio\Domain;

/**
 * Extracts UTM parameters from a URL's query string.
 * Returns array with keys: source, medium, campaign, term, content.
 * Missing keys are null.
 *
 * Click-ID fallback: when explicit utm_source is absent but a known ad-platform
 * click identifier is present (gclid, fbclid, ttclid, msclkid, twclid, li_fat_id,
 * gbraid, wbraid), source and medium are inferred (e.g. google/cpc). This
 * mirrors GA4 behavior so paid traffic doesn't collapse into direct/organic.
 */
final class UtmParser
{
    private const KEYS = ['source', 'medium', 'campaign', 'term', 'content'];

    /**
     * Click-ID → (utm_source, utm_medium, normalized ad_platform) table. Order
     * doesn't matter — first match wins. Keep param names lowercase; URL params
     * are case-sensitive per RFC 3986 but ad platforms emit these as lowercase.
     *
     * The third column is a normalized platform code (not free-text like
     * utm_source) so dashboards can group traffic reliably regardless of how
     * marketers label utm_source.
     *
     * @var array<string,array{0:string,1:string,2:string}>
     */
    private const CLICK_ID_MAP = [
        'gclid'      => ['google',   'cpc', 'google_ads'],
        'gbraid'     => ['google',   'cpc', 'google_ads'],  // iOS Safari fallback
        'wbraid'     => ['google',   'cpc', 'google_ads'],  // iOS app fallback
        'fbclid'     => ['facebook', 'cpc', 'meta_ads'],
        'ttclid'     => ['tiktok',   'cpc', 'tiktok_ads'],
        'msclkid'    => ['bing',     'cpc', 'bing_ads'],
        'twclid'     => ['twitter',  'cpc', 'x_ads'],
        'li_fat_id'  => ['linkedin', 'cpc', 'linkedin_ads'],
    ];

    /**
     * Google Ads {network} ValueTrack macro → human-readable ad_network code.
     * Documented values at https://support.google.com/google-ads/answer/6305348.
     *
     * @var array<string,string>
     */
    private const GOOGLE_NETWORK_MAP = [
        'g'  => 'search',
        'd'  => 'display',
        's'  => 'partners',
        'v'  => 'video',
        'u'  => 'youtube',
        'ss' => 'shopping',
    ];

    /** @param array<string,?string> $utm */
    private static function taggedAsAd(array $utm): bool
    {
        return $utm['medium'] !== null
            ? preg_match('/paid|cpc|cpm|ppc|\bads?\b/i', $utm['medium']) === 1
            : $utm['campaign'] !== null;
    }

    /**
     * @return array{
     *   source:?string, medium:?string, campaign:?string, term:?string, content:?string,
     *   ad_platform:?string, ad_network:?string, ad_placement:?string,
     *   click_id:?string, click_id_type:?string,
     *   ad_matchtype:?string, ad_device:?string, ad_creative:?string
     * }
     */
    public function parse(?string $url): array
    {
        $result = array_fill_keys(self::KEYS, null);
        $result['ad_platform']  = null;
        $result['ad_network']   = null;
        $result['ad_placement'] = null;
        // The click id is the only thing here that identifies ONE click rather than a
        // grouping of them, so it is what reaches the individual ad and the only key an
        // ad platform accepts for a conversion reported later, from a webhook, with no
        // browser present (migration 017).
        $result['click_id']      = null;
        $result['click_id_type'] = null;
        // Below the ad group: how the query matched, what device it came from, and which ad it was
        // (migration 018). All three arrive as the platform spells them and are stored that way.
        $result['ad_matchtype'] = null;
        $result['ad_device']    = null;
        $result['ad_creative']  = null;
        if (!$url) {
            return $result;
        }

        $query = parse_url($url, PHP_URL_QUERY);
        if (!$query) {
            return $result;
        }

        parse_str($query, $params);
        foreach (self::KEYS as $key) {
            $k = 'utm_' . $key;
            if (!empty($params[$k])) {
                // The widths of the columns: a longer value would cost the whole visit.
                $result[$key] = mb_substr((string) $params[$k], 0, in_array($key, ['source', 'medium'], true) ? 128 : 255);
            }
        }

        // Click-ID fallback. Only fire when utm_source wasn't provided
        // explicitly -- manual UTM tagging always wins, because the marketer
        // may have deliberately overridden the inferred source.
        // Note: ad_platform is normalized (google_ads vs free-text 'google')
        // and ALWAYS populated from the click-id, even if utm_source was set
        // manually, so dashboards have a stable grouping key.
        foreach (self::CLICK_ID_MAP as $param => [$src, $med, $platform]) {
            if (!empty($params[$param])) {
                // Facebook puts fbclid on every outgoing link, a friend's post included. It is an ad
                // only when the advertiser's own tags say so.
                if ($param === 'fbclid' && empty($params['utm_platform']) && !self::taggedAsAd($result)) {
                    $med = 'social';
                    $platform = null;
                }
                if ($result['source'] === null) $result['source'] = $src;
                if ($result['medium'] === null) $result['medium'] = $med;
                if ($result['ad_platform'] === null) $result['ad_platform'] = $platform;
                // Kept whatever the inference decided: a marketer's manual utm_source
                // overrides the inferred one, but it says nothing about which click this
                // was, so the value is recorded either way. The map's order is the
                // priority, and the break makes it first-wins -- migration 017's backfill
                // resolves a URL carrying two of them the same way.
                $result['click_id']      = mb_substr((string) $params[$param], 0, 512);
                $result['click_id_type'] = $param;
                break;
            }
        }
        // gad_source=1 is Google's newer auto-tagging marker (added 2023+).
        // It appears alongside gclid but also on iOS/Safari where gclid may
        // be absent. Treat it as a google/cpc hint.
        if (!empty($params['gad_source'])) {
            if ($result['source'] === null)      $result['source'] = 'google';
            if ($result['medium'] === null)      $result['medium'] = 'cpc';
            if ($result['ad_platform'] === null) $result['ad_platform'] = 'google_ads';
        }

        // Enrich utm_campaign from gad_campaignid when the marketer didn't
        // set utm_campaign manually. The numeric id is less readable than a
        // name but still lets the dashboard group spend per campaign; join
        // with a name table later if desired.
        if ($result['campaign'] === null && !empty($params['gad_campaignid'])) {
            $result['campaign'] = mb_substr((string) $params['gad_campaignid'], 0, 255);
        }

        // ad_network: prefer explicit `network` param (Google Ads {network}
        // ValueTrack) then map one-char code to readable label; fall back to
        // an explicit `ad_network` URL override for other platforms.
        if (!empty($params['network'])) {
            $code = strtolower((string) $params['network']);
            $result['ad_network'] = self::GOOGLE_NETWORK_MAP[$code] ?? mb_substr($code, 0, 16);
        } elseif (!empty($params['ad_network'])) {
            $result['ad_network'] = mb_substr((string) $params['ad_network'], 0, 16);
        }

        // ad_placement: free-form custom tag. Use short `splc` to dodge
        // collisions with vendor-specific `placement` macros on other platforms.
        if (!empty($params['splc'])) {
            $result['ad_placement'] = mb_substr((string) $params['splc'], 0, 255);
        } elseif (!empty($params['ad_placement'])) {
            $result['ad_placement'] = mb_substr((string) $params['ad_placement'], 0, 255);
        }

        // matchtype / device / creative. Google's ValueTrack names them exactly like this and the
        // advertiser chooses the parameter names anyway, so the plain name is the one to read; the
        // ad_* spellings are accepted as an explicit override for a platform that collides.
        //
        // No normalisation, deliberately. Google sends e/p/b and m/c/t, other platforms send words,
        // and inventing one vocabulary here means translating everyone else's into it inside the
        // ingest path, where a wrong guess is silent and cannot be undone. Display maps them; the row
        // keeps what arrived.
        foreach ([
            'ad_matchtype' => ['matchtype', 'ad_matchtype'],
            'ad_device'    => ['device', 'ad_device'],
            'ad_creative'  => ['creative', 'ad_creative', 'creativeid'],
        ] as $key => $candidates) {
            foreach ($candidates as $param) {
                if (!empty($params[$param])) {
                    $result[$key] = mb_substr((string) $params[$param], 0, $key === 'ad_creative' ? 64 : 16);
                    break;
                }
            }
        }

        // Manual platform override (for affiliate / custom networks not
        // covered by the click-id map).
        if (!empty($params['utm_platform'])) {
            $result['ad_platform'] = mb_substr((string) $params['utm_platform'], 0, 32);
        }

        return $result;
    }
}
