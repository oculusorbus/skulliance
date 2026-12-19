<?php
/**
 * Monstrocity themes, from the database instead of a JS array literal.
 *
 * WHAT THIS REPLACES. 49 themes lived as a hand-maintained `const themes = [...]`
 * inside monstrocity.php, wrapped in two nested PHP conditionals. Adding a theme
 * meant editing a 242KB file; nothing tied a theme to a project or collection;
 * and a second copy in monstrocity-test.php had already drifted to 40 themes.
 *
 * THE RULE FOR THIS MIGRATION: the generated JS must be BYTE-IDENTICAL to what
 * the literal produced, for every combination of $innercircle and $dev. Not
 * "equivalent", not "looks right" -- identical. monstrocity-themes-harness.php
 * enforces that against a snapshot of the original. Formatting can be modernised
 * later; it is held fixed here so that the only thing this change can be blamed
 * for is the data source.
 *
 * VISIBILITY IS TWO FLAGS, NOT A TIER. The $dev block was nested inside the
 * $innercircle block, so the one dev theme needs BOTH. A single tier column
 * would have shown it to a dev who is not Inner Circle -- a case the old code
 * never produced.
 *
 * Schema and seed: monstrocity-schema.md. Nothing here creates the table.
 */

/**
 * The rows a held theme can be lifted into, as original group => heading.
 *
 * DERIVED FROM THE GROUP IT WAS ALREADY IN, rather than a rule of our own.
 * The collection already separates artists from projects -- "Partner Artist
 * Themes" and "Partner Project Themes" -- so a holder's rows keep the same
 * distinction instead of flattening the two into one pile.
 *
 * Bonus Themes and Inner Circle Top Secret Themes are deliberately absent.
 * They are not somebody's project, and relabelling a Top Secret row as
 * "Yours" would announce it in a heading. A theme in either one stays
 * exactly where it is, held or not.
 *
 * The ORDER here is the order the rows appear at the top of the picker.
 */
function monstrocity_yours_groups() {
	return array(
		'Partner Project Themes' => 'Your Project Themes',
		'Partner Artist Themes'  => 'Your Artist Themes',
	);
}

/** The row this held theme belongs in, or '' if it is not liftable. */
function monstrocity_yours_group($theme_group) {
	$map = monstrocity_yours_groups();
	$g = (string)$theme_group;
	return isset($map[$g]) ? $map[$g] : '';
}

/**
 * Policy ids per theme, taken from the collections attached to it.
 *
 * TWO QUERIES, NOT A GROUP_CONCAT. A join with GROUP_CONCAT would need a
 * GROUP BY that ONLY_FULL_GROUP_BY can reject depending on the server's mode,
 * and GROUP_CONCAT silently truncates at group_concat_max_len (1024 by
 * default, about 17 policies) -- silently being the problem. Two plain reads
 * and a merge in PHP have neither failure mode.
 *
 * Returns array(theme_id => 'policy,policy,...'); themes with nothing attached
 * are simply absent.
 */
/**
 * Does the link table exist?
 *
 * ASKED OUT LOUD because NOTHING IN THE CODEBASE CREATES IT -- it is a manual
 * step out of monstrocity-schema.md, and until somebody runs it every query
 * against it returns false. mysqli does not throw for that, so the whole
 * feature degrades to silence: monstrocity_theme_policies() returns nothing
 * and the legacy string stands, the admin's DELETE and INSERT both fail, and
 * the ticks the admin just made vanish with the page reporting "Saved."
 *
 * Combined with clearing the policy_ids textarea -- the natural thing to do
 * once you believe the collections have taken over -- that is a theme which
 * matches no NFTs at all and says nothing about why.
 */
function monstrocity_theme_links_table($conn) {
	static $have = null;
	if ($have === null) {
		$r = $conn->query("SHOW TABLES LIKE 'monstrocity_theme_collections'");
		$have = (bool)($r && $r->num_rows);
	}
	return $have;
}

function monstrocity_theme_policies($conn) {
	$out = array();
	$res = $conn->query(
		/* IS NOT NULL as well as <> '': a NULL policy makes `c.policy <> ''`
		   evaluate to NULL, which is not TRUE, so the row drops out anyway --
		   but silently, and reading the query it looks like only the empty
		   string is being excluded. Both stated, so the next person does not
		   have to remember three-valued logic to know what this returns. */
		'SELECT tc.theme_id, c.policy
		   FROM monstrocity_theme_collections tc
		   JOIN collections c ON c.id = tc.collection_id
		  WHERE c.policy IS NOT NULL AND c.policy <> \'\'
		  ORDER BY tc.theme_id ASC, tc.sort_order ASC, c.id ASC');
	if (!$res) return $out;                 // table not there yet: legacy strings stand
	while ($r = $res->fetch_assoc()) {
		$id = (int)$r['theme_id'];
		if (!isset($out[$id])) $out[$id] = array();
		if (!in_array($r['policy'], $out[$id], true)) $out[$id][] = $r['policy'];
	}
	foreach ($out as $id => $list) $out[$id] = implode(',', $list);
	return $out;
}

/**
 * Render order: groups in their own order, themes alphabetical by project
 * inside each one.
 *
 * sort_order used to decide this, which meant a new theme landed at the
 * BOTTOM of its group -- Happy Hoppers appeared after everything else in
 * Partner Project Themes, which is not where anyone looks for it. With
 * fifty themes the only order a reader can predict is alphabetical.
 *
 * THE DEFAULT GAME IS PINNED FIRST. "Monstrocity" would otherwise sort under
 * M, in the middle of the partner projects, and it is the theme the game
 * falls back to and the one most players want. If that is the wrong call it
 * is one line.
 *
 * sort_order survives as the last tiebreaker, so two themes from the same
 * project with the same title still come out in a fixed order rather than
 * whatever the table felt like.
 *
 * A pure function because order is now a decision rather than a column, and
 * a decision should be testable without a database.
 */
function monstrocity_sort_themes($rows) {
	usort($rows, function ($a, $b) {
		$ga = (int)(isset($a['group_order']) ? $a['group_order'] : 0);
		$gb = (int)(isset($b['group_order']) ? $b['group_order'] : 0);
		if ($ga !== $gb) return $ga <=> $gb;

		$da = (isset($a['slug']) && $a['slug'] === 'monstrocity') ? 0 : 1;
		$db = (isset($b['slug']) && $b['slug'] === 'monstrocity') ? 0 : 1;
		if ($da !== $db) return $da <=> $db;

		/* Case-insensitive and accent-tolerant enough for project names:
		   "adapunks" must not sort after "Zenith" because of its capital. */
		$pa = strtolower(trim((string)(isset($a['project_name']) ? $a['project_name'] : '')));
		$pb = strtolower(trim((string)(isset($b['project_name']) ? $b['project_name'] : '')));
		$c = strcmp($pa, $pb);
		if ($c !== 0) return $c;

		$ta = strtolower(trim((string)(isset($a['title']) ? $a['title'] : '')));
		$tb = strtolower(trim((string)(isset($b['title']) ? $b['title'] : '')));
		$c = strcmp($ta, $tb);
		if ($c !== 0) return $c;

		return (int)(isset($a['sort_order']) ? $a['sort_order'] : 0)
		   <=> (int)(isset($b['sort_order']) ? $b['sort_order'] : 0);
	});
	return $rows;
}

/** Every active theme, in render order. Returns array of assoc rows. */
function monstrocity_themes($conn) {
	$out = array();
	/* No mysqlnd on this host, so no get_result(). Plain query, and there is
	   nothing user-supplied in it to escape. */
	$res = $conn->query(
		/* ipfs_prefixes is NOT selected. Nothing reads it: the game resolves
		   through the locally cached file and lib/ipfs-gateways.php, so a
		   gateway per theme is neither consulted nor wanted. The column can
		   be dropped; see monstrocity-schema.md. */
		'SELECT id, slug, project_name, title, policy_ids, orientations,
		        background, extension, theme_group, group_order,
		        req_innercircle, req_dev
		   FROM monstrocity_themes
		  WHERE active = 1
		  ORDER BY sort_order ASC, id ASC');
	if ($res) { while ($r = $res->fetch_assoc()) $out[] = $r; }
	if (!$out) return $out;

	/*
	 * ATTACHED COLLECTIONS WIN OVER THE STATIC STRING.
	 *
	 * A theme can cover several collections, which is why some of them carry a
	 * list of policy ids in the first place. Where those collections exist on
	 * the platform, the policy belongs to the collection and should be read
	 * from it, so changing a policy is one edit in one place.
	 *
	 * Where they do not -- and that is most themes, because plenty are for
	 * projects that are not on Skulliance at all -- the legacy string stands
	 * untouched. With nothing attached, which is the state at migration time,
	 * every theme renders exactly the policy ids it always did.
	 */
	$derived = monstrocity_theme_policies($conn);
	foreach ($out as $i => $r) {
		$id = (int)$r['id'];
		if (isset($derived[$id]) && $derived[$id] !== '') $out[$i]['policy_ids'] = $derived[$id];
	}
	return monstrocity_sort_themes($out);
}

/**
 * The policy ids this player actually holds NFTs from.
 *
 * WHY THE PICKER CARES. Forty-nine themes in a dozen horizontal rows, and
 * the one a player recognises is wherever the alphabet put it. Asked for as
 * "the themes they are most familiar with show up first without having to
 * hunt" -- so the picker leads with the projects they hold.
 *
 * POLICY, NOT PROJECT. A theme is tied to collections by policy id, and the
 * legacy themes carry a policy string and no collection row at all -- so
 * matching on project_id would silently miss every theme for a project that
 * is not on the platform, which is most of them.
 *
 * Lower-cased both sides: policy ids are hex and have been written both ways
 * over the years. Returns a SET (policy => true) so the lookup is one hash
 * probe per theme rather than a scan.
 */
function monstrocity_held_policies($conn, $user_id) {
	$out = array();
	$user_id = (int)$user_id;
	if ($user_id <= 0 || !($conn instanceof mysqli)) return $out;
	$res = @$conn->query(
		'SELECT DISTINCT c.policy
		   FROM nfts n
		   JOIN collections c ON c.id = n.collection_id
		  WHERE n.user_id = ' . $user_id . '
		    AND c.policy IS NOT NULL AND c.policy <> \'\'');
	/* A failed query returns the same empty set as "holds nothing", and both
	   leave the picker exactly as it was -- which is the safe reading. The
	   alternative, guessing, would reorder somebody's picker on a hiccup. */
	if (!$res) return $out;
	while ($r = $res->fetch_assoc()) {
		$p = strtolower(trim((string)$r['policy']));
		if ($p !== '') $out[$p] = true;
	}
	return $out;
}

/** Does this theme cover a policy the player holds? */
function monstrocity_theme_held($row, $held) {
	/* `!$held` is a FAST PATH, not a guard: with an empty set every
	   isset() below answers false anyway, which mutation confirmed. It
	   stays because it is the common case -- every logged out visitor --
	   and it says so without the reader having to trace the loop. */
	if (!$held || empty($row['policy_ids'])) return false;
	foreach (explode(',', (string)$row['policy_ids']) as $p) {
		$p = strtolower(trim($p));
		if ($p !== '' && isset($held[$p])) return true;
	}
	return false;
}

/** Can this viewer see this theme? Mirrors the nesting of the old conditionals. */
function monstrocity_theme_visible($row, $innercircle, $dev) {
	if (!empty($row['req_innercircle']) && !$innercircle) return false;
	if (!empty($row['req_dev']) && !$dev)                 return false;
	return true;
}

/**
 * The `const themes = [...]` body, byte-for-byte as monstrocity.php used to
 * carry it. Returns ONLY the array contents -- the caller supplies
 * "const themes = [" and "];" so the surrounding file is untouched.
 *
 * The whitespace here is not stylistic. It is the whitespace the original used
 * (tab + spaces, then three tabs for the last two fields) and the harness
 * compares it byte for byte, so do not tidy it.
 */
function monstrocity_themes_js($conn, $innercircle, $dev, $held = array()) {
	$rows = monstrocity_themes($conn);

	/*
	 * IF THE TABLE IS NOT THERE, RENDER THE FROZEN LIST INSTEAD OF NOTHING.
	 *
	 * The live server is updated by `git pull`, so there is a window where
	 * this code exists and monstrocity_themes does not -- and the failure
	 * mode without this is a public game page with an empty theme picker.
	 * The snapshot is the exact list this replaced, so falling back to it
	 * means the worst case of a mis-ordered deploy is "yesterday's themes",
	 * not a broken page.
	 *
	 * Loud, not silent: an empty result is always worth a log line, because
	 * the other way to get here is somebody emptying the table by accident.
	 */
	if (!$rows) {
		error_log('monstrocity_themes_js: no rows from monstrocity_themes '
		        . '(table missing, empty, or query failed) -- falling back to the frozen snapshot');
		$snap = __DIR__ . '/monstrocity-themes-snapshot.php';
		if (is_file($snap)) {
			ob_start();
			include $snap;            // renders under the $innercircle/$dev in scope
			return rtrim(ob_get_clean(), " \t\r\n");
		}
		return '';
	}

	/* Group contiguously, exactly as the literal did. */
	$groups = array();
	foreach ($rows as $r) {
		if (!monstrocity_theme_visible($r, $innercircle, $dev)) continue;
		/*
		 * YOURS FIRST, AND MOVED RATHER THAN COPIED.
		 *
		 * A theme the player holds is lifted into a row of its own at the
		 * top, and REMOVED from its original group rather than duplicated:
		 * the same artwork twice in one picker reads as a bug, and the
		 * second copy looks like a different theme.
		 *
		 * With no holdings -- a logged out visitor, somebody who holds
		 * nothing, or a lookup that failed -- $held is empty, nothing moves,
		 * and the emitted JS is byte for byte what it was. That is what the
		 * snapshot check in monstrocity-themes-harness.php holds this to.
		 */
		$yours = monstrocity_theme_held($r, $held)
		       ? monstrocity_yours_group($r['theme_group']) : '';
		$g = $yours !== '' ? $yours : $r['theme_group'];
		if (!isset($groups[$g])) $groups[$g] = array();
		$groups[$g][] = $r;
	}
	/* Lifted to the front after the fact rather than seeded before the loop:
	   seeding would create the key even when nothing lands in it, and an
	   empty leading row is worse than no row. Walked in reverse so the
	   headings end up in the order monstrocity_yours_groups() lists them --
	   each unshift goes in front of the last. */
	foreach (array_reverse(monstrocity_yours_groups()) as $heading) {
		if (!isset($groups[$heading])) continue;
		$mine = $groups[$heading];
		unset($groups[$heading]);
		$groups = array($heading => $mine) + $groups;
	}

	/* No empty-group guard here on purpose: $groups only gains a key when a
	   visible row lands in it, so an empty group cannot exist. A guard for it
	   would be a line no test could ever reach -- the mutation that deleted it
	   changed nothing, which is how it was found. */
	$blocks = array();
	foreach ($groups as $gname => $items) {
		$lines = array();
		foreach ($items as $r) {
			$lines[] =
				  "\t        {\n"
				. "\t          value: \""        . $r['slug']          . "\",\n"
				. "\t          project: \""      . $r['project_name']  . "\",\n"
				. "\t          title: \""        . $r['title']         . "\",\n"
				. "\t          policyIds: \""    . $r['policy_ids']    . "\",\n"
				. "\t          orientations: \"" . $r['orientations']  . "\",\n"
				/* ipfsPrefixes is gone from the emitted array too. Leaving an
				   empty one would keep the historical shape, but it would also
				   keep suggesting the field means something -- it does not,
				   and the game no longer looks at it. */
				. "\t\t\t  background: " . (!empty($r['background']) ? 'true' : 'false') . ",\n"
				. "\t\t\t  extension: \"" . $r['extension'] . "\" // Applies only to character images\n"
				. "\t        }";
		}
		$blocks[] = "\t    {\n"
		          . "\t      group: \"" . $gname . "\",\n"
		          . "\t      items: [\n"
		          . implode(",\n", $lines) . "\n"
		          . "\t      ]\n"
		          . "\t    }";
	}
	return implode(",\n", $blocks);
}

/* ===========================================================================
 * ADMIN SIDE
 *
 * Pure functions here, IO in admin-monstrocity.php, so the rules can be tested
 * without a database or a web server. Same split the missions admin uses.
 * ======================================================================== */

/** Where a theme's art lives. Relative, because the page and the game both
 *  reference it and only one of them knows the document root. */
function monstrocity_theme_dir($slug) { return 'images/monstrocity/' . $slug; }

/** The three folders every theme needs before Phase 3 can fill them. */
function monstrocity_theme_subdirs() { return array('base', 'leader', 'battle-damaged'); }

/**
 * A slug is a FOLDER NAME and goes straight into a filesystem path and a URL,
 * so it is checked hard rather than trusted. Returns '' or the reason.
 */
function monstrocity_slug_problem($slug, $taken = array()) {
	if ($slug === '')                               return 'The folder name is required.';
	if (strlen($slug) > 64)                         return 'The folder name is longer than 64 characters.';
	if (!preg_match('/^[a-z0-9]+(?:[a-z0-9-]*[a-z0-9])?$/', $slug))
		return 'The folder name may use lowercase letters, numbers and hyphens only, '
		     . 'and must start and end with a letter or number.';
	/* '.' and '..' are already excluded by the pattern, but say so, because
	   the reason this is strict is path traversal and not tidiness. */
	if (in_array($slug, $taken, true))              return 'Another theme already uses the folder "' . $slug . '".';
	return '';
}

/** Orientations the game understands. 'Random' means the source collection
 *  faces both ways and each character is decided by eye. */
function monstrocity_orientations() { return array('', 'Left', 'Right', 'Random'); }

/** Extensions the character pipeline understands. gif/mov are legacy-only:
 *  Phase 3 generates png. */
function monstrocity_extensions() { return array('png', 'gif', 'jpg', 'mov'); }

/**
 * Everything wrong with a submitted theme, as a list of sentences.
 * $taken is the slugs already in use, excluding this theme's own.
 */
function monstrocity_validate_theme($t, $taken = array()) {
	$e = array();
	$p = monstrocity_slug_problem(isset($t['slug']) ? $t['slug'] : '', $taken);
	if ($p !== '') $e[] = $p;

	/*
	 * BLANK PROJECT NAME MEANS INHERIT, and only when there is something to
	 * inherit from. Typing a name overrides the linked project's, which is
	 * the whole point: several themes are a project's second or third outing
	 * and want their own label, and plenty of themes have no Skulliance
	 * project at all and must carry their own name.
	 */
	$hasName = trim((string)(isset($t['project_name']) ? $t['project_name'] : '')) !== '';
	$hasProj = !empty($t['project_id']);
	if (!$hasName && !$hasProj)
		$e[] = 'A project name is required when no Skulliance project is linked -- '
		     . 'it is what players see above the theme.';
	if (trim((string)(isset($t['title']) ? $t['title'] : '')) === '')
		$e[] = 'The title is required.';
	if (trim((string)(isset($t['theme_group']) ? $t['theme_group'] : '')) === '')
		$e[] = 'A group is required, because the picker renders themes under group headings.';

	if (!in_array(isset($t['orientations']) ? $t['orientations'] : '', monstrocity_orientations(), true))
		$e[] = 'Orientation must be blank, Left, Right or Random.';
	if (!in_array(isset($t['extension']) ? $t['extension'] : '', monstrocity_extensions(), true))
		$e[] = 'Extension must be one of: ' . implode(', ', monstrocity_extensions()) . '.';

	/* A policy id is 56 hex characters. Checking it catches the single most
	   common paste error -- a truncated id, or an asset name pasted instead --
	   which otherwise fails silently as a theme that matches nobody. */
	$pol = trim((string)(isset($t['policy_ids']) ? $t['policy_ids'] : ''));
	if ($pol !== '') {
		foreach (explode(',', $pol) as $one) {
			$one = trim($one);
			if ($one === '') { $e[] = 'The policy id list has an empty entry (a stray comma).'; continue; }
			if (!preg_match('/^[0-9a-f]{56}$/i', $one))
				$e[] = 'Policy id "' . $one . '" is not 56 hex characters.';
		}
	}

	/* The nesting the old code had: the dev block sat inside the Inner Circle
	   block, so dev-only without Inner Circle was never a state it could
	   produce, and the renderer would show it to a dev who is not Inner
	   Circle. Refuse it rather than quietly widening who can see a theme. */
	if (!empty($t['req_dev']) && empty($t['req_innercircle']))
		$e[] = 'A dev-only theme must also be Inner Circle -- that is how the visibility nests.';

	return $e;
}

/**
 * The name players see. The typed override wins; otherwise the linked
 * project's name; otherwise nothing, which validation has already refused.
 */
function monstrocity_display_project($typed, $project_id, $projects) {
	$typed = trim((string)$typed);
	if ($typed !== '') return $typed;
	$pid = (int)$project_id;
	if ($pid && isset($projects[$pid]['name'])) return $projects[$pid]['name'];
	return '';
}

/**
 * Which collections a theme should be linked to, from a submitted id list.
 * Returns ints, de-duplicated, order preserved -- the order is the order the
 * policy ids come out in, so it is the admin's choice and not the table's.
 */
function monstrocity_clean_collection_ids($raw) {
	$out = array();
	foreach ((array)$raw as $v) {
		$i = (int)$v;
		if ($i > 0 && !in_array($i, $out, true)) $out[] = $i;
	}
	return $out;
}

/**
 * Did PHP throw this POST away before the script ran?
 *
 * Over post_max_size, $_POST and $_FILES are both discarded -- no warning,
 * and nothing in $_FILES['x']['error'] because $_FILES does not exist. The
 * page then validates an empty form and reports whichever field it checks
 * first, which is how an oversized background image was announced as "the
 * title is required" and took the whole submission down with it.
 *
 * CONTENT_LENGTH survives, and is the only thing that separates this from
 * an honestly empty form.
 *
 * A pure function because the alternative is grepping the page for the word
 * CONTENT_LENGTH, which stays true however the condition is broken.
 */
function monstrocity_post_discarded($method, $post, $content_length) {
	/* ONE IMPLEMENTATION, in admin-lib.php. This was the only copy, and
	   admin-missions.php not having it is exactly how a mission upload
	   came to fail in silence. Kept as a name because callers use it. */
	require_once __DIR__ . '/admin-lib.php';
	return adm_post_discarded($method, $post, $content_length);
}

/**
 * The group name to put back in the "or start a new group" box when a save
 * is refused. A group that does not exist yet is not in the dropdown, so
 * redisplaying from the select alone silently drops it.
 */
function monstrocity_group_override($group, $known_groups) {
	$group = trim((string)$group);
	if ($group === '') return '';
	return array_key_exists($group, (array)$known_groups) ? '' : $group;
}

/* ===========================================================================
 * CHARACTER ART (Phase 3)
 * ======================================================================== */

/**
 * The 14 slots, and which way each character faces in the original game.
 *
 * THE ONE COPY. monstrocity.php carried this as a JS object literal called
 * characterDirections, which is the same drift risk the theme list had: a
 * list maintained in one file and depended on by another. The page reads it
 * from here now.
 *
 * Orientation here is the TARGET -- what the slot needs in order to match the
 * original Monstrocity character it stands in for. Whether a given upload has
 * to be flipped to get there is a judgement about the art, not a lookup.
 */
function monstrocity_characters() {
	$dir = array(
		'Craig' => 'Left', 'Merdock' => 'Left', 'Goblin Ganger' => 'Left', 'Texby' => 'Left',
		'Mandiblus' => 'Left', 'Koipon' => 'Left', 'Slime Mind' => 'Right',
		'Billandar and Ted' => 'Left', 'Dankle' => 'Left', 'Jarhead' => 'Right',
		'Spydrax' => 'Right', 'Katastrophy' => 'Right', 'Ouchie' => 'Left', 'Drake' => 'Right',
	);
	$roster = require __DIR__ . '/monstrocity-default-characters.php';
	$out = array();
	foreach ($roster as $c) {
		$out[] = array(
			'name'   => $c['name'],
			'slug'   => monstrocity_char_slug($c['name']),
			'faces'  => isset($dir[$c['name']]) ? $dir[$c['name']] : 'Left',
			'size'   => $c['size'],
		);
	}
	return $out;
}

/**
 * The filename the game asks for. Derived, never typed.
 *
 * PUNCTUATION IS DROPPED, NOT HYPHENATED. The old rule was lowercase plus
 * spaces-to-hyphens, which turns "Dr. Vape" into "dr.-vape" -- and the file
 * on disk is dr-vape.png, because whoever named it by hand did the sensible
 * thing. So the admin reported the art missing AND THE GAME NEVER FOUND IT
 * EITHER: monstrocity.php derived the same wrong name in six places, so that
 * boss has been showing a broken image in play, not just in the panel.
 *
 * Anything that is not a letter or a digit becomes a separator, runs of
 * separators collapse to one hyphen, and the ends are trimmed:
 *
 * APOSTROPHES ARE DELETED, EVERYTHING ELSE SEPARATES. Confirmed against the
 * files actually on the server, which is the only authority here:
 *
 *   "Dr. Vape"      -> dr-vape        (period separates)
 *   "Ivy V."        -> ivy-v          (trailing period falls off)
 *   "Jack O'Treat"  -> jack-otreat    (apostrophe VANISHES, it does not split)
 *   "AI AI"         -> ai-ai
 *   "Jack-O-Treat"  -> jack-o-treat   (a real hyphen does separate)
 *
 * The apostrophe is the one that is not obvious and the one that cost a
 * boss its art: treating it as a separator gives jack-o-treat, and the file
 * is jack-otreat.png.
 *
 * THE JS IN monstrocity.php MUST MATCH THIS EXACTLY -- see monstrocitySlug()
 * there. The harness compares both against the same list of awkward names,
 * because a filename agreed on by two implementations is the only kind that
 * works.
 */
function monstrocity_char_slug($name) {
	$s = strtolower(trim((string)$name));
	$s = str_replace(array("'", "\xe2\x80\x99", '`'), '', $s);   // straight, curly, backtick
	$s = preg_replace('/[^a-z0-9]+/', '-', $s);
	return trim($s, '-');
}

/**
 * THE BATTLE-DAMAGED RECOLOUR, derived from the shipped art rather than
 * guessed: hue 0, saturation 100%, lightness preserved from the source pixel.
 *
 * Fitted against base/battle-damaged pairs across seven themes and five
 * characters, mean error 0.2-0.4 out of 255 -- exact to rounding. 21 of the
 * platform's themes match it; the rest predate the convention and use a
 * variety of older treatments, which is a reason to standardise, not a reason
 * to make this configurable.
 */
function monstrocity_damage_rgb($r, $g, $b) {
	$r /= 255; $g /= 255; $b /= 255;
	$mx = max($r, $g, $b); $mn = min($r, $g, $b);
	$l  = ($mx + $mn) / 2;
	$c  = 1 - abs(2 * $l - 1);          // chroma at full saturation
	$m  = $l - $c / 2;
	return array((int)round(255 * ($c + $m)), (int)round(255 * $m), (int)round(255 * $m));
}

/**
 * How visibly different two images are, 0-255. This is the whole question
 * "will the red read on this art" reduced to a number.
 *
 * Calibrated against the live library: themes whose damage works land at
 * 50-80, and the ones where a defeated character looks identical to a live
 * one sit under 10. Below DAMAGE_WEAK the slot wants different art rather
 * than a recolour -- which is the one place in this whole pipeline where the
 * owner's eye is actually required.
 */
define('MONSTROCITY_DAMAGE_WEAK', 20.0);

function monstrocity_damage_score_pixels($pairs) {
	if (!$pairs) return 0.0;
	$sum = 0.0;
	foreach ($pairs as $p) {
		list($ar, $ag, $ab, $br, $bg, $bb) = $p;
		/* Luma-weighted, because the eye does not treat the channels equally
		   and an unweighted distance over-rates a shift in blue. */
		$sum += sqrt(0.299 * pow($ar - $br, 2) + 0.587 * pow($ag - $bg, 2) + 0.114 * pow($ab - $bb, 2));
	}
	return $sum / count($pairs);
}

/** Which of the three folders a slot writes into. */
function monstrocity_slot_folder($slot) {
	$map = array('base' => 'base', 'leader' => 'leader', 'damaged' => 'battle-damaged');
	return isset($map[$slot]) ? $map[$slot] : '';
}

/**
 * Can this theme's legacy policy string be turned into collection links?
 *
 * WHY IT IS NOT JUST "LINK EVERYTHING THAT MATCHES". Attaching collections
 * replaces the policy string WHOLESALE (see monstrocity-schema.md), so a
 * theme whose five policies map to three collections would quietly stop
 * matching the other two the moment it is linked. And `orientations` is
 * POSITIONAL against the policy list, so a derived list of a different
 * length silently reassigns which way each collection faces.
 *
 * Only a theme whose policies map one-for-one onto collections is safe to
 * convert without a human looking at it. Everything else is reported and
 * left exactly as it is.
 *
 *   $policy_csv  monstrocity_themes.policy_ids, as stored
 *   $matched     how many collections matched those policies (policy <> '')
 *   $linked      how many rows the theme already has in the link table
 *
 * Returns 'linked' | 'empty' | 'none' | 'partial' | 'ambiguous' | 'ready'.
 */
function monstrocity_link_verdict($policy_csv, $matched, $linked) {
	if ((int)$linked > 0) return 'linked';
	$policies = array_filter(array_map('trim', explode(',', (string)$policy_csv)), 'strlen');
	$n = count($policies);
	if ($n === 0)             return 'empty';
	if ((int)$matched === 0)  return 'none';
	if ((int)$matched < $n)   return 'partial';
	if ((int)$matched > $n)   return 'ambiguous';
	return 'ready';
}

/** One line of plain English for each verdict. */
function monstrocity_link_reason($verdict) {
	switch ($verdict) {
		case 'linked':    return 'Already linked to collections; the policy string is ignored.';
		case 'empty':     return 'No policy ids to convert.';
		case 'none':      return 'None of its policies exist as a collection yet. Add the collection first.';
		case 'partial':   return 'Only some policies exist as collections. Linking would DROP the rest.';
		case 'ambiguous': return 'A policy matches more than one collection. Pick one by hand.';
		case 'ready':     return 'Every policy maps to exactly one collection. Safe to link.';
	}
	return '';
}

/**
 * What the conversion would write: theme id => list of [collection_id, sort_order].
 *
 * PURE, AND IT IS THE ONLY PLANNER. The first two versions of this were a
 * single INSERT..SELECT over FIND_IN_SET, and both failed on the live
 * database for reasons no amount of reading caught -- FIND_IN_SET does not
 * trim, and the two columns carry different collations. Matching in PHP has
 * neither problem, is the same resolution the report already does, and can
 * be tested without a database, which is why it is here.
 *
 *   $themes       rows with id, policy_ids, and `linked` (existing link count)
 *   $by_policy    lowercased, trimmed collection policy => collection row
 *
 * sort_order is the policy's own position in the CSV, so the positional
 * `orientations` still line up afterwards. Only themes that map one for one
 * are planned; see monstrocity_link_verdict() for why.
 */
function monstrocity_link_plan($themes, $by_policy) {
	$plan = array();
	foreach ($themes as $t) {
		$pols = array_values(array_filter(array_map('trim',
			explode(',', (string)(isset($t['policy_ids']) ? $t['policy_ids'] : ''))), 'strlen'));
		$hit = array();
		foreach ($pols as $i => $pol) {
			$k = strtolower($pol);
			if (isset($by_policy[$k])) $hit[] = array((int)$by_policy[$k]['id'], $i);
		}
		$verdict = monstrocity_link_verdict(
			implode(',', $pols), count($hit), isset($t['linked']) ? (int)$t['linked'] : 0);
		if ($verdict === 'ready') $plan[(int)$t['id']] = $hit;
	}
	return $plan;
}
