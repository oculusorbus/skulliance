<?php
/**
 * wallet-tiles-harness.php -- Connect Wallet shows every supported wallet,
 * dims the ones that are not installed, and puts the usable ones first.
 *
 * WHAT WENT WRONG. Each chain step rendered only what it could detect, so a
 * holder with no extension for that chain reached a grid with nothing in it
 * and a line of text. On Cardano that line named four wallets; on Solana and
 * the EVM chains it gave mobile advice and named none. "The wallet interface
 * lists the wallets for each chain but it doesn't show the full list" -- the
 * list was never there to be cut off, there was simply nothing to install
 * because nothing said what would work.
 *
 * THREE PROPERTIES, AND NONE OF THEM IS VISIBLE FROM A PASSING PAGE:
 *
 *   1. ALL OF THEM SHOW. A tile that only exists once its extension is
 *      installed cannot tell anybody to install it. The failure is silent in
 *      exactly the case that matters -- a developer always has the wallets.
 *
 *   2. A DIM TILE CANNOT BE CLICKED. The handlers are still bound (the
 *      markup's own onclick, unchanged), so the ONLY thing between a dim
 *      tile and connectWallet() is pointer-events:none in the stylesheet.
 *      Lose that one declaration and every chain silently gains five
 *      buttons that throw.
 *
 *   3. INSTALLED SORTS FIRST. Eight Cardano tiles with one installed, in
 *      source order, buries the only pressable one in the middle.
 *
 * THE SORT AND THE CARDANO GRID ARE RUN, NOT GREPPED. Both are real DOM
 * order problems and a substring match cannot see order at all, so the
 * actual source of walletTile(), walletSortInstalled() and
 * populateWalletGrid() is extracted and executed against a DOM stub under
 * node. If node is missing those checks say so rather than pass.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } else echo "ok    $w\n"; }

require_once __DIR__ . '/harness-strip.php';

$hdr_raw = file_get_contents(__DIR__ . '/header.php');
$js_raw  = file_get_contents(__DIR__ . '/wallet.js');
/* Comment-stripped, because every needle below is also written in the
   comment next to the code it guards -- the mistake this repo has made
   five times. */
$hdr = harness_strip_comments($hdr_raw);
$js  = harness_strip_comments($js_raw);

/* Balanced-brace extraction, on stripped source so a brace inside a
   comment cannot throw off the depth count. */
function wt_fn($src, $needle) {
	$i = strpos($src, $needle);
	if ($i === false) return '';
	$j = strpos($src, '{', $i);
	if ($j === false) return '';
	$d = 0;
	for ($k = $j, $n = strlen($src); $k < $n; $k++) {
		if ($src[$k] === '{') $d++;
		elseif ($src[$k] === '}' && --$d === 0) return substr($src, $i, $k - $i + 1) . ";\n";
	}
	return '';
}

echo "-- 1. every supported wallet has a tile, and none of them starts hidden --\n";

/* The markup tiles, chain by chain. An inline display:none here is the old
   behaviour: walletTile() clears it, but only once its chain's detect loop
   runs, and the loop only runs on the step the user opened. */
$tiles = array(
	'solflare-btn' => 'wallet-solana-list',
	'phantom-btn'  => 'wallet-solana-list',
	'backpack-btn' => 'wallet-solana-list',
	'evm-btn'      => 'wallet-polygon-list',
	'crossmark-btn'=> 'wallet-xrpl-list',
	'gemwallet-btn'=> 'wallet-xrpl-list',
);
foreach ($tiles as $id => $list) {
	if (!preg_match('~<div class="([^"]*)" id="' . preg_quote($id, '~') . '"([^>]*)>~', $hdr, $m)) {
		ok(false, "#$id is not in the markup as a .wallet-panel tile");
		continue;
	}
	ok(strpos($m[1], 'is-off') !== false,
	   "#$id does not start dimmed, so it looks live before detection has run");
	ok(strpos($m[2], 'display:none') === false,
	   "#$id is still hidden inline -- it is invisible on any step whose detect loop "
	 . 'has not run, which is the whole bug');
}
/* Xaman and Ledger carry no is-off: Xaman is a phone app that works from
   any browser and Ledger is hardware, so neither is ever "not installed". */
ok(preg_match('~id="xaman-btn"~', $hdr) || strpos($hdr, "Xaman<small>") !== false,
   'the Xaman tile is gone from the XRPL step');

echo "\n-- 2. the dim tiles are unclickable, and only the stylesheet does that --\n";
ok(preg_match('~\.wallet-panel\.is-off\{[^}]*pointer-events:\s*none~', $hdr),
   'the .is-off rule has no pointer-events:none, so every dimmed tile across three '
 . 'chains is clickable and calls a connect for a wallet that is not there');
ok(preg_match('~\.wallet-panel\.is-off\{[^}]*opacity~', $hdr),
   '.is-off does not dim anything, so an unclickable tile looks exactly like a live one');
ok(strpos($hdr, "setAttribute('aria-disabled'") !== false,
   'nothing marks a dimmed tile disabled for a screen reader');

echo "\n-- 3. every chain's detect loop drives all of its tiles, every pass --\n";
foreach (array('XRPL_EXT', 'SOLANA_EXT') as $map) {
	ok(preg_match('~for \(var k in ' . $map . '\)[^;]*\n?[^;]*walletTile\(~', $hdr)
	   || preg_match('~' . $map . '\[k\]\.el, ~', $hdr),
	   "the $map loop no longer calls walletTile() for each entry, so a late-injecting "
	 . 'extension can never turn its own tile on');
}
ok(strpos($hdr, "walletTile('evm-btn'") !== false,
   'the EVM tile is not driven by walletTile(), so it keeps whatever state the markup had');
foreach (array('wallet-solana-list', 'wallet-xrpl-list') as $box) {
	ok(strpos($hdr, "walletSortInstalled('" . $box . "')") !== false,
	   "#$box is never sorted, so an installed wallet can sit below two that are not");
}
/* Not asserted for the EVM step: it is one tile, because every browser
   wallet answers on window.ethereum. Nothing to sort. */
ok(substr_count($hdr, 'id="evm-btn"') === 1,
   'the EVM step grew a second tile and now needs sorting like the others');

echo "\n-- 4. Cardano's grid is built from the supported list, not from detection --\n";
$grid = wt_fn($js, 'function populateWalletGrid');
ok($grid !== '', 'populateWalletGrid() could not be read out of wallet.js');
ok(strpos($grid, 'Object.keys(fallbackIcons)') !== false,
   'the Cardano grid iterates the DETECTED wallets again, so somebody with none of '
 . 'them is back to a line of text and no way to learn what to install');
ok(!preg_match('~wallets\.length === 0\)\s*\{\s*grid\.innerHTML~', $grid),
   'populateWalletGrid() returns early on an empty wallet list again, which renders '
 . 'no tiles at all');
ok(strpos($grid, "' is-off'") !== false,
   'the Cardano grid never dims a tile, so all eight look installed');

/* THE KEYS ARE NOT NAMES. Three of the eight are CIP-30 identifiers that
   nobody would recognise as a wallet -- typhoncip30, gerowallet, nufi --
   and capitalizeFirstLetter() is the one place that translates them. That
   mattered less when a tile only appeared for somebody who already had the
   wallet; it is a list of things to go and install now. The names
   themselves are checked in the node run below, on the real output. */
$icons = wt_fn($js, 'const fallbackIcons');
ok($icons !== '', 'fallbackIcons could not be read out of wallet.js');
preg_match_all("~'([a-z0-9]+)'\s*:~", $icons, $ki);
ok(count($ki[1]) >= 8, 'the supported Cardano list shrank to ' . count($ki[1]));
ok(strpos($js, 'const walletLabels') === false,
   'a second name table is back beside capitalizeFirstLetter(), and the two will '
 . 'disagree the first time a wallet is renamed');

echo "\n-- 5. driven for real: order and state after the actual functions run --\n";
$node = trim((string) @shell_exec('command -v node 2>/dev/null'));
if ($node === '') {
	ok(false, 'node is not on PATH, so the order checks below did not run at all');
} else {
	/* Named one by one, because `substr_count($src, 'function')` passed with
	   one of them missing -- the inner callbacks make the count meet any
	   threshold on their own. */
	/* The EVM discovery grid. Extracted by name for the same reason the
	   others are: a count of `function` is met by the inner callbacks. */
	function wt_var($src, $needle) {
		$i = strpos($src, $needle);
		if ($i === false) return '';
		$j = strpos($src, '];', $i);
		return $j === false ? '' : substr($src, $i, $j - $i + 2) . "\n";
	}
	$parts = array(
		'walletTile'            => wt_fn($hdr, 'window.walletTile = function'),
		'walletSortInstalled'   => wt_fn($hdr, 'window.walletSortInstalled = function'),
		'walletMark'            => wt_fn($hdr, 'function walletMark'),
		'capitalizeFirstLetter' => wt_fn($js, 'function capitalizeFirstLetter'),
		'fallbackIcons'         => $icons,
		'populateWalletGrid'    => $grid,
		'EVM_KNOWN'             => wt_var($hdr, 'var EVM_KNOWN = ['),
		'EVM_WALLETS'           => wt_var($hdr, 'var EVM_WALLETS = ['),
		/* An OBJECT, so wt_var() is the wrong tool -- it cuts at the next
		   `];` and swallowed half the file, which node then rejected as a
		   stray brace. Matched whole instead, so renaming it fails
		   extraction loudly rather than quietly testing a local. */
		'EVM_FOUND'             => strpos($hdr, 'var EVM_FOUND = {};') !== false
		                           ? "var EVM_FOUND = {};\n" : '',
		'evmDiscover'           => wt_fn($hdr, 'function evmDiscover'),
		'evmDiscovered'         => wt_fn($hdr, 'function evmDiscovered'),
		'evmProvider'           => wt_fn($hdr, 'function evmProvider'),
		'evmName'               => wt_fn($hdr, 'function evmName'),
		'evmSafeIcon'           => wt_fn($hdr, 'function evmSafeIcon'),
		'evmInitials'           => wt_fn($hdr, 'function evmInitials'),
		'evmVia'                => wt_fn($hdr, 'function evmVia'),
		'evmTile'               => wt_fn($hdr, 'function evmTile'),
		'evmRender'             => wt_fn($hdr, 'function evmRender'),
	);
	foreach ($parts as $name => $code) {
		ok($code !== '',
		   "$name could not be extracted, so the node checks below ran against a "
		 . 'different shape of the code than the page uses');
	}
	$src = implode('', $parts);

	$stub = file_get_contents(__DIR__ . '/wallet-tiles-dom.js');
	$f = tempnam(sys_get_temp_dir(), 'wt') . '.js';
	/* solEsc is the page's own escaper, used by the fallback tile's caption.
	   Stubbed rather than extracted: it is not what these checks are about,
	   and a missing one would fail the whole run for the wrong reason. */
	/* The page assigns these onto `window`, which on a real page IS the
	   global object, so evmRender() can call walletTile() unqualified.
	   Under node it is a plain object, so the binding is made by hand --
	   otherwise the whole EVM run dies on a ReferenceError that says
	   nothing about the code under test. */
	$drive = "\nvar walletTile = window.walletTile;\n"
	       . "function solEsc(s){ return String(s); }\n"
	       . "runChecks(populateWalletGrid, fallbackIcons);\n"
	       . "runEvmChecks({evmDiscover: evmDiscover, evmDiscovered: evmDiscovered,\n"
	       . "  evmRender: evmRender, evmName: evmName, evmVia: evmVia,\n"
	       . "  EVM_FOUND: EVM_FOUND, EVM_KNOWN: EVM_KNOWN});\n";
	file_put_contents($f, $stub . "\n(function(){\n" . $src . $drive . "})();\n");
	$out = (string) shell_exec('node ' . escapeshellarg($f) . ' 2>&1');
	@unlink($f);
	foreach (explode("\n", trim($out)) as $line) {
		if ($line === '') continue;
		if (strpos($line, 'ok ') === 0) echo 'ok    ' . substr($line, 3) . "\n";
		else ok(false, $line);
	}
	if (strpos($out, 'ok ') === false) {
		/* Printed only on the failure, because the message IS the output and
		   echoing it on a pass doubled every line of the run. */
		ok(false, "node produced no results:\n$out");
	}
}

echo "\n-- 5b. every chain tells a phone how to connect --\n";
/*
 * THERE ARE NO BROWSER EXTENSIONS ON A PHONE, so "install one of these" is
 * impossible advice there. Every chain's empty state has to name the route
 * that does work: opening the site inside a wallet app's own browser, where
 * the same injected API appears and the existing connect code runs
 * unchanged.
 *
 * Cardano was the one that never said it -- the largest chain, and the one
 * whose holders are least likely to ask.
 */
$mobile = array(
	'Cardano (wallet.js)'   => $js,
	'Solana (header.php)'   => $hdr,
	'EVM (header.php)'      => $hdr,
);
foreach ($mobile as $who => $body) {
	ok(stripos($body, 'no wallet extensions on mobile') !== false,
	   "$who never says that a phone has no extensions, so its empty state reads as "
	 . '"install something you cannot install"');
}
/* NAMED, not alluded to. "Open it in your wallet app" is useless to somebody
   who does not know which Cardano wallets have a browser in them -- and the
   check has to look inside the NOTE rather than the whole file, or the
   wallet names in fallbackIcons satisfy it on their own. */
$cnote = '';
if (preg_match('~No Cardano wallet detected.*?;~s', $js, $cm)) $cnote = $cm[0];
ok($cnote !== '', 'the Cardano empty-state note could not be found');
$named = 0;
foreach (array('Eternl', 'Vespr', 'Typhon', 'Lace') as $w)
	if (strpos($cnote, $w) !== false) $named++;
ok($named >= 2,
   'the Cardano note names ' . $named . ' wallets with a dApp browser. "Open it in the '
 . 'app" is not an instruction unless it says which app');
ok(stripos($js, 'skulliance.io/staking') !== false,
   'the Cardano note does not say WHAT to open in the wallet browser');

echo "\n-- 6. the modal can hold the longer lists --\n";
/*
 * THE LIST GREW AND THE BOX DID NOT. Eight Cardano tiles at two columns is
 * four rows of about 128px plus a header and the refresh bar -- taller than
 * a phone screen. #wallet-modal is centred with translate(-50%, -50%), so
 * overflowing sends the content off the TOP as well as the bottom and no
 * amount of scrolling the page reaches it. Reported before on the
 * collection modal; this change is what would have caused it here.
 */
$css = harness_strip_comments(file_get_contents(__DIR__ . '/dist/flexbox.css'));
if (!preg_match('~#wallet-modal \{(.*?)\}~s', $css, $m)) {
	ok(false, '#wallet-modal has no rule in flexbox.css');
} else {
	ok(strpos($m[1], 'max-height') !== false,
	   '#wallet-modal has no max-height, so the eight-tile Cardano list grows past the '
	 . 'top of a phone screen where nothing can scroll to it');
	ok(preg_match('~overflow-y:\s*auto~', $m[1]),
	   '#wallet-modal does not scroll, so whatever does not fit is simply unreachable');
	ok(strpos($m[1], 'dvh') !== false,
	   'the cap is in vh only -- that is the address-bar-hidden height, so the modal is '
	 . 'still too tall while the bar is showing');
}
if (preg_match('~\.wallet-modal-header \{(.*?)\}~s', $css, $m)) {
	ok(strpos($m[1], 'sticky') !== false,
	   'the modal header scrolls away with the list, taking the close button and the '
	 . 'back arrow with it');
	ok(preg_match('~background:\s*#~', $m[1]),
	   'the sticky header is transparent, so the wallet tiles scroll through it');
}

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
