<?php
/**
 * pinball.php -- SARCOPHAGUS.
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

/*
 * AND THE SESSION IS RESTORED HERE, BECAUSE NOTHING ELSE ON THIS PAGE
 * DOES IT.
 *
 * "The keys aren't working in browser for me to jump between levels."
 * Measured on the live page: the document had no admin row, no queen
 * scripts and no PB_ADMIN, while fetching the same URL a second later
 * returned all three. The difference was not caching. It was that this
 * page reads $_SESSION and never restores it.
 *
 * db.php starts a session when either cookie is present but does not
 * refill it, and header.php includes nothing of its own -- so when
 * PHPSESSID lapses and only the six-month SessionCookie survives, which
 * is the normal state of an installed PWA left overnight, this page
 * renders as a stranger. Every other page that touches the cookie
 * restores it, so ARRIVING HERE FROM ANYWHERE ELSE worked and opening
 * it cold did not, which is what made it look intermittent.
 *
 * Merged, never assigned -- a bare assign wipes whatever another page
 * put in the session, and a malformed cookie nulls the whole thing.
 * And no redirect on a missing cookie: this table is playable signed
 * out, it just cannot post a score.
 */
if (!isset($_SESSION['logged_in']) && isset($_COOKIE['SessionCookie'])) {
	$pb_sc = json_decode($_COOKIE['SessionCookie'], true);
	if (is_array($pb_sc)) { $_SESSION = array_merge((array) $_SESSION, $pb_sc); }
}

if (isset($_SESSION['userData'])) {
	$name = $_SESSION['userData']['username'] ?? $_SESSION['userData']['name'] ?? null;
	if ($name === null) unset($name);
	$pb_did    = $_SESSION['userData']['discord_id'] ?? null;
	$pb_avatar = $_SESSION['userData']['avatar'] ?? null;
	if ($name !== null && $pb_did && $pb_avatar) {
		$avatar_url = avatar_url($pb_did, $pb_avatar);
	}
}

$page_title_override = 'Sarcophagus pinball';
include 'header.php';

/*
 * THE LEVEL-JUMP KEYS ARE ADMIN ONLY.
 *
 * Being able to press 1, 2 or 3 and land on that floor is the
 * difference between testing level 3 and playing two floors first
 * every single time. It is also a cheat, so it is gated on the same
 * predicate the rest of the platform uses -- user 1 -- rather than on
 * a URL parameter anyone could guess.
 */
$pb_admin = (isset($_SESSION['userData']['user_id'])
             && (int)$_SESSION['userData']['user_id'] === 1);
?>
<style>.pb-wrap { visibility:hidden; } .pb-wrap.pb-ready { visibility:visible; }</style>
<div class="row">
	<div class="main pb-wrap">

		<div class="pb-cab">
			<?php /* THE BACKGLASS. Score, ball, and the mode readout. On a
			         real cabinet this is a separate box above the glass;
			         here it is the strip above the playfield, which is the
			         only place it can go without stealing table height. */ ?>
			<div class="pb-glass">
				<div class="pb-title">SARCOPHAGUS</div>
				<div class="pb-stats">
					<div><b id="pb-score">0</b><span>SCORE</span></div>
					<div><b id="pb-ball">1</b><span>BALL</span></div>
					<?php /* THE DECK READOUT, and its absence was the worst bug in
					         the game. The init block below has always looked up
					         #pb-deck; it has never existed. So `$deck.textContent`
					         threw on the FIRST FRAME and every frame after, the
					         loop caught it and carried on, and everything later in
					         the draw override never ran -- the plunger meter, the
					         GAME OVER card, and EVERY ONE of the forty-odd talk()
					         lines the engine produces. The table has been mute
					         since it was written. */ ?>
					<div><b id="pb-deck">1</b><span>DECK</span></div>
					<?php /* MULT, AND IT USED TO SAY CARBON, WHICH WAS A LIE
					         WAITING TO BE BELIEVED.

					         CARBON is the platform's real currency. This game
					         awards none of it -- the page posts nothing to the
					         server and never has; the number is a local score
					         multiplier and nothing else. But the glass said
					         CARBON and the table shouted "SKULL 1 - 7x" at
					         you, so a player could reasonably finish a game
					         believing they had earned millions of CARBON.

					         "We don't want to gain paying out carbon points...
					         someone might think that they're getting paid
					         millions of carbon from playing the game and that
					         will not be the case."

					         The cell shows a number followed by x. MULT is the
					         only word that can go under that and mean exactly
					         what it is. */ ?>
					<div><b id="pb-mult">1x</b><span>MULT</span></div>
				</div>
				<?php /* THE COLLECTION, PERMANENTLY. "The status of skull should
				         always be visible in the top display." It was not: it
				         lived in the goal line, which is a single line with a
				         priority order, so a running mode, a lit lock or a raid
				         all pushed it off the glass -- and those are exactly the
				         moments a player is furthest into a game and most wants
				         to know what they still owe.

				         It is the complement of the board, not a copy of it. The
				         playfield now HIDES a letter once it is claimed, so the
				         table shows what is left to hit and the glass shows what
				         is held. Between them there is nothing to remember. */ ?>
				<div class="pb-skull" id="pb-skull"></div>
				<?php /* EMPTY, and it has to be. The say line is the shout and the
				         shout starts silent -- but the updater only writes when the
				         text CHANGES, and lastSay starts as the empty string. So a
				         default baked into the markup is a string that matches the
				         first comparison, never gets written over, and sits on the
				         glass for the whole game. It did: "PULL THE PLUNGER" stayed
				         up through the plunge and into play. The row keeps its
				         min-height, so nothing moves when the first real one fires. */ ?>
				<div class="pb-say" id="pb-say"></div>
				<?php /* THE STANDING GOAL. The say line is the shout -- it fires
				         AFTER an award and fades. This is the instruction, and it
				         is what the table has never had: every piece of rule state
				         is readable, and none of it was ever shown to the player
				         before they had to act on it. */ ?>
				<div class="pb-goal" id="pb-goal"></div>
			</div>

			<div class="pb-field">
				<canvas id="pb-canvas"></canvas>
				<div class="pb-eye" id="pb-eye" hidden>
					<video id="pb-eye-v" playsinline preload="auto"></video>
					<span class="pb-eye-skip">TAP TO SKIP</span>
				</div>
				<div class="pb-over" id="pb-over" hidden>
					<div class="pb-over-card">
						<h2 id="pb-over-t">GAME OVER</h2>
						<p class="pb-over-s"><b id="pb-final">0</b></p>
						<?php /* HOW LONG THAT TOOK. The engine has always known and
						         has always sent it to the server; the player it
						         belongs to has never been told. A score with no
						         duration beside it reads the same after four minutes
						         as after fifty. */ ?>
						<p class="pb-over-d" id="pb-time"></p>
						<?php /* Written by the finalize call, not by the game. Empty
						         until the server has actually banked the score, so it
						         can never promise CARBON that was refused. */ ?>
						<p class="pb-over-c" id="pb-carbon"></p>
						<?php /* SHARE GOES TO THE LANDING, NOT HERE. The url= has to be
						         a page carrying og:image and twitter:card, which this one
						         deliberately is not -- pinball.php is the table, and its
						         head is the game's. sarcophagusgame.php is the front door
						         and carries the card, so X renders the three playfields
						         full size without anything being uploaded per post. */ ?>
						<div class="pb-over-btns">
							<button type="button" id="pb-again">Play again</button>
							<a id="pb-share" href="https://skulliance.io/staking/sarcophagusgame.php"
							   target="_blank" rel="noopener">&#120143; Share</a>
							<?php /* RELATIVE, unlike the share link above, and that is the
							         whole point: the login cookie here is host-only, so an
							         absolute URL would send a player on skulliance.io to
							         www and sign them out of the board they just asked to
							         see. The share link can be absolute because it is
							         going to X, not to us.

							         SHOWN TO GUESTS TOO. The table is public, and
							         leaderboards.php's own gate lands a signed-out visitor
							         on error.php with a Back to Login link, which doubles
							         as the signup prompt -- the same reasoning skullswap.php
							         records for its own button. */ ?>
							<a id="pb-board" href="leaderboards.php?filterby=weekly-sarcophagus">Leaderboard</a>
						</div>
					</div>
				</div>
			</div>

			<?php /* The plunger meter doubles as the skill-shot gauge, so the
			         one control a player has before the ball is live reads
			         as a decision rather than a formality. */ ?>
			<div class="pb-bottom">
				<div class="pb-plunge"><i id="pb-plunge"></i></div>
				<?php /*
				 * PAUSE AND THE TWO LEVELS, ON EVERY SIZE.
				 *
				 * P pauses on a keyboard and there was nothing at all on a
				 * phone, which is where the long runs happen -- "no way to
				 * pause in a long run on the go". And one volume moved the
				 * table and the soundtrack together, so a player who wanted
				 * the table without the music had no way to say it.
				 *
				 * Not hidden on desktop the way the key legend is: a mouse
				 * player has no less use for a pause button, and a control
				 * that exists on one size and not the other is the kind of
				 * thing that gets reported as broken.
				 */ ?>
				<?php /*
				 * PAUSE IN THE MIDDLE, BETWEEN THE TWO SLIDERS.
				 *
				 * It was bottom left, which on a phone is exactly where the
				 * left thumb lives -- this row sits directly under the
				 * canvas, so a flipper tap that lands a few pixels low hits
				 * PAUSE in the middle of a ball. The owner described it as
				 * making him anxious to play over, which is the right
				 * instinct about a control you can hit by accident.
				 *
				 * The centre is the one part of this row neither thumb
				 * reaches, and the sliders are safe on the outside because
				 * a stray graze moves a volume rather than stopping the
				 * game.
				 */ ?>
				<div class="pb-ctl">
					<label class="pb-vol"><span>FX</span>
						<input type="range" id="pb-vol-fx" min="0" max="100" step="5"
						       aria-label="Sound effects volume">
					</label>
					<button type="button" id="pb-pause" aria-pressed="false">PAUSE</button>
					<label class="pb-vol"><span>MUSIC</span>
						<input type="range" id="pb-vol-music" min="0" max="100" step="5"
						       aria-label="Music volume">
					</label>
				</div>
				<div class="pb-keys">
					<span><kbd>&larr;</kbd><kbd>Z</kbd> left</span>
					<span><kbd>&uarr;</kbd><kbd>Space</kbd> plunger</span>
					<span><kbd>&rarr;</kbd><kbd>/</kbd> right</span>
				</div>
				<?php /* The nudge, and what it costs. A table that can be
				         shoved has to say so, and has to say the price in the
				         same breath -- a player who finds TILT without ever
				         having been told it exists has found a bug. */ ?>
				<div class="pb-keys pb-nudge">
					<span><kbd>Q</kbd><kbd>S</kbd><kbd>E</kbd> nudge</span>
					<span class="dim">shake the phone</span>
					<span class="warn">four in a row tilts</span>
				</div>
				<?php /* ADMIN ONLY, and it says what each key costs. A key that
				         silently voids the run is worse than no key: the save is
				         the next thing that mentions it, by which point the game
				         is over. */ ?>
				<?php if ($pb_admin): ?>
					<?php
					/*
					 * BUTTONS, NOT A LEGEND, BECAUSE A PHONE HAS NO KEYS.
					 *
					 * "As the admin, I need a way to jump between levels on
					 * mobile since I can't press keys." The legend was also
					 * inside .pb-keys, which the phone layout hides outright
					 * -- so on the one device the owner tests boss art from,
					 * the admin controls did not exist at all.
					 *
					 * Each button DISPATCHES ITS OWN KEY rather than calling
					 * anything: the handlers above stay the only
					 * implementation, so a button and a key can never come to
					 * mean different things, and adding a key gives a button
					 * for free.
					 */
					?>
					<div class="pb-adm" id="pb-adm">
						<button type="button" data-key="1">1</button>
						<button type="button" data-key="2">2</button>
						<button type="button" data-key="3">3</button>
						<button type="button" data-key="4" class="boss">OPHAN</button>
						<button type="button" data-key="5" class="boss">QUEEN</button><?php /* admin only, and the room is not live */ ?>
						<button type="button" data-key="6" class="quiet">SCARE</button>
						<button type="button" id="pb-eye-preview" class="quiet">EYE</button>
						<button type="button" data-key="0" class="quiet far">ALIGN</button>
					</div>
				<?php endif; ?>
			</div>
		</div>

	</div>
</div>

<?php /* THE MACHINED PANEL for the backglass and the apron. Loaded
         before the page's own rules so those still win where they
         want to; see the file's header for why the art is inline. */ ?>
<link rel="stylesheet" href="pinball-bars.css?v=<?= filemtime(__DIR__ . '/pinball-bars.css') ?>">
<style>
/*
 * THE CABINET IS ITS OWN STACKING CONTEXT, PINNED AT ZERO.
 *
 * Reported: on a phone the burger menu opened BEHIND the playfield and
 * could not be tapped. The cabinet has positioned descendants
 * (.pb-field is relative so the game-over card can sit on the glass)
 * with no z-index of their own, which puts them in the same painting
 * step as the platform's own fixed furniture and leaves the order to
 * document position.
 *
 * z-index:0 on the wrapper settles it for good: everything the game
 * draws is now sealed inside one context that sits below the quick
 * menu (2) and the open navbar (98), whatever is added inside it
 * later. A game must never be able to paint over the way out of it.
 */
.pb-wrap { display:flex; justify-content:center; align-items:center; padding:10px 0 24px;
  position:relative; z-index:0; }
.pb-cab { width:100%; max-width:430px; }

/* The panel itself -- frame, ground and palette -- is pinball-bars.css.
   What is left here is only the LAYOUT of what sits inside it. */
.pb-glass { padding:2px 2px 4px; }
.pb-title { font:bold .76rem/1 'Courier New',monospace; letter-spacing:.34em;
  text-align:center; margin-bottom:8px; }
.pb-stats { display:flex; justify-content:space-between; gap:8px; }
.pb-stats div { text-align:center; flex:1; }
.pb-stats b { display:block; font:bold 1.26rem/1 'Courier New',monospace; color:#e8eaed;
  letter-spacing:.04em; font-variant-numeric:tabular-nums; }
.pb-stats span { display:block; font-size:.54rem; letter-spacing:.2em; color:var(--pb-dim); margin-top:3px; }
/* The collection reads as a bank of five lamps, which is what it is on
   a real cabinet. A held letter is lit; an owed one is still THERE,
   dim, because a gap would make the word unreadable and the word is
   the point. */
.pb-skull { margin-top:9px; display:flex; justify-content:center; gap:.42em; }
.pb-skull b { font:bold .78rem/1 'Courier New',monospace; letter-spacing:.1em;
  color:#453c32; transition:color .12s linear; }
.pb-skull b.on { color:#e3d4b4; text-shadow:0 0 7px rgba(216,196,154,.55); }
.pb-say { margin-top:8px; text-align:center; font:bold .64rem/1.3 'Courier New',monospace;
  letter-spacing:.14em; color:#d8c49a; min-height:1.3em; }
/* Dimmer and smaller than the say line on purpose: a standing
   instruction should not shout over an award. */
.pb-goal { margin-top:3px; text-align:center; font:.56rem/1.3 'Courier New',monospace;
  letter-spacing:.12em; color:var(--pb-dim); min-height:1.3em; }

/* THE LAST BLUE ON THE PAGE, and the owner found it as a hairline
   between the playfield and the apron: this border was #23394a, and
   the only place it still showed was where the two panels no longer
   covered it. The field sits INSIDE the machined frames now, so what
   it needs is a seam, not a rule. */
.pb-field { position:relative; background:#05080c;
  border:1px solid var(--pb-edge); border-top:0; }
.pb-field { display:flex; justify-content:center; align-items:stretch; }
/*
 * THE CANVAS IS THE SHAPE OF THE BUFFER, 192 x 288, and not the shape
 * of the old single-deck table it inherited (5.14 / 10.67).
 *
 * The view frames ONE DECK now -- 6.00 x 9.00 world units -- and the
 * renderer letterboxes the buffer inside whatever box it is given. A
 * canvas half again too slender therefore spent about a third of the
 * element on black bars down both sides, on the one device where
 * screen area is scarcest.
 */
/*
 * NEAREST-NEIGHBOUR, BECAUSE THE BOARD IS 192x288 OF PIXEL ART.
 *
 * At any fractional scale the browser resamples and the art goes
 * soft -- which is the whole of "it's already blurry and small
 * resolution". There is no upscaling the source: the art IS 192x288.
 * What there is, is telling the browser not to interpolate, so each
 * art pixel lands as a hard block instead of a smeared one. That is
 * what makes a 192-wide board legible at 800.
 */
#pb-canvas { display:block; width:100%; height:auto; aspect-ratio:192 / 288; touch-action:none;
  image-rendering: pixelated; image-rendering: -moz-crisp-edges; }

.pb-eye { position:absolute; top:0; left:-1px; right:-1px; bottom:-1px; z-index:2; background:#000; cursor:pointer; }
.pb-eye[hidden] { display:none !important; }
.pb-eye video { width:100%; height:100%; object-fit:cover; display:block;
  filter:grayscale(.8) sepia(.3) saturate(.9) contrast(1.05) brightness(.92); }
.pb-eye-skip { position:absolute; right:8px; bottom:6px; font:.56rem/1 'Courier New',monospace;
  letter-spacing:.08em; color:#c9bca8; opacity:.6; }
.pb-over { position:absolute; inset:0; display:flex; align-items:center; justify-content:center;
  background:rgba(5,8,12,.82); }
.pb-over[hidden] { display:none !important; }
/* The plate, its frame and its type colours are pinball-bars.css;
   what stays here is the card's own spacing. */
.pb-over-card { text-align:center; padding:4px 10px 8px; }
.pb-over-card h2 { margin:0 0 6px; font:bold .9rem/1 'Courier New',monospace;
  letter-spacing:.2em; text-transform:none; border:0; padding:0; text-align:center; }
.pb-over-s b { font:bold 2rem/1 'Courier New',monospace;
  font-variant-numeric:tabular-nums; }
.pb-over-d { margin:4px 0 0; font:.62rem/1.3 'Courier New',monospace;
  letter-spacing:.14em; text-transform:uppercase; opacity:.62;
  font-variant-numeric:tabular-nums; }
.pb-over-card button { margin-top:12px; border-radius:7px; padding:9px 18px;
  font:inherit; font-size:.82rem; cursor:pointer; }

.pb-bottom { padding:2px 2px 4px; }
.pb-plunge { border-radius:4px; overflow:hidden; }   /* height and depth: pinball-bars.css */
.pb-keys { display:flex; justify-content:space-between; gap:6px; margin-top:8px;
  font-size:.58rem; letter-spacing:.06em; }
.pb-keys kbd { border-radius:3px; padding:1px 4px; margin-right:2px; font-size:.58rem; }
/* The admin row. Deliberately NOT .pb-keys: that class is hidden on a
   phone, and a phone is where these are needed most. */
.pb-nudge { margin-top:3px; opacity:.72; }
.pb-nudge .dim { opacity:.75; }
.pb-nudge .warn { color:#e8b14c; }
/* The legend hides on a phone, but the nudge line is the one piece of
   it a phone player needs -- it is the only place the shake gesture is
   ever mentioned. */
@media (max-width:560px) {
  .pb-nudge { display:flex !important; justify-content:center; gap:10px;
    font-size:.5rem; letter-spacing:.05em; }
  .pb-nudge span:first-child { display:none; }
}
.pb-adm { display:flex; flex-wrap:wrap; align-items:center; gap:5px; margin-top:6px; }
.pb-adm button { font:inherit; font-size:.62rem; letter-spacing:.1em; cursor:pointer;
  padding:7px 11px; min-height:34px; min-width:34px; border-radius:4px;
  border:1px solid rgba(201,188,168,.35); background:rgba(201,188,168,.10);
  color:#c9bca8; -webkit-user-select:none; user-select:none;
  touch-action:manipulation; -webkit-tap-highlight-color:transparent; }
.pb-adm button:active { background:rgba(201,188,168,.26); transform:translateY(1px); }
.pb-adm button.boss { border-color:#e8b14c; color:#e8b14c; }
.pb-adm button.quiet { opacity:.72; }
.pb-adm button.far { margin-left:auto; }
/*
 * AND FLATTER ON A PHONE, BECAUSE THE SPACE IT TAKES IS PLAYFIELD.
 *
 * "My left thumb drifts low enough to where instead of hitting the
 * board and activating the bat, it's catching the top of the
 * configuration panel at the bottom, and I'm not registering my bats."
 *
 * That is the real cost of this row: not the pixels, the flipper
 * presses. Every millimetre it takes below the glass is a millimetre a
 * thumb has to avoid, and a thumb resting where it naturally rests is
 * not a mistake to design against.
 *
 * So on a phone the row loses 12px of height and the gap under it
 * closes: 34px tall becomes 22 and the padding halves vertically. They stay a
 * comfortable 34px WIDE and keep their full tap target horizontally,
 * which is the axis a thumb actually misses on.
 */
@media (max-width:560px) {
  .pb-adm { gap:4px; margin-top:3px; }
  .pb-adm button { padding:3px 10px; min-height:22px; font-size:.58rem;
    line-height:1; border-radius:3px; }
}
@media (max-width:560px) { .pb-keys { font-size:.52rem; } }
.pb-ctl { display:flex; align-items:center; gap:10px; margin-top:8px; }
/*
 * THE CONTROLS ARE PART OF THE CABINET, NOT THE PHONE.
 *
 * Left to themselves iOS draws its own: a white pill with blue text for
 * the button, white tracks with white pucks for the sliders, and the
 * pause glyph as a COLOUR EMOJI -- U+23F8 has emoji presentation, so the
 * one blue thing on the machine was a character, not CSS. appearance:
 * none on all three, and the glyph is gone in favour of a word, which
 * is what every other label on this cabinet is.
 *
 * accent-color was not enough on its own: it tints what Safari draws,
 * and what Safari draws is still a Safari slider.
 */
.pb-ctl #pb-pause {
  -webkit-appearance:none; appearance:none;
  flex:0 0 auto; cursor:pointer; border-radius:5px; padding:9px 15px;
  font:bold .64rem/1 'Courier New',monospace; letter-spacing:.2em;
  color:#c9bca8; background:linear-gradient(#1f1a15,#141110);
  border:1px solid #4a4136;
  box-shadow:inset 0 1px 0 rgba(255,255,255,.05), 0 1px 2px rgba(0,0,0,.5);
}
.pb-ctl #pb-pause:hover { color:#f1e6d2; border-color:#6b5f50; }
.pb-ctl #pb-pause:active,
.pb-ctl #pb-pause[aria-pressed="true"] {
  color:#f1e6d2; border-color:#6b5f50;
  background:linear-gradient(#141110,#1f1a15);
  box-shadow:inset 0 2px 3px rgba(0,0,0,.6);
}
.pb-vol { flex:1 1 0; display:flex; align-items:center; gap:6px; min-width:0;
  font:bold .54rem/1 'Courier New',monospace; letter-spacing:.14em; }
.pb-vol span { flex:0 0 auto; }
/* A range needs an explicit width inside a flex row or Safari gives it
   its intrinsic one and the two sliders stop being the same size. */
.pb-vol input[type=range] {
  -webkit-appearance:none; appearance:none;
  flex:1 1 0; width:100%; min-width:0; margin:0; height:20px;
  background:transparent; cursor:pointer;
}
/* A slot milled into the apron, and a bone puck riding in it. */
.pb-vol input[type=range]::-webkit-slider-runnable-track {
  height:5px; border-radius:3px;
  background:linear-gradient(#17140f,#241f19);
  border:1px solid #3a332a;
  box-shadow:inset 0 1px 2px rgba(0,0,0,.7);
}
.pb-vol input[type=range]::-webkit-slider-thumb {
  -webkit-appearance:none; appearance:none;
  width:15px; height:15px; border-radius:50%;
  background:radial-gradient(circle at 35% 30%, #f1e6d2, #9c8f7c 70%, #6b5f50);
  border:1px solid #4a4136;
  /* Centre the puck on a 5px track with a 1px border: (15 - 7) / 2. */
  margin-top:-5px;
  box-shadow:0 1px 3px rgba(0,0,0,.7);
}
.pb-vol input[type=range]::-moz-range-track {
  height:5px; border-radius:3px; background:#1d1915; border:1px solid #3a332a;
}
.pb-vol input[type=range]::-moz-range-thumb {
  width:15px; height:15px; border:1px solid #4a4136; border-radius:50%;
  background:radial-gradient(circle at 35% 30%, #f1e6d2, #9c8f7c 70%, #6b5f50);
}

/*
 * ON A PHONE THE WHOLE CABINET FITS THE SCREEN AND SITS IN THE MIDDLE
 * OF IT.
 *
 * The table is 5.14 by 10.67 -- more than twice as tall as it is wide
 * -- so sizing it by WIDTH, which is what a normal responsive page
 * does, makes it 816px tall on a 393px phone. The backglass and the
 * key legend then push the flippers below the fold, and the one part
 * of a pinball table a player must see at all times is the part he
 * has to scroll to.
 *
 * So on a phone the cabinet is sized by HEIGHT instead: the playfield
 * takes whatever is left after the backglass and the plunger strip,
 * and the canvas takes its width from that height. --pb-fit is set
 * from script because the platform's navbar is position:fixed at some
 * widths and in flow at others, so there is no constant to subtract
 * and 100svh is wrong in both directions.
 */
@media (max-width:700px) {
  /*
   * FULL WIDTH, AND CENTRED IN WHAT IS LEFT.
   *
   * The first cut sized the table by HEIGHT so the whole cabinet fit
   * the screen, which kept the flippers above the fold but left the
   * playfield a column down the middle of the phone with the page
   * either side of it. A pinball table is the only thing on this
   * screen; it gets the screen.
   *
   * So the cabinet BLEEDS to the viewport: 100vw with negative
   * margins that cancel whatever padding .row and .main are carrying
   * at this width (4px or 8px, depending on which of flexbox.css's
   * two .col1of3 rules wins), without this page having to know which.
   * calc(50% - 50vw) is the standard full-bleed and it is correct
   * whatever the container's padding turns out to be.
   *
   * --pb-fit stays, but only as the wrap's min-height: it is what
   * centres the cabinet vertically in the space actually available
   * under the navbar, which is measured in script because the navbar
   * is position:fixed at some widths and in flow at others.
   */
  .pb-wrap { padding:4px 0 8px; min-height:var(--pb-fit,auto); }
  /* The bleed itself is MEASURED, in fit() below -- not 100vw.
     100vw counts a classic scrollbar that the layout does not, which
     puts a few pixels of sideways scroll on the whole page; measuring
     documentElement.clientWidth and the wrap's own left edge is exact
     on every device and needs no assumption about scrollbars. */
  .pb-cab { max-width:none; }
  /* a full-bleed cabinet has no side edges to draw */
  /* The field is a flat box and gives up its sides; the two PANELS
     keep theirs, because their sides are machined brackets rather
     than a 1px rule -- dropping them would saw the frame in half. */
  .pb-field { border-left:0; border-right:0; border-radius:0; }
  /*
   * THE BACKGLASS GIVES UP EVERY PIXEL IT CAN, because on a phone the
   * thing below the table is a browser chrome bar and the thing it
   * covers is the plunger. "The url bar on safari iphone hides the
   * plunger bar."
   *
   * The cabinet is full width here, so its height follows from the
   * screen's width and cannot be traded away -- 393px of phone is
   * 590px of table whatever else happens. Everything that fits
   * underneath it has to come out of the furniture, and the furniture
   * had five stacked rows above the glass and a keyboard legend below
   * it.
   *
   * THE TITLE GOES. It is the one row that says nothing the player
   * needs: the page it is on is already called Sarcophagus, in the
   * header, two inches higher.
   *
   * THE KEY LEGEND GOES. Arrow keys, Z, Space and slash on a device
   * with no keyboard -- it was costing 25px to tell a thumb about a
   * keyboard it does not have.
   *
   * Between them and the tightened rows that is about 65px back,
   * which is the plunger strip and the gap under it.
   */
  /*
   * AND THE STATS ROW KEEPS CLEAR OF THE BURGER.
   *
   * #burger-icon is position:fixed at the viewport's top right, a
   * 50x39 box, and it only exists below 701px -- the same breakpoint
   * as everything else here. The title used to sit under it and a
   * title is a fine thing to have a menu button on top of. With the
   * title gone the stats row came up to meet it and the CARBON
   * multiplier ended up underneath it.
   *
   * The gap is not a hole: the button sits in it. Reserving the space
   * a fixed element occupies is the only way four evenly-spread cells
   * and an overlay can share one row.
   */
  .pb-stats { padding-right:46px; }
  /* Every row in here is as tight as it reads, because the board is
     full width on a phone and full width fixes its height at 1.5x the
     screen -- so the cabinet's furniture is what has to fit in what
     is left, not the other way round. */
  .pb-glass { padding:1px 4px 2px; }
  .pb-title { display:none; }
  .pb-stats b { font-size:1.08rem; }
  .pb-stats span { font-size:.5rem; margin-top:1px; }
  .pb-skull { margin-top:3px; }
  .pb-skull b { font-size:.72rem; }
  .pb-say { margin-top:3px; font-size:.6rem; }
  .pb-goal { margin-top:1px; font-size:.54rem; }
  .pb-bottom { padding:2px 4px 3px; }
  .pb-keys { display:none; }
  /* The legend goes on a phone, so the controls take its room rather
     than adding a row: this is the only thing under the plunger. */
  .pb-ctl { margin-top:5px; gap:8px; }
  .pb-ctl #pb-pause { padding:9px 13px; font-size:.66rem; }
  #pb-canvas { width:100%; height:auto; }
}
</style>

<script src="dist/planck-1.4.2.min.js?v=<?php echo skl_asset_v(); ?>"></script>
<script src="pinball-palette.js?v=<?php echo skl_asset_v(); ?>"></script>
<script src="pinball-plate.js?v=<?php echo skl_asset_v(); ?>"></script>
<script src="pinball-tiles.js?v=<?php echo skl_asset_v(); ?>"></script>
<script src="pinball-engine.js?v=<?php echo skl_asset_v(); ?>"></script>
<script src="pinball-entities.js?v=<?php echo skl_asset_v(); ?>"></script>
<script src="pinball-audio.js?v=<?php echo skl_asset_v(); ?>"></script>
<?php if ($pb_admin): ?><script>window.PB_ADMIN = true;</script><?php endif; ?>
<script src="pinball-sprites.js?v=<?php echo skl_asset_v(); ?>"></script>
<?php /* One sprite, 21KB: the blade the Vault's ring turns on. Eager,
         unlike the chambers' art, because the Vault is three floors
         below the first boss. */ ?>
<script src="pinball-blade-art.js?v=<?php echo skl_asset_v(); ?>"></script>
<?php
/*
 * THE TWO CHAMBERS ABOVE THE VAULT.
 *
 * THEIR RULES LOAD HERE, THEIR PICTURES DO NOT. Order matters for the
 * rules: each room registers Pinball.SX / Pinball.QX, and the Table
 * constructor asks for both when it builds the fourth and fifth sets of
 * bats and the chains that meet them -- so they have to be in before
 * pinball-game.js starts a game.
 *
 * The art is another megabyte and a half between them, and it is
 * fetched when the player is actually on the way to a boss. See
 * pinball-art-lazy.js for why, and the run() loop below for when.
 */
?>
<script>window.PB_ASSET_V = <?php echo json_encode((string) skl_asset_v()); ?>;</script>
<script src="pinball-art-lazy.js?v=<?php echo skl_asset_v(); ?>"></script>
<script src="pinball-seraphim-room.js?v=<?php echo skl_asset_v(); ?>"></script>
<script src="pinball-seraphim.js?v=<?php echo skl_asset_v(); ?>"></script>
<script src="pinball-queen.js?v=<?php echo skl_asset_v(); ?>"></script>
<script src="pinball-game.js?v=<?php echo skl_asset_v(); ?>"></script>
<script>
(function () {
	var cv = document.getElementById('pb-canvas');
	if (!cv || !window.Pinball) return;

	var game = new Pinball();
	var view = new PinballView(cv, game);
	pinballBindInput(game, cv);

	/*
	 * KEEPING A RUN ACROSS THE PHONE BEING LOCKED.
	 *
	 * iOS throws away a backgrounded web view whenever it wants the
	 * memory, and the PWA comes back by RELOADING. That ran newGame()
	 * and the run was gone -- a thirty billion game lost to a phone
	 * call. There is nothing to pause: the page is not suspended, it no
	 * longer exists.
	 *
	 * So the counters are written on the way out and read on the way
	 * back. Not the physics -- a Planck world is not something to
	 * serialise, and it is not what was lost.
	 *
	 * pagehide AND visibilitychange, because neither is enough on its
	 * own: iOS often never fires pagehide before killing a tab, and
	 * desktop browsers do not always hide a window that is merely
	 * covered. Both are cheap and writing twice costs nothing.
	 */
	var RESUME_KEY = 'pb-run-v1';
	var RESUME_MAX = 6 * 60 * 60 * 1000;   /* six hours; after that it is a new day's game */

	function keepRun() {
		try {
			var snap = game.snapshot && game.snapshot();
			if (snap) localStorage.setItem(RESUME_KEY, JSON.stringify(snap));
			else      localStorage.removeItem(RESUME_KEY);
		} catch (e) { /* private window, blocked storage: the game still plays */ }
	}
	function dropRun() {
		try { localStorage.removeItem(RESUME_KEY); } catch (e) {}
	}
	window.addEventListener('pagehide', keepRun);
	document.addEventListener('visibilitychange', function () {
		if (document.visibilityState === 'hidden') keepRun();
	});

	/* And on the way back in. */
	(function () {
		var raw = null;
		try { raw = localStorage.getItem(RESUME_KEY); } catch (e) { return; }
		if (!raw) return;
		dropRun();                     /* one use only, whatever happens next */
		var snap;
		try { snap = JSON.parse(raw); } catch (e) { return; }
		if (!snap || !snap.at || (Date.now() - snap.at) > RESUME_MAX) return;
		if (!game.restoreRun) return;

		var how = game.restoreRun(snap);
		if (how === 'over') {
			/*
			 * THE INTERRUPTION TOOK THE LAST BALL, so the run really did
			 * end and the player keeps what it was worth. The game-over
			 * card comes up on its own from the HUD loop, which banks it.
			 */
			say('RUN RECOVERED - THAT WAS YOUR LAST BALL');
		} else if (how === 'play') {
			say('RUN RECOVERED - BALL ' + game.ballNo + ', THE BALL IN PLAY WAS LOST');
		}
	}());

	/*
	 * THE CONTROL ROW: pause, and a level each for the table and the
	 * soundtrack.
	 *
	 * PAUSE IS BOUND AFTER run() HAS STARTED, because game.togglePause
	 * is installed by the loop rather than the engine -- the paused flag
	 * is the loop's state and belongs there. If the loop has not started
	 * yet the button simply does nothing, which is a frame or two.
	 *
	 * THE SLIDERS READ THEIR STORED VALUE rather than assuming full. A
	 * control that shows 100% while the audio is at 40% is worse than no
	 * control, because the first drag jumps the volume.
	 */
	(function () {
		var pb = document.getElementById('pb-pause');
		var fx = document.getElementById('pb-vol-fx');
		var mu = document.getElementById('pb-vol-music');

		if (pb) {
			pb.addEventListener('click', function () {
				if (!game.togglePause) return;
				var on = game.togglePause();
				pb.setAttribute('aria-pressed', on ? 'true' : 'false');
				pb.textContent = on ? 'RESUME' : 'PAUSE';
				/* The keyboard can toggle it too, so the label is corrected
				   on every press rather than tracked independently. */
			});
			/* P on the keyboard moves the same state, so the label follows
			   it rather than drifting out of step with the game. */
			setInterval(function () {
				if (!game.paused) return;
				var on = game.paused();
				if ((pb.getAttribute('aria-pressed') === 'true') === on) return;
				pb.setAttribute('aria-pressed', on ? 'true' : 'false');
				pb.textContent = on ? 'RESUME' : 'PAUSE';
			}, 300);
		}

		if (fx) {
			var v0 = (window.PBAudio && PBAudio.volume) ? PBAudio.volume() : 1;
			fx.value = Math.round((isNaN(v0) ? 1 : v0) * 100);
			fx.addEventListener('input', function () {
				if (!window.PBAudio || !PBAudio.volume) return;
				PBAudio.volume(fx.value / 100);
				/* The shared mute is what the rest of the platform reads, so
				   dragging to zero mutes and lifting off it unmutes --
				   otherwise a player at zero stays "unmuted" and every other
				   game disagrees with what they can hear. */
				if (PBAudio.mute) PBAudio.mute(Number(fx.value) === 0);
			});
		}

		if (mu) {
			/*
			 * READ THE STORED VALUE DIRECTLY, not pbGetMusicVol().
			 *
			 * The music block sits further down this file and has not run
			 * yet when this binds, so the getter is still undefined here
			 * and the slider would show 100% over a stored 40% -- which is
			 * precisely the "control that lies until you touch it" this is
			 * meant to avoid. Same key, same clamp.
			 */
			var m0 = 1;
			try {
				var raw = localStorage.getItem('pb-music-vol');
				if (raw !== null && !isNaN(parseFloat(raw))) m0 = Math.max(0, Math.min(1, parseFloat(raw)));
			} catch (e) {}
			mu.value = Math.round(m0 * 100);
			mu.addEventListener('input', function () {
				if (window.pbSetMusicVol) pbSetMusicVol(mu.value / 100);
			});
		}
	}());

	function say(msg) {
		/* The engine's own say line, so it reads where every other
		   message in the game reads rather than as browser furniture. */
		if (game.talk) game.talk(msg, 5);
	}

	/*
	 * THE AUDIO, AND THE ONE THING ABOUT UNLOCKING IT THAT IS NOT
	 * OBVIOUS.
	 *
	 * WebKit's documented gesture list for starting audio is short:
	 * touchend, click, doubleclick, keydown. touchstart and pointerdown
	 * are NOT on it, which is why unlocking from the flipper handler
	 * alone shipped a silent game with no error anywhere to say why.
	 *
	 * BUT IT IS TRIED ON THE PRESS AS WELL. "The sound on mobile should
	 * start the second the screen is touched, even if it's a touch
	 * hold, instead of waiting for the ball to launch." A player who
	 * puts a thumb down on a flipper and keeps it there produces NO
	 * touchend for as long as they hold, so the table stayed silent
	 * through the one moment it most needed to be making noise.
	 *
	 * Newer WebKit does often count a touchstart, and where it does not
	 * the attempt costs a rejected promise and nothing else -- the
	 * handler stays bound and the touchend behind it still works. So
	 * the list is press AND release, and the earliest one that Safari
	 * honours wins.
	 */
	var GESTURES = ['touchstart', 'pointerdown', 'mousedown',
	                'touchend', 'click', 'keydown'];
	/*
	 * AND IT KEEPS TRYING UNTIL THE CONTEXT IS ACTUALLY RUNNING.
	 *
	 * "Is there a reason that sound is inconsistent on mobile? I
	 * refresh and sometimes there's no sound, sometimes the sound
	 * effects come in."
	 *
	 * This set `unlocked = true` and unbound itself BEFORE finding out
	 * whether resume() had worked. On iOS it frequently has not --
	 * Safari may not count the gesture, resume() can resolve a frame
	 * late, and another app or a phone call can interrupt the context
	 * entirely. Every one of those left the page with no listener and
	 * no second chance, so one unlucky first tap meant a silent
	 * session, and the next refresh was a fresh roll of the dice.
	 * That is exactly the symptom: inconsistent, and fixed by nothing.
	 *
	 * So the listener stays bound until PBAudio.running() says yes,
	 * and it is also re-armed whenever the context stops running
	 * later. It is three cheap listeners; silence is not cheap.
	 */
	if (window.PBAudio) {
		PBAudio.attach(game);
		var kick = function () {
			PBAudio.unlock();
			if (!PBAudio.running || !PBAudio.running()) return;   /* try again next gesture */
			GESTURES.forEach(function (e) {
				document.removeEventListener(e, kick, true);
			});
		};
		GESTURES.forEach(function (e) {
			document.addEventListener(e, kick, true);
		});
		/* If the context is interrupted later -- a call, another app,
		   the tab being backgrounded on iOS -- bind it again. */
		setInterval(function () {
			if (PBAudio.running && PBAudio.running()) return;
			GESTURES.forEach(function (e) {
				document.removeEventListener(e, kick, true);
				document.addEventListener(e, kick, true);
			});
		}, 2000);
	}

	/*
	 * ADMIN: 1, 2 and 3 jump the ball to that floor.
	 *
	 * It moves the BALL rather than the camera, because a camera on a
	 * floor the ball is not on tests nothing -- the whole point is to
	 * play the floor. The ball keeps a little upward speed so it
	 * arrives in play rather than materialising at rest on a rail.
	 *
	 * `floor` is set to match, since that is what the altitude
	 * multiplier, its ceiling and the Warden all read.
	 */
	/* window.PB_ADMIN is set by a separate tag above, NOT by PHP
	   inlined here: the page harness lifts this init block verbatim to
	   run it, so an open-PHP tag inside it is a syntax error in the
	   only test that proves the page still plays. (And writing that
	   tag out in this very comment took the whole file down once --
	   PHP does not care that it is inside a JavaScript comment.) */
	if (window.PB_ADMIN) {
		/*
		 * THE ALIGNMENT TOOL. [ and ] walk every adjustable element,
		 * the arrows move the selected one a buffer pixel at a time
		 * (five with shift), and backslash prints the whole table to
		 * the console ready to paste into the source.
		 *
		 * It exists because this board's art defeats measurement --
		 * see the comment on PinballAlign. Admin only, and it moves
		 * only what is DRAWN plus where a captured ball rests; no
		 * collider is reachable from here.
		 */
		/*
		 * AND IT IS A MODE, not a set of live keys. The arrows are the
		 * FLIPPERS and the plunger; binding them here would have taken
		 * the controls off the one account that plays this table most.
		 * 0 toggles, and nothing is captured until it is on.
		 */
		var align = window.PinballAlign ? new PinballAlign(game, view) : null;
		var aligning = false;
		if (align) document.addEventListener('keydown', function (e) {
			if (e.key === '0') {
				aligning = !aligning;
				if (aligning) { align.show(); }
				else { align.dump(); view.aligned = null; game.talk('ALIGN OFF', 2); }
				e.preventDefault();
				return;
			}
			if (!aligning) return;
			var k = e.key, n = e.shiftKey ? 5 : 1;
			if (k === '[')  { align.step(-1); e.preventDefault(); return; }
			if (k === ']')  { align.step(1);  e.preventDefault(); return; }
			if (k === '\\') { align.dump();   e.preventDefault(); return; }
			if (k === 'ArrowLeft')  { align.nudge(-n, 0); e.preventDefault(); return; }
			if (k === 'ArrowRight') { align.nudge(n, 0);  e.preventDefault(); return; }
			if (k === 'ArrowUp')    { align.nudge(0, n);  e.preventDefault(); return; }
			if (k === 'ArrowDown')  { align.nudge(0, -n); e.preventDefault(); return; }
		});
		/*
		 * 4 -- STAND IN FRONT OF THE BOSS.
		 *
		 * "4 key doesn't work. I need to test it." It was never wired,
		 * because the thing it is meant to jump to does not exist in this
		 * engine yet -- the Seraphim is still the standalone room in
		 * admin-seraphim.php, with its own world and no way into a live
		 * game.
		 *
		 * What CAN be jumped to is the moment the handoff happens, which
		 * is the part worth testing before there is anything on the other
		 * side of it: the Vault, the crypt sealed, three balls loose, and
		 * the Warden one core hit from the kill that is going to become
		 * the fade. Press 4, hit the skull once, and you are standing at
		 * the door.
		 *
		 * Reaching that by playing is a SKULL, three lock shots and eight
		 * hits on the core, twice -- which is right for a player and is
		 * the whole afternoon when the thing being tested is the second
		 * after it.
		 */
		/*
		 * THE ON-SCREEN ADMIN ROW. One listener, delegated, turning a tap
		 * into the keydown the handlers below already answer -- so the
		 * buttons have no behaviour of their own to keep in step.
		 */
		var admRow = document.getElementById('pb-adm');
		if (admRow) admRow.addEventListener('click', function (e) {
			var b = e.target.closest ? e.target.closest('button[data-key]') : null;
			if (!b) return;
			e.preventDefault();
			document.dispatchEvent(new KeyboardEvent('keydown',
				{ key: b.getAttribute('data-key'), bubbles: true }));
			b.blur();          /* or the next flipper press re-triggers it */
		});

		/*
		 * 5 -- THE DOOR TO THE QUEEN, WHICH IS THE SERAPHIM'S LAST SHOT.
		 *
		 * "You're still not starting the 5 jump at the seraphim ending.
		 * We do not go from warden to queen. We go from seraphim to
		 * queen. The 5 jump should land on the open core and give the
		 * player a shot to the core hole for the transition."
		 *
		 * It was sealing a raid and leaving the Warden one hit short,
		 * which is 4's job and tests the wrong seam entirely. Her
		 * chamber is not reached from the Vault at all -- it is reached
		 * by finishing the Seraphim -- so this drops the player into
		 * that room with the face already gone, the rings already
		 * stripped and the hole in the halo lit. One shot, and the
		 * transition it tests is the one that actually exists.
		 */
		document.addEventListener('keydown', function (e) {
			if (e.key !== '5') return;
			e.preventDefault();
			if (!game.startSeraphim) { game.talk('ADMIN - NO CHAMBER IN THIS BUILD', 2.4); return; }
			game.markCheat('queen');
			/* The chamber is not live for players -- see Pinball.QUEEN_LIVE
			   -- so the key opens its door for this run only. */
			game.queenForce = true;
			if (!game.inSeraphim()) game.startSeraphim();
			var sx = game.sx;
			if (!sx) return;
			/* Into the last beat of that fight: the face and both rings are
			   spent, and the real break plays out before the core opens, so
			   the ending looks the same as it does when it is earned. */
			sx.phase = 'breaking';
			sx.t = game.SX_BREAK;
			game.freezeTable();
			sx.face = game.SX && Pinball.SX ? Pinball.SX.FACE_HITS : 4;
			sx.open = Pinball.SX.OPEN_HITS;
			sx.outer = Pinball.SX.OUTER_HITS;
			sx.inner = Pinball.SX.INNER_HITS;
			sx.rO = 0; sx.rI = 0;
			game.talk('ADMIN - ONE SHOT FROM THE QUEEN', 2.6);
		});

		/* Drops into the Chambers with her exit open and both court still
		   standing, so shooting the hole plays the rematch and her scare. */
		document.addEventListener('keydown', function (e) {
			if (e.key !== '6') return;
			e.preventDefault();
			if (!game.qnAdmitExit) { game.talk('ADMIN - NO CHAMBER IN THIS BUILD', 2.4); return; }
			if (window.PBArt) { window.PBArt.need('queen'); window.PBArt.need('scare'); }
			game.markCheat('queen');
			game.qnAdmitExit();
		});

		document.addEventListener('keydown', function (e) {
			if (e.key !== '4') return;
			e.preventDefault();
			var T = Pinball.T;
			if (!game.balls.length) return;
			var b = game.balls[0];
			/*
			 * ONTO THE VAULT, NOT INTO ITS NEST.
			 *
			 * This used to fire the ball up the climb column at 12.3,
			 * which is the arrival a real climb makes -- and from there
			 * it flies straight into the bumper nest and lands the last
			 * core hit within a third of a second, before the raid's
			 * other two balls have even fed in. "It's still not waiting
			 * for a multiball warden kill for the transition."
			 *
			 * So it arrives ABOVE THE BATS instead, with the crypt
			 * sealed around it and the Warden one hit short. The kill is
			 * the player's shot to take, with three balls on the floor,
			 * which is the thing the chamber is supposed to open on.
			 */
			b.setPosition(planck.Vec2(T.W / 2 - 0.9, 2 * T.PITCH + 4.40));
			b.setLinearVelocity(planck.Vec2(2.6, -2.0));
			b.setActive(true);
			game.floor = 2;
			game.bestFloor = Math.max(game.bestFloor || 0, 2);
			b._played = 1;
			b._servedOn = -1;
			b._spireServedOn = -1;
			/* The raid, as a qualified kill would have started it: sealed
			   floor, three balls, jackpot ladder reset. Called rather than
			   re-implemented, so this cannot drift from the real path. */
			game.locks = 0;
			game.lockLit = false;
			game.wardenLock = false;
			/*
			 * DOWN TO ONE BALL FIRST.
			 *
			 * startArena() refuses to seal a floor that already has a
			 * raid's worth of balls on it, which is right in play and
			 * wrong here: coming back from the chamber hands you three,
			 * so pressing 4 a second time did nothing at all and the
			 * one thing a boss key has to be is repeatable.
			 */
			while (game.balls.length > 1) {
				var ex = game.balls.pop();
				game.world.destroyBody(ex);
				if (ex === game.ball) game.ball = null;
			}
			game.multiball = false;
			if (!game.arena) game.startArena();
			/*
			 * ONE HIT SHORT, NOT STRAIGHT IN.
			 *
			 * It briefly opened the chamber itself, which skipped the
			 * thing most worth watching: "pressing 4 is transitioning
			 * directly to the boss instead of waiting for the warden
			 * kill." The kill IS the transition -- the freeze, the
			 * shake, the fade out of the crypt -- and a key that jumps
			 * past it tests everything except the part being tested.
			 *
			 * So the raid is sealed, the Warden is left at seven of
			 * eight, and the ball lands the last one down the real path.
			 */
			game.wardenHits = game.SKULL_HP - 1;
			game.talk('ADMIN - ONE HIT FROM THE BOSS', 2.4);
			game.markCheat('boss');
		});

		document.addEventListener('keydown', function (e) {
			if (e.key !== '1' && e.key !== '2' && e.key !== '3') return;
			var d = parseInt(e.key, 10) - 1;
			var T = Pinball.T;
			if (!game.balls.length) return;
			var b = game.balls[0];
			/*
			 * IT MIRRORS A REAL CLIMB, measured rather than guessed.
			 * A ball arriving on a floor by the kicker enters the
			 * column at local y 0.59, dead centre, doing 12.3 upward
			 * -- so that is what this does. The first version dropped
			 * it in at 4 and it simply fell back: "doesn't have
			 * enough ball velocity to mirror jumping between levels."
			 */
			b.setPosition(planck.Vec2(T.W / 2, d * T.PITCH + 0.59));
			b.setLinearVelocity(planck.Vec2(0, 12.3));
			b.setActive(true);
			game.floor = d;
			/*
			 * AND IT ARRIVES UNPLAYED, which is what makes the mouth
			 * saucer catch and serve it the way it would after a real
			 * climb. Marking it played on the new floor skipped that
			 * entirely and tested a state the game never reaches.
			 */
			b._played = d - 1;
			b._servedOn = -1;
			b._spireServedOn = -1;
			game.talk('ADMIN - DECK ' + (d + 1), 1.6);
			/* AND THE RUN STOPS COUNTING. Putting a ball on deck three
			   without climbing to it is the whole point of this key, and
			   the same reason the score cannot go on the board next to
			   one that climbed. See markCheat. */
			game.markCheat('deck ' + (d + 1));
		});
	}

	/* Warm the bat and ball sprites so the first frames are not the
	   fallback. They decode from data URLs, which is fast but not
	   instant, and drawFlipper falls through to the drawn version
	   until they are ready. */
	if (window.PBSprite) PBSprite.preload();

	game.newGame();
	window.PB = game;            /* a handle for driving it in a test */

	/*
	 * THE SOUNDTRACK. Two tracks, one picked at random when the game
	 * starts, then strict alternation for as long as you keep playing.
	 *
	 * ONE Audio ELEMENT, NOT TWO. Swapping .src on a single element is
	 * what lets the alternation run forever without accumulating a
	 * decoder per track, and it means there is exactly one thing for
	 * the mute button to own.
	 *
	 * IT STARTS ON THE SAME GESTURE THAT UNLOCKS THE SOUND EFFECTS.
	 * Mobile Safari will not play audio that no human asked for, and
	 * the engine already has a hardened unlock for exactly this -- a
	 * one-shot listener on click, touchend and keydown. Hooking the
	 * music to its own listener would be a second chance to get that
	 * wrong, so it rides the one that is already proven.
	 *
	 * It follows PBAudio.mute, because a player who silences the table
	 * means the whole table.
	 */
	(function () {
		/*
		 * SUBTERRANEAN ACCESS I AND II, which replace Pinball of the
		 * Damned and Pinball of the Dead. Those two were written for
		 * the 16-bit board and read as chiptune beside the art the
		 * table has now, the same objection that rebuilt every sound
		 * effect in pinball-audio.js. The originals are kept in
		 * audio/tracks/archive/ rather than deleted.
		 *
		 * I runs 3:16 and II runs 3:48, so a game that goes the
		 * distance hears both.
		 */
		var TRACKS = ['audio/tracks/Subterranean%20Access%20I.mp3',
		              'audio/tracks/Subterranean%20Access%20II.mp3'];
		var i = Math.random() < 0.5 ? 0 : 1;   /* the random pick, once */
		var el = new Audio();
		el.preload = 'auto';
		/*
		 * THE MUSIC SITS AT THE SAME LEVEL AS THE EFFECTS. "The sound
		 * fx should be at the same volume as the music. That way it
		 * all blends together."
		 *
		 * It was at 0.42 against an effects master of 0.80, so the
		 * table was playing roughly twice as loud as what it was
		 * playing over.
		 *
		 * 0.78 was the first answer and it was not enough -- "it feels
		 * like the sound fx are still louder than the music" -- so the
		 * rest came off the effects instead. See SFX_MIX. The reason
		 * the music could not simply come up further is in the
		 * measurement: both tracks peak at 0.58, so 0.92 is about all
		 * there is before a loud bar clips, and at that the bed sits
		 * at -17.3 dBFS out.
		 *
		 * AND IT FOLLOWS THE VOLUME SLIDER, not just the mute. Two
		 * things at the same level have to stay at the same level, or
		 * the first turn of the knob undoes it. MUSIC_MIX is the ratio
		 * between them and the slider scales both.
		 */
		var MUSIC_MIX = 0.92;

		/*
		 * MUSIC HAS ITS OWN LEVEL NOW, on top of the mix ratio.
		 *
		 * The two used to move together on one slider, on the reasoning
		 * that "two things at the same level have to stay at the same
		 * level". That is right about the DEFAULT and wrong as the only
		 * option: the reason somebody reaches for audio controls in a
		 * pinball game is usually to keep the table and lose the
		 * soundtrack, or the other way round, and one knob cannot do
		 * either.
		 *
		 * So MUSIC_MIX stays as the ratio the mix was balanced at, and
		 * pbMusicVol is a multiplier on top of it, defaulting to 1 --
		 * which leaves a player who never touches it exactly where the
		 * measurement put them. Its own key, not the platform's shared
		 * sfx keys, because muting a soundtrack here says nothing about
		 * Skull Swap.
		 */
		var MUSIC_KEY = 'pb-music-vol', pbMusicVol = 1;
		try {
			var mv = localStorage.getItem(MUSIC_KEY);
			if (mv !== null && !isNaN(parseFloat(mv))) pbMusicVol = Math.max(0, Math.min(1, parseFloat(mv)));
		} catch (e) {}
		function musicLevel() {
			var v = (window.PBAudio && PBAudio.volume) ? PBAudio.volume() : 1;
			return MUSIC_MIX * (isNaN(v) ? 1 : v) * pbMusicVol;
		}
		window.pbSetMusicVol = function (x) {
			pbMusicVol = Math.max(0, Math.min(1, parseFloat(x) || 0));
			try { localStorage.setItem(MUSIC_KEY, String(pbMusicVol)); } catch (e) {}
			el.volume = musicLevel();
			/* Zero is a stop, not a silent track: a media element left
			   playing at zero still holds the audio session, which is the
			   thing iOS kills a backgrounded game for. */
			if (pbMusicVol === 0) { el.pause(); }
			else if (el.paused && !pausedByGame && window.PBAudio && !PBAudio.muted() && el.src) {
				el.play().catch(function () {});
			}
		};
		window.pbGetMusicVol = function () { return pbMusicVol; };

		/*
		 * PAUSE STOPS THE SOUNDTRACK TOO.
		 *
		 * The element has its own clock and knows nothing about the
		 * simulation, so freezing the table left the music running --
		 * which is not a paused game, it is a game that went quiet in one
		 * direction while the bed carried on.
		 *
		 * PAUSED, NOT SILENCED. The same reasoning the mute already
		 * follows: a track dropped to zero still holds the audio session,
		 * and a volume that something else later restores is how a track
		 * comes back at full blast in the wrong moment.
		 *
		 * Coming back checks the two things that legitimately keep it
		 * quiet -- the platform mute and a music slider at zero -- so
		 * resuming never overrides a choice the player made.
		 */
		var pausedByGame = false;
		window.pbOnPause = function (on) {
			pausedByGame = !!on;
			if (pausedByGame) { el.pause(); return; }
			if (window.PBAudio && PBAudio.muted()) return;
			if (pbMusicVol <= 0) return;
			if (!el.src) el.src = TRACKS[i];
			el.play().catch(function () {});
		};
		el.volume = musicLevel();
		el.addEventListener('ended', function () {
			i = 1 - i;                          /* and strict alternation after */
			el.src = TRACKS[i];
			el.play().catch(function () {});
		});
		/*
		 * IT KEEPS TRYING TOO, for the same reason the effects unlock
		 * does -- and this one had the worse version of the bug.
		 *
		 * "I don't think I've ever heard the new backtracks in mobile."
		 *
		 * It bailed on `if (el.src) return`, so the FIRST gesture was
		 * the only attempt this page would ever make. On iOS that first
		 * play() is rejected often: the gesture gets consumed, or the
		 * element has not been primed, or Web Audio takes the audio
		 * session out from under it in the same tick. Rejected once and
		 * the soundtrack was gone for the session with the promise
		 * swallowed by an empty catch.
		 *
		 * Now the handler stays bound and retries on every gesture
		 * until the element is genuinely playing, and it unbinds on the
		 * element's own `playing` event rather than on its own
		 * optimism.
		 */
		var musicOn = false;
		function start() {
			if (musicOn) return;
			if (window.PBAudio && PBAudio.muted()) return;   /* started muted: wait */
			if (!el.src) el.src = TRACKS[i];
			el.play().catch(function () {});
		}
		el.addEventListener('playing', function () {
			if (musicOn) return;
			musicOn = true;
			GESTURES.forEach(function (e) {
				document.removeEventListener(e, start, true);
			});
		});
		/*
		 * AND THE MUSIC GOES FIRST IN THE GESTURE, which is an iOS
		 * ordering rule rather than a preference: resuming an
		 * AudioContext claims the audio session, and a media element
		 * asked to start in the same tick afterwards can be handed an
		 * interrupted one. Starting the element first and the context
		 * second gets both.
		 */
		GESTURES.forEach(function (e) {
			document.addEventListener(e, start, true);
		});
		if (window.PBAudio) {
			var wasMuted = PBAudio.muted(), wasVol = -1;
			setInterval(function () {
				/* The slider moves both, so the two stay in the
				   relationship the mix was set at. */
				var nv = musicLevel();
				if (nv !== wasVol) { wasVol = nv; el.volume = nv; }
				var m = PBAudio.muted();
				if (m === wasMuted) return;
				wasMuted = m;
				/* Pause and resume, never volume: a muted-then-unmuted
				   track should pick up where it was, and a volume of
				   zero that something else later restores is how a
				   track comes back at full blast. */
				if (m) { el.pause(); return; }
				/* NOT WHILE THE GAME IS PAUSED. Unmuting during a pause
				   would start the bed over a frozen table, and this
				   watcher runs on a timer that knows nothing about it. */
				if (pausedByGame) return;
				if (!el.src) el.src = TRACKS[i];
				el.play().catch(function () {});
			}, 400);
		}
		window.PBMusic = el;        /* a handle, same as window.PB */
	})();

	var $score = document.getElementById('pb-score');
	var $ball  = document.getElementById('pb-ball');
	var $say   = document.getElementById('pb-say');
	/* S K U L L -- the fifth is keyed L2 in the engine because there are
	   two of them and it has to tell them apart. It prints as L. */
	var SKULL_KEYS = ['S', 'K', 'U', 'L', 'L2'];
	var $skullRow = document.getElementById('pb-skull');
	var skullCells = SKULL_KEYS.map(function (k) {
		var b = document.createElement('b');
		b.textContent = k.charAt(0);
		$skullRow.appendChild(b);
		return b;
	});
	var lastSkull = '';
	var $mult  = document.getElementById('pb-mult');
	var $deck  = document.getElementById('pb-deck');
	var $goal  = document.getElementById('pb-goal');
	var $pl    = document.getElementById('pb-plunge');
	var $over  = document.getElementById('pb-over');
	var $final = document.getElementById('pb-final');
	var $time  = document.getElementById('pb-time');

	/*
	 * THE EYE. After the Queen falls, the table plays one short clip and
	 * then returns the balls to the Warden as it always has. The table is
	 * held for the clip (game.cutscene gates the frame loop), so nothing
	 * moves under it. Any tap or key skips it, and a clip that will not
	 * load ends at once rather than leaving the table frozen.
	 */
	var EYE_SRC = 'images/sarcophagus/eyeball.mp4';
	var $eye  = document.getElementById('pb-eye');
	var $eyeV = document.getElementById('pb-eye-v');
	function eyeKey(e) {
		if (e.key === 'Escape' || e.key === ' ' || e.key === 'Enter') {
			e.preventDefault();
			eyeEnd();
		}
	}
	function eyeEnd() {
		if ($eye.hidden) return;
		$eyeV.pause();
		$eyeV.onended = null;
		$eyeV.onerror = null;
		$eyeV.removeAttribute('src');
		$eyeV.load();
		$eye.hidden = true;
		game.cutscene = false;
		document.removeEventListener('keydown', eyeKey);
		if (!game.paused() && window.pbOnPause) pbOnPause(false);
	}
	function eyePlay() {
		game.cutscene = true;
		if (window.pbOnPause) pbOnPause(true);
		$eye.hidden = false;
		$eyeV.onended = eyeEnd;
		$eyeV.onerror = eyeEnd;
		$eyeV.src = EYE_SRC;
		document.addEventListener('keydown', eyeKey);
		var p = $eyeV.play();
		if (p && p.catch) p.catch(function () {
			$eyeV.muted = true;
			var q = $eyeV.play();
			if (q && q.catch) q.catch(eyeEnd);
		});
	}
	$eye.addEventListener('click', eyeEnd);
	var $eyePreview = document.getElementById('pb-eye-preview');
	if ($eyePreview) $eyePreview.addEventListener('click', function () {
		this.blur();
		if ($eye.hidden) eyePlay();
	});

	/* mm:ss, or h:mm:ss once a game runs past the hour -- which they now
	   do. The same shape sarcophagusDuration() prints on the board and in
	   the Discord post, so one game never reads two ways. */
	function clockText(secs) {
		secs = Math.max(0, Math.round(secs || 0));
		var h = Math.floor(secs / 3600), m = Math.floor((secs % 3600) / 60), s = secs % 60;
		var mm = (h && m < 10 ? '0' : '') + m;
		return (h ? h + ':' : '') + mm + ':' + (s < 10 ? '0' : '') + s;
	}

	/* The HUD is written from the game, never the other way round. */
	var lastScore = -1, lastBall = -1, lastSay = '', lastMult = -1, lastDeck = -1, lastGoal = null;
	game.onSay = function (t) { game.say = t; game.sayAt = performance.now(); };

	var origDraw = view.draw.bind(view);
	view.draw = function () {
		origDraw();
		if (game.score !== lastScore) {
			lastScore = game.score;
			$score.textContent = game.score.toLocaleString();
		}
		if (game.ballNo !== lastBall) { lastBall = game.ballNo; $ball.textContent = game.ballNo; }
		if (game.playMult !== lastMult) { lastMult = game.playMult; $mult.textContent = game.playMult + 'x'; }
		/* The FLOOR the player is scoring at, not the camera's deck --
		   they are the same most of the time and differ exactly when it
		   matters, mid-climb and mid-fall. */
		var fl = game.floor || 0;
		if (fl !== lastDeck) {
			lastDeck = fl;
			/* The chamber is not a deck and has no floor multiplier -- it
			   is named instead, because "4 x?" says nothing and the one
			   room on this table with a name should use it. */
			/* Neither chamber is a deck and neither has a floor multiplier,
			   so they are named instead -- and named APART, because
			   "BOSS" over two different rooms is the readout telling you
			   less the further you get. */
			$deck.textContent = (fl >= 4) ? 'QUEEN'
			                  : (fl === 3) ? 'OPHAN'
			                  : (fl + 1) + '  x' + [1, 2, 3][fl];
		}
		$pl.style.width = (game.ready ? game.plunger * 100 : 0) + '%';
		/* Not a second copy of the goal line. At rest that read
		   "HOLD TO PULL THE PLUNGER" over "PULL BACK AND RELEASE",
		   which is one instruction using two of the five rows the
		   backglass has. */
		var say = game.say || '';
		if (say !== lastSay) { lastSay = say; $say.textContent = say; }
		var gl = game.goal ? game.goal() : '';
		if (gl !== lastGoal) { lastGoal = gl; $goal.textContent = gl; }
		/* One string compared per frame, five class writes only when it
		   actually changes -- the same shape as every other readout here. */
		var held = game.letters || {}, sig = '';
		for (var si = 0; si < SKULL_KEYS.length; si++) sig += held[SKULL_KEYS[si]] ? '1' : '0';
		if (sig !== lastSkull) {
			lastSkull = sig;
			for (si = 0; si < skullCells.length; si++) {
				skullCells[si].className = (sig.charAt(si) === '1') ? 'on' : '';
			}
		}
		if (game.eyeball) {
			game.eyeball = false;
			eyePlay();
		}
		if (game.over && $over.hidden) {
			$over.hidden = false;
			$final.textContent = game.score.toLocaleString();
			if ($time) $time.textContent = clockText(game.clock) + ' at the table';
			shareLink(game);
			bank(game);
			/* The run is finished and banked, so there is nothing left to
			   recover. Leaving it would offer a resume into a game that
			   has already been paid for. */
			dropRun();
		}
	};

	/*
	 * BANKING A GAME, once, after the card is already up.
	 *
	 * The player is looking at their score before this fires and the
	 * game is over either way -- so nothing here is allowed to block,
	 * throw, or change what is on screen except by adding a line about
	 * CARBON. A failure is silence, not an error: the one thing worse
	 * than not being paid is being told about it on the game-over card.
	 *
	 * ONE SUBMISSION PER GAME, guarded twice. `banked` stops a second
	 * call inside this page, and the token stops a retried request
	 * being counted twice on the server -- a flaky connection firing
	 * the same fetch twice is the case that needs the second guard,
	 * and the session cannot see the first one from here.
	 */
	/*
	 * THE SHARE, pre-filled with the game that just ended.
	 *
	 * X's public Web Intent composer: free, no API, no OAuth and nothing
	 * uploaded per post. url= points at sarcophagusgame.php rather than
	 * at this page, because that is the one carrying og:image and
	 * twitter:card -- so the three playfields render as a large card on
	 * the strength of the link alone. @skulliance is tagged so the main
	 * account sees it.
	 *
	 * BUILT FROM WHAT THE PLAYER DID, not a fixed sentence. The floor
	 * reached and a Warden felled are the two things worth bragging
	 * about that a score alone does not say.
	 */
	var $share = document.getElementById('pb-share');
	var FLOORS = ['THE PIT', 'THE CRYPT', 'THE VAULT', 'THE OSSUARY', 'THE CHAMBERS'];
	function shareLink(g) {
		if (!$share) return;
		var score = Math.round(g.score || 0);
		var fl    = FLOORS[Math.max(0, Math.min(4, g.bestFloor || 0))];
		var body  = 'I scored ' + score.toLocaleString() + ' on SARCOPHAGUS'
		          + ' and got as deep as ' + fl + '.';
		if (g.wardenRage > 0) {
			body += '\n\n' + g.wardenRage + ' Warden'
			      + (g.wardenRage === 1 ? '' : 's') + ' down.';
		}
		/* Only once it is worth saying. Five minutes is a game; half an
		   hour is a sitting, and that is the part worth boasting about. */
		if ((g.clock || 0) >= 900) {
			body += '\n' + clockText(g.clock) + ' at the table.';
		}
		body += '\n\nThree-deck pinball on Skulliance\n\n@skulliance';
		$share.href = 'https://x.com/intent/post?text=' + encodeURIComponent(body)
		            + '&url=' + encodeURIComponent('https://skulliance.io/staking/sarcophagusgame.php');
	}

	var $carbon = document.getElementById('pb-carbon');
	var banked = false;
	function bank(g) {
		if (banked) return;
		banked = true;
		/*
		 * AN ADMIN RUN IS NOT SAVED AT ALL.
		 *
		 * Not sent and rejected -- not sent. The deck keys exist to reach
		 * floor three in ten seconds, so a run that used one is not
		 * comparable to one that climbed, and the only place that can
		 * know is here: the server is handed a score and has no way to
		 * tell how it was reached.
		 *
		 * It still says so. The card going quiet after a long game is the
		 * report that cost us an afternoon of instrumenting this page.
		 */
		if (g.cheated) {
			$carbon.textContent = 'ADMIN RUN - NOT COUNTED';
			$carbon.classList.add('pb-no');
			return;
		}
		var body = new URLSearchParams({
			score:   Math.round(g.score || 0),
			balls:   g.ballsPerGame || 0,
			floor:   g.bestFloor || 0,
			skulls:  g.skulls || 0,
			raids:   g.raidLevel || 0,
			wardens: g.wardenRage || 0,
			secs:    Math.round(g.clock || 0),
			token:   String(Date.now()) + '-' + Math.random().toString(36).slice(2)
		});
		fetch('ajax/sarcophagus-finalize.php', {
			method: 'POST', credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		}).then(function (r) { return r.json(); }).then(function (d) {
			/*
			 * A GAME THAT DID NOT COUNT SAYS SO. It used to return here in
			 * silence, which is right for a server that fell over and wrong
			 * for a rule the player can do something about -- and it is how
			 * "I played and I am not on the leaderboard" became a report
			 * neither of us could explain without instrumenting the page.
			 * Still quiet in tone: one dim line, no apology, no error.
			 */
			if (!d || !d.ok) {
				if (d && d.why === 'signed out') {
					$carbon.textContent = 'SIGNED OUT - NOT COUNTED';
					$carbon.classList.add('pb-no');
				} else if (d && d.why && d.why !== 'already saved') {
					$carbon.textContent = 'NOT COUNTED - ' + String(d.why).toUpperCase();
					$carbon.classList.add('pb-no');
				}
				return;
			}
			$carbon.classList.remove('pb-no');
			$carbon.textContent = (d.best ? 'NEW BEST  ' : '')
				+ '+' + Number(d.carbon).toLocaleString() + ' CARBON';
			if (d.best) { $carbon.classList.add('pb-best'); }
			else        { $carbon.classList.remove('pb-best'); }
			/*
			 * AND THE TRAIT, through the platform's own endpoint rather
			 * than from the game's save. That one call carries the daily
			 * cap of three, the qualifying floor, the band the score
			 * reached and whichever trait category Sarcophagus is paying
			 * today -- none of which this page should be deciding.
			 */
			return fetch('ajax/dhc-claim-drop.php', {
				method: 'POST', credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: new URLSearchParams({ game: 'sarcophagus', value: Math.round(g.score || 0) }).toString()
			}).then(function (r) { return r.json(); }).then(function (t) {
				/*
				 * AND WHY NO TRAIT, when there was none. A game can be saved
				 * and paid and still drop nothing -- under the score floor,
				 * or three already claimed today -- and the card said the
				 * same thing in both cases as it did when a trait DID land,
				 * which is nothing at all. Same lesson as the save above:
				 * a rule the player can act on is worth a line.
				 */
				if (!t || t.ok) return;
				if (t.why === 'below the threshold' && t.floor) {
					$carbon.textContent += '  -  NO TRAIT UNDER ' + Number(t.floor).toLocaleString();
				} else if (t.why === 'daily limit reached') {
					$carbon.textContent += '  -  TRAITS DONE FOR TODAY';
				}
			});
		}).catch(function () { /* banked or not, the game is over either way */ });
	}

	document.getElementById('pb-again').addEventListener('click', function () {
		$over.hidden = true;
		$carbon.textContent = '';
		$carbon.classList.remove('pb-best');
		$carbon.classList.remove('pb-no');
		dropRun();                      /* a new game is not a recovered one */
		banked = false;                 /* a new game is a new submission */
		lastScore = -1; lastBall = -1; lastMult = -1; lastDeck = -1;
		game.newGame();
	});

	/*
	 * THE FIT. Measure once the layout has settled, and again whenever
	 * the window changes shape -- which on a phone includes the URL
	 * bar collapsing, hence visualViewport as well as resize.
	 *
	 * It measures the wrap's own distance from the top of the document
	 * rather than assuming a navbar height, so it is correct whether
	 * the nav is fixed, in flow, or absent.
	 */
	var wrap = document.querySelector('.pb-wrap'), cab = document.querySelector('.pb-cab');
	function fit() {
		if (!wrap || !cab) return;
		if (window.innerWidth > 700) {
			/*
			 * ON A DESKTOP THE TABLE FILLS THE HEIGHT, AND IT LANDS ON
			 * AN EXACT MULTIPLE OF THE ART.
			 *
			 * It used to clear everything here and fall back to a
			 * 430px cap, so a 2000px window showed a narrow column
			 * using a third of the screen: "it doesn't translate well
			 * to a browser view and taking up the full height."
			 *
			 * The blur is the same problem one step down. The board is
			 * 192x288 of pixel art, and at ANY fractional scale each
			 * art pixel lands across a non-integer number of screen
			 * pixels, so the browser resamples and softens it. There
			 * is no filter that fixes that and no upscaling the source
			 * -- the art IS 192x288. What fixes it is choosing a size
			 * the art divides into exactly.
			 *
			 * So: find the largest whole number of screen pixels per
			 * art pixel that fits the available height, and size the
			 * cabinet to exactly that. Every art pixel becomes a clean
			 * square block of k device pixels, the canvas backing
			 * store comes out at exactly k x 192 so the renderer's own
			 * blit is 1:1 as well, and nothing is resampled anywhere
			 * in the chain.
			 */
			wrap.style.removeProperty('--pb-fit');
			cab.style.marginLeft = ''; cab.style.marginRight = '';
			cv.style.marginLeft = '';          /* the phone branch centres it */
			var bo0 = document.querySelector('.pb-bottom');
			if (bo0) bo0.style.marginTop = '';  /* and overlaps the apron */
			var gr0 = document.getElementById('pb-goal');
			if (gr0) gr0.style.display = '';    /* and hides the goal line */
			var dpr = Math.min(window.devicePixelRatio || 1, 2);
			var rd = wrap.getBoundingClientRect();
			var topd = rd.top + (window.scrollY || window.pageYOffset || 0);
			var glass = document.querySelector('.pb-glass');
			var botd = document.querySelector('.pb-bottom');
			/* the cabinet's own furniture, measured rather than guessed */
			var chrome = (glass ? glass.offsetHeight : 0) + (botd ? botd.offsetHeight : 0);
			var availH = Math.max(288, window.innerHeight - topd - chrome - 30);
			var availW = Math.min(rd.width || 760, 760);
			/* Fill the height. The integer-multiple version of this
			   was exact but its steps are a whole art pixel tall --
			   288, 576, 864 at dpr 1 -- so it undershot a 1200px
			   window by hundreds of pixels to stay exact. With
			   nearest-neighbour upscaling the exactness is not needed:
			   every size is crisp, so take the size that fits. */
			var boardH = Math.min(availH, 288 * 5);
			var boardW = boardH * 192 / 288;
			if (boardW > availW) { boardW = availW; boardH = boardW * 288 / 192; }
			cab.style.maxWidth = 'none';
			cab.style.width = Math.round(boardW) + 'px';
			cv.style.width = Math.round(boardW) + 'px';
			cv.style.height = Math.round(boardH) + 'px';
			view.resize(); return;
		}
		/* Narrow screens keep the full-width bleed: at a phone's pixel
		   ratio the integer multiple is within a couple of per cent of
		   the screen anyway, and the edge-to-edge board was asked for
		   explicitly. */
		cab.style.maxWidth = '';
		wrap.style.removeProperty('--pb-fit');
		var r = wrap.getBoundingClientRect();
		var top = r.top + (window.scrollY || window.pageYOffset || 0);
		var vh = (window.visualViewport && window.visualViewport.height) || window.innerHeight;
		var avail = Math.max(320, vh - top - 8);

		/*
		 * THE BOARD YIELDS, NOT THE APRON. "Plunger bar is covered by
		 * the Safari URL bar in iPhone again."
		 *
		 * Again, because the last fix tightened the rows inside the
		 * backglass and the machined frame then put 34px back. Taking
		 * it out of the rows a second time would just leave the next
		 * change to spend it, so this stops being a budget and becomes
		 * an ORDER: the cabinet's furniture is measured first, and the
		 * playfield gets whatever is left.
		 *
		 * The board is 2:3 and must stay 2:3 -- a squashed board puts
		 * every one of today's registration measurements out at once
		 * -- so when the height has to come down the width comes with
		 * it and the cabinet centres what remains. Full-bleed is kept
		 * wherever it fits, which on most phones is still everywhere.
		 *
		 * Measured off visualViewport, which is the only height on iOS
		 * that excludes the URL bar, and with 10px of slack because
		 * that bar animates.
		 */
		var cw0 = document.documentElement.clientWidth;
		var gl = document.querySelector('.pb-glass');
		var bo = document.querySelector('.pb-bottom');
		if (bo) bo.style.marginTop = '';
		var furniture = (gl ? gl.offsetHeight : 0) + (bo ? bo.offsetHeight : 0);
		var room = vh - top - furniture - 6;
		var bw = cw0, bh = cw0 * 1152 / 768;

		/*
		 * THE BOARD IS FULL WIDTH AND THE APRON COVERS WHAT IT HAS TO.
		 *
		 * "Shrinking the game to accommodate the mobile screen fit
		 * isn't the way to go. I feel like the game needs to be the
		 * full horizontal width."
		 *
		 * Full width fixes the height at 1.5x the screen, which on a
		 * phone with a URL bar is about 60px more than there is. The
		 * previous answer took it off the width; this one takes it off
		 * the BOTTOM OF THE BOARD, which is what a real cabinet does --
		 * the apron is a physical plate screwed over the lower end of
		 * the playfield, and nobody has ever thought the playfield was
		 * smaller for it.
		 *
		 * It is free down there, and that is measured rather than
		 * hoped: the shooter lane's floor sits at buffer row 1106 and
		 * a ball waiting on the plunger is centred at 1089, so
		 * everything below 1106 of 1152 is cabinet edge with no
		 * geometry and no ball in it. 4% is 46 rows -- exactly that
		 * strip, and not a pixel of the lane the owner just had moved
		 * into view.
		 *
		 * Only if 4% is still not enough does the width give way, and
		 * on any phone that reaches a URL bar it never is.
		 */
		var goalRow = document.getElementById('pb-goal');
		if (goalRow) goalRow.style.display = '';
		var lap = 0;
		if (bh > room) lap = Math.min(bh * 0.04, bh - room);

		/*
		 * AND IF 4% IS STILL NOT ENOUGH, THE GOAL LINE GOES FIRST.
		 *
		 * It is the standing instruction -- "SHOOT THE SKULL" -- and
		 * it is the one row in the backglass that repeats something
		 * the player already knows by the second ball. Spending it
		 * buys back its own height plus its margin, and losing it
		 * costs a reminder. Shrinking the board costs the feel of the
		 * game, which is what this whole change is about.
		 */
		if (goalRow && bh - lap > room) {
			goalRow.style.display = 'none';
			furniture = (gl ? gl.offsetHeight : 0) + (bo ? bo.offsetHeight : 0);
			room = vh - top - furniture - 6;
			if (bh > room) lap = Math.min(bh * 0.04, bh - room);
		}

		/* Only now, and only on a screen short enough that neither of
		   those was enough, does the width give way. */
		if (room > 160 && bh - lap > room) {
			bh = room + lap;
			bw = bh * 768 / 1152;
			lap = Math.min(lap, bh * 0.04);
		}
		if (bo && lap > 0.5) bo.style.marginTop = (-Math.round(lap)) + 'px';
		cv.style.width = Math.round(bw) + 'px';
		cv.style.height = Math.round(bh) + 'px';
		cv.style.display = 'block';
		/* auto, not a computed offset. The board only ever ends up
		   narrower than the cabinet when the apron needs the room, and
		   centring it is then the browser's job -- an arithmetic
		   centre is one more number that can disagree with the
		   layout, which is exactly what went wrong one line below. */
		cv.style.marginLeft = 'auto';
		cv.style.marginRight = 'auto';
		/* Only ever a FLOOR for the wrap, never a cap on the cabinet:
		   the table is full width now, so its height is whatever that
		   width implies, and this just centres it in what is left. */
		wrap.style.setProperty('--pb-fit', avail + 'px');
		/*
		 * THE FULL-WIDTH BLEED, CORRECTED AGAINST ITSELF.
		 *
		 * "Why is everything aligned left on mobile with a gap on the
		 * left?" Because this pulled the cabinet left by the WRAP's
		 * left edge -- and .pb-wrap is a centred flex container, so it
		 * had already placed a viewport-wide child centred and
		 * overflowing equally on both sides. The offset was a second
		 * correction applied on top of a correct one.
		 *
		 * There is no arithmetic that is safe here, because the answer
		 * depends on every ancestor's padding and on how flex resolves
		 * an item wider than its line. So it does not do arithmetic:
		 * it lays the cabinet out at full width with no offset, asks
		 * the browser where that actually landed, and shifts it by
		 * exactly that. One forced reflow per resize, and it cannot be
		 * wrong by construction.
		 */
		var cw = document.documentElement.clientWidth;
		cab.style.width = cw + 'px';
		cab.style.marginLeft = '0px';
		cab.style.marginRight = '0px';
		var cr = cab.getBoundingClientRect();
		if (Math.abs(cr.left) > 0.5) cab.style.marginLeft = (-cr.left) + 'px';
		view.resize();
	}
	fit();
	window.addEventListener('resize', fit);
	window.addEventListener('orientationchange', fit);
	if (window.visualViewport) window.visualViewport.addEventListener('resize', fit);
	/* One more after the fonts and the navbar have settled, or the
	   first measurement is taken against a layout that then moves. */
	window.addEventListener('load', function () {
		setTimeout(function () { fit(); if (wrap) wrap.classList.add('pb-ready'); }, 60);
	});
	setTimeout(function () { if (wrap) wrap.classList.add('pb-ready'); }, 1500);

	pinballRun(game, view);
})();
</script>
</html>
