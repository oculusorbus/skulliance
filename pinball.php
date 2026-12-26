<?php
/**
 * pinball.php -- CRYPT RAIDER.
 *
 * A prototype, and deliberately a self-contained one: no persistence,
 * no CARBON, no leaderboard. The whole budget goes on how the table
 * FEELS, because a pinball machine that does not feel right is not
 * rescued by anything bolted onto it afterwards.
 *
 * THE PAGE IS A SHELL. Physics and geometry live in pinball-engine.js,
 * rendering and input in pinball-game.js. Nothing about the table is
 * described twice.
 *
 * GAME LANDING PAGES SKIP THE PLATFORM CHROME on purpose -- see the
 * note in session-host-and-standalone-game-pages: a game wants the
 * screen, not a navbar. This one keeps header.php because it is still a
 * prototype being looked at from inside the platform, and swapping it
 * out later is one line.
 */
include_once 'db.php';

if (isset($_SESSION['userData'])) {
	$name = $_SESSION['userData']['username'] ?? $_SESSION['userData']['name'] ?? null;
	if ($name === null) unset($name);
	$pb_did    = $_SESSION['userData']['discord_id'] ?? null;
	$pb_avatar = $_SESSION['userData']['avatar'] ?? null;
	if ($name !== null && $pb_did && $pb_avatar) {
		$avatar_url = avatar_url($pb_did, $pb_avatar);
	}
}

$page_title_override = 'Crypt Raider pinball';
include 'header.php';
?>
<div class="row">
	<div class="main pb-wrap">

		<div class="pb-cab">
			<?php /* THE BACKGLASS. Score, ball, and the mode readout. On a
			         real cabinet this is a separate box above the glass;
			         here it is the strip above the playfield, which is the
			         only place it can go without stealing table height. */ ?>
			<div class="pb-glass">
				<div class="pb-title">CRYPT RAIDER</div>
				<div class="pb-stats">
					<div><b id="pb-score">0</b><span>SCORE</span></div>
					<div><b id="pb-ball">1</b><span>BALL</span></div>
					<div><b id="pb-mult">1x</b><span>BONUS</span></div>
				</div>
				<div class="pb-say" id="pb-say">PULL THE PLUNGER</div>
			</div>

			<div class="pb-field">
				<canvas id="pb-canvas"></canvas>
				<div class="pb-over" id="pb-over" hidden>
					<div class="pb-over-card">
						<h2 id="pb-over-t">GAME OVER</h2>
						<p class="pb-over-s"><b id="pb-final">0</b></p>
						<button type="button" id="pb-again">Play again</button>
					</div>
				</div>
			</div>

			<?php /* The plunger meter doubles as the skill-shot gauge, so the
			         one control a player has before the ball is live reads
			         as a decision rather than a formality. */ ?>
			<div class="pb-bottom">
				<div class="pb-plunge"><i id="pb-plunge"></i></div>
				<div class="pb-keys">
					<span><kbd>&larr;</kbd><kbd>Z</kbd> left</span>
					<span><kbd>&uarr;</kbd><kbd>Space</kbd> plunger</span>
					<span><kbd>&rarr;</kbd><kbd>/</kbd> right</span>
				</div>
			</div>
		</div>

	</div>
</div>

<style>
.pb-wrap { display:flex; justify-content:center; padding:10px 0 24px; }
.pb-cab { width:100%; max-width:430px; }

.pb-glass { background:linear-gradient(#111f2b,#0a141d); border:1px solid #23394a;
  border-radius:10px 10px 0 0; padding:9px 12px 10px; }
.pb-title { font:bold .76rem/1 'Courier New',monospace; letter-spacing:.34em;
  color:#00c8a0; text-align:center; margin-bottom:8px; }
.pb-stats { display:flex; justify-content:space-between; gap:8px; }
.pb-stats div { text-align:center; flex:1; }
.pb-stats b { display:block; font:bold 1.26rem/1 'Courier New',monospace; color:#e8eaed;
  letter-spacing:.04em; font-variant-numeric:tabular-nums; }
.pb-stats span { display:block; font-size:.54rem; letter-spacing:.2em; color:#6c8899; margin-top:3px; }
.pb-say { margin-top:8px; text-align:center; font:bold .64rem/1.3 'Courier New',monospace;
  letter-spacing:.14em; color:#f5a623; min-height:1.3em; }

.pb-field { position:relative; background:#05080c; border:1px solid #23394a; border-top:0; }
#pb-canvas { display:block; width:100%; height:auto; aspect-ratio:5.14 / 10.67; touch-action:none; }

.pb-over { position:absolute; inset:0; display:flex; align-items:center; justify-content:center;
  background:rgba(5,8,12,.82); }
.pb-over[hidden] { display:none !important; }
.pb-over-card { text-align:center; padding:18px 22px; border:1px solid #00c8a0;
  border-radius:10px; background:#0a141d; }
.pb-over-card h2 { margin:0 0 6px; font:bold .9rem/1 'Courier New',monospace;
  letter-spacing:.2em; color:#e0466b; text-transform:none; border:0; padding:0; text-align:center; }
.pb-over-s b { font:bold 2rem/1 'Courier New',monospace; color:#00c8a0;
  font-variant-numeric:tabular-nums; }
.pb-over-card button { margin-top:12px; background:transparent; color:#00c8a0;
  border:1px solid rgba(0,200,160,.5); border-radius:7px; padding:9px 18px;
  font:inherit; font-size:.82rem; cursor:pointer; }
.pb-over-card button:hover { background:rgba(0,200,160,.12); }

.pb-bottom { background:#0a141d; border:1px solid #23394a; border-top:0;
  border-radius:0 0 10px 10px; padding:9px 12px 11px; }
.pb-plunge { height:7px; background:#0d1e2e; border:1px solid #23394a; border-radius:4px; overflow:hidden; }
.pb-plunge i { display:block; height:100%; width:0%; background:linear-gradient(90deg,#00c8a0,#f5a623); }
.pb-keys { display:flex; justify-content:space-between; gap:6px; margin-top:8px;
  font-size:.58rem; color:#6c8899; letter-spacing:.06em; }
.pb-keys kbd { background:#0d1e2e; border:1px solid #2d4a5c; border-radius:3px;
  padding:1px 4px; margin-right:2px; color:#a9c2d0; font-size:.58rem; }
@media (max-width:560px) { .pb-keys { font-size:.52rem; } }
</style>

<script src="dist/planck-1.4.2.min.js?v=<?php echo skl_asset_v(); ?>"></script>
<script src="pinball-palette.js?v=<?php echo skl_asset_v(); ?>"></script>
<script src="pinball-tiles.js?v=<?php echo skl_asset_v(); ?>"></script>
<script src="pinball-engine.js?v=<?php echo skl_asset_v(); ?>"></script>
<script src="pinball-entities.js?v=<?php echo skl_asset_v(); ?>"></script>
<script src="pinball-audio.js?v=<?php echo skl_asset_v(); ?>"></script>
<script src="pinball-game.js?v=<?php echo skl_asset_v(); ?>"></script>
<script>
(function () {
	var cv = document.getElementById('pb-canvas');
	if (!cv || !window.Pinball) return;

	var game = new Pinball();
	var view = new PinballView(cv, game);
	pinballBindInput(game, cv);

	/*
	 * THE AUDIO, AND THE ONE THING ABOUT UNLOCKING IT THAT IS NOT
	 * OBVIOUS.
	 *
	 * WebKit's gesture list for starting audio is explicit and short:
	 * touchend, click, doubleclick, keydown. touchstart and pointerdown
	 * are NOT on it. The flippers bind touchstart, which is right for
	 * latency and useless for unlocking -- so a context unlocked from
	 * the flipper handler stays suspended on an iPhone and the game
	 * ships silent, with no error anywhere to say why.
	 *
	 * Hence a SEPARATE unlock, on the three events that do count, bound
	 * to the document and removed once it has fired.
	 */
	if (window.PBAudio) {
		PBAudio.attach(game);
		var unlocked = false;
		var kick = function () {
			if (unlocked) return;
			unlocked = true;
			PBAudio.unlock();
			['click', 'touchend', 'keydown'].forEach(function (e) {
				document.removeEventListener(e, kick, true);
			});
		};
		['click', 'touchend', 'keydown'].forEach(function (e) {
			document.addEventListener(e, kick, true);
		});
	}

	game.newGame();
	window.PB = game;            /* a handle for driving it in a test */

	var $score = document.getElementById('pb-score');
	var $ball  = document.getElementById('pb-ball');
	var $say   = document.getElementById('pb-say');
	var $mult  = document.getElementById('pb-mult');
	var $deck  = document.getElementById('pb-deck');
	var $pl    = document.getElementById('pb-plunge');
	var $over  = document.getElementById('pb-over');
	var $final = document.getElementById('pb-final');

	/* The HUD is written from the game, never the other way round. */
	var lastScore = -1, lastBall = -1, lastSay = '', lastMult = -1, lastDeck = -1;
	game.onSay = function (t) { game.say = t; game.sayAt = performance.now(); };

	var origDraw = view.draw.bind(view);
	view.draw = function () {
		origDraw();
		if (game.score !== lastScore) {
			lastScore = game.score;
			$score.textContent = game.score.toLocaleString();
		}
		if (game.ballNo !== lastBall) { lastBall = game.ballNo; $ball.textContent = game.ballNo; }
		if (game.carbonMult !== lastMult) { lastMult = game.carbonMult; $mult.textContent = game.carbonMult + 'x'; }
		var dk = game.activeDeck ? game.activeDeck() + 1 : 1;
		if (dk !== lastDeck) { lastDeck = dk; $deck.textContent = dk; }
		$pl.style.width = (game.ready ? game.plunger * 100 : 0) + '%';
		var say = game.say || (game.ready ? 'HOLD TO PULL THE PLUNGER' : '');
		if (say !== lastSay) { lastSay = say; $say.textContent = say; }
		if (game.over && $over.hidden) {
			$over.hidden = false;
			$final.textContent = game.score.toLocaleString();
		}
	};

	document.getElementById('pb-again').addEventListener('click', function () {
		$over.hidden = true;
		lastScore = -1; lastBall = -1; lastMult = -1; lastDeck = -1;
		game.newGame();
	});

	pinballRun(game, view);
})();
</script>
</html>
