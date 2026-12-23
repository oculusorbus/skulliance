<?php
/**
 * monstrocity-boss-order-harness.php -- CLI only. No database.
 *
 * REQUESTED: "the order of monstrocity bosses should be ordered by project
 * based on the user's holdings. They shouldn't have to sift through the
 * entire page or use the dropdown just to get to the bosses they can
 * actually battle. The project bosses they own the most of should show at
 * the top."
 *
 * WHY THIS IS DRIVEN RATHER THAN READ. An ordering is only ever wrong by
 * being a DIFFERENT ORDER -- there is no error, no missing row, nothing in
 * a log. Every failure here is a picker that looks entirely normal and is
 * arranged for somebody else.
 *
 * THE TRAP, AND IT IS WRITTEN DOWN IN get-bosses.php ALREADY. Its ORDER BY
 * carries this: "this list is shown unfiltered by default, so without
 * project and collection leading the sort every project's bosses interleave
 * by difficulty and the picker is a jumble." Sorting boss by boss on a
 * holdings count reintroduces exactly that jumble -- and worse, splits one
 * project's bosses around another's. So this sorts GROUPS, and the groups
 * stay whole.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } }

require_once __DIR__ . '/harness-strip.php';
require_once __DIR__ . '/lib/monstrocity-boss-lib.php';

/** A boss row in the shape get-bosses.php builds. */
function bo($id, $proj, $name, $policies) {
	return array('id' => $id, 'projectId' => $proj, 'projectName' => 'P' . $proj,
	             'name' => $name, 'policies' => $policies, 'policy' => $policies[0]);
}
/** Just the names, in order -- which is the whole thing under test. */
function names($rows) {
	return implode(',', array_map(function ($b) { return $b['name']; }, $rows));
}

/*
 * THE LIST AS THE QUERY HANDS IT OVER: three projects, grouped, each with
 * its bosses in difficulty order. Project 1 first because project_id leads
 * the SQL sort.
 */
$in = array(
	bo(1, 1, 'p1a', array('polA')), bo(2, 1, 'p1b', array('polA')),
	bo(3, 2, 'p2a', array('polB')), bo(4, 2, 'p2b', array('polB', 'polB2')),
	bo(5, 3, 'p3a', array('polC')),
);

echo "the project you hold the most of comes first\n";
$out = monstrocity_boss_order_by_holdings($in, array('polC' => 40, 'polB' => 9, 'polA' => 2));
ok(names($out) === 'p3a,p2a,p2b,p1a,p1b',
   'the order came out as ' . names($out) . '. Most-held project first, then the next, and '
 . 'the one the player holds least of last');

echo "\nand a project's bosses stay together, in their own order\n";
/*
 * THE JUMBLE get-bosses.php WARNS ABOUT. If this sorted boss by boss, p2b
 * -- which reaches two policies -- would outrank p2a and the two would be
 * separated, or land either side of another project's boss. The SQL order
 * inside a project is difficulty, and that is the ladder.
 */
ok(strpos(names($out), 'p2a,p2b') !== false,
   'project 2\'s two bosses are no longer adjacent or no longer in difficulty order, which '
 . 'is the jumble the SQL ORDER BY comment exists to prevent');
ok(strpos(names($out), 'p1a,p1b') !== false, 'project 1\'s bosses were split up');

echo "\nholding nothing leaves the list exactly as it arrived\n";
/*
 * THE REGRESSION THAT WOULD MATTER MOST. Every player who holds none of
 * these collections, and every failed count query, lands here -- and must
 * see the list they have always seen.
 */
ok(names(monstrocity_boss_order_by_holdings($in, array())) === names($in),
   'a player who holds nothing gets a reshuffled list, so the order changed for everyone '
 . 'who was not asking for this');
ok(names(monstrocity_boss_order_by_holdings($in, array('nothing-i-hold' => 99))) === names($in),
   'holdings in a collection no boss uses still moved the list around');
ok(monstrocity_boss_order_by_holdings(array(), array('polA' => 5)) === array(),
   'an empty list did not survive the sort');

echo "\na policy shared by two of a project's bosses counts once\n";
/*
 * Several of a project's bosses usually accept the same collections -- that
 * is what the boss_collections link is for. Summing per boss would multiply
 * one holding by however many bosses happened to list it, and a project
 * with four bosses would outrank one with a single boss and four times the
 * NFTs.
 */
$shared = array(
	bo(1, 1, 'big',  array('polX')),                    // one boss, one policy
	bo(2, 2, 's1',   array('polY')), bo(3, 2, 's2', array('polY')),
	bo(4, 2, 's3',   array('polY')),                    // three bosses, SAME policy
);
$r = monstrocity_boss_order_by_holdings($shared, array('polX' => 10, 'polY' => 4));
ok(substr(names($r), 0, 3) === 'big',
   'the order is ' . names($r) . '. Ten NFTs in one project lost to four in another, '
 . 'because the four were counted once per boss that accepts them');

echo "\ntwo policies in one project add up\n";
$r2 = monstrocity_boss_order_by_holdings(
	array(bo(1, 1, 'one', array('a1')), bo(2, 2, 'two', array('b1', 'b2'))),
	array('a1' => 9, 'b1' => 5, 'b2' => 5));
ok(substr(names($r2), 0, 3) === 'two',
   'a project reached through two collections did not total them, so a holder spread '
 . 'across two chains of one project is ranked below a smaller single-chain holding');

echo "\na tie keeps the order it came in, every time\n";
/*
 * THE TIEBREAK IS EXPLICIT, AND ON PHP 8 THAT IS BELT AND BRACES -- SAID
 * PLAINLY BECAUSE A MUTATION PROVED IT. Replacing `return $first[$a] -
 * $first[$b]` with `return 0` changes nothing here: usort has been stable
 * since PHP 8.0 and this platform is PHP 8 throughout, so the two are the
 * same function. It stays because it makes the comparator total on its own
 * terms rather than borrowing a guarantee from the sort, and the checks
 * below are about the RESULT being deterministic, which they do establish.
 */
$tie = array(bo(1, 1, 'a', array('p1')), bo(2, 2, 'b', array('p2')), bo(3, 3, 'c', array('p3')));
$counts = array('p1' => 5, 'p2' => 5, 'p3' => 5);
$first = names(monstrocity_boss_order_by_holdings($tie, $counts));
ok($first === 'a,b,c',
   'projects the player holds equally came back as ' . $first . ' rather than in the order '
 . 'the query gave them');
for ($i = 0; $i < 25; $i++)
	ok(names(monstrocity_boss_order_by_holdings($tie, $counts)) === $first,
	   'the same holdings produced a different order on run ' . $i . ', so the picker '
	 . 'reshuffles itself between page loads');

echo "\ntwo projects that share a display name do not merge\n";
/*
 * Same-named things across chains are a known shape on this platform -- the
 * admin boss picker had to label collections by chain for exactly that
 * reason. Grouping on the NAME would fold two projects into one and sort
 * them as a single block.
 */
$same = array(
	array('id'=>1,'projectId'=>7,'projectName'=>'Skulls','policies'=>array('x'),'name'=>'seven'),
	array('id'=>2,'projectId'=>8,'projectName'=>'Skulls','policies'=>array('y'),'name'=>'eight'),
);
ok(names(monstrocity_boss_order_by_holdings($same, array('y' => 3))) === 'eight,seven',
   'two different projects with the same display name were grouped together, so one of '
 . 'them cannot be lifted without the other');

echo "\nthe awkward rows still sort\n";
/* A boss with no linked collections has only its own policy. */
$own = array(
	array('id'=>1,'projectId'=>1,'projectName'=>'A','policy'=>'solo','name'=>'alone'),
	array('id'=>2,'projectId'=>2,'projectName'=>'B','policies'=>array('other'),'name'=>'other'),
);
/* THE OTHER PROJECT HOLDS SOMETHING TOO, or this passes either way: with
   the fallback gone both projects score zero, tie, and come back in the
   order they arrived -- which is the answer being asserted. Caught by
   mutation. */
ok(names(monstrocity_boss_order_by_holdings($own, array('solo' => 5, 'other' => 1))) === 'alone,other',
   'a boss with no linked collections was treated as having no policy at all, so a project '
 . 'that has never been linked can never be lifted above one that has');
/* Case: the counts come from the same column the policies do, but anything
   normalised on the way through must still match. */
ok(names(monstrocity_boss_order_by_holdings(
	array(bo(1,1,'lo',array('AbCdEf')), bo(2,2,'hi',array('zzz'))),
	array('abcdef' => 50, 'zzz' => 1))) === 'lo,hi',
   'a policy that differs only in case did not match, so the holding was not counted');

echo "\nthe endpoint uses it, and the shared SQL order is untouched\n";
$ep = harness_strip_comments((string)@file_get_contents(__DIR__ . '/ajax/get-bosses.php'));
ok($ep !== '', 'ajax/get-bosses.php could not be read');
ok(strpos($ep, 'monstrocity_boss_order_by_holdings($bosses, $policyCounts)') !== false,
   'the endpoint never applies the holdings order, so the function is dead code and the '
 . 'picker is unchanged');
ok(strpos($ep, 'monstrocity_policy_counts($conn, $userId)') !== false,
   'the endpoint does not read the per-policy counts, so every project ties at zero');
ok(strpos($ep, "'projectId' => (int)\$row['project_id']") !== false,
   'the rows carry no project id, so the grouping falls back to the display name');
ok(strpos($ep, 'b.project_id AS project_id') !== false,
   'project_id is not selected, so the id the grouping wants is never there');
/*
 * THE SQL ORDER IS SHARED WITH THE ADMIN through monstrocity_boss_order(),
 * which has no player to sort for. Reordering in SQL would have moved the
 * admin's list too; this is why the sort is in PHP after the fact.
 */
ok(strpos($ep, 'ORDER BY b.project_id ASC, b.collection_id ASC, b.strength ASC') !== false,
   'the shared ORDER BY has changed. It is the admin\'s order too, and it is what this '
 . 'sort falls back to for a player who holds nothing');
/* And the holdings sort runs AFTER the rows are built, or `policies` is not
   there to count. */
ok(strpos($ep, 'monstrocity_boss_order_by_holdings') > strpos($ep, "'canFight' => \$canFight"),
   'the holdings order is applied before the rows carry their policy lists, so every '
 . 'project counts as zero and nothing moves');

echo "\nand the page renders them in the order it was given\n";
/*
 * A SORT IN THE BROWSER WOULD UNDO ALL OF THIS SILENTLY. The page renders
 * `bosses.forEach` straight into a fragment, so the endpoint's order IS the
 * page's order -- and the one sort on this screen is the project FILTER
 * dropdown, which is alphabetised on purpose. That stays: a dropdown is a
 * lookup list, and the whole point of the request is not having to reach
 * for it.
 */
$mc = harness_strip_comments((string)@file_get_contents(__DIR__ . '/monstrocity.php'));
ok($mc !== '', 'monstrocity.php could not be read');
ok(strpos($mc, 'bosses.forEach(boss => {') !== false,
   'the boss list is no longer rendered by walking the array the endpoint returned');
ok(preg_match('~bosses\s*\.\s*sort\(~', $mc) === 0,
   'the page sorts the bosses itself, which throws away the holdings order the endpoint '
 . 'just worked out and does it silently');
/* The dropdown is still alphabetical -- asked for, on this platform, more
   than once. */
ok(strpos($mc, 'a.localeCompare(b)') !== false,
   'the project filter dropdown is no longer alphabetised');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
