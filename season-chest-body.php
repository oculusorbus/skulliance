<?php
/**
 * season-chest-body.php -- one holiday chest, as markup.
 *
 * Expects $season_e (an entry from season_events()), $season_key and
 * $season_preview. season-chest.php works those out for a member;
 * admin-season.php includes this once per holiday so all eight can be
 * opened out of season.
 *
 * NO IDs, AND THAT IS NOT A STYLE CHOICE. The admin page renders eight
 * of these on one document. Duplicated ids make getElementById return
 * whichever came first, so seven of the eight chests would be driven by
 * the first one's buttons -- a failure that looks like the page simply
 * ignoring you. Everything is scoped to the instance root instead.
 *
 * THE TINT IS INLINE FOR THE SAME REASON. Eight copies of a stylesheet
 * that all define `.xm-closed { filter: ... }` means the last one wins
 * and every chest comes out Thanksgiving. The shared rules are emitted
 * once; the three things that differ per holiday -- the chest filter,
 * the glow filter and the accent -- ride on the elements themselves.
 */
if (!isset($season_e) || !$season_e) return;
$sb_key = isset($season_key) ? (string) $season_key : '';
$sb_pre = isset($season_preview) && $season_preview !== '';
$sb_tid = 'xm-t-' . preg_replace('/[^a-z0-9]/i', '', $sb_key);
?>
<div class="xm-veil" role="dialog" aria-modal="true" aria-labelledby="<?php echo $sb_tid; ?>"
     data-preview="<?php echo $sb_pre ? '1' : '0'; ?>"
     data-key="<?php echo htmlspecialchars($sb_key); ?>"
     style="--xm-accent:<?php echo $season_e['accent']; ?>" hidden>
  <div class="xm-card" style="border-color:<?php echo $season_e['edge']; ?>">
    <?php
    /*
     * A WAY OUT, BEFORE THE CHEST IS OPENED.
     *
     * REPORTED, on Christmas morning: "now I can't go into a mission to
     * pick how many soldiers to send. It kicks me back to the main
     * mission page right away."
     *
     * This veil is position:fixed, inset:0, z-index 9000, and it opens
     * itself on EVERY page load for anybody who has not claimed. The
     * Close button was hidden until after the reveal, Escape was gated
     * on that same button being visible, and nothing listened on the
     * backdrop -- so before you opened the chest there was no way out
     * of it. The whole platform was behind a modal, on the one day the
     * modal exists, and a tap meant for a mission landed on the veil.
     *
     * CLOSING IS NOT DECLINING. Nothing is claimed and nothing is lost:
     * the chest comes back on the next visit and the week to claim it
     * runs regardless. It just stops standing in front of the site.
     */
    ?>
    <button type="button" class="xm-x" aria-label="Close">&times;</button>
    <p class="xm-eyebrow" style="color:<?php echo $season_e['accent']; ?>"><?php
      echo $season_e['eyebrow']; ?></p>
    <h2 class="xm-title" id="<?php echo $sb_tid; ?>"><?php echo $season_e['title']; ?></h2>

    <div class="xm-chest" aria-hidden="true">
      <img class="xm-l xm-closed" src="images/chest/closed.webp" alt=""
           width="480" height="497" decoding="async"
           style="filter:<?php echo $season_e['tint']['chest']; ?>">
      <img class="xm-l xm-open" src="images/chest/open.webp" alt=""
           width="480" height="497" decoding="async"
           style="filter:<?php echo $season_e['tint']['chest']; ?>">
      <img class="xm-l xm-glow" src="images/chest/glow.webp" alt=""
           width="480" height="497" decoding="async"
           style="filter:<?php echo $season_e['tint']['glow']; ?>">
      <!-- THE BURST. A flash out of the mouth and six sparks along it,
           both in the holiday's own colour -- see the keyframes. -->
      <span class="xm-flash" aria-hidden="true"></span>
      <span class="xm-spark s1" aria-hidden="true"></span>
      <span class="xm-spark s2" aria-hidden="true"></span>
      <span class="xm-spark s3" aria-hidden="true"></span>
      <span class="xm-spark s4" aria-hidden="true"></span>
      <span class="xm-spark s5" aria-hidden="true"></span>
      <span class="xm-spark s6" aria-hidden="true"></span>
    </div>

    <p class="xm-blurb"><?php echo $season_e['blurb']; ?></p>
    <ul class="xm-loot" hidden></ul>
    <p class="xm-note" hidden></p>

    <div class="xm-acts">
      <button type="button" class="xm-btn xm-go">Open the chest</button>
<?php if (!empty($season_e['recap'])): ?>
      <a class="xm-btn xm-recap" href="wrapped.php" hidden>See your year &rarr;</a>
<?php endif; ?>
      <button type="button" class="xm-btn xm-close" hidden>Close</button>
    </div>
  </div>
  <script type="application/json" class="xm-opened"><?php
    echo json_encode($season_e['opened']); ?></script>
</div>
<?php if (!defined('SEASON_CHEST_CSS')): define('SEASON_CHEST_CSS', 1); ?>
<style>
/*
 * Standalone and scoped. This sits on top of every page on the platform,
 * including nine game interfaces that know nothing about it, so it
 * borrows no platform class and leaks none of its own. Emitted once
 * however many chests are on the document.
 */
.xm-veil { position:fixed; inset:0; z-index:9000; display:flex;
  align-items:center; justify-content:center; padding:18px;
  background:rgba(4,10,8,.82); backdrop-filter:blur(3px); }
.xm-veil[hidden] { display:none !important; }
/*
 * AND EVERYTHING INSIDE IT THAT IS HIDDEN STAYS HIDDEN.
 *
 * The UA sheet's `[hidden] { display:none }` is the weakest rule there
 * is, so .xm-btn's own `display:inline-block` beat it and the recap link
 * and the Close button were on screen before the chest was opened --
 * which gives away the moment and offers a way out of a present nobody
 * has taken yet. The whole reveal is driven by el.hidden, so this one
 * line is what makes any of it work. Found by looking at a render.
 */
.xm-veil [hidden] { display:none !important; }
.xm-card { width:100%; max-width:380px; text-align:center; border-radius:14px;
  /* The X is absolute against this, and the card scrolls its own
     overflow -- so position must be on the card, not on the veil, or
     the control rides away from the corner it belongs to. */
  position:relative;
  padding:20px 18px 18px; background:#0e1a16; border:1px solid rgba(255,255,255,.2);
  box-shadow:0 0 46px rgba(0,0,0,.6);
  font-family:Arial, Helvetica, sans-serif; color:#e8f0ea;
  max-height:calc(100vh - 36px); overflow-y:auto; }
.xm-eyebrow { margin:0 0 4px; font-size:.64rem; letter-spacing:.16em;
  text-transform:uppercase; }
/*
 * THE TITLE RE-STATES EVERYTHING THE PLATFORM'S BARE h2 SETS.
 *
 * REPORTED: "the secondary header in the modal should be centered, not
 * left aligned" -- and that was the visible half. dist/flexbox.css has a
 * bare `h2` rule that also makes it UPPERCASE, teal, letter-spaced,
 * font-weight 300 and gives it a padded teal bottom border. This modal
 * sits on top of every page on the platform, so it inherits all of it.
 *
 * None of that showed up while building this, because every render was
 * of the partial on its own with no platform stylesheet behind it. A
 * scoped component is defined by what it OVERRIDES, so a preview that
 * omits the global sheet hides the exact bug it exists to catch.
 */
.xm-title { margin:0 0 12px; font-size:1.12rem; line-height:1.3; color:#fff;
  text-align:center; text-transform:none; letter-spacing:normal;
  font-weight:bold; padding:0; border:0;
  font-family:Arial, Helvetica, sans-serif; }

/* THE CHEST. The source art is greyscale, which is why each holiday's
   filter injects a hue with sepia() before hue-rotate() has anything to
   steer -- see lib/season-chest.php. The filters are inline, per chest. */
.xm-chest { position:relative; width:200px; height:207px; margin:0 auto 12px; }
.xm-l { position:absolute; inset:0; width:100%; height:100%;
  object-fit:contain; pointer-events:none; }
.xm-open, .xm-glow { opacity:0; }
/*
 * THE REVEAL, in the same beats the daily reward uses: the chest builds,
 * bursts, opens, and the present flies out of its mouth. A reward that
 * simply appears is a notification; the sequence is what makes it a
 * moment, and this one is on the platform's other chest already.
 *
 * SHORTER THAN THE DAILY'S, deliberately. That one shakes for two
 * seconds because it is the payoff of a seven-day streak. This arrives
 * unannounced on a holiday, so it builds for a beat and gets on with it.
 */
.xm-chest.is-shaking { animation:xmShake 1.1s linear both; }
@keyframes xmShake {
  0%    { transform:none; }
  8%    { transform:translate3d(-1.1px,-0.4px,0) rotate(-0.55deg); }
  16%   { transform:translate3d( 1.3px,-0.5px,0) rotate( 0.66deg); }
  24%   { transform:translate3d(-1.6px,-0.7px,0) rotate(-0.82deg); }
  32%   { transform:translate3d( 1.9px,-0.9px,0) rotate( 1.02deg); }
  40%   { transform:translate3d(-2.4px,-1.2px,0) rotate(-1.28deg); }
  48%   { transform:translate3d( 2.9px,-1.5px,0) rotate( 1.59deg); }
  56%   { transform:translate3d(-3.5px,-1.8px,0) rotate(-1.96deg); }
  64%   { transform:translate3d( 4.1px,-2.2px,0) rotate( 2.37deg); }
  72%   { transform:translate3d(-4.8px,-2.6px,0) rotate(-2.83deg); }
  80%   { transform:translate3d( 5.5px,-3.0px,0) rotate( 3.33deg); }
  88%   { transform:translate3d(-6.2px,-3.5px,0) rotate(-3.86deg); }
  96%   { transform:translate3d( 6.9px,-3.9px,0) rotate( 4.42deg); }
  100%  { transform:none; }
}
/* Opening: the lid swaps fast, the light takes its time arriving. */
.xm-chest.is-open .xm-closed { opacity:0; transition:opacity .16s linear; }
.xm-chest.is-open .xm-open   { opacity:1; transition:opacity .16s linear; }
.xm-chest.is-open .xm-glow   { opacity:1; transform:scale(1);
  transition:opacity .42s ease-out .06s,
             transform .52s cubic-bezier(.16,1.1,.3,1) .06s; }
.xm-glow { transform:scale(.86); }
/*
 * THE LOOP STARTS WHERE THE OPENING LEFT OFF -- brightest at both ends,
 * because the glow arrives at opacity 1 and this takes over from it a
 * beat later. A loop that started at .82 would snap the brightest thing
 * on screen to a dimmer one in a single frame.
 */
.xm-chest.is-settled .xm-glow { animation:xmPulse 3.6s ease-in-out 1.2s infinite; }
@keyframes xmPulse { 0%,100% { opacity:1; } 50% { opacity:.82; } }

/* The burst, in the holiday's colour. */
.xm-flash { position:absolute; left:50%; top:47%; width:10px; height:10px;
  margin:-5px 0 0 -5px; border-radius:50%; opacity:0; pointer-events:none;
  background:radial-gradient(circle, #fff 0%,
    color-mix(in srgb, var(--xm-accent) 75%, transparent) 42%, transparent 72%); }
.xm-chest.is-bursting .xm-flash { animation:xmFlash .62s ease-out forwards; }
@keyframes xmFlash {
  0%   { opacity:0;   transform:scale(1); }
  18%  { opacity:.95; transform:scale(9); }
  100% { opacity:0;   transform:scale(14); }
}
/* The sparks leave along the mouth, which is not horizontal. */
.xm-spark { position:absolute; width:7px; height:7px; margin:-3px 0 0 -3px;
  border-radius:50%; background:var(--xm-accent); opacity:0; pointer-events:none;
  box-shadow:0 0 9px var(--xm-accent); }
.xm-chest.is-bursting .xm-spark { animation:xmSpark 1.15s ease-out forwards; }
.xm-spark.s1 { left:30%; top:49.5%; --xmx:-26px; animation-delay:.02s; }
.xm-spark.s2 { left:38%; top:48.6%; --xmx:-16px; animation-delay:.11s; }
.xm-spark.s3 { left:46%; top:47.7%; --xmx: -6px; animation-delay:.05s; }
.xm-spark.s4 { left:54%; top:46.8%; --xmx:  8px; animation-delay:.15s; }
.xm-spark.s5 { left:62%; top:45.9%; --xmx: 18px; animation-delay:.08s; }
.xm-spark.s6 { left:70%; top:45.0%; --xmx: 28px; animation-delay:.19s; }
@keyframes xmSpark {
  0%   { opacity:0; transform:translate(0,0) scale(.5); }
  15%  { opacity:1; }
  100% { opacity:0; transform:translate(var(--xmx), -46px) scale(.9); }
}

.xm-blurb { margin:0 0 12px; font-size:.84rem; line-height:1.5;
  color:rgba(255,255,255,.76); }
.xm-loot { list-style:none; margin:0 0 12px; padding:0; display:flex;
  flex-wrap:wrap; gap:7px; justify-content:center; }
/*
 * AND THE PRESENT FLIES OUT OF THE MOUTH. Not a FLIP of a cloned node:
 * each pill starts translated back to the chest and transitions to
 * transform:none, which is its own resting layout position. The offset
 * is measured once in JS and handed over as two custom properties.
 */
.xm-loot li { opacity:0; transform:translate(var(--xmdx,0), var(--xmdy,0)) scale(.6); }
.xm-loot.is-flying li { opacity:1; transform:none;
  transition:opacity .3s ease-out var(--xmd,0s),
             transform .52s cubic-bezier(.16,1.05,.3,1) var(--xmd,0s); }
.xm-loot li { display:flex; align-items:center; gap:6px; font-size:.78rem;
  background:#122621; border:1px solid rgba(255,255,255,.18);
  border-radius:999px; padding:4px 11px 4px 7px; }
.xm-loot img { width:17px; height:17px; object-fit:contain; }
.xm-loot b { color:#ffd98a; }
.xm-note { margin:0 0 12px; font-size:.72rem; line-height:1.5;
  color:rgba(255,255,255,.5); }
.xm-acts { display:flex; flex-wrap:wrap; gap:8px; justify-content:center; }
/* THE WAY OUT. Small glyph, 40px box -- the box is the part a thumb
   finds, and this is the control a phone needs most. */
.xm-x { position:absolute; top:4px; right:4px; width:40px; height:40px;
  display:flex; align-items:center; justify-content:center;
  background:transparent; border:0; border-radius:8px; padding:0;
  color:rgba(255,255,255,.5); font-size:1.5rem; line-height:1; cursor:pointer; }
.xm-x:hover, .xm-x:focus-visible { color:#fff; background:rgba(255,255,255,.1); }
.xm-btn { font:inherit; font-size:.82rem; font-weight:bold; border-radius:7px;
  padding:9px 16px; cursor:pointer; border:1px solid transparent;
  text-decoration:none; display:inline-block; }
.xm-go { background:#c0392b; color:#fff; }
.xm-go:hover { background:#d4503f; }
.xm-go:disabled { opacity:.6; cursor:default; }
.xm-recap { background:#1f8a4c; color:#fff; }
.xm-recap:hover { background:#25a359; }
.xm-close { background:transparent; color:rgba(255,255,255,.6);
  border-color:rgba(255,255,255,.2); }
.xm-btn:focus-visible { outline:2px solid #ffd98a; outline-offset:2px; }

@media (prefers-reduced-motion: reduce) {
  /*
   * EVERYTHING STILL ARRIVES, none of it moves. The open chest and the
   * list of what was in it are the only things that say the claim
   * worked, so they are never the part that gets dropped -- what goes is
   * the shaking, the flying and the endless pulse.
   */
  .xm-chest.is-shaking { animation:none; }
  .xm-chest.is-settled .xm-glow { animation:none; }
  .xm-chest.is-bursting .xm-flash, .xm-chest.is-bursting .xm-spark { animation:none; }
  .xm-chest.is-open .xm-closed, .xm-chest.is-open .xm-open,
  .xm-chest.is-open .xm-glow { transition:none; }
  .xm-glow { transform:none; }
  .xm-loot li { opacity:1; transform:none; }
  .xm-loot.is-flying li { transition:none; }
}
</style>
<script>
/*
 * ONE BINDING FOR EVERY CHEST ON THE DOCUMENT, each scoped to its own
 * veil. A member only ever has one; the admin page has eight.
 */
(function () {
  function esc(t) {
    return String(t == null ? '' : t)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  }

  function bindAll() {
  document.querySelectorAll('.xm-veil').forEach(function (veil) {
    if (veil.dataset.bound) return;
    veil.dataset.bound = '1';

    var chest = veil.querySelector('.xm-chest');
    var loot  = veil.querySelector('.xm-loot');
    var note  = veil.querySelector('.xm-note');
    var blurb = veil.querySelector('.xm-blurb');
    var go    = veil.querySelector('.xm-go');
    var recap = veil.querySelector('.xm-recap');
    var shut  = veil.querySelector('.xm-close');
    var tag   = veil.querySelector('.xm-opened');
    var PREVIEW = veil.dataset.preview === '1';
    /* Keyed per event, so dismissing Christmas does not also dismiss the
       New Year chest a week later. */
    var KEY = veil.dataset.key || 'season';
    var OPENED  = 'Here is what was in it.';
    try { OPENED = JSON.parse(tag.textContent); } catch (e) {}

    /* A member's chest is shown straight away; a preview waits to be asked. */
    /* Put away earlier in this session? Stay out of the way until the
       next visit. Nothing is claimed and nothing is lost by this. */
    var xmSeen = false;
    if (!PREVIEW) { try { xmSeen = sessionStorage.getItem('xm-dismissed-' + KEY) === '1'; } catch (e) {} }
    if (!PREVIEW && !xmSeen) veil.hidden = false;

    /*
     * `fallback` is the skull, which is what the Armory does for a piece
     * of gear whose icon has not been drawn yet -- a blank gap next to a
     * weapon's name reads as a broken image, and the skull reads as
     * Skulliance. A consumable icon that fails just goes away, because
     * those seven are known to exist.
     */
    function pill(icon, html, fallback) {
      var li = document.createElement('li');
      if (icon) {
        var im = document.createElement('img');
        im.src = icon; im.alt = '';
        im.onerror = fallback
          ? function () { this.onerror = null; this.src = 'icons/skull.png'; }
          : function () { this.style.display = 'none'; };
        li.appendChild(im);
      }
      li.insertAdjacentHTML('beforeend', html);
      loot.appendChild(li);
    }

    var REDUCED = window.matchMedia
                && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    /*
     * THE PRESENT FLIES OUT OF THE MOUTH.
     *
     * Each pill is measured against the chest's mouth AFTER it has been
     * laid out, and handed the offset as two custom properties -- so it
     * starts at the chest and transitions to transform:none, which is
     * its own resting position. Cloning nodes and animating the clones
     * is the other way to do this and it drifts the moment the row
     * wraps, which at four items on a phone it does.
     */
    function fly() {
      var m = chest.getBoundingClientRect();
      var mx = m.left + m.width / 2;
      var my = m.top + m.height * 0.47;        /* the mouth, not the middle */
      var items = loot.querySelectorAll('li');
      for (var i = 0; i < items.length; i++) {
        var r = items[i].getBoundingClientRect();
        items[i].style.setProperty('--xmdx', (mx - (r.left + r.width / 2)) + 'px');
        items[i].style.setProperty('--xmdy', (my - (r.top + r.height / 2)) + 'px');
        items[i].style.setProperty('--xmd', (0.04 * i) + 's');
      }
      /* Next frame, so the starting transform is a painted state rather
         than something the browser coalesces away. */
      requestAnimationFrame(function () {
        requestAnimationFrame(function () { loot.classList.add('is-flying'); });
      });
    }

    /* WHAT CAME OUT OF IT. Drawn from the server's answer and nothing
       else -- the page never decides what a present contains. */
    function reveal(d) {
      chest.classList.add('is-open');
      blurb.innerHTML = OPENED;
      loot.innerHTML = '';
      if (d.diamond > 0) pill('icons/diamond.png', '<b>' + d.diamond + '</b>&nbsp;DIAMOND');
      /* EVERYBODY GETS EVERYTHING. Gear and items are keyed on the
         member rather than on a realm, so there is nothing to withhold
         from somebody who has not founded one. */
      (d.consumables || []).forEach(function (c) {
        pill(c[1], (c[2] > 1 ? '<b>' + c[2] + '</b>&nbsp;' : '') + esc(c[0]));
      });
      /* REAL GEAR, WITH ITS OWN ICON. Name, tier and picture all come
         from the weapons/armor catalogue the Armory draws from. */
      (d.weapons || []).forEach(function (g) {
        pill(g.icon, esc(g.name) + ' <b>T' + g.level + '</b>', true);
      });
      (d.armor || []).forEach(function (g) {
        pill(g.icon, esc(g.name) + ' <b>T' + g.level + '</b>', true);
      });
      loot.hidden = false;
      if (REDUCED) loot.classList.add('is-flying'); else fly();
      /* THEY SIMPLY HAVE IT. Nothing to collect, nothing gated on owning
         a realm -- gear and items live on the member, which is why they
         can be spent in a realm or taken into a Gauntlet. */
      note.innerHTML = 'All of it is yours already - the DIAMOND is in your balance, and '
                     + 'the gear and items are in your stock, to use in your realm or on '
                     + 'a Gauntlet.';
      note.hidden = false;
      go.hidden = true;
      /* Only the year-end chests carry a recap link at all. */
      if (recap) recap.hidden = false;
      shut.hidden = false;
      (recap || shut).focus();
    }

    /*
     * THE BUILD RUNS WHILE THE REQUEST IS IN FLIGHT, which is the whole
     * reason the chest shakes rather than spins a spinner: the second
     * the network takes is the second the chest is rattling, so the wait
     * IS the anticipation instead of sitting behind it. The reveal waits
     * for whichever finishes last.
     */
    /*
     * -----------------------------------------------------------------
     * THE SAME FOUR SOUNDS THE MISSIONS CHEST USES, in the same order.
     * -----------------------------------------------------------------
     * ASKED: "Why doesn't the holiday chests have audio and animation
     * like the missions and gauntlet chests?" The animation was already
     * here -- shake, burst, settle, loot flying out of the mouth -- but
     * it opened in silence, and a chest that rattles without a sound
     * reads as a chest that is broken rather than one that is building.
     *
     * DELIBERATELY NOT A NEW PALETTE. These are the files
     * missions-claim-modal.php plays, at the volumes it plays them,
     * because opening a chest should sound like opening a chest
     * wherever you do it. A holiday is a different colour, not a
     * different instrument.
     *
     * The three on the burst land together on purpose: the swell
     * arrives, the diamonds hit, and the tick snaps on top. The tick is
     * quietest because a third voice at full volume is a pile rather
     * than a chord.
     *
     * REDUCED MOTION TAKES THE NOISE WITH IT, the same call the missions
     * modal makes: somebody who asked for less movement did not ask for
     * a surprise noise instead.
     *
     * SAFE TO FAIL. Autoplay policy, a missing file, a browser with no
     * Audio -- every one of them is caught and ignored. The chest is the
     * reveal; the sound is a bonus on top of it. In practice this only
     * ever runs from a tap on Open, which is the user gesture autoplay
     * asks for.
     */
    var XM_SFX = {
      open: ['sounds/quest_award_wreath.ogg', 0.55],
      lid:  ['sounds/diamond_mine_treasurefind_diamonds.ogg', 0.75],
      tick: ['sounds/tick.ogg', 0.45],
      done: ['sounds/pokerscore.ogg', 0.6]
    };
    var xmAudio = {};
    function xmSfx(key) {
      if (REDUCED) return;
      var def = XM_SFX[key];
      if (!def) return;
      try {
        var a = xmAudio[key];
        if (!a) { a = xmAudio[key] = new Audio(def[0]); a.volume = def[1]; }
        a.currentTime = 0;
        var pr = a.play();
        if (pr && pr.catch) pr.catch(function () {});
      } catch (e) {}
    }

    var SHAKE = REDUCED ? 0 : 1100;
    /* The tick lands just before the lid rather than with it, so the
       burst is a snap at the end of the rattle and not one noise. */
    var XM_TICK_BEFORE = 180;
    function build() {
      if (REDUCED) return Promise.resolve();
      chest.classList.add('is-shaking');
      xmSfx('open');
      setTimeout(function () { xmSfx('tick'); }, Math.max(0, SHAKE - XM_TICK_BEFORE));
      return new Promise(function (done) { setTimeout(done, SHAKE); });
    }
    function burst(d) {
      chest.classList.remove('is-shaking');
      chest.classList.add('is-bursting');
      xmSfx('lid');
      reveal(d);
      setTimeout(function () { chest.classList.add('is-settled'); }, 700);
    }

    go.addEventListener('click', function () {
      go.disabled = true;
      go.textContent = 'Opening...';
      if (PREVIEW) {           /* the admin preview claims nothing */
        var pd = window.SEASON_PREVIEW_PAYLOAD || { diamond: 0, consumables: [] };
        build().then(function () { burst(pd); });
        return;
      }
      var shaking = build();
      Promise.all([
        shaking,
        fetch('ajax/season-claim.php', { method: 'POST', credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
      ])
        .then(function (both) {
          var d = both[1];
          if (d && d.claimed) { burst(d); return; }
          chest.classList.remove('is-shaking');
          blurb.textContent = 'This one has already been opened. Happy holidays all the same.';
          go.hidden = true; if (recap) recap.hidden = false; shut.hidden = false;
        })
        .catch(function () {
          chest.classList.remove('is-shaking');
          go.disabled = false;
          go.textContent = 'Try again';
        });
    });

    /* Collect. A press wants an answer, and this one closes the modal,
       so it is the last thing heard rather than something layered over
       the reveal -- the same role it plays on the missions chest. */
    /*
     * THREE WAYS OUT, AVAILABLE FROM THE START.
     *
     * The X, the backdrop and Escape all just put the chest away. None
     * of them claims anything and none of them forfeits it -- the only
     * thing that claims is "Open the chest".
     *
     * DISMISSING IS REMEMBERED FOR THE SESSION. Without that, closing it
     * achieves nothing: the veil re-opens on the very next page load, so
     * somebody who wanted to go and do something else would be dismissing
     * it on every single navigation. It comes back on their next visit,
     * and the week to claim runs either way.
     */
    var SEEN = 'xm-dismissed-' + KEY;
    function xmPutAway() {
      veil.hidden = true;
      if (!PREVIEW) { try { sessionStorage.setItem(SEEN, '1'); } catch (e) {} }
    }
    var xmX = veil.querySelector('.xm-x');
    if (xmX) xmX.addEventListener('click', xmPutAway);
    /* Only a click on the veil ITSELF: anything inside the card bubbles
       up here with a different target, and selecting the blurb is a
       click too. */
    veil.addEventListener('click', function (e) { if (e.target === veil) xmPutAway(); });

    shut.addEventListener('click', function () { xmSfx('done'); veil.hidden = true; });
    veil.addEventListener('keydown', function (e) {
      /* Escape works before the chest is opened too -- it was gated on
         the Close button, which is hidden until after the reveal, so the
         one key everybody tries did nothing on the one screen that had
         no other exit. */
      if (e.key === 'Escape' || e.key === 'Esc') {
        if (shut.hidden) xmPutAway(); else veil.hidden = true;
      }
    });
    if (!PREVIEW) go.focus();
  });
  }
  /*
   * DEFERRED, because this block is emitted ONCE however many chests are
   * on the document -- and on the admin page the other seven do not
   * exist yet when the first include runs. Binding at parse time there
   * would leave seven chests with dead buttons.
   */
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bindAll);
  } else {
    bindAll();
  }
})();
</script>
<?php endif; ?>
