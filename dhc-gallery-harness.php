<?php
/* dhc-gallery-harness.php - CLI only. No database.
 *
 * CLICKING A TRAIT IN THE FIGHTER PANEL FILTERS THE COLLECTION TO IT, the same
 * move as clicking a builder's name. Two rules carry it and both live in
 * dhcfighters-lib.php rather than inside dhcgallery.php, so they can be
 * executed here instead of pattern-matched: dhcf_trait_filter() parses the URL
 * and dhcf_traits_include() decides a row.
 *
 * THE WHOLE RISK IS THE NINE DOUBLE SLUGS. dh-alien-punk, golden-cyborg,
 * silver-cyborg, mk100, mk200, c73, dh-cop-2, inferno-wasp-guardian and
 * planet-8tz-specter are each BOTH a head and a torso -- different art,
 * different rarity, separate ledger rows. A filter keyed on the slug alone
 * looks correct on every other trait in the game and silently pools these,
 * so most of these checks are about that.
 *
 * Usage: php dhc-gallery-harness.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/dhcfighters-lib.php';

$fail = 0;
function ok($cond, $what) { global $fail; if (!$cond) { $fail++; echo "  FAIL  $what\n"; } }
function no_comments($s) {
	$s = preg_replace('!/\*.*?\*/!s', '', $s);
	return preg_replace('~(?<![:/])//.*$~m', '', $s);
}

/* ---------- 1. the double slugs are real, or the rest tests nothing -------- */
$rar = dhcf_rarity();
$both = array();
foreach ($rar as $cat => $rows) {
	foreach ($rows as $slug => $_) {
		foreach ($rar as $cat2 => $rows2) {
			if ($cat2 === $cat) continue;
			if (isset($rows2[$slug])) $both[$slug][$cat] = 1;
		}
	}
}
printf("slugs that exist in more than one category: %d\n", count($both));
ok(count($both) >= 2,
   'no slug exists in two categories any more, so the cat:slug key is untested '
 . '-- if the collection really changed, say so here rather than deleting these checks');
ok(isset($both['mk100']), 'mk100 is no longer both a head and a torso; pick another fixture');

/* ---------- 2. parsing ----------------------------------------------------- */
ok(dhcf_trait_filter('head:mk100') === 'head:mk100', 'a valid pair does not survive parsing');
ok(dhcf_trait_filter('torso:mk100') === 'torso:mk100', 'the torso of the same slug does not parse');
ok(dhcf_trait_filter('HEAD:MK100') === 'head:mk100', 'case is not normalised');
foreach (array('', 'mk100', 'head:', ':mk100', '::', 'head:nope', 'nope:mk100',
               'headgear:../../etc/passwd', 'head:mk100;drop', '<b>:x') as $junk) {
	ok(dhcf_trait_filter($junk) === '',
	   "'" . $junk . "' was accepted as a trait filter; it must fall back to the whole collection");
}
/* A pair that sanitises cleanly but names nothing must be REFUSED, not passed
   through -- an empty grid under a chip reads as "nobody has this". */
ok(dhcf_trait_filter('head:not-a-real-trait') === '',
   'an unknown but well-formed pair is accepted, so the page would show an empty grid '
 . 'under a chip naming a trait that does not exist');

/* ---------- 3. matching ---------------------------------------------------- */
$parts = array(
	array('slot' => 'head',     'cat' => 'head',     'slug' => 'mk100'),
	array('slot' => 'torso',    'cat' => 'torso',    'slug' => 'c73'),
	array('slot' => 'effects2', 'cat' => 'effects',  'slug' => 'electricity'),
	array('slot' => 'weaponBack','cat'=> 'weapon',   'slug' => 'scythe-sash'),
);
ok(dhcf_traits_include($parts, 'head:mk100') === true,  'a worn trait does not match');
ok(dhcf_traits_include($parts, 'torso:mk100') === false,
   'THE TORSO mk100 matched a Fighter wearing the HEAD mk100 -- the filter is keyed on '
 . 'the slug alone and two different traits have been pooled');
ok(dhcf_traits_include($parts, 'head:c73') === false,
   'the head c73 matched a Fighter wearing the TORSO c73');
ok(dhcf_traits_include($parts, 'torso:c73') === true, 'the torso c73 does not match itself');
/* Both effects slots and both weapon slots share a category on purpose: which
   of the two a trait sits in is an assembly detail, not the question. */
ok(dhcf_traits_include($parts, 'effects:electricity') === true,
   'a trait in the SECOND effects slot does not match, so half the collection is invisible '
 . 'to an effects filter');
ok(dhcf_traits_include($parts, 'weapon:scythe-sash') === true,
   'a trait in the weaponBack slot does not match');
ok(dhcf_traits_include($parts, '') === true, 'an empty filter hides rows');
ok(dhcf_traits_include(array(), 'head:mk100') === false, 'a traitless Fighter matched a filter');

/* ---------- 4. the page and the panel are wired to these ------------------- */
$gal = no_comments(file_get_contents(__DIR__ . '/dhcgallery.php'));
ok(strpos($gal, 'dhcf_trait_filter(') !== false,
   'dhcgallery.php no longer parses ?trait= through the shared rule, so this harness '
 . 'is testing a function the page does not call');
ok(strpos($gal, 'dhcf_traits_include(') !== false,
   'dhcgallery.php no longer filters rows through the shared rule');
/* The chip has to be clearable, or a filter is a one-way door. */
ok(preg_match("/dhcg_url\(array\('trait' => ''\)\)/", $gal) === 1,
   'the trait chip has no link that clears it');

$modal = no_comments(file_get_contents(__DIR__ . '/dhc-fighter-modal.php'));

/*
 * THE PANEL MUST NOT CENTRE ITS OWN OVERFLOW, reported from a phone: the
 * modal opened with its top edge off the top of the screen and the name,
 * the download and the rank tiles could only be reached by scrolling up to
 * somewhere that does not exist.
 *
 * align-items:center centres the excess as well, so half of it goes above
 * the container's top edge -- and a fixed element has nothing above its top
 * edge. Measured in a browser: a 1400px panel in an 844px veil lands at
 * top:-278px under `center` and at 0 under `flex-start` or `safe center`.
 *
 * BOTH DECLARATIONS, IN THAT ORDER. A browser that does not understand
 * `safe` drops the second and keeps the top-aligned first, which is correct
 * everywhere; one that does understand it centres only while the panel
 * fits. Dropping the flex-start line would leave those browsers back on the
 * initial value -- stretch -- and the ordering is the whole mechanism.
 */
$veilRule = substr($modal, strpos($modal, '#dhcg-veil{'),
                   strpos($modal, '}', strpos($modal, '#dhcg-veil{')) - strpos($modal, '#dhcg-veil{'));
ok(strpos($veilRule, 'align-items:center') === false,
   'the Fighter panel centres its overflow again, which puts its top edge above a fixed '
 . 'element on any screen it does not fit');
ok(strpos($veilRule, 'align-items:flex-start') !== false
   && strpos($veilRule, 'align-items:safe center') !== false
   && strpos($veilRule, 'align-items:flex-start') < strpos($veilRule, 'align-items:safe center'),
   'the fallback pair is gone or out of order, so a browser without `safe` gets neither');
ok(strpos($veilRule, 'overflow:auto') !== false,
   'the veil cannot scroll, so a panel taller than it has nowhere to go');
/* And on a phone the panel must not ALSO scroll: nested scrollers are the
   platform's own speciality, and the close control is fixed at that width
   precisely so the outer one can be the only one. */
ok(preg_match('~@media \(max-width:760px\)\{#dhcg-panel\{[^}]*max-height:none~', $modal),
   'the stacked panel still caps its own height, so a phone has two nested scrollers');

ok(strpos($modal, "'dhcgallery.php?trait=' + encodeURIComponent(p.cat + ':' + p.slug)") !== false,
   'the panel does not build a cat:slug trait link -- either it stopped linking, or it '
 . 'went back to linking by slug alone');
/* The payload it reads from. Both callers build `parts` the same way, and a
   link that reads p.cat would silently produce "undefined:mk100" if either
   stopped emitting it. */
foreach (array(__DIR__ . '/dhcgallery.php', __DIR__ . '/ajax/dhc-fighter.php') as $f) {
	$src = no_comments(file_get_contents($f));
	ok(preg_match("/'cat'\s*=>/", $src) === 1 || strpos($src, "'cat' =>") !== false,
	   basename($f) . " stopped putting 'cat' in each trait, so the panel's links read undefined");
}

/* ---------- 5. the global anchor rules these links sit under --------------- */
/*
 * dist/flexbox.css carries a BARE `a { ... }` -- every anchor on the platform
 * gets its colour and its text-align from it. The trait cell was a <span>
 * until it became a link, so turning it into one inherited both: the trait
 * list shipped CENTRED, which is what the owner reported.
 *
 * Asserted CONDITIONALLY. If that global rule is ever dropped, the guard in
 * the panel becomes unnecessary rather than wrong, and a test demanding it
 * forever would be pinning a workaround to a problem that no longer exists.
 * So this checks the global first and only then requires the counter.
 */
$fbx = @file_get_contents(__DIR__ . '/dist/flexbox.css');
if ($fbx === false) {
	echo "global anchor rules: SKIPPED (dist/flexbox.css not in this checkout)\n";
} else {
	/* The bare `a {` block, not `.navbar a` or any other scoped one. */
	$bare = preg_match('/(^|\})\s*a\s*\{([^}]*)\}/m', $fbx, $m) ? $m[2] : '';
	$centres = stripos($bare, 'text-align') !== false && stripos($bare, 'center') !== false;
	$colours = stripos($bare, 'color') !== false;
	printf("global a{}: text-align:center %s, color %s\n",
		$centres ? 'YES' : 'no', $colours ? 'YES' : 'no');
	if ($centres) {
		ok(preg_match('/#dhcg-traits \.tn\{[^}]*text-align:\s*left/', $modal) === 1,
		   'flexbox.css centres every bare <a> and #dhcg-traits .tn does not set text-align:left, '
		 . 'so the trait list renders centred -- it did exactly that once');
	}
	if ($colours) {
		ok(preg_match('/#dhcg-traits \.tn\{[^}]*color:\s*inherit/', $modal) === 1,
		   'flexbox.css colours every bare <a> and .tn does not re-state a colour, so forty '
		 . 'trait names turn into the link accent and bury the tier chips');
	}
}

echo "\nthe Collection filters on the same words the Arena uses\n";
{
	/*
	 * THE DISCREPANCY THIS CLOSES. The Arena's Fighter picker labels every
	 * Fighter Reliable / Even / Risky / Winless / Unproven, and this page
	 * could filter on none of them -- it had the GATE ('proven', which is
	 * only DHCA_PROFILE_MIN battles) and the attack/defend split, which is
	 * a different axis entirely: survival inside wins versus win rate by
	 * side. Somebody reading "Reliable" in the Arena and looking for it
	 * here found nothing.
	 *
	 * ONE DEFINITION. The page calls dhca_fighter_profile() rather than
	 * re-deriving the thresholds, so DHCA_RELIABLE_PCT and DHCA_RISKY_PCT
	 * stay in one file; two copies of "70" is the drift this platform
	 * keeps paying for.
	 */
	require_once __DIR__ . '/dhcarena-lib.php';
	$g = file_get_contents(__DIR__ . '/dhcgallery.php');

	/* THE WHITELIST ITSELF. That list of four words also appears in the
	   filter closure further down, so a bare search for it passed with
	   the validation narrowed back to 'proven' alone. */
	ok(preg_match("/!in_array\\(\\\$dhcg_perf_f,\\s*array\\([^)]*'reliable'[^)]*'winless'/s", $g) === 1,
	   'the profile words are rejected by the ?perf= whitelist, so the chips fall back to Any');
	ok(strpos($g, 'dhca_fighter_profile($r[\'perf\'])') !== false,
	   'the page derives the words itself instead of asking the Arena library');
	foreach (array('DHCA_RELIABLE_PCT', 'DHCA_RISKY_PCT') as $c) {
		ok(substr_count($g, $c) <= 1 || strpos($g, 'define(' . $c) === false,
		   $c . ' looks redefined here; it belongs to dhcarena-lib.php alone');
	}
	/* A hardcoded threshold is the thing that drifts. */
	ok(preg_match('/>=\s*70\b/', $g) === 0 && preg_match('/<\s*40\b/', $g) === 0,
	   'a survival threshold is written as a number in dhcgallery.php');

	/*
	 * THE COUNT ON A CHIP AND THE GRID BEHIND IT MUST AGREE. They are
	 * computed in two different loops, which is exactly how a chip comes
	 * to promise four Fighters and show three.
	 */
	$mk = function ($b, $w, $sw, $edge = null) {
		return array('perf' => array(
			'all'  => array('battles' => $b, 'wins' => $w, 'survived_wins' => $sw,
			                'dealt' => 0, 'proven' => ($b >= DHCA_PROFILE_MIN)),
			'edge' => $edge));
	};
	$all = array($mk(0,0,0), $mk(4,2,2), $mk(5,0,0), $mk(9,5,5),
	             $mk(20,10,7,'attack'), $mk(20,10,6), $mk(20,10,3,'defend'),
	             $mk(30,12,12), $mk(6,1,0), $mk(0,0,0));

	$counts = array('proven'=>0,'attack'=>0,'defend'=>0,
	                'reliable'=>0,'even'=>0,'risky'=>0,'winless'=>0);
	foreach ($all as $i => $r) {
		if (empty($r['perf']['all']['proven'])) continue;
		$counts['proven']++;
		if ($r['perf']['edge'] === 'attack') $counts['attack']++;
		if ($r['perf']['edge'] === 'defend') $counts['defend']++;
		$pf = dhca_fighter_profile($r['perf']);
		$all[$i]['pkey'] = $pf['key'];
		if (isset($counts[$pf['key']])) $counts[$pf['key']]++;
	}
	foreach (array_keys($counts) as $f) {
		$n = 0;
		foreach ($all as $r) {
			if ($f === 'proven' && empty($r['perf']['all']['proven'])) continue;
			if ($f === 'attack' && (!$r['perf'] || $r['perf']['edge'] !== 'attack')) continue;
			if ($f === 'defend' && (!$r['perf'] || $r['perf']['edge'] !== 'defend')) continue;
			if (in_array($f, array('reliable','even','risky','winless'), true)
			    && (empty($r['pkey']) || $r['pkey'] !== $f)) continue;
			$n++;
		}
		ok($n === $counts[$f],
		   'the ' . $f . ' chip says ' . $counts[$f] . ' and the grid behind it has ' . $n);
	}
	/* Every proven Fighter is in exactly ONE word -- no gaps between the
	   thresholds and no Fighter counted twice. */
	$sum = $counts['reliable'] + $counts['even'] + $counts['risky'] + $counts['winless'];
	ok($sum === $counts['proven'],
	   'the four words hold ' . $sum . ' Fighters but ' . $counts['proven'] . ' are proven, so '
	 . 'some fall between the thresholds or are counted twice');
	/* And an unproven one is in none of them. Checked in the simulation
	   above AND in the page, because the simulation is a copy of the
	   page's loop and a copy proves nothing about the original: the gate
	   has to come first there too. */
	ok(empty($all[0]['pkey']) && empty($all[1]['pkey']),
	   'a Fighter under the gate was given a profile word, so it would show under one');
	$gate = strpos($g, "if (empty(\$r['perf']['all']['proven'])) continue;");
	$set  = strpos($g, "\$dhcg_all[\$i]['pkey'] =");
	ok($gate !== false && $set !== false && $gate < $set,
	   'the page labels a Fighter before checking it cleared the gate, so an unproven one '
	 . 'lands in Reliable or Even on four battles');

	/* The boundaries themselves, read off the shipping function. */
	$k = function ($b, $w, $sw) use ($mk) { $p = dhca_fighter_profile($mk($b,$w,$sw)['perf']); return $p['key']; };
	ok($k(20, 10, 7) === 'reliable', 'exactly ' . DHCA_RELIABLE_PCT . '% is not Reliable');
	ok($k(20, 10, 6) === 'even',     'just under ' . DHCA_RELIABLE_PCT . '% is not Even');
	ok($k(20, 10, 4) === 'even',     'exactly ' . DHCA_RISKY_PCT . '% is not Even');
	ok($k(20, 10, 3) === 'risky',    'under ' . DHCA_RISKY_PCT . '% is not Risky');
	ok($k(DHCA_PROFILE_MIN, 0, 0) === 'winless', 'the gate with no wins is not Winless');
	ok($k(DHCA_PROFILE_MIN - 1, 1, 1) === 'unproven', 'one battle under the gate is not Unproven');

	/* Each chip hides when empty, like Attackers and Defenders. */
	ok(strpos($g, 'if (!$dhcg_pcounts[$pk]) continue;') !== false,
	   'a word with no Fighters still draws a chip, which leads to an empty grid');
}

echo "\nthe two tally functions return the same shape\n";
{
	/*
	 * THE BUG THIS EXISTS FOR, and it reached a live page.
	 *
	 * dhcarena-lib.php has two functions that both return "a Fighter's
	 * tallies": dhca_fighter_stats() for one Fighter and
	 * dhca_performance() in bulk. They returned DIFFERENT SHAPES -- the
	 * bulk one had no losses, survived_wins or fell_in_wins -- and
	 * nothing anywhere said so. Code written against either works
	 * against the other right up until it reads a column only the long
	 * shape has, and then it prints an undefined-key warning into the
	 * page, because display_errors is on on this host.
	 *
	 * That is what the Record filters and the Winningest sort did on
	 * their first day: dhca_fighter_profile() reads survived_wins, the
	 * sort reads losses, and the Collection feeds both from the bulk
	 * function.
	 *
	 * READ OUT OF THE SOURCE, both of them, because the whole failure is
	 * that the shapes can drift apart and no fixture notices.
	 */
	$lib = file_get_contents(__DIR__ . '/dhcarena-lib.php');
	$keys = function ($fn) use ($lib) {
		$a = strpos($lib, 'function ' . $fn . '(');
		if ($a === false) return array();
		$end = strpos($lib, "\n}", $a);
		$body = substr($lib, $a, $end - $a);
		/* The zero row is what every consumer can rely on being present. */
		if (!preg_match('/\$z\s*=\s*array\(([^;]*)\);/s', $body, $m)) return array();
		preg_match_all("/'(\w+)'\s*=>/", $m[1], $k);
		sort($k[1]);
		return $k[1];
	};
	$bulk = $keys('dhca_performance');
	$one  = $keys('dhca_fighter_stats');
	ok($bulk, 'could not read the zero row out of dhca_performance()');
	ok($one,  'could not read the zero row out of dhca_fighter_stats()');

	/* Everything the single-Fighter shape has, the bulk one must have --
	   the bulk one may carry extras (it adds `survived`). */
	$missing = array_diff($one, $bulk);
	ok(!$missing,
	   'dhca_performance() does not return ' . implode(', ', $missing)
	 . ' -- anything reading those off a bulk row prints a warning onto a live page');

	/* And the query actually selects what the zero row promises, or the
	   key exists as a 0 that is never filled and every number is wrong
	   in silence, which is worse than a warning. */
	$a = strpos($lib, 'function dhca_performance(');
	$body = substr($lib, $a, strpos($lib, "\n}", $a) - $a);
	preg_match_all('/AS (\w+)/', $body, $sel);
	foreach ($bulk as $k) {
		ok(in_array($k, $sel[1], true),
		   'dhca_performance() zeroes ' . $k . ' but never selects it, so it stays 0 forever');
	}

	/* The consumers, named, so adding a third reader of a missing column
	   fails here rather than in production. */
	$prof = substr($lib, strpos($lib, 'function dhca_fighter_profile('));
	$prof = substr($prof, 0, strpos($prof, "\n}"));
	preg_match_all("/\\\$all\['(\w+)'\]/", $prof, $pk);
	foreach (array_unique($pk[1]) as $k) {
		ok(in_array($k, $bulk, true),
		   'dhca_fighter_profile() reads ' . $k . ', which a bulk row does not have');
	}
	$g = file_get_contents(__DIR__ . '/dhcgallery.php');
	preg_match_all("/\\\$all\['(\w+)'\]/", $g, $gk);
	foreach (array_unique($gk[1]) as $k) {
		ok(in_array($k, $bulk, true),
		   'dhcgallery.php reads ' . $k . ' off a bulk row, which does not have it');
	}
}

echo "\nWinningest is a power board, not a volume board\n";
{
	/*
	 * THE THREE WAYS TO SORT THIS AND WHY ONLY ONE WORKS. Measured on
	 * four real shapes of record:
	 *
	 *   win RATE    5W 0L (100%) beats 40W 30L. The gate is only
	 *               DHCA_PROFILE_MIN battles, so the top of the board is
	 *               whoever played least.
	 *   TOTAL wins  8W 32L (20%) beats 5W 0L, because eight is more than
	 *               five. A Fighter losing four of five above an
	 *               undefeated one is not a power board.
	 *   NET         22W 8L, 40W 30L, 5W 0L, 8W 32L. Volume counts, losing
	 *               costs, five games cannot top it.
	 *
	 * The page sorts on net. This fails if it ever goes back to either of
	 * the others, which both look reasonable in a diff.
	 */
	$g = file_get_contents(__DIR__ . '/dhcgallery.php');
	ok(strpos($g, "'pwin' => ''") !== false, 'the Winningest sort is gone');
	ok(strpos($g, "(int) \$all['wins'] - (int) \$all['losses']") !== false,
	   'Winningest no longer sorts on wins less losses');
	ok(strpos($g, "\$all['winpct']") === false,
	   'it sorts on the win RATE, so five unbeaten battles tops the board');

	$z = array('battles'=>0,'wins'=>0,'losses'=>0,'survived'=>0,
	           'survived_wins'=>0,'fell_in_wins'=>0,'dealt'=>0);
	$mk = function ($n, $b, $w) use ($z) {
		$one  = array_merge($z, array('battles'=>$b, 'wins'=>$w, 'losses'=>$b-$w,
		                              'survived'=>$w, 'survived_wins'=>$w, 'dealt'=>$b*100));
		$half = array_merge($z, array('battles'=>intdiv($b,2), 'wins'=>intdiv($w,2),
		        'losses'=>intdiv($b-$w,2), 'survived'=>intdiv($w,2),
		        'survived_wins'=>intdiv($w,2), 'dealt'=>intdiv($b*100,2)));
		return array('name'=>$n,
		             'perf'=>dhca_performance_score(array('all'=>$one,'attack'=>$half,'defend'=>$half)));
	};
	$rows = array($mk('five-oh',5,5), $mk('grinder',70,40), $mk('solid',30,22),
	              $mk('loser',40,8), $mk('unfought',0,0));
	/* The page's own comparator. */
	$val = function ($r) { $a = $r['perf']['all']; return (int)$a['wins'] - (int)$a['losses']; };
	usort($rows, function ($a, $b) use ($val) {
		$ap = !empty($a['perf']['all']['proven']); $bp = !empty($b['perf']['all']['proven']);
		if ($ap !== $bp) return $bp <=> $ap;
		if (!$ap) return 0;
		return $val($b) <=> $val($a);
	});
	$order = array();
	foreach ($rows as $r) $order[] = $r['name'];
	ok($order === array('solid', 'grinder', 'five-oh', 'loser', 'unfought'),
	   'Winningest ordered them ' . implode(' > ', $order));
	/* The two specific inversions the other measures produce. */
	ok(array_search('grinder', $order) < array_search('five-oh', $order),
	   'a 5-0 Fighter outranks one that has won forty, which is the win-rate board');
	ok(array_search('five-oh', $order) < array_search('loser', $order),
	   'a Fighter losing four of five outranks an undefeated one, which is the total-wins board');
	/* And a Fighter nobody has fielded is last, never treated as a zero
	   mixed in with the records. */
	ok(end($order) === 'unfought', 'an unfought Fighter is interleaved with the proven ones');
	/* And in the PAGE, not only in the copy of the comparator above: an
	   unproven Fighter has no evidence, and sorting it as a zero would
	   bury it under one that has demonstrably never landed a hit. */
	ok(preg_match('/if \(\$ap !== \$bp\) return \$bp <=> \$ap;/', $g) === 1,
	   'the page no longer floats proven Fighters above unproven ones, so "no record" sorts '
	 . 'as if it were a record of zero');

	/*
	 * NOT ONE OF dhca_proven_axes(). Each of those is a claim the traits
	 * make, measured -- the panel sets proven rank beside claimed rank and
	 * the gap is the finding. No arrangement of traits predicts a win
	 * rate, so adding it there would put a fourth chip in the Fighter
	 * panel with nothing on the other side of the comparison.
	 */
	$axes = dhca_proven_axes();
	ok(!isset($axes['win']) && !isset($axes['wins']),
	   'wins was added to the proven axes, which gives the Fighter panel a rank with no claim '
	 . 'to compare it against');
	foreach ($axes as $k => $meta) {
		ok(!empty($meta['claim']), 'proven axis ' . $k . ' has no claimed counterpart');
	}
}

/* ---------- the "assembled when" filter --------------------------------- */
/*
 * THE CLOCK IS THE WHOLE RISK HERE, and it is invisible in a screenshot.
 *
 * created_at is written with NOW() inside the INSERT, so it carries the
 * DATABASE SERVER'S timezone -- and dhc-fighter-modal.php prints that string
 * straight out with no conversion, so the date a player reads on the card is
 * in that same clock. PHP on this platform runs America/Chicago. Compute
 * midnight with date() and the boundary lands somewhere other than where the
 * displayed date changes, which makes the filter disagree with the timestamp
 * printed beside it -- and nothing about that looks wrong until somebody
 * assembles a Fighter near midnight and it files under yesterday.
 *
 * So the windows are evaluated in SQL and PHP only reads flags. These
 * assertions are what keep it that way.
 */
$gal = no_comments((string) file_get_contents(__DIR__ . '/dhcgallery.php'));
echo "\nassembled-when filters by the clock that stamped the row\n";
ok(preg_match('~\(f\.created_at >= CURDATE\(\)\)\s*AS w_today~', $gal) === 1,
   'today is not computed in SQL, so it is not in the clock created_at was written in');
ok(preg_match('~\(f\.created_at >= DATE_SUB\(CURDATE\(\), INTERVAL WEEKDAY\(CURDATE\(\)\) DAY\)\)\s*AS w_week~', $gal) === 1,
   'this week is not the calendar week computed in SQL');
ok(preg_match("~\(f\.created_at >= DATE_FORMAT\(CURDATE\(\), '%Y-%m-01'\)\)\s*AS w_month~", $gal) === 1,
   'this month is not computed in SQL');
/* The filter must read the flags. A date comparison in PHP is the bug these
   exist to prevent, and it would pass every check above by sitting beside
   them. */
foreach (array('today', 'week', 'month') as $wk) {
	/* \s+ around the &&: the three lines are column-aligned, so 'week' and
	   'month' carry extra spaces that a single-space pattern missed. */
	ok(preg_match('~\$dhcg_when === .' . $wk . '.\s+&& empty\(\$r\[.w_' . $wk . '.\]\)~', $gal) === 1,
	   "the $wk filter does not read the flag SQL worked out");
}
ok(preg_match('~(strtotime|date)\s*\([^)]*\)\s*(<=?|>=?)\s*\$r\[.created_at.\]~', $gal) !== 1
   && strpos($gal, "strtotime(\$r['created_at'])") === false,
   'a created_at boundary is being compared in PHP, which is a different clock from the one on the card');

echo "\nand it is the calendar week, deliberately not the season\n";
/*
 * gauntletGetWeekStart() is Thursday 4pm CT because that is when the
 * competitive season rolls, and db.php is emphatic that inventing a Monday
 * near a weekly BOARD would quietly move it. This is the opposite case: a
 * browse filter is not a board, and on a Thursday evening a season week would
 * hide everything built on Tuesday. Pinned in both directions so the choice
 * stays a choice rather than drifting into either.
 */
ok(strpos($gal, 'gauntletGetWeekStart') === false,
   'the gallery now uses the season week, so "this week" hides Fighters built earlier in the calendar week');
ok(strpos($gal, 'not the Thursday season the leaderboards run on') !== false,
   'the chip no longer says which week it means, so the two definitions are indistinguishable to a player');

echo "\nthe control cannot reach the page as anything else\n";
ok(preg_match("~in_array\(\\\$dhcg_when, array\('today', 'week', 'month'\), true\)\) \\\$dhcg_when = '';~", $gal) === 1,
   'the when control is not whitelisted to the three windows');

echo "\nthe chips count every Fighter, and vanish when there are none\n";
/* Counted in the pass over $dhcg_all -- the same place tier and kit are
   counted -- so a chip reads the same whatever else is selected. Counting
   over $dhcg_rows would make the numbers change as you clicked. */
ok(preg_match('~\$dhcg_when_counts\[.today.\]\+\+~', $gal) === 1
   && preg_match('~foreach \(\$dhcg_all as \$i => \$row\) \{[\s\S]{0,700}\$dhcg_when_counts~', $gal) === 1,
   'the when counts are not taken over every Fighter, so they move as other filters are clicked');
ok(preg_match('~if \(\$dhcg_when_counts\[.month.\]\):~', $gal) === 1,
   'the chip group is not gated on the widest window, so a quiet month shows three chips reading 0');
/* And it composes: the chip has to go through dhcg_url() or clicking it
   throws away the tier and kit the player already picked. */
ok(preg_match("~dhcg_url\(array\('when' => \\\$wk\)\)~", $gal) === 1,
   'the when chips do not build their link through dhcg_url(), so they drop every other filter');

echo "\n" . ($fail ? "FAILED: $fail check(s)\n" : "all gallery checks passed\n");
exit($fail ? 1 : 0);
