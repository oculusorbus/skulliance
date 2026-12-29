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
/* Functions and constants only -- admin-lib gates nothing on its own, and
   the one function this page calls reads the session without touching it. */
require_once __DIR__ . '/admin-lib.php';

ta_install($conn);
/*
 * TWO PASSES OVER ONE LIST.
 *
 * The owner goes first. Most of what the audit finds is formulaic -- a
 * missing apostrophe, a number written #1 instead of #01 -- and those
 * are his call, not the artist's, and they are ONE call each rather than
 * twenty. So an admin sees the whole list plus a panel that settles a
 * whole rule at a stroke.
 *
 * What is left after that pass is what the artist opens: the names that
 * need somebody who can look at the picture and say what it is. They
 * never see the forty cards that were already dealt with, because a
 * reviewer who has to scroll past settled work to find the real question
 * stops reviewing.
 *
 * THE ADMIN CHECK IS READ-ONLY AND NEVER GATES. If it comes back false
 * -- a different host, an evicted session -- the page is simply the
 * artist's page, which is what it is for. Nothing is written to the
 * session from here.
 */
$tr_admin = function_exists('adminIsSuper') && adminIsSuper();

$tr_state = ta_review_state($conn);
$tr_rows  = $tr_admin ? $tr_state : ta_open_traits($conn);
$tr_conv  = ta_conventions();
$tr_idx   = ta_index();
$tr_rules = ta_blanket_rules();
$tr_done_rules = ta_settled($conn);
$tr_summary    = ta_rule_summary($conn);

/* How many cards the bulk decisions have already taken off the list. */
$tr_cleared = 0;
foreach ($tr_state as $r) if ($r['state'] !== 'open') $tr_cleared++;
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

/*
 * A SET IS DRAWN AS ONE THING. The cards inside a run are inset against a
 * darker ground with the set's heading above them, so it is visible at a
 * glance that these names are decided together rather than one at a time.
 */
.run { margin:22px 0; }
.run-head { background:#0f1a2a; border:1px solid var(--edge); border-bottom:none;
  border-radius:12px 12px 0 0; padding:14px 14px 10px; }
.run-head + .card, .run-head ~ .card { border-radius:0; border-top:none; margin:0; }
.run-head ~ .card:last-child { border-radius:0 0 12px 12px; }
.run-bare > .card { margin:14px 0; }
.run-kind { display:inline-block; font-size:.7rem; letter-spacing:.09em; text-transform:uppercase;
  color:var(--accent); border:1px solid var(--accent); border-radius:999px; padding:2px 9px; }
.run-head p { color:var(--dim); font-size:.9rem; margin:9px 0 0; }

/* The rest of the set, so a number or a strap can be judged against what
   it sits beside rather than in the abstract. */
.run-strip { display:flex; gap:10px; overflow-x:auto; margin-top:12px;
  padding-bottom:4px; -webkit-overflow-scrolling:touch; }
.run-strip figure { margin:0; flex:0 0 118px; }
.run-strip img { width:118px; height:84px; object-fit:contain; background:#0a111b;
  border-radius:7px; border:1px solid var(--edge); }
.run-strip figcaption { font-size:.73rem; line-height:1.35; margin-top:5px; color:var(--dim); }
.run-strip figcaption b { display:block; color:var(--ink); font-weight:600; }
.run-strip .role { display:block; color:var(--accent); font-variant-numeric:tabular-nums; }
.run-strip em { font-style:normal; color:var(--warn); }
.run-strip em.fine { color:var(--dim); }

/* The collection-wide questions, which are not about one trait. */
.rules { margin:18px 0 8px; }
.rules h2, .house h2 { font-size:1.15rem; margin:0 0 8px; }
.rcard .now { margin:0 0 10px; font-size:1rem; }
.tally { display:block; font-size:.8rem; color:var(--dim); font-weight:400; font-variant-numeric:tabular-nums; }
.rcard .why { font-size:.84rem; }
.card.is-settled { opacity:.55; border-style:dashed; }
.settled-by { margin:0 0 10px; font-size:.82rem; color:var(--ok);
  border-left:2px solid var(--ok); padding-left:9px; }
.settled-by b { color:var(--ink); }

.settled { margin:22px 0 10px; }
.settled h2 { font-size:1.15rem; margin:0 0 8px; }
.scard .now { margin:0 0 8px; font-size:1rem; }
.scard .why { font-size:.86rem; }
.eg { list-style:none; margin:10px 0 0; padding:0; font-size:.84rem; }
.eg li { padding:3px 0; border-top:1px solid var(--edge); }
.eg s { color:var(--dim); text-decoration-color:var(--dim); }
.eg b { color:var(--ok); font-weight:600; }
.eg li b::before { content:"\2192\00a0"; color:var(--dim); }

.house { margin-top:38px; border-top:1px solid var(--edge); padding-top:22px; }
.house h2 { font-size:1.15rem; margin:0 0 8px; }
.hcard .now { margin-top:0; }
.opts button { flex:0 1 auto; }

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
  <?php if ($tr_admin): ?>
    <p class="lede"><b>Admin view.</b> You are seeing all
    <?php echo count($tr_state); ?> traits, including the
    <?php echo (int) $tr_cleared; ?> already settled. The artist sees only the
    <?php echo count($tr_state) - $tr_cleared; ?> still open.</p>
  <?php else: ?>
    <p class="lede">These are the trait names that look inconsistent with the rest of the
    collection, ahead of minting. Each one has the artwork, what looks off, and a suggested
    name. <b>You have the final say</b> &mdash; agree, write your own, or say leave it alone.</p>
    <p class="lede">Nothing is renamed by this page. It collects your answers for review.</p>
  <?php endif; ?>
</header>

<?php if ($tr_admin): ?>
<section class="rules">
  <h2>Settle a whole rule at once</h2>
  <p class="lede">Each of these decides every trait it touches. A trait disappears from the
  artist's list once <b>all</b> of its issues are covered here &mdash; anything with a
  judgement call left on it stays open however many of these you answer.</p>

  <?php foreach ($tr_rules as $rule => $says):
    $n = 0; $still = 0;
    foreach ($tr_state as $r) foreach ($r['issues'] as $is) if ($is['rule'] === $rule) { $n++; break; }
    foreach ($tr_state as $r) {
      if ($r['state'] !== 'open') continue;
      foreach ($r['issues'] as $is) if ($is['rule'] === $rule) { $still++; break; }
    }
    $rd = $tr_done_rules[$rule] ?? '';
  ?>
  <div class="card rcard<?php echo $rd ? ' is-done' : ''; ?>"
       data-cat="_rule" data-slug="<?php echo htmlspecialchars($rule); ?>">
    <p class="now"><?php echo htmlspecialchars($tr_labels[$rule] ?? $rule); ?>
      <span class="tally"><?php echo (int) $n; ?> trait<?php echo $n === 1 ? '' : 's'; ?><?php
        echo $still !== $n ? ', ' . (int) $still . ' still open' : ''; ?></span></p>
    <div class="acts">
      <button type="button" data-dec="agree" class="<?php echo $rd === 'agree' ? 'on' : ''; ?>">Apply to all</button>
      <button type="button" data-dec="keep" class="<?php echo $rd === 'keep' ? 'on' : ''; ?>">Leave all as is</button>
    </div>
    <div class="why"><b>Apply to all</b> <?php echo htmlspecialchars($says[0]); ?></div>
    <div class="why"><b>Leave all</b> <?php echo htmlspecialchars($says[1]); ?></div>
    <div class="own"><input class="sug" type="hidden" value=""><textarea class="note"
      placeholder="Why, for the record (optional)"></textarea></div>
    <div class="saved"><?php echo $rd ? 'Saved' : ''; ?></div>
  </div>
  <?php endforeach; ?>
</section>
<?php endif; ?>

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
  $rel = $r['related'];

  /* A SET OPENS AS ONE BLOCK. Deciding one name in a numbered set, or one
     half of a weapon, changes what the others can be called, so the whole
     set is introduced once and its cards sit inside the same frame. */
  if ($r['group_first'] && $rel):
?>
<div class="run">
  <div class="run-head">
    <span class="run-kind"><?php echo $rel['kind'] === 'weapon' ? 'Two halves of one weapon' : 'A numbered set'; ?></span>
    <p><?php echo htmlspecialchars($rel['note']); ?></p>
    <div class="run-strip">
      <?php foreach ($rel['rows'] as $o): $ok = $o['cat'] . '/' . $o['slug']; ?>
      <figure>
        <img loading="lazy" alt="" src="dhc/web/250/<?php echo htmlspecialchars($ok); ?>.png"
             onerror="this.style.visibility='hidden'">
        <figcaption>
          <span class="role"><?php echo htmlspecialchars($o['role']); ?></span>
          <b><?php echo htmlspecialchars($o['name']); ?></b>
          <?php if ($o['fix'] !== ''): ?>
            <em>becomes <?php echo htmlspecialchars($o['fix']); ?></em>
          <?php else: ?>
            <em class="fine">no change needed</em>
          <?php endif; ?>
        </figcaption>
      </figure>
      <?php endforeach; ?>
    </div>
  </div>
<?php elseif ($r['group_first']): ?>
<div class="run run-bare">
<?php endif; ?>
<div class="card<?php echo $a ? ' is-done' : ''; ?><?php echo ($r['state'] ?? '') === 'settled' ? ' is-settled' : ''; ?>"
     data-cat="<?php echo htmlspecialchars($r['cat']); ?>"
     data-slug="<?php echo htmlspecialchars($r['slug']); ?>">
  <?php if (($r['state'] ?? '') === 'settled'): ?>
    <p class="settled-by">Settled by rule &mdash;
      <?php echo htmlspecialchars(implode(', ', array_map(function ($k) use ($tr_labels) {
        return strtolower($tr_labels[$k] ?? $k); }, array_keys($r['by'])))); ?>.
      Becomes <b><?php echo htmlspecialchars($r['outcome']); ?></b>. The artist does not see this one.</p>
  <?php endif; ?>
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
<?php if ($r['group_last']): ?></div><?php endif; ?>
<?php endforeach; ?>

<section class="house">
  <h2><?php echo count(array_filter($tr_conv, function ($c) use ($tr_ans, $tr_admin) {
        return $tr_admin || !isset($tr_ans['_house/' . $c['key']]); })); ?>
      questions about the whole collection</h2>
  <p class="lede">These are not about one trait. Each one is a house rule that decides
  several names at once, so it is asked once here rather than on every card. The traits
  it affects are shown underneath it.</p>

  <?php foreach ($tr_conv as $c): $ck = '_house/' . $c['key'];
        $ca = isset($tr_ans[$ck]) ? $tr_ans[$ck] : null;
        if ($ca && !$tr_admin) continue; ?>
  <div class="card hcard<?php echo $ca ? ' is-done' : ''; ?>"
       data-cat="_house" data-slug="<?php echo htmlspecialchars($c['key']); ?>">
    <p class="now"><?php echo htmlspecialchars($c['question']); ?></p>
    <div class="why"><?php echo htmlspecialchars($c['plain']); ?></div>
    <div class="run-strip">
      <?php foreach ($c['examples'] as $ex): $ek = $ex[0] . '/' . $ex[1];
            $en = $tr_idx[$ex[0]][$ex[1]]['name'] ?? $ex[1]; ?>
      <figure>
        <img loading="lazy" alt="" src="dhc/web/250/<?php echo htmlspecialchars($ek); ?>.png"
             onerror="this.style.visibility='hidden'">
        <figcaption><b><?php echo htmlspecialchars($en); ?></b></figcaption>
      </figure>
      <?php endforeach; ?>
    </div>
    <div class="acts opts">
      <?php foreach ($c['options'] as $opt): ?>
        <button type="button" data-dec="rename" data-value="<?php echo htmlspecialchars($opt); ?>"
          class="<?php echo ($ca && $ca['decision'] === 'rename' && $ca['suggested'] === $opt) ? 'on' : ''; ?>"><?php
          echo htmlspecialchars($opt); ?></button>
      <?php endforeach; ?>
      <button type="button" data-dec="keep" class="<?php echo ($ca && $ca['decision'] === 'keep') ? 'on' : ''; ?>">Not sure / leave it</button>
    </div>
    <div class="own show">
      <input class="sug" type="hidden" value="<?php echo htmlspecialchars($ca['suggested'] ?? ''); ?>">
      <textarea class="note" placeholder="Anything worth saying about it (optional)"><?php
        echo htmlspecialchars($ca['note'] ?? ''); ?></textarea>
    </div>
    <div class="saved"><?php echo $ca ? 'Saved' : ''; ?></div>
  </div>
  <?php endforeach; ?>
</section>

<?php if ($tr_summary): ?>
<section class="settled">
  <h2>For reference: what was already decided</h2>
  <p class="lede">These were applied across the whole collection in one go rather than trait by
  trait, which is why the list above was short. <b>None of it needs an answer</b> &mdash; it is
  here so you can see what happened to the traits you were not asked about. If one looks wrong,
  say so: it does not undo anything, it puts it in front of Jeremiah before the names are
  locked.</p>

  <?php foreach ($tr_summary as $c): $ck = '_ruleack/' . $c['rule'];
        $ca = isset($tr_ans[$ck]) ? $tr_ans[$ck] : null; ?>
  <div class="card scard<?php echo $ca ? ' is-done' : ''; ?>"
       data-cat="_ruleack" data-slug="<?php echo htmlspecialchars($c['rule']); ?>">
    <p class="now"><?php echo htmlspecialchars($c['label']); ?>
      <span class="tally"><?php echo (int) $c['count']; ?>
        trait<?php echo $c['count'] === 1 ? '' : 's'; ?></span></p>
    <div class="why"><?php echo htmlspecialchars($c['does']); ?></div>
    <?php if ($c['examples']): ?>
      <ul class="eg">
        <?php foreach ($c['examples'] as $e): ?>
          <li><s><?php echo htmlspecialchars($e['from']); ?></s>
              <b><?php echo htmlspecialchars($e['to']); ?></b></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <div class="acts">
      <button type="button" data-dec="agree" class="<?php echo ($ca && $ca['decision'] === 'agree') ? 'on' : ''; ?>">Looks right</button>
      <button type="button" data-dec="keep" class="<?php echo ($ca && $ca['decision'] === 'keep') ? 'on' : ''; ?>">I'd do it differently</button>
    </div>
    <div class="own show">
      <input class="sug" type="hidden" value="">
      <textarea class="note" placeholder="If you'd do it differently, what would you do?"><?php
        echo htmlspecialchars($ca['note'] ?? ''); ?></textarea>
    </div>
    <div class="saved"><?php echo $ca ? 'Saved' : ''; ?></div>
  </div>
  <?php endforeach; ?>
</section>
<?php endif; ?>

<p class="done-note">That is the whole list. Thank you.</p>

</div>
<script>
(function () {
  var total = <?php echo count($tr_rows) + count($tr_conv); ?>;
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
      if (d && d.ok) {
        tell.textContent = 'Saved'; card.classList.add('is-done'); paint();
        /* A rule decides other cards too, so the page has to be re-read
           rather than patched in forty places. */
        if (card.dataset.cat === '_rule') { tell.textContent = 'Saved - reloading'; location.reload(); }
      }
      else { tell.className = 'saved bad'; tell.textContent = (d && d.why) || 'Could not save'; }
    }).catch(function () {
      tell.className = 'saved bad';
      tell.textContent = 'Could not save - check your connection and tap again';
    });
  }
  function clear(card) {
    var tell = card.querySelector('.saved');
    tell.className = 'saved'; tell.textContent = 'Clearing...';
    fetch('ajax/trait-review-save.php', {
      method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({ category: card.dataset.cat, slug: card.dataset.slug,
                                  decision: 'clear' }).toString()
    }).then(function (r) { return r.json(); }).then(function () {
      tell.textContent = ''; paint();
      if (card.dataset.cat === '_rule') location.reload();
    }).catch(function () { tell.className = 'saved bad'; tell.textContent = 'Could not clear'; });
  }

  function queue(card, wait) {
    var k = card.dataset.cat + '/' + card.dataset.slug;
    clearTimeout(timers[k]);
    timers[k] = setTimeout(function () { send(card); }, wait);
  }

  document.querySelectorAll('.card').forEach(function (card) {
    card.querySelectorAll('.acts button').forEach(function (b) {
      b.addEventListener('click', function () {
        /* Pressing the chosen one again withdraws the answer. */
        if (b.classList.contains('on')) {
          b.classList.remove('on');
          card.classList.remove('is-done');
          card.querySelector('.own').classList.remove('show');
          clear(card);
          return;
        }
        card.querySelectorAll('.acts button').forEach(function (o) { o.classList.remove('on'); });
        b.classList.add('on');
        var own = card.querySelector('.own');
        var mine = b.dataset.dec === 'rename';
        /* A house-style button carries its own answer, so it is a complete
           decision the moment it is pressed - nothing to type. */
        if (b.dataset.value) {
          card.querySelector('.sug').value = b.dataset.value;
          queue(card, 0);
          return;
        }
        own.classList.toggle('show', mine);
        if (mine) {
          card.querySelector('.sug').focus();
          card.classList.remove('is-done');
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
