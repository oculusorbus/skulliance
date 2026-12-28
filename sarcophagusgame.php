<?php
// SARCOPHAGUS MARKETING PAGE -- public, deliberately session-independent.
//
// Same split skullracergame.php / cryptcrawlgame.php / cryptconquestgame.php
// already use: the *game.php file is the public front door you can hand to
// anyone, and the bare game beside it is the thing you actually play. Here
// that is pinball.php, which is itself public -- it carries no login gate --
// so this page is a front door rather than a wall.
//
// INCLUDES NOTHING but the favicon head, the same as the racer's landing.
// There is no dynamic content on this page at all: nothing here can be
// affected by a visitor's session, login state or game state, and nothing
// can fail if the database is down. The same bytes render for everyone.
//
// THE CTA IS A RELATIVE LINK, on purpose. The login cookie on this platform
// is host-only (no domain param), so www.skulliance.io and skulliance.io do
// NOT share a session -- hardcoding either host here would quietly sign a
// visitor out of the game they just clicked into.
//
// THE ART IS THE BOARD ITSELF. The three screenshots are each deck's plate
// decoded out of pinball-plate.js, which is the same data the game draws
// from, so what sells the game is the game rather than a painting of it.
$sa_canonical = 'https://www.skulliance.io/staking/sarcophagusgame.php';
$sa_img       = 'https://www.skulliance.io/staking/images/sarcophagus/';
$sa_og_image  = $sa_img . 'og.webp';
$sa_title     = 'Sarcophagus - Free Browser Pinball Game, Three Stacked Playfields | Skulliance';
$sa_desc      = 'Play Sarcophagus free - a three-deck pinball table in your browser. Climb from the Pit to the Crypt to the Vault, spell SKULL to light the lock, beat the Warden, and chase a weekly CARBON leaderboard. Works on mobile, tablet and desktop. No download, no signup.';
$sa_short     = 'A free browser pinball table with three stacked playfields, a boss on the top floor and a weekly CARBON leaderboard. Climb, or stay in the Pit and lose the ball.';
?>
<!doctype html>
<html lang="en">
<head>
<?php include __DIR__ . '/lib/favicon-head.php'; ?>
<title><?php echo htmlspecialchars($sa_title); ?></title>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="description" content="<?php echo htmlspecialchars($sa_desc); ?>">
<meta name="keywords" content="free pinball game, browser pinball, online pinball, no download pinball, multi level pinball, 3 deck pinball table, mobile pinball game, biomechanical pinball, physics pinball game">
<meta name="theme-color" content="#0b0a09">
<meta name="robots" content="index,follow,max-image-preview:large,max-snippet:-1">
<link rel="canonical" href="<?php echo $sa_canonical; ?>">

<!-- OpenGraph -->
<meta property="og:type" content="website">
<meta property="og:site_name" content="Skulliance">
<meta property="og:url" content="<?php echo $sa_canonical; ?>">
<meta property="og:title" content="<?php echo htmlspecialchars($sa_title); ?>">
<meta property="og:description" content="<?php echo htmlspecialchars($sa_desc); ?>">
<meta property="og:image" content="<?php echo $sa_og_image; ?>">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta property="og:image:alt" content="The three Sarcophagus playfields side by side - the Pit, the Crypt and the Vault, in biomechanical bone and steel">
<meta property="og:locale" content="en_US">

<!-- Twitter Cards -->
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="<?php echo htmlspecialchars($sa_title); ?>">
<meta name="twitter:description" content="<?php echo htmlspecialchars($sa_short); ?>">
<meta name="twitter:image" content="<?php echo $sa_og_image; ?>">
<meta name="twitter:image:alt" content="The three Sarcophagus playfields side by side - the Pit, the Crypt and the Vault">

<script type="application/ld+json">
{
  "@context": "https://schema.org",
  "@graph": [
    {
      "@type": "VideoGame",
      "name": "Sarcophagus",
      "alternateName": ["Sarcophagus Pinball", "Sarcophagus Browser Pinball"],
      "url": "<?php echo $sa_canonical; ?>",
      "image": "<?php echo $sa_og_image; ?>",
      "screenshot": [
        "<?php echo $sa_img; ?>the-pit.webp",
        "<?php echo $sa_img; ?>the-crypt.webp",
        "<?php echo $sa_img; ?>the-vault.webp"
      ],
      "description": "<?php echo $sa_short; ?>",
      "genre": ["Pinball", "Arcade"],
      "gamePlatform": ["Web Browser", "Mobile", "Tablet", "Desktop"],
      "playMode": "SinglePlayer",
      "applicationCategory": "Game",
      "operatingSystem": "Any",
      "inLanguage": "en",
      "offers": { "@type": "Offer", "price": "0", "priceCurrency": "USD", "availability": "https://schema.org/InStock" },
      "publisher": { "@type": "Organization", "name": "Skulliance", "url": "https://www.skulliance.io/" },
      "potentialAction": { "@type": "PlayAction", "target": "<?php echo $sa_canonical; ?>" }
    },
    {
      "@type": "BreadcrumbList",
      "itemListElement": [
        { "@type": "ListItem", "position": 1, "name": "Skulliance", "item": "https://www.skulliance.io/" },
        { "@type": "ListItem", "position": 2, "name": "Sarcophagus - Free Browser Pinball Game", "item": "<?php echo $sa_canonical; ?>" }
      ]
    }
  ]
}
</script>

<style>
/* Scoped with sa- throughout: this page carries no site stylesheet, so
   nothing here can be reached by, or reach into, the rest of the
   platform. The palette is the cabinet's own -- warm charcoal and bone,
   measured off .pb-title and the game-over card. */
:root {
  --sa-ground: #0b0a09;
  --sa-panel:  #141210;
  --sa-edge:   #2a251e;
  --sa-bone:   #c9bca8;
  --sa-bright: #f1e6d2;
  --sa-dim:    #6b5f50;
}
* { box-sizing: border-box; }
html, body { margin: 0; padding: 0; background: var(--sa-ground); color: var(--sa-bone);
  font: 16px/1.65 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
  -webkit-text-size-adjust: 100%; }
img { max-width: 100%; height: auto; display: block; }
a { color: var(--sa-bright); }
.sa-wrap { max-width: 1060px; margin: 0 auto; padding: 0 20px; }
.sa-hero { padding: 54px 0 34px; text-align: center; }
.sa-kicker { font: bold .62rem/1 'Courier New', monospace; letter-spacing: .34em;
  color: var(--sa-dim); text-transform: uppercase; margin: 0 0 14px; }
.sa-hero h1 { font: bold 2.6rem/1.08 'Courier New', monospace; letter-spacing: .06em;
  color: var(--sa-bright); margin: 0 0 14px; text-wrap: balance; }
.sa-sub { font-size: 1.08rem; max-width: 60ch; margin: 0 auto 26px; color: var(--sa-bone); }
.sa-cta { display: inline-block; text-decoration: none; font: bold .82rem/1 'Courier New', monospace;
  letter-spacing: .22em; text-transform: uppercase; color: var(--sa-bright);
  background: #1b1713; border: 1px solid #4a4136; border-radius: 3px; padding: 16px 32px; }
.sa-cta:hover { background: #221c16; border-color: #6b5f50; }
.sa-note { font-size: .78rem; color: var(--sa-dim); margin-top: 12px; }

.sa-shots { display: grid; grid-template-columns: repeat(3, 1fr); gap: 16px; margin: 38px 0 10px; }
.sa-shot { background: var(--sa-panel); border: 1px solid var(--sa-edge); border-radius: 4px;
  padding: 10px; }
.sa-shot img { border-radius: 2px; }
.sa-shot b { display: block; font: bold .62rem/1.4 'Courier New', monospace; letter-spacing: .2em;
  color: var(--sa-bright); margin-top: 10px; text-transform: uppercase; }
.sa-shot span { display: block; font-size: .78rem; color: var(--sa-dim); }
/* THE ART DEPLOYS BY FTP AND THE PAGE SHIPS WITH THE CODE, so the two can
   land apart. An upload that has not arrived yet hides its image and leaves
   a panel the right shape, rather than a broken-image icon in the hero --
   the same onerror trick the Launchpad tiles use, and the reason both use
   an <img> rather than a CSS background. */
.sa-shot.sa-noart img { display: none; }
.sa-shot.sa-noart { aspect-ratio: 768 / 1152; display: flex; flex-direction: column;
  align-items: center; justify-content: center; text-align: center;
  background: repeating-linear-gradient(135deg, #141210 0 10px, #17140f 10px 20px); }

.sa-sec { padding: 34px 0; border-top: 1px solid var(--sa-edge); }
.sa-sec h2 { font: bold 1.3rem/1.2 'Courier New', monospace; letter-spacing: .14em;
  color: var(--sa-bright); margin: 0 0 14px; text-transform: uppercase; }
.sa-sec p { margin: 0 0 14px; }
.sa-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 16px; }
.sa-card { background: var(--sa-panel); border: 1px solid var(--sa-edge); border-radius: 4px; padding: 18px; }
.sa-card b { display: block; color: var(--sa-bright); font: bold .72rem/1.4 'Courier New', monospace;
  letter-spacing: .16em; text-transform: uppercase; margin-bottom: 8px; }
.sa-card span { font-size: .92rem; }
.sa-keys { font: .84rem/1.9 'Courier New', monospace; color: var(--sa-bone); margin: 0; padding: 0; list-style: none; }
.sa-keys kbd { background: #1b1713; border: 1px solid #4a4136; border-radius: 3px;
  padding: 2px 7px; font: inherit; color: var(--sa-bright); }
.sa-final { text-align: center; padding: 46px 0 20px; border-top: 1px solid var(--sa-edge); }
.sa-foot { text-align: center; font-size: .76rem; color: var(--sa-dim); padding: 26px 0 40px; }
.sa-foot a { color: var(--sa-dim); }
@media (max-width: 760px) {
  .sa-hero h1 { font-size: 1.9rem; }
  .sa-shots { grid-template-columns: 1fr; }
}
</style>
</head>
<body>

<div class="sa-wrap">

  <header class="sa-hero">
    <p class="sa-kicker">Free browser pinball</p>
    <h1>SARCOPHAGUS</h1>
    <p class="sa-sub">A pinball table three playfields deep. Only the bottom floor can
    lose you a ball, and only the top floor pays what the top floor pays. The whole
    game is deciding whether to climb.</p>
    <a class="sa-cta" href="pinball.php">Play Sarcophagus</a>
    <p class="sa-note">Plays in your browser. No download, no signup. Sign in only if you want your scores to count.</p>
  </header>

  <div class="sa-shots">
    <div class="sa-shot">
      <img src="<?php echo $sa_img; ?>the-pit.webp" width="768" height="1152" onerror="this.closest('.sa-shot').classList.add('sa-noart')" alt="The Pit, the bottom playfield of Sarcophagus - biomechanical pipework and ribbed conduit around a central mouth" loading="lazy">
      <b>The Pit</b><span>Where you start, and the only drain that ends a ball.</span>
    </div>
    <div class="sa-shot">
      <img src="<?php echo $sa_img; ?>the-crypt.webp" width="768" height="1152" onerror="this.closest('.sa-shot').classList.add('sa-noart')" alt="The Crypt, the middle playfield of Sarcophagus - a ribbed spine feeding a central spinning hole" loading="lazy">
      <b>The Crypt</b><span>The home floor, and where most of a good game is played.</span>
    </div>
    <div class="sa-shot">
      <img src="<?php echo $sa_img; ?>the-vault.webp" width="768" height="1152" onerror="this.closest('.sa-shot').classList.add('sa-noart')" alt="The Vault, the top playfield of Sarcophagus - a symmetrical biomechanical chamber housing the Warden" loading="lazy">
      <b>The Vault</b><span>The payoff, the Warden, and nothing that can drain.</span>
    </div>
  </div>

  <section class="sa-sec">
    <h2>Three floors, and the climb is the game</h2>
    <p>Most pinball tables are one playfield. This is three, stacked, and you move
    between them by shooting the ramp that leaves the floor you are on.</p>
    <p>Climbing is not just a bigger number. Each floor raises its own ceiling on your
    multiplier: <strong>ten times in the Pit, twenty-five in the Crypt, forty-nine in
    the Vault</strong>. The shot that takes you up is worth more than anything you could
    have hit by staying put. A line under the score always names one thing to shoot at,
    and it names the best one available rather than listing five.</p>
  </section>

  <section class="sa-sec">
    <h2>Spell SKULL, lock three, raid</h2>
    <div class="sa-grid">
      <div class="sa-card"><b>SKULL</b><span>Five lit targets spell the word, scattered
      across all three floors. Finishing it pays more every time you do it, jumps your
      multiplier, hands you six seconds of ball save, and lights the lock.</span></div>
      <div class="sa-card"><b>The lock</b><span>A committed shot into a small saucer in
      the top left corner. The lamp stays lit until the raid starts, so you qualify once
      and then make the shot three times.</span></div>
      <div class="sa-card"><b>The Warden</b><span>The boss on the Vault, ringed by
      bumpers. Eight hits on the core, and the halfway point is something you see rather
      than count: its eye sockets catch fire. The kill is the biggest single award on
      the table.</span></div>
    </div>
  </section>

  <section class="sa-sec">
    <h2>Five modes, in the order you can actually finish them</h2>
    <p>Taken in a fixed order, because that order is the difficulty ramp. The first one
    is the only mode most players will ever see, so it has to be one they can finish.</p>
    <div class="sa-grid">
      <div class="sa-card"><b>Mine Collapse</b><span>30 seconds. Everything scores.</span></div>
      <div class="sa-card"><b>Armory Burn</b><span>35 seconds. Burn the Reaper on the standup targets.</span></div>
      <div class="sa-card"><b>Crypt Rising</b><span>40 seconds. Six drop targets, and the longest clock on the table to do it in.</span></div>
      <div class="sa-card"><b>Tower Siege</b><span>35 seconds. Survive, with no ball save.</span></div>
      <div class="sa-card"><b>Portal Breach</b><span>40 seconds. Hit the orbits. Last, because the orbit is the one shot you cannot stumble into.</span></div>
    </div>
  </section>

  <section class="sa-sec">
    <h2>Controls</h2>
    <p><strong>On a keyboard</strong> the arrow cluster does everything, so the whole
    table is playable one-handed without reaching across the keys.</p>
    <ul class="sa-keys">
      <li><kbd>&larr;</kbd> <kbd>A</kbd> <kbd>Z</kbd> left flipper</li>
      <li><kbd>&rarr;</kbd> <kbd>D</kbd> <kbd>/</kbd> right flipper</li>
      <li><kbd>Space</kbd> <kbd>&uarr;</kbd> <kbd>W</kbd> plunger, and hold it to pull further back</li>
      <li><kbd>P</kbd> pause</li>
    </ul>
    <p>A soft plunge and a full one arrive in different places, and both are scored: a
    full pull is the <strong>Boneyard</strong> skill shot, a soft one is
    <strong>Skull Lane</strong>.</p>
    <p><strong>On a phone</strong> the left half of the screen is the left flipper and
    the right half is the right one, with the plunger bar below the table. If you hear
    nothing, check the ringer switch on the side of the phone: the game follows it.</p>
  </section>

  <section class="sa-sec">
    <h2>What it pays</h2>
    <p>Every finished game earns a flat <strong>1,000 CARBON</strong>, win or lose, paid
    the moment the last ball drains. A game over a million points also drops a
    <strong>Fighter trait</strong>, up to three a day.</p>
    <p>Games feed a leaderboard ranked on your best single score, with the deepest floor
    you reached as the tiebreak. There is an all-time board and a weekly one, and the
    weekly pays a <strong>50,000 CARBON</strong> pool. You need an account for any of
    that; without one the table plays exactly the same, it just does not count.</p>
  </section>

  <div class="sa-final">
    <a class="sa-cta" href="pinball.php">Play Sarcophagus</a>
  </div>

  <footer class="sa-foot">
    <a href="https://www.skulliance.io/">Skulliance</a>
  </footer>

</div>
</body>
</html>
