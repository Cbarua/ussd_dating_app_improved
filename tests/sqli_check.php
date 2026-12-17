<?php
/*
 * SQL injection regression check for sub_notify.php (the subscription callback).
 *
 *   php [-d mysqli.default_port=N] tests/sqli_check.php
 *
 * Uses the DB in .env, which MUST be a throwaway one: DB_NAME has to contain "test"
 * and APP_MAINTENANCE must be on (no username SMS goes out). It writes and deletes
 * rows whose address starts with "tel:sqlitest-". Exit code 0 = all checks passed.
 */
define('ALLOW_MAINTENANCE_RUN', true);
$root = dirname(__DIR__);
@mkdir($root . '/log');   # app/logger.php needs it before config.php connects
require $root . '/app/config.php';

if (stripos(app['db_name'], 'test') === false || !filter_var($_ENV['APP_MAINTENANCE'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
    fwrite(STDERR, "Refusing to run: needs DB_NAME containing 'test' and APP_MAINTENANCE on in .env\n");
    exit(2);
}

$t = app['user_table'];
$port = 18000 + getmypid() % 1000;
$server = proc_open(
    [PHP_BINARY, '-d', 'mysqli.default_port=' . ini_get('mysqli.default_port'), '-S', "127.0.0.1:$port", '-t', $root],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes
);
usleep(500000);

function callback($subscriberId, $status, $timeStamp = '20261102120000') {
    global $port;
    $body = json_encode(['applicationId' => app['app_id'], 'subscriberId' => $subscriberId, 'status' => $status,
        'timeStamp' => $timeStamp, 'version' => '1.0', 'frequency' => 'monthly']);
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: application/json',
        'content' => $body, 'ignore_errors' => true]]);
    file_get_contents("http://127.0.0.1:$port/sub_notify.php", false, $ctx);
    usleep(300000);   # multi_query's stacked statements can still be running after the response
}

function row($address) {
    global $mysqli, $t;
    return $mysqli->execute_query("SELECT address, sub_status, sub_date, username FROM $t WHERE address = ?", [$address])->fetch_assoc();
}

$fails = 0;
function check($ok, $what) {
    global $fails;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    $fails += $ok ? 0 : 1;
}

$mysqli->query("DELETE FROM $t WHERE address LIKE 'tel:sqlitest-%'");

# Normal callbacks: new + existing subscriber, REGISTERED + UNREGISTERED
callback('sqlitest-n1', 'REGISTERED');
$r = row('tel:sqlitest-n1');
check($r && $r['sub_status'] === 'REGISTERED' && $r['sub_date'] === '2026-11-02' && preg_match('/^\d{5}$/', (string) $r['username']), 'new REGISTERED inserts row with 5-digit username');
$username = $r['username'] ?? null;
callback('sqlitest-n1', 'REGISTERED', '20261103000000');
$r = row('tel:sqlitest-n1');
check($r && $r['sub_date'] === '2026-11-03' && $r['username'] === $username, 'existing REGISTERED updates sub_date, keeps username');
callback('sqlitest-n1', 'UNREGISTERED', '20261104000000');
$r = row('tel:sqlitest-n1');
check($r && $r['sub_status'] === 'UNREGISTERED' && $r['sub_date'] === '2026-11-04' && $r['username'] === $username, 'existing UNREGISTERED updates status, keeps username');
callback('sqlitest-n2', 'UNREGISTERED');
$r = row('tel:sqlitest-n2');
check($r && $r['sub_status'] === 'UNREGISTERED' && $r['username'] === null, 'new UNREGISTERED inserts row without username');
$masked = 'sqlitest-A#3B%2F+x/y=';
callback($masked, 'REGISTERED');
check((bool) row("tel:$masked"), 'masked id with # % + / = is stored as-is');

# Injection: each payload tries to delete the sentinel row via a stacked query
$kill = "DELETE FROM $t WHERE address = 'tel:sqlitest-sentinel';#";
$payloads = [
    'status payload on INSERT path (new subscriber)' => ['sqlitest-p1', "R','2026-11-02');$kill"],
    'status payload on UPDATE path (existing subscriber)' => ['sqlitest-n2', "R' WHERE address = 'tel:sqlitest-n2';$kill"],
    'subscriberId payload' => ["sqlitest-p3';$kill", 'REGISTERED'],
];
foreach ($payloads as $what => [$subscriberId, $status]) {
    $mysqli->query("INSERT IGNORE INTO $t (address, sub_status) VALUES ('tel:sqlitest-sentinel', 'REGISTERED')");
    callback($subscriberId, $status);
    check((bool) row('tel:sqlitest-sentinel'), "$what does not run");
}
check((bool) row("tel:sqlitest-p3';$kill"), 'subscriberId payload is stored as a literal address');

$mysqli->query("DELETE FROM $t WHERE address LIKE 'tel:sqlitest-%'");
proc_terminate($server);
echo $fails ? "$fails check(s) FAILED\n" : "all checks passed\n";
exit($fails ? 1 : 0);
