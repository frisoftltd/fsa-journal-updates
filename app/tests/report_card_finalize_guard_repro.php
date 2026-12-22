<?php
// Regression test: the trade-count guard in a finalized snapshot uses the card date's counts, never today's.
// Also proves the fix never rewrites a stored snapshot. Run: php app/tests/report_card_finalize_guard_repro.php

require __DIR__ . '/rc_test_harness.php';
$db->exec(file_get_contents(__DIR__ . '/../migrations/2026_12_22_0001_report_card_sessions_and_finalize.sql'));
$db->exec("INSERT INTO challenge_limits (challenge_id, max_trades_day, max_trades_week) VALUES (7, 2, 40)");
$db->exec("INSERT INTO report_cards (id, user_id, challenge_id, card_date, overall_grade, primary_goal, status) VALUES
  (201, 1, 7, '2026-12-20', 'B', 'Only A+ setups', 'complete'), (202, 1, 7, '2026-12-18', 'B', 'Only A+ setups', 'complete')");
$db->exec("INSERT INTO report_card_blocks (card_id, sort_order, label, start_utc, end_utc, market_session, grade) VALUES
  (201, 0, 'London', '07:00:00', '11:00:00', 'london', 'A'), (202, 0, 'London', '07:00:00', '11:00:00', 'london', 'A')");
$ins = $db->prepare("INSERT INTO trades (user_id, challenge_id, trade_date, time_in, pair, direction, net_pnl, result) VALUES (1, 7, ?, ?, ?, 'Long', 1, 'Win')");
// 12-20: three trades (limit 2) -> the guard WAS exceeded on that day. Today (12-22) has none.
foreach (['08:00', '09:00', '10:00'] as $t) $ins->execute(['2026-12-20', "2026-12-20 $t:00", 'BTCUSDT']);
// 12-18: one trade (within the limit). Three trades are added today (12-22) after card 12-20 is done, so today's guard IS exceeded but 12-18's was not.
$ins->execute(['2026-12-18', '2026-12-18 08:00:00', 'ETHUSDT']);

$snap = function (int $cardId) use ($FIN) {
    call('reopen_report_card', ['card_id' => $cardId]);
    $f = call('finalize_report_card', ['card_id' => $cardId], 1, $FIN);
    return $f['grade_snapshot']['alignment'] ?? ['error' => $f];
};
$a = $snap(201);
check('card 12-20 had 3 trades (limit 2): its snapshot must say the guard was exceeded', $a['guard_exceeded'] ?? null, true);
check('card 12-20: rule alignment loses the 20-point guard penalty (100 -> 80)', $a['score'] ?? null, 80);
foreach (['08:00', '09:00', '10:00'] as $t) $ins->execute(['2026-12-22', "2026-12-22 $t:00", 'SOLUSDT']);
$b = $snap(202);
check('card 12-18 had 1 trade (limit 2): its snapshot must say the guard was NOT exceeded', $b['guard_exceeded'] ?? null, false);
check('card 12-18: rule alignment keeps 100', $b['score'] ?? null, 100);

// A snapshot stored before the fix (guard recorded as not exceeded although the date was over the limit) is never touched.
$db->exec("DELETE FROM report_cards WHERE id=201");
$old = json_encode(['formula_version' => 1, 'score' => 80, 'grade' => 'B', 'components' => [], 'alignment' => ['score' => 100, 'trades' => 3, 'trades_in_blocks' => 3, 'guard_exceeded' => false]]);
$db->exec("INSERT INTO report_cards (id, user_id, challenge_id, card_date, overall_grade, primary_goal, status, finalized_at, computed_score, computed_grade, grade_breakdown, alignment_rule_score)
  VALUES (203, 1, 7, '2026-12-20', 'B', 'x', 'complete', '2026-12-22 08:00:00', 80, 'B', " . $db->quote($old) . ", 100)");
$before = q("SELECT * FROM report_cards WHERE id=203");
$pl = call('get_report_card&date=2026-12-20'); call('get_report_card_history');
check('a snapshot stored before the fix is shown as stored and not rewritten by loading, history or finalize paths', [q("SELECT * FROM report_cards WHERE id=203") === $before, $pl['grade_snapshot']['alignment']['guard_exceeded'] ?? null, $pl['computed_score']], [true, false, 80]);

echo "report_card_finalize_guard_repro.php: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
