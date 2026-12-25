<?php
// Real migration 2026_12_25_0001 on a throwaway MariaDB (or MySQL via RC_TEST_MYSQL_DIR): php app/tests/r_multiple_migration_test.php
require __DIR__ . '/rc_test_harness.php';
require_once __DIR__ . '/../includes/updater_core.php';

$file = __DIR__ . '/../migrations/2026_12_25_0001_trades_r_multiple_default_null.sql';
$run = function () use ($db, $file) {
    foreach (updaterSplitSql(file_get_contents($file)) as $st) { $s = $db->query($st); if ($s) $s->closeCursor(); }
};
$col = fn() => $db->query("SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_COMMENT FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'trades' AND COLUMN_NAME = 'r_multiple'")->fetch();
$sig = fn() => md5(json_encode($db->query('SELECT * FROM trades ORDER BY id')->fetchAll()));

foreach (['NOT NULL DEFAULT 0.00' => 'NO', 'NULL DEFAULT 0.00' => 'YES'] as $def => $wasNullable) {
    $db->exec('SET FOREIGN_KEY_CHECKS=0');
    $db->exec('DROP TABLE IF EXISTS trades');
    $db->exec('SET FOREIGN_KEY_CHECKS=1');
    $db->exec("CREATE TABLE trades (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, pair VARCHAR(30), r_multiple DECIMAL(10,2) $def COMMENT 'realised R', result VARCHAR(20)) $ENG");
    $db->exec("INSERT INTO trades (user_id, pair, r_multiple, result) VALUES (1,'BTCUSDT',0.00,'Win'),(1,'ETHUSDT',-1.00,'Loss'),(1,'SOLUSDT',2.35,'Win')");
    $before = $sig();
    $run();
    $c = $col();
    check("[$def] type kept", $c['COLUMN_TYPE'], 'decimal(10,2)');
    check("[$def] now nullable", $c['IS_NULLABLE'], 'YES');
    check("[$def] default is NULL", in_array($c['COLUMN_DEFAULT'], [null, 'NULL'], true), true);
    check("[$def] comment kept", $c['COLUMN_COMMENT'], 'realised R');
    check("[$def] no existing row changed (0.00 stays 0.00)", $sig(), $before);
    $db->exec("INSERT INTO trades (user_id, pair, result) VALUES (1,'ADAUSDT','Loss')");
    check("[$def] a new row without R stores NULL", $db->query("SELECT r_multiple FROM trades WHERE pair='ADAUSDT'")->fetchColumn(), null);
    $after = $sig();
    $run();
    check("[$def] second run is a no-op", [$sig(), $col()], [$after, $c]);
}

echo "r_multiple_migration_test.php: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
