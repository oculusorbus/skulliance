<?php
/**
 * nav-trace-harness.php -- CLI only. No database, no HTTP.
 *
 * WHAT THIS IS FOR. Two players landed on pages they had not chosen
 * within an hour of each other and neither could say what they pressed.
 * There is no redirect to the page they reached anywhere in the platform,
 * so the only way to answer it is to have the browser write down what it
 * was about to do and then what it did.
 *
 * THE FAILURE MODE OF A RECORDER IS SILENCE, and silence is also what a
 * working platform looks like here -- nothing is written while links
 * work. So "no rows" can mean the bug stopped, the reporter broke, or the
 * endpoint is refusing every POST, and nothing on the screen tells those
 * apart. Everything below therefore RUNS the store rather than reading
 * its shape, and the browser half is checked for the two pieces that make
 * it work at all: the write on the way out, and the compare on the way in.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } }

require_once __DIR__ . '/lib/nav-trace-lib.php';
require_once __DIR__ . '/harness-strip.php';

/* Its own file for the run, so a real one on this machine is neither read
   nor destroyed. navtrace_file() is not injectable, so the real one is
   saved and put back. */
$real = navtrace_file();
$keep = is_readable($real) ? file_get_contents($real) : null;
navtrace_clear();

echo "nothing is recorded while links work\n";
ok(navtrace_read() === array(), 'a cleared store still reports rows');
ok(navtrace_count() === 0, 'a cleared store still counts rows');
ok(navtrace_add(array('kind' => 'mismatch', 'want' => 'dhcarena.php', 'got' => 'dhcarena.php')) === false,
   'a link that arrived where it pointed was recorded, which is every working click on the '
 . 'platform and would bury the ones that matter');
ok(navtrace_add(array('kind' => 'mismatch', 'want' => '', 'got' => 'dhcarena.php')) === false,
   'a mismatch with nothing on the other side of it was recorded, and it says nothing');
ok(navtrace_add(array('kind' => 'nonsense', 'want' => 'a.php', 'got' => 'b.php')) === false,
   'a kind nobody sends was accepted, so the admin screen can be handed rows it cannot label');
ok(navtrace_add(array('kind' => 'nolink', 'got' => '')) === false,
   'a row with no destination was recorded');
ok(navtrace_count() === 0, 'one of the refusals above wrote a row anyway');

echo "\nand both kinds are, when they happen\n";
ok(navtrace_add(array('kind' => 'mismatch', 'want' => 'dhcfighters.php', 'got' => 'dhcarena.php',
                      'from' => 'realms.php', 'label' => 'DHC Fighters', 'gap' => 1400,
                      'w' => 390, 'app' => 1, 'who' => 7, 'name' => 'pigman',
                      'ua' => 'Mozilla/5.0 (iPhone)')) === true,
   'the reported failure itself -- pressed Fighters, landed on the Arena -- was not recorded');
ok(navtrace_add(array('kind' => 'nolink', 'got' => 'dhcarena.php', 'from' => 'realms.php',
                      'who' => 8, 'name' => 'someone')) === true,
   'a page reached with nothing pressed was not recorded, and that is the half the source '
 . 'cannot explain');
$rows = navtrace_read();
ok(count($rows) === 2, 'the store holds ' . count($rows) . ' rows, not the 2 written');
ok($rows[0]['kind'] === 'nolink',
   'the newest row is not first, so the thing that just happened is at the bottom of a '
 . 'three-hundred-row list');
ok($rows[1]['want'] === 'dhcfighters.php' && $rows[1]['got'] === 'dhcarena.php',
   'the destination and the arrival did not survive the round trip');
ok($rows[1]['name'] === 'pigman' && (int) $rows[1]['who'] === 7,
   'the player did not survive the round trip, so a report cannot be matched to the person '
 . 'who made it');
ok((int) $rows[1]['gap'] === 1400 && (int) $rows[1]['w'] === 390 && (int) $rows[1]['app'] === 1,
   'the device details did not survive -- phone width and installed-app are what separate '
 . 'a mis-tap from a redirect');
ok(isset($rows[1]['at']) && (int) $rows[1]['at'] > 0, 'nothing is timestamped');

echo "\nthe browser's own back is the third kind\n";
/*
 * THE EVIDENCE THAT MOVED THIS. The page the player lands on is
 * DIFFERENT EVERY TIME -- the Arena once, Realm Guardians the next, the
 * Fighters page before that -- and all three are pages they had already
 * been on. Nothing on the platform picks a different destination each
 * time. History does, because it is wherever they came from.
 */
navtrace_clear();
ok(navtrace_add(array('kind' => 'wentback', 'got' => 'guardians.php', 'from' => 'realms.php',
                      'who' => 7, 'name' => 'pigman')) === true,
   'a back navigation is refused by the store, so the one explanation that fits a '
 . 'destination that changes every time cannot be recorded');
$back = navtrace_read();
ok(count($back) === 1 && $back[0]['kind'] === 'wentback', 'the back row did not survive');
$saysBack = navtrace_says($back[0]);
ok(stripos($saysBack, 'back') !== false && strpos($saysBack, 'realms.php') !== false
   && strpos($saysBack, 'guardians.php') !== false,
   'the sentence does not say which way it went, or between which two pages');
/* It must not read as an accusation of the platform: a back button is
   the ordinary explanation and the row has to offer it. */
ok(stripos($saysBack, 'swipe') !== false || stripos($saysBack, 'back button') !== false,
   'the row does not name what actually does this, so the founder cannot ask the player '
 . 'the one question that settles it');
ok(navtrace_add(array('kind' => 'wentback', 'got' => '')) === false,
   'a back row with no destination was recorded');
navtrace_clear();

echo "\nnothing a browser sends is trusted\n";
/* RUN, not matched. Every field here arrives from a device. */
ok(strpos(navtrace_clean('<script>alert(1)</script>'), '<') === false,
   'a tag came through the sanitiser intact');
ok(strpos(navtrace_clean("a\nb\rc"), "\n") === false,
   'a newline came through, and the store is one row per line -- that is a row that splits '
 . 'into two and a reader that cannot parse either');
ok(strpos(navtrace_clean('a"b\'c'), '"') === false, 'a quote came through the sanitiser');
ok(strlen(navtrace_clean(str_repeat('x', 500), 80)) === 80, 'a long field was not cut to length');
ok(navtrace_clean('dhcfighters.php#drops') === 'dhcfighters.php#drops',
   'a legitimate page name with a hash on it was mangled, so real rows read as corrupt');
navtrace_clear();
navtrace_add(array('kind' => 'mismatch', 'want' => "x\nkind=mismatch", 'got' => 'b.php'));
ok(navtrace_count() === 1,
   'a newline inside a field wrote a second line, so a browser can forge rows');

echo "\nthe file does not grow forever\n";
navtrace_clear();
for ($i = 0; $i < NAVTRACE_MAX + 25; $i++) {
	navtrace_add(array('kind' => 'nolink', 'got' => 'p' . $i . '.php', 'from' => 'realms.php'));
}
ok(navtrace_count() === NAVTRACE_MAX,
   'the store holds ' . navtrace_count() . ' rows with a cap of ' . NAVTRACE_MAX . ', so a '
 . 'player with a loop could fill the disk');
$after = navtrace_read(5);
ok($after[0]['got'] === 'p' . (NAVTRACE_MAX + 24) . '.php',
   'trimming dropped the NEWEST rows, which is the wrong end entirely');
ok(navtrace_clear() === true && navtrace_count() === 0, 'clearing leaves rows behind');
ok(navtrace_clear() === false, 'clearing an empty store reports that it removed something');
/* A torn line must not take the readout down with it. */
file_put_contents(navtrace_file(), "{not json\n" . json_encode(array('kind' => 'nolink', 'got' => 'a.php')) . "\n");
$mixed = navtrace_read();
ok(count($mixed) === 1, 'a half-written line is parsed as a row, or takes the whole list with it');

echo "\nwhat a row says, in words\n";
$says = navtrace_says(array('kind' => 'mismatch', 'want' => 'dhcfighters.php', 'got' => 'dhcarena.php', 'from' => 'realms.php'));
ok(strpos($says, 'dhcfighters.php') !== false && strpos($says, 'dhcarena.php') !== false,
   'the sentence does not name both pages, which is the entire content of the row');
ok(stripos($says, 'kind') === false && stripos($says, 'mismatch') === false,
   'the readout prints a field name at the founder instead of saying what happened');

echo "\nthe browser writes it down on the way out\n";
$hdr = harness_strip_comments((string) @file_get_contents(__DIR__ . '/header.php'));
ok($hdr !== '', 'header.php could not be read');
ok(strpos($hdr, "var NAV_WANT_KEY = 'sk-nav-want';") !== false,
   'the breadcrumb key is gone, or spelled twice -- the write and the read are in different '
 . 'scopes and a typo in either is a recorder that silently never reports');
ok(strpos($hdr, 'sessionStorage.setItem(NAV_WANT_KEY') !== false,
   'nothing records the link being followed, so the next page has nothing to compare against '
 . 'and only the no-link half of this ever fires');
/* INSIDE the click handler, after the destination is resolved: a write
   that happens anywhere else is a write that does not know the link. */
$clickAt = strpos($hdr, 'var dest = a.href;');
$writeAt = strpos($hdr, 'sessionStorage.setItem(NAV_WANT_KEY');
ok($clickAt !== false && $writeAt !== false && $writeAt > $clickAt && $writeAt - $clickAt < 700,
   'the breadcrumb is not written beside the navigation it describes');
ok(preg_match("~a\.pathname~", $hdr) === 1,
   'the breadcrumb stores the raw href rather than the resolved path, so every relative link '
 . 'compares unequal and every click reads as a misfire');

echo "\nand compares it on the way in\n";
ok(strpos($hdr, 'sessionStorage.getItem(NAV_WANT_KEY)') !== false,
   'nothing reads the breadcrumb back, so nothing is ever reported');
ok(strpos($hdr, 'sessionStorage.removeItem(NAV_WANT_KEY)') !== false,
   'the breadcrumb is never cleared, so one misfire is reported on every page after it');
ok(strpos($hdr, "navType !== 'navigate'") !== false,
   'reloads and the back button are reported as navigations, which is most of what a player '
 . 'does and would bury the real rows');
ok(strpos($hdr, "if (want.p === here) return;") !== false,
   'a link that arrived where it pointed is still reported');
ok(strpos($hdr, "'/staking/ajax/nav-trace.php'") !== false,
   'the report is never sent anywhere');
/* The POST is the only thing that leaves the device, so it has to carry
   the three fields the row cannot be built without. */
foreach (array('kind=', 'want=', 'got=', 'from=') as $field) {
	ok(strpos($hdr, "'" . $field) !== false || strpos($hdr, "&" . $field) !== false,
	   'the report leaves out ' . rtrim($field, '=') . ', which the admin screen prints');
}

/* AND THE PAGE BEING LEFT HAS TO WRITE IT DOWN, or nothing ever reports
   a back: a back navigation leaves no click behind it, so its ABSENCE on
   the way out is the whole signal. */
ok(strpos($hdr, "var NAV_LEFT_KEY = 'sk-nav-left';") !== false,
   'there is no key for the page being left, so a back navigation reports nothing');
ok(preg_match("~addEventListener\('pagehide'~", $hdr) === 1,
   'nothing runs as the page goes away -- and beforeunload is not a substitute, a phone '
 . 'may never fire it');
$hideAt = strpos($hdr, "addEventListener('pagehide'");
$guardAt = strpos($hdr, 'if (sessionStorage.getItem(NAV_WANT_KEY)) return;');
ok($hideAt !== false && $guardAt !== false && $guardAt > $hideAt && $guardAt - $hideAt < 400,
   'the pagehide handler records a departure even when a link WAS pressed, so every '
 . 'ordinary click would be reported as a back navigation');
ok(strpos($hdr, "navType === 'back_forward'") !== false,
   'a back navigation is still thrown away with the reloads, which is where this was '
 . 'hiding in the first version');
$bfAt  = strpos($hdr, "navType === 'back_forward'");
$dropAt = strpos($hdr, "if (navType && navType !== 'navigate') return;");
ok($bfAt !== false && $dropAt !== false && $bfAt < $dropAt,
   'the back_forward branch sits after the line that drops everything that is not a fresh '
 . 'navigation, so it can never be reached');
ok(strpos($hdr, "navSend('wentback'") !== false, 'the back navigation is never sent');

echo "\nthe endpoint cannot redirect and cannot be spammed\n";
$ep = harness_strip_comments((string) @file_get_contents(__DIR__ . '/ajax/nav-trace.php'));
ok($ep !== '', 'ajax/nav-trace.php could not be read');
ok(strpos($ep, 'skulliance.php') === false,
   'the endpoint includes the login gate. It is called from a page describing a navigation '
 . 'that went wrong, and a gate bouncing it would be another one');
ok(strpos($ep, "userData']['user_id']") !== false,
   'the endpoint writes to disk for anybody at all');
ok(preg_match('~if \(\$now - \$last < \d+\) \{[^\n]*exit;~', $ep) === 1,
   'the throttle is gone or no longer refuses anything, so one looping device can fill the '
 . 'store and push every real row out');
ok(strpos($ep, "\$_SESSION['nav_trace_at'] = \$now;") !== false,
   'the throttle never records when it last accepted one, so it refuses nothing');
ok(preg_match('~\$_SERVER\[.HTTP_USER_AGENT.\]~', $ep) === 1,
   'the user agent is taken from the browser body rather than the request header, where it '
 . 'cannot be faked as easily');
ok(strpos($ep, 'nav-trace-lib.php') !== false, 'the endpoint does not use the shared store');

echo "\nthe screen is registered and reachable\n";
require_once __DIR__ . '/admin-lib.php';
$tabs = admin_tabs();
ok(isset($tabs['navtrace']) && $tabs['navtrace'][0] === 'admin-nav-trace.php',
   'the readout is not in the admin nav, so it can only be reached by typing the URL');
ok(is_file(__DIR__ . '/admin-nav-trace.php'), 'the page the tab points at does not exist');
$adm = harness_strip_comments((string) @file_get_contents(__DIR__ . '/admin-nav-trace.php'));
ok(strpos($adm, 'admin_require()') !== false, 'the readout is not behind the admin check');
ok(strpos($adm, 'navtrace_read(') !== false, 'the readout never reads the store');
ok(strpos($adm, 'htmlspecialchars') !== false,
   'browser-supplied text is printed unescaped on an admin page');
ok(strpos($adm, 'nt_clear') !== false, 'there is no way to empty the list once it is answered');
ok(strpos($adm, 'adm-tablewrap') !== false,
   'the table has no scroll wrapper, and this gets read on a phone');

/* Put the machine's own file back exactly as it was. */
navtrace_clear();
if ($keep !== null) @file_put_contents($real, $keep);

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
