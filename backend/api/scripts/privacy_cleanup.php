<?php
/**
 * The privacy policy's retention (src/PrivacyRetention.php): raw IPs older than 30 days, accounts deleted more than
 * 7 days ago (AccountPurge). Nothing changes until the owner turns it on.
 *
 *   php scripts/privacy_cleanup.php            # dry run: what a run would change
 *   php scripts/privacy_cleanup.php --apply    # run it once now (the backfill), whatever the setting
 *   php scripts/privacy_cleanup.php --enable   # the nightly job runs it from then on (--disable to stop)
 */
declare(strict_types=1);

$args = array_slice($argv, 1);
$envFile = __DIR__ . '/../.env';
if (file_exists($envFile)) {
    $vars = @parse_ini_file($envFile);
    if (is_array($vars)) {
        foreach ($vars as $key => $value) putenv("$key=$value");
    }
}
foreach (['Database', 'Cache', 'Request', 'R2Uploader', 'ImageProcessor', 'Invites', 'Uploads', 'AccountPurge', 'PrivacyRetention'] as $c) {
    require_once __DIR__ . '/../src/' . $c . '.php';
}

if (in_array('--enable', $args, true) || in_array('--disable', $args, true)) {
    PrivacyRetention::setEnabled(in_array('--enable', $args, true), 'privacy_cleanup.php');
    echo 'Nightly privacy retention: ' . (PrivacyRetention::enabled() ? 'ON' : 'off') . "\n";
    exit(0);
}

echo (in_array('--apply', $args, true) ? 'APPLY' : 'DRY RUN (nothing changed; --apply to run once)') . "\n";
echo 'Nightly job: ' . (PrivacyRetention::enabled() ? 'ON' : 'off (--enable to turn it on)') . "\n\n";
foreach (PrivacyRetention::report() as $what => $n) {
    printf("%-50s %8d\n", $what, $n);
}
if (!in_array('--apply', $args, true)) exit(0);
$t = microtime(true);
$done = PrivacyRetention::run();
echo "\nDone: " . json_encode($done) . sprintf(" in %.1f s\n", microtime(true) - $t);
