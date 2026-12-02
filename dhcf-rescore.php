<?php
/**
 * DHC FIGHTERS -- rescore every saved Fighter.
 *
 * Rarity here is deliberately LIQUID: a Fighter's score is derived from the
 * current rarity table, not frozen at save time. So whenever dhcrarity.php
 * changes -- a trait's on-chain count is corrected, new art arrives and
 * re-spreads a category's curve -- the rarity_score column stops agreeing with
 * the table it came from, and the leaderboard ranks people on stale numbers
 * until this runs.
 *
 * THERE IS NOW A PAGE FOR THIS: admin-dhc-traits.php. The claim that used to
 * sit here -- "there is no admin role anywhere in this codebase to gate a web
 * version behind" -- was simply out of date: adminRights() is user 1 and
 * nobody else, and every other admin page already trusts it with project
 * creation and mission economics. A release step that lives only in somebody's
 * shell history is a release step that gets skipped.
 *
 * This stays for shell use, and both read dhcf_rescore_preview() so the two
 * cannot report different damage. It also stays CLI-only itself.
 *
 * NOTE the page does one thing this does not: it clears the cached rank pools
 * afterwards. dhcf_rank_pool() keys its cache on COUNT(*) and MAX(updated_at),
 * and a rescore moves neither, so without that the leaderboard keeps serving
 * pre-rescore numbers. Run dhcf_rank_cache_clear() after this, or use the
 * page.
 *
 * Run from the staking directory on the server:
 *
 *     php dhcf-rescore.php              # dry run -- shows what WOULD change
 *     php dhcf-rescore.php --confirm    # writes
 *
 * The dry run is the default because the write is not reversible: old scores
 * are overwritten, not journalled.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

// db.php uses relative includes ('credentials/db_credentials.php'), which
// resolve against the working directory rather than this file.
chdir(__DIR__);

include __DIR__ . '/db.php';
require_once __DIR__ . '/dhcfighters-lib.php';

$confirm = in_array('--confirm', $argv, true);

/*
 * Every row, matching dhcf_rescore_all() exactly -- it does not filter either,
 * and a preview that counts different rows than the thing it is previewing is
 * worse than no preview. The first run reported "2 Fighters" then "Rescored 4".
 *
 * Disassembled rows are rescored but inert: they are hidden from the gallery
 * and the boards, and dhcf_is_first_build() filters them out, so neither their
 * score nor their hash is ever read. They are counted separately below rather
 * than silently inflating the number.
 */
$res = $conn->query("SELECT id, user_id, traits, rarity_score, traits_hash,
                            disassembled_at
                     FROM dhc_fighters ORDER BY id");
if (!$res) {
	fwrite(STDERR, "query failed: " . $conn->error . "\n");
	exit(1);
}
$rows = array();
while ($r = $res->fetch_assoc()) $rows[] = $r;

if (!$rows) { echo "No saved Fighters. Nothing to do.\n"; exit(0); }

// Work out the deltas BEFORE writing anything, so a dry run and the real run
// report the same thing and the operator sees the damage first. Shared with
// admin-dhc-traits.php so the page and the shell cannot disagree.
$p = dhcf_rescore_preview($conn);

printf("%d rows (%d live, %d disassembled) \xc2\xb7 %d scores change \xc2\xb7 %d hashes need rewriting\n\n",
	$p['rows'], $p['live'], $p['gone'], count($p['changed']), $p['hashfix']);

if ($p['changed']) {
	echo "largest moves:\n";
	foreach (array_slice($p['changed'], 0, 15) as $c) {
		printf("  #%-5d user %-6d %7s -> %-7s  %+d\n",
			$c[0], $c[1], number_format($c[2]), number_format($c[3]), $c[3] - $c[2]);
	}
	if (count($p['changed']) > 15) printf("  ... and %d more\n", count($p['changed']) - 15);
	echo "\n";
}

if (!$confirm) {
	echo "DRY RUN -- nothing written. Re-run with --confirm to apply.\n";
	exit(0);
}

$n = dhcf_rescore_all($conn);
printf("Rescored %d Fighters.\n", $n);
printf("Cleared %d cached rank pool(s).\n", dhcf_rank_cache_clear());
