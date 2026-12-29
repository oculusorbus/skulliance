<?php
/*
 * trait-review.php -- the artist's page for curating trait names.
 *
 * PUBLIC, DELIBERATELY. It is handed to somebody outside the platform
 * who has no account and should not need one, so it includes db.php for
 * the connection and NOTHING ELSE -- no skulliance.php, no verify.php,
 * no header.php. Nothing on this page reads a session and nothing on it
 * depends on who is looking.
 *
 * ONE DECISION PER TRAIT, NOT PER FINDING. A trait with three things
 * wrong still has one name, and asking three times is how a reviewer
 * gives up half way down. ta_traits_to_review() does that grouping.
 *
 * ANSWERS SAVE AS THEY ARE MADE, one trait at a time, because the
 * alternative is a Save button at the end of forty-eight decisions and
 * a phone that locks on the way there.
 *
 * ANYONE WITH THE LINK CAN ANSWER. There is no key: the owner asked for
 * a link to hand over, and a password turns a two-minute favour into a
 * support conversation. Nothing here is destructive -- every answer is a
 * suggestion that the owner reads before anything is renamed, and the
 * admin page shows who said what.
 */
include 'db.php';
require_once __DIR__ . '/dhcfighters-config.php';
require_once __DIR__ . '/lib/trait-audit-lib.php';

ta_install($conn);
$tr_rows  = ta_traits_to_review();
$tr_ans   = ta_answers($conn);
$tr_done  = 0;
foreach ($tr_rows as $r) if (isset($tr_ans[$r['cat'] . '/' . $r['slug']])) $tr_done++;
$tr_labels = ta_rule_labels();
?>
<!doctype html>
<html lang="en">
<head>
<?php include __DIR__ . '/lib/favicon-head.php'; ?>
<title>Trait names to review - Skulliance</title>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<meta name="theme-color" content="#0d1522">
<style>
:root { --bg:#0d1522; --card:#121c2b; --edge:#1f2d42; --ink:#dfe7f2; --dim:#8da2bd;
        --ok:#3ecf8e; --warn:#e8b24a; --accent:#5aa9ff; }
* { box-sizing:border-box; -webkit-text-size-adjust:100%; }
html,body { margin:0; padding:0; background:var(--bg); color:var(--ink);
  font:16px/1.6 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; }
img { max-width:100%; display:block; }
.wrap { max-width:720px; margin:0 auto; padding:0 16px 64px; }
header { padding:26px 0 10px; }
h1 { font-size:1.4rem; margin:0 0 8px; }
.lede { color:var(--dim); font-size:.95rem; margin:0 0 6px; }

/* The count rides along at the top of the screen; on a list this long it
   is the only thing that says the end exists. */
.bar { position:sticky; top:0; z-index:5; background:var(--bg);
  padding:10px 0 12px; border-bottom:1px solid var(--edge); }
.bar b { color:var(--ok); }
.meter { height:6px; border-radius:3px; background:var(--edge); overflow:hidden; margin-top:8px; }
.meter i { display:block; height:100%; background:var(--ok); width:0; transition:width .25s; }

.card { background:var(--card); border:1px solid var(--edge); border-radius:12px;
  padding:14px; margin:14px 0; }
.card.is-done { border-color:var(--ok); }
.top { display:flex; gap:14px; align-items:flex-start; }
.art { width:92px; height:92px; flex:0 0 92px; border-radius:8px; background:#0a111b;
  object-fit:contain; }
.meta { min-width:0; flex:1 1 auto; }
.cat { font-size:.68rem; letter-spacing:.14em; text-transform:uppercase; color:var(--dim); }
.now { font-size:1.08rem; font-weight:600; margin:2px 0 0; word-break:break-word; }
.why { margin:12px 0 0; padding:11px 12px; background:#0e1726; border-left:3px solid var(--warn);
  border-radius:0 8px 8px 0; font-size:.9rem; color:#c6d4e8; }
.why + .why { margin-top:7px; }
.why b { color:var(--warn); display:block; font-size:.7rem; letter-spacing:.1em;
  text-transform:uppercase; margin-bottom:3px; }
.rec { margin:12px 0 0; font-size:.95rem; }
.rec span { color:var(--dim); font-size:.8rem; display:block; }
.rec b { font-size:1.08rem; color:var(--ok); word-break:break-word; }

.acts { display:flex; gap:8px; margin-top:12px; flex-wrap:wrap; }
.acts button { flex:1 1 auto; min-width:116px; min-height:46px; padding:10px 12px;
  border-radius:9px; border:1px solid var(--edge); background:#162234; color:var(--ink);
  font:inherit; font-size:.9rem; cursor:pointer; -webkit-appearance:none; appearance:none; }
.acts button:active { transform:translateY(1px); }
.acts button.on { border-color:var(--ok); background:#16302a; color:#eaf7f1; }
.own { margin-top:10px; display:none; }
.own.show { display:block; }
.own input, .own textarea { width:100%; padding:11px 12px; border-radius:9px;
  border:1px solid var(--edge); background:#0e1726; color:var(--ink); font:inherit;
  font-size:1rem; -webkit-appearance:none; appearance:none; }
.own textarea { margin-top:8px; min-height:62px; font-size:.92rem; }
.saved { font-size:.78rem; color:var(--ok); margin-top:8px; min-height:1em; }
.saved.bad { color:#ff9d9d; }

.who { background:var(--card); border:1px solid var(--edge); border-radius:12px;
  padding:14px; margin:16px 0; }
.who input { width:100%; padding:11px 12px; border-radius:9px; border:1px solid var(--edge);
  background:#0e1726; color:var(--ink); font:inherit; font-size:1rem; margin-top:8px;
  -webkit-appearance:none; appearance:none; }
.done-note { text-align:center; color:var(--dim); padding:26px 0; }
@media (max-width:420px) {
  .art { width:70px; height:70px; flex-basis:70px; }
  .acts button { min-width:100%; }
}
</style>
</head>
<body>
<div class="wrap">

<header>
  <h1>Trait names to review</h1>
  <p class="lede">These are the trait names that look inconsistent with the rest of the
  collection, ahead of minting. Each one has the artwork, what looks off, and a suggested
  name. <b>You have the final say</b> &mdash; agree, write your own, or say leave it alone.</p>
  <p class="lede">Nothing is renamed by this page. It collects your answers for review.</p>
</header>

<div class="who">
  <label for="who">Your name <span style="color:var(--dim);font-size:.85rem">(so we know whose answers these are)</span></label>
  <input id="who" type="text" placeholder="e.g. Maxingo" autocomplete="name">
</div>

<div class="bar">
  <span><b id="count"><?php echo (int) $tr_done; ?></b> of <?php echo count($tr_rows); ?> reviewed</span>
  <div class="meter"><i id="meter"></i></div>
</div>

<?php foreach ($tr_rows as $r):
  $key = $r['cat'] . '/' . $r['slug'];
  $a   = isset($tr_ans[$key]) ? $tr_ans[$key] : null;
  $dec = $a ? $a['decision'] : '';
?>
<div class="card<?php echo $a ? ' is-done' : ''; ?>" data-cat="<?php echo htmlspecialchars($r['cat']); ?>"
     data-slug="<?php echo htmlspecialchars($r['slug']); ?>">
  <div class="top">
    <img class="art" loading="lazy" alt=""
         src="dhc/web/250/<?php echo htmlspecialchars($key); ?>.png"
         onerror="this.style.visibility='hidden'">
    <div class="meta">
      <div class="cat"><?php echo htmlspecialchars($r['cat']); ?></div>
      <p class="now"><?php echo htmlspecialchars($r['name']); ?></p>
    </div>
  </div>

  <?php foreach ($r['issues'] as $is): ?>
    <div class="why"><b><?php echo htmlspecialchars($tr_labels[$is['rule']] ?? $is['rule']); ?></b>
      <?php echo htmlspecialchars($is['plain']); ?></div>
  <?php endforeach; ?>

  <?php if ($r['fix'] !== ''): ?>
    <p class="rec"><span>Suggested</span><b><?php echo htmlspecialchars($r['fix']); ?></b></p>
  <?php else: ?>
    <p class="rec"><span>No suggestion &mdash; this one needs your eye on the artwork</span></p>
  <?php endif; ?>

  <div class="acts">
    <?php if ($r['fix'] !== ''): ?>
      <button type="button" data-dec="agree" class="<?php echo $dec === 'agree' ? 'on' : ''; ?>">Use suggested</button>
    <?php endif; ?>
    <button type="button" data-dec="rename" class="<?php echo $dec === 'rename' ? 'on' : ''; ?>">My own name</button>
    <button type="button" data-dec="keep" class="<?php echo $dec === 'keep' ? 'on' : ''; ?>">Leave as is</button>
  </div>

  <div class="own<?php echo $dec === 'rename' ? ' show' : ''; ?>">
    <input class="sug" type="text" placeholder="Your name for this trait"
           value="<?php echo htmlspecialchars($a['suggested'] ?? ''); ?>">
    <textarea class="note" placeholder="Anything worth saying about it (optional)"><?php
      echo htmlspecialchars($a['note'] ?? ''); ?></textarea>
  </div>

  <div class="saved"><?php echo $a ? 'Saved' : ''; ?></div>
</div>
<?php endforeach; ?>

<p class="done-note">That is the whole list. Thank you.</p>

</div>
<script>
(function () {
  var total = <?php echo count($tr_rows); ?>;
  var who = document.getElementById('who');
  try { who.value = localStorage.getItem('tr-who') || ''; } catch (e) {}
  who.addEventListener('input', function () {
    try { localStorage.setItem('tr-who', who.value); } catch (e) {}
  });

  function paint() {
    var n = document.querySelectorAll('.card.is-done').length;
    document.getElementById('count').textContent = n;
    document.getElementById('meter').style.width = total ? (n / total * 100) + '%' : '0';
  }
  paint();

  /*
   * SAVES AS YOU GO, debounced per card. A Save button at the end of
   * forty-eight decisions is a phone locking on the way there, and a
   * save on every keystroke is a request per character.
   */
  var timers = {};
  function send(card) {
    var dec = card.querySelector('.acts button.on');
    if (!dec) return;
    var tell = card.querySelector('.saved');
    var body = new URLSearchParams({
      category: card.dataset.cat,
      slug:     card.dataset.slug,
      decision: dec.dataset.dec,
      suggested: card.querySelector('.sug').value,
      note:      card.querySelector('.note').value,
      who:       who.value
    });
    tell.className = 'saved'; tell.textContent = 'Saving...';
    fetch('ajax/trait-review-save.php', {
      method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body.toString()
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (d && d.ok) { tell.textContent = 'Saved'; card.classList.add('is-done'); paint(); }
      else { tell.className = 'saved bad'; tell.textContent = (d && d.why) || 'Could not save'; }
    }).catch(function () {
      tell.className = 'saved bad';
      tell.textContent = 'Could not save - check your connection and tap again';
    });
  }
  function queue(card, wait) {
    clearTimeout(timers[card.dataset.slug]);
    timers[card.dataset.slug] = setTimeout(function () { send(card); }, wait);
  }

  document.querySelectorAll('.card').forEach(function (card) {
    card.querySelectorAll('.acts button').forEach(function (b) {
      b.addEventListener('click', function () {
        card.querySelectorAll('.acts button').forEach(function (o) { o.classList.remove('on'); });
        b.classList.add('on');
        var own = card.querySelector('.own');
        var mine = b.dataset.dec === 'rename';
        own.classList.toggle('show', mine);
        if (mine) {
          card.querySelector('.sug').focus();
          /* Not saved yet: a rename with no name in it is not an answer. */
          card.querySelector('.saved').textContent = 'Type a name below';
          return;
        }
        queue(card, 0);
      });
    });
    card.querySelectorAll('.sug, .note').forEach(function (f) {
      f.addEventListener('input', function () {
        var on = card.querySelector('.acts button.on');
        if (!on || on.dataset.dec !== 'rename') return;
        if (!card.querySelector('.sug').value.trim()) return;
        queue(card, 700);
      });
    });
  });
}());
</script>
</body>
</html>
