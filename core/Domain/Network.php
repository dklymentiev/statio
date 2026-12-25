<?php

declare(strict_types=1);

namespace Statio\Domain;

use MaxMind\Db\Reader;

/**
 * Whose network a visit came from and what kind it is, from the shortened address.
 *
 * The name comes from the DB-IP ASN Lite file. The kind is ours: a list of large networks, then
 * words in the name, then an honest null. It says how people are connected, never who they are.
 */
final class Network
{
    public const MOBILE       = 'mobile';
    public const HOME         = 'home';
    public const ORGANIZATION = 'organization';
    public const CLOUD        = 'cloud';
    public const RELAY        = 'relay';   // VPNs, private relays, CDNs that carry people's traffic

    /** Networks whose name misleads or says nothing. */
    private const KNOWN = [
        // Verizon Wireless is filed as "Verizon Business", AT&T Mobility as "AT&T Enterprises".
        6167 => self::MOBILE, 22394 => self::MOBILE, 20057 => self::MOBILE, 21928 => self::MOBILE,
        55836 => self::MOBILE, 45609 => self::MOBILE, 23693 => self::MOBILE, 29465 => self::MOBILE,
        // Visitors behind these act like people: iCloud Private Relay, WARP and VPN exits.
        13335 => self::RELAY, 54113 => self::RELAY, 36183 => self::RELAY, 212238 => self::RELAY,
        60068 => self::RELAY, 9009 => self::RELAY, 62240 => self::RELAY, 141039 => self::RELAY,
        // The other Fastly network is crawlers only.
        394192 => self::CLOUD,
        // Office traffic leaves through a security service.
        22616 => self::ORGANIZATION, 55256 => self::ORGANIZATION, 13150 => self::ORGANIZATION,
        7018 => self::HOME, 701 => self::HOME, 5650 => self::HOME, 6079 => self::HOME, 209 => self::HOME,
        14593 => self::HOME, 16591 => self::HOME, 19165 => self::HOME, 8452 => self::HOME, 30600 => self::HOME,
        53735 => self::CLOUD, 398781 => self::CLOUD, 64267 => self::CLOUD, 139341 => self::CLOUD, 55960 => self::CLOUD,
        62874 => self::CLOUD, 53667 => self::CLOUD, 32934 => self::CLOUD, 13238 => self::CLOUD, 140577 => self::CLOUD,
    ];

    /** Tried in this order; the first word found decides. */
    private const WORDS = [
        self::ORGANIZATION => 'universit|college|school|academ|hospital|health|medical|clinic|\bbank|insurance|government|ministry|county|\bcity of|state of|department|library|zscaler|netskope',
        self::CLOUD        => 'amazon|google|microsoft|alibaba|tencent|aceville|oracle|digitalocean|linode|hetzner|\bovh|contabo|vultr|choopa|hosting|hostinger|hostpapa|hostroyale|\bhost|cloud|datacenter|data center|server|colo\b|colocation|leaseweb|netcup|sakura internet|scaleway|ionos|logicweb|facebook|yandex|bytedance|huawei|apple inc|akamai|fastly|\bcdn',
        self::RELAY        => '\bvpn|proxy|mullvad|nordvpn|surfshark|proton ag',
        self::MOBILE       => 'mobile|wireless|cellular|cellco|\bgsm|\bmtn\b|seluler',
        self::HOME         => 'comcast|charter|\bcox\b|telecom|telekom|telecomm|telco|telia|telefonica|telefônica|telenor|telstra|\btelus|telmex|chinanet|china unicom|vodafone|orange|\bcable|cablevision|broadband|breezeline|fiber|fibre|communications|comunica|communication|virgin media|british tel|rogers|bell canada|shaw|suddenlink|mediacom|windstream|\bisp\b|internet service|internet a\.?s|\bsfr\b|free sas|\bkpn\b|\bkddi\b|digi |viettel|vnpt|\bfpt\b|metronet|fastweb|versatel|sky uk|claro|uninet|iletisim|jio|airtel|sanchar|maroc|etisalat',
    ];

    private ?Reader $reader = null;

    public function __construct(string $dbPath)
    {
        try {
            $this->reader = is_readable($dbPath) ? new Reader($dbPath) : null;
        } catch (\Throwable) {
            // A broken file means "not known yet", exactly like a missing one.
        }
    }

    public function isAvailable(): bool
    {
        return $this->reader !== null;
    }

    /** @return array{asn:?int, name:?string, type:?string} */
    public function lookup(string $address): array
    {
        try {
            $r = $this->reader?->get($address);
        } catch (\Throwable) {
            $r = null;
        }
        $asn  = isset($r['autonomous_system_number']) ? (int) $r['autonomous_system_number'] : null;
        $name = isset($r['autonomous_system_organization']) ? mb_substr(trim((string) $r['autonomous_system_organization']), 0, 128) : null;
        return ['asn' => $asn, 'name' => $name ?: null, 'type' => self::type($asn, $name)];
    }

    public static function type(?int $asn, ?string $name): ?string
    {
        if ($asn !== null && isset(self::KNOWN[$asn])) {
            return self::KNOWN[$asn];
        }
        foreach ($name === null ? [] : self::WORDS as $type => $words) {
            if (preg_match("/{$words}/iu", $name) === 1) {
                return $type;
            }
        }
        return null;
    }
}
