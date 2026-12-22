<?php
// get_report_card_review over real HTTP (php -S, network functions disabled) against a throwaway DB. Never touches a live DB.
// Run: php app/tests/report_card_review_controller_test.php   (HYRO_TEST_MARIADB_BIN / RC_TEST_MYSQL_DIR as in report_card_controller_test.php)

$RC_PHP_ARGS = ['-d', 'allow_url_fopen=0', '-d', 'disable_functions=curl_init,curl_exec,curl_multi_init,fsockopen,pfsockopen,stream_socket_client,socket_create,exec,shell_exec,system,passthru,proc_open'];
require __DIR__ . '/rc_test_harness.php';

$db->exec(file_get_contents(__DIR__ . '/../migrations/2026_12_22_0001_report_card_sessions_and_finalize.sql'));
$db->exec("INSERT INTO challenge_limits (challenge_id, max_trades_day, max_trades_week) VALUES (7, 2, 40)");
$db->exec("INSERT INTO report_card_mantras (id, user_id, text, sort_order) VALUES (1, 1, 'Wait for the close', 0), (2, 1, 'Stop is sacred', 1)");
$db->exec("INSERT INTO report_cards (id, user_id, challenge_id, card_date, overall_grade, primary_goal, changes_needed, status) VALUES
  (101, 1, 7, '2026-12-20', 'B', 'Only A+ setups', 'Wait for the 15m close.', 'complete'),
  (102, 1, 7, '2026-12-21', NULL, 'Wait for the 15m close', 'wait for the 15M close', 'complete'),
  (103, 1, 7, '2026-12-19', NULL, NULL, NULL, 'draft')");
$db->exec("INSERT INTO report_card_blocks (card_id, sort_order, label, start_utc, end_utc, market_session, grade) VALUES
  (101, 0, 'London', '07:00:00', '11:00:00', 'london', 'A'), (102, 0, 'London', '07:00:00', '11:00:00', 'london', 'C'), (103, 0, 'London', '07:00:00', '11:00:00', 'london', NULL)");
function tradesSig(): string { return md5(json_encode(q("SELECT * FROM trades ORDER BY id"))); }
function allSig(): string { return md5(sigReport() . tradesSig() . json_encode(q("SELECT * FROM report_card_mantras ORDER BY id")) . json_encode(q("SELECT * FROM challenge_limits"))); }
function review(int $cardId, int $uid = 1): array { return call('get_report_card_review', ['card_id' => $cardId], $uid); }
$texts = fn(array $list) => implode(' | ', array_column($list, 'text'));

// ============ The server really cannot reach the network ============
$probe = json_decode((string)file_get_contents("http://127.0.0.1:$port/?rcprobe=1"), true);
check('test server has curl, fsockopen and url fopen switched off', $probe, ['curl' => false, 'fsockopen' => false, 'url_fopen' => false]);

// ============ 1. Empty draft ============
$sig0 = allSig();
$cardsBefore = (int)q("SELECT COUNT(*) c FROM report_cards")[0]['c'];
$e = review(103);
check('empty draft: review runs without error and says where its data comes from', [isset($e['error']), $e['computed_from'], $e['locked']], [false, 'Computed from your current data', false]);
$nf = $texts($e['not_filled']);
$all = true; foreach (['Primary goal', 'What I learned', 'Changes I need to make', 'Easiest money trade', 'Overview', 'Wins', 'Morning temperature', 'Sleep quality', 'Overall grade (yours)'] as $f) $all = $all && str_contains($nf, $f);
check('empty draft: every empty field is named', $all, true);
check('empty draft: the ungraded block and both unticked mantras are named', [str_contains($nf, 'Grade for block "London" (09:00-13:00)'), str_contains($nf, 'Mantra not ticked: "Wait for the close"'), str_contains($nf, 'Mantra not ticked: "Stop is sacred"')], [true, true, true]);
check('empty draft: no earlier finalized days, so no comparison section and no error', $e['compared'], null);
check('empty draft: a live-preview note, a next action, nothing written', [$e['summary']['grade_source'], $e['next_action'] !== null, allSig() === $sig0 && (int)q("SELECT COUNT(*) c FROM report_cards")[0]['c'] === $cardsBefore], ['live', true, true]);

// ============ 2. Five runs, same output, no limit, no outside service ============
$runs = []; for ($i = 0; $i < 5; $i++) $runs[] = json_encode(review(103));
check('five runs return the same output and none hits a limit', [count(array_unique($runs)), str_contains($runs[4], 'limit') && str_contains($runs[4], 'AI reviews')], [1, false]);
check('no AI review row was created and nothing was written', [(int)q("SELECT COUNT(*) c FROM report_card_ai_reviews")[0]['c'], allSig() === $sig0], [0, true]);
$ai = call('run_ai_review', ['card_id' => 103]);
check('the existing AI review is untouched: still refuses a draft, still needs a complete card', [isset($ai['error']) && str_contains($ai['error'], 'only available once the card is complete'), (int)q("SELECT COUNT(*) c FROM report_card_ai_reviews")[0]['c']], [true, 0]);

// ============ 3. Past-date card: that date's trade counts, not today's ============
$ins = $db->prepare("INSERT INTO trades (user_id, challenge_id, trade_date, time_in, pair, direction, net_pnl, result) VALUES (1, 7, ?, ?, ?, ?, 1, 'Win')");
foreach ([['2026-12-20', '2026-12-20 08:00:00', 'BTCUSDT', 'Long'], ['2026-12-20', '2026-12-20 09:00:00', 'ETHUSDT', 'Long'], ['2026-12-20', '2026-12-20 03:00:00', 'LINKUSDT', 'Short'], ['2026-12-20', null, 'SOLUSDT', 'Long']] as $t) $ins->execute($t);
$payload = call('get_report_card&date=2026-12-20');
check('the card payload agrees: it counts the card\'s own date (4 trades), not today (0)', [$payload['trade_count_guard']['trades_today'], $payload['trade_count_guard']['exceeded']], [4, true]);
$sigP = allSig();
$p = review(101);
$a = $texts($p['needs_attention']);
check('past date: the review counts that date (4 trades, limit 2), not today (0)', [str_contains($a, 'Trade-count guard exceeded for 2026-12-20: 4 on the day (limit 2), 4 this week (limit 40)'), allSig() === $sigP], [true, true]);
check('past date: the trade outside every block is named with its Kigali time', str_contains($a, '1 of 3 trade(s) with an entry time were taken outside every block: LINKUSDT Short at 05:00'), true);
check('trade with no time_in has its own line, named', [str_contains($a, '1 trade(s) have no entry time, so they cannot be placed in a block: SOLUSDT Long'), $p['summary']['trades']], [true, ['with_time' => 3, 'in_blocks' => 2, 'outside' => 1, 'no_entry_time' => 1]]);
check('past date, card from before the timer: findings in the agreed order, no "never started" finding', array_column($p['needs_attention'], 'key'), ['guard_exceeded', 'trades_outside', 'trades_no_time']);
check('past card: one line says the mantra list is today\'s', count(array_filter($p['notes'], fn($n) => str_contains($n, "The mantra list is today's list, not the list you had on 2026-12-20."))), 1);
$db->exec("UPDATE report_cards SET finalized_at='2026-12-21 20:00:00' WHERE id=102");
check('dated before the timer, even with a finalized_at: still no "never started" finding', in_array('blocks_not_started', array_column(review(102)['needs_attention'], 'key'), true), false);
$db->exec("UPDATE report_cards SET finalized_at=NULL WHERE id=102");
$db->exec("INSERT INTO report_cards (id, user_id, challenge_id, card_date, overall_grade, primary_goal, status, finalized_at) VALUES (301, 2, 8, '2026-12-22', 'B', 'x', 'complete', NULL), (302, 2, 8, '2026-12-23', 'B', 'x', 'complete', '2026-12-23 20:00:00')");
$db->exec("INSERT INTO report_card_blocks (card_id, sort_order, label, start_utc, end_utc, market_session, grade) VALUES (301, 0, 'London', '07:00:00', '11:00:00', 'london', 'A'), (302, 0, 'London', '07:00:00', '11:00:00', 'london', 'A')");
$late = fn(int $id, string $now) => call('get_report_card_review', ['card_id' => $id], 2, $now);
check('complete card dated after the timer shipped but with no finalized_at: no "never started" finding', in_array('blocks_not_started', array_column($late(301, '2026-12-22 15:00:00')['needs_attention'], 'key'), true), false);
check('same card shape with a finalized_at and an ended, never-started block: the finding appears', in_array('blocks_not_started', array_column($late(302, '2026-12-23 15:00:00')['needs_attention'], 'key'), true), true);

// ============ 4. Old locked card with no snapshot ============
check('old locked card: manual grade kept, no computed grade invented, no breakdown to rank', [$p['summary']['manual_grade'], $p['summary']['grade_source'], $p['summary']['score'], $p['next_action'], str_contains(implode(' ', $p['notes']), 'no breakdown to rank')], ['B', 'none', null, null, true]);
check('old locked card: compared with the earlier complete days only', [$p['compared'], review(102)['compared']['dates'] ?? null], [null, ['2026-12-20']]);

// ============ 5. Finalized card: no column changes, snapshot-first, note when live data differs ============
$db->exec("DELETE FROM trades");
$card = call('get_report_card&date=2026-12-22');
call('save_report_card', ['card_date' => '2026-12-22', 'primary_goal' => 'Only A+ setups', 'overall_grade' => 'D', 'changes_needed' => 'Wait for the 15m close']);
foreach ($card['blocks'] as $b) call('update_report_card_block', ['id' => $b['id'], 'label' => $b['label'], 'start_utc' => $b['start_utc'], 'end_utc' => $b['end_utc'], 'market_session' => $b['market_session'], 'grade' => 'A']);
$ins->execute(['2026-12-22', '2026-12-22 08:00:00', 'BTCUSDT', 'Long']);
$fin = call('finalize_report_card', ['card_id' => $card['id']], 1, $FIN);
check('(precondition) card finalized with a snapshot', [$fin['status'], $fin['computed_score'] !== null, is_array($fin['grade_snapshot'])], ['complete', true, true]);
$rowBefore = q("SELECT * FROM report_cards WHERE id=?", [$card['id']])[0];
$blocksBefore = q("SELECT * FROM report_card_blocks WHERE card_id=? ORDER BY id", [$card['id']]);
$sigL = allSig();
$l = review($card['id']);
check('locked card: review runs, uses the snapshot, shows the stored score, your grade and the stored alignment', [isset($l['error']), $l['summary']['grade_source'], $l['summary']['score'], $l['summary']['manual_grade'], $l['summary']['alignment_rule']], [false, 'snapshot', (int)$rowBefore['computed_score'], 'D', (int)$rowBefore['alignment_rule_score']]);
check('locked card: nothing differs, so just the one source note', count($l['notes']), 1);
check('locked card: no column in any table changed (snapshot, alignment, streak, blocks, trades)', [q("SELECT * FROM report_cards WHERE id=?", [$card['id']])[0] === $rowBefore, q("SELECT * FROM report_card_blocks WHERE card_id=? ORDER BY id", [$card['id']]) === $blocksBefore, allSig() === $sigL], [true, true, true]);
$streakBefore = call('get_report_card_history')['streak'];
// A trade imported after finalize: live data now differs from the snapshot.
$ins->execute(['2026-12-22', '2026-12-22 03:00:00', 'ETHUSDT', 'Short']);
$sigD = allSig();
$d = review($card['id']);
$notes = implode(' ', $d['notes']);
check('snapshot differs from live data: explicit note, grade still the snapshot', [str_contains($notes, 'Live trade data differs from the snapshot: the snapshot counted 1 trade(s), live data shows 2'), str_contains($notes, 'The grade above is the snapshot.'), $d['summary']['score']], [true, true, (int)$rowBefore['computed_score']]);
check('snapshot differs: the new outside trade is under "needs attention" with the numbers', str_contains($texts($d['needs_attention']), '1 of 2 trade(s) with an entry time were taken outside every block: ETHUSDT Short at 05:00'), true);
check('rule-based alignment, snapshot and streak identical before and after the review', [q("SELECT alignment_rule_score, computed_score, computed_grade, grade_breakdown, finalized_at FROM report_cards WHERE id=?", [$card['id']])[0], call('get_report_card_history')['streak'], allSig() === $sigD],
    [['alignment_rule_score' => $rowBefore['alignment_rule_score'], 'computed_score' => $rowBefore['computed_score'], 'computed_grade' => $rowBefore['computed_grade'], 'grade_breakdown' => $rowBefore['grade_breakdown'], 'finalized_at' => $rowBefore['finalized_at']], $streakBefore, true]);
check('finalized card compared with the earlier finalized days (stored dates)', $d['compared']['dates'] ?? null, ['2026-12-21', '2026-12-20']);
check('same "Changes I need to make" text on earlier days is noticed', str_contains($texts($d['compared']['findings'] ?? []), 'appears on 3 days: 2026-12-20, 2026-12-21, 2026-12-22'), true);

// ============ 6. Ownership and misuse ============
check('another user cannot review this card', review($card['id'], 2)['error'] ?? null, 'Invalid card');
check('an unknown card id is refused and no card is created', [call('get_report_card_review', ['card_id' => 99999])['error'] ?? null, call('get_report_card_review', [])['error'] ?? null, (int)q("SELECT COUNT(*) c FROM report_cards")[0]['c']], ['Invalid card', 'Invalid card', $cardsBefore + 3]);
check('View-as may run it: the action is on the read-only list', (bool)preg_match("/IMPERSONATION_READ_ACTIONS = \\[[^\\]]*'get_report_card_review'/s", file_get_contents(__DIR__ . '/../includes/helpers.php')), true);

echo "report_card_review_controller_test.php: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
