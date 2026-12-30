<?php
/*
 * dhc-poll.php -- the poll panel, on every DHC page, at most once.
 *
 * INCLUDED FROM dhc-nav.php, which is the one file every DHC page already
 * pulls in exactly once -- the same reason the strip itself lives there. On
 * the pages whose nav sits inside the banner frame it would land on top of
 * the artwork, so dhc-hero.php renders it after closing the frame instead and
 * sets a flag so it is not drawn twice.
 *
 * IT RENDERS NOTHING unless there is an open poll, somebody is signed in, and
 * they have not already answered or waved it away. A panel that reappears is
 * a panel people learn to close without reading.
 */
if (!function_exists('dhc_poll_panel')):

/**
 * @param bool $preview Render it on the admin page regardless of whether the
 *        poll is open or already answered, with the submit disabled.
 *
 * A SWITCH YOU CANNOT SEE BEHIND IS A SWITCH YOU PRESS NERVOUSLY. This panel
 * only exists once the poll is live, which made "turn it on" and "find out
 * what it looks like" the same irreversible action -- on something that goes
 * out to every DHC page at once. The preview answers that without publishing
 * anything, and it is the REAL panel rather than a mock-up, so what is
 * approved is what ships.
 */
function dhc_poll_panel($conn, $userId, $preview = false) {
	static $drawn = false;
	if ((!$preview && $drawn) || $userId <= 0 || !$conn) return;

	require_once __DIR__ . '/lib/dhcpoll-lib.php';
	if (!$preview && !dhcpoll_is_open($conn)) return;

	$poll = dhcpoll_current();
	if (!$poll) return;
	if (!$preview) $drawn = true;

	/*
	 * ANSWERED ONCE IS ENOUGH. The results are swapped in by script right
	 * after voting, as the acknowledgement -- but a panel that keeps
	 * reappearing on every DHC page afterwards is clutter nobody can get rid
	 * of, and the one thing it could still collect is already collected.
	 */
	if (!$preview && dhcpoll_answer($conn, $poll['slug'], $userId) !== '') return;
	$mine = '';
	$res  = null;

	/* The split, read from the same setting the mint charges on, so the
	   breakdown under the slider is what would actually happen. */
	require_once __DIR__ . '/lib/dhcmint-state.php';
	$share = (int) dhcpoll_artist_share($conn);
	$disc  = dhcpoll_viewer_discount($conn, $userId);
?>
<style>
.dhcpoll{border:1px solid rgba(0,200,160,.22);background:linear-gradient(180deg,#0c1b2b,#081320);
  padding:18px 20px;margin:0 0 16px;position:relative;text-align:left;
  font-size:14px;color:#9fb6c8;line-height:1.55}
.dhcpoll[hidden]{display:none}
.dhcpoll h3{margin:0 0 6px;font-size:1rem;letter-spacing:.04em;color:#e6f2ff;text-wrap:balance}
.dhcpoll p{margin:0 0 8px}
.dhcpoll .why{font-size:13px;color:#c8d8e8;margin:0 0 8px;border-left:2px solid #00c8a0;
  padding-left:11px;line-height:1.55}
.dhcpoll .note{font-size:12.5px;color:#d7a93b;margin:0 0 14px}
.dhcpoll .shut{position:absolute;top:10px;right:12px;background:none;border:0;cursor:pointer;
  color:#446074;font-size:11px;letter-spacing:.1em;text-transform:uppercase;padding:8px 6px;
  min-height:40px}
.dhcpoll .shut:hover{color:#9fb6c8}

/* --- the slider ---------------------------------------------------- */
.dhcpoll .dial{margin:0 0 14px;max-width:680px}
.dhcpoll input[type=range]{width:100%;margin:0;accent-color:#00c8a0;cursor:pointer;height:28px}
.dhcpoll .ends{display:flex;justify-content:space-between;font-size:10.5px;letter-spacing:.1em;
  text-transform:uppercase;color:#3f5a6c;margin-top:-2px}
/* Unset until they move it: a thumb parked anywhere is an anchor, and a
   number under it is a suggestion. */
.dhcpoll .readout{font-size:1.5rem;color:#3f5a6c;margin:0 0 2px;font-variant-numeric:tabular-nums}
.dhcpoll.touched .readout{color:#fff}
.dhcpoll .ada{font-size:12px;color:#5a7888;min-height:1.2em;margin:0 0 10px}

/* --- where it goes ------------------------------------------------- */
.dhcpoll .split{display:grid;grid-template-columns:auto 1fr auto;gap:4px 10px;align-items:center;
  max-width:680px;margin:0 0 14px;font-size:12.5px;opacity:.35;transition:opacity .25s ease}
.dhcpoll.touched .split{opacity:1}
.dhcpoll .split .k{white-space:nowrap;color:#c8d8e8}
.dhcpoll .split .v{text-align:right;font-variant-numeric:tabular-nums;color:#c8d8e8;
  white-space:nowrap}
.dhcpoll .split .bar{height:7px;background:rgba(255,255,255,.07)}
.dhcpoll .split .bar i{display:block;height:100%;width:0;transition:width .25s ease}
.dhcpoll .split .artist i{background:#00c8a0}
.dhcpoll .split .treasury i{background:#d7a93b}
.dhcpoll .split small{grid-column:1/-1;color:#4e6a7c;font-size:11px;line-height:1.5}
.dhcpoll .split .you{font-size:11px;letter-spacing:.06em;text-transform:uppercase;color:#00c8a0}

.dhcpoll .acts{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.dhcpoll button.go{font:inherit;font-size:12px;letter-spacing:.1em;text-transform:uppercase;
  padding:11px 18px;min-height:44px;cursor:pointer;background:#00c8a0;border:1px solid #00c8a0;
  color:#07111d}
.dhcpoll button.go:disabled{background:transparent;border-color:#1d2d3d;color:#2f4557;cursor:default}
.dhcpoll button.never{font:inherit;font-size:12px;background:none;border:0;cursor:pointer;
  color:#5a7888;text-decoration:underline;padding:11px 4px;min-height:44px}
.dhcpoll button.never:hover{color:#ff9a9a}
.dhcpoll .thanks{color:#00c8a0;margin:0 0 8px}
.dhcpoll .again{font:inherit;font-size:12px;background:none;border:0;cursor:pointer;
  color:#5a7888;text-decoration:underline;padding:6px 4px;margin-left:4px}
.dhcpoll .again:hover{color:#00c8a0}
.dhcpoll .bad{color:#ff9a9a;margin:6px 0 0;font-size:12.5px}

/* --- results ------------------------------------------------------- */
.dhcpoll .res{margin:8px 0 0;max-width:680px}
.dhcpoll .res .big{font-size:1.1rem;color:#e6f2ff;margin:0 0 8px}
.dhcpoll .res .big b{color:#00c8a0}
.dhcpoll .hist{display:flex;align-items:flex-end;gap:3px;height:56px;margin:0 0 4px}
.dhcpoll .hist span{flex:1 1 0;background:rgba(0,200,160,.5);min-height:1px}
.dhcpoll .hist span.hot{background:#00c8a0}
.dhcpoll .histx{display:flex;justify-content:space-between;font-size:10.5px;color:#3f5a6c;
  letter-spacing:.08em}
@media (prefers-reduced-motion:reduce){
  .dhcpoll .split,.dhcpoll .split .bar i{transition:none}
}
</style>
<div class="dhcpoll" id="dhcpoll" data-slug="<?php echo htmlspecialchars($poll['slug']); ?>"
     <?php echo $preview ? 'data-preview="1"' : ''; ?>
     data-share="<?php echo $share; ?>" data-discount="<?php echo (int) $disc['percent']; ?>"
     data-min="<?php echo (int) $poll['min']; ?>" data-max="<?php echo (int) $poll['max']; ?>">
  <?php /* A snooze, not a dismissal -- see the script. */ ?>
  <button type="button" class="shut" id="dhcpoll-shut"
          title="Hide this for a few days">Not now</button>
  <h3><?php echo htmlspecialchars($poll['title']); ?></h3>
  <p><?php echo htmlspecialchars($poll['intro']); ?></p>
  <?php /* The commissioning point sits above the discount line, because it
           is the one that changes what somebody thinks is fair. */ ?>
  <p class="why"><?php echo htmlspecialchars($poll['why']); ?></p>
  <p class="note"><?php echo htmlspecialchars($poll['note']); ?></p>

  <div id="dhcpoll-ask"<?php echo $mine !== '' ? ' hidden' : ''; ?>>
    <p class="readout" id="dhcpoll-read">Drag to set a price</p>
    <p class="ada" id="dhcpoll-ada"></p>
    <div class="dial">
      <input type="range" id="dhcpoll-range" aria-label="A fair price to mint a Fighter, in US dollars"
             min="<?php echo (int) $poll['min']; ?>" max="<?php echo (int) $poll['max']; ?>"
             step="<?php echo (int) $poll['step']; ?>" value="<?php echo (int) $poll['min']; ?>">
      <div class="ends"><span>$<?php echo (int) $poll['min']; ?></span>
        <span>$<?php echo (int) $poll['max']; ?>+</span></div>
    </div>

    <?php
    /*
     * WHERE IT GOES, MOVING AS THEY DRAG.
     *
     * Most of the price is the artist's, and almost nobody knows that --
     * which makes every number people pick a guess about a thing they have
     * been told nothing about. Watching the artist's share climb as the
     * slider moves is the one piece of information that changes the answer,
     * and it is true rather than persuasive.
     */
    ?>
    <div class="split" id="dhcpoll-split">
      <span class="k">To the artist</span>
      <span class="bar artist"><i></i></span>
      <span class="v" id="dhcpoll-artist">&mdash;</span>
      <span class="k">To the treasury</span>
      <span class="bar treasury"><i></i></span>
      <span class="v" id="dhcpoll-treasury">&mdash;</span>
      <?php
      /*
       * SHOWN WHETHER OR NOT THEY HAVE ONE.
       *
       * A holder needs to see the number move -- they are pricing a different
       * thing from somebody paying list, and an Inner Circle member with
       * Diamond Skulls knowing they pay 25% less may well say a higher figure
       * is fair. And somebody with NO discount needs to see the row too,
       * because this is the first most of them will hear that holding
       * anything earns one. Hiding it from the people it could recruit is the
       * worst of both.
       */
      ?>
      <span class="k">You would pay</span>
      <span class="you" id="dhcpoll-you"><?php
        echo !empty($disc['percent'])
          ? 'after your ' . (int) $disc['percent'] . '% off'
          : 'no discount yet'; ?></span>
      <span class="v" id="dhcpoll-yours">&mdash;</span>
      <small><b style="color:#c8d8e8">Maxingo&rsquo;s <?php echo $share; ?>% does not move.</b>
        Every discount comes out of the treasury&rsquo;s share, and they are capped at exactly
        that share, so even the most discounted mint on the platform pays him in full.
        Watch his figure as you drag: it is the one that never changes, and it is the one
        that turns into new traits.
        <?php if (!empty($disc['percent'])): ?>
          <?php
          /*
           * A CAPPED LADDER MUST NOT LIST FIGURES THAT NEVER APPLY.
           *
           * It itemised the RAW contributions, so somebody holding twelve
           * Diamond Skulls read "12 Diamond Skulls 60%" against an applied
           * discount of 25 -- the skulls were really worth 5 once the tier
           * and the original collection had taken their share. Reported as
           * misleading, and it was: no part of that 60% ever existed.
           *
           * AND THE RAW TOTAL IS NOT NAMED EITHER. Saying "these come to 80%,
           * capped at 25%" reads as being denied 55 points -- it turns the
           * most generous outcome on the platform into a takeaway. The cap
           * is already explained a sentence above; what this line should do
           * is say they cleared it, not quantify what was trimmed.
           */
          ?>
          <?php if (!empty($disc['capped'])): ?>
            <br><b style="color:#00c8a0">Your <?php echo (int) $disc['percent']; ?>% off</b> &mdash;
            the most anyone can get, and you clear it several times over:
            <?php $bits = array();
                  foreach ($disc['parts'] as $pt) $bits[] = $pt['label'];
                  echo htmlspecialchars(implode(', ', $bits)); ?>.
          <?php else: ?>
            <br><b style="color:#00c8a0">Your <?php echo (int) $disc['percent']; ?>% off:</b>
            <?php $bits = array();
                  foreach ($disc['parts'] as $pt) $bits[] = $pt['label'] . ' ' . $pt['percent'] . '%';
                  echo implode(' &middot; ', array_map('htmlspecialchars', $bits)); ?>
          <?php endif; ?>
        <?php else: ?>
          <br><b style="color:#d7a93b">You have none yet.</b> Membership earns 5% off, Elite
          10%, Inner Circle 15%, each Diamond Skull another 5%, and holding anything from the
          original DHC2 collection 5% &mdash; up to 25% together.
        <?php endif; ?></small>
    </div>

    <div class="acts">
      <button type="button" class="go" id="dhcpoll-go" disabled><?php
        echo $preview ? 'Send it (preview - not recorded)' : 'Send it'; ?></button>
      <button type="button" class="never" id="dhcpoll-never">I would not mint at any price</button>
    </div>
  </div>

  <p class="thanks" id="dhcpoll-thanks"<?php echo $mine === '' ? ' hidden' : ''; ?>>
    Thanks &mdash; that is recorded.
    <button type="button" class="again" id="dhcpoll-again">Change my answer</button></p>
  <div class="res" id="dhcpoll-res"<?php echo $mine === '' ? ' hidden' : ''; ?>>
    <?php if ($res) echo dhc_poll_bars($poll, $res); ?>
  </div>
</div>
<script>
(function () {
  var box = document.getElementById('dhcpoll');
  if (!box) return;
  var range = document.getElementById('dhcpoll-range');
  var read  = document.getElementById('dhcpoll-read');
  var ada   = document.getElementById('dhcpoll-ada');
  var go    = document.getElementById('dhcpoll-go');
  var res   = document.getElementById('dhcpoll-res');
  var ask   = document.getElementById('dhcpoll-ask');
  var ta    = document.getElementById('dhcpoll-thanks');
  var RATE  = <?php echo json_encode(dhcpoll_rate()); ?>;
  var SHARE = parseInt(box.dataset.share, 10) || 0;
  var MINE  = parseInt(box.dataset.discount, 10) || 0;

  /*
   * "NOT NOW" IS A SNOOZE, NOT A DISMISSAL.
   *
   * Somebody closing this is usually in the middle of something, not
   * refusing -- and a permanent hide loses their answer for the sake of
   * their convenience once. It comes back in three days, which is long
   * enough not to nag and short enough to catch them while the poll is still
   * open. Answering is what makes it go away for good, and that is decided
   * on the server, not here.
   *
   * Stored as an expiry rather than a flag so there is nothing to clean up
   * when it lapses, and in localStorage because it is a preference about a
   * panel on this browser, not a fact about the person.
   */
  var SNOOZE_KEY = 'dhcpoll:' + box.dataset.slug + ':until';
  var SNOOZE_MS  = 3 * 24 * 60 * 60 * 1000;
  try {
    var until = parseInt(localStorage.getItem(SNOOZE_KEY) || '0', 10);
    if (until && Date.now() < until) box.hidden = true;
  } catch (e) {}

  document.getElementById('dhcpoll-shut').onclick = function () {
    box.hidden = true;
    try { localStorage.setItem(SNOOZE_KEY, String(Date.now() + SNOOZE_MS)); } catch (e) {}
  };

  function money(n) { return '$' + n.toFixed(2); }

  function paint() {
    var v = parseInt(range.value, 10);
    var top = parseInt(box.dataset.max, 10);
    read.textContent = '$' + v + (v >= top ? ' or more' : '');
    ada.textContent  = (RATE > 0 && v > 0)
      ? 'about ' + Math.round(v / RATE).toLocaleString() + ' ADA at today’s rate'
      : (v === 0 ? 'Free - the network fee only' : '');

    var artist = v * SHARE / 100, treas = v - artist;
    document.getElementById('dhcpoll-artist').textContent   = money(artist);
    document.getElementById('dhcpoll-treasury').textContent = money(treas);
    box.querySelector('.split .artist i').style.width   = SHARE + '%';
    box.querySelector('.split .treasury i').style.width = (100 - SHARE) + '%';

    /*
     * AND WHAT THIS PERSON ACTUALLY PAYS. The discount comes out of the
     * treasury's part, so the artist's figure above does not move -- which is
     * the point, and seeing it not move is what makes the claim believable.
     */
    /* Always filled: at 0% it simply equals the list price, which is the
       honest answer and still tells a non-holder what the row means. */
    var you = document.getElementById('dhcpoll-yours');
    if (you) you.textContent = money(v * (100 - MINE) / 100);
  }

  /*
   * NOTHING IS SET UNTIL THEY MOVE IT. The thumb has to sit somewhere, so it
   * sits at the floor -- but with no value, no number and no Send until an
   * input event says they chose it. A slider that already reads $25 has made
   * the suggestion this poll exists to avoid making.
   */
  range.addEventListener('input', function () {
    box.classList.add('touched');
    go.disabled = false;
    paint();
  });

  function send(choice) {
    var body = new URLSearchParams();
    body.append('slug', box.dataset.slug);
    body.append('choice', choice);
    fetch('ajax/dhc-poll-vote.php', { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body.toString() })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        /*
         * A FAILED VOTE USED TO DO NOTHING AT ALL -- no message, no change,
         * the button simply stopping. A poll that silently drops answers
         * collects a biased sample and looks broken while doing it, and the
         * person who hit it has no way to know which.
         */
        if (!d.ok) {
          var bad = document.createElement('p');
          bad.className = 'bad';
          bad.textContent = d.error || 'That did not save. Try again in a moment.';
          var old = box.querySelector('.bad');
          if (old) old.remove();
          ask.appendChild(bad);
          return;
        }
        ask.hidden = true;
        res.innerHTML = d.html || '';
        res.hidden = false;
        ta.hidden = false;
        requestAnimationFrame(function () {
          res.querySelectorAll('i[data-w]').forEach(function (i) { i.style.width = i.dataset.w; });
        });
      })
      .catch(function () {});
  }

  /* In preview nothing is recorded: the point is to see the panel, and an
     admin checking it over should not become one of its answers. */
  var PREVIEW = box.dataset.preview === '1';
  /*
   * CHANGING YOUR MIND IS WHAT THE SERVER WAS BUILT FOR -- the vote is an
   * upsert precisely so a first instinct is not the measurement. The UI had
   * removed the route and then promised it in the thanks line, which was the
   * worst of both. It reopens within the same visit; after that the panel
   * stays away, because a result that reappears on every DHC page is clutter
   * nobody can get rid of.
   */
  var again = document.getElementById('dhcpoll-again');
  if (again) again.onclick = function () {
    ask.hidden = false;
    res.hidden = true;
    ta.hidden  = true;
  };

  go.onclick = function () {
    if (go.disabled) return;
    if (PREVIEW) { go.textContent = 'Nothing sent - this is the preview'; return; }
    send(range.value);
  };
  document.getElementById('dhcpoll-never').onclick = function () {
    if (PREVIEW) { go.textContent = 'Nothing sent - this is the preview'; return; }
    send('no');
  };
}());
</script>
<?php
}

/**
 * The result, for somebody who has just answered.
 *
 * THE MEDIAN IS THE HEADLINE. One person dragging to the ceiling to be
 * generous, or to the floor to make a point, moves an average and barely
 * touches a median -- and the number that decides a price should not be
 * movable by two people with strong opinions.
 *
 * The histogram is buckets rather than every dollar: fifty one-pixel columns
 * is noise, and what anybody wants from it is the shape.
 */
function dhc_poll_bars($poll, $res) {
	$min = (int) $poll['min']; $max = (int) $poll['max'];
	$buckets = 10;
	$width   = max(1, (int) ceil(($max - $min + 1) / $buckets));
	$counts  = array_fill(0, $buckets, 0);
	$peak    = 0;

	foreach ($res['by'] as $choice => $row) {
		if (!preg_match('/^\d+$/', (string) $choice)) continue;   /* refusals are not a price */
		$i = (int) min($buckets - 1, max(0, floor(((int) $choice - $min) / $width)));
		$counts[$i] += (int) $row['all'];
		if ($counts[$i] > $peak) $peak = $counts[$i];
	}

	$med  = $res['median'];
	$medH = $res['median_holders'];
	$hot  = $med === null ? -1 : (int) min($buckets - 1, max(0, floor(($med - $min) / $width)));

	$out = '<p class="big">';
	if ($med === null) {
		$out .= 'You are the first to answer.';
	} else {
		$out .= 'The middle answer so far is <b>$' . (int) $med . '</b>';
		if ($medH !== null && $medH !== $med) {
			$out .= ' &mdash; <b>$' . (int) $medH . '</b> among people who hold Fighters';
		}
		$out .= '.';
	}
	$out .= '</p>';

	$out .= '<div class="hist">';
	for ($i = 0; $i < $buckets; $i++) {
		$h = $peak > 0 ? max(2, (int) round($counts[$i] / $peak * 100)) : 2;
		$out .= '<span' . ($i === $hot ? ' class="hot"' : '') . ' style="height:' . $h . '%"'
		      . ' title="$' . ($min + $i * $width) . '-$' . min($max, $min + ($i + 1) * $width - 1)
		      . ': ' . $counts[$i] . '"></span>';
	}
	$out .= '</div><div class="histx"><span>$' . $min . '</span><span>$' . $max . '</span></div>';

	$out .= '<p style="margin-top:8px;font-size:12px;color:#5a7888">'
	      . (int) $res['priced'] . ' priced it';
	if (!empty($res['refused'])) {
		$out .= ' &middot; ' . (int) $res['refused'] . ' would not mint at any price';
	}
	return $out . '</p>';
}

endif; ?>
