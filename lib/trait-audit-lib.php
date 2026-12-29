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
 */

/** Every name in a category, so the series rules can look sideways. */
function ta_names($items) {
	$out = array();
	foreach ($items as $slug => $v) $out[$slug] = isset($v['name']) ? (string) $v['name'] : '';
	return $out;
}

/** The base of a numbered name: "DH Nebula #02" -> "DH Nebula". */
function ta_base($name) { return trim(preg_replace('/\s*#?\d+\s*$/', '', $name)); }
function ta_num($name)  { return preg_match('/#?(\d+)\s*$/', $name, $m) ? $m[1] : null; }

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
		'tether'     => 'Reads like a variant but is a weapon half',
		'apostrophe' => 'Lost apostrophe',
		'padding'    => 'Series numbered inconsistently',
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
	return array('tether', 'raw', 'mismatch', 'spelling', 'apostrophe',
	             'series', 'padding', 'number', 'case');
}

function ta_check($cat, $slug, $name, $names, $tether) {
	$f = array();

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

	/* A BARE TRAILING NUMBER, where the set uses #n nearly everywhere. */
	if (preg_match('/[^#\d]\s\d+$/', $name)) {
		$f[] = array('number', 'Trailing number with no #',
			'Almost every numbered trait in the collection uses a # before the number. This one does not, so the digit reads as part of the name.',
			preg_replace('/\s(\d+)$/', ' #$1', $name));
	}

	/* PADDING THAT DISAGREES WITH ITS OWN SERIES. */
	$base = ta_base($name); $num = ta_num($name);
	if ($num !== null && $base !== '') {
		$widths = array();
		foreach ($names as $n2) {
			if (ta_base($n2) !== $base) continue;
			$n = ta_num($n2);
			if ($n !== null) $widths[strlen($n)] = true;
		}
		if (count($widths) > 1) {
			$f[] = array('padding', 'Series numbered with mixed zero-padding',
				'The others in this series are numbered a different way, so they sort and read as if they were unrelated.',
				$base . ' #' . str_pad((string) (int) $num, 2, '0', STR_PAD_LEFT));
		}
	}

	/* A SERIES WHOSE FIRST MEMBER IS UNNUMBERED. */
	if ($num === null) {
		foreach ($names as $s2 => $n2) {
			if ($s2 === $slug) continue;
			if (ta_base($n2) === $name && ta_num($n2) !== null) {
				$f[] = array('series', 'Others in this series are numbered, this one is not',
					'There is at least one more trait with this exact name and a number after it. As it stands this one looks like a different thing rather than the first of a set.',
					$name . ' #01');
				break;
			}
		}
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

	/* A TETHERED HALF NAMED LIKE A VARIANT. */
	if (isset($tether[$slug]) && preg_match('/\s\d+$/', $name)) {
		$f[] = array('tether', 'Second half of a tethered weapon, named like a variant',
			'This is not a variant. It is the second half of a weapon that is always drawn with its other half - the strap or sash it hangs from. Every other pair in the collection says so in the name (Scythe Sash, Soul Harvester Strap). This one reads as "number one of two", which is a different thing entirely.',
			ta_base($name) . ' Strap');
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
	return array_values($by);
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
			PRIMARY KEY (category, slug)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Everything answered so far, keyed category/slug. */
function ta_answers($conn) {
	$out = array();
	$r = @$conn->query("SELECT * FROM dhc_trait_review");
	if ($r) while ($row = $r->fetch_assoc()) $out[$row['category'] . '/' . $row['slug']] = $row;
	return $out;
}
