<?php
/*
 * The gate for moving Monstrocity themes out of code and into a table.
 *
 * THE ONLY QUESTION THIS ASKS: does the database-driven generator emit the
 * EXACT bytes the old JS literal emitted, for every combination of the two
 * visibility flags? Not "equivalent output" -- identical. If one space moves,
 * this fails, and that is the point: the whole value of this migration is that
 * it changes nothing observable.
 *
 * It reads the seed from monstrocity-schema.md rather than from a fixture, so
 * a typo in the SQL you are about to paste into phpMyAdmin fails here first.
 *
 * Usage: php monstrocity-themes-harness.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fail = 0;
function ok($cond, $what) { global $fail; if (!$cond) { $fail++; echo "  FAIL  $what\n"; } }

require_once __DIR__ . '/harness-strip.php';
require_once __DIR__ . '/monstrocity-themes-lib.php';
function admin_tabs_src() { return file_get_contents(__DIR__ . '/admin-lib.php'); }
$libSrc = file_get_contents(__DIR__ . '/monstrocity-themes-lib.php');

/* ---- 1. the seed, parsed out of the schema doc ---------------------------- */
$doc = file_get_contents(__DIR__ . '/monstrocity-schema.md');
$at  = strpos($doc, 'VALUES');
$sql = substr($doc, $at + 6, strpos($doc, ';', $at) - $at - 6);
preg_match_all('/\(([^()]*(?:\([^)]*\)[^()]*)*)\)/', $sql, $mm);
$cols = array('slug','project_id','project_name','title','policy_ids',
              'orientations','ipfs_prefixes','background','extension','theme_group',
              'group_order','req_innercircle','req_dev','sort_order','active','created_at');
$seed = array();
foreach ($mm[1] as $tuple) {
	/* split on commas that are not inside single quotes */
	$parts = preg_split("/,(?=(?:[^']*'[^']*')*[^']*$)/", $tuple);
	if (count($parts) !== count($cols)) continue;
	$row = array();
	foreach ($cols as $i => $c) {
		$v = trim($parts[$i]);
		if ($v === 'NULL' || $v === 'NOW()') { $row[$c] = null; continue; }
		if (strlen($v) > 1 && $v[0] === "'") $v = str_replace(array("\\'","\\\\"), array("'","\\"), substr($v, 1, -1));
		$row[$c] = $v;
	}
	$row['id'] = count($seed) + 1;
	$seed[] = $row;
}
ok(count($seed) === 49, 'the seed holds ' . count($seed) . ' themes, not the 49 that were in the code');

/* ---- 2. a stand-in for $conn --------------------------------------------- */
class MonStubRes {
	private $rows; private $i = 0;
	public function __construct($r) { $this->rows = $r; }
	public function fetch_assoc() { return $this->i < count($this->rows) ? $this->rows[$this->i++] : null; }
}
/*
 * THE STUB OBEYS THE QUERY, it does not ignore it.
 *
 * The first version sorted and filtered in PHP regardless of the SQL handed
 * to it, which meant the SQL was never tested at all: reversing the ORDER BY
 * and deleting the `active = 1` filter both passed. A stub that answers
 * correctly no matter what it is asked is not a test of the caller.
 *
 * It is not a SQL engine. It honours exactly the two clauses this function's
 * output depends on, and records the query so the assertions below can be
 * explicit about what was asked for.
 */
class MonStubConn {
	public $rows; public $lastSql = ''; public $sqls = array();
	public function __construct($r) { $this->rows = $r; }
	/* Collections attached to themes: array(theme_id => array(policy, ...)). */
	public $links = array();
	public function query($sql) {
		$this->lastSql = $sql; $this->sqls[] = $sql;

		/* TWO TABLES NOW, so the stub has to know which one it was asked for.
		   Returning themes for every query would make the collection-override
		   path untestable -- it would never see a link row. */
		if (strpos($sql, 'monstrocity_theme_collections') !== false) {
			$rows = array();
			foreach ($this->links as $tid => $policies) {
				foreach ($policies as $i => $pol) {
					if ($pol === '') continue;          // the query filters these out
					$rows[] = array('theme_id' => (string)$tid, 'policy' => $pol, '_o' => $i);
				}
			}
			usort($rows, function ($a, $b) {
				return array((int)$a['theme_id'], $a['_o']) <=> array((int)$b['theme_id'], $b['_o']);
			});
			return new MonStubRes($rows);
		}

		$r = $this->rows;
		if (preg_match('/\bactive\s*=\s*1\b/i', $sql)) {
			$r = array_filter($r, function ($x) { return (int)$x['active'] === 1; });
		}
		$r = array_values($r);
		if (preg_match('/ORDER BY\s+sort_order\s+(ASC|DESC)/i', $sql, $m)) {
			$dir = strtoupper($m[1]) === 'DESC' ? -1 : 1;
			usort($r, function ($a, $b) use ($dir) { return $dir * ((int)$a['sort_order'] <=> (int)$b['sort_order']); });
		}
		return new MonStubRes($r);
	}
}
$conn = new MonStubConn($seed);

/* ---- 3. the original literal, rendered by the original code --------------- */
/* The frozen original. monstrocity.php no longer contains the literal -- that
   is the whole point of the change -- so the reference lives in its own file
   and never moves again. */
$snap = file_get_contents(__DIR__ . '/monstrocity-themes-snapshot.php');
$body = substr($snap, strpos($snap, '?>') + 2);
$body = rtrim(ltrim($body, "\r\n"), " \t\r\n");
ok(substr_count($body, 'policyIds:') === 49,
   'the snapshot holds ' . substr_count($body, 'policyIds:') . ' themes, not the 49 that were in the code');
/* And the literal really is gone from the page. */
$page = file_get_contents(__DIR__ . '/monstrocity.php');
ok(strpos($page, 'group: "Partner Project Themes"') === false,
   'monstrocity.php still carries the theme literal, so the page and the table can drift apart');
ok(strpos($page, 'monstrocity_themes_js($conn') !== false,
   'monstrocity.php does not render its themes from the database');

function render_original($body, $innercircle, $dev) {
	/* The block is PHP plus text, so evaluating it IS the original behaviour --
	   no reimplementation of the conditionals to get subtly wrong. */
	ob_start();
	eval('?>' . $body);
	$o = ob_get_clean();
	return rtrim($o, " \t\r\n");
}

/* ---- 4. byte comparison, every visibility combination --------------------- */
$combos = array(
	array(0, 0, 'logged out / ordinary member'),
	array(1, 0, 'Inner Circle'),
	array(1, 1, 'Inner Circle + dev'),
	array(0, 1, 'dev who is NOT Inner Circle (the nesting case)'),
);
foreach ($combos as $c) {
	list($ic, $dv, $label) = $c;
	$want = render_original($body, $ic, $dv);
	$got  = rtrim(monstrocity_themes_js($conn, (bool)$ic, (bool)$dv), " \t\r\n");

	/*
	 * THE GATE CHANGED DELIBERATELY, AND NOT BY EDITING THE SNAPSHOT.
	 *
	 * Byte-identity was the right test for the migration: it proved that
	 * moving 49 themes out of a literal into a table altered nothing, and
	 * that was confirmed against the live page.
	 *
	 * Themes are now ordered alphabetically by project within each group,
	 * because sort_order put every NEW theme at the bottom of its group and
	 * Happy Hoppers landed after everything else. That is a deliberate change
	 * to the output, so byte-identity cannot hold any more -- and the honest
	 * answer is to change what is asserted, NOT to regenerate the snapshot
	 * until it agrees. The snapshot stays exactly as the literal was.
	 *
	 * What must still hold is that the SET is untouched: the same themes, in
	 * the same groups, visible to exactly the same people. Only the sequence
	 * within a group may move. The ordering itself is asserted separately,
	 * against monstrocity_sort_themes().
	 */
	$grab = function ($js) {
		$out = array(); $g = '';
		if (preg_match_all('/group: "([^"]+)"|value: "([^"]+)"/', $js, $m, PREG_SET_ORDER)) {
			foreach ($m as $x) {
				if ($x[1] !== '') { $g = $x[1]; $out[$g] = isset($out[$g]) ? $out[$g] : array(); continue; }
				$out[$g][] = $x[2];
			}
		}
		return $out;
	};
	$wantSet = $grab($want);
	$gotSet  = $grab($got);
	ok(array_keys($wantSet) === array_keys($gotSet),
	   $label . ': the groups changed -- was [' . implode(' | ', array_keys($wantSet))
	 . '], now [' . implode(' | ', array_keys($gotSet)) . ']');
	$lost = array(); $gained = array();
	foreach ($wantSet as $g2 => $slugs) {
		$mine   = isset($gotSet[$g2]) ? $gotSet[$g2] : array();
		$lost   = array_merge($lost,   array_values(array_diff($slugs, $mine)));
		$gained = array_merge($gained, array_values(array_diff($mine, $slugs)));
	}
	ok($lost === array(),   $label . ': themes left their group: ' . implode(', ', $lost));
	ok($gained === array(), $label . ': themes appeared the original did not have: ' . implode(', ', $gained));
	$nWant = 0; foreach ($wantSet as $v) $nWant += count($v);
	$nGot  = 0; foreach ($gotSet  as $v) $nGot  += count($v);
	ok($nWant === $nGot, $label . ": the original showed $nWant themes, this shows $nGot");
	printf("  same %2d themes in %d groups, reordered   %s\n", $nGot, count($gotSet), $label);
}

/* ---- 4b. the SHAPE, which the whitespace-blind comparison above cannot see --
 *
 * Stripping whitespace to forgive the PHP-tag artifact also forgives every
 * other whitespace change, including collapsing the newlines between groups.
 * That is semantically harmless in JS but it is still an unreviewed change to
 * generated output, and the mutation that did it sailed through. So the exact
 * line and group counts are pinned per combination. If the formatting is ever
 * deliberately changed, these numbers get updated in the same commit.
 */
/* Each count dropped by exactly one per theme (42, 48, 49, 42) when the dead
   ipfsPrefixes line stopped being emitted. Updated deliberately, which is the
   point of pinning them: the gate made a shape change announce itself rather
   than slide through. */
$shape = array(
	'0|0' => array(392, 3, 42),
	'1|0' => array(451, 4, 48),
	'1|1' => array(460, 4, 49),
	'0|1' => array(392, 3, 42),
);
foreach ($combos as $c) {
	list($ic, $dv, $label) = $c;
	$o = monstrocity_themes_js($conn, (bool)$ic, (bool)$dv);
	list($nl, $gr, $it) = $shape[$ic . '|' . $dv];
	$haveNl = substr_count($o, "\n");
	$haveGr = substr_count($o, 'group: ');
	$haveIt = substr_count($o, 'policyIds:');
	ok($haveNl === $nl, "$label: $haveNl newlines, expected $nl -- the generated layout changed");
	ok($haveGr === $gr, "$label: $haveGr groups, expected $gr");
	ok($haveIt === $it, "$label: $haveIt themes, expected $it");
}

/* The query really did ask for those two things, in the real SQL, not just in
   whatever the stub chose to do. */
/* The THEMES query specifically -- lastSql is now whichever ran most recently,
   and the collections read runs second. Asserting against the wrong one is how
   this check briefly started failing for the right reason. */
$themeSql = '';
foreach ($conn->sqls as $q) if (strpos($q, 'FROM monstrocity_themes') !== false) $themeSql = $q;
$linkSql = '';
foreach ($conn->sqls as $q) if (strpos($q, 'monstrocity_theme_collections') !== false) $linkSql = $q;
ok($themeSql !== '', 'no query was ever issued against monstrocity_themes');
ok(preg_match('/\bactive\s*=\s*1\b/i', $themeSql) === 1,
   'the themes query does not filter on active = 1, so a retired theme still renders');
ok(preg_match('/ORDER BY\s+sort_order\s+ASC/i', $themeSql) === 1,
   'the themes query does not order by sort_order ASC, so group order is whatever the table returns');
ok($linkSql !== '', 'the attached collections are never read, so linking one would do nothing');
ok(preg_match('/ORDER BY\s+tc\.theme_id\s+ASC,\s*tc\.sort_order\s+ASC/i', $linkSql) === 1,
   'attached collections are read in no defined order, so a theme\'s policy list could reshuffle between page loads');

/* ---- 4c. collections override the legacy policy string ------------------- */
/*
 * A theme covers several collections, which is why some carry a list of
 * policy ids. Where those collections exist here, the policy is read from
 * them. Where they do not, the hardcoded string stands.
 *
 * The first half of this is the safety property for the migration: with
 * nothing attached, output is unchanged -- which is what every byte
 * comparison above has already proved, since $links starts empty.
 */
$before = monstrocity_themes($conn);
$apprIx = null;
foreach ($before as $i => $r) if ($r['slug'] === 'apprentices') $apprIx = $i;
ok($apprIx !== null, 'the apprentices theme is missing from the seed');

if ($apprIx !== null) {
	$legacy = $before[$apprIx]['policy_ids'];
	ok($legacy !== '', 'apprentices has no legacy policy string to override');

	$conn->links = array((int)$before[$apprIx]['id'] => array('aaa111', 'bbb222'));
	$after = monstrocity_themes($conn);
	ok($after[$apprIx]['policy_ids'] === 'aaa111,bbb222',
	   'attached collections did not replace the legacy policy ids (got "'
	 . $after[$apprIx]['policy_ids'] . '")');

	/* Order is the link order, not whatever the table felt like. */
	$conn->links = array((int)$before[$apprIx]['id'] => array('zzz999', 'aaa111'));
	$after = monstrocity_themes($conn);
	ok($after[$apprIx]['policy_ids'] === 'zzz999,aaa111',
	   'attached collections are not emitted in their sort order');

	/* Everyone else is untouched by one theme being linked. */
	$others = 0;
	foreach ($after as $i => $r) if ($i !== $apprIx && $r['policy_ids'] !== $before[$i]['policy_ids']) $others++;
	ok($others === 0, $others . ' other themes changed when one theme was linked');

	/* A theme with links but no usable policy keeps its legacy string rather
	   than rendering an empty policy list, which would silently un-gate it. */
	$conn->links = array((int)$before[$apprIx]['id'] => array(''));
	$after = monstrocity_themes($conn);
	ok($after[$apprIx]['policy_ids'] === $legacy,
	   'a theme linked to a collection with no policy lost its legacy ids and now matches nothing');

	/* Two collections can legitimately share a policy (the same policy covering
	   more than one collection row). The rendered list must not repeat it --
	   the client splits this string and a duplicate is a wasted comparison at
	   best and a confusing admin display at worst. */
	$conn->links = array((int)$before[$apprIx]['id'] => array('dup111', 'dup111', 'other2'));
	$after = monstrocity_themes($conn);
	ok($after[$apprIx]['policy_ids'] === 'dup111,other2',
	   'a policy shared by two attached collections is emitted twice (got "'
	 . $after[$apprIx]['policy_ids'] . '")');

	$conn->links = array();   // back to the migration state for anything below
}

/*
 * IF THE LINK TABLE CANNOT BE READ, EVERY THEME KEEPS ITS LEGACY POLICIES.
 *
 * Same deploy window as the themes table itself: this code can be live before
 * monstrocity_theme_collections exists. Failing that read must not blank out
 * the policy ids, because a theme with no policies matches no NFTs and would
 * quietly stop recognising anyone's holdings.
 */
class MonHalfConn extends MonStubConn {
	public function query($sql) {
		if (strpos($sql, 'monstrocity_theme_collections') !== false) return false;   // table absent
		return parent::query($sql);
	}
}
$half = new MonHalfConn($seed);
$halfRows = monstrocity_themes($half);
$fullRows = monstrocity_themes(new MonStubConn($seed));
$lost = 0;
foreach ($halfRows as $i => $r) if ($r['policy_ids'] !== $fullRows[$i]['policy_ids']) $lost++;
ok(count($halfRows) === 49 && $lost === 0,
   'with the link table missing, ' . $lost . ' themes lost their policy ids -- those themes '
 . 'would match nobody\'s NFTs until the table exists');

/* And with nothing attached, every theme still carries the policy string it
   had in the literal -- compared as a SET, since the order is now different
   on purpose. */
$plain = monstrocity_themes_js($conn, true, true);
$polOf = function ($js) {
	$out = array();
	if (preg_match_all('/value: "([^"]*)",\s*\n\s*project: "[^"]*",\s*\n\s*title: "[^"]*",\s*\n\s*policyIds: "([^"]*)"/', $js, $m, PREG_SET_ORDER))
		foreach ($m as $x) $out[$x[1]] = $x[2];
	ksort($out);
	return $out;
};
$wantPol = $polOf(render_original($body, 1, 1));
$gotPol  = $polOf($plain);
ok(count($wantPol) === 49, 'could not read the policy ids out of the snapshot (' . count($wantPol) . ')');
ok($wantPol === $gotPol,
   'with no collections attached, some theme no longer carries the policy ids it had in the code');

/* ---- 4d. THE PAGE'S ASSEMBLY, not just the generator ---------------------
 *
 * Everything above tests monstrocity_themes_js(). None of it tested how
 * monstrocity.php splices the result between "const themes = [" and "];",
 * and that is where the first bug after deploy actually was: `?>` swallows
 * the newline immediately after it, so the page emitted "}\t  ];" with the
 * line break gone. Valid JS, wrong output, and invisible to every check here.
 *
 * So render the page's own template, with the same stub in scope, and look
 * at what it really produces.
 */
$page  = file_get_contents(__DIR__ . '/monstrocity.php');
$ps    = strpos($page, 'const themes = [');
$pe    = strpos($page, '];', $ps);
$tmpl  = substr($page, $ps, $pe - $ps + 2);
/* The names the template expects. $user_id joined them when the picker
   learned to lead with the projects a player holds -- without it the eval
   below raises an undefined-variable warning that lands INSIDE the rendered
   array, which is exactly the class of bug this block exists to catch. */
$innercircle = true; $dev = true; $user_id = 0;
ob_start();
eval('?>' . $tmpl);
$assembled = ob_get_clean();

ok(substr_count($assembled, 'policyIds:') === 49,
   'the page template rendered ' . substr_count($assembled, 'policyIds:') . ' themes, not 49');
ok(strpos($assembled, "}\n	  ];") !== false,
   'the array does not close on its own line -- a `?>` is eating the newline before "];"');
ok(strpos($assembled, '<?php') === false && strpos($assembled, '?>') === false,
   'a PHP tag survived into the rendered page');
ok(preg_match('/const themes = \[\s*\n\s*\{/', $assembled) === 1,
   'the array does not open cleanly before its first entry');

/* ---- 4e. the new ordering ------------------------------------------------ */
/*
 * sort_order put every new theme at the BOTTOM of its group, so Happy
 * Hoppers appeared after everything else in Partner Project Themes. With
 * fifty themes the only order a reader can predict is alphabetical.
 */
$ordRows = array(
	array('slug'=>'zenith',       'project_name'=>'Zenith',        'title'=>'A',            'group_order'=>0, 'sort_order'=>1),
	array('slug'=>'happyhoppers', 'project_name'=>'Happy Hoppers', 'title'=>'Hoppers',      'group_order'=>0, 'sort_order'=>99),
	array('slug'=>'monstrocity',  'project_name'=>'Monstrocity',   'title'=>'Default Game', 'group_order'=>0, 'sort_order'=>0),
	array('slug'=>'adapunks',     'project_name'=>'ADA Punks',     'title'=>'ADA Punks',    'group_order'=>2, 'sort_order'=>5),
	array('slug'=>'blackflag',    'project_name'=>'Black Flag',    'title'=>'Black Flag',   'group_order'=>0, 'sort_order'=>2),
);
$ord = array_column(monstrocity_sort_themes($ordRows), 'slug');
ok($ord === array('monstrocity', 'blackflag', 'happyhoppers', 'zenith', 'adapunks'),
   'themes are not grouped then alphabetised by project: ' . implode(', ', $ord));
/* The newest theme must NOT be last just because its sort_order is highest. */
ok(array_search('happyhoppers', $ord) < array_search('zenith', $ord),
   'a newly added theme still lands after everything else in its group');
/* Groups keep their own order regardless of their names. */
ok(array_search('adapunks', $ord) === 4, 'group order was not respected');
/* The default game is pinned, or it sorts under M among the partners. */
ok($ord[0] === 'monstrocity', 'the default game is no longer first in its group');
/* Case must not decide: a lowercase project name sorting after "Zenith" is
   the classic strcmp mistake. */
$caseRows = array(
	array('slug'=>'a','project_name'=>'zebra','title'=>'x','group_order'=>0,'sort_order'=>0),
	array('slug'=>'b','project_name'=>'Apple','title'=>'x','group_order'=>0,'sort_order'=>1),
);
ok(array_column(monstrocity_sort_themes($caseRows), 'slug') === array('b', 'a'),
   'a lowercase project name sorts after an uppercase one');
/* Same project, two themes: title breaks the tie, then sort_order. */
/* sort_order deliberately DISAGREES with the title order here. With both
   agreeing, dropping the title comparison changed nothing and the mutation
   passed -- the fixture has to be able to tell them apart. */
$tieRows = array(
	array('slug'=>'t2','project_name'=>'Same','title'=>'Second','group_order'=>0,'sort_order'=>1),
	array('slug'=>'t1','project_name'=>'Same','title'=>'First', 'group_order'=>0,'sort_order'=>9),
);
ok(array_column(monstrocity_sort_themes($tieRows), 'slug') === array('t1', 't2'),
   'two themes from one project are not ordered by title (sort_order is winning instead)');

/*
 * AND THE READER MUST USE IT. Every check above calls monstrocity_sort_themes()
 * directly, so deleting the call from monstrocity_themes() left them all
 * green while the page rendered in table order. Read the order back out of
 * the generated JS instead.
 */
$renderedJs = monstrocity_themes_js($conn, true, true);
$seq = array(); $curG = '';
if (preg_match_all('/group: "([^"]+)"|project: "([^"]+)"/', $renderedJs, $sm, PREG_SET_ORDER)) {
	foreach ($sm as $x) {
		if ($x[1] !== '') { $curG = $x[1]; continue; }
		$seq[$curG][] = $x[2];
	}
}
ok($seq !== array(), 'could not read the rendered theme order back');
foreach ($seq as $gname => $projects) {
	/* The default game is pinned ahead of the alphabet; drop it before
	   checking the rest is sorted. */
	$check = $projects;
	if (isset($check[0]) && $check[0] === 'Monstrocity') array_shift($check);
	$sorted = $check;
	usort($sorted, function ($x, $y) { return strcmp(strtolower($x), strtolower($y)); });
	ok($check === $sorted,
	   'the rendered output of "' . $gname . '" is not alphabetical by project. Got: '
	 . implode(', ', array_slice($check, 0, 6)) . '...');
}
/* Happy Hoppers specifically -- the reported case. It must not be last in
   its group simply because it was added last. */
foreach ($seq as $gname => $projects) {
	$at = array_search('Happy Hoppers', $projects, true);
	if ($at === false) continue;
	ok($at !== count($projects) - 1 || count($projects) === 1,
	   'Happy Hoppers is still last in ' . $gname . ', which is what was reported');
}

/* ---- 5. the data itself survived ----------------------------------------- */
$all = monstrocity_themes($conn);
ok(count($all) === 49, 'the reader returns ' . count($all) . ' themes, not 49');
$slugs = array_column($all, 'slug');
ok(count(array_unique($slugs)) === count($slugs), 'two themes share a slug, so one folder would serve both');
$dev = array_values(array_filter($all, function ($r) { return (int)$r['req_dev'] === 1; }));
ok(count($dev) === 1 && $dev[0]['slug'] === 'j2',
   'the dev-only theme is no longer exactly j2, so the nested visibility was lost');
foreach ($all as $r) {
	if ((int)$r['req_dev'] === 1 && (int)$r['req_innercircle'] !== 1) {
		ok(false, $r['slug'] . ' requires dev but not Inner Circle, which the old nesting could never produce');
	}
}
/* ---- 6. a missing table renders the frozen list, not an empty picker ------ */
class MonDeadConn { public $lastSql=''; public function query($s){ $this->lastSql=$s; return false; } }
$dead = new MonDeadConn();
foreach (array(array(0,0),array(1,1)) as $k) {
	$fb = monstrocity_themes_js($dead, (bool)$k[0], (bool)$k[1]);
	$n  = substr_count($fb, 'policyIds:');
	ok($n === ($k[0] ? 49 : 42),
	   'with no table the fallback rendered ' . $n . ' themes for innercircle=' . $k[0]
	 . ', so a deploy that lands before the SQL would leave the picker wrong');
}
ok(strpos(monstrocity_themes_js($dead, false, false), 'group: "Partner Project Themes"') !== false,
   'the fallback does not produce a usable theme list');

/* ---- 7. the admin rules -------------------------------------------------- */
echo "\nadmin validation\n";

/* A slug becomes a folder name and a URL path, so the interesting cases are
   the hostile ones, not the tidy ones. */
$slugCases = array(
	array('apprentices2', array(),                '',     'a plain slug'),
	array('',             array(),                'bad',  'empty'),
	array('../etc',       array(),                'bad',  'path traversal'),
	array('a/b',          array(),                'bad',  'a slash'),
	array('Theme',        array(),                'bad',  'uppercase'),
	array('my theme',     array(),                'bad',  'a space'),
	array('-lead',        array(),                'bad',  'leading hyphen'),
	array('trail-',       array(),                'bad',  'trailing hyphen'),
	array('.',            array(),                'bad',  'a bare dot'),
	array('..',           array(),                'bad',  'a double dot'),
	array('theme%00',     array(),                'bad',  'a null byte escape'),
	array(str_repeat('a', 65), array(),           'bad',  '65 characters'),
	array('taken',        array('taken'),         'bad',  'a duplicate'),
	array('free',         array('taken'),         '',     'not a duplicate'),
);
foreach ($slugCases as $c) {
	list($slug, $taken, $want, $label) = $c;
	$got = monstrocity_slug_problem($slug, $taken);
	$isBad = ($got !== '');
	ok($isBad === ($want === 'bad'),
	   "slug check wrong for $label (\"$slug\"): " . ($isBad ? "refused: $got" : 'accepted'));
}

$base = array('slug'=>'ok-theme','project_name'=>'P','title'=>'T','theme_group'=>'G',
              'orientations'=>'Left','extension'=>'png','policy_ids'=>'');
ok(monstrocity_validate_theme($base) === array(), 'a valid theme was refused: '
   . implode(' | ', monstrocity_validate_theme($base)));

$bad = $base; $bad['project_name'] = '  ';
ok(monstrocity_validate_theme($bad) !== array(), 'a blank project name was accepted');
$bad = $base; $bad['theme_group'] = '';
ok(monstrocity_validate_theme($bad) !== array(), 'a theme with no group was accepted');
$bad = $base; $bad['orientations'] = 'Sideways';
ok(monstrocity_validate_theme($bad) !== array(), 'a nonsense orientation was accepted');
$bad = $base; $bad['extension'] = 'php';
ok(monstrocity_validate_theme($bad) !== array(), 'a .php extension was accepted, which would write executable art');

/* A truncated policy id is the paste error that produces a theme matching
   nobody, with nothing in any log to say so. */
$bad = $base; $bad['policy_ids'] = '93ff51e7dfdf32314fd2f99ff222aa9c92f486b7';
ok(monstrocity_validate_theme($bad) !== array(), 'a 40-character policy id was accepted');
$good = $base; $good['policy_ids'] = '93ff51e7dfdf32314fd2f99ff222aa9c92f486b7d2cc0d46b64a9785';
ok(monstrocity_validate_theme($good) === array(), 'a real 56-hex policy id was refused');
$two = $base; $two['policy_ids'] = '93ff51e7dfdf32314fd2f99ff222aa9c92f486b7d2cc0d46b64a9785,'
                                 . 'b3dab69f7e6100849434fb1781e34bd12a916557f6231b8d2629b6f6';
ok(monstrocity_validate_theme($two) === array(), 'a two-policy list was refused');
$comma = $base; $comma['policy_ids'] = '93ff51e7dfdf32314fd2f99ff222aa9c92f486b7d2cc0d46b64a9785,';
ok(monstrocity_validate_theme($comma) !== array(), 'a trailing comma was accepted');

/* The visibility nesting, preserved from the original conditionals. */
$nest = $base; $nest['req_dev'] = 1; $nest['req_innercircle'] = 0;
ok(monstrocity_validate_theme($nest) !== array(),
   'dev-only without Inner Circle was accepted, which the old nesting could never produce');
$nest['req_innercircle'] = 1;
ok(monstrocity_validate_theme($nest) === array(), 'dev + Inner Circle was refused');

ok(monstrocity_clean_collection_ids(array('3','3','x','0','-2','7')) === array(3, 7),
   'collection ids are not cleaned to unique positive ints in order');
ok(monstrocity_clean_collection_ids(array()) === array(), 'an empty collection list did not stay empty');

/* ---- 7b. the project name is inherited, not retyped ---------------------- */
$projStub = array(4 => array('name' => 'Happy Hoppers'), 9 => array('name' => 'Black Flag'));
ok(monstrocity_display_project('', 4, $projStub) === 'Happy Hoppers',
   'a blank name did not inherit the linked project');
ok(monstrocity_display_project('Hoppy Valentines', 4, $projStub) === 'Hoppy Valentines',
   'a typed name was overwritten by the project -- the override is the whole point');
ok(monstrocity_display_project('   ', 4, $projStub) === 'Happy Hoppers',
   'a name of spaces counted as an override');
ok(monstrocity_display_project('', 0, $projStub) === '',
   'a name appeared from nowhere with no project linked');
ok(monstrocity_display_project('', 999, $projStub) === '',
   'an unknown project id produced a name');

/* And validation follows the same rule: a name is only required when there is
   no project to inherit from. */
$inh = array('slug'=>'x','project_name'=>'','project_id'=>4,'title'=>'T','theme_group'=>'G',
             'orientations'=>'','extension'=>'png','policy_ids'=>'');
ok(monstrocity_validate_theme($inh) === array(),
   'a blank name with a linked project was refused: ' . implode(' | ', monstrocity_validate_theme($inh)));
$inh['project_id'] = 0;
ok(monstrocity_validate_theme($inh) !== array(),
   'a blank name with NO linked project was accepted, so the theme would render unlabelled');

/* ---- 8. the admin page's dangerous edges --------------------------------- */
echo "\nadmin page safety\n";
$ap = file_get_contents(__DIR__ . '/admin-monstrocity.php');
/* BOTH comment styles, because a "// admin_require();" satisfied a plain
   strpos on the collage page and the gate-removal mutation passed. */
$apNo = harness_strip_comments($ap);

ok(strpos($apNo, 'admin_require();') !== false, 'the Monstrocity admin is not gated to the admin');
ok(strpos($apNo, 'admin_require();') < strpos($apNo, "include 'header.php'"),
   'admin_require() runs after output has started, so the gate cannot redirect');

/*
 * THE SLUG BECOMES A DIRECTORY. mkdir() with anything from $_POST is a path
 * traversal unless it has been checked first, so the ORDER is the property:
 * validation, then the write. Presence of the validator proves nothing if it
 * runs after the folder has already been made.
 */
$vAt = strpos($apNo, 'monstrocity_validate_theme(');
$mAt = strpos($apNo, '@mkdir(');
ok($vAt !== false && $mAt !== false && $vAt < $mAt,
   'the theme folder is created before the slug has been validated, which makes '
 . 'mkdir() reachable with a traversal');
ok(strpos($apNo, 'if ($errs) {') !== false && strpos($apNo, 'if ($errs) {') < $mAt,
   'nothing branches on the validation result before the folder is written');

/*
 * NOTHING FROM $_POST REACHES SQL UNESCAPED. Checked per query rather than
 * per file: the file obviously contains both $_POST and query(), and that
 * proves nothing about whether they ever meet.
 */
$bad = 0;
if (preg_match_all('/\$conn->query\(((?:[^()]|\([^()]*\))*)\)/s', $apNo, $qm)) {
	foreach ($qm[1] as $q) if (strpos($q, '$_POST') !== false || strpos($q, '$_GET') !== false) $bad++;
}
ok($bad === 0, $bad . ' query(...) calls interpolate $_POST or $_GET directly');
/* And the values that do reach SQL went through one of the two safe routes. */
ok(substr_count($apNo, 'real_escape_string') >= 1, 'no string is escaped anywhere, which cannot be right');
ok(preg_match('/\$esc\s*=\s*function/', $apNo) === 1, 'the per-value escaper is gone');

/*
 * A TICKED COLLECTION WITH NO POLICY ID MUST SAY SO.
 *
 * Attaching collections overrides the legacy policy_ids string wholesale, so
 * a collection whose own policy is empty does not merely add nothing -- it
 * helps replace a working string with a narrower set, and the theme quietly
 * stops matching NFTs it matched yesterday. The checkbox used to render that
 * collection as a bare "&hellip;", indistinguishable from a policy that was
 * simply shortened for the label.
 *
 * The TERNARY ITSELF IS EXECUTED, both ways, rather than grepped for: a
 * check that the file mentions 'no policy id' passes just as well if the
 * branch is wired to the wrong side of the comparison.
 */
if (preg_match('/echo (trim\(\(string\)\$c\[\x27policy\x27\]\).*?)\s*;\s*\?>/s', $ap, $lm)) {
	$label = eval('return function ($c) { return ' . $lm[1] . '; };');
	$blank = $label(array('policy' => ''));
	$real  = $label(array('policy' => str_repeat('b3', 28)));
	ok(strpos($blank, 'no policy id') !== false,
	   'a collection with no policy id is labelled "' . $blank . '", which reads as a real policy');
	ok(strpos($blank, '&hellip;') === false,
	   'the empty-policy label still carries the ellipsis that made it look truncated');
	ok(strpos($real, 'b3b3b3') === 0 && substr($real, -8) === '&hellip;',
	   'a real policy is no longer shown on the checkbox: "' . $real . '"');
} else {
	ok(false, 'the collection checkbox no longer labels the policy at all');
}

/*
 * AND THE SAVE MUST REPORT WHAT THE OVERRIDE TOOK AWAY. Three distinct
 * cases, each its own message: a ticked collection with no policy, a ticked
 * set with no policies at all, and a legacy policy no ticked collection
 * covers. The last is the one the user hit, so array_diff against the legacy
 * string is the property -- a page that only counted blanks would have said
 * nothing at all about a policy that moved out of scope.
 */
ok(strpos($apNo, 'monstrocity_theme_policies($conn)') !== false,
   'the save never re-reads the derived policies, so it cannot know what it changed');
ok(preg_match('/array_diff\(\$legacy, \$have\)/', $apNo) === 1,
   'nothing compares the new derived set against the policy_ids string it just overrode');
/* Each branch named, not counted: a count breaks every time a warning is
   added and says nothing about which one went. */
foreach (array(
	'if ($blank)'                   => 'a ticked collection with no policy id goes unmentioned',
	'if (!$have)'                   => 'a ticked set with no policies at all goes unmentioned',
	'else if ($lost)'               => 'a policy the ticked collections do not cover goes unmentioned',
	'$wrote !== count($links)'      => 'a half-written link set goes unmentioned, so the theme is '
	                                 . 'silently narrower than what was ticked',
	/* The one that needs NOTHING ticked. Every other warning is inside
	   `if ($links)`, so a theme saved with no collections and an emptied
	   policy list -- which is what reading the filter as a select-all gets
	   you -- went through all of them and said nothing. */
	'$ends_with === \'\''           => 'a theme that ends up with no policy ids from either '
	                                 . 'source saves silently and offers only the defaults',
) as $needle => $why) {
	ok(strpos($apNo, $needle) !== false, $why);
}
ok(substr_count($apNo, "\$msgs['warn'][]") >= 4,
   'the override warnings are not all raised as warnings (found '
 . substr_count($apNo, "\$msgs['warn'][]") . ')');

/*
 * AND THE MISSING TABLE MUST BE SAID OUT LOUD, TWICE.
 *
 * NOTHING IN THE CODEBASE CREATES monstrocity_theme_collections -- it is a
 * manual step out of monstrocity-schema.md. Until it is run, the DELETE and
 * the INSERTs below both fail, mysqli does not throw, and the page reports
 * "Saved." while every tick is discarded. Reopen the form and the boxes are
 * empty with no explanation anywhere, and a theme whose policy_ids were
 * cleared in the belief the collections had taken over now matches nobody.
 *
 * On the FORM, so the edit is not made twice, and on the SAVE, because a
 * form rendered before the table was dropped is still open somewhere.
 */
/* And it must be OUTSIDE the `if ($links)` block, or it can never fire for
   the case it exists for. Position, not presence: the check itself reads
   correctly in either place. */
$endsAt = strpos($apNo, '$ends_with === \'\'');
$linksAt = strpos($apNo, 'if ($links && monstrocity_theme_links_table($conn)) {');
ok($endsAt !== false && $linksAt !== false && $endsAt < $linksAt,
   'the no-policies warning sits inside the block that requires collections to be ticked, '
 . 'which is the one case it exists for');

ok(strpos($apNo, 'if (!monstrocity_theme_links_table($conn)) {') !== false,
   'the save writes links without checking the table exists, so every tick is discarded in silence');

/*
 * THE FILTER MUST NOT LOOK LIKE A SELECT-ALL.
 *
 * It was one unlabelled checkbox, "Show every project's collections", sitting
 * directly above a list of checkboxes -- which is where a select-all lives.
 * It got ticked, nothing was selected, and the theme saved matching nobody.
 * A radio pair is a two-state choice rather than a thing you switch on, and
 * the bulk action it was mistaken for now exists beside it.
 */
ok(strpos($apNo, 'type="radio" name="_colfilter"') !== false,
   'the project filter is a lone checkbox again, which reads as a select-all over the list below it');
ok(substr_count($apNo, 'type="radio" name="_colfilter"') === 2,
   'the filter radio pair is incomplete, so one of its two states cannot be chosen');
ok(strpos($apNo, 'id="mt-coltick"') !== false && strpos($apNo, 'id="mt-colclear"') !== false,
   'there is no bulk tick, so the filter is still the only thing that looks like one');

/*
 * AND EVERY ONE OF THEM HAS TO OUT-SPECIFY admin-css.php.
 *
 * That file is included at the END of this page, and it sets
 * `.adm label{display:flex;flex-direction:column}` and
 * `.adm button{background:#00c8a0;font-weight:bold}` -- both (0,1,1), both
 * therefore beating a bare class on a tie. Unscoped, the filter radios
 * stacked their dot above their text, the two tools rendered as filled mint
 * primaries louder than Save, and every collection row put its checkbox on
 * the line above its name. None of that is visible in the source; it was
 * caught by previewing against the real stylesheet IN THE REAL ORDER.
 */
$css = substr($ap, strpos($ap, '<style>'), strpos($ap, '</style>') - strpos($ap, '<style>'));
foreach (array('.mt-mini', '.mt-radio', '.mt-cols label') as $sel) {
	/* ANCHORED ON THE BRACE. A plain strpos for ".adm .mt-radio " matched the
	   DESCENDANT rule ".adm .mt-radio input", so unscoping the rule that
	   actually fights .adm label passed. The selector has to be the whole
	   selector, not a prefix of a longer one. */
	ok(preg_match('/(^|[},\s])' . preg_quote('.adm ' . $sel, '/') . '\s*[{,]/m', $css) === 1,
	   $sel . ' is not scoped under .adm, so admin-css.php wins the tie and overrides it');
}
/* The page's own <style> must still come BEFORE that include, or the reasoning
   above is wrong and these rules are fighting a different battle. */
ok(strpos($ap, '<style>') < strpos($ap, "include 'admin-css.php'"),
   'admin-css.php is no longer included after this page\'s own style block');
/* A bare <button> inside a form submits it: both of these would save the
   theme instead of ticking anything. */
ok(preg_match_all('/<button type="button" class="mt-mini"/', $apNo) === 2,
   'a bulk-action button is missing type="button" and will submit the form');
/* Untick clears EVERYTHING; tick only what is shown. A hidden tick that the
   clear button refuses to touch is a link the admin can neither see nor
   remove. */
$clearAt = strpos($apNo, "clear.addEventListener('click'");
$clearFn = $clearAt === false ? '' : substr($apNo, $clearAt, 220);
ok($clearFn !== '' && strpos($clearFn, "rows.forEach(function (r) { r.querySelector('input').checked = false; });") !== false,
   'Untick all skips hidden rows, leaving links the admin cannot see or remove');
ok(strpos($apNo, "if (!r.classList.contains('hid')) r.querySelector('input').checked = true;") !== false,
   'Tick all shown ticks hidden rows too, so the filter stops meaning anything');
ok(substr_count($apNo, 'monstrocity_theme_links_table($conn)') >= 3,
   'the missing table is not reported on the form as well as the save, so the edit gets made twice');
/* And the probe itself has to actually ask the database. */
$libNo = harness_strip_comments($libSrc);
ok(preg_match("/SHOW TABLES LIKE 'monstrocity_theme_collections'/", $libNo) === 1,
   'monstrocity_theme_links_table() does not ask the database whether the table is there');
/* NULL is not the empty string, and `x <> \'\'` is NULL for a NULL row --
   excluded, but by accident rather than by statement. */
ok(strpos(str_replace('\\', '', $libNo), "c.policy IS NOT NULL AND c.policy <> ''") !== false,
   'the policy query relies on three-valued logic to drop NULL policies instead of saying so');
/* The warnings must not be errors: dropping a policy on purpose is a normal
   edit and refusing it would make the form unusable. */
ok(strpos($apNo, "\$msgs['err'][] = count(\$blank)") === false,
   'the empty-policy notice was raised to an error, which refuses a legitimate edit');

/* An edit must not be able to move a theme's folder out from under its art. */
ok(strpos($apNo, "\$was['slug'] !== \$t['slug']") !== false,
   'the slug can be changed on an existing theme, orphaning everything already uploaded');

/*
 * LIST OR FORM, NEVER BOTH. The form was a 420px column next to the list and
 * had grown seventeen controls. The two views are now exclusive, which is
 * only true if the markup actually branches on it.
 */
ok(preg_match('/if \(!\$row\):/', $ap) === 1, 'the view does not branch between list and form');
ok(substr_count($ap, '<table class="mt">') === 1, 'the themes table is rendered more than once');
/*
 * The form must sit inside the else branch, not before it.
 *
 * Anchored on the unique FORM banner, NOT on "<?php else:" -- the list cell
 * that reports policies has its own inline if/elseif/else, so searching for
 * the first "<?php else:" found that one and the check passed with the
 * branch separator deleted. An anchor that matches more than one thing is
 * not an anchor.
 */
$elseAt = strpos($ap, '<?php else: /* ================= FORM');
$formAt = strpos($ap, '<form method="post"');
/* strrPos: the list cell has its own inline endif, which closes long before
   the branch does. Same ambiguity as the else above, one line later. */
$endAt  = strrpos($ap, '<?php endif; ?>');
ok($elseAt !== false, 'the list/form branch separator is gone, so both views render at once');
ok($elseAt !== false && $formAt > $elseAt && $formAt < $endAt,
   'the form is not inside the else branch, so the list page renders it too');

/* The collection filter must never hide something already ticked -- a theme
   can span projects and you cannot save what you cannot see. */
ok(strpos($ap, "r.querySelector('input').checked") !== false,
   'the collection filter can hide a ticked collection');
ok(strpos($ap, "all.checked || pid === '0'") !== false,
   'the filter has no escape hatch for showing every project');

/*
 * dist/flexbox.css styles bare `a` with text-align:center for the whole
 * platform, so any anchor or label in a scoped component has to restate it.
 * Asserted CONDITIONALLY: if that global ever goes, this guard should drop
 * rather than pin a rule nothing is countering any more.
 */
$fb = @file_get_contents(__DIR__ . '/dist/flexbox.css');
if ($fb !== false && preg_match('/(^|})\s*a\s*\{[^}]*text-align\s*:\s*center/s', $fb)) {
	foreach (array('.mt-back', '.mt-field label', '.mt-cols label', 'table.mt a.slug') as $sel) {
		ok(preg_match('/' . preg_quote($sel, '/') . '[^}]*text-align/', $ap) === 1,
		   $sel . ' does not restate text-align, so the global `a { text-align:center }` centres it');
	}
}

/*
 * A REFUSED SAVE MUST HAND BACK WHAT WAS TYPED.
 *
 * Reported from real use: one missing field wiped the whole form. The page
 * rebuilt it from the database on any validation error, so a submission that
 * was never stored had nothing to rebuild from. Uploads cannot be restored by
 * anybody, which is exactly why losing the text as well is the difference
 * between re-picking two files and starting over.
 */
ok(strpos($apNo, '$repost') !== false, 'a refused save still discards the submission');
$errAt  = strpos($apNo, 'if ($errs) {');
$repAt  = strpos($apNo, '$repost      = $t;');
$mergeAt= strpos($apNo, 'array_merge((array)$row, $repost)');
ok($repAt !== false && $errAt !== false && $repAt > $errAt,
   'the submission is kept outside the error branch, so a successful save would redisplay too');
ok($mergeAt !== false && $mergeAt > $repAt,
   'what was typed is never merged back over the row read from the database');
ok(strpos($apNo, 'monstrocity_group_override(') !== false,
   'a newly typed group name is not handed back, so it vanishes from a refused form');

/* The admin list reads in the order the picker renders, not table order.
   sort_order put every new theme at the bottom, which made a new one hard
   to find in the panel for the same reason it was hard to find in game. */
ok(strpos($apNo, 'monstrocity_sort_themes($themes)') !== false,
   'the themes list is still in sort_order, so a new theme lands at the bottom of the panel '
 . 'while the picker shows it alphabetically');

/*
 * AND THE BUG UNDERNEATH IT. A POST over post_max_size reaches PHP with
 * $_POST and $_FILES already discarded -- no warning, nothing in
 * $_FILES['x']['error'] because there is no $_FILES. The page then reported
 * whichever field it validated first, so an oversized image was announced as
 * "the title is required". CONTENT_LENGTH survives, which is the only way to
 * tell that case apart from an empty form.
 */
/* DRIVEN, not grepped. The earlier version looked for the word
   CONTENT_LENGTH in the page, which stays true however the condition is
   broken -- a mutation that disabled the whole check passed it. */
ok(monstrocity_post_discarded('POST', array(), 9000000) === true,
   'an oversized POST (empty $_POST, non-zero CONTENT_LENGTH) is not recognised');
ok(monstrocity_post_discarded('POST', array('title' => 'x'), 9000000) === false,
   'a POST that arrived intact was treated as discarded');
ok(monstrocity_post_discarded('POST', array(), 0) === false,
   'a POST with no body at all was reported as oversized');
ok(monstrocity_post_discarded('GET', array(), 9000000) === false,
   'a GET was treated as a discarded POST');
ok(monstrocity_post_discarded('post', array(), 100) === true,
   'a lowercase method slipped past the check');

ok(monstrocity_group_override('Bonus Themes', array('Bonus Themes' => 2)) === '',
   'an existing group was echoed into the new-group box, which would duplicate it');
ok(monstrocity_group_override('Frog Themes', array('Bonus Themes' => 2)) === 'Frog Themes',
   'a brand-new group name is dropped when the form is redisplayed');
ok(monstrocity_group_override('', array()) === '', 'an empty group produced a value');
ok(monstrocity_group_override('  ', array()) === '', 'whitespace counted as a group name');

$dropAt = strpos($apNo, '$post_discarded');
$valAt  = strpos($apNo, 'monstrocity_validate_theme(');
ok($dropAt !== false && $dropAt < $valAt,
   'the discarded-POST check runs after validation, so the wrong message still wins');
ok(preg_match('/REQUEST_METHOD.*?&&\s*!\$post_discarded/s', $apNo) === 1,
   'the save path still runs on a discarded POST, where every field reads empty');
ok(strpos($ap, "ini_get('post_max_size')") !== false,
   'the real limits are never shown, so the fix is guesswork');

/*
 * NO PAGE MAY HARDCODE ipfs.io. It answers 429 to this server -- measured
 * 2026-10-05, recorded in lib/ipfs-gateways.php, and confirmed again on a
 * Happy Hoppers poster: filebase 200, ipfs.io 429, dweb.link 429. The game
 * had it hardcoded in two places and in every theme's stored prefix, so a
 * theme NFT was fetched from a gateway that refuses us -- a failed image and
 * a browser retrying it, which is what "stuttering" looks like.
 */
$gamePage = file_get_contents(__DIR__ . '/monstrocity.php');
ok(substr_count($gamePage, "'https://ipfs.io/ipfs/'") === 0,
   'monstrocity.php still hardcodes ipfs.io, which answers 429 to this server');
ok(strpos($gamePage, 'ipfs_gateways()') !== false,
   'the game does not read the platform\'s measured gateway list');
ok(strpos($gamePage, "require_once __DIR__ . '/lib/ipfs-gateways.php'") !== false,
   'ipfs_gateways() is only required inside a db.php function, so the page would call an '
 . 'undefined function when it echoes the list');
ok(strpos($gamePage, 'MONSTROCITY_DEAD_GATEWAYS') !== false,
   'a theme can still pin itself to a gateway that refuses us');
/* And a new theme must not be created pointing at it. */
ok(strpos($ap, "'ipfs_prefixes'=>'https://ipfs.io/ipfs/'") === false,
   'a new theme is still created defaulting to ipfs.io');

/* The filter has to actually drop them. Driven, since the rule is a list. */
$deadList = array('ipfs.io', 'dweb.link', 'nftstorage.link', 'w3s.link');
foreach ($deadList as $dead)
	ok(strpos($gamePage, "'" . $dead . "'") !== false,
	   $dead . ' is not in the game\'s dead-gateway list, though it refuses this server');

/*
 * ipfs_prefixes IS DEAD END TO END, which is what makes the column safe to
 * drop. Nothing selects it, nothing writes it, and the generated array no
 * longer carries it. Storing a gateway per theme pinned 49 themes to one
 * that refuses this server and made a gateway going bad a data migration.
 */
ok(strpos($libSrc, 'ipfs_prefixes') === false
   || strpos($libSrc, "'SELECT id, slug, project_name, title, policy_ids, orientations,\n") !== false,
   'monstrocity-themes-lib.php still selects ipfs_prefixes');
ok(strpos($apNo, "\$_POST['ipfs_prefixes']") === false,
   'the theme form still writes ipfs_prefixes, a column nothing reads');
ok(strpos($apNo, 'ipfs_prefixes=') === false, 'the UPDATE still sets ipfs_prefixes');
ok(preg_match('/INSERT INTO[\s\S]{0,400}ipfs_prefixes/', $apNo) !== 1,
   'the INSERT still names ipfs_prefixes');
ok(strpos(monstrocity_themes_js($conn, true, true), 'ipfsPrefixes') === false,
   'the generated array still carries ipfsPrefixes, which keeps suggesting it means something');

/* The tab is registered, so the page is reachable at all. */
$tabs = admin_tabs_src();
ok(strpos($tabs, 'admin-monstrocity.php') !== false, 'the Monstrocity tab is not in admin_tabs()');


echo "\nthe legacy policy strings convert only where it is lossless\n";
/*
 * Attaching collections replaces the policy string WHOLESALE, and
 * `orientations` is positional against it (monstrocity-schema.md). So a
 * theme whose five policies map to three collections must NOT be
 * converted: it would silently stop matching the other two and the
 * orientations would shift under it. Only a one-for-one mapping is safe.
 */
foreach (array(
	array('p1,p2,p3', 3, 0, 'ready'),
	array('p1,p2,p3', 2, 0, 'partial'),
	array('p1,p2,p3', 4, 0, 'ambiguous'),
	array('p1,p2,p3', 0, 0, 'none'),
	array('p1,p2,p3', 3, 2, 'linked'),
	array('',         0, 0, 'empty'),
	array(' p1 , p2 ',2, 0, 'ready'),
) as $c) {
	$got = monstrocity_link_verdict($c[0], $c[1], $c[2]);
	ok($got === $c[3], "policy_ids '$c[0]' with $c[1] matched and $c[2] linked reads as '$got', not '$c[3]'");
}
foreach (array('ready','partial','ambiguous','none','linked','empty') as $v)
	ok(monstrocity_link_reason($v) !== '', "the '$v' verdict has no explanation on the page");

/* THE CONVERSION ITSELF. It refuses in SQL what the verdict refuses in
   PHP, or the page and the statement would disagree about what is safe. */
$mtl = (string) file_get_contents(__DIR__ . '/admin-monstrocity-themelink.php');
ok(strpos($mtl, 'INSERT IGNORE INTO monstrocity_theme_collections') !== false,
   'the conversion is not idempotent, so running it twice duplicates links');
ok(strpos($mtl, 'NOT EXISTS (SELECT 1 FROM monstrocity_theme_collections x') !== false,
   'the conversion touches themes that are already linked');
ok(strpos($mtl, "WHERE TRIM(c.policy) <> ''") !== false,
   'a policy-less collection can be linked, which matches no NFT at all');
/* The one-for-one rule, as the count of CSV entries. */
ok(strpos($mtl, "LENGTH(\$csv) - LENGTH(REPLACE(\$csv, ',', '')) + 1") !== false,
   'the conversion does not compare matches against the number of policies, so it links partial themes and drops the rest');
/* Position preserved, or the orientations shift. */
ok(strpos($mtl, 'FIND_IN_SET(TRIM(c.policy) $coll, $csv) - 1') !== false,
   'sort_order is not the policy position, so the positional orientations are reassigned');
/* The two columns carry DIFFERENT COLLATIONS -- collections.policy is
   utf8mb4_unicode_ci, monstrocity_themes.policy_ids is _general_ci --
   and FIND_IN_SET refuses to compare across them. Forced on both sides
   rather than altering a live column for a one-time read. */
ok(strpos($mtl, "\$coll = 'COLLATE utf8mb4_general_ci';") !== false,
   'the printed SQL does not force a collation, so FIND_IN_SET throws Illegal mix of collations');
ok(substr_count($mtl, '$coll, $csv') === 3,
   'a FIND_IN_SET is left without the collation on both sides');
/*
 * FIND_IN_SET DOES NOT TRIM, and the stored CSVs have spaces after the
 * commas -- ajax/get-nft-assets.php has always run trim() over them,
 * which is why that went unnoticed. Without stripping them, a theme
 * written "p1, p2" matches only its FIRST policy, so the count test
 * above fails for it and the whole conversion reports nothing to do.
 * That is exactly what it did report.
 */
ok(strpos($mtl, "REPLACE(t.policy_ids, ' ', '') \$coll") !== false,
   'the conversion does not strip spaces from policy_ids, so FIND_IN_SET misses every policy after the first');
/* Three: the sort_order, the join, and the count subquery on c2. */
ok(substr_count($mtl, 'FIND_IN_SET(TRIM(c') === 3
   && strpos($mtl, 'FIND_IN_SET(c.policy, t.policy_ids)') === false,
   'a FIND_IN_SET is left comparing untrimmed values, so the two halves of the rule disagree');
/* The report resolves policies the same way, or the page would promise
   something the statement will not do. */
ok(strpos($mtl, "strtolower(trim(\$c['policy']))") !== false
   && strpos($mtl, "isset(\$bypolicy[strtolower(\$pol)])") !== false,
   'the report matches policies differently from the conversion, so the verdicts can lie');
ok(strpos($mtl, "No collection holds:") !== false,
   'the page says a theme is not ready without naming the policies that have no collection');

/*
 * THE PLANNER IS WHAT RUNS, not the printed SQL. Two INSERT..SELECTs
 * over FIND_IN_SET failed on the live database -- no trimming, then
 * mixed collations -- and neither could be reproduced here. PHP
 * matching has no collation to mix and is testable without a database,
 * which is the point of moving it.
 */
ok(strpos($mtl, 'monstrocity_link_plan($rows, $bypolicy)') !== false,
   'the page still converts by running the raw SQL, which cannot be tested here');
ok(strpos($mtl, 'INSERT IGNORE INTO monstrocity_theme_collections ') !== false,
   'the conversion insert is not idempotent');
ok(strpos($mtl, '$rows = mtl_report($conn, $have_table, $bypolicy);   /* verdicts move */') !== false,
   'the page shows the verdicts from before the conversion ran');

$cols = array('aaa' => array('id' => 10), 'bbb' => array('id' => 11), 'ccc' => array('id' => 12));
$plan = monstrocity_link_plan(array(
	array('id' => 1, 'policy_ids' => 'aaa, bbb',      'linked' => 0),
	array('id' => 2, 'policy_ids' => 'aaa,zzz',       'linked' => 0),
	array('id' => 3, 'policy_ids' => 'AAA',           'linked' => 0),
	array('id' => 4, 'policy_ids' => 'aaa,bbb',       'linked' => 2),
	array('id' => 5, 'policy_ids' => '',              'linked' => 0),
	array('id' => 6, 'policy_ids' => 'ccc, bbb, aaa', 'linked' => 0),
), $cols);
ok(array_keys($plan) === array(1, 3, 6),
   'the planner converts the wrong themes: ' . implode(',', array_keys($plan)));
/* Spaces after the commas are the whole reason the first attempt found
   nothing, so this is the case that matters most. */
ok($plan[1] === array(array(10, 0), array(11, 1)),
   'a policy list written with spaces does not resolve, or loses its order');
ok($plan[3] === array(array(10, 0)), 'policy matching is case-sensitive');
/* sort_order is the CSV position, which is what orientations index on. */
ok($plan[6] === array(array(12, 0), array(11, 1), array(10, 2)),
   'sort_order does not follow the policy order, so the orientations shift');
ok(strpos($mtl, "SHOW TABLES LIKE 'monstrocity_theme_collections'") !== false,
   'the page does not check the table exists, and mysqli returns false for a missing table without throwing');

echo ($fail ? "\n$fail check(s) FAILED\n" : "\nall theme checks passed\n");
exit($fail ? 1 : 0);
