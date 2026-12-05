<?php

declare(strict_types=1);

// GET /admin/arrivals/recent: Recent arrivals' "Load more" (before=) and 60 s refresh (after=), as JSON.
admin_require_login();
require_once __DIR__ . '/_people.php';
require_once __DIR__ . '/_recent_arrivals.php';

$valid = static fn($d): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d) ? (string) $d : '';
$from = $valid($_GET['from'] ?? '') ?: date('Y-m-d');
$to   = $valid($_GET['to'] ?? '') ?: $from;
if ($to < $from) $to = $from;
if ((strtotime($to) - strtotime($from)) / 86400 > 92) $to = (new DateTime($from))->modify('+92 days')->format('Y-m-d');
$ds = $from . ' 00:00:00+07:00';
$de = (new DateTime($to . ' 00:00:00', new DateTimeZone('Asia/Ho_Chi_Minh')))->modify('+1 day')->format('Y-m-d H:i:s') . '+07:00';
recent_arrivals_json(Database::pdo(), recent_arrivals_filters($_GET, $ds, $de));
