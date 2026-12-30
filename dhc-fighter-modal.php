<?php
/**
 * dhc-fighter-modal.php -- one Fighter, full size, with its ranks and the
 * two things you can do with it.
 *
 * ONE COPY, because there are now two callers. It was written for the
 * Collection, where you click a card; dhcfighters.php opens the same panel
 * the moment you save, so the Fighter you just built can be looked at,
 * downloaded and posted without going and finding it. The platform has
 * shipped a redesigned-but-invisible panel three times by letting a second
 * copy of some markup exist (see realms-attack.php), so this is a partial
 * the first time rather than the third.
 *
 * The host sets these before including it:
 *
 *   $dhcm_user   int   the viewer's user id, 0 for a guest. Decides whether
 *                      Download and Share are offered at all -- both are
 *                      owner-only, and dhc-download.php checks again anyway.
 *   $dhcm_base   string  the trait art directory, from dhcf_art_dir().
 *
 * and then drives it with window.DHC_MODAL.open(fighter) / .close().
 * window.DHC_MODAL.onClose can be set to a function; the Collection leaves
 * it alone, the assembler uses it to reload so the new Fighter appears in
 * the roster.
 *
 * The `fighter` object is the same shape dhcgallery.php puts in each card's
 * data-f, and ajax/dhc-fighter.php returns exactly that for one serial.
 */
if (!defined('DHCM_RENDERED')) {
	define('DHCM_RENDERED', 1);
	$dhcm_user = isset($dhcm_user) ? (int)$dhcm_user : 0;
	$dhcm_base = isset($dhcm_base) ? $dhcm_base : (function_exists('dhcf_art_dir') ? dhcf_art_dir() : '');
	/* Only the Collection owns the ?fighter= URL. On the assembler the same
	   panel is a review of what you just saved, and rewriting the address to
	   a different page would be a lie about where you are -- and would send
	   a refresh somewhere else. */
	$dhcm_deeplink = !empty($dhcm_deeplink);
?>
<style>
/*
 * CENTRED ONLY WHEN IT FITS, and this was reported from a phone: the panel
 * opened with its top edge off the top of the screen, and the only way to
 * read the name and the rank tiles was to scroll up to something that was
 * not reachable.
 *
 * align-items:center centres the OVERFLOW too. A flex item taller than its
 * line is centred on it, so half the excess goes above the container's top
 * edge -- and there is nothing above a fixed element's top edge. Whatever
 * made the panel outgrow the veil on that device (a tall phone's chrome,
 * the second rank block that only appears once a Fighter has fought, a
 * nested scroller that did not constrain), centring is what turned it into
 * content nobody can get to.
 *
 * flex-start FIRST, then `safe center`: a browser that does not understand
 * `safe` drops that declaration and keeps the top-aligned one, which is
 * correct everywhere and merely less pretty on a wide screen. A browser
 * that does understand it centres while the panel fits and falls back to
 * the top edge the moment it does not. Nothing lands above the fold either
 * way.
 *
 * AND THE VEIL SCROLLS. The panel scrolling inside a veil that cannot is
 * one scroller depending on the other being sized right; this way the
 * outer one is a backstop that needs nothing to be true. overscroll-behavior
 * keeps that scroll off the page behind it.
 */
#dhcg-veil{position:fixed;inset:0;z-index:9998;display:none;justify-content:center;
  align-items:flex-start;align-items:safe center;overflow:auto;overscroll-behavior:contain;
  background:rgba(4,12,22,.86);
  padding:calc(env(safe-area-inset-top,0px) + 20px) 20px calc(env(safe-area-inset-bottom,0px) + 20px)}
#dhcg-veil.on{display:flex}
/* Wider than the metadata needs, because the art is the point: the grid shows
   Fighters at 250px and this is the only place one is seen large. The art
   column takes the larger share and is capped to the panel height so a short
   window scrolls the trait list rather than the character. */
/* 100% not 90vh: vh ignores the veil's padding, so the panel could still
   grow back up into the inset the padding just cleared. */
/* position:relative so the close control anchors to the PANEL. Without it
   the nearest positioned ancestor was #dhcg-veil -- see that rule. */
#dhcg-panel{width:min(1180px,100%);max-height:100%;overflow:auto;background:var(--panel,#0a1929);
  border:1px solid var(--line,#1b3346);border-radius:4px;display:grid;
  grid-template-columns:minmax(0,1.35fr) minmax(0,1fr);position:relative}
/*
 * ONE SCROLLER ON A PHONE, NOT TWO. Stacked to a single column the panel is
 * a square of art with everything underneath it, so it is reliably taller
 * than the screen -- and a capped, internally scrolling panel inside a
 * scrolling veil is two nested scrollers on the platform where nested
 * scrollers go wrong. The panel takes its natural height and the veil is
 * the only thing that scrolls. #dhcg-close is already fixed to the viewport
 * at this width, so the way out does not scroll away with it.
 */
@media (max-width:760px){#dhcg-panel{grid-template-columns:1fr;max-height:none;overflow:visible}}
#dhcg-panel .big{position:relative;aspect-ratio:1;max-height:100%;background:var(--panel2,#0d1e2e)}
#dhcg-panel .big img{position:absolute;inset:0;width:100%;height:100%;object-fit:contain}
/* The close control. LEFT BEHIND when this panel was pulled out of
   dhcgallery.php: the extraction started at the #dhcg-veil rule and this one
   sat above it, so the Collection kept its styling and the assembler got a
   bare browser <button> -- white, rounded, system font, in the middle of a
   dark panel. Nothing warns about a rule that only one of two callers has. */
/*
 * IT WAS ANCHORED TO THE SCREEN, NOT THE PANEL. Nothing between it and
 * #dhcg-veil was positioned, so `top:12px` meant twelve pixels from the top
 * of the VIEWPORT -- and the veil's own padding reserves
 * env(safe-area-inset-top) but an absolutely positioned child ignores
 * padding. In the installed PWA on a notched phone that put the only close
 * control underneath the status bar, where it cannot be tapped. The
 * reported symptom was having to hit the very edge of the screen to
 * dismiss: that is the veil's click-to-close, which is all that was left.
 *
 * Anchored to the panel now, and on a phone pinned to the viewport clear of
 * the inset so it stays reachable however far the panel is scrolled -- the
 * panel scrolls internally, so an absolute child scrolls away with the art.
 *
 * 44px minimum: a 23px-tall control is below every touch-target guideline
 * there is, and this is the one control the modal cannot do without.
 */
#dhcg-close{position:absolute;right:10px;top:10px;z-index:3;
  background:var(--panel,#0a1929);border:1px solid var(--line,#1b3346);
  color:var(--dim,#7a9eb0);font:inherit;font-size:10px;letter-spacing:.1em;text-transform:uppercase;
  padding:5px 12px;min-height:34px;border-radius:2px;cursor:pointer}
#dhcg-close:hover{border-color:var(--ochre,#00c8a0);color:var(--ochre,#00c8a0)}
@media (max-width:760px){
  /* Fixed to the viewport, below the notch, above everything. The panel is
     nearly the whole screen at this width, so there is barely any veil left
     to tap -- this has to be the way out, not the fallback. */
  #dhcg-close{position:fixed;
    top:calc(env(safe-area-inset-top,0px) + 10px);
    right:calc(env(safe-area-inset-right,0px) + 10px);
    min-height:44px;min-width:64px;padding:5px 14px;
    background:var(--ochre,#00c8a0);border-color:var(--ochre,#00c8a0);color:var(--ink,#07111d)}
}
#dhcg-info{padding:18px 20px}
#dhcg-info h2{margin:0 0 2px;font-size:20px}
#dhcg-info .by{font-size:11px;opacity:.65;display:flex;align-items:center;gap:6px;margin:0 0 14px}
#dhcg-info .by img{width:20px;height:20px;border-radius:50%}
#dhcg-stat{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 14px}
#dhcg-stat div{border:1px solid var(--line,#1b3346);border-radius:3px;padding:6px 10px}
#dhcg-stat b{display:block;font-size:15px;font-variant-numeric:tabular-nums}
#dhcg-stat span{font-size:9px;letter-spacing:.12em;text-transform:uppercase;opacity:.55}
#dhcg-traits{list-style:none;margin:0;padding:0;font-size:11.5px}
#dhcg-traits li{display:grid;grid-template-columns:1fr auto auto;gap:10px;align-items:baseline;
  padding:6px 0;border-top:1px solid var(--line,#1b3346)}
#dhcg-traits .sl{font-size:9px;letter-spacing:.1em;text-transform:uppercase;opacity:.45;display:block}
#dhcg-traits .tr{font-size:9px;letter-spacing:.1em;text-transform:uppercase}
#dhcg-traits .rt{font-size:10px;opacity:.6;font-variant-numeric:tabular-nums}
/* The trait name is a link now. It must NOT look like the ochre buttons
   elsewhere in the panel -- forty of them down a list would turn the trait
   table into a wall of colour and bury the tier chips, which are the thing
   being compared. So it inherits the body colour and earns an underline on
   hover, the convention for text that happens to be a link. The whole cell is
   the target, not just the word, because the row is already a grid and a 11px
   word is a small thing to hit on a phone. */
/* text-align:left IS LOad-BEARING. flexbox.css carries a bare `a{text-align:
   center}` that applies to every anchor on the platform, and this cell was a
   <span> until the trait names became links -- so turning them into links
   centred the whole trait list and nothing in this file said why. The same
   rule is why `color:inherit` is here: the global sets a{color:#00c8a0}.
   Anything given to .tn has to re-state what the element default was. */
#dhcg-traits .tn{display:block;text-align:left;color:inherit;text-decoration:none;border-radius:2px}
#dhcg-traits .tn:hover,#dhcg-traits .tn:focus-visible{color:var(--ochre,#00c8a0)}
/* The NAME carries the underline, not the whole cell: the slot and the
   "N of 226 wear this" line are context, and underlining all three reads as
   three separate links. It is its own span because a bare text node cannot be
   selected, and text-decoration on the <a> would propagate to the children
   with no way for them to drop it. */
#dhcg-traits .tn:hover .nm,#dhcg-traits .tn:focus-visible .nm{
  text-decoration:underline;text-underline-offset:2px}
#dhcg-traits .tn:focus-visible{outline:2px solid var(--ochre,#00c8a0);outline-offset:2px}
/* Only ever shown on your own Fighters -- see the note above open(). */
#dhcg-get{display:none;align-items:center;gap:7px;margin:0 0 14px;text-decoration:none;
  border:1px solid var(--ochre,#00c8a0);color:var(--ochre,#00c8a0);font-size:10px;
  letter-spacing:.1em;text-transform:uppercase;padding:7px 12px;border-radius:2px}
#dhcg-get.on{display:inline-flex}
#dhcg-get:hover{background:var(--ochre,#00c8a0);color:var(--ink,#07111d)}
#dhcg-get small{letter-spacing:0;text-transform:none;opacity:.7;font-size:10px}
.dhcg-acts{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 14px}
.dhcg-acts #dhcg-get{margin:0}
/* Same shape as the download beside it -- they are the two things you do
   with a Fighter you own, and one looking like a button while the other
   looks like a link would imply one of them is the real one. */
#dhcg-share,#dhcg-mint{display:none;align-items:center;gap:7px;text-decoration:none;
  font-size:11px;letter-spacing:.08em;text-transform:uppercase;
  border:1px solid var(--ochre,#00c8a0);color:var(--ochre,#00c8a0);padding:7px 12px}
#dhcg-share.on,#dhcg-mint.on{display:inline-flex}
#dhcg-share:hover,#dhcg-mint:hover{background:var(--ochre,#00c8a0);color:var(--ink,#07111d)}
/*
 * MINTED READS DIFFERENTLY FROM MINTABLE. The same shape, because it sits in
 * the same row, but filled rather than outlined: one is an invitation and the
 * other is a statement of fact, and a player should be able to tell which
 * without reading the word.
 */
#dhcg-mint.done{background:var(--ochre,#00c8a0);color:var(--ink,#07111d);cursor:default}
#dhcg-mint.done:hover{opacity:.85}
/* The four ranks, ahead of the raw stats: where it places is the headline,
   what it is made of is the detail. */
/*
 * A GRID, NOT A WRAPPING FLEX ROW, and auto-FILL rather than auto-fit.
 *
 * Three things went wrong with flex here. Tiles grew a second line (the
 * "under its build" note) and align-items:flex-end left the rest of the
 * row sitting at odd heights. The heading and the count queued up as
 * ordinary items and landed wherever the wrap put them -- halfway up the
 * middle of the strip. And making the tiles grow to share the row left a
 * single leftover tile stretched across the full width on its own.
 *
 * A grid fixes all three: equal columns, rows that stretch together, and
 * -- because auto-FILL keeps the empty tracks that auto-fit would
 * collapse -- a last row with one tile in it stays one tile wide.
 */
#dhcg-rank{display:grid;grid-template-columns:repeat(auto-fill,minmax(104px,1fr));
  gap:8px;margin:0 0 12px}
#dhcg-rank div{border:1px solid var(--line,#1b3346);padding:6px 10px;min-width:0}
#dhcg-rank b{display:block;font-size:16px;font-variant-numeric:tabular-nums;color:var(--ochre,#00c8a0)}
#dhcg-rank span{font-size:8.5px;letter-spacing:.1em;text-transform:uppercase;opacity:.55}
/* A WHOLE LINE OF ITS OWN, and last whatever order it was built in. */
#dhcg-rank .of{grid-column:1/-1;order:9;border:0;padding:0;margin:-2px 0 0;
  font-size:9.5px;letter-spacing:.08em;text-transform:uppercase;opacity:.45;min-width:0}
/* The proven strip: the same tiles, plus a line under each saying where the
   traits put the same Fighter. Tinted away from the ochre of the claimed
   strip so the two are not mistaken for one row of eight numbers. */
#dhcg-proven{display:grid;grid-template-columns:repeat(auto-fill,minmax(146px,1fr));
  gap:8px;margin:0 0 12px}
#dhcg-proven div{border:1px solid rgba(0,200,160,.22);padding:6px 10px;min-width:0}
#dhcg-proven b{display:block;font-size:16px;font-variant-numeric:tabular-nums;color:#e6b800}
#dhcg-proven span{font-size:8.5px;letter-spacing:.1em;text-transform:uppercase;opacity:.55;display:block}
#dhcg-proven em{font-style:normal;font-size:8.5px;letter-spacing:.06em;opacity:.5;display:block;margin-top:3px}
#dhcg-proven em.up{color:#00c8a0;opacity:.95}
#dhcg-proven em.dn{color:#e0466b;opacity:.95}
/* The heading above and the count below, each on its own line, with
   order so neither can be dragged into the middle of the tiles by a
   wrap. This block is built by string concatenation and the heading is
   emitted first, but order is what actually holds it there. */
#dhcg-proven .hd{grid-column:1/-1;order:0;border:0;padding:0;margin:0 0 -2px;
  font-size:9.5px;letter-spacing:.08em;opacity:.5}
#dhcg-proven .of{grid-column:1/-1;order:9;border:0;padding:0;margin:-2px 0 0;
  font-size:9.5px;letter-spacing:.08em;opacity:.5}
</style>

<div id="dhcg-veil" role="dialog" aria-modal="true" aria-labelledby="dhcg-name">
  <div id="dhcg-panel">
    <div class="big" id="dhcg-big"></div>
    <div id="dhcg-info">
      <button type="button" id="dhcg-close">Close</button>
      <h2 id="dhcg-name"></h2>
      <p class="by" id="dhcg-by"></p>
      <div class="dhcg-acts">
        <a id="dhcg-get" href="#" download>&#8595; Full size <small>1000px PNG</small></a>
        <?php /* target=_blank: the composer must not replace the Collection
                 the player is still browsing. */ ?>
        <a id="dhcg-share" href="#" target="_blank" rel="noopener">&#120143; Share</a>
        <?php /* Same tab for the mint page (it is part of the platform and
                 the panel is a dead end once you have decided), a new one for
                 an explorer (that is somebody else's site). The JS sets
                 target per case. */ ?>
        <a id="dhcg-mint" href="#" rel="noopener">&#9939; Mint</a>
      </div>
      <div id="dhcg-rank"></div>
      <div id="dhcg-proven"></div>
      <div id="dhcg-stat"></div>
      <ul id="dhcg-traits"></ul>
    </div>
  </div>
</div>

<script>
(function () {
  var veil = document.getElementById('dhcg-veil');
  var big  = document.getElementById('dhcg-big');
  var BASE = <?php echo json_encode($dhcm_base); ?>;
  var ARM  = <?php echo (int)DHCF_ONE_ARM_SPLIT; ?>;
  /* Whether this page's address should name the open Fighter. */
  var DEEPLINK = <?php echo $dhcm_deeplink ? 'true' : 'false'; ?>;

  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : s; return d.innerHTML; }

  var ME = <?php echo (int)$dhcm_user; ?>;

  /* The four axes, in the order dhcf_rank_axes() defines them, so the strip
     and the share sentence cannot disagree with the assembler's preview. */
  var AXES = <?php
    $ax = array();
    foreach (dhcf_rank_axes() as $k => $l) $ax[] = array($k, $l);
    echo json_encode($ax);
  ?>;

  /*
   * THE PROVEN AXES, and for each one the claimed axis it tests. Built from
   * dhca_proven_axes() so the pairing lives in one place: the arithmetic that
   * produces the number, the sort button on the Collection and this strip all
   * read the same table, and "Toughest" cannot come to mean survival here and
   * health there.
   */
  var PAXES = <?php
    $pax = array();
    if (function_exists('dhca_proven_axes')) {
      foreach (dhca_proven_axes() as $k => $m) $pax[] = array($k, $m['label'], $m['claim'], $m['unit']);
    }
    echo json_encode($pax);
  ?>;

  /*
   * THE SHARE SENTENCE.
   *
   * Written here rather than through db.php's shareOnXButton() because this
   * one is built in the browser from whichever Fighter is open, and because
   * the interesting claim is the RANK, not the score -- "#4 deadliest of 108"
   * says something a stranger can weigh, where "6,846" says nothing at all.
   * Only the two best placements are named: four of them reads as a stat
   * dump, and X truncates anyway.
   *
   * X counts every URL as 23 characters whatever its length, which is what
   * the budget below accounts for -- the same arithmetic shareOnXUrl() does
   * server-side.
   */
  /*
   * THE TAIL IS A CALL TO ACTION, not just a tag. A bare @skulliance tells
   * a stranger scrolling past who made the thing and nothing about why they
   * should care; the point of the post is the next player, not the credit.
   * THE ARTIST IS CREDITED IN EVERY POST, in its own paragraph under the
   * invitation -- a blank line between them, so the credit reads as a
   * separate statement rather than a second sentence of the pitch. None of this exists without Maxingo's art, and a Fighter
   * going out into the world uncredited is the wrong default -- so it is
   * part of the tail rather than something a player has to remember. It
   * sits after the invitation rather than in front of it because the post
   * is an invitation first; the credit is a fact it carries, not its
   * opening line.
   *
   * The whole tail costs ~104 characters, which is why the stat sentence
   * below is conditional: the credit and the invitation both matter more
   * than the health number, so the stats are what drops if there is ever
   * not room.
   */
  var X_HANDLE = 'Join @skulliance to assemble your own Fighter and battle other players in the Arena!\n\nArt by @MMAXI404';

  /*
   * THE SAME POST IN THE PLATFORM'S OWN VOICE.
   *
   * User 1 can share any Fighter, and the point of that is the Skulliance X
   * account showcasing what players have built. The player tail cannot be
   * reused for it: "Join @skulliance" is the account tagging itself, which
   * reads as a mistake and spends 12 characters saying nothing. The
   * invitation still has to be there -- a showcase that does not ask anyone
   * to play is just a picture -- so it is the same sentence with the
   * self-tag removed.
   *
   * The artist credit is NOT optional in either voice. A Fighter going out
   * uncredited is the wrong default, and more so from the brand account.
   */
  var X_SHOWCASE = 'Assemble your own Fighter and battle other players in the Arena.\n\nArt by @MMAXI404';

  /*
   * showcase = the platform posting about somebody else's Fighter, which is
   * what user 1 gets on a Fighter they do not own. Two things change and
   * nothing else does:
   *
   *   - THE BUILDER IS NAMED, AND FIRST. The whole reason to post is that a
   *     player made this, so the sentence leads with them rather than with
   *     the Fighter. A player sharing their own does not need telling who
   *     they are, which is why the default voice has never carried it.
   *
   *   - PLAIN TEXT, NOT AN @. f.owner is a Discord username; the platform
   *     stores no X handle for anybody, so an @ in front of it would tag
   *     whichever stranger happens to hold that name on X. Naming them in
   *     words credits them and tags nobody by accident.
   */
  function shareText(f, showcase) {
    var best = AXES.map(function (a) { return { label: a[1], rank: f.rank[a[0]] }; })
                   .sort(function (x, y) { return x.rank - y.rank; })
                   .slice(0, 2)
                   .map(function (r) { return '#' + r.rank.toLocaleString() + ' ' + r.label.toLowerCase(); });

    var handle = showcase ? X_SHOWCASE : X_HANDLE;
    var who    = (showcase && f.owner) ? f.owner + ' assembled ' : '';

    var body = who + f.name + ' - ' + best.join(', ') + ' of ' +
               f.rankOf.toLocaleString() + ' DHC Fighters.';
    /* What it is made of, only if it fits. */
    var tail = ' ' + f.pow + ' power, ' + f.hp + ' health, assembled from ' +
               f.parts.length + ' earned traits.';
    /* "X assembled Y ... assembled from 9 traits" says it twice. */
    if (who) tail = ' ' + f.pow + ' power, ' + f.hp + ' health, from ' +
                    f.parts.length + ' earned traits.';
    var limit = 280 - 24 - ('\n\n' + handle).length;
    if ((body + tail).length <= limit) body += tail;
    if (body.length > limit) body = body.slice(0, limit - 1).replace(/\s+\S*$/, '') + '…';
    return body + '\n\n' + handle;
  }

  function shareHref(f, showcase) {
    /* The link names the Fighter so the post lands on it, not on the front
       of the Collection. */
    var url = 'https://skulliance.io/staking/dhcgallery.php?fighter=' + f.serial;
    return 'https://x.com/intent/post?text=' + encodeURIComponent(shareText(f, showcase)) +
           '&url=' + encodeURIComponent(url);
  }
  function open(f) {
    // The same layer list the card used, so this is the card at a larger size
    // rather than a second opinion about draw order -- but pointed at the
    // 1000px masters. This is the only place a Fighter is shown big enough for
    // the detail in Maxingo's art to be worth the bytes.
    big.innerHTML = f.layers.map(function (l) {
      var st = (l.n ? 'transform:translateY(' + l.n + '%);' : '') +
               (l.k === 'right' ? 'clip-path:inset(0 0 0 ' + ARM + '%)'
                : l.k === 'left' ? 'clip-path:inset(0 ' + (100 - ARM) + '% 0 0)' : '');
      return '<img alt="" src="' + esc(BASE + '/1000/' + l.c + '/' + l.s + '.png') + '"' +
             (st ? ' style="' + st + '"' : '') + '>';
    }).join('');

    document.getElementById('dhcg-name').textContent = f.name;
    document.getElementById('dhcg-by').innerHTML =
      '<img alt="" src="' + esc(f.avatar) + '"> assembled by ' + esc(f.owner) +
      ' · <a href="dhcgallery.php?owner=' + f.ownerId + '" style="color:var(--ochre,#00c8a0)">'
      /* The count makes the link an actual invitation -- "see their 27
         Fighters" is worth a click in a way "see their Fighters" is not.
         Falls back to the bare wording if the caller did not send one,
         rather than rendering "see their 0 Fighters". */
      + (f.ownerN > 0
          ? 'see their ' + f.ownerN.toLocaleString() + ' Fighter' + (f.ownerN === 1 ? '' : 's')
          : 'see their Fighters')
      + '</a>';

    var get = document.getElementById('dhcg-get');
    var mine = ME > 0 && f.ownerId === ME;

    /*
     * SHARE AND DOWNLOAD ARE OWNER-ONLY, WITH ONE ACCOUNT EXEMPT.
     *
     * The rule and its reason stand: a flattened, ready-to-post picture of
     * somebody's assembly is theirs to hand out, and a post written in their
     * voice about a Fighter they did not build is not a share.
     *
     * User 1 is the platform's own account, and it is the one that posts the
     * Collection to X. Showcasing what players have built is the point of
     * that account, and it could not do it: the only Fighters it could reach
     * were its own, which is the least interesting slice of the Collection.
     * So it may share and download any of them, and when the Fighter is not
     * its own the post is rewritten to credit the builder -- see shareText().
     *
     * SERVER-SIDE IS WHERE THIS IS DECIDED. ME comes from the session, but
     * these two lines only draw buttons; dhc-download.php checks the same
     * rule again against the session before it streams a byte, because a
     * hidden button is not a permission.
     */
    var staff  = ME === 1 && !mine;
    var canUse = mine || ME === 1;

    get.classList.toggle('on', canUse);
    get.href = canUse ? 'dhc-download.php?serial=' + f.serial : '#';
    get.title = staff ? 'Download ' + f.owner + "'s Fighter at full size" : '';

    /*
     * MINT: ON CHAIN, MINTABLE, OR NOTHING AT ALL.
     *
     * The payload carries facts (`mint.tx` if it is confirmed on MAINNET,
     * `mint.open` for whichever network a player could mint on today) and
     * ownership is decided here, where it already is for the other two
     * buttons -- the Collection has the session and ajax/dhc-fighter.php does
     * not, so a server-side "should this button exist" would have had to be
     * answered twice and would have disagreed with itself eventually.
     *
     * "On chain" shows to EVERYONE, because it is public truth about the
     * collection and a visitor looking at a minted Fighter should be able to
     * go and see it. "Mint" shows only to the owner -- nobody else can.
     *
     * NOT SHOWN AT ALL when neither applies, rather than greyed out: a
     * disabled button on an unminted Fighter while the mint is shut is a
     * promise the page cannot keep, and players ask about it for weeks.
     */
    var mint = document.getElementById('dhcg-mint');
    var mi   = f.mint || {};
    if (mi.tx) {
      mint.className = 'on done';
      mint.href = mi.tx;
      mint.target = '_blank';
      mint.textContent = '\u26D3 On chain';
      mint.title = mi.asset ? 'Look up ' + mi.asset + ' on Cardanoscan' : 'Look this up on Cardanoscan';
    } else if (mine && mi.test) {
      /* Already test-minted. Owner only -- a visitor must never see a free
         preprod token described as being on chain. */
      mint.className = 'on done';
      mint.href = mi.test;
      mint.target = '_blank';
      mint.textContent = '\u26D3 Test minted';
      mint.title = 'You minted this on the test network - look it up on Cardanoscan';
    } else if (mine && mi.open) {
      mint.className = 'on';
      /* By SERIAL. The panel knows the serial, the mint page preselects by
         serial, and the database id is nobody's business in a URL. */
      mint.href = 'dhcmint.php?fighter=' + f.serial;
      mint.target = '';
      mint.textContent = mi.open === 'preprod' ? '\u26D3 Test mint' : '\u26D3 Mint';
      mint.title = mi.open === 'preprod'
        ? 'Mint this on the test network - free, and worth nothing'
        : 'Mint this as an NFT on Cardano';
    } else {
      mint.className = '';
      mint.href = '#';
    }

    var share = document.getElementById('dhcg-share');
    share.classList.toggle('on', canUse);
    share.href = canUse ? shareHref(f, staff) : '#';
    /* Says which post is about to open. The two differ in voice, and
       finding that out on X is finding it out too late. */
    share.title = staff ? 'Post this to X as Skulliance, crediting ' + f.owner : '';

    /*
     * WARM THE CARD NOW, not when X asks for it.
     *
     * dhc-card.php renders on demand the first time: a 1000px composite of
     * every layer, then the 1200x630 card, then a disk write. That is
     * seconds. X's crawler fetches the image once, shortly after the
     * composer opens, and if it does not get an answer quickly it shows no
     * card at all -- and then caches that nothing for the URL, so the next
     * person to open the same link sees no card either.
     *
     * Opening your own Fighter is the earliest moment we know which card
     * might be wanted, and it is a long way before the Share click. One
     * cached JPEG, fetched by the browser and then thrown away: by the time
     * the crawler arrives the file is on disk and the request is a readfile.
     */
    /* canUse, not mine: user 1 opening somebody else's Fighter is the most
       likely share on the platform, and the crawler caches a miss. */
    if (canUse && f.serial) {
      var warm = new Image();
      warm.src = 'dhc-card.php?serial=' + f.serial;
    }

    /* The URL names the Fighter, so a share lands on it rather than on the
       front of the collection. replaceState, not pushState: opening a card
       should not add a history entry that Back then has to walk through. */
    if (DEEPLINK && f.serial) {
      try { history.replaceState(null, '', 'dhcgallery.php?fighter=' + f.serial); } catch (e) {}
    }

    var made = (f.created || '').replace(' ', ' · ').slice(0, 16);
    /* Rarity score first because it is what the board ranks on, then what the
       Arena will actually get: health from the torso, power from the weapon,
       and the fighting style the weapon decides. The two answer different
       questions and a collection should not imply they are the same one. */
    document.getElementById('dhcg-stat').innerHTML =
      '<div><b>' + f.score.toLocaleString() + '</b><span>Rarity score</span></div>' +
      '<div><b>' + f.hp + '</b><span>Health</span></div>' +
      '<div><b>' + f.pow + '</b><span>Power</span></div>' +
      '<div><b>' + f.crit + '%</b><span>Crit chance</span></div>' +
      (f.resist > 0 ? '<div><b>' + f.resist + '%</b><span>Damage resisted</span></div>' : '') +
      (f.assist > 0 ? '<div><b>' + f.assist + '%</b><span>Companion assist</span></div>' : '') +
      (f.charge > 1 ? '<div><b>&times;' + f.charge + '</b><span>Charge rate</span></div>' : '') +
      '<div><b style="font-size:11px">' + esc(f.kit.split(' — ')[0]) + '</b><span>In the Arena</span></div>' +
      /* WHAT IT HAS ACTUALLY DONE, next to what it is built to do.
         dhc_arena_fighters keeps these as career totals and the schema marks
         them public; nothing outside the Arena's own Crew picker was showing
         them, so a Collection page said everything about a Fighter except
         whether it wins. W/L rather than a bare pair, matching the picker at
         dhcarena.php so the two cannot read differently.
         A Fighter that has never been fielded has no row at all, which the
         LEFT JOIN turns into 0/0 -- said in words, because "0W / 0L" invites
         the reader to work out that it means untested. */
      '<div><b style="font-size:' + ((f.aw || f.al) ? '13px' : '11px') + '">'
        + ((f.aw || f.al) ? (f.aw + 'W / ' + f.al + 'L') : 'Not fought yet')
        + '</b><span>Arena record</span></div>' +
      '<div><b>' + f.parts.length + '</b><span>Traits</span></div>' +
      '<div><b>DHC2F' + f.serial + '</b><span>Number</span></div>' +
      '<div><b style="font-size:11px">' + esc(made) + '</b><span>Assembled</span></div>';

    /* WHERE IT PLACES, which is the thing worth saying out loud about a
       Fighter and the thing a share is built from. Same four axes and the
       same pool the assembler previews against, so a Fighter does not rank
       one way on the canvas and another here. */
    document.getElementById('dhcg-rank').innerHTML = f.rank
      ? AXES.map(function (a) {
          return '<div><b>#' + f.rank[a[0]].toLocaleString() + '</b><span>' + a[1] + '</span></div>';
        }).join('') + '<div class="of">of ' + f.rankOf.toLocaleString() + ' Fighters</div>'
      : '';

    /*
     * AND WHAT THE LEDGER MAKES OF THE SAME THREE CLAIMS.
     *
     * The strip above is read off the traits a Fighter is wearing: its torso
     * says it is tough, its weapon says it hits hard. This one is read off
     * what happened when it was fielded. Where they disagree is the most
     * interesting thing on the page -- a Fighter the traits rank 2nd toughest
     * that is 14th by what actually survived is a Fighter whose owner has
     * been fielding it wrong, or a torso the engine does not reward the way
     * the rarity table implies.
     *
     * BOTH RANKS ARE OUT OF THE SAME POPULATION. dhcgallery.php re-ranks the
     * claim over just the Fighters with a record, so subtracting one from the
     * other is meaningful; see $dhcg_cpool there. Without that the gap would
     * be an artefact of two different denominators.
     *
     * Absent entirely under DHCA_PROFILE_MIN battles: an unproven Fighter has
     * nothing to put here, and a strip of dashes reads as a broken panel
     * rather than as a new Fighter.
     */
    var pel = document.getElementById('dhcg-proven');
    var hasP = f.prank && PAXES.length && Object.keys(f.prank).length;
    if (!pel) { /* a host page without the strip */ }
    else if (!hasP) {
      pel.innerHTML = '';
    } else {
      /* The Fighter's OWN battle count belongs in the heading, beside the
         word Arena. In the footer next to "of 31" it read as though the 31
         Fighters had fought 12 battles between them. */
      var nb = (f.perf && f.perf.battles) ? f.perf.battles : 0;
      pel.innerHTML = '<div class="hd">In the Arena &middot; ' + nb.toLocaleString()
                    + (nb === 1 ? ' battle' : ' battles') + '</div>'
                    + PAXES.map(function (a) {
        var key = a[0], label = a[1], claim = a[2], unit = a[3];
        var pr  = f.prank[key];
        var val = (f.perf && f.perf[key] != null) ? f.perf[key] : 0;
        /* '% survived' already carries its own separator; 'dmg/battle' needs
           a space. Driven off the unit string so the PHP table stays the one
           place a unit is spelled. */
        var shown = unit.charAt(0) === '%' ? val + unit : val + ' ' + unit;
        var cr  = (f.crank && f.crank[claim]) ? f.crank[claim] : 0;
        /* cr - pr > 0 means the ledger places it HIGHER than its traits do
           (a smaller rank number is better), so the Fighter is beating what
           it was built to be. */
        var note = '';
        if (cr) {
          var gap = cr - pr;
          note = gap > 0 ? '<em class="up">beats its build, #' + cr.toLocaleString() + ' on traits</em>'
               : gap < 0 ? '<em class="dn">under its build, #' + cr.toLocaleString() + ' on traits</em>'
               :           '<em>exactly as built</em>';
        }
        return '<div><b>#' + pr.toLocaleString() + '</b><span>' + label + '</span>'
             + '<em>' + esc(shown) + '</em>' + note + '</div>';
      }).join('')
      + (f.edge === 'attack' ? '<div><b>&#9876;</b><span>Better attacking</span></div>' : '')
      + (f.edge === 'defend' ? '<div><b>&#128737;</b><span>Better defending</span></div>' : '')
      + '<div class="of">of ' + f.prankOf.toLocaleString() + ' Fighters with a record</div>';
    }

    /*
     * EVERY TRAIT IS A LINK INTO THE COLLECTION, filtered to itself -- the
     * same move as clicking a builder's name, and the question this panel
     * provokes ("who else has this?") had no answer before.
     *
     * CATEGORY AND SLUG BOTH. Nine slugs exist in two categories at once, so
     * ?trait=head:mk100 and ?trait=torso:mk100 are different traits with
     * different art; dhcgallery.php validates the pair against the rarity
     * table rather than trusting it.
     *
     * A PLAIN <a>, not a click handler that rewrites the grid. This panel is
     * shared with the assembler, where there is no grid to rewrite, and the
     * Collection's filters are already URLs -- so a link works identically
     * from both callers and the result is somewhere you can link back to.
     * No other parameter is carried: the trait is the new question, and
     * arriving with somebody else's tier filter still applied would silently
     * hide most of the answer.
     */
    document.getElementById('dhcg-traits').innerHTML = f.parts.map(function (p) {
      var worn = p.worn > 0 ? p.worn + ' of 226 wear this' : 'in no minted Fighter';
      var href = 'dhcgallery.php?trait=' + encodeURIComponent(p.cat + ':' + p.slug);
      return '<li><a class="tn" href="' + href + '"' +
             ' title="Show every Fighter wearing this ' + esc(p.slot) + '">' +
             '<span class="sl">' + esc(p.slot) + '</span>' +
             '<span class="nm">' + esc(p.name) + '</span>' +
             '<span class="sl" style="opacity:.4">' + worn + '</span></a>' +
             '<span class="tr t-' + p.tier + '">' + p.tier + '</span>' +
             '<span class="rt">' + p.pts + ' pts</span></li>';
    }).join('');

    veil.classList.add('on');
    document.getElementById('dhcg-close').focus();
  }

  function close() {
    veil.classList.remove('on');
    if (typeof window.DHC_MODAL === 'object' && window.DHC_MODAL
        && typeof window.DHC_MODAL.onClose === 'function') {
      var fn = window.DHC_MODAL.onClose;
      window.DHC_MODAL.onClose = null;   // one shot: a reload must not re-fire
      fn();
    }
    /* Drop the ?fighter= again so a refresh or a copied URL from here is the
       Collection, not whichever card happened to be open last. */
    try {
      var u = new URL(window.location.href);
      if (DEEPLINK && u.searchParams.has('fighter')) {
        u.searchParams.delete('fighter');
        history.replaceState(null, '', u.pathname + (u.search || '') + u.hash);
      }
    } catch (e) {}
  }


  document.getElementById('dhcg-close').addEventListener('click', close);
  veil.addEventListener('click', function (e) { if (e.target === veil) close(); });

  document.getElementById('dhcg-close').addEventListener('click', close);
  veil.addEventListener('click', function (e) { if (e.target === veil) close(); });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && veil.classList.contains('on')) close();
  });

  /* The two callers reach it through here rather than through globals the
     page happens to leave lying around. */
  window.DHC_MODAL = { open: open, close: close, onClose: null };
})();
</script>
<?php
}
?>
