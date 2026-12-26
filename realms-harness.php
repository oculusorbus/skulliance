<?php
/* realms-harness.php — CLI only. Static. No database.
 *
 * TWO FAILURES I SHIPPED IN ONE AFTERNOON, both from the same move: pulling
 * the locations panel out of realms.php into a partial. The panel was
 * assigning variables at global scope that the REST of the page read
 * hundreds of lines later, and taking it away took them.
 *
 *   $realm_id   the right column read it for the realm image, the Theme
 *               dropdown and the Faction select. Undefined, the theme fell
 *               through to a hardcoded default and looked like the saved
 *               theme had changed.
 *
 *   $levels     read at $levels[1] INSIDE the big <script> block. The
 *               warning printed into the middle of the JavaScript, which is
 *               a syntax error, which stops the WHOLE block -- 1,500 lines
 *               of it, including the quick menu and the panel switcher. The
 *               page rendered every panel at once.
 *
 * AND IT IS INVISIBLE FROM THE PAGE. A warning inside a <script> does not
 * appear in document.body.innerText, so the browser reported zero warnings
 * while the page was thoroughly broken. That is why this is a file and not
 * a habit.
 *
 * A third one in the same afternoon: reading getLocationInfo($conn) at the
 * point of use, which is ~800 lines after $conn->close(). Same result -- a
 * PHP error inside the script block.
 *
 * Usage: php realms-harness.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$fail = 0;
function ok($cond, $what) { global $fail; if (!$cond) { $fail++; echo "  FAIL  $what\n"; } }

/**
 * Source with comments removed.
 *
 * THREE TIMES NOW a check in this codebase has matched the comment that
 * explains the very thing being checked -- 'discordmsg' in the daily-reward
 * harness, 'filterNFTsForm' in the get-realm check, 'toggleRaids' here. A
 * comment saying "X was removed" contains X. Strip before searching, or
 * search for a form only markup can have.
 */
function no_comments($src) {
	$out = '';
	foreach (token_get_all($src) as $t) {
		if (is_string($t)) { $out .= $t; continue; }
		if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) {
			$out .= str_repeat("\n", substr_count($t[1], "\n"));
			continue;
		}
		$out .= $t[1];
	}
	return $out;
}

/** Brace-match a function out of a source string. */
function extract_fn_db($src, $name) {
	$at = strpos($src, 'function ' . $name . '(');
	if ($at === false) return '';
	$open = strpos($src, '{', $at);
	$d = 0;
	for ($i = $open, $n = strlen($src); $i < $n; $i++) {
		if ($src[$i] === '{') $d++;
		elseif ($src[$i] === '}') { $d--; if ($d === 0) return substr($src, $at, $i - $at + 1); }
	}
	return '';
}

$file = __DIR__ . '/realms.php';
$src  = file_get_contents($file);
$toks = token_get_all($src);

/*
 * Variables that arrive from somewhere else: db.php, skulliance.php,
 * header.php, the partials, and PHP itself. Everything NOT in here has to be
 * assigned in realms.php before it is read.
 */
$external = array(
	'this', 'GLOBALS', '_SESSION', '_POST', '_GET', '_SERVER', '_COOKIE', '_FILES', '_ENV',
	'conn',               // db.php
	'points_multiplier',  // skulliance.php
	'name', 'avatar_url', 'title', 'url', 'user', 'id', 'status', 'member', // header.php
	'rl_panel', 'rl_guide', 'rl_cons', 'rl_prev', 'rl_manage', 'rl_can_manage',
	'rl_e', 'r', 'q', 'ef', 'bits', 'n', 'cid', 'cname', 'qty', 'cls', 'tip',
	'act', 'on', 'manage', 'loc_id', 'loc',   // the partial's own locals
);

/* ---------- 1. nothing is read before it is written ------------------------ */
echo "variables the page reads\n";
$assigned = array();
$read     = array();
$n = count($toks);
for ($i = 0; $i < $n; $i++) {
	if (!is_array($toks[$i]) || $toks[$i][0] !== T_VARIABLE) continue;
	$var  = ltrim($toks[$i][1], '$');
	$line = $toks[$i][2];
	/* Assignment, foreach target, or a by-reference/compound write. */
	$j = $i + 1;
	while ($j < $n && is_array($toks[$j]) && $toks[$j][0] === T_WHITESPACE) $j++;
	$next = $j < $n ? (is_array($toks[$j]) ? $toks[$j][0] : $toks[$j]) : null;
	$isWrite = ($next === '=' || $next === T_PLUS_EQUAL || $next === T_CONCAT_EQUAL
	         || $next === T_MINUS_EQUAL);
	/* foreach (... as $k => $v) */
	$k = $i - 1;
	while ($k >= 0 && is_array($toks[$k]) && $toks[$k][0] === T_WHITESPACE) $k--;
	$prev = $k >= 0 ? (is_array($toks[$k]) ? $toks[$k][0] : $toks[$k]) : null;
	if ($prev === T_AS || $prev === T_DOUBLE_ARROW) $isWrite = true;

	if ($isWrite) { if (!isset($assigned[$var])) $assigned[$var] = $line; }
	else          { if (!isset($read[$var]))     $read[$var]     = $line; }
}
$orphans = array();
foreach ($read as $var => $line) {
	if (in_array($var, $external, true)) continue;
	if (!isset($assigned[$var])) $orphans[$var] = $line;
}
printf("  %d assigned, %d read, %d read but never assigned\n",
	count($assigned), count($read), count($orphans));
foreach ($orphans as $var => $line) echo "    \$$var first read at line $line\n";
ok(!$orphans,
   'realms.php reads ' . implode(', ', array_map(function ($v) { return '$' . $v; },
     array_keys($orphans)))
 . ' and never assigns it. If that read sits inside the <script> block the PHP '
 . 'warning becomes a JS syntax error and the entire block stops running.');

/* Read before written, in source order, is the same bug with a definition. */
$late = array();
foreach ($read as $var => $rline) {
	if (in_array($var, $external, true)) continue;
	if (isset($assigned[$var]) && $assigned[$var] > $rline) $late[$var] = "$rline before $assigned[$var]";
}
ok(!$late, 'read before it is assigned: ' . json_encode($late));

/* ---------- 2. nothing queries a closed connection ------------------------- */
echo "\nthe connection\n";
$closeAt = strpos($src, '$conn->close()');
ok($closeAt !== false, 'realms.php never closes its connection');
$closeLine = substr_count(substr($src, 0, $closeAt), "\n") + 1;
$after = substr($src, $closeAt + 14);
/* Any db.php helper takes $conn as its first argument, so that is the shape
   to look for rather than a list of function names that will go stale. */
preg_match_all('/\b([a-zA-Z_][a-zA-Z0-9_]*)\s*\(\s*\$conn\b/', $after, $um, PREG_OFFSET_CAPTURE);
$uses = array();
foreach ($um[1] as $u) {
	$line = $closeLine + substr_count(substr($after, 0, $u[1]), "\n");
	$uses[] = $u[0] . '() at line ~' . $line;
}
printf("  closes at line %d; %d call(s) use \$conn after that\n", $closeLine, count($uses));
foreach ($uses as $u) echo "    $u\n";
ok(!$uses,
   'realms.php uses $conn after closing it: ' . implode(', ', $uses)
 . '. The error prints wherever the call sits -- inside the <script> block that '
 . 'is a syntax error and the whole block dies.');

/* ---------- 3. the panel is included, not rebuilt -------------------------- */
echo "\nstructure\n";
ok(strpos($src, "include __DIR__ . '/realms-locations.php'") !== false,
   'realms.php no longer includes the shared panel partial');
$styleAt  = strpos($src, "\n<style>");
$markupAt = strpos($src, '<div class="row" id="row0">');
printf("  <style> at byte %d, first markup at byte %d\n", $styleAt, $markupAt);
ok($styleAt !== false && $markupAt !== false && $styleAt < $markupAt,
   'the page stylesheet is below the markup again -- the panel paints unstyled '
 . 'first and the item icons, which have no width of their own, fill the screen '
 . 'until it arrives');

/* ---------- 4. the switcher cannot reach for an element that is not there -- */
/*
 * toggleSections() walks a list of panel ids and touches each one's
 * .style and its matching -icon, unguarded. Delete a panel -- as the raid
 * and faction stats panel just was -- and getElementById returns null,
 * .style throws, and the whole <script> block stops. That block is 1,500
 * lines and holds the quick menu, so the symptom is the entire page
 * rendering as one long dump. It has happened twice for other reasons; this
 * closes the third door.
 */
echo "\nthe panel switcher\n";
preg_match("/var sections = \[([^\]]*)\]/", $src, $sm);
ok(!empty($sm[1]), 'could not find the sections list in toggleSections()');
preg_match_all("/'([a-z]+)'/", $sm[1], $names);
$sections = $names[1];
printf("  sections: %s\n", implode(', ', $sections));
foreach ($sections as $sec) {
	ok(preg_match('/id="' . $sec . '"|id=\'' . $sec . '\'/', $src) === 1,
	   "toggleSections() lists '$sec' but nothing renders id=\"$sec\" -- "
	 . 'getElementById returns null, .style throws, and the whole script block dies');
	ok(preg_match('/data-sec="' . $sec . '"/', $src) === 1,
	   "no nav link with data-sec=\"$sec\" for section '$sec' -- the section is "
	 . 'reachable only by hash, and rlMark() will never light anything for it');
}
/* And the reverse: a link pointing at a section the list does not know about
   would switch to a panel toggleSections() never hides again. */
preg_match_all('/data-sec="([a-z]+)"/', $src, $im);
foreach (array_unique($im[1]) as $link) {
	ok(in_array($link, $sections, true),
	   "there is a nav link for '$link' that toggleSections() never hides or selects");
}
/*
 * AND NOTHING MAY DEREFERENCE A '-icon' ID AGAIN. The bottom bar is gone;
 * the twenty unguarded getElementById('<sec>-icon') calls that opened this
 * block went with it. One left behind throws on the FIRST statement of a
 * 1,500-line <script> and the page comes back as a single stack of panels.
 */
$realmsJs = $src;
preg_match_all("/getElementById\((['\"])([a-z]+)-icon\\1\)/", no_comments($realmsJs), $icons);
ok(empty($icons[0]),
   'realms.php still reads a <section>-icon element; the quick menu that provided '
 . 'them is gone, so this is a null dereference at the top of the script block');
/* Every other direct touch of a panel id outside that loop. */
preg_match_all("/getElementById\('([a-z-]+)'\)\.style/", $src, $gm);
$missing = array();
foreach (array_unique($gm[1]) as $id) {
	if (!preg_match('/id="' . preg_quote($id, '/') . '"|id=\'' . preg_quote($id, '/') . '\'/', $src)
	    && strpos($src, "id='" . $id . "'") === false) $missing[$id] = true;
}
/* back-to-top-button lives in header.php, not here. */
unset($missing['back-to-top-button']);
ok(!$missing, 'the script sets .style on ids this page never renders: '
            . implode(', ', array_keys($missing)));

/* ---------- 5. the loader ---------------------------------------------------- */
echo "\nthe loader\n";
$loaderAt  = strpos($src, 'id="rl-loader"');
$flushAt   = strpos($src, '@flush();');
$markupAt2 = strpos($src, '<div class="row" id="row0">');
ok($loaderAt !== false, 'the full-screen loader is gone');
ok($flushAt !== false && $loaderAt < $flushAt && $flushAt < $markupAt2,
   'the loader is not flushed before the page does its work -- it would arrive '
 . 'with everything else and show nothing');
ok(strpos($src, "getElementById('rl-loader')") !== false,
   'nothing dismisses the loader, so the page would stay behind it');

/* ---------- 6. the identity panel ------------------------------------------ */
/*
 * Swapping this block in is what swallowed the whole #raids row a moment
 * ago -- caught by the switcher check above, which is the third time that
 * check has earned itself. These pin the pieces the panel needs.
 */
echo "\nthe identity panel\n";
ok(strpos($src, "include __DIR__ . '/realms-identity.php'") !== false,
   'realms.php no longer includes the identity partial');
$ident = file_get_contents(__DIR__ . '/realms-identity.php');
foreach (array('id="realmName"', 'id="filterNFTs"', 'id="faction"', 'id="ri-image"', 'id="ri-msg"')
         as $hook) {
	ok(strpos($ident, $hook) !== false, "the identity panel lost $hook");
}
ok(strpos($src, 'function setRealmIdentity') !== false,
   'setRealmIdentity() is gone, so both dropdowns would do nothing');
ok(strpos($ident, 'setRealmIdentity(') !== false,
   'the dropdowns are not wired to setRealmIdentity()');
/* editRealmName() lives in skulliance.js and writes into #realmName. */
ok(strpos(file_get_contents(__DIR__ . '/skulliance.js'), "getElementById('realmName')") !== false
   || strpos($ident, 'editRealmName') !== false,
   'nothing renames the realm any more');
/* The old full-page submit must not come back. */
ok(strpos($ident, 'factionsForm') === false && strpos($ident, '.submit()') === false,
   'the identity panel submits a form again -- that reloads the whole page to '
 . 'change one dropdown, which is what this replaced');

/* ---------- 6b. the refresh renders the same panel as the page ------------- */
/*
 * ajax/get-locations.php replaces the WHOLE locations panel, header and
 * all. Any flag it passes the partial differently from realms.php is a
 * control that exists on load and disappears the first time anything
 * refreshes the list -- which is what happened to the Guide button: set
 * false here on the mistaken theory that it sat outside the fragment, it
 * vanished on the first stock, equip or upgrade.
 */
echo "\nthe panel refresh\n";
$refresh = file_get_contents(__DIR__ . '/ajax/get-locations.php');
/* Only the flags the PARTIAL reads from its caller: anything it uses but
   never assigns itself. That keeps loop variables in either file -- the CSS
   generator's $rl_cid, the partial's own $rl_spare -- out of the comparison. */
$partialSrc = file_get_contents(__DIR__ . '/realms-locations.php');
preg_match_all('/\$rl_([a-z_]+)/', $partialSrc, $used);
preg_match_all('/\$rl_([a-z_]+)\s*=/', $partialSrc, $setInPartial);
/* `$rl_x = isset($rl_x) ? $rl_x : default;` is not the partial owning that
   variable -- it is the partial declaring that the CALLER supplies it and
   giving a fallback. Treating it as an assignment is how $rl_guide fell out
   of this comparison, which is the very flag that went wrong. */
preg_match_all('/\$rl_([a-z_]+)\s*=\s*isset\(\$rl_\1\)/', $partialSrc, $defaulted);
$owned = array_diff(array_unique($setInPartial[1]), array_unique($defaulted[1]));
$contract = array_values(array_diff(array_unique($used[1]), $owned));
printf("  the partial expects from its caller: %s\n", implode(', ', $contract));
ok(!empty($contract), 'the partial appears to take nothing from its caller, which cannot be right');

preg_match_all('/\$rl_([a-z_]+)\s*=\s*([^;]+);/', $src, $pageFlags, PREG_SET_ORDER);
preg_match_all('/\$rl_([a-z_]+)\s*=\s*([^;]+);/', $refresh, $refFlags, PREG_SET_ORDER);
$pf = array(); foreach ($pageFlags as $m) $pf[$m[1]] = trim($m[2]);
$rf = array(); foreach ($refFlags as $m) $rf[$m[1]] = trim($m[2]);
foreach ($pf as $k => $v) {
	if (!in_array($k, $contract, true)) continue;
	if ($k === 'panel') continue;                 // the data itself, built the same way
	if (!isset($rf[$k])) { ok(false, "realms.php sets \$rl_$k and the refresh does not"); continue; }
	printf("  \$rl_%-8s page=%-28s refresh=%s\n", $k, $v, $rf[$k]);
	ok($rf[$k] === $v,
	   "\$rl_$k is '$v' on the page and '{$rf[$k]}' on the refresh -- whatever that "
	 . 'controls will be there on load and gone the moment the panel reloads');
}

/* ---------- 6c. the realm panel has one copy too --------------------------- */
/*
 * ajax/get-realm.php re-renders the realm column, and toggleSections() swaps
 * it in every time the desktop layout shows Locations. It carried its own
 * copy of the OLD panel -- heading outside .content, "Theme:" labels, the
 * hidden form that reloaded the page -- so the rebuilt panel was replaced by
 * the old one on the first toggle and was never actually seen on a phone or
 * a desktop. The same drift as ajax/get-locations.php, found the same way:
 * by the owner screenshotting markup that no longer exists in the source.
 */
echo "\nthe realm panel refresh\n";
$grealm = file_get_contents(__DIR__ . '/ajax/get-realm.php');
ok(strpos($grealm, "realms-identity.php") !== false,
   'ajax/get-realm.php does not include the identity partial -- it is rendering '
 . 'its own copy of the realm panel, which will silently replace the real one');
/* MATCHED AS MARKUP, not as words. The first version of this check looked
   for the bare string 'filterNFTsForm' and found it in this file's own
   comment explaining what had been removed -- the same self-reference that
   caught out daily-reward-harness.php. */
foreach (array('<label for="filterNFTs"', 'id="filterNFTsForm"', 'id="factionsForm"')
         as $stale) {
	ok(strpos($grealm, $stale) === false,
	   "ajax/get-realm.php still renders '$stale' from the old panel");
}
printf("  get-realm.php is %d bytes and includes the partial: %s\n",
	strlen($grealm), strpos($grealm, 'realms-identity.php') !== false ? 'yes' : 'NO');

/* ---------- 7. the icons are fetched once each ----------------------------- */
/*
 * The seven item icons are drawn in the inventory strip and on all seven
 * locations. As <img> that was 56 requests for 7 files, and on a phone a
 * different one failed to arrive on every load. They are CSS backgrounds
 * now: one request each, and a miss leaves an empty slot rather than a
 * broken-image glyph.
 */
/* ---------- 7b. the attack panel is one copy too --------------------------
 *
 * THE THIRD TIME. get-locations.php, then get-realm.php, now get-realms.php
 * -- each carried its own stale copy of a panel, so the redesigned markup in
 * realms.php was swapped out for the old one by the first refresh. On a
 * desktop that refresh happens immediately, which is how a rebuilt panel
 * shipped that the player had literally never seen.
 */
echo "\nthe attack panel\n";
$attackPartial = __DIR__ . '/realms-attack.php';
ok(is_file($attackPartial), 'realms-attack.php is gone; the Attack panel header is '
 . 'back to being written out twice');
$gRealms = file_get_contents(__DIR__ . '/ajax/get-realms.php');
foreach (array('realms.php' => $src, 'ajax/get-realms.php' => $gRealms) as $who => $body) {
	ok(strpos($body, "realms-attack.php") !== false,
	   "$who does not include realms-attack.php -- it is rendering its own copy "
	 . 'of the Attack header, which is the drift that has now bitten three panels');
	/* The MARKUP, not the identifier: realms.php names #filterRealms twice in
	   its squaring block, which is not a second copy of the control. */
	ok(strpos(no_comments($body), 'name="filterRealms"') === false,
	   "$who still writes its own Sort By control");
}
/* no_comments(), because the partial's own header comment quotes the very
   markup being looked for. That is the FOURTH time a check in this file has
   matched the comment explaining it. */
$apSrc = no_comments(file_get_contents($attackPartial));
ok(strpos($apSrc, 'ra-head') !== false && strpos($apSrc, '<h2>Raid a Realm</h2>') !== false
   && strpos($apSrc, 'class="content realms"') !== false,
   'the Attack heading is outside the panel again -- with the sort control '
 . 'floated inside it, the two end up on different lines at opposite ends of '
 . 'a very wide panel');
/* The heading must be INSIDE .content, not before it. */
ok(strpos($apSrc, 'class="content realms"') < strpos($apSrc, '<h2>Raid a Realm</h2>'),
   'the <h2> is rendered before .content.realms opens, which is the layout '
 . 'that was reported');
printf("  attack panel: one partial, header inside the panel\n");
/* THE SWEEP TOOK THE CARDS AND LEFT THE PILLS, which is most of what is
   actually on screen in the Attack list. Every one of these carries a radius
   in dist/flexbox.css. */
foreach (array('rtc-loc-pill', 'rtc-loc-cat-boost', 'rtc-balance-pill',
               'rtc-garrison-slot') as $pill) {
	ok(preg_match('/\.' . $pill . '\b[^{]*\{[^}]*\}|\.' . $pill . '\b[^{]*,/', $src) === 1
	   || strpos($src, '.' . $pill . ',') !== false,
	   "the squaring block does not name .$pill, and flexbox.css rounds it");
}

echo "\nitem icons\n";
$panel = file_get_contents(__DIR__ . '/realms-locations.php');
$imgs  = substr_count($panel, 'src="icons/');
printf("  <img src=\"icons/...\"> in the panel: %d\n", $imgs);
ok($imgs <= 1, "the panel renders $imgs icon <img> tags; the seven item icons should be "
             . 'CSS backgrounds so each file is fetched once, not once per slot');
preg_match_all('/\.rl-ico-(\d+)\s*\{\s*background-image/', $src, $icm);
printf("  .rl-ico-N background rules: %d\n", count($icm[1]));
ok(count($icm[1]) === 0 && strpos($src, '.rl-ico-<?php') !== false
   || count($icm[1]) >= 7,
   'the .rl-ico-N background rules are missing, so every slot would be blank');

/* ---------- 8. the icons are preloaded, and the bar clears the notch ------- */
/*
 * A background-image is fetched at LOWER priority than an in-viewport <img>,
 * and this page carries 162 images with 52 of them eager. Moving the seven
 * item icons to backgrounds cut 56 requests to 7 and then let them lose the
 * race anyway -- same missing-icon symptom, different cause. The preloads
 * are what put them back in front, so losing them silently reintroduces it.
 */
echo "\nicon priority and safe areas\n";
preg_match_all('/rel="preload" as="image"/', $src, $pl);
$genPreload = strpos($src, "foreach (realm_con_names() as") !== false
           && strpos($src, 'rel="preload" as="image"') !== false;
ok($genPreload, 'the item icons are no longer preloaded -- as CSS backgrounds they '
              . 'queue behind every eager <img> on a 162-image page, which is exactly '
              . 'the intermittent missing icon that was reported twice');
/*
 * THE BAR IS GONE. It was position:fixed at the bottom, which on an iOS PWA
 * meant fighting the home indicator, and it moved between panels because it
 * reacted to the height of the page: no content, bar high; content, bar
 * dropped. Reported four times in four different words. The nav is a sticky
 * strip at the TOP now, the same control missions.php uses, and top:0 has
 * none of those problems -- nothing below the fold, no indicator to dodge,
 * no fixed positioning to lose.
 */
ok(preg_match('/\.rl-nav\s*\{[^}]*position:\s*sticky/', $src) === 1,
   'the section nav is not position:sticky -- it scrolls away on a long page, '
 . 'which is the whole reason it moved to the top');
/*
 * STICKY NEEDS A CONTAINING BLOCK TALLER THAN ONE SCREEN, and flexbox.css
 * gives .container height:100%. The nav is a direct child of it, so the
 * first cut of this pinned for exactly one viewport and then scrolled away
 * -- reported as the menu disappearing halfway down a section. Every part of
 * that is invisible in the nav's own rules, which is why it is checked here.
 */
ok(preg_match('/^\s*\.container\s*\{[^}]*height:\s*auto/m', $src) === 1,
   'realms.php no longer overrides .container height -- flexbox.css pins it to '
 . '100% of the viewport, and a position:sticky child cannot stick outside its '
 . 'containing block, so the nav will unpin one screenful down');
ok(preg_match('/height:\s*100%/', $flexContainer = (function(){
		$f = file_get_contents(__DIR__ . '/dist/flexbox.css');
		return preg_match('/\.container\s*\{([^}]*)\}/', $f, $m) ? $m[1] : '';
	})()) === 1,
   'flexbox.css no longer sets .container height:100%, so the realms override '
 . 'above is now dead weight -- delete it rather than leaving a comment '
 . 'explaining a problem that no longer exists');
/*
 * THE INSET IS PADDING, NOT `top`. body carries padding-top:env(inset) and
 * that padding SCROLLS AWAY; pinning the bar at top:env(inset) leaves the
 * band above it transparent, and page content rides up through it into the
 * clock and the battery. Paying the inset as the bar's own padding makes its
 * background own that band at every scroll position.
 */
ok(preg_match('/\.rl-nav\s*\{[^}]*top:\s*0\s*;/', $src) === 1,
   'the sticky nav does not pin at top:0, so whatever offset it uses leaves a '
 . 'transparent band above it that page content scrolls through');
ok(preg_match('/\.rl-nav\s*\{[^}]*padding:\s*calc\(\s*[0-9]+px\s*\+\s*env\(safe-area-inset-top/', $src) === 1,
   'the nav does not pay the top safe-area inset as its own padding -- on an '
 . 'iOS PWA its links sit in the strip the status bar owns');
/*
 * ORDER IS ACTION FIRST. Locations and Attack are the two places you do
 * something; Raids, Realm and the Map are things you read or set once. They
 * also have to be ADJACENT, because on a phone the swipe walks this list and
 * the two action panels being one swipe apart is the point.
 */
preg_match_all('/<a href="#[a-z]+" data-sec="([a-z]+)"/', $src, $ord);
printf("  nav order: %s\n", implode(' > ', $ord[1]));
ok(isset($ord[1][0]) && $ord[1][0] === 'locations' && isset($ord[1][1]) && $ord[1][1] === 'realms',
   'the nav no longer leads with the two action sections (Locations then '
 . 'Attack) -- reference panels are in front of them and they are no longer '
 . 'one swipe apart');
ok(isset($ord[1][4]) && $ord[1][4] === 'map',
   'the Map is not last; it is purely reference and should trail the list');

/*
 * THE LABELS SAY WHICH ONE IS THE VERB.
 *
 * Four of the five were nouns about realms: Attack opened a panel headed
 * "Realms", beside a nav item called Realm which is your own, beside Raids
 * which is your history. Measured in admin-realms.php before changing it --
 * three active owners holding 28, 34 and 48 location levels with ZERO raids
 * between them. Not a preference for upgrading; never having found it.
 */
ok(strpos($src, '>Raid a Realm</a>') !== false,
   'the raid entry is still labelled with a noun, so nothing in the nav says where you '
 . 'go to actually raid');
ok(strpos($src, '>My Raids</a>') !== false,
   'the history is not distinguished from the verb, so the two adjacent items still read '
 . 'as alternatives');
ok(strpos($apSrc, '<h2>Raid a Realm</h2>') !== false,
   'the panel heading does not match the nav item that opens it -- you press one word and '
 . 'arrive at another');

/*
 * AND AN OWNER WHO HAS NEVER RAIDED LANDS ON IT.
 *
 * The page opened on Locations for everybody since it was built, which made
 * the upgrade screen the whole landing experience.
 */
$nc = no_comments($src);
ok(preg_match('~\$rl_never_raided\s*=\s*false;~', $nc),
   'nothing works out whether this owner has ever raided');
ok(strpos($nc, 'FROM raids WHERE offense_id') !== false,
   'raids are counted from the wrong side -- being raided is not finding the raid panel, '
 . 'and counting defences would exempt exactly the newcomers this is aimed at');
/* SINGLE quotes. In a double-quoted PHP string "\$" collapses to a bare
   dollar, which the regex then reads as an end-of-string anchor -- so the
   pattern could never match and the check failed against correct code. */
ok(preg_match('~if \(\$rl_never_raided\)~', $nc),
   'the opening section is not gated on having never raided, so it fires at established '
 . 'players too');
ok(preg_match('~!window\.location\.hash[^;]*rlNav\(\x27realms\x27\)~', $nc),
   'the redirect ignores a #hash, so following a link to a specific section gets '
 . 'overridden -- worse than the problem it fixes');
ok(strpos($nc, "rlNav('realms')") !== false,
   'the section is switched by some other means than rlNav(), which is a second way of '
 . 'doing it and the two will drift');
ok(preg_match('/@media \(max-width: 700px\)[^}]*\{\s*[^}]*\.rl-nav\s*\{[^}]*padding-right/', $src) === 1
   || preg_match('/\.rl-nav\s*\{[^}]*padding-right:\s*56px/', $src) === 1,
   'the nav does not dodge the burger, which is fixed at the top right under '
 . '700px -- the last link ends up under it');
/*
 * BUT NOTHING ELSE SHOULD DODGE IT. .rl-head used to reserve 64px on the
 * right for the same burger, from when the panel started at the top of the
 * screen. The nav owns that band now: the burger runs from the top inset
 * down 39px, .rl-nav covers 0 to inset+38 opaque at z-index 20, and the two
 * only ever render together (same $realm_status branch). Measured at three
 * scroll positions -- the Guide button shares the burger's column and never
 * its rows, passing up behind the nav instead. The padding was shifting the
 * button left to avoid a collision that cannot happen.
 */
ok(preg_match('/\.rl-head \{[^}]*padding-right/', $src) === 0,
   '.rl-head is dodging the burger again, which shifts the Guide button left '
 . 'for a collision the sticky nav already makes impossible');
ok(strpos($src, 'id="quick-menu"') === false,
   'the bottom quick menu is back in realms.php; the sticky nav replaced it and '
 . 'having both means two controls disagreeing about which panel is open');
/* THE BAR MUST HUG THE BOTTOM IN STANDALONE, on the pages that still have
   one -- guardians and obscura do. flexbox.css used to lift it by the inset
   plus 10px and paint a body::after strip to mask the gap; that lift is
   invisible in desktop Chrome and was reported three times as the bar
   sitting high with dead space under it. */
$flex = file_get_contents(__DIR__ . '/dist/flexbox.css');
ok(!preg_match('/#quick-menu\s*\{[^}]*bottom:\s*calc\(env\(safe-area-inset-bottom[^}]*\+\s*10px/', $flex),
   'flexbox.css lifts #quick-menu off the bottom again in standalone -- that is the '
 . 'dead band under the bar, and it does not reproduce outside a PWA');
ok(strpos($flex, 'body:has(#quick-menu[style*="block"])::after') === false,
   'the body::after masking strip is back; it exists only to hide the gap under a '
 . 'lifted bar, and the bar is not lifted any more');
/*
 * ONE SAFE-AREA VALUE, IN THREE PLACES, AND NO SHAVE OFF ANY OF THEM.
 *
 * flexbox.css carried `padding-top: max(env(safe-area-inset-top) - 15px, 0)`
 * on body in standalone, to make page headers "sit just below the burger".
 * It could never have done that: #burger-icon is position:fixed at
 * top: env(safe-area-inset-top), so taking padding OFF body moves content
 * TOWARD the burger. Every pixel shaved made the overlap it was meant to
 * cure slightly worse, which is why it had been retuned by feel twice.
 *
 * It also broke a fix written against the honest value. .rl-nav cancels
 * body's padding with margin-top: calc(-1 * env(safe-area-inset-top)) so
 * that its resting position is its pinned position -- against `inset - 15px`
 * that overshot by 15px and pulled the bar under the status bar.
 *
 * MEASURED with a real iPhone inset standing in for env(): the nav sat at
 * y=32 against a status bar ending at 47. It lands on 47 now.
 */
ok(!preg_match('/@media\s*\(display-mode:\s*standalone\)\s*\{\s*body\s*\{[^}]*padding-top/s', $flex),
   'flexbox.css shaves the safe-area inset off body in standalone again -- that puts page '
 . 'content under the status bar, and it moves content TOWARD the fixed burger rather '
 . 'than away from it');
ok(preg_match('/body \{[^}]*padding-top:\s*env\(safe-area-inset-top/s', $flex) === 1,
   'body no longer pays the honest safe-area inset, so content renders under the clock '
 . 'in an installed PWA');
/* THE CANCELLATION HAS TO BE EXACT. .rl-nav's negative margin is written to
   undo body's padding precisely; any mismatch is the clipping above. */
ok(preg_match('/\.rl-nav\s*\{[^}]*margin:\s*calc\(-1 \* env\(safe-area-inset-top/s', $src) === 1,
   'the sticky nav no longer cancels body padding with the full inset, so its resting '
 . 'position and its pinned position differ by whatever the difference is');
/* And the burger, which is the third place the same number appears. */
ok(preg_match('/#burger-icon\s*\{[^}]*top:\s*env\(safe-area-inset-top/s', $flex) === 1,
   'the burger is no longer pinned to the safe-area inset, so it and the content below '
 . 'it are measured from different origins');

/*
 * A MODAL SITS INSIDE THE SAFE AREA, AND ONLY A PWA EVER NOTICED.
 *
 * header.php sets viewport-fit=cover, so in an installed PWA the viewport
 * begins UNDER the status bar. flexbox.css pays for that once, with
 * padding-top: env(safe-area-inset-top) on body -- but a modal is
 * position:fixed, so its containing block is the VIEWPORT and it never saw
 * that padding. Every modal on the platform opened about fifty pixels
 * above everything else with its header behind the clock.
 *
 * MEASURED, with a real iPhone inset substituted for env() because headless
 * Chrome reports every inset as 0: the modal title rendered at y=35 against
 * a status bar ending at 47. With the padding it lands at 82.
 *
 * PADDING, NOT top/height -- which is the way somebody will be tempted to
 * fix it next. The dim backdrop has to keep covering the whole screen
 * including the notch strip; insetting the box itself leaves an undimmed
 * band above the overlay. So top:0 and height:100% MUST survive.
 */
/* COMMENTS STRIPPED FIRST. The note explaining this fix contains the words
   `* { box-sizing: border-box }` -- so a non-greedy match for the rule's
   closing brace stopped inside the comment and read half a rule. Same trap
   as matching PHP prose instead of PHP code, in a different language. */
$modalcss = preg_replace('~/\*.*?\*/~s', '', file_get_contents(__DIR__ . '/dist/modal.css'));
preg_match('/\.modal\s*\{(.*?)\}/s', $modalcss, $mm);
$mrule = isset($mm[1]) ? $mm[1] : '';
ok($mrule !== '', 'the .modal rule could not be found in dist/modal.css');
ok(preg_match('/padding-top:\s*env\(safe-area-inset-top/', $mrule) === 1,
   'a modal ignores the safe area, so in the PWA it opens under the status bar with its '
 . 'header behind the clock -- invisible in a browser tab, where every inset is 0');
ok(preg_match('/padding-bottom:\s*env\(safe-area-inset-bottom/', $mrule) === 1,
   'a modal runs under the home indicator at the bottom of the screen');
ok(preg_match('/top:\s*0/', $mrule) === 1 && preg_match('/height:\s*100%/', $mrule) === 1,
   'the safe area was paid for by moving the modal box instead of padding it, which '
 . 'leaves an undimmed band above the overlay');
/* And the global border-box is what keeps height:100% honest with padding on. */
ok(preg_match('/\*\s*\{[^}]*box-sizing:\s*border-box/', $flex) === 1,
   'flexbox.css no longer sets box-sizing:border-box globally, so .modal height:100% '
 . 'plus the safe-area padding now overflows the screen');

printf("  preload generated from realm_con_names(): %s; sticky nav: %s\n",
	$genPreload ? 'yes' : 'no',
	preg_match('/\.rl-nav\s*\{[^}]*position:\s*sticky/', $src) ? 'yes' : 'no');
/* The panels still need the bottom inset -- not to clear a bar any more, but
   so their last row is not under the home indicator. */
ok(substr_count($src, 'safe-area-inset-bottom') >= 1,
   'the panels lost the bottom inset, so their last row sits under the iOS home '
 . 'indicator');

/* ---------- 8b. swipe between sections on a phone ------------------------ */
/*
 * swipe-nav.js CLICKS THE NEXT NAV LINK rather than calling toggleSections()
 * itself. That is the whole design: realms swaps panels, missions jumps to a
 * hash, and neither page grew a second idea of what a section change is. A
 * swipe implementation that reached for toggleSections directly would work
 * on realms and be dead code on missions, and would drift the first time a
 * link learns to do anything else.
 */
/* ---------- 8c. the map is a real destination on a phone ------------------
 *
 * map.css opened with `#map { display: none !important }` below 768px, and
 * that was correct at the time: packFactions() sized itself to the VIEWPORT,
 * so at 390px it could not fit two faction blocks side by side and the map
 * came out 542 x 4652 -- a twelve-screen ribbon that overflowed sideways as
 * well (measured, 52 realms across 10 factions). It composes at a fixed
 * design width now and the CSS scales it: 330 x 601 at the same phone.
 *
 * THE min-width:0 IS LOAD-BEARING. #map is a .row (display:flex) and
 * #container is a flex item, so both default to min-width:auto and refuse to
 * shrink below the SVG's intrinsic width. Without it the other three rules
 * measure 1132px inside a 390px page -- they do literally nothing.
 */
/* ---------- 8d. every class the Manage modals render has a rule -----------
 *
 * I DELETED SIXTEEN RULES BY ACCIDENT and shipped it. Cutting the
 * #quick-menu blocks out of realms.php's sheet took the whole soldier-card
 * run with them -- they sat next to each other. Nothing threw, no harness
 * moved, and the PAGE looked perfect, because every one of those classes
 * only renders INSIDE a Manage modal. It surfaced as "managing locations
 * has blown out nft images, unusable on mobile": .soldier-nft-img had lost
 * width:64px, so a 1000px NFT rendered at 1000px, and .soldiers-grid had
 * lost display:grid, so the cards stopped being a grid and stacked one per
 * screen. The @media(max-width:500px) rule setting that grid to three
 * columns SURVIVED the cut and was overriding a grid that no longer
 * existed, which is why nothing looked obviously missing in the source.
 *
 * So: every realms-only class those endpoints emit must have a rule here.
 * This is the check that would have caught it.
 */
echo "\nthe manage modals have their styles\n";
$styleBlocks = array();
preg_match_all('/<style[^>]*>(.*?)<\/style>/s', $src, $sb);
$sheet = implode("\n", $sb[1]);
ok(count($sb[1]) >= 2, 'realms.php has fewer <style> blocks than expected; the '
 . 'audit below would be looking at the wrong one');
$emitted = array();
foreach (array_merge(glob(__DIR__ . '/ajax/get-*.php'), array(__DIR__ . '/realms.php')) as $f) {
	preg_match_all('/class=["\']([^"\']+)["\']/', file_get_contents($f), $cm);
	foreach ($cm[1] as $attr) {
		foreach (preg_split('/\s+/', $attr) as $c) {
			/* Only the families realms.php owns. .button, .icon and friends
			   come from flexbox.css and are not this page's to define. */
			if (preg_match('/^(soldier|soldiers|coffin|gear|tower)-/', $c)
			 || in_array($c, array('soldiers-grid', 'soldiers-table'), true)) {
				$emitted[$c] = true;
			}
		}
	}
}
ok(count($emitted) > 10, 'the class scan found almost nothing, so it is not '
 . 'actually scanning the modal endpoints any more');
/* A rule in EITHER sheet counts: .soldier-discharge-btn is a red variant of
   the platform's own .small-button and lives in flexbox.css, not here.
   .tower-pick has no rule anywhere by design -- it is the selector jQuery
   uses to find the cards. Named explicitly rather than excused by an "is it
   used in JS" test, so that deleting a real rule cannot slip through the
   same door. */
$flexAll  = file_get_contents(__DIR__ . '/dist/flexbox.css');
/* THE SQUARING BLOCK IS NOT A STYLE for this purpose. It lists most of these
   classes by name to zero their corners, so a class whose ONLY remaining
   mention is in there would read as styled while having lost everything that
   positions it -- .soldiers-stat did exactly that and passed. Drop any rule
   whose whole body is a border-radius before auditing. */
$radiusOnly = '/[^{}]+\{\s*border-radius:[^;}]+;?\s*\}/';
$sheet   = preg_replace($radiusOnly, '', $sheet);
$flexAll = preg_replace($radiusOnly, '', $flexAll);
$jsOnly   = array('tower-pick' => true);
$unstyled = array();
foreach (array_keys($emitted) as $c) {
	if (isset($jsOnly[$c])) continue;
	$sel = '/\.' . preg_quote($c, '/') . '[\s.,{:]/';
	if (!preg_match($sel, $sheet) && !preg_match($sel, $flexAll)) $unstyled[] = $c;
}
sort($unstyled);
printf("  modal classes rendered: %d; unstyled: %s\n",
	count($emitted), $unstyled ? implode(', ', $unstyled) : 'none');
ok(empty($unstyled),
   'these classes are rendered by a Manage modal and have no rule in '
 . 'realms.php: ' . implode(', ', $unstyled) . ' -- a modal is the one place '
 . 'on this page where losing a rule is invisible until someone opens it');
/* The two that actually caused the report, named so a future cut cannot
   quietly take them again. */
ok(preg_match('/\.soldiers-grid\s*\{[^}]*display:\s*grid/', $sheet) === 1,
   '.soldiers-grid lost display:grid -- the soldier cards stack one per row '
 . 'and the modal becomes endless on a phone');
ok(preg_match('/\.soldier-nft-img\s*\{[^}]*width:\s*64px/', $sheet) === 1,
   '.soldier-nft-img lost its width -- NFT art renders at its natural size, '
 . 'which is what "blown out nft images" was');

echo "\nthe map on a phone\n";
$mapJs  = file_get_contents(__DIR__ . '/map.js');
$mapCss = file_get_contents(__DIR__ . '/dist/map.css');
/* NOT asserting whether the darkworld backdrop is on -- that is a
   preference and the comment says how to flip it. What must hold either
   way is that #container-wrapper paints a ground at all: without one the
   page's own wallpaper shows through the map, which is a bug rather than
   a taste. */
ok(preg_match('/#container-wrapper\s*\{[^}]*background-color:\s*#[0-9a-f]{3,8}/i', $mapCss) === 1,
   '#container-wrapper has no background-color, so the map renders over the page wallpaper');
ok(strpos($mapCss, '#map { display: none !important; }') === false,
   'map.css hides #map on a phone again, so the Map tab leads to an empty panel');
preg_match('/@media \(max-width: 768px\) \{(.*?)\n\}/s', $mapCss, $mq);
$mobileCss = isset($mq[1]) ? $mq[1] : '';
ok($mobileCss !== '', 'map.css has no <=768px block at all');
ok(preg_match('/min-width:\s*0/', $mobileCss) === 1,
   'the mobile map block does not free the flex chain with min-width:0 -- a '
 . 'flex item defaults to min-width:auto, so #container will not shrink below '
 . 'the SVG and every other rule in this block does nothing');
/*
 * THE BOX HAS TO SCALE WITH THE DRAWING. map.js gives #container an explicit
 * inline width and height -- it has always been sized TO the map rather than
 * BY it -- so scaling the SVG in CSS was never enough on its own: the picture
 * came down to 330 x 601 and its box stayed 1132 x 2062, leaving 1471px of
 * empty background under the map on a 390px phone. That is what was reported
 * as the backdrop running on for multiples of the map's length. One scale
 * factor, applied to both.
 */
ok(preg_match('/container\.style\.width\s*=\s*`\$\{fitW\}px`/', $mapJs) === 1
   && preg_match('/container\.style\.height\s*=\s*`\$\{fitH\}px`/', $mapJs) === 1,
   '#container is sized from the raw svgW/svgH again, so on a phone the box '
 . 'stays full size while the map inside it shrinks -- dead background for '
 . 'multiples of the map\'s height');
ok(preg_match('/svg\.setAttribute\(\x27width\x27,\s*fitW\)/', $mapJs) === 1,
   'the SVG is not being fitted, so the map overflows the phone sideways');
/*
 * AND THE BOX CONTAINS ITS OWN INK. svgW/svgH come from the packer -- the
 * union of the faction BLOCKS -- but the name pills are drawn at y-17,
 * above their territory and centred on its width, so they hang off the top
 * and (for a long name on a block at x=0) off the left. Measured on a real
 * map: 17 above, 25.3 left. map.css sets overflow:visible, so that was
 * never clipped, it just painted over whatever the layout had put there --
 * and once the section's top padding went, that was the sticky nav.
 *
 * Padding by a guess is the wrong shape: the left bleed depends on the
 * longest faction NAME and moves with the data. The viewBox is grown to
 * the measured getBBox() instead, which is why zero padding is correct.
 */
ok(preg_match('/setAttribute\(\x27viewBox\x27, `\$\{vx\} \$\{vy\} \$\{vw\} \$\{vh\}`\)/', $mapJs) === 1,
   'the viewBox is no longer grown to the drawing\'s real extent, so the '
 . 'faction name pills paint outside the box and land under the sticky nav');
/*
 * AND IT MUST NOT ASK THE LAYOUT. getBBox() returns all zeros for an
 * element inside a display:none subtree -- verified in Chrome -- and
 * renderMap() runs at page load, when #map is hidden. Measuring that way
 * silently reported nothing, the box came out with only the slack, and
 * the top row of labels stayed under the nav. The extents are tracked
 * from the same geometry the shapes are drawn from instead.
 */
ok(preg_match('/^\s*(?!\s*\*)[^\n]*svg\.getBBox\(\)/m', no_comments('<?php ' . $mapJs)) === 0,
   'map.js measures the drawing with getBBox() again -- it renders while '
 . '#map is display:none, where getBBox reports all zeros');
ok(preg_match('/const ink = \(x0, y0, x1, y1\)/', $mapJs) === 1,
   'the ink tracker is gone; nothing knows how far outside the packed '
 . 'blocks the map actually draws');
ok(substr_count($mapJs, 'ink(') >= 3,
   'something that draws outside the faction blocks is no longer being '
 . 'tracked -- the pills, the marker rings and the marker name labels all '
 . 'reach past them, and the widest of the three is a realm NAME');
ok(strpos($mapJs, 'measureTextWidth(realm.user_name') !== false,
   'the marker name labels are not measured, so a long username still '
 . 'hangs outside the box -- they are text-anchor:middle and reach further '
 . 'left than any ring');
ok(preg_match('/const k = Math\.min\(1, avail \/ vw\)/', $mapJs) === 1,
   'the phone fit is scaling from the packer box rather than the measured '
 . 'one, so the map will not match the space it is given');

ok(preg_match('/background-repeat:\s*no-repeat/', $mobileCss) === 1,
   'the map backdrop can tile again; with cover that only shows when the box '
 . 'is wrong, but it is the visible symptom and costs nothing to pin');
/*
 * AND THE POPUP HAS TO FOLLOW THE ZOOM. position:fixed measures against the
 * LAYOUT viewport, so a pinch-zoomed player tapping a marker got an overlay
 * laid out across the whole unzoomed page, mostly off-screen. There is no
 * reliable way to force a zoom-out on iOS, and doing so would throw away
 * their place on the map, so the overlay is pinned to visualViewport.
 */
/*
 * AND IT ZOOMS BACK OUT FIRST. Anchoring alone left the card opening over a
 * corner of a zoomed-in map, which reads as the page lurching. iOS has no
 * API for resetting zoom, so this is the meta-tag clamp: declare the page
 * unzoomable for a moment, which makes Safari clamp the scale, then put the
 * ORIGINAL tag straight back. The restore is the dangerous half -- leaving
 * user-scalable=0 behind disables pinch for the rest of the session on
 * every page sharing header.php's viewport, which is worse than the bug.
 */
ok(strpos($mapJs, 'function resetPageZoom()') !== false
   && preg_match('/resetPageZoom\(\);\s*\n\s*popupOverlay\.style\.display/', $mapJs) === 1,
   'the popup no longer zooms the page out before it opens');
ok(preg_match('/setTimeout\(\(\) => meta\.setAttribute\(\x27content\x27, original\)/', $mapJs) === 1,
   'the viewport meta is clamped and never restored -- that disables '
 . 'pinch-zoom for the rest of the session, on every page, which is a worse '
 . 'bug than the one being fixed');
ok(preg_match('/vv\.scale <= 1\.01/', $mapJs) === 1,
   'the zoom reset fires even when the page is not zoomed, so an ordinary tap '
 . 'rewrites the shared viewport meta for nothing');
ok(preg_match('/if \(\/maximum-scale\/\.test\(original\)\) return false/', $mapJs) === 1,
   'nothing guards against re-entering while the restore is still pending -- '
 . 'a second tap would capture the CLAMPED tag as the original and make '
 . 'user-scalable=0 permanent');
/* The anchor stays as the fallback: the clamp is a trick, and Safari has
   changed its mind about it before. */
ok(strpos($mapJs, 'function anchorPopup()') !== false
   && preg_match('/popupOverlay\.style\.display = \x27flex\x27;\s*\n\s*anchorPopup\(\);/', $mapJs) === 1,
   'the realm popup is not anchored to the visual viewport when it opens, so '
 . 'it lands off-screen for anyone who has pinch-zoomed the map');
ok(preg_match('/visualViewport\.addEventListener\(\x27resize\x27/', $mapJs) === 1
   && preg_match('/visualViewport\.addEventListener\(\x27scroll\x27/', $mapJs) === 1,
   'the popup does not follow a zoom or pan that happens while it is open');
ok(strpos(no_comments('<?php ' . $mapJs), 'MOBILE_DESIGN_W') !== false
   && preg_match('/innerWidth\s*<=\s*MOBILE_BP\s*\?\s*MOBILE_DESIGN_W/', $mapJs) === 1,
   'packFactions() is packing to the phone\'s own width again, which turns the '
 . 'map into a single column -- 542 x 4652 on a 390px screen');
/* And the page has to stop treating the map as a passenger. */
ok(preg_match("/if \(rlWide\) \{ var hide = rlNavLink\('realm'\)/", $src) === 1,
   'realms.php still drops the Map link at phone width, so the map it can now '
 . 'render is unreachable');
ok(strpos(no_comments($src), "selection === 'realm'") === false,
   'the map is still stapled under the realm panel on a phone; it has its own '
 . 'tab now and would render twice');
/* The nudges every section used to need are gone with the headings. */
ok(preg_match("/getElementById\('(map|raids|realms|realm)'\)\.style\.top/", no_comments($src)) === 0,
   'a section is being nudged up by a negative top again -- those existed only '
 . 'to pull a panel over an <h2> that sat outside it, and no heading is '
 . 'outside a panel any more');
printf("  map composes at a design width and scales to the screen\n");

echo "\nswipe between sections\n";
$swipe = file_get_contents(__DIR__ . '/swipe-nav.js');
$swipeC = no_comments($swipe);
ok(strpos($swipeC, '.click()') !== false,
   'swipe-nav.js no longer clicks the nav link -- if it calls the page\'s own '
 . 'switcher instead it is a second copy of the navigation rule');
ok(strpos($swipeC, 'touchstart') !== false && strpos($swipeC, 'mousedown') === false,
   'swipe-nav.js binds something other than touch; this is meant to be invisible '
 . 'to a mouse');
ok(strpos($swipeC, 'overflowX') !== false,
   'swipe-nav.js no longer gives way to sideways scrollers -- it will steal the '
 . 'drag from the nav strip itself, from wide tables and from the map');
ok(strpos($swipeC, 'show-menu') !== false,
   'swipe-nav.js no longer stands down while the burger is open, and the burger '
 . 'is a full-screen affordance on every page here');
ok(strpos($swipeC, 'offsetParent') !== false,
   'swipe-nav.js counts hidden links, so a swipe on a phone will land on the '
 . 'section realms deliberately dropped from the nav at that width');
foreach (array('realms.php' => 'rl-nav', 'missions.php' => 'ms-nav') as $page => $navId) {
	$ps = file_get_contents(__DIR__ . '/' . $page);
	ok(strpos($ps, 'swipe-nav.js') !== false,
	   "$page does not load swipe-nav.js");
	ok(strpos(no_comments($ps), "SkullSwipe.init('$navId'") !== false,
	   "$page loads swipe-nav.js but never initialises it against #$navId");
	ok(strpos(no_comments($ps), 'blocked:') !== false,
	   "$page initialises the swipe with no blocked() guard, so a swipe over an "
	 . 'open dialog moves the page underneath it');
}

/* ---------- 9. raid rows are compact, with the card in a modal ------------ */
/*
 * Each raid card was a progress bar, a realm name, a date, a header with
 * theme art, two full-bleed columns with their own backgrounds and avatars,
 * a stack of pills and an action row -- 400px+ per raid, which is why both
 * sections had to be collapsible to be usable. The list is one line per
 * raid now and the card opens over the page.
 *
 * THE CARD IS NOT RE-RENDERED ANYWHERE. It sits hidden beside its row and
 * the modal clones it, so there is no second copy of a 250-line renderer to
 * keep in step -- the failure mode this file has caught three times already
 * with get-locations and get-realm.
 */
echo "\nraid rows\n";
$dbsrc = file_get_contents(__DIR__ . '/db.php');
$gr = no_comments('<?php ' . extract_fn_db($dbsrc, 'getRaids'));
ok($gr !== '', 'getRaids() not found in db.php');
ok(strpos($gr, "class='rr'") !== false, 'getRaids() no longer emits a compact row');
ok(strpos($gr, "class='rc-detail'") !== false && strpos($gr, 'hidden') !== false,
   'the rich card is not parked hidden beside its row, so the list is long again');
ok(strpos($gr, 'openRaidDetail(') !== false, 'the compact row does not open the detail');
foreach (array('showRaidViewAnimation(', 'showRaidResultAnimation(', 'retreatRaid(') as $fn) {
	ok(strpos($gr, $fn) !== false, "getRaids() lost $fn -- Replay or Retreat is gone");
}
/* Replay has to be on the ROW, not only inside the modal: the battle
   animation is the thing worth reaching in one tap. */
$rrBlock = substr($gr, strpos($gr, "\$_compact  ="));
ok(strpos($gr, "\$_rr_acts") !== false && strpos($rrBlock, "rr-acts") !== false,
   'the action buttons are not on the compact row');
foreach (array('openRaidDetail', 'closeRaidDetail', 'raid-detail-body', 'raid-detail-overlay')
         as $hook) {
	ok(strpos($src, $hook) !== false, "realms.php is missing $hook for the raid modal");
}
ok(strpos($src, "removeAttribute('id')") !== false,
   'the modal clone keeps its ids, so every getElementById in the page can land '
 . 'in the copy instead of the original');
/*
 * THE CAP HAS TO ACTUALLY CAP. getRaids() marks rows past the fifth with
 * the `hidden` attribute, which is enforced by a UA rule that ANY author
 * `display` beats -- and .rr sets display:flex. So every row rendered and
 * "Show all 10" removed a button that did nothing. Reported as exactly
 * that. It needs a rule that outranks .rr, and 'hidden' being silently
 * ignored is the same shape of bug as classList.contains() on a renamed
 * class: nothing throws.
 */
ok(preg_match('/\.rr\[hidden\]\s*\{[^}]*display:\s*none/', $src) === 1,
   'nothing overrides .rr { display:flex } for [hidden] rows, so getRaids()\'s '
 . 'cap renders every row anyway and the Show-all button does nothing');
ok(strpos(no_comments($gr), 'rr-more') !== false && strpos($src, 'rr-more') !== false,
   'the capped rows and the Show-all handler disagree about the .rr-more marker');
/*
 * THE WHOLE ROW IS THE HIT AREA. .rr-main is flex:1 1 240px, so on a
 * pending row -- pills, Replay AND Retreat beside it -- it was squeezed to
 * the left quadrant and the rest of the row did nothing. Completed rows
 * carry less, which is why it read as random rather than as a layout rule.
 */
ok(preg_match('/\.rr-main::after\s*\{[^}]*position:\s*absolute[^}]*inset:\s*0/', $src) === 1,
   'the raid row has no stretched hit area, so only the part .rr-main happens '
 . 'to be flexed to is clickable -- narrowest on pending rows, which carry the '
 . 'most beside it');
ok(preg_match('/\.rr-tags,\s*\.rr-acts\s*\{[^}]*z-index:\s*1/', $src) === 1,
   'the action buttons are not lifted above the row-wide hit area, so Replay '
 . 'and Retreat now open the modal instead of firing');
ok(preg_match('/\.rr:hover\s*\{[^}]*background/', $src) === 1,
   'the raid row does not highlight on hover, so nothing signals that it opens '
 . 'anything');
/* The history link was built for one player who has left. */
ok(strpos($gr, 'raids.php') === false && strpos($gr, 'rc-history-link') === false,
   'the raid history link is back under the completed lists; it points at the '
 . 'same renderer with the LIMIT lifted, which Show-all already covers');
/*
 * PENDING FIRST, BOTH DIRECTIONS, THEN COMPLETED. The order was grouped by
 * direction -- outgoing-pending, outgoing-completed, incoming-pending,
 * incoming-completed -- which buried the incoming raids you can still act
 * on underneath a history list. And the whole thing was written out twice:
 * ajax/get-raids.php had its own copy, the FOURTH panel on this page to be
 * duplicated after the locations panel, the realm panel and the Attack
 * header.
 */
$raidsPartial = __DIR__ . '/realms-raids.php';
ok(is_file($raidsPartial), 'realms-raids.php is gone; the raid lists and their '
 . 'order are back to being written out twice');
$rp = no_comments(file_get_contents($raidsPartial));
preg_match_all('/\\$rr_(out|in)_(pending|done)/', $rp, $om, PREG_SET_ORDER);
$order = array();
foreach ($om as $mm) { $k = $mm[1] . '_' . $mm[2]; if (!in_array($k, $order, true)) $order[] = $k; }
printf("  raid list order: %s\n", implode(' > ', $order));
$echoAt = strpos($rp, 'foreach');
preg_match_all('/\\$rr_(out|in)_(pending|done)/', substr($rp, $echoAt), $em, PREG_SET_ORDER);
$rendered = array();
foreach ($em as $mm) $rendered[] = $mm[1] . '_' . $mm[2];
ok($rendered === array('out_pending', 'in_pending', 'out_done', 'in_done'),
   'the raid lists are not rendered pending-first: got '
 . implode(' > ', $rendered));
foreach (array('realms.php' => $src, 'ajax/get-raids.php' => file_get_contents(__DIR__ . '/ajax/get-raids.php')) as $who => $body) {
	ok(strpos($body, 'realms-raids.php') !== false,
	   "$who does not include realms-raids.php -- it is writing its own copy of "
	 . 'the raid lists, which is how three other panels on this page shipped a '
	 . 'redesign nobody saw');
	ok(substr_count(no_comments($body), "class=\"content raids\"") === 0
	   && substr_count(no_comments($body), "class='content raids'") === 0,
	   "$who still emits its own .content.raids blocks");
}
/*
 * AND THE COMPLETED LISTS STAY WHERE THEY ARE. getRaids(..., 'completed')
 * is what RESOLVES finished raids -- endRaid() updates consumables inside
 * it -- so realms.php runs it near the top, before the locations panel
 * prices anything. Moving those calls into the partial would render the
 * panel above from pre-raid state.
 */
ok(preg_match('/\$outgoing_completed = getRaids\(\$conn, "outgoing", "completed"\);/', $src) === 1
   && strpos($src, '$rr_out_done = $outgoing_completed;') !== false,
   'realms.php no longer resolves completed raids before the locations panel '
 . 'renders, or no longer hands that markup to the partial -- the panel will '
 . 'price locations from pre-raid state');

/*
 * THE MAP STARTS UNDER THE NAV. It is full-bleed art with its own backdrop
 * and was inheriting .main's 20px and #container-wrapper's 20px on top of
 * the nav's 14px margin: 54px of navy nothing before the picture, measured,
 * on every width. Hidden until now by the -100px nudge on #map, which I
 * removed as a leftover -- for this section it was not a leftover, it was
 * masking this.
 */
ok(preg_match('/#map > \.main \{[^}]*padding-top:\s*0/', $src) === 1
   && preg_match('/#map #container-wrapper \{[^}]*padding-top:\s*0/', $src) === 1,
   'the map section is inheriting the page gutter again -- 54px of empty '
 . 'background before the map starts');
/*
 * AND THE EMPTY WRAPPERS COME DOWN WITH THEIR PANELS. #realm and #raids
 * are not top-level: each sits inside a .main, and .main carries 20px of
 * padding. Hiding the panel alone left the wrapper as 40px of empty
 * gutter, twice -- 80px stacked above whatever section you were looking
 * at, which is the rest of the gap that was reported before the map after
 * the .main/#container-wrapper padding was already removed.
 */
foreach (array('realm', 'raids') as $wrapped) {
	ok(preg_match('/data-wrap="' . $wrapped . '"/', $src) === 1,
	   "the .main wrapping #$wrapped is not marked data-wrap, so hiding the "
	 . 'panel leaves 40px of empty gutter behind it');
}
ok(preg_match('/function rlPanel\(sec, on\)\{[^}]*data-wrap/s', $src) === 1,
   'rlPanel() no longer hides the wrapper alongside the panel');
ok(strpos(no_comments($src), "sections.forEach(function(s){ rlPanel(s, false); });") !== false,
   'toggleSections() is writing style.display straight onto each section '
 . 'again, which bypasses rlPanel() and leaves every wrapper standing');
/*
 * AND EVERY SHOW GOES THROUGH IT TOO. Routing only the HIDE path through
 * rlPanel is what broke Raids and Realm: the wrapper came down with the
 * panel, then the show path wrote container.style.display = 'block'
 * directly, so the panel was made visible inside a wrapper that was still
 * display:none. The section rendered into nothing, at every width. One
 * half of a pair is worse than neither half.
 */
$ts = no_comments(substr($src, strpos($src, 'function toggleSections(')));
$ts = substr($ts, 0, strpos($ts, "\n\t}") + 3);
preg_match_all('/\.style\.display\s*=/', $ts, $direct);
printf("  toggleSections direct style.display writes: %d\n", count($direct[0]));
ok(count($direct[0]) === 0,
   'toggleSections() writes .style.display directly on a section again; it '
 . 'has to go through rlPanel() or the section\'s wrapper is left behind '
 . '-- hidden on a show, standing on a hide');

/* The headings were sized as CONTROLS -- flexbox.css gives them 1.6rem at
   weight 300, a pointer cursor and a hover fade, because they used to be
   the toggles that collapsed each list. They are labels now and should sit
   at the same size as this page's other panel headings. */
ok(preg_match('/\.rc-section-label \{[^}]*font-size:\s*1\.05rem/', $src) === 1,
   'the raid section headings are back to the 1.6rem they had when they were '
 . 'the collapse toggles, which shouts over every other heading on the page');
ok(preg_match('/\.rc-section-title:hover \{[^}]*opacity:\s*1/', $src) === 1,
   'the raid headings still fade on hover, which says clickable about '
 . 'something that no longer does anything');
printf("  compact row + hidden detail + modal: wired; cap enforced; row-wide hit area\n");

/* NO DISCLOSURE ARROW. The sections were collapsible because a raid was a
   400px card; a raid is a row now, and an arrow between the player and the
   list is the step this whole change existed to remove. */
ok(strpos($gr, 'toggleRaids') === false,
   'the raid sections collapse again -- that press is the thing the compact '
 . 'rows were meant to make unnecessary');
ok(strpos($gr, 'raid-arrow-icon') === false, 'the disclosure arrow is back on the raid sections');
ok(strpos($gr, "rc-section-count") !== false, 'the section heading lost its count');
ok(strpos($gr, "style='display:") === false && strpos($gr, 'style="display:\'.$display') === false,
   'the raid container is rendered with an inline display again, so it can load hidden');
/* A cap instead, so a long list still has a lid but the first few are
   visible without pressing anything. */
ok(strpos($gr, 'rr-more') !== false && strpos($gr, 'showAllRaidRows') !== false,
   'long raid lists have no cap -- the history page has no LIMIT at all');
ok(strpos($src, 'function showAllRaidRows') !== false,
   'realms.php has no showAllRaidRows(), so the Show all button does nothing');

/* ---------------------------------------------------------------------------
 * ARRIVING AT A SECTION.
 *
 * The nav links are #locations/#realms/#raids/#realm/#map, but only
 * #realm-image and #realm-name were honoured on load -- so an incoming link
 * to #raids opened Locations, and so did a refresh or a Back after clicking
 * a tab. DHC Fighters' trait-drop list pointed at the old standalone
 * raids.php instead, which renders the same lists with none of this page's
 * CSS: an unstyled wall of markup, reported from the installed PWA.
 * ------------------------------------------------------------------------- */
echo "\na section in the hash opens that section\n";
ok(strpos($src, "var rlSections = ['locations', 'realms', 'raids', 'realm', 'map'];") !== false,
   'the section whitelist is gone; a hash cannot open a section');
/* The comment between the branch and the call is two lines, not one -- the
   first version of this assumed one and failed against working code. Match
   across whatever is in between instead of counting lines. */
ok(preg_match('/\}else if\(rlSections\.indexOf\(rlHash\) !== -1\)\{[\s\S]{0,300}?rlNav\(rlHash\);/', $src) === 1,
   'an incoming section hash no longer opens that section on load');
/* Through rlNav(), the same path a tab click takes -- an arrival and a
   click must not end in different states. */
ok(strpos($src, 'rlNav(rlHash);') !== false,
   'the hash opens a panel by some other route than the one a click uses');
/* The hash is user input and rlPanel() takes it as a selector, so it has to
   be checked against the nav's own list rather than passed through. */
ok(strpos($src, 'rlPanel(rlHash') === false,
   'a raw hash is passed to rlPanel(); it must be whitelisted first');
/* Every section the nav offers must be in the whitelist, or that tab is
   linkable from the nav and not reachable by URL. */
preg_match_all('/data-sec="([a-z]+)"/', $src, $nm);
foreach (array_unique($nm[1]) as $sec) {
	ok(strpos($src, "'" . $sec . "'") !== false,
	   "the nav offers \"$sec\" but the hash whitelist does not list it");
}

echo "\nthe old standalone raids page sends people to the real one\n";
/* Comment-stripped: this file's own header explains what it used to do and
   names getRaids(), db.php and header.php while doing so. Checking the raw
   text reported the redirect as still rendering raids -- the sixth time a
   harness here has matched the prose instead of the code. */
$raids = preg_replace('!/\*.*?\*/!s', '', file_get_contents(__DIR__ . '/raids.php'));
ok(strpos($raids, "header('Location: realms.php#raids'") !== false,
   'raids.php no longer redirects; it renders the raid lists with none of this page CSS');
ok(strpos($raids, 'getRaids(') === false,
   'raids.php renders raids again instead of redirecting');
/* A redirect after output is not a redirect, and db.php runs with
   display_errors on. */
ok(strpos($raids, "include 'db.php'") === false && strpos($raids, "include 'header.php'") === false,
   'raids.php includes something that prints before the redirect header');
ok(strpos($raids, '302') !== false,
   'the redirect is permanent; 301 is cached forever and hard to undo if the page comes back');
$cfg = file_get_contents(__DIR__ . '/dhcfighters-config.php');
/* The plain page, not a section hash: someone arriving to go raiding wants
   the Realms page, and Locations is where a raid starts. */
ok(strpos($cfg, "'url' => 'realms.php',") !== false,
   'the DHC trait-drop list points somewhere other than the Realms page');
ok(strpos($cfg, "'url' => 'raids.php'") === false,
   'the DHC trait-drop list points at the redirect page again');

/* ---------- the map only shows realms that still fight -------------- *
 *
 * getFactionsRealmsMapData() echoes a CSV into a <script> and needs a
 * database, so these read the real query text, which is where the rule
 * actually lives.
 */
echo "\nthe map hides realms that have not fought\n";
$dbsrc = file_get_contents(__DIR__ . '/db.php');
/*
 * FROM realm_map_modes() THROUGH getFactionsRealmsMapData(), because the
 * recency rule now lives in the first and is consumed by the second.
 * Slicing from the consumer alone stopped containing the rule the moment
 * the five filters were factored out -- and the checks below went red
 * while the behaviour was unchanged, which is the slice being wrong
 * rather than the code.
 */
$mapfn = substr($dbsrc, strpos($dbsrc, 'function realm_map_modes('));
$mapEnd = strpos($mapfn, "\nfunction ", strpos($mapfn, 'function getFactionsRealmsMapData('));
if ($mapEnd !== false) $mapfn = substr($mapfn, 0, $mapEnd);

ok(strpos($dbsrc, "define('REALM_MAP_ACTIVE_DAYS'") !== false,
   'the activity window is not a named constant, so tuning the experiment means editing a query string');
/* Raided OR defended. Checking only offense_id would quietly hide every
   realm that plays defensively, which is the opposite of the intent. */
ok(strpos($mapfn, 'r.offense_id = realms.id') !== false, 'the map filter ignores realms that raided');
ok(strpos($mapfn, 'r.defense_id = realms.id') !== false,
   'the map filter ignores realms that DEFENDED, so a purely defensive realm disappears');
ok(preg_match('/created_date\s*>=\s*\(NOW\(\) - INTERVAL/', $mapfn) === 1,
   'the map filter is not bounded by a date, so it is not filtering on recency at all');
/* An empty map reads as broken rather than as quiet. */
/* Asserted on the fallback being RUN, not merely declared: $all_sql
   sitting there unused still satisfies a check for its name, which is
   how the first version of this passed with the fallback deleted. */
ok(strpos($mapfn, '$conn->query($all_sql)') !== false,
   'a month with no raids at all would render an empty map -- the unfiltered query is never run');
ok(preg_match('/\$fellback\s*=\s*true/', $mapfn) === 1,
   'the fallback never marks itself, so it cannot announce that it fired');
ok(strpos($mapfn, 'console.warn') !== false,
   'the fallback is silent, so a filter that emptied the map cannot be told from one that did nothing');
echo "\nbeing on the map is not only about raiding\n";
/*
 * ASKED FOR: "It shouldn't be based off just raiding. If they are
 * actively leveling up locations, that's a realm that needs to be
 * displayed on the map too... That's not good for the player who just
 * created a realm to not see themselves on the map."
 *
 * Raiding was the only signal, so a realm could be claimed, named,
 * themed and levelled daily and still be invisible until somebody
 * picked a fight with it.
 */
ok(strpos($mapfn, 'realms.created_date >= (NOW() - INTERVAL') !== false,
   'a brand new realm is still not on the map, which is the worst possible first week: you '
 . 'build the thing the map is a map OF and you are not on it');
ok(strpos($mapfn, 'rl.last_level_at >= (NOW() - INTERVAL') !== false,
   'levelling a location counts for nothing, so a realm being built every day stays hidden '
 . 'until it raids');
/* ONE WINDOW FOR ALL THREE. They answer one question -- has anything
   happened here lately -- and three numbers is three things to drift. */
/* ONE VARIABLE, SET FROM THE CONSTANT, used by all three. Checking for
   a literal number would be checking for text the source does not
   contain -- it builds the clauses from $d, which is the point. */
ok(preg_match('~\\$d = \\(int\\) REALM_MAP_ACTIVE_DAYS;~', $mapfn) === 1,
   'the window is not taken from REALM_MAP_ACTIVE_DAYS in one place');
ok(substr_count($mapfn, "\$d . ' DAY") === 3,
   'the three signals do not share one window variable, so tuning the map means finding '
 . 'every one of them separately');
/* AND "INACTIVE" IS THE EXACT COMPLEMENT. If it still means "has not
   raided", the two views overlap and a new realm appears in both. */
ok(strpos($mapfn, "'where' => 'realms.active = 1 AND NOT ' . \$alive") !== false,
   'the inactive view is not the complement of the active one, so a realm can be in both or '
 . 'in neither');

echo "\na missing column cannot empty the map\n";
/*
 * mysqli_report is off platform-wide: a query naming a column that is
 * not there returns FALSE, and the map's query returning false is an
 * EMPTY MAP -- which reads as the whole feature being broken rather
 * than as one clause being unavailable.
 */
ok(strpos($mapfn, 'realmLevelStampReady($conn)') !== false,
   'the levelling clause is added without checking the column exists, so a database that '
 . 'has not been altered yet renders an empty map');
require_once __DIR__ . '/harness-strip.php';   /* idempotent; also required further down */
$dbAll = harness_strip_comments($dbsrc);
ok(strpos($dbAll, 'function realmLevelStampReady($conn)') !== false,
   'nothing checks for the timestamp column');
ok(strpos($dbAll, 'static $ready = null;') !== false,
   'the column check is not cached, so every map draw runs SHOW COLUMNS');
/* THE STAMP IS ITS OWN STATEMENT. Folding it into the level UPDATE
   would mean a missing column takes the LEVEL with it -- the player
   pays and the upgrade does not happen. */
ok(strpos($dbAll, 'function stampRealmLocationLevel($conn, $realm_id, $location_id)') !== false,
   'there is no separate stamp, so the timestamp is riding in the UPDATE that sets the level');
ok(preg_match('~SET level = .\{0,120\}last_level_at~s', $dbAll) !== 1,
   'the timestamp is folded into the level UPDATE. A missing column then fails the whole '
 . 'statement and the player pays for an upgrade that never lands');
ok(substr_count($dbAll, 'stampRealmLocationLevel($conn, $realm_id, $location_id);') === 2,
   'only one of the two level writers stamps, so half the levelling on the platform is '
 . 'invisible to the map');

/* ---------- the five views of the board, for user 1 only ----------- */
echo "\nthe map filter is a key, never a fragment\n";
/*
 * ASKED FOR: a dropdown, visible only to the owner, for every realm ever
 * created / active / technically active / inactive / deactivated.
 *
 * THE SECURITY PROPERTY IS NOT THAT THE CONTROL IS HIDDEN. It is that
 * the MODE is thrown away for everybody else, so ?realms=all by hand
 * shows a stranger exactly what it shows them today. A control that is
 * merely not rendered is not a permission.
 */
ok(strpos($mapfn, 'function realm_map_modes(') !== false,
   'the five views are gone, or no longer share one definition with their labels');
foreach (array('active', 'technical', 'inactive', 'deactivated', 'all') as $m) {
	ok(preg_match("/'" . $m . "'\s*=>\s*array\('label'/", $mapfn) === 1,
	   'the "' . $m . '" view is missing from realm_map_modes()');
}
ok(strpos($mapfn, "if (!is_string(\$mode) || !isset(\$modes[\$mode])) \$mode = 'active';") !== false,
   'an unrecognised mode is not forced back to the default, so a query string decides what '
 . 'the map shows');
ok(preg_match('/\$modes\[\$mode\]\[.where.\]/', $mapfn) === 1,
   'the mode is not used as a KEY into a fixed list -- if caller text reaches the SQL at all, '
 . 'the query string is writing the query');
ok(strpos($mapfn, '$mode . ') === false || strpos($mapfn, "WHERE ' . \$mode") === false,
   'the mode is concatenated into the SQL somewhere');
/* THE FALLBACK IS FOR THE DEFAULT VIEW ONLY. Asking for the deactivated
   realms and being shown every active one is an answer to a different
   question, and the one person who can ask it is the one who would be
   misled by it. */
ok(strpos($mapfn, "if (\$mode === 'active' && (!\$result || \$result->num_rows === 0))") !== false,
   'the empty-map fallback still fires for a filtered view, so asking for deactivated realms '
 . 'and finding none quietly shows every active realm instead');

require_once __DIR__ . '/harness-strip.php';
/* COMMENTS STRIPPED: the page explains WHY it cannot call
   admin_require(), so the check below matches the explanation and
   fails on the correct file. Same trap as the news avatar check. */
/*
 * THE FILTER LIVES ON realms.php, NOT ON THE PUBLIC MAP.
 *
 * It was built on realms-map.php first, which was the wrong page: that
 * one exists to show a stranger the living board with no login and no
 * furniture. A tool for the owner belongs where the owner works, and
 * putting an admin control on a public page means maintaining it on a
 * surface strangers hit for no benefit to anybody.
 */
$realmsPage = harness_strip_comments(file_get_contents(__DIR__ . '/realms.php'));
ok(strpos($realmsPage, 'adminIsSuper()') !== false,
   'the realms page no longer tests who is asking, so the filter is open to every member');
ok(preg_match('/\$rm_admin\s*&&\s*isset\(\$_GET\[.realms.\]\)/', $realmsPage) === 1,
   'the mode is read from the query string without checking the reader is the owner first -- '
 . 'hiding the dropdown is not the same as refusing the parameter');
ok(preg_match('/getFactionsRealmsMapData\(\$conn, isset\(\$rm_mode\)/', $realmsPage) === 1,
   'the page builds a mode and then does not pass it, so the dropdown changes nothing');
ok(strpos($realmsPage, 'admin_require()') === false,
   'realms.php calls admin_require(), which answers 404 for every member on the page');
/*
 * AND CHANGING THE FILTER COMES BACK TO THE MAP.
 *
 * REPORTED: "Changing the filter reloads to a blank page. I have to
 * refresh. Navigate back to the map to see it." A GET form REPLACES the
 * query string and drops the fragment, so action="realms.php#map" never
 * delivered a #map and the page opened on Locations -- the map gone,
 * after an action whose only purpose was to change the map.
 */
ok(strpos($realmsPage, 'action="realms.php#map"') === false,
   'the filter form still points at a fragment that a GET submit throws away, so it reads '
 . 'as handled while the hash never arrives');
ok(preg_match('~\/\[\?&\]realms=\/\.test\(window\.location\.search~', $realmsPage) === 1,
   'nothing reopens the map when ?realms= is present, so every change of the filter lands '
 . 'the owner on a different section than the one they were using');
ok(strpos($realmsPage, "rlHash = 'map';") !== false,
   'the ?realms= check does not actually select the map section');
/*
 * AND THE SECTION IS NOT CLOSED A LINE AFTER IT IS OPENED.
 *
 * rlPanel('map'|'raids'|'realms', false) ran unconditionally AFTER the
 * branch that chooses a section, so arriving at any of those three
 * marked the tab and hid the panel behind it. That is what "reloads to
 * a blank page" actually was, and it had defeated the hash handling for
 * three of its five sections since those lines were written.
 */
ok(strpos($realmsPage, "rlPanel('map', false);\n\trlPanel('raids', false);") === false,
   'the three sections are hidden unconditionally again, so #map, #raids and #realms mark '
 . 'their tab and then close the panel behind it');
ok(preg_match("~\['map', 'raids', 'realms'\]\.forEach\(function \(s\) \{\s*if \(s !== rlHash\)~", $realmsPage) === 1,
   'the post-branch cleanup does not spare the section that was just chosen');

$rmPage = harness_strip_comments(file_get_contents(__DIR__ . '/realms-map.php'));
ok(strpos($rmPage, 'getFactionsRealmsMapData($conn);') !== false,
   'the public map no longer takes the default view, so a stranger sees something other than '
 . 'the living board');
ok(strpos($rmPage, '$_GET[\'realms\']') === false,
   'the public map reads a filter out of the query string again -- it has no dropdown, so '
 . 'that is a parameter nobody can see and nobody asked for');

/* DISPLAY ONLY, and that is the line not to cross: if this filter ever
   reaches the raid target list, hiding a realm also makes it unraidable
   -- a gameplay change wearing a cosmetic one's clothes. */
$raid_at = strpos($dbsrc, 'function getRealms($conn, $sort, $group)');
ok($raid_at !== false,
   'getRealms() is gone -- raid targeting may share the map query now, which would make hiding a realm '
 . 'also make it unraidable');
if ($raid_at !== false) {
	$raidfn = substr($dbsrc, $raid_at);
	$rcut   = strpos($raidfn, "\nfunction ");
	if ($rcut !== false) $raidfn = substr($raidfn, 0, $rcut);
	ok(strpos($raidfn, 'REALM_MAP_ACTIVE_DAYS') === false,
	   "the raid target list now applies the MAP's activity filter, so hiding a realm would stop it "
	 . 'being raidable -- that is a gameplay change, not a display one');
}

/* ---------------------------------------------------------------- *
 * A PLAYER WITH NO REALM CAN SEE THE PAGE
 * ---------------------------------------------------------------- */
echo "\n-- the loader comes down for somebody who has not made a realm yet --\n";
/*
 * THE BUG THIS EXISTS FOR, reported by the only person who could hit it.
 *
 * realms.php opens behind a full-screen #rl-loader, and the script that
 * lifts it lived inside if($realm_status) -- a block that runs to the END
 * OF THE FILE. A player who has no realm got a locked overlay with the rail
 * easing out around 90%, on every device, with a working Create Realm form
 * sitting underneath it. Which is to say: the page was unreachable for
 * exactly the people who go there to make one.
 *
 * The removal is deliberately still INSIDE that block for a player who has
 * a realm -- everything below it is one <script>, and a PHP warning printed
 * into any of it is a parse error that stops the lot, so a stuck loader is
 * the visible symptom. The else branch covers the player for whom that
 * block does not exist.
 */
$rsrc = file_get_contents(__DIR__ . '/realms.php');
ok(strpos($rsrc, "id=\"rl-loader\"") !== false,
   'the loader is gone, so these checks are describing a page that no longer exists');
/* ONE DEFINITION, so the two emissions cannot drift. */
ok(substr_count($rsrc, '$rl_loader_off = ') === 1,
   'the loader removal is defined more than once, so the two branches can disagree');
ok(substr_count($rsrc, 'echo $rl_loader_off;') === 2,
   'the loader removal is emitted ' . substr_count($rsrc, 'echo $rl_loader_off;')
 . ' times, not twice -- one branch of $realm_status is not covered');
/* AND THE NO-REALM BRANCH IS THE ONE THAT WAS MISSING. */
$noRealm = strpos($rsrc, 'if(!$realm_status){ ?>');
ok($noRealm !== false, 'there is no !$realm_status branch, so a player without one is stranded');
if ($noRealm !== false) {
	ok(strpos(substr($rsrc, $noRealm, 220), 'echo $rl_loader_off;') !== false,
	   'the !$realm_status branch does not lift the loader, which is the whole bug');
}
/* THE EMITTED JAVASCRIPT ACTUALLY RUNS. A string that does not parse would
   satisfy every check above and still strand the player. */
$at = strpos($rsrc, '$rl_loader_off = ');
$end = strpos($rsrc, '?>', $at);
$rl_loader_off = '';
if ($at !== false && $end !== false) @eval(substr($rsrc, $at, $end - $at));
ok($rl_loader_off !== '', 'the loader removal could not be read out of the page');
ok(strpos($rl_loader_off, "getElementById('rl-loader')") !== false,
   'the loader removal does not reach for the loader');
ok(strpos($rl_loader_off, "classList.add('gone')") !== false && strpos($rl_loader_off, 'remove()') !== false,
   'the loader removal neither fades nor removes it');
/* Balanced, which is the cheap proxy for "parses" without a JS engine. */
ok(substr_count($rl_loader_off, '{') === substr_count($rl_loader_off, '}')
   && substr_count($rl_loader_off, '(') === substr_count($rl_loader_off, ')'),
   'the emitted loader removal is unbalanced, so it is a syntax error and the overlay stays');
/* And there IS something to see once it lifts. */
ok(strpos((string) file_get_contents(__DIR__ . '/realms-onboarding.php'), 'ro-go') !== false,
   'there is no Create Realm form, so lifting the loader reveals an empty page');

/* ---------------------------------------------------------------- *
 * THE WORLD MAP
 * ---------------------------------------------------------------- */
echo "\nthe map is a world, and it is the same world next time\n";
/*
 * COMMENT-STRIPPED, AND THE FIRST VERSION OF THE VERY NEXT ASSERTION
 * PROVED WHY. It searched map.js for 'Math.random()' and failed on a file
 * that has none -- the only match was the comment explaining that it had
 * been removed. Fifth time in this repo a bare string search has matched
 * the prose about its own subject.
 */
require_once __DIR__ . '/harness-strip.php';
$MAPJS = harness_strip_comments((string) file_get_contents(__DIR__ . '/map.js'));
$RLM   = (string) file_get_contents(__DIR__ . '/realms.php');

/*
 * A FACTION'S COLOUR WAS Math.random() OUT OF A POOL, so every faction
 * repainted itself on every page load. Nothing can feel like a place if it
 * changes colour while you are looking away, and it was the cheapest fix
 * on the map by a distance.
 */
ok(strpos($MAPJS, 'Math.random()') === false,
   'the map still uses Math.random(), so something about it changes on every load');
ok(strpos($MAPJS, 'function stableColors(') !== false,
   'faction colours are not assigned stably any more');
ok(strpos($MAPJS, 'colors[f.name]') !== false,
   'buildFactionData() does not take its colour from the stable assignment');

/*
 * THE SHALLOWS ARE DRAWN, AND THE OLD HALO IS NOT.
 *
 * The water used to be a 9px stroke at 0.13 alpha outside the coastline.
 * A stroke is a constant width whatever the water is doing -- the same
 * 9px across a 12px strait as on open ocean -- so it read as an outline
 * round the land rather than as sea. The shore bands (mwShores) replace
 * it with contours of a distance field. Both halves are asserted: a
 * renderer that drew the bands AND kept the halo would put a hard rim
 * back on top of the gradient.
 */
ok(strpos($MAPJS, 'world.shores') !== false,
   'map.js never reads the shore bands, so the shallows are computed and thrown away');
ok(preg_match('/stroke-width\s*.{0,4}:\s*.9./', $MAPJS) !== 1,
   'the old 9px coast halo stroke is still being drawn under the shore bands');
ok(strpos($MAPJS, 'rgba(120,200,230,0.13)') === false,
   'the old halo colour is still in map.js');

/* THE GENERATOR LOADS BEFORE THE MAP, the same ordering map-kit.js needs
   and for the same reason -- map.js calls mwWorld() while rendering. */
$kitAt   = strpos($RLM, 'src="map-kit.js');
$worldAt = strpos($RLM, 'src="map-world.js');
$mapAt   = strpos($RLM, 'src="map.js');
ok($worldAt !== false, 'realms.php never loads map-world.js, so the map silently stays a grid');
ok($kitAt !== false && $worldAt > $kitAt && $mapAt > $worldAt,
   'map-world.js does not load between map-kit.js and map.js');

/*
 * AND IT FALLS BACK. This is the realms map on a live platform: an error
 * in new geometry must cost the coastline, not the page. worldLayout()
 * has to check the function exists, catch what it calls, and refuse a
 * result that leaves any faction without land.
 */
$wl = substr($MAPJS, strpos($MAPJS, 'function worldLayout('));
$wl = substr($wl, 0, strpos($wl, "\nfunction "));
ok(strpos($wl, "typeof mwWorld !== 'function'") !== false,
   'worldLayout() assumes map-world.js loaded; a failed script tag then takes the map down');
/* THE try HAS TO COME BEFORE THE CALL. Checking for 'catch' anywhere in
   the function passed with `try {` turned into a bare block -- the catch
   clause was still in the text (and the file no longer parsed, which
   nothing here was checking either; see the parse assertion below). */
$tryAt  = strpos($wl, 'try {');
$callAt = strpos($wl, 'world = mwWorld(');
ok($tryAt !== false && $callAt !== false && $tryAt < $callAt,
   'the world build is not inside a try, so a throw in new geometry loses the whole map');
ok(strpos($wl, 'catch') !== false, 'there is a try with no catch');
ok(strpos($wl, 'placedWithPoly.length !== fdata.length') !== false,
   'a faction that got no land is drawn anyway, which puts somebody on a map with no '
 . 'territory to click');
ok(strpos($MAPJS, 'world ? world.placedWithPoly : placed.map(') !== false,
   'the old packing is no longer the fallback, so there is nothing to fall back TO');

/*
 * THE MAP IS NO WIDER THAN THE HEADER.
 *
 * This shipped using window.innerWidth, which is not the page: content
 * lives inside `.container`, capped at 2000px and centred, so on a wide
 * screen the continent was drawn past the header on both sides. The old
 * packer got away with innerWidth because its width came from the blocks
 * it fitted; a continent fills whatever canvas it is given.
 */
ok(strpos($MAPJS, 'function composeWidth(') !== false,
   'the compose width is inlined again rather than being one function the resize path and '
 . 'the first render share');
$cw = substr($MAPJS, strpos($MAPJS, 'function composeWidth('));
$cw = substr($cw, 0, strpos($cw, "\nfunction "));
ok(strpos($cw, 'navbar') !== false,
   'the world is sized from something other than the header, so it can be wider than the page');
/* innerWidth is still legitimate as the MOBILE branch and as a last-resort
   fallback; what it must not be is the desktop answer. */
ok(preg_match('~return Math\.max\(900, window\.innerWidth~', $cw) !== 1,
   'the desktop width is window.innerWidth again, which is the viewport and not the page');
ok(strpos($cw, 'MOBILE_DESIGN_W') !== false,
   'the mobile composition width is gone, so a phone composes at its own narrow width and '
 . 'the packer degenerates into a single column');
/*
 * AND IT CANNOT RETURN ZERO. renderMap() runs while #map is display:none,
 * where a hidden subtree measures zero -- the same trap that made getBBox()
 * return nothing here. A zero canvas means no land, no regions, and
 * worldLayout() handing back null for good.
 */
ok(strpos($cw, 'Math.max(900,') !== false,
   'there is no floor on the composed width, so a hidden or unmeasurable probe yields a '
 . 'zero-width world and the map silently falls back forever');

/*
 * AND NO TALLER THAN THE WINDOW. A map you scroll is a map you navigate
 * instead of read, and the continent's shape is the first thing it says.
 * The old packer grew downwards without limit -- 52 realms came out
 * 2062px tall -- which was tolerable for a stack of blocks and is not for
 * a place.
 */
ok(strpos($MAPJS, 'function composeHeight(') !== false,
   'the composed height is inlined again rather than shared by the first render and the '
 . 'resize path');
$ch = substr($MAPJS, strpos($MAPJS, 'function composeHeight('));
$ch = substr($ch, 0, strpos($ch, "\nfunction "));
ok(strpos($ch, 'innerHeight') !== false,
   'the height does not come from the window, so the map can run off the bottom of it');
/* SUBTRACTED, not merely mentioned. Checking for 'navbar' passed with the
   measurement replaced by a constant zero, because the getElementById call
   still named it. */
ok(strpos($ch, 'navbar') !== false,
   'the height does not look at the header above the map');
ok(strpos($ch, 'vh - navH') !== false,
   'the header height is read and then not subtracted, so the map still runs past the '
 . 'bottom of the window by exactly the height of the nav');
/*
 * MOBILE IS NOT THE SAME SUM. map.css scales the SVG down to the column
 * (max-width:100% over a viewBox), so the DRAWN height is the composed
 * height times that scale -- composing to the raw viewport there gives a
 * map a third of a screen tall.
 */
ok(strpos($ch, 'MOBILE_GUTTER) / worldW') !== false,
   'the mobile height is not divided back through the CSS scale, so the map composes to the '
 . 'viewport and then shrinks to a third of it');
ok(strpos($ch, 'Math.max(360,') !== false,
   'there is no floor on the available height; a short window or an unmeasurable navbar '
 . 'yields a zero-height world and worldLayout() falls back for good');
/* And the world must actually BE composed at it, not at a fixed ratio. */
ok(strpos($MAPJS, 'const worldH = composeHeight(worldW);') !== false,
   'the world is built at a fixed aspect ratio again rather than at the window height');
ok(strpos($MAPJS, 'svgW = worldW; svgH = worldH;') !== false,
   'the svg is sized to something other than the composed canvas');

/*
 * THE SEA IS THE WHOLE SHEET, AND EVERY SHORELINE IS DRAWN.
 *
 * The first geography was a single radial coastline and looked like what
 * it was -- "the map now feels like an island". The land is a noise field
 * over the rectangle now, which means SEVERAL shorelines: masses, inland
 * seas, offshore islands. Drawing world.coast as one ring silently loses
 * all but one of them.
 *
 * Anchored on code rather than on colour literals or section comments:
 * this read is comment-stripped, and the first spelling of these broke on
 * a correct file twice -- once on a '// Layer 1' comment that stripping
 * had removed, once on an alpha value that changed with the rewrite.
 */
$seaAt  = strpos($MAPJS, "svgEl('rect', { x: 0, y: 0, width: svgW, height: svgH");
/* The alpha moved when the outline stopped being stroked -- matched on
   the call rather than on the value, so a future tweak to the wash does
   not fail a check about draw ORDER. */
$terrAt = strpos($MAPJS, 'hexToRgba(faction.color,');
/* A BARE STATEMENT. Checked as a plain strpos this passed with the whole
   append wrapped in `if (false)` -- the string was untouched. Sixth time
   this session that a check has survived its subject being disabled. */
ok(preg_match('~\n\s*svg\.appendChild\(svgEl\(\x27rect\x27, \{ x: 0, y: 0, width: svgW~', $MAPJS) === 1,
   'the sea no longer covers the sheet, or its append has been wrapped in a dead branch');
ok($terrAt !== false, 'the territory fill is gone');
ok($seaAt !== false && $terrAt !== false && $seaAt < $terrAt,
   'the sea is painted over the territories instead of under them');
ok(strpos($MAPJS, 'for (const ring of world.coast)') !== false,
   'only one shoreline is drawn; the terrain produces several and the rest vanish');
/* AND IT IS ACTUALLY REACHED. `if (false)` leaves every string in place,
   so a positional check alone passes over a coast that never draws. */
ok(strpos($MAPJS, 'if (world && world.coast && world.coast.length) {') !== false,
   'the coast is behind a condition that is not "there is a world with shorelines"');
/*
 * THE TERRITORY OUTLINE IS NOT STROKED, ONLY THE INLAND BORDER IS.
 *
 * Reported as "a white boundary line wrapping the terrain, garbled
 * between the factions": the whole outline was stroked, so every seaward
 * edge carried the shoreline, the dashed faction line AND a glow on one
 * path. The coast is the coast; the border stops when it reaches it.
 */
ok(strpos($MAPJS, 'for (const line of (borders || []))') !== false,
   'the inland borders are not drawn, so there is nothing between two factions that share '
 . 'a land edge');
$fillAt = strpos($MAPJS, 'hexToRgba(faction.color, 0.22)');
ok($fillAt !== false,
   'the territory fill is not carrying the faction any more; with only the inland border '
 . 'drawn, the wash is what says whose land it is');
/* The glow belonged to the old full outline and made a wandering border a
   smear. It must not come back on a line that follows terrain. */
$bAt = strpos($MAPJS, "'stroke-dasharray': '9,6'");
$bEnd = $bAt === false ? false : strpos($MAPJS, '}));', $bAt);
ok($bAt !== false, 'the border dashes are gone');
ok($bAt !== false && strpos(substr($MAPJS, $bAt, $bEnd - $bAt), 'url(#glow)') === false,
   'the border has a glow filter again, which on a line that follows a coastline reads as '
 . 'a smear rather than a boundary');

/* Every piece a faction holds, not just its body. */
ok(strpos($MAPJS, '(polys && polys.length ? polys : [poly])') !== false,
   'territories draw only their main body, so a faction\'s offshore islands are left '
 . 'uncoloured on a map whose best feature is that it has islands');



/*
 * THE SHIPPED JAVASCRIPT PARSES.
 *
 * There is no build step: map.js, map-kit.js and map-world.js go to the
 * browser exactly as written, and a syntax error in any of them is a blank
 * map with a console message nobody is looking at. Nothing checked this
 * until a mutation produced an unparseable map.js and every assertion here
 * still passed.
 */
foreach (array('map.js', 'map-kit.js', 'map-world.js') as $js) {
	$o = array(); $c = 0;
	exec('node --check ' . escapeshellarg(__DIR__ . '/' . $js) . ' 2>&1', $o, $c);
	ok($c === 0, $js . ' does not parse: ' . implode(' ', array_slice($o, 0, 3)));
}

/* The geometry itself has its own harness -- reported here as one line,
   the same arrangement nft-dossier-harness.php uses for the panel. */
$out = array(); $rc = 0;
exec('node ' . escapeshellarg(__DIR__ . '/map-world-harness.js') . ' 2>&1', $out, $rc);
if ($rc !== 0) {
	echo "  --- map-world-harness.js ---\n";
	foreach ($out as $line) if (strpos($line, 'FAIL') !== false) echo "  $line\n";
}
ok($rc === 0, 'map-world-harness.js failed: the generated geography is wrong');

/*
 * THE NEWCOMER PREVIEW.
 *
 * Realms branches hard on checkRealm(): with a realm you get the map,
 * the raid lists and the locations panel; without one you get a single
 * panel asking you to name a realm and pick a faction. Everyone who can
 * change that panel has had a realm for years, so the first screen a new
 * player meets is the one screen nobody on this side of it ever sees.
 * ?preview=newcomer draws it for the owner.
 */
echo "\nthe newcomer preview shows the door without opening it\n";
require_once __DIR__ . '/lib/realm-preview.php';

/*
 * WHO IS ALLOWED TO SEE IT, RUN rather than read. A page that drew the
 * newcomer view for an actual player would be telling them their realm
 * is gone, so this is the half worth being certain of.
 */
$owner  = array('userData' => array('user_id' => 1));
$player = array('userData' => array('user_id' => 42));
ok(realm_preview_requested(array('preview' => 'newcomer'), $owner) === true,
   'the owner cannot open the newcomer preview');
ok(realm_preview_requested(array('preview' => 'newcomer'), $player) === false,
   'ANY logged-in player can force the newcomer view, which tells them their realm is gone');
ok(realm_preview_requested(array('preview' => 'newcomer'), array()) === false,
   'a request with no session opens the preview');
ok(realm_preview_requested(array(), $owner) === false,
   'the preview turns itself on without being asked for');
ok(realm_preview_requested(array('preview' => 'realm'), $owner) === false,
   'any value of ?preview= opens it, not just the one');
/*
 * AND THE COMPARISON IS STRICT.
 *
 * ?preview[]=newcomer arrives as an array and ?preview=1 as a string,
 * and the one that actually gets through a loose compare is a BOOLEAN:
 * `true != 'newcomer'` is false in PHP, because the string casts to
 * true, so `!=` would wave it straight past. Query values are strings
 * in practice, but the whole point of this function is that it is the
 * gate, and a gate is not the place to rely on the shape of its input.
 */
ok(realm_preview_requested(array('preview' => array('newcomer')), $owner) === false,
   'an array ?preview[] gets through the gate');
ok(realm_preview_requested(array('preview' => true), $owner) === false,
   'a boolean true gets through the gate -- a loose compare against a non-empty string '
 . 'accepts it, which is the hole strict typing is here to close');
ok(realm_preview_requested(array('preview' => 1), $owner) === false,
   'the number 1 gets through the gate');

/*
 * AND IT RAISES NO WARNINGS ON ANY OF THEM.
 *
 * This file exists because a PHP warning printed into the middle of a
 * <script> block took out 1,500 lines of JavaScript and was invisible
 * from the page. A gate that returns the right answer while emitting a
 * notice is still a gate that breaks the page it guards, so the answers
 * above are re-run with warnings turned into failures.
 */
$pv_warn = array();
set_error_handler(function ($no, $str) use (&$pv_warn) { $pv_warn[] = $str; return true; });
/* CAUGHT, not allowed to kill the run. Dropping the session-shape check
   turns array('userData' => 'nope') into a FATAL TypeError in PHP 8, and
   a harness that dies here reports nothing about any of the checks that
   come after it -- the failure is real but the suite goes quiet, which
   is the worst way for a test file to tell you something. */
foreach (array(
	array(array('preview' => 'newcomer'), $owner),
	array(array('preview' => 'newcomer'), array()),
	array(array('preview' => array('x')), $owner),
	array(array(), array('userData' => array())),
	array(array('preview' => 'newcomer'), array('userData' => 'nope')),
	array(array('preview' => 'newcomer'), 'not-an-array'),
) as $case) {
	try { realm_preview_requested($case[0], $case[1]); }
	catch (Throwable $e) { $pv_warn[] = 'threw ' . get_class($e) . ': ' . $e->getMessage(); }
}
restore_error_handler();
ok(empty($pv_warn),
   'the preview gate raises ' . count($pv_warn) . ' PHP notice(s) on odd input ('
 . implode('; ', array_slice($pv_warn, 0, 2)) . ') -- which prints in front of the page');
ok(realm_preview_requested(array('preview' => 'newcomer'),
       array('userData' => array('user_id' => '1'))) === true,
   'a session id that arrived as a string is not recognised as the owner');

/*
 * AND THE PREVIEW MUST NOT BE ABLE TO WRITE.
 *
 * This is the trap in the whole feature. The realm-creation handler is
 * guarded by `if(!$realm_status)`, so a preview that simply forced that
 * false would let the owner submit Create Realm and hand himself a
 * SECOND realm. The drawn state and the real state are separate
 * variables for exactly that reason.
 */
ok(strpos($rsrc, '$realm_status_real = checkRealm($conn);') !== false,
   'realms.php no longer keeps the real realm state apart from the drawn one');
ok(strpos($rsrc, '$realm_status = $realm_preview ? false : $realm_status_real;') !== false,
   'the drawn state is not derived from the preview flag and the real state');
$createAt = strpos($rsrc, 'createRealm($conn, $_POST[');
ok($createAt !== false, 'the realm-creation call has moved; this check no longer guards it');
/*
 * CONTAINMENT, NOT PROXIMITY.
 *
 * This read a fixed 420 bytes behind the call and asked whether the guard
 * was in there. It is not a property of the code that those two sit within
 * 420 bytes of each other, and the day something was inserted between them
 * -- deriving the starting theme from the faction -- the check failed for a
 * change it has no opinion about. A harness that fails on distance teaches
 * people to widen the number.
 *
 * The real question is whether the call is INSIDE the guard's block, so the
 * braces are walked from the guard to find where it ends.
 */
$guardAt = strpos($rsrc, 'if(!$realm_status_real){');
$guardEnd = false;
if ($guardAt !== false) {
	$depth = 0;
	for ($i = strpos($rsrc, '{', $guardAt), $n = strlen($rsrc); $i < $n; $i++) {
		if ($rsrc[$i] === '{') $depth++;
		elseif ($rsrc[$i] === '}' && --$depth === 0) { $guardEnd = $i; break; }
	}
}
ok($guardAt !== false && $guardEnd !== false
   && $createAt > $guardAt && $createAt < $guardEnd,
   'createRealm() is guarded by the DRAWN state, so the newcomer preview can create a '
 . 'second realm for an owner who already has one');

/* AND THE BAR SAYS SO. The page is lying about whether you have a realm;
   a quiet note leaves the owner one refresh from thinking it vanished. */
ok(strpos($rsrc, 'if($realm_preview){') !== false,
   'the preview renders no banner, so it is indistinguishable from having lost your realm');
ok(strpos($rsrc, 'rl-preview') !== false && strpos($rsrc, '.rl-preview {') !== false,
   'the preview banner has no styles of its own');
ok(strpos($rsrc, 'href="realms.php"') !== false,
   'there is no way out of the preview except editing the URL');

/* AND IT IS REACHABLE. A tool nobody can find is a tool nobody uses. */
require_once __DIR__ . '/admin-lib.php';
$tabs = admin_tabs();
ok(isset($tabs['onboarding']), 'the Onboarding item is missing from the admin menu');
ok(isset($tabs['onboarding']) && $tabs['onboarding'][0] === 'realms.php?preview=newcomer',
   'the Onboarding menu item does not point at the newcomer preview');
/* header.php draws the dropdown straight from admin_tabs(), so the item
   is in the nav by construction -- but only if the nav still reads it. */
$hsrc = (string) file_get_contents(__DIR__ . '/header.php');
ok(strpos($hsrc, 'admin_tabs()') !== false,
   'the admin dropdown no longer reads admin_tabs(), so new tools stop appearing in it');

/*
 * THE ONBOARDING PAGE.
 *
 * What a newcomer meets before they have a realm. It used to be the
 * Create Realm form wedged into the narrow left column of the
 * logged-in layout with the right two thirds of the screen empty; it
 * is realms-onboarding.php now and gets the whole page.
 */
echo "\nthe onboarding page is a page, not a leftover column\n";
$osrc = (string) file_get_contents(__DIR__ . '/realms-onboarding.php');
$ocss = (string) file_get_contents(__DIR__ . '/dist/realms-onboarding.css');

ok($osrc !== '' && $ocss !== '', 'the onboarding partial or its stylesheet is missing');
ok(strpos($rsrc, "include __DIR__ . '/realms-onboarding.php';") !== false,
   'realms.php does not include the onboarding partial');
/* And the OLD form is gone, not merely bypassed: two onboarding forms
   in the tree is two places to change the faction list. */
ok(strpos($rsrc, 'Create Your Realm') === false && strpos($rsrc, '1K DIAMOND') === false,
   'the old inline Create Realm form is still in realms.php');

/*
 * NO <section>, AND THIS ONE IS NOT STYLE PEDANTRY.
 *
 * dist/flexbox.css carries `section { opacity: 0 }` platform-wide for
 * its reveal-on-scroll effect. A semantic <section> here renders a
 * completely invisible page -- which is what the first draft of this
 * partial did, caught only because it was previewed against the real
 * stylesheet. admin-lib.php already carries a note about losing an
 * afternoon to the same rule.
 */
/* STRIPPED FIRST. Both of the next two checks are about MARKUP, and
   both of them failed on their own explanatory comment the first time
   round -- the seventh occasion in this repo that a bare string search
   has matched the note about a thing instead of the thing. */
$omarkup = harness_strip_comments($osrc);
$omarkup = preg_replace('/<!--.*?-->/s', '', $omarkup);
ok(!preg_match('/<\s*section\b/i', $omarkup),
   'the onboarding partial uses <section>, which flexbox.css renders at opacity 0 -- '
 . 'the whole page disappears');
ok(preg_match('/section \{\s*opacity: 0/', (string) file_get_contents(__DIR__ . '/dist/flexbox.css')) === 1,
   'flexbox.css no longer hides <section>; this guard can go, but check before removing it');

/*
 * AND NOT class="dropdown" EITHER. flexbox.css pins that at
 * width:300px !important and height:30px against a 20px font, which
 * both breaks a full-width field and clips the option text in half.
 */
/* THE WORDMARK, SIZED. It is the same 750x450 file the old page showed
   at full column width, which is how the pre-realm page came to be
   400px of logo above two fields -- so the cap is asserted, not just
   written. width/height attributes are on the tag as well, or the
   headline jumps when it loads. */
ok(strpos($omarkup, 'images/realms-logo.png') !== false,
   'the hero has no Skulliance Realms wordmark');
ok(preg_match('/class="ro-logo"[^>]*width="750"[^>]*height="450"/', $omarkup) === 1,
   'the wordmark has no intrinsic width/height, so the headline shifts as it loads');
ok(preg_match('/\.ro-logo\s*\{[^}]*width:\s*min\(/', $ocss) === 1,
   'the wordmark is not capped, which is how this page had a 400px logo on it before');

ok(strpos($omarkup, 'class="dropdown"') === false,
   'the faction select uses class="dropdown", which clips its own text');

/*
 * THE STYLESHEET IS SCOPED, EVERY RULE.
 *
 * This loads on realms.php beside flexbox.css and map.css. One bare
 * `h1` or `input` rule in here would follow the player around the rest
 * of the platform, and the page it decorates is one they see once.
 */
$leaks = array();
foreach (preg_split('/\r?\n/', $ocss) as $line) {
	$line = trim($line);
	if ($line === '' || $line[0] === '*' || strpos($line, '/*') === 0) continue;
	if (substr($line, -1) !== '{') continue;
	if ($line[0] === '@' || $line === '}') continue;
	foreach (explode(',', rtrim($line, ' {')) as $sel) {
		$sel = trim($sel);
		if ($sel === '') continue;
		if (strpos($sel, '.ro') !== 0) $leaks[] = $sel;
	}
}
ok(empty($leaks), 'these onboarding rules are not scoped to .ro and will leak across the '
 . 'platform: ' . implode(', ', array_slice($leaks, 0, 4)));

/*
 * THE GRANT IS PROMISED FROM THE CODE THAT PAYS IT.
 *
 * createRealm() credits REALM_STARTER_EACH of every core project. The
 * old page typed its own list of seven currencies beside that loop,
 * which is a promise maintained in two places: add a core project and
 * the page under-sells, drop one and it lies.
 */
$dbsrc = (string) file_get_contents(__DIR__ . '/db.php');
ok(strpos($dbsrc, "define('REALM_STARTER_EACH'") !== false,
   'the founding grant is not a named constant');
ok(substr_count($dbsrc, 'REALM_STARTER_EACH') >= 3,
   'createRealm() does not credit REALM_STARTER_EACH, so the page and the payout can drift');
ok(!preg_match('/updateBalance\([^)]*,\s*1000\s*\)/', $dbsrc),
   'createRealm() still credits a bare 1000 rather than the named grant');
$lsrc = (string) file_get_contents(__DIR__ . '/realms-lib.php');
ok(strpos($lsrc, 'REALM_STARTER_EACH') !== false,
   'realm_starter_pack() does not read the same constant the payout uses');

/* THE SHOWCASE IS REAL PLAYERS, and bounded. */
ok(strpos($lsrc, 'function realm_showcase(') !== false, 'realm_showcase() is missing');
ok(preg_match('/\$limit\s*=\s*max\(1,\s*min\(\d+,\s*\(int\)\s*\$limit\)\)/', $lsrc) === 1
   && preg_match('/\$days\s*=\s*max\(1,\s*min\(\d+,\s*\(int\)\s*\$days\)\)/', $lsrc) === 1,
   'realm_showcase() does not clamp its LIMIT and day window to ints, and they go straight '
 . 'into the SQL');
ok(strpos($lsrc, "users.last_login >=") !== false,
   'the showcase does not filter on last_login, so it is not "active" players at all');

/*
 * AND THE PAGE GETS ITS STYLESHEET.
 *
 * header.php gated map.css on basename($_SERVER['REQUEST_URI']), which
 * is "realms.php?preview=newcomer" the moment anything is appended --
 * so the preview, and any realms.php link carrying a query string,
 * rendered with no map.css at all. Found by looking at the preview and
 * wondering why the form looked like 2009.
 */
ok(strpos($hsrc, "parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH)") !== false,
   'header.php matches the page on the raw REQUEST_URI again, so any query string drops '
 . 'the realms stylesheets');
ok(strpos($hsrc, 'dist/realms-onboarding.css') !== false,
   'the onboarding stylesheet is never linked');

/*
 * ===== THE MAP POPUP ON A PHONE ==========================================
 *
 * Reported from a phone: the panel is taller than the screen, nothing
 * scrolls, dragging it reloads the page, and the close button is off the
 * top of the frame with no way to reach it.
 *
 * Four symptoms, one omission: nothing had a max-height or an overflow,
 * so the content ran past the viewport -- and with no scrollable
 * ancestor under the finger the drag reached the document, where a
 * downward drag at scroll-top is pull-to-refresh.
 */
echo "\nthe map popup fits a phone, scrolls, and can be closed\n";
$mapCss2 = (string) file_get_contents(__DIR__ . '/dist/map.css');
ok($mapCss2 !== '', 'dist/map.css could not be read');

preg_match('~\.popup-overlay \{([^}]*)\}~s', $mapCss2, $m_ov);
$ov = count($m_ov) === 2 ? $m_ov[1] : '';
ok($ov !== '', 'the popup overlay rule could not be found');
/* THE OVERLAY IS THE SCROLLER. Without this there is nothing under the
   finger to scroll and the drag reaches the document. */
ok($ov !== '' && preg_match('~overflow-y:\s*auto~', $ov) === 1,
   'the popup overlay does not scroll, so a panel taller than the phone cannot be read');
/* AND IT DOES NOT CHAIN. A scroll that reaches this box's end must not
   continue into the document, which is what the browser turns into a
   refresh. */
ok($ov !== '' && preg_match('~overscroll-behavior:\s*contain~', $ov) === 1,
   'the overlay chains its overscroll to the page, so dragging the modal reloads it');
/*
 * align-items: center WAS THE OTHER HALF. A flex child taller than its
 * centring container overflows BOTH ways, and the top -- where the close
 * button lives -- is the half that cannot be scrolled back to.
 */
ok($ov !== '' && preg_match('~align-items:\s*center~', $ov) !== 1,
   'the overlay centres its child, so a tall panel overflows off the top where nothing can reach it');
ok($ov !== '' && preg_match('~align-items:\s*flex-start~', $ov) === 1,
   'the overlay does not top-align, so a tall panel has no reachable top');
/* Short panels must still be centred, which is what the auto margin does
   once the overlay stops centring them. */
preg_match('~\.popup-content \{([^}]*)\}~s', $mapCss2, $m_pc);
$pc = count($m_pc) === 2 ? $m_pc[1] : '';
ok($pc !== '' && preg_match('~margin:\s*auto~', $pc) === 1,
   'a popup shorter than the screen is no longer centred');

/*
 * THE CLOSE BUTTON IS THE ONE CONTROL THAT GETS SOMEBODY OUT, and it was
 * absolutely positioned 12px outside the panel's top corner -- so on a
 * panel taller than the screen it sat above the viewport entirely.
 */
/*
 * BRACE-MATCHED, AND EVERY 768px BLOCK, not the first one a lazy regex
 * stops at. There are two of them in this file, and `(.*?)\n\}` ends at
 * the first nested rule's closing brace rather than the block's -- so
 * the first version of these four checks read a couple of lines of the
 * WRONG block and reported correct CSS as missing.
 */
$ph = ''; $ph_at = 0;
while (($ph_at = strpos($mapCss2, '@media (max-width: 768px) {', $ph_at)) !== false) {
	$i = strpos($mapCss2, '{', $ph_at); $d = 0; $end = $i;
	for (; $end < strlen($mapCss2); $end++) {
		if ($mapCss2[$end] === '{') $d++;
		elseif ($mapCss2[$end] === '}') { $d--; if ($d === 0) break; }
	}
	$ph .= substr($mapCss2, $i + 1, $end - $i - 1) . "\n";
	$ph_at = $end + 1;
}
ok($ph !== '' && substr_count($mapCss2, '@media (max-width: 768px) {') >= 1,
   'there is no 768px block in map.css at all, so these checks are reading nothing');
ok($ph !== '' && strpos($ph, '.popup-close') !== false,
   'the phone block does not touch the close button, so it is still positioned off the panel');
ok($ph !== '' && preg_match('~\.popup-close \{[^}]*position:\s*fixed~s', $ph) === 1,
   'the close button is not fixed on a phone, so it scrolls out of the frame with the panel');
ok($ph !== '' && preg_match('~\.popup-close \{[^}]*env\(safe-area-inset-top~s', $ph) === 1,
   'the close button ignores the safe-area inset, so a notch can sit on top of it');
/* 44px is the size a finger is reliably given, and this is the control
   that matters most. */
ok($ph !== '' && preg_match('~\.popup-close \{[^}]*width:\s*(\d+)px~s', $ph, $m_w) === 1
   && (int) $m_w[1] >= 44,
   'the close button is under 44px on a phone, which is smaller than a fingertip');

/*
 * THE FOOTER ACTIONS SIT ON THE RIGHT, WHERE THE THUMB IS.
 *
 * Reported on the location modals: a lone Close in the bottom-LEFT corner
 * is the furthest point on the screen from a right-handed thumb, on dialogs
 * people close constantly. It was never a decision -- .raid-modal-footer is
 * flex with no justify-content, so it fell to flex-start. The footers that
 * carry a label or a count were already right-aligned, because that element
 * sets margin-right:auto and pushes the buttons over; only the ones holding
 * nothing but buttons sat left. Pinned because it is one property, in a
 * shared class, with no visible effect on the majority of footers that were
 * already behaving -- exactly the shape of thing that gets tidied away.
 */
$fx = (string) file_get_contents(__DIR__ . '/dist/flexbox.css');
ok(preg_match('~\.raid-modal-footer\s*\{[^}]*justify-content:\s*flex-end~s', $fx) === 1,
   'modal footer actions are not right-aligned, so a lone Close button sits in the '
 . 'far corner from a right-handed thumb');

echo "\nthe soldier pictures do not cost a phone its tab\n";
/*
 * REPORTED: tap Manage on the Barracks, touch nothing, and about three
 * seconds later an iPhone is back on whatever page it was on before --
 * a different page each time, because it is wherever that player came
 * from. Nothing on the platform navigates there and nothing calls
 * history.back(), which is what made it unreadable from the source.
 *
 * MEASURED ON THE LIVE PAGE instead. Every soldier card renders the
 * NFT at its full size -- 1000x941 -- inside a 64px box: 570KB over the
 * wire and 3.8MB of decoded bitmap EACH. Ten soldiers is 5.7MB
 * downloaded and 36MB of memory, arriving in one burst on top of a
 * realms page already carrying 153MB of decoded images. iOS answers
 * that by jettisoning the web view, and what comes back is the previous
 * history entry.
 *
 * So the attributes are the fix that needs no new infrastructure: a
 * declared box means no reflow, and lazy means the seven cards below
 * the fold are never decoded at all.
 */
$rl_src = (string) @file_get_contents(__DIR__ . '/realms.php');
$sol_files = array('ajax/get-barracks.php', 'ajax/get-armory.php', 'ajax/get-crypt.php',
                   'ajax/get-tower.php', 'ajax/get-portal-report.php', 'ajax/get-eligible-nfts.php');
foreach ($sol_files as $sf) {
	$src = (string) @file_get_contents(__DIR__ . '/' . $sf);
	ok($src !== '', $sf . ' could not be read');
	$shots = substr_count($src, '<img class="soldier-nft-img"');
	ok($shots > 0, $sf . ' renders no soldier pictures, so this check is watching the wrong file');
	ok(substr_count($src, 'loading="lazy"') >= $shots,
	   $sf . ' renders a soldier picture that loads eagerly -- ten of them at 1000px is 36MB of '
	 . 'decoded bitmap in one burst, which is what takes an iPhone off the page');
	ok(substr_count($src, 'width="64" height="64"') >= $shots,
	   $sf . ' renders a soldier picture with no declared box, so the browser decodes it at full '
	 . 'size before it knows the slot is 64px');
}

/*
 * AND THE ENLIST PICKER PAGES, because lazy loading cannot save that
 * one. At 64px a whole grid of candidates sits inside the browser's own
 * lookahead, so every picture in it loads however it is marked -- a
 * player with twenty-six of one collection was pulling ninety-nine
 * megabytes of art into a grid six rows tall. Reported, and fixed by
 * sending twelve at a time like the Barracks next door.
 */
$pick = (string) @file_get_contents(__DIR__ . '/ajax/get-eligible-nfts.php');
ok($pick !== '', 'the enlist picker could not be read');
ok(strpos($pick, '$per_page') !== false && strpos($pick, 'array_slice($nfts') !== false,
   'the enlist picker renders every eligible NFT at once again, which is the spike that was '
 . 'taking people off the page');
ok(strpos($pick, 'goEnlistPage(') !== false,
   'the picker pages but offers no way to turn the page, so everything past the first twelve '
 . 'is unreachable');
ok(strpos($rl_src, 'function goEnlistPage(') !== false,
   'nothing on the page implements goEnlistPage(), so every pager button is a dead onclick');
/*
 * AUTO FILL MUST NOT ASK FOR PICTURES. It reads two numbers per NFT and
 * never shows anything, but it used to do that by parsing the picker's
 * HTML -- and building those <img> tags starts every download, detached
 * or not. That is the whole eligible collection downloaded to read a
 * slot count.
 */
ok(strpos($pick, 'if (!empty($_GET[' . "'ids'" . ']))') !== false,
   'the picker has no ids-only reply, so Auto Fill is back to downloading every picture it '
 . 'owns in order to read a number off it');
ok(preg_match('~getJSON\(.ajax/get-eligible-nfts\.php., \{ids: 1\}~', $rl_src) === 1,
   'Auto Fill does not use the ids-only reply');
/* Comment-stripped: the note explaining this check names the very
   idiom it forbids, and the first version failed on its own prose. */
ok(strpos(harness_strip_comments($rl_src), '$(' . "'<div>'" . ').html(html)') === false,
   'Auto Fill still builds the picker markup in memory, which downloads every image in it');
/* One rule for the slot cost, or the ids reply and the card can drift. */
ok(substr_count($pick, "project_id'] > 7") === 1
   && preg_match('~\$is_partner\s*=\s*\(enlist_slot_cost~', $pick) === 1,
   'the partner slot cost is not read through one function, so the JSON Auto Fill reads and '
 . 'the card a player clicks can disagree about what an NFT costs');

echo "\n" . ($fail ? "FAILED: $fail check(s)\n" : "all realms page checks passed\n");
exit($fail ? 1 : 0);
