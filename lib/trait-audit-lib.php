<?php
/*
 * lib/trait-audit-lib.php -- the trait-name rules, in one place.
 *
 * TWO PAGES READ THESE: the admin audit, and the public page the artist
 * curates on. They have to agree about what is wrong and what is
 * suggested, or the admin is reviewing answers to questions the artist
 * was never asked. Every other pair of copies in this codebase has
 * drifted eventually, so there is one copy.
 *
 * THE RULES ARE MECHANICAL BY DESIGN. Each answers something checkable:
 * a lost apostrophe, a series numbered three ways, a name that is still
 * a slug. Anything needing taste is left to a person with the art in
 * front of them, which is the entire point of the artist's page.
 *
 * EVERY FINDING CARRIES TWO EXPLANATIONS. `why` is the short one for the
 * admin table; `plain` is written for somebody who did not build this
 * and does not care what a slug is. The artist's page shows `plain`.
 *
 * THIS IS A ONE-SHOT PASS AND THE RULES MUST NOT PRETEND OTHERWISE.
 * These names are going on a mint. Once a trait is minted its name is
 * part of the collection: it cannot be corrected later, and changing one
 * partway through a mint splits a trait in two and ruins the rarity of
 * both halves. So nothing here may be justified by "a later pass will
 * tidy it up" -- there is no later pass. Where a rule asks for a choice
 * that cannot be taken back, notably `lone`, the finding says so rather
 * than presenting it as routine formatting.
 */

/** "a", "a and b", "a, b and c" -- for a sentence a person has to read. */
function ta_list($items) {
	$items = array_values($items);
	if (count($items) < 2) return implode('', $items);
	$last = array_pop($items);
	return implode(', ', $items) . ' and ' . $last;
}

/** Every name in a category, so the series rules can look sideways. */
function ta_names($items) {
	$out = array();
	foreach ($items as $slug => $v) $out[$slug] = isset($v['name']) ? (string) $v['name'] : '';
	return $out;
}

/*
 * The base of a numbered name: "DH Nebula #02" -> "DH Nebula".
 *
 * A TRAILING NUMBER ONLY COUNTS AS A SERIES INDEX WHEN A SPACE SITS
 * BEFORE IT. MK100, MK200, MK300 and C38 are model designations -- the
 * number is part of the word. Reading those as a series put MK100 and
 * MK200 in one set "missing" 198 members, and would have proposed
 * renaming a Mark 100 to #01.
 */
function ta_base($name) {
	$name = trim($name);
	return preg_match('/^(.*\S)\s+#?\d+$/', $name, $m) ? $m[1] : $name;
}
function ta_num($name)  { return preg_match('/\s#?(\d+)$/', trim($name), $m) ? $m[1] : null; }

/*
 * EVERY NUMBERED SERIES IN THE COLLECTION, and the number each member
 * ought to carry. Returned keyed "cat|base"; members are in final order
 * with 'want' set to the number they should end up with.
 *
 * HOW A SLOT IS DECIDED, because this is the whole rule:
 *
 *   A member that already has a number KEEPS it. Churning "#03" into
 *   "#02" to close ranks renames art that was never wrong, and breaks
 *   whatever the artist has on their own disk.
 *
 *   A member with NO number takes the lowest free slot. That is almost
 *   always #01 -- "Cyborg Stryker" beside "#02" and "#03" is plainly
 *   the first -- but where a "1" already exists the unnumbered one goes
 *   after it instead of fighting it for the same name.
 *
 *   A slot still free BELOW the highest number is a GAP: either a trait
 *   is missing from the collection or a number was skipped. Nothing can
 *   be renamed to fix that, so it is reported and left to a person.
 *
 * Tethered weapon halves are left out entirely. A weapon and its strap
 * are two parts of one thing, not members one and two of a set.
 */
/*
 * BASES THAT LOOK LIKE A SERIES AND ARE NOT.
 *
 * ta_series() groups by what is left after stripping a trailing number,
 * which is right nearly always and wrong when the shared words are a
 * description rather than a family name. "Broken XLON Repeater" and
 * "Broken XLON Repeater 1" look like members one and two of a set. They
 * are not: one is an intact screen with static on it and the other has
 * the glass smashed. The adjective belongs to only one of them, which is
 * why the original collection minted them as two separate traits --
 * XLON Repeater and Broken XLON Repeater -- with no numbers at all.
 *
 * Keyed "category|base".
 */
function ta_not_a_series() {
	return array(
		'head|Broken XLON Repeater' => 'Two different states of the screen, not two of the same thing.',
	);
}

function ta_series() {
	static $cache = null;
	if ($cache !== null) return $cache;

	$idx = ta_index(); $teth = ta_tethered(); $cache = array();

	foreach ($idx as $cat => $items) {
		if (!is_array($items)) continue;
		$groups = array();
		foreach ($items as $slug => $v) {
			if (isset($teth[$slug])) continue;
			$name = trim((string) ($v['name'] ?? ''));
			if ($name === '') continue;
			/* "DH Cop #03 1" is not the first of a "DH Cop #03" series.
			   It is a second thing wearing the third one's name, and the
			   `double` rule below handles it. Left in, it forms a group of
			   one and gets told to call itself "DH Cop #03 #01". */
			if (preg_match('/\s#?\d+$/', ta_base($name))) continue;
			$groups[ta_base($name)][] = array(
				'cat' => $cat, 'slug' => $slug, 'name' => $name,
				'num' => ta_num($name) === null ? null : (int) ta_num($name));
		}

		$notSeries = ta_not_a_series();
		foreach ($groups as $base => $rows) {
			if (isset($notSeries[$cat . '|' . $base])) continue;
			$taken = array();
			foreach ($rows as $r) if ($r['num'] !== null) $taken[$r['num']] = true;
			if (!$taken) continue;            /* nothing numbered: not a series */

			/* Numbered members first, in their own order, then the rest. */
			usort($rows, function ($a, $b) {
				if (($a['num'] === null) !== ($b['num'] === null)) return $a['num'] === null ? 1 : -1;
				if ($a['num'] !== null) return $a['num'] - $b['num'];
				return strcmp($a['slug'], $b['slug']);
			});

			$slot = 1;
			foreach ($rows as $k => $r) {
				if ($r['num'] !== null) { $rows[$k]['want'] = $r['num']; continue; }
				while (isset($taken[$slot])) $slot++;
				$rows[$k]['want'] = $slot; $taken[$slot] = true;
			}
			usort($rows, function ($a, $b) { return $a['want'] - $b['want']; });

			$missing = array();
			for ($i = 1; $i <= max(array_keys($taken)); $i++) if (empty($taken[$i])) $missing[] = $i;

			$cache[$cat . '|' . $base] = array(
				'cat' => $cat, 'base' => $base, 'rows' => $rows, 'missing' => $missing);
		}
	}
	return $cache;
}

/** How a number is written everywhere: two digits behind a hash. */
function ta_numbered($base, $n) { return $base . ' #' . str_pad((string) (int) $n, 2, '0', STR_PAD_LEFT); }

/** A series looked up by its base name, or null. */
function ta_series_of_base($cat, $base) {
	$all = ta_series();
	return $all[$cat . '|' . $base] ?? null;
}

/** The series a trait belongs to, or null. */
function ta_series_of($cat, $slug) {
	foreach (ta_series() as $key => $s) {
		foreach ($s['rows'] as $r) if ($r['slug'] === $slug && $s['cat'] === $cat) return $s + array('key' => $key);
	}
	return null;
}

/** The trait index, loaded once. */
function ta_index() {
	static $idx = null;
	if ($idx !== null) return $idx;
	$f = dirname(__DIR__) . '/dhc/web/trait-index.json';
	$idx = is_file($f) ? (json_decode(file_get_contents($f), true) ?: array()) : array();
	return $idx;
}

/** Slugs that are one half of a tethered weapon. */
function ta_tethered() {
	$t = defined('DHCF_TETHERED') ? DHCF_TETHERED : array();
	return is_array($t) ? $t : array();
}

function ta_rule_labels() {
	return array(
		'creative'   => 'Name does not fit the art',
		'tether'     => 'Reads like a variant but is a weapon half',
		'category'   => 'Named as a different body part',
		'gap'        => 'Gap in the numbering',
		'lone'       => 'Numbered but has no set',
		'double'     => 'Numbered twice',
		'apostrophe' => 'Lost apostrophe',
		'periods'    => 'Periods in an initialism',
		'padding'    => 'Number not padded to two digits',
		'series'     => 'First of a series has no number',
		'number'     => 'Number written without a #',
		'spelling'   => 'Spelling',
		'mismatch'   => 'Name says something the filename does not',
		'case'       => 'Capitalisation',
		'raw'        => 'Never given a real name',
	);
}

/*
 * The order findings are shown in: worst kind first, not alphabetical.
 * An artist working down a list should meet the ones that change meaning
 * before the ones that change punctuation.
 */
function ta_rule_order() {
	return array('creative', 'tether', 'category', 'double', 'raw', 'mismatch', 'gap', 'lone', 'spelling',
	             'apostrophe', 'periods', 'series', 'padding', 'number', 'case');
}

function ta_check($cat, $slug, $name, $names, $tether) {
	$f = array();

	/*
	 * A NAME JUDGED AGAINST THE PICTURE. First, because a trait whose
	 * name describes the wrong thing cannot be fixed by punctuating it.
	 */
	$cr = ta_creative();
	if (isset($cr[$cat . '/' . $slug])) {
		$c = $cr[$cat . '/' . $slug];
		$f[] = array('creative', $c[0], $c[1], $c[2]);
	}

	/* A LOST APOSTROPHE. The slug was made from a possessive and the
	   apostrophe did not survive, so "XLON's" became "XLON s" -- or
	   "XLONs", or in one case "XLONs s". */
	if (preg_match('/\bs\s+s\b/i', $name) || preg_match('/\b([A-Z]{2,})\s+s\b/', $name)
	    || preg_match('/\b([A-Z]{2,})s\b/', $name)) {
		$fix = preg_replace('/\b([A-Z]{2,})s\s+s\b/', '$1\'s', $name);
		$fix = preg_replace('/\b([A-Z]{2,})\s+s\b/', '$1\'s', $fix);
		$fix = preg_replace('/\b([A-Z]{2,})s\b(?!\')/', '$1\'s', $fix);
		if ($fix !== $name) $f[] = array('apostrophe',
			'Possessive lost when the slug was made',
			'This was meant to be a possessive, but the apostrophe was lost somewhere in the pipeline, so it reads as a stray letter.',
			$fix);
	}

	/*
	 * THE NUMBERING RULES DO NOT APPLY TO A TETHERED HALF. Those are not
	 * variants of anything -- they are a weapon and the strap that carries
	 * it -- and the tether rule below owns both their names. Without this,
	 * "DH Spike Blaster" gets told it is the unnumbered first of a series
	 * whose only other member is about to stop being a number at all.
	 */
	$isTether = isset($tether[$slug]);
	$base = ta_base($name); $num = ta_num($name);

	/*
	 * A NAME NUMBERED TWICE: "DH Cop #03 1". Whatever was meant, it now
	 * says it is the first of a series called "DH Cop #03" -- a series
	 * named after the third member of another one. Almost always this is
	 * one more piece in the parent set that got filed as a variant, so
	 * the suggestion is the next free number in that set.
	 */
	if (!$isTether && $num !== null && preg_match('/\s#?\d+$/', $base)) {
		$parent = ta_base($base);
		$taken  = array();
		foreach ($names as $n2) {
			if (ta_base($n2) === $parent && ta_num($n2) !== null) $taken[(int) ta_num($n2)] = true;
		}
		$slot = 1; while (isset($taken[$slot])) $slot++;
		$f[] = array('double', 'Numbered twice: a number inside the name and another on the end',
			'This name has two numbers in it, so it reads as the first of a set called "' . $base . '" - a set named after one member of another set. If it is really one more ' . $parent . ', it wants the next free number in that set.',
			ta_numbered($parent, $slot));
	}

	/*
	 * NUMBERING, decided by the series rather than by this one name.
	 * ta_series() has already worked out which slot every member holds;
	 * all that is left here is to say why the name does not match it.
	 * One format across the whole collection: #01, two digits, always.
	 */
	$canon = $name;
	$ser = $isTether ? null : ta_series_of($cat, $slug);
	if ($ser) {
		$want = null;
		foreach ($ser['rows'] as $r) if ($r['slug'] === $slug) $want = $r['want'];
		$target = ta_numbered($base, $want);
		$canon  = $target;

		/*
		 * A NUMBER THAT POINTS AT ANOTHER TRAIT RATHER THAN COUNTING THIS
		 * ONE. "Damaged DH Cop #1" is not the first of a set of damaged
		 * cops -- there is only one. The 1 says WHICH DH Cop it is the
		 * damaged version of, and the config agrees: damaged-dh-cop-1
		 * borrows dh-cop's armless plate because the two are pixel
		 * identical outside the arms.
		 *
		 * Detected by dropping the leading qualifier and looking for a
		 * real series underneath that actually holds that number, so it
		 * cannot fire on a name that merely starts with an adjective. The
		 * number then has to track whatever the parent ends up as.
		 */
		if (count($ser['rows']) === 1 && $num !== null && strpos($base, ' ') !== false) {
			$tail = substr($base, strpos($base, ' ') + 1);
			$parent = ta_series_of_base($cat, $tail);
			if ($parent) {
				foreach ($parent['rows'] as $pr) {
					if ((int) $pr['want'] !== (int) $num) continue;
					$want = ta_numbered($base, $num);
					if ($name !== $want) {
						$f[] = array('padding', 'Number points at another trait, and is written differently from it',
							'The number here is not counting this trait - there is only one of these. It says which "' . $tail . '" this is the ' . strtolower(strtok($base, ' ')) . ' version of, which is "' . ta_numbered($tail, $num) . '". It should be written the same way that one is.',
							$want);
					}
					return $f;
				}
			}
		}

		/*
		 * A NUMBER ON THE ONLY PIECE IN ITS SET. It promises siblings that
		 * do not exist, so the number comes off rather than getting tidied
		 * into #03 -- padding it just makes a better-formatted promise.
		 * Superbug 3 is the case: there is no Superbug 1 or 2 anywhere in
		 * the collection or in the originals.
		 *
		 * This OWNS the trait's whole numbering verdict. Without the early
		 * return the gap rule also fires ("this set skips #01 and #02"),
		 * which is true and useless: there is no set.
		 */
		if (count($ser['rows']) === 1 && $num !== null) {
			$f[] = array('lone', 'Numbered, but nothing else is in the set',
				'This carries a number but it is the only trait with this name - there is no second one'
					. ($ser['missing'] ? ', and nothing holds the numbers below it either' : '')
					. '. A number on a lone piece promises a set that does not exist, so unless the rest of it is coming, the number should come off.'
					. ' This one is worth a moment: it cannot be revisited. Drop the number and a later piece has to live beside an unnumbered original; keep it and the gap below it is permanent. Either is fine, but the choice is made once.',
				$base);
			return $f;
		}

		if ($name !== $target) {
			if ($num === null) {
				$f[] = array('series', 'Others in this series are numbered, this one is not',
					'There are other traits with this same name and a number after them, so as it stands this one reads as a different thing rather than as part of the set. ' . ($want > 1
						? 'Number ' . sprintf('%02d', $want) . ' is the first one free -- #01 is already taken by another trait.'
						: 'Nothing else holds #01, so this is the first of the set.'),
					$target);
			} else if (strpos($name, '#') === false) {
				$f[] = array('number', 'Trailing number with no #',
					'Numbered traits here are written #01, #02 and so on. This one has a bare digit, so it reads as part of the name rather than as a number in a set.',
					$target);
			} else {
				$f[] = array('padding', 'Number not padded to two digits',
					'The collection uses two digits throughout - #01 rather than #1. It keeps everything sorting in order and reads as deliberate rather than as a counter somebody stopped keeping.',
					$target);
			}
		}

		/*
		 * A HOLE IN THE SEQUENCE. Reported against the LOWEST member so it
		 * is raised once per series rather than once per member, and with
		 * no suggestion: a missing number is either a trait that is not in
		 * the collection or a number that was skipped, and renaming
		 * something cannot tell those apart.
		 */
		if ($ser['missing'] && $ser['rows'][0]['slug'] === $slug) {
			$f[] = array('gap', 'Gap in the numbering: ' . implode(', ', array_map(
					function ($n) { return '#' . sprintf('%02d', $n); }, $ser['missing'])),
				'This set skips ' . ta_list(array_map(function ($n) { return '#' . sprintf('%02d', $n); }, $ser['missing']))
					. '. Either those pieces exist and are not in the collection, or the numbering jumped and should close up. Worth settling before anything is minted - in a numbered set, a skipped number reads as a piece somebody is missing.',
				'');
		}
	}

	/*
	 * PERIODS IN AN INITIALISM, where the collection uses none anywhere
	 * else. DH appears in 32 names and XLON in 15, and neither takes a
	 * period; nor do DHC2, DM, VR, TF, WW2, MK100 or ZX350. Four traits
	 * break it, and all four start with U.
	 */
	if (preg_match('/\b[A-Z]\.(?:[A-Z]\.)*/', $canon)) {
		$fix = preg_replace_callback('/\b([A-Z]\.(?:[A-Z]\.)*)/',
			function ($m) { return str_replace('.', '', $m[1]); }, $canon);
		if ($fix !== $canon) {
			$f[] = array('periods', 'Periods in an initialism, which nothing else uses',
				'No other initialism in the collection takes periods - DH is in 32 names and XLON in 15, and neither has one. Dropping them also matches the original collection, which minted this as UE, never U.E. If the letters stand for words, spelling them out would read better than either - there is a question about that at the bottom of this page, and we would genuinely like to know.',
				$fix);
		}
	}

	/*
	 * A NAME WHOSE LAST WORD IS A DIFFERENT BODY PART FROM THE SLOT IT IS
	 * FILED IN -- a head called a Torso. Only the last word is checked,
	 * which is what keeps "Head Chopper" (an arm) and "Bio Circuit Head
	 * Port" (headgear) out of it: there the body part is the object, not
	 * the thing being named.
	 */
	$partOf = array(
		'torso' => 'torso', 'head' => 'head',
		'arm' => 'arms', 'arms' => 'arms', 'hand' => 'arms', 'hands' => 'arms',
		'mask' => 'headgear', 'helm' => 'headgear', 'helmet' => 'headgear',
		'visor' => 'headgear', 'crown' => 'headgear',
	);
	$words = explode(' ', $name);
	$last  = strtolower(preg_replace('/[^A-Za-z]+$/', '', (string) end($words)));
	if ($last !== '' && isset($partOf[$last]) && $partOf[$last] !== $cat) {
		$f[] = array('category', 'Named a ' . $last . ' but filed under ' . $cat,
			'This is in the ' . $cat . ' slot but the name calls it a ' . $last . ', which belongs to the ' . $partOf[$last] . ' slot. In minted metadata the slot and the name sit side by side, so one of the two is going to read as a mistake. Either the name should describe what it actually is, or it is filed in the wrong place.',
			'');
	}

	/* STILL A SLUG. */
	if ($name === $slug) {
		$f[] = array('raw', 'The name is the slug, never humanised',
			'This never got a readable name at all - what is showing is the internal filename.',
			ucwords(str_replace('-', ' ', $slug)));
	}

	/* A LOWERCASE WORD THAT IS NOT A JOINING WORD. */
	$small = array('and','of','the','in','on','a','an','to','s');
	foreach (preg_split('/\s+/', $name) as $w) {
		if ($w === '' || !preg_match('/^[a-z]/', $w)) continue;
		if (in_array(strtolower($w), $small, true)) continue;
		$f[] = array('case', 'Lowercase word in a title-cased set',
			'Every other trait is title case. This one has a lowercase word in it.',
			ucwords($name));
		break;
	}

	/*
	 * A TETHERED HALF NAMED WRONG, and WHICH half it is cannot be read
	 * off the slug.
	 *
	 * Every two-part weapon is a back piece plus the strap or sash that
	 * carries it across the body, and the FRONT half is the strap. The
	 * collection says so for five pairs -- Scythe Sash, Skull Krusher
	 * Sash, Bio Weapon Strap, Bone Blaster 3X Strap, Soul Harvester
	 * Strap -- and the three Maxingo delivered pre-split say nothing.
	 *
	 * THE SUFFIX IS NOT THE ANSWER. Two of those three put the '-1' on
	 * the FRONT half and Lil Fren puts it on the BACK, so a rule reading
	 * the trailing number names Lil Fren's pair exactly backwards. It
	 * did, until the owner caught it: the strap was being called the
	 * weapon and the weapon the strap. dhcf_is_strap_half() asks
	 * $dhc_weapon_front, which is what the assembler draws from.
	 */
	if (isset($tether[$slug])) {
		$isFront = function_exists('dhcf_is_strap_half') && dhcf_is_strap_half($slug);
		$saysStrap = (bool) preg_match('/\b(Strap|Sash|Belt)$/i', $name);
		if ($isFront && !$saysStrap) {
			$f[] = array('tether', 'Front half of a two-part weapon, not named as a strap',
				'This is the strap, not the weapon. It is the piece that crosses in front of the body and carries the real weapon behind it, and every other pair in the collection says so in the name - Scythe Sash, Soul Harvester Strap, Bio Weapon Strap. This one does not, so it reads as a weapon in its own right.',
				ta_base($name) . ' Strap');
		} else if (!$isFront && preg_match('/\s\d+$/', $name)) {
			$f[] = array('tether', 'Back half of a two-part weapon, named like a variant',
				'This is the actual weapon - the piece that hangs behind the body - and the trailing number makes it read as "number one of two". Its partner is the strap that carries it, so this one should just be the weapon name.',
				ta_base($name));
		}
	}

	/* SPELLING AND HOUSE STYLE. */
	$sp = array(
		'Sorceror' => array('Sorcerer', 'Spelled Sorcerer.'),
		'Ddos'     => array('DDoS', 'DDoS is the usual capitalisation for a denial-of-service attack.'),
		'Centinel' => array('Sentinel', 'Spelled Sentinel elsewhere in the collection (there is a head trait called Sentinel), so one of the two is a typo.'),
	);
	foreach ($sp as $bad => $pair) {
		if (strpos($name, $bad) !== false) {
			$f[] = array('spelling', 'Spelling: ' . $bad . ' -> ' . $pair[0],
				$pair[1], str_replace($bad, $pair[0], $name));
		}
	}

	/* THE NAME SAYS SOMETHING THE FILENAME DOES NOT. */
	$nslug = preg_replace('/[^a-z0-9]+/', '-', strtolower($name));
	$nw = array_filter(explode('-', $nslug));
	$sw = array_filter(explode('-', $slug));
	$extra = array_filter(array_diff($nw, $sw), function ($w) {
		return strlen($w) > 2 && !ctype_digit($w);
	});
	if ($extra) {
		$f[] = array('mismatch', 'In the name but not the slug: ' . implode(', ', $extra),
			'The name carries "' . implode('", "', $extra) . '", which the filename does not. Usually that means one of the two was edited on its own, so it is worth checking which one matches the picture.',
			'');
	}

	return $f;
}

/** Every finding across the whole set, worst kind first. */
function ta_findings() {
	static $cache = null;
	if ($cache !== null) return $cache;

	$idx = ta_index();
	$tether = ta_tethered();
	$cats = function_exists('dhcf_categories')
		? dhcf_categories()
		: array('background','torso','arms','head','headgear','weapon','companion','effects');

	$out = array();
	foreach ($cats as $cat) {
		if (empty($idx[$cat])) continue;
		$names = ta_names($idx[$cat]);
		foreach ($idx[$cat] as $slug => $v) {
			$name = isset($v['name']) ? (string) $v['name'] : '';
			foreach (ta_check($cat, $slug, $name, $names, $tether) as $hit) {
				$out[] = array('cat' => $cat, 'slug' => $slug, 'name' => $name,
				               'rule' => $hit[0], 'why' => $hit[1],
				               'plain' => $hit[2], 'fix' => $hit[3]);
			}
		}
	}

	$order = array_flip(ta_rule_order());
	usort($out, function ($a, $b) use ($order) {
		$ra = $order[$a['rule']] ?? 99; $rb = $order[$b['rule']] ?? 99;
		if ($ra !== $rb) return $ra - $rb;
		if ($a['cat'] !== $b['cat']) return strcmp($a['cat'], $b['cat']);
		return strcmp($a['slug'], $b['slug']);
	});
	$cache = $out;
	return $out;
}

/*
 * One row per TRAIT for the artist's page, rather than one per finding.
 * A trait with three things wrong is still one decision and one name, and
 * asking three times is how a reviewer gives up half way.
 */
function ta_traits_to_review() {
	$by = array();
	foreach (ta_findings() as $f) {
		$k = $f['cat'] . '/' . $f['slug'];
		if (!isset($by[$k])) {
			$by[$k] = array('cat' => $f['cat'], 'slug' => $f['slug'], 'name' => $f['name'],
			                'issues' => array(), 'fix' => '');
		}
		$by[$k]['issues'][] = array('rule' => $f['rule'], 'plain' => $f['plain']);
		/* The first suggestion wins, and the rules are ordered worst-first,
		   so a weapon half is named a Strap rather than renumbered. */
		if ($by[$k]['fix'] === '' && $f['fix'] !== '') $by[$k]['fix'] = $f['fix'];
	}

	$rank = array_flip(ta_rule_order());
	$out  = array();
	foreach ($by as $k => $r) {
		$r['group']   = ta_group_key($r['cat'], $r['slug'], $r['name']);
		$r['related'] = ta_related($r['cat'], $r['slug'], $r['name']);
		$r['worst']   = 99;
		foreach ($r['issues'] as $i) $r['worst'] = min($r['worst'], $rank[$i['rule']] ?? 99);
		$out[$k] = $r;
	}

	/*
	 * HARDEST FIRST. A card with no suggestion on it is one where nobody
	 * here could work out what the trait should be called -- MK100 Torso,
	 * a head named after a torso whose art is neither. That is the one
	 * question only the artist can answer, and it should not be sitting
	 * underneath a pile of "we think this should be #01, yes?".
	 *
	 * A group inherits the hardest of its members so a pair or a set is
	 * still placed as one thing and its cards stay side by side.
	 */
	$best = array(); $hard = array();
	foreach ($out as $r) {
		$g = $r['group'];
		$needsEye = ($r['fix'] === '') ? 0 : 1;
		if (!isset($best[$g]) || $r['worst'] < $best[$g]) $best[$g] = $r['worst'];
		if (!isset($hard[$g]) || $needsEye < $hard[$g])   $hard[$g] = $needsEye;
	}
	uasort($out, function ($a, $b) use ($best, $hard) {
		if ($hard[$a['group']] !== $hard[$b['group']]) return $hard[$a['group']] - $hard[$b['group']];
		if ($best[$a['group']] !== $best[$b['group']]) return $best[$a['group']] - $best[$b['group']];
		if ($a['group'] !== $b['group']) return strcmp($a['group'], $b['group']);
		if (($a['fix'] === '') !== ($b['fix'] === '')) return $a['fix'] === '' ? -1 : 1;
		if ($a['worst'] !== $b['worst']) return $a['worst'] - $b['worst'];
		return strcmp($a['name'], $b['name']);
	});

	return ta_mark_groups(array_values($out));
}

/*
 * WHERE EACH RUN STARTS AND STOPS, over whatever list it is given.
 *
 * It has to be recomputed after any filtering, not carried over. The
 * artist's page drops the traits that are already settled, and the first
 * time it did that it dropped the last card of a run -- so the <div> the
 * run opened was never closed and the rest of the page rendered inside
 * it. The flags belong to the list being drawn, not to the audit.
 */
function ta_mark_groups($rows) {
	$rows = array_values($rows);
	$size = array();
	foreach ($rows as $r) $size[$r['group']] = ($size[$r['group']] ?? 0) + 1;
	foreach ($rows as $i => $r) {
		$rows[$i]['group_first'] = ($i === 0 || $rows[$i - 1]['group'] !== $r['group']);
		$rows[$i]['group_last']  = (!isset($rows[$i + 1]) || $rows[$i + 1]['group'] !== $r['group']);
		$rows[$i]['group_size']  = $size[$r['group']];
	}
	return $rows;
}

/*
 * NAMES THAT ARE FINE AS WORDS AND WRONG AS LABELS.
 *
 * Everything else in this file is mechanical -- a lost apostrophe, a
 * number that does not match its set -- and mechanical rules cannot see
 * that a trait called "V12 Punk Raider" is a picture of a hole in a
 * wall. These came from looking at all 229 pieces of art beside their
 * names, so they are a judgement and are written as one: the finding
 * says what the picture shows, and the decision stays with the artist.
 *
 * Keyed "category/slug" -> array(why, plain, suggestion or '').
 */
function ta_creative() {
	return array(

	/* --- the name describes something the picture is not --- */
	'head/mk100-torso' => array(
		'Art is a flame-pattern skull, not a torso and not the MK100 helm',
		'Two things are off here. It is in the head slot but called a torso, and the art is a yellow and red flame skull - it does not match the MK100 helmet that already carries that name. Whatever this is, "MK100 Torso" names neither the slot, the shape nor the set.',
		''),
	'head/v12-punk-raider' => array(
		'Art is a dark breach or void, with nothing raider about it',
		'The art is a black hole punched through a surface with cracks around it. There is no figure in it, so "V12 Punk Raider" reads as the name of a character rather than of the picture. Something about the breach itself would land better.',
		''),
	'headgear/merged' => array(
		'A single vague word',
		'"Merged" is the shortest name in the collection and the only one that describes a process rather than a thing. Beside names like "Mycelium Messiah" and "Code Prisoner Helmet" it reads as a placeholder that was never replaced.',
		''),
	'headgear/dh-destroyer' => array(
		'Art is a tentacled respirator; "Destroyer" names none of it',
		'The art is a dark gas mask with tentacles hanging off it. "Destroyer" is doing no work - it could sit on any trait in the set. The mask and the tentacles are the memorable part.',
		''),
	'headgear/dm-mask' => array(
		'What is left of DOOM Mask after the slashed Os were stripped',
		'The original collection minted this as "DØØM Mask". The slashed Os did not survive whatever wrote the filename, and "DM" is what was left - which is why the letters stand for nothing and appear nowhere else in the set. Worth restoring, either as DOOM Mask or with the slashed Os if they can be carried through the pipeline this time.',
		'DOOM Mask'),
	'weapon/axe' => array(
		'The plainest name in the collection, on distinctive art',
		'It is a bone-white double-bladed poleaxe and the only trait in the set named with one ordinary noun. Every weapon around it has a world attached - Soul Harvester, Electric Morning Star, Skull Krusher.',
		''),
	'weapon/dh-raider-equipment' => array(
		'"Equipment" names nothing',
		'This sits in the weapon slot, so "Equipment" is the one word that cannot tell anyone what it is. The art is a harness rig - naming the rig would do more.',
		''),
	'companion/demon-companion' => array(
		'The name repeats the slot it is filed in',
		'This is in the companion slot, so "Companion" is already said. It is the only companion whose name does this - the others are named for what they are, like Tardigrade Tank and Golden Isopunk.',
		''),
	'effects/love-demonstration' => array(
		'Reads as a translation artefact',
		'The art is two small hearts. "Love Demonstration" is not how this would be said in English - "demonstration" means a protest or a proof, not a display of affection. Something like Love Struck or Heartstruck keeps the joke and loses the stiffness.',
		''),

	/* --- the same idea written two ways inside one pair or set --- */
	'weapon/bio-weapon-strap' => array(
		'Two words, while the weapon it carries is one',
		'This is "Bio Weapon Strap" but the weapon it belongs to is "Bioweapon". They are halves of one thing and always drawn together, so they should be spelled the same way - and one word is both the commoner spelling and what the weapon\'s own filename already says.',
		'Bioweapon Strap'),
	'arms/deteriorated-mk100-blaster-arms' => array(
		'Deteriorated where the collection says Damaged',
		'Two other traits use "Damaged" for this same idea - Damaged DH Cop and Damaged MK100 Scuba Headgear - and this is the only "Deteriorated". It is the same state, so it should read the same way. "Broken" is deliberately left alone: a broken thing is smashed, not worn, which is a different idea and the XLON Repeater is the one that earns it.',
		'Damaged MK100 Blaster Arms'),
	'weapon/bone-blaster-3x' => array(
		'3X, where the collection\'s other blaster is 3K',
		'The collection has exactly two numbered blasters and they disagree: this one and "Influenza Blaster 3K". One X and one K reads as a typo rather than two models. 3K is the one to keep - it reads as 3000, which is an ordinary way to number a weapon, where 3X reads as a mark - so this is the one that moves. If you think 3X is the right house style instead, say so and the Influenza Blaster changes to match rather than this one.',
		'Bone Blaster 3K'),
	'companion/mk100-insekt' => array(
		'Same creature as the two Isopunks, named outside their set',
		'The art is the same segmented centipede as Golden Isopunk and Silver Isopunk, in orange. As "MK100 Insekt" it reads as a different creature from a different line.',
		'Orange Isopunk'),
	/*
	 * THIS FINDING WAS RIGHT AND ITS DESCRIPTION WAS WRONG. It read "the art
	 * is a gold pharaoh headdress worn over a skull" and proposed Headdress.
	 * The owner looked at it: a headdress is cloth and ornament, and this is
	 * a moulded shell with panel seams, a temple fastener and a chin and neck
	 * guard, with three skulls mounted on the brow. The side flare is the
	 * pharaoh reference; the object is armour. It is also the only Headdress
	 * in the collection against twelve Helmets, so the name was a category of
	 * one for no reason.
	 */
	'headgear/e-pharaoh-head' => array(
		'A helmet named as a head',
		'This is in the headgear slot and the art is a hard gold helmet - panelled shell, chin and neck guard, three skulls across the brow, with a pharaoh-style flare at the sides. It is the helmet, not the head, and Helmet is what the other twelve hard headpieces are called.',
		'E Pharaoh Helmet'),

	/* --- which member of a pair carries the adjective --- */
	'head/broken-xlon-repeater' => array(
		'The intact screen is the one called Broken',
		'There are two of these and only one of them is broken. This is the working screen with static on it; the other has the glass smashed and a black crack across it. So this one is simply the XLON Repeater - which is also exactly how the original collection minted the pair, as two separate traits rather than a numbered set.',
		'XLON Repeater'),
	'head/broken-xlon-repeater-1' => array(
		'The broken one, carrying a number it does not need',
		'This is the one with the glass actually smashed, so "Broken XLON Repeater" is its name - the trailing 1 only exists because the intact screen was using that name too. Once that one goes back to being the XLON Repeater, these are two separate traits and neither needs a number. The original collection minted them exactly that way.',
		'Broken XLON Repeater'),
	'headgear/cyber-voodoo' => array(
		'The voodoo-looking one is the second, not the first',
		'This one is an insectoid respirator with a tube. The other is a white-haired tribal mask with red horns, which is what anyone would point at if you said "voodoo". Worth deciding which deserves the plain name before the numbering is settled.',
		''),

	/* --- names borrowed from other people's franchises --- */
	'head/predator' => array(
		'A film franchise name, used plainly',
		'Three traits in the collection carry Predator and one carries Venom, both of which are active film and comic trademarks. This is the one that uses it with nothing else attached, which is the version that attracts attention. Worth changing before anything is minted.',
		''),
	'headgear/alien-predator' => array(
		'Two film franchise names in one trait',
		'"Alien" and "Predator" together is a specific film title, not a coincidence. The art is an orange insectoid helm and stands on its own without borrowing it.',
		''),
	'torso/cyber-venom-predator' => array(
		'Two more borrowed franchise names',
		'Venom and Predator are both live trademarks and both appear on other traits too. The art - red and purple plating with green spines - would carry a name of its own easily.',
		''),
	);
}

/*
 * QUESTIONS ABOUT THE WHOLE SET RATHER THAN ONE TRAIT.
 *
 * These cannot be cards. "Do arms end in Arms or Limbs" is one decision
 * that renames eleven traits, and asking it eleven times would get
 * eleven answers. Each is asked once, with the traits on both sides of
 * it listed so the size of the choice is visible.
 */
function ta_conventions() {
	return array(
		/*
		 * THIS USED TO ASK "Arms or Limbs?" AND THE ANSWER IS NEITHER.
		 *
		 * The owner settled it on 2026-12-30 and the names are already
		 * changed: a minted Fighter files the trait under a key that says
		 * "Arms", so repeating it in the value is the same as calling a
		 * weapon "Electric Morning Star Weapon". "Limbs" was worse than
		 * redundant - it means legs too, and no Fighter shows legs.
		 *
		 * Left here rather than deleted because the artist form summarises
		 * the rules the owner has implemented and offers a chance to
		 * disagree. Asking him to choose between two words that are both
		 * gone would waste the one pass he gets.
		 */
		array('key' => 'arms-or-limbs',
			'question' => 'Arm traits no longer end in Arms or Limbs. Agree?',
			'plain' => 'Nine arm traits ended in "Arms" or "Limbs" and nine did not. They all drop it now - Golden Cyborg Limbs is Golden Cyborg, Robo Crusher Arms is Robo Crusher - which also matches how that character\'s torso and head were already named. The slot is labelled Arms wherever the trait is shown, so the word was being said twice. Two are left alone and are worth your eye: "Infested Robo-Limb", where Limb reads as part of the object rather than a suffix, and "Cyber 666 Knight Armor".',
			'settled' => true,
			'options' => array('Agree', 'Disagree'),
			'examples' => array(
				array('arms', 'mk100-blaster-arms'), array('arms', 'robo-crusher-arms'),
				array('arms', 'dh-samurai-augmented-arms'), array('arms', 'golden-cyborg-limbs'),
				array('arms', 'infested-robo-limb'), array('arms', 'cyber-666-knight-armor'))),

		array('key' => 'strap-sash-belt',
			'question' => 'Do the front halves of two-part weapons end in Strap, Sash or Belt?',
			'plain' => 'Six weapons are drawn in two pieces - the weapon itself and the thing that carries it across the body. The carrying half is currently named three different ways. One word for all six makes it obvious at a glance which traits pair up.',
			'options' => array('Strap', 'Sash', 'Belt'),
			'examples' => array(
				array('weapon', 'bio-weapon-strap'), array('weapon', 'bone-blaster-3x-strap'),
				array('weapon', 'soul-harvester-strap'), array('weapon', 'scythe-sash'),
				array('weapon', 'skull-krusher-sash'), array('weapon', 'annihilation-belt'))),

		array('key' => 'digi-or-digital',
			'question' => 'Digi or Digital?',
			'plain' => 'Both are in use, sometimes on near-identical effects. Worth settling, or deciding that Digi is deliberately the slangier one and saying where it applies.',
			'options' => array('Digital', 'Digi', 'Keep both, they mean different things'),
			'examples' => array(
				array('effects', 'digi-goo-trap'), array('effects', 'xlon-digi-fire-attack'),
				array('effects', 'digital-fire'), array('effects', 'digital-666-smoke'),
				array('background', 'digital-trap-01'))),

		array('key' => 'what-is-ue',
			'question' => 'What do U, U.E. and the E on E Pharaoh stand for?',
			'plain' => 'Genuine curiosity rather than a correction - nobody here knows. UE is an established prefix: the original collection minted UE Mutant #1 and #2, UE Mutant Pirate and UE Punk, 27 pieces between them, and never with periods. U. on its own appears once, on the Vigilance Device, and nowhere in the original at all - so it may be the same thing shortened, or something else entirely. There is a third: E Pharaoh, a single E with no explanation anywhere, and those three are the only bare initials in all 229 names. If the letters stand for words, spelling them out would read better than either punctuation. Please write what they are in the box below whichever you pick.',
			'options' => array('Spell them out', 'Keep the initials'),
			'examples' => array(
				array('head', 'u-e-mutant-01'), array('head', 'u-e-mutant-02'),
				array('companion', 'u-vigilance-device-1'), array('companion', 'u-vigilance-device-2'),
				array('headgear', 'e-pharaoh-head'))),

		array('key' => 'insekt-or-insekto',
			'question' => 'Insekt or Insekto?',
			'plain' => 'The k spelling is clearly deliberate, but it carries an extra o on one of the three.',
			'options' => array('Insekt', 'Insekto'),
			'examples' => array(
				array('headgear', 'cyber-insekt-helmet'), array('headgear', 'dh-insekto-helmet'),
				array('companion', 'mk100-insekt'))),

		array('key' => 'detecting-or-detection',
			'question' => 'Detecting or Detection?',
			'plain' => 'Three masks do the same job and two of them are named one way, one the other.',
			'options' => array('Detecting', 'Detection'),
			'examples' => array(
				array('headgear', 'malware-detecting-mask'), array('headgear', 'golden-cyber-plague-detecting-mask'),
				array('headgear', 'trojan-detection-mask'))),

		array('key' => 'twoyk',
			'question' => 'Is 2YK meant to be Y2K?',
			'plain' => 'Two traits use 2YK. If that is a deliberate scramble of the millennium bug it works and should stay - but if the digits simply got turned around, this is the moment to say so.',
			'options' => array('2YK is deliberate', 'It should be Y2K'),
			'examples' => array(
				array('effects', '2yk-flames'), array('background', 'xlon-s-2yk-attack-01'))),

		array('key' => 'model-numbers',
			'question' => 'Do model numbers take a hyphen?',
			'plain' => 'Model designations run through the whole collection - MK100, C38, C73, ZX350, V12 - and one of them is hyphenated. These are deliberately not treated as series numbers anywhere in this audit, so the only question is the punctuation.',
			'options' => array('No hyphen', 'Hyphen'),
			'examples' => array(
				array('torso', 'c-4589-mechanic'), array('torso', 'c38'), array('torso', 'c73'),
				array('torso', 'zx350-centinel'), array('head', 'mk100'))),
	);
}

/*
 * WHAT THE ORIGINAL 226-PIECE COLLECTION CALLED THE SAME TRAIT.
 *
 * The new set is not bound by it -- nothing has minted and the names are
 * ours to choose. But where the two disagree it should be because
 * somebody chose to, not because nobody looked. Three of the decisions
 * already made in this audit are breaks from the minted original, and
 * one of them turned out to be a corruption worth catching: DM Mask is
 * what is left of DOOM Mask after the slashed Os were stripped.
 *
 * Matched on a key that ignores exactly what we want to report -- case,
 * punctuation, spacing and leading zeros -- so a pair only shows up here
 * when the two spellings mean the same trait.
 */
function ta_onchain_key($n) {
	$n = preg_replace('/[^a-z0-9]+/', '', strtolower($n));
	return preg_replace_callback('/0*(\d+)/', function ($m) { return $m[1]; }, $n);
}

/*
 * DEPARTURES FROM THE MINTED ORIGINAL THAT WERE ACTUALLY CHOSEN.
 *
 * The point of the comparison is "chosen, not overlooked", so a decision
 * once made has to stop reading as an open question. Keyed
 * "category/slug" or, for a decision that covers a whole family, the
 * kind of difference.
 */
function ta_onchain_settled() {
	return array(
		'weapon/bioweapon'        => 'Decided: Bioweapon and Bioweapon Strap, one word for both halves.',
		'weapon/bio-weapon-strap' => 'Decided: Bioweapon and Bioweapon Strap, one word for both halves.',
	);
}

function ta_onchain_diffs() {
	static $cache = null;
	if ($cache !== null) return $cache;

	$f = dirname(__DIR__) . '/dhc/onchain-counts.json';
	$on = is_file($f) ? (json_decode(file_get_contents($f), true) ?: array()) : array();
	$fix = ta_fix_map();
	$cache = array();

	foreach (ta_index() as $cat => $items) {
		$ck = array();
		foreach (($on[$cat] ?? array()) as $n => $c) $ck[ta_onchain_key($n)] = array($n, $c);
		foreach ($items as $slug => $v) {
			$now = trim((string) ($v['name'] ?? ''));
			if ($now === '') continue;
			$k = ta_onchain_key($now);
			if (!isset($ck[$k]) || $ck[$k][0] === $now) continue;
			list($was, $pieces) = $ck[$k];

			/* What kind of disagreement, so they can be read in groups
			   rather than one at a time. */
			$kind = 'wording';
			if (preg_replace('/\s+/', '', $now) === preg_replace('/\s+/', '', $was)) $kind = 'spacing';
			if (strtolower($now) === strtolower($was))                                $kind = 'case';
			if (preg_replace('/[^a-z0-9]/', '', strtolower($now))
			    === preg_replace('/[^a-z0-9]/', '', strtolower($was)))                $kind = 'punctuation';
			if (ta_num($now) !== null && ta_num($was) !== null
			    && ta_base($now) === ta_base($was) && ta_num($now) !== ta_num($was))   $kind = 'padding';

			$settled = ta_onchain_settled();
			$cache[] = array(
				'cat' => $cat, 'slug' => $slug, 'now' => $now, 'was' => $was,
				'pieces' => (int) $pieces, 'kind' => $kind,
				'fix' => $fix[$cat . '/' . $slug] ?? '',
				'settled' => $settled[$cat . '/' . $slug] ?? '',
			);
		}
	}
	usort($cache, function ($a, $b) {
		if ($a['kind'] !== $b['kind']) return strcmp($a['kind'], $b['kind']);
		return strcmp($a['now'], $b['now']);
	});
	return $cache;
}

/** What each trait is being told to call itself, keyed category/slug. */
function ta_fix_map() {
	static $m = null;
	if ($m !== null) return $m;
	$m = array();
	foreach (ta_findings() as $f) {
		$k = $f['cat'] . '/' . $f['slug'];
		if (!isset($m[$k]) && $f['fix'] !== '') $m[$k] = $f['fix'];
	}
	return $m;
}

/*
 * TRAITS THAT SHARE A CONVENTION WITHOUT SHARING A NAME.
 *
 * A numbered set and a weapon pair are found automatically. This is the
 * third case and it cannot be: two traits whose names disagree about a
 * convention, where fixing either one settles it, and where which one
 * is wrong is a judgement rather than a measurement. Both have to be on
 * the list or the reviewer can only move it one way.
 */
function ta_pairs() {
	$note = 'The collection has two numbered blasters and they disagree about the suffix. '
	      . 'It is one decision, not two: whichever is the house style, the other one moves to '
	      . 'match. 3K is the recommendation, since it reads as 3000 - an ordinary way to '
	      . 'number a weapon - where 3X reads as a mark.';
	return array(
		'arms/influenza-blaster-3k' => array('id' => 'blaster-suffix', 'note' => $note),
		'weapon/bone-blaster-3x'    => array('id' => 'blaster-suffix', 'note' => $note),
	);
}

/*
 * THE OTHER TRAITS THIS ONE'S NAME DEPENDS ON.
 *
 * A number means nothing on its own. "Cyber Voodoo #02" is only right if
 * you can see that something else already holds #01, and "Lil Fren Strap"
 * is only right if you can see the weapon it carries. A reviewer deciding
 * one name at a time, with none of that on screen, is guessing -- so the
 * whole set travels with every card.
 *
 * Returns null when a trait stands alone, which most of them do.
 */
function ta_related($cat, $slug, $name) {
	$teth = ta_tethered();
	$idx  = ta_index();
	$fix  = ta_fix_map();

	$row = function ($c, $sl) use ($idx, $fix) {
		$n = isset($idx[$c][$sl]['name']) ? (string) $idx[$c][$sl]['name'] : $sl;
		return array('cat' => $c, 'slug' => $sl, 'name' => $n,
		             'fix' => $fix[$c . '/' . $sl] ?? '');
	};

	/* A shared convention, which may cross categories. */
	$pairs = ta_pairs();
	$me = $cat . '/' . $slug;
	if (isset($pairs[$me])) {
		$rows = array();
		foreach ($pairs as $k => $p) {
			if ($k === $me || $p['id'] !== $pairs[$me]['id']) continue;
			list($c2, $s2) = explode('/', $k, 2);
			$rows[] = $row($c2, $s2) + array('role' => $c2);
		}
		if ($rows) return array('kind' => 'pair', 'note' => $pairs[$me]['note'], 'rows' => $rows);
	}

	/* Two halves of one weapon. */
	if (isset($teth[$slug])) {
		$other = $teth[$slug];
		$iAmFront = function_exists('dhcf_is_strap_half') && dhcf_is_strap_half($slug);
		return array(
			'kind' => 'weapon',
			'note' => $iAmFront
				? 'This trait is the STRAP half. It is drawn across the body, and the weapon itself is a separate trait - the two are always worn together. Name them as a pair.'
				: 'This trait is the WEAPON half. A separate trait draws the strap that carries it across the body - the two are always worn together. Name them as a pair.',
			'rows' => array($row($cat, $other) + array('role' => $iAmFront ? 'the weapon it carries' : 'the strap that carries it')),
		);
	}

	/* Members of a numbered set. */
	$ser = ta_series_of($cat, $slug);
	if ($ser && count($ser['rows']) > 1) {
		$rows = array();
		foreach ($ser['rows'] as $r) {
			if ($r['slug'] === $slug) continue;
			$rows[] = $row($cat, $r['slug']) + array('role' => '#' . sprintf('%02d', $r['want']));
		}
		if ($rows) {
			return array(
				'kind' => 'series',
				'note' => 'These ' . (count($ser['rows'])) . ' traits are one numbered set. The numbers have to run 01, 02, 03 with no repeats and no holes, so changing one name changes what the others can be called.'
					. ($ser['missing'] ? ' This set currently skips ' . ta_list(array_map(
						function ($n) { return '#' . sprintf('%02d', $n); }, $ser['missing'])) . '.' : ''),
				'rows' => $rows,
			);
		}
	}
	return null;
}

/*
 * THE KEY THAT KEEPS RELATED CARDS TOGETHER. Deciding "Lil Fren Strap"
 * and then meeting "Lil Fren" forty cards later is how a reviewer
 * contradicts themselves, so a weapon pair and a numbered set are one
 * run of consecutive cards.
 */
function ta_group_key($cat, $slug, $name) {
	$pairs = ta_pairs();
	if (isset($pairs[$cat . '/' . $slug])) return 'pair|' . $pairs[$cat . '/' . $slug]['id'];
	$teth = ta_tethered();
	if (isset($teth[$slug])) {
		$pair = array($slug, $teth[$slug]); sort($pair);
		return 'weapon|' . $cat . '|' . $pair[0];
	}
	$ser = ta_series_of($cat, $slug);
	if ($ser && count($ser['rows']) > 1) return 'series|' . $ser['key'];
	return 'one|' . $cat . '/' . $slug;
}

/*
 * RULES THAT CAN BE SETTLED IN ONE DECISION.
 *
 * Twenty traits are numbered "#1" instead of "#01". That is not twenty
 * decisions, it is one, and asking it twenty times buries the four or
 * five findings that genuinely need somebody to look at a picture. So a
 * rule whose fix is formulaic can be answered once and every trait it
 * covers goes with it.
 *
 * WHAT IS DELIBERATELY NOT HERE: creative, category, gap, mismatch and
 * double. Each of those needs a person with the art in front of them,
 * and none of them has a fix that is the same shape twice -- "this is a
 * picture of a hole in a wall" cannot be applied in bulk.
 *
 * rule => array(what agreeing does, what leaving it does)
 */
function ta_blanket_rules() {
	return array(
		'padding' => array('Pad every number to two digits - #1 becomes #01.',
		                   'Leave every number written the way it is now.'),
		'number'  => array('Put a # before every bare trailing number, padded to two digits.',
		                   'Leave bare numbers as they are.'),
		'series'  => array('Give every unnumbered member of a numbered set its slot.',
		                   'Leave the unnumbered members unnumbered.'),
		'lone'    => array('Take the number off anything that is the only piece in its set.',
		                   'Leave lone numbers alone.'),
		'tether'  => array('Name every front half of a two-part weapon as its strap, and every back half as the weapon.',
		                   'Leave the weapon halves named as they are.'),
		'apostrophe' => array('Restore every possessive apostrophe the slug pipeline dropped - "XLON s" becomes "XLON\'s".',
		                      'Leave the names without apostrophes.'),
		'periods' => array('Drop the periods from every initialism, matching DH, XLON and the rest.',
		                   'Leave the periods where they are.'),
		'spelling' => array('Apply every spelling correction.',
		                    'Leave the spellings as they are - they are deliberate.'),
		'case'    => array('Capitalise every name the same way.',
		                   'Leave the capitalisation as it is.'),
		'raw'     => array('Turn any name that is still a slug into words.',
		                   'Leave it as a slug.'),
	);
}

/** Blanket decisions made so far: rule => 'agree' | 'keep'. */
function ta_settled($conn) {
	$out = array();
	foreach (ta_answers($conn) as $k => $row) {
		if (strpos($k, '_rule/') !== 0) continue;
		$out[substr($k, 6)] = $row['decision'];
	}
	return $out;
}

/*
 * WHO STILL HAS TO DECIDE EACH TRAIT.
 *
 * Returns the review rows with a 'state' on each:
 *
 *   answered  somebody made a call on this exact trait
 *   settled   every issue on it belongs to a rule that was decided in
 *             bulk, so there is nothing left to ask
 *   open      still needs a person
 *
 * A trait is only settled when ALL of its issues are covered. One
 * creative finding beside three formulaic ones keeps the whole card
 * open, which is right -- the name still has to be chosen by somebody.
 */
function ta_review_state($conn) {
	return ta_apply_answers(ta_traits_to_review(), ta_answers($conn), ta_settled($conn));
}

/*
 * The deciding itself, with no database in it, so the two-pass flow can
 * be checked without one. $ans is keyed category/slug; $done is rule =>
 * 'agree'|'keep'.
 */
function ta_apply_answers($rows, $ans, $done) {
	foreach ($rows as $i => $r) {
		$k = $r['cat'] . '/' . $r['slug'];
		if (isset($ans[$k])) {
			$a = $ans[$k];
			$rows[$i]['state'] = 'answered';
			$rows[$i]['answer'] = $a;
			$rows[$i]['outcome'] = $a['decision'] === 'agree' ? $r['fix']
				: ($a['decision'] === 'rename' ? $a['suggested'] : $r['name']);
			continue;
		}

		$all = true; $agreed = false; $by = array();
		foreach ($r['issues'] as $is) {
			if (!isset($done[$is['rule']])) { $all = false; break; }
			$by[$is['rule']] = $done[$is['rule']];
			if ($done[$is['rule']] === 'agree') $agreed = true;
		}
		if ($all && $by) {
			$rows[$i]['state']   = 'settled';
			$rows[$i]['by']      = $by;
			$rows[$i]['outcome'] = $agreed && $r['fix'] !== '' ? $r['fix'] : $r['name'];
		} else {
			$rows[$i]['state'] = 'open';
		}
	}
	return $rows;
}

/*
 * THE RULES THAT WERE SETTLED IN BULK, WRITTEN OUT FOR SOMEBODY WHO WAS
 * NOT IN THE ROOM.
 *
 * The owner's pass clears most of the list before the artist opens it --
 * 69 traits of 77 on the first run. Those renames are real and they are
 * invisible: the artist sees eight cards and no sign of what happened to
 * the other sixty-nine. That is the wrong way round. They know this art
 * better than anyone, and a blanket rule is exactly the kind of decision
 * worth a second opinion before it is permanent.
 *
 * So each settled rule is summarised with what it does, how many traits
 * it touches, and a few real before-and-afters, and they can say it
 * looks right or that they would do it differently. Disagreeing does not
 * undo anything -- it raises it for the owner, which is the honest
 * description and what the buttons say.
 */
function ta_rule_summary($conn) {
	$done  = ta_settled($conn);
	$says  = ta_blanket_rules();
	$label = ta_rule_labels();
	$state = ta_review_state($conn);
	$out   = array();

	foreach ($done as $rule => $decision) {
		if (!isset($says[$rule])) continue;
		$examples = array(); $n = 0;
		foreach ($state as $r) {
			/* An individually answered trait was not decided by this rule,
			   and listing it here advertises a rename that is not
			   happening -- Broken XLON Repeater was answered by hand and
			   still appeared as an example of the series rule numbering it. */
			if ($r['state'] === 'answered') continue;
			$hit = false;
			foreach ($r['issues'] as $i) if ($i['rule'] === $rule) { $hit = true; break; }
			if (!$hit) continue;
			$n++;
			if (count($examples) < 4 && $r['fix'] !== '' && $r['fix'] !== $r['name']) {
				$examples[] = array('cat' => $r['cat'], 'slug' => $r['slug'],
				                    'from' => $r['name'], 'to' => $r['fix']);
			}
		}
		$out[] = array(
			'rule' => $rule,
			'label' => $label[$rule] ?? $rule,
			'decision' => $decision,
			'does' => $decision === 'agree' ? $says[$rule][0] : $says[$rule][1],
			'count' => $n,
			'examples' => $examples,
		);
	}
	usort($out, function ($a, $b) { return $b['count'] - $a['count']; });
	return $out;
}

/** Just the ones still needing a person, with the runs re-drawn around them. */
function ta_open_traits($conn) {
	return ta_mark_groups(array_filter(ta_review_state($conn),
		function ($r) { return $r['state'] === 'open'; }));
}

/** The table the artist's answers live in. Safe to call repeatedly. */
function ta_install($conn) {
	return (bool) @$conn->query(
		"CREATE TABLE IF NOT EXISTS dhc_trait_review (
			category    VARCHAR(24)  NOT NULL,
			slug        VARCHAR(96)  NOT NULL,
			decision    ENUM('agree','rename','keep') NOT NULL,
			suggested   VARCHAR(160) NOT NULL DEFAULT '',
			note        VARCHAR(500) NOT NULL DEFAULT '',
			who         VARCHAR(64)  NOT NULL DEFAULT '',
			updated_at  DATETIME     NOT NULL,
			agreed_to   VARCHAR(160) NOT NULL DEFAULT '',
			PRIMARY KEY (category, slug)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4")
		&& ta_install_agreed($conn);
}

/*
 * WHAT "AGREE" ACTUALLY MEANT, written down at the time.
 *
 * It used to store only the decision and read the suggestion back live,
 * so changing a rule silently changed what somebody had already agreed
 * to. Superbug 3 is how that surfaced: it was answered while the
 * suggestion read "Superbug #03", the rule was then corrected to drop
 * the number from a lone piece, and the stored answer quietly became
 * "Superbug". Right answer, but nobody chose it.
 *
 * These names are going on a mint. An agreement has to mean the thing
 * that was on screen when it was given, and a later change has to show
 * as a change rather than rewrite the record.
 */
function ta_install_agreed($conn) {
	$r = @$conn->query("SHOW COLUMNS FROM dhc_trait_review LIKE 'agreed_to'");
	if ($r && $r->num_rows) return true;
	return (bool) @$conn->query(
		"ALTER TABLE dhc_trait_review ADD COLUMN agreed_to VARCHAR(160) NOT NULL DEFAULT ''");
}

/** Everything answered so far, keyed category/slug. */
function ta_answers($conn) {
	$out = array();
	$r = @$conn->query("SELECT * FROM dhc_trait_review");
	if ($r) while ($row = $r->fetch_assoc()) $out[$row['category'] . '/' . $row['slug']] = $row;
	return $out;
}
