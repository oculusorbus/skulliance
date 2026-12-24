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
     data-preview="<?php echo $sb_pre ? '1' : '0'; ?>" hidden>
  <div class="xm-card" style="border-color:<?php echo $season_e['edge']; ?>">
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
  padding:20px 18px 18px; background:#0e1a16; border:1px solid rgba(255,255,255,.2);
  box-shadow:0 0 46px rgba(0,0,0,.6);
  font-family:Arial, Helvetica, sans-serif; color:#e8f0ea;
  max-height:calc(100vh - 36px); overflow-y:auto; }
.xm-eyebrow { margin:0 0 4px; font-size:.64rem; letter-spacing:.16em;
  text-transform:uppercase; }
.xm-title { margin:0 0 12px; font-size:1.12rem; line-height:1.3; color:#fff; }

/* THE CHEST. The source art is greyscale, which is why each holiday's
   filter injects a hue with sepia() before hue-rotate() has anything to
   steer -- see lib/season-chest.php. The filters are inline, per chest. */
.xm-chest { position:relative; width:200px; height:207px; margin:0 auto 12px; }
.xm-l { position:absolute; inset:0; width:100%; height:100%;
  object-fit:contain; pointer-events:none; }
.xm-open, .xm-glow { opacity:0; }
.xm-chest.is-open .xm-closed { opacity:0; transition:opacity .2s linear; }
.xm-chest.is-open .xm-open   { opacity:1; transition:opacity .2s linear; }
.xm-chest.is-open .xm-glow   { opacity:1; transition:opacity .45s ease-out .08s; }

.xm-blurb { margin:0 0 12px; font-size:.84rem; line-height:1.5;
  color:rgba(255,255,255,.76); }
.xm-loot { list-style:none; margin:0 0 12px; padding:0; display:flex;
  flex-wrap:wrap; gap:7px; justify-content:center; }
.xm-loot li { display:flex; align-items:center; gap:6px; font-size:.78rem;
  background:#122621; border:1px solid rgba(255,255,255,.18);
  border-radius:999px; padding:4px 11px 4px 7px; }
.xm-loot img { width:17px; height:17px; object-fit:contain; }
.xm-loot b { color:#ffd98a; }
.xm-note { margin:0 0 12px; font-size:.72rem; line-height:1.5;
  color:rgba(255,255,255,.5); }
.xm-acts { display:flex; flex-wrap:wrap; gap:8px; justify-content:center; }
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
  /* The open state still arrives -- it is the only thing that says the
     claim worked -- it just arrives without the fade. */
  .xm-chest.is-open .xm-closed, .xm-chest.is-open .xm-open,
  .xm-chest.is-open .xm-glow { transition:none; }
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
    var OPENED  = 'Here is what was in it.';
    try { OPENED = JSON.parse(tag.textContent); } catch (e) {}

    /* A member's chest is shown straight away; a preview waits to be asked. */
    if (!PREVIEW) veil.hidden = false;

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

    /* WHAT CAME OUT OF IT. Drawn from the server's answer and nothing
       else -- the page never decides what a present contains. */
    function reveal(d) {
      chest.classList.add('is-open');
      blurb.innerHTML = OPENED;
      loot.innerHTML = '';
      if (d.diamond > 0) pill('icons/diamond.png', '<b>' + d.diamond + '</b>&nbsp;DIAMOND');
      /* Only what they can actually receive. Naming a sword at somebody
         with no realm to put it in is worse than not mentioning it. */
      if (d.realm_id > 0) {
        (d.consumables || []).forEach(function (c) {
          pill(c[1], (c[2] > 1 ? '<b>' + c[2] + '</b>&nbsp;' : '') + esc(c[0]));
        });
        /* REAL GEAR, WITH ITS OWN ICON. Name, tier and picture all come
           from the weapons/armor catalogue the realm draws from. */
        (d.weapons || []).forEach(function (g) {
          pill(g.icon, esc(g.name) + ' <b>T' + g.level + '</b>', true);
        });
        (d.armor || []).forEach(function (g) {
          pill(g.icon, esc(g.name) + ' <b>T' + g.level + '</b>', true);
        });
      }
      loot.hidden = false;
      if (d.realm_id > 0) {
        note.innerHTML = 'The gear and items are waiting in your realm - collect them '
                       + 'from the Armory and the Factory.';
      } else {
        note.innerHTML = 'The DIAMOND is already in your balance. The weapons, armor and '
                       + 'items in this chest need a realm to land in - found one from '
                       + 'the Realms page and they will have somewhere to go.';
      }
      note.hidden = false;
      go.hidden = true;
      /* Only the year-end chests carry a recap link at all. */
      if (recap) recap.hidden = false;
      shut.hidden = false;
      (recap || shut).focus();
    }

    go.addEventListener('click', function () {
      go.disabled = true;
      go.textContent = 'Opening...';
      if (PREVIEW) {           /* the admin preview claims nothing */
        reveal(window.SEASON_PREVIEW_PAYLOAD || { diamond: 0, consumables: [] });
        return;
      }
      fetch('ajax/season-claim.php', { method: 'POST', credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (d && d.claimed) { reveal(d); return; }
          blurb.textContent = 'This one has already been opened. Happy holidays all the same.';
          go.hidden = true; if (recap) recap.hidden = false; shut.hidden = false;
        })
        .catch(function () {
          go.disabled = false;
          go.textContent = 'Try again';
        });
    });

    shut.addEventListener('click', function () { veil.hidden = true; });
    veil.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && !shut.hidden) veil.hidden = true;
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
