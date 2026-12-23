<?php
/**
 * nav-menu-harness.php -- CLI only. Static. No database.
 *
 * `.navbar span` COST THREE BUGS, and this file exists so it cannot cost
 * a fourth.
 *
 * It set `padding: 14px 20px; text-align: center` on EVERY span inside
 * the menu -- two selectors against one class, so it beat every component
 * that puts a span in there, silently, from a rule written for something
 * else. It cost:
 *
 *   the drop count   -- came out an ellipse, and made its row taller
 *                       than its neighbours;
 *   the category letter -- a 46x37 box around a 9px glyph, which pushed
 *                       the dropdown 40px wider than its content needs;
 *   the identity row -- 28px of invisible padding around the username,
 *                       turning a 52px row into 69px on a phone.
 *
 * Each was chased as a font or a layout problem first. The padding was
 * never needed: .nav-dropdown-trigger, the only span it was written for,
 * declares the same padding itself.
 *
 * The rest of this file pins the shape of the mobile menu, which is the
 * one surface players actually have to find things in.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } }

$css = (string) @file_get_contents(__DIR__ . '/dist/flexbox.css');
$hdr = (string) @file_get_contents(__DIR__ . '/header.php');
ok($css !== '' && $hdr !== '', 'the stylesheet or the header could not be read');

/**
 * The declarations of one rule, by exact selector.
 *
 * The leading \s* is not tidiness: the rules this file cares about live
 * inside the max-width media query and are tab-indented, so anchoring on
 * a bare newline found none of them and four checks failed against a
 * stylesheet that was correct.
 */
function nm_rule($css, $selector, $nth = 1) {
	/* $nth because the same selector legitimately appears twice: once for
	   the desktop bar and once inside the max-width block for the phone
	   menu. Reading only the first made the phone checks test the desktop
	   rule and fail against a correct stylesheet. */
	$pat = '~(?:^|\n)\s*' . preg_quote($selector, '~') . '\s*\{([^}]*)\}~';
	if (!preg_match_all($pat, $css, $m)) return null;
	$i = (int) $nth - 1;
	return isset($m[1][$i]) ? $m[1][$i] : null;
}

echo "the rule that ambushed every span is gone\n";
$span = nm_rule($css, '.navbar span');
ok($span !== null, '.navbar span could not be found, so nothing below checked anything');
ok($span !== null && strpos($span, 'padding') === false,
   '.navbar span sets padding again. It beats every single-class component inside the menu, '
 . 'and it has already cost the drop count, the category letter and the identity row');
ok($span !== null && strpos($span, 'text-align') === false,
   '.navbar span centres every span in the menu again, which is what put the category letter '
 . 'in the middle of a box it never asked for');
/* And the thing it was written for has to keep its own, or the whole bar
   collapses to the height of its text. */
$trig = nm_rule($css, '.nav-dropdown-trigger');
ok($trig !== null && preg_match('~padding:\s*14px\s+20px~', $trig) === 1,
   'the dropdown trigger has lost its own padding -- that is the rule the one above was '
 . 'written for, and without it the desktop bar is 18px tall');

echo "\nthe identity is one row, not a portrait\n";
/*
 * The avatar is only a way to the profile. As a sibling of the name it
 * took a row of its own above it, which on a phone is most of the space
 * before the first menu item.
 */
ok(preg_match('~<a class="nav-me"[^>]*>.{0,400}?<img class="rounded-full"~s', $hdr) === 1,
   'the avatar is not inside the profile link, so on a phone it is a picture on its own line '
 . 'above the name instead of a mark beside it');
ok(strpos($hdr, 'class="nav-me-name"') !== false,
   'the username is no longer its own element inside the link, so it cannot be laid out '
 . 'beside the picture');
$me = nm_rule($css, '.navbar a.nav-me', 2);   /* the one inside the phone block */
ok($me !== null && strpos($me, 'display: flex') !== false,
   'the identity row is not a flex row, so the picture and the name do not sit side by side');
ok($me !== null && strpos($me, 'text-align: left') !== false,
   'the identity row is still centred while every row under it is left aligned');
$meImg = nm_rule($css, '.navbar a.nav-me img', 2);
ok($meImg !== null && preg_match('~width:\s*28px~', $meImg) === 1,
   'the avatar in the menu is not sized down, so the row is as tall as the picture');
ok($meImg !== null && preg_match('~margin:\s*0~', $meImg) === 1,
   'the avatar keeps .navbar img\'s margin, which puts it off the line the rows start on');

/*
 * AND IT IS ONE ROW ON THE DESKTOP BAR TOO, which is where moving the
 * avatar inside the link broke next. The bar is crowded -- eleven links,
 * five dropdowns and the wallet button -- and a flex item shrinks below
 * its content by default, so the anchor was squeezed and the name
 * wrapped UNDER the avatar. Measured: the bar went from 68px, the height
 * of every other link, to 83.
 *
 * These live OUTSIDE the max-width block on purpose; the mobile rules
 * above are additions to them, not the only place they exist.
 */
$meBase = nm_rule($css, '.navbar a.nav-me');
ok($meBase !== null && strpos($meBase, 'flex-shrink: 0') !== false,
   'the identity link can shrink below its content again, so on a crowded bar the name wraps '
 . 'under the avatar and the whole navbar becomes two rows tall');
ok($meBase !== null && strpos($meBase, 'white-space: nowrap') !== false,
   'the identity link may wrap its text');
/*
 * AND THE GEOMETRY IT REPLACED. The picture and the name used to be two
 * items -- the img at .navbar img's 5px margin, the anchor at
 * .navbar a's 14px/20px padding. One anchor with the usual 14px wrapped
 * a 40px avatar and took the bar from 51px to 69. These two numbers are
 * what make the combined item measure the same as the pair did, checked
 * against the original arrangement rebuilt in the live page.
 */
ok($meBase !== null && strpos($meBase, 'padding: 5px 20px 5px 5px') !== false,
   'the identity link is back on the bar\'s standard 14px vertical padding, which wraps a '
 . '40px avatar and makes the whole navbar 18px taller than it has always been');
/*
 * AND THE NAME LINES UP WITH THE OTHER LINKS' TEXT. Centring it inside a
 * row made 40px tall by the picture put it at 16px where every
 * neighbour's text is at 14 -- two pixels, reported by eye before it was
 * measured. 9px here plus the anchor's 5px is the same 14.
 */
$meName = nm_rule($css, '.navbar a.nav-me .nav-me-name');
ok($meName !== null && strpos($meName, 'align-self: flex-start') !== false
   && strpos($meName, 'padding-top: 9px') !== false,
   'the username is centred on the avatar again instead of sitting on the same line as '
 . 'Launchpad and News -- two pixels low, which reads as wrong without looking measurable');
$meNamePhone = nm_rule($css, '.navbar a.nav-me .nav-me-name', 2);
ok($meNamePhone !== null && strpos($meNamePhone, 'align-self: center') !== false,
   'the phone menu inherits the bar\'s alignment, so the name hangs off the top of its own '
 . 'row -- there is nothing beside it there to line up with');

ok($meBase !== null && strpos($meBase, 'gap: 25px') !== false,
   'the space between the avatar and the name is not the 25px it was when they were two '
 . 'items with their own margin and padding');
ok(substr_count($css, '.navbar a.nav-me {') >= 2,
   'there is only one .navbar a.nav-me rule, so either the desktop bar or the phone menu is '
 . 'going without -- they need different sizes of the same row');

echo "\nthe wallet row sits under the name and reads like a row\n";
$btn = nm_rule($css, '#wallet-nav-btn');
ok($btn !== null, '#wallet-nav-btn could not be found');
/*
 * ORDER MATTERS AND IT IS NOT COSMETIC. order:-1 on its own put this at
 * the very top of the column -- above the identity, level with the close
 * X, which then sat on top of the words. The identity block has to be
 * ordered ahead of it.
 */
ok(preg_match('~\.navbar > a\.nav-me\s*\{[^}]*order:\s*-2~s', $css) === 1,
   'the identity block is not ordered above the wallet row, so the wallet row goes to the very '
 . 'top of the menu and collides with the close button');
ok(preg_match('~#wallet-nav-btn\s*\{[^}]*order:\s*-1~s', $css) === 1,
   'the wallet row is not lifted above the menu list, so it is back at the bottom under Logout '
 . 'where the URL bar sits on it');
ok(preg_match('~\.navbar \.wallet-nav-label\s*\{[^}]*padding:\s*0~s', $css) === 1,
   'the wallet label does not zero its padding. It is a span inside .navbar, which is exactly '
 . 'the trap at the top of this file');
ok(preg_match('~#wallet-nav-btn \.wallet-nav-icon\s*\{[^}]*margin:\s*0~s', $css) === 1,
   'the wallet icon keeps .navbar img\'s 5px margin, so it starts 5px right of where every '
 . 'other row\'s text does');
ok(strpos($hdr, 'class="wallet-nav-label"') !== false,
   'the wallet button has no label, so on a phone it is a bare 20px icon again');
ok(stripos($hdr, 'Connect or Refresh Wallet') !== false,
   'the label no longer says what the button does -- refreshing is why players are sent to it');

echo "\nand the menu is capped against the URL bar\n";
ok(preg_match('~max-height:\s*100dvh~', $css) === 1,
   'the mobile menu is measured against the large viewport again, so its last rows sit under '
 . 'the URL bar and cannot be reached');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
