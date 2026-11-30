<?php
/**
 * One-off: flag the past arrivals that weren't people, so the dashboard and the city counts leave them out
 * (new ones are handled on arrival since 89569f371). Rows are kept, only payload.flag is set:
 *   - datacenter   a web arrival from a data centre / cloud / proxy network (ipinfo.io org, the same lists
 *                  as apps/web/api/_geo-core.mjs): Meta's link previewer, HostRoyale, M247, Byteplus...
 *   - ip_mismatch  placed "By IP" in a city of another country than the arrival's own country (CF-IPCountry)
 * Prints date, city, rule and network only: never an IP.
 *
 *   php scripts/flag_bot_arrivals.php                 # dry run: what would be flagged, nothing written
 *   php scripts/flag_bot_arrivals.php --apply         # write the flags
 *   --since=2026-11-01   arrivals from that date (default: 30 days ago)
 *
 * IPs go to ipinfo.io only (the service /api/geo already uses for every visitor; IPINFO_TOKEN if set).
 * Safe to rerun: rows already flagged are skipped.
 */

declare(strict_types=1);

$args  = array_slice($argv, 1);
$apply = in_array('--apply', $args, true);
$since = date('Y-m-d', strtotime('-30 days'));
foreach ($args as $a) {
    if (preg_match('/^--since=(\d{4}-\d{2}-\d{2})$/', $a, $m)) $since = $m[1];
}

$envFile = __DIR__ . '/../.env';
if (file_exists($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (preg_match('/^([A-Z0-9_]+)=(.*)$/', trim($line), $m) && getenv($m[1]) === false) putenv($m[1] . '=' . trim($m[2], "\"' "));
    }
}
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/Database.php';
$pdo = Database::pdo();

// Same lists as apps/web/api/_geo-core.mjs (DATACENTER_ASNS, DATACENTER_WORDS).
const DC_ASNS = ['AS16509','AS14618','AS8987','AS15169','AS396982','AS19527','AS8075','AS8068','AS150436','AS138699',
    'AS396986','AS45102','AS37963','AS132203','AS45090','AS24940','AS213230','AS16276','AS14061','AS63949','AS20473',
    'AS31898','AS51167','AS60781','AS28753','AS9009','AS212238','AS136787','AS62240','AS13335','AS209242','AS32934',
    'AS203020','AS136907','AS55990'];
const DC_WORDS = '/\b(amazon|aws|google cloud|microsoft azure|azure|byteplus|bytedance|alibaba|aliyun|tencent cloud|hetzner|ovh|digitalocean|linode|akamai connected cloud|vultr|choopa|oracle cloud|contabo|leaseweb|m247|datacamp|cdn77|clouvider|hostroyale|huawei cloud|nordvpn|expressvpn|surfshark|proton ?vpn|mullvad|hosting|data ?cent(er|re)|colocation|vps|server)\b/i';

function orgOf(string $ip): ?string
{
    static $cache = [];
    if (array_key_exists($ip, $cache)) return $cache[$ip];
    $token = getenv('IPINFO_TOKEN');
    $ctx = stream_context_create(['http' => ['timeout' => 5, 'header' => "Accept: application/json\r\nUser-Agent: HiladsGeoCheck/1.0\r\n"]]);
    $raw = @file_get_contents('https://ipinfo.io/' . rawurlencode($ip) . '/json' . ($token ? '?token=' . rawurlencode($token) : ''), false, $ctx);
    usleep(150000);
    $d = $raw ? json_decode($raw, true) : null;
    return $cache[$ip] = is_array($d) && isset($d['org']) ? (string) $d['org'] : null;
}

function isDatacenter(string $org): bool
{
    $asn = strtoupper(strtok($org, ' ') ?: '');
    return in_array($asn, DC_ASNS, true) || preg_match(DC_WORDS, $org) === 1;
}

$st = $pdo->prepare("
    SELECT m.id, m.created_at, m.platform, m.country, m.ip_address, m.payload->>'how' AS how,
           ch.name AS city, c.country AS city_country
    FROM messages m
    JOIN channels ch ON ch.id = m.channel_id
    LEFT JOIN cities c ON c.channel_id = m.channel_id
    WHERE m.type = 'system' AND m.event = 'join' AND m.created_at >= ?::timestamptz
      AND (m.payload IS NULL OR m.payload->>'flag' IS NULL)
      AND (m.platform = 'web' OR m.payload->>'how' = 'ip')
    ORDER BY m.created_at
");
$st->execute([$since]);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

echo "Arrivals since {$since}: " . count($rows) . " to check (web, or placed by IP). " . ($apply ? 'APPLY' : 'Dry run (add --apply).') . "\n\n";

$flags = [];
$lookups = 0;
foreach ($rows as $r) {
    $flag = null;
    $why = '';
    $ip = (string) ($r['ip_address'] ?? '');
    if ($r['platform'] === 'web' && filter_var($ip, FILTER_VALIDATE_IP)) {
        $org = orgOf($ip);
        $lookups++;
        // Cloudflare is also iCloud Private Relay and WARP (people): never flagged.
        $relay = in_array(strtoupper(strtok((string) $org, ' ') ?: ''), ['AS13335', 'AS209242'], true);
        if ($org !== null && !$relay && isDatacenter($org)) { $flag = 'datacenter'; $why = $org; }
    }
    if ($flag === null && $r['how'] === 'ip' && $r['country'] && $r['city_country']
        && strtoupper($r['country']) !== strtoupper($r['city_country'])) {
        $flag = 'ip_mismatch';
        $why = "from {$r['country']}, city in {$r['city_country']}";
    }
    if ($flag === null) continue;
    $flags[] = [$r['id'], $flag];
    printf("  %s  %-14s %-18s %-11s %s\n", substr((string) $r['created_at'], 0, 16), $r['platform'], mb_strimwidth((string) $r['city'], 0, 18), $flag, $why);
}

$by = array_count_values(array_column($flags, 1));
echo "\n" . count($flags) . " to flag (" . ($by['datacenter'] ?? 0) . " datacenter, " . ($by['ip_mismatch'] ?? 0) . " ip_mismatch). {$lookups} ipinfo lookups.\n";

if ($apply && $flags) {
    $up = $pdo->prepare("UPDATE messages SET payload = coalesce(payload, '{}'::jsonb) || jsonb_build_object('flag', ?::text) WHERE id = ?");
    $pdo->beginTransaction();
    foreach ($flags as [$id, $flag]) $up->execute([$flag, $id]);
    $pdo->commit();
    echo "Flagged. They now show \"not counted\" in Admin › Arrivals and are left out of the dashboard.\n";
}
