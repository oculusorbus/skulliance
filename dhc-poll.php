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

function dhc_poll_panel($conn, $userId) {
	static $drawn = false;
	if ($drawn || $userId <= 0 || !$conn) return;

	require_once __DIR__ . '/lib/dhcpoll-lib.php';
	if (!dhcpoll_is_open($conn)) return;

	$poll = dhcpoll_current();
	if (!$poll) return;
	$drawn = true;

	$mine = dhcpoll_answer($conn, $poll['slug'], $userId);
	$res  = $mine !== '' ? dhcpoll_results($conn, $poll['slug']) : null;
?>
<style>
.dhcpoll{border:1px solid rgba(0,200,160,.22);background:linear-gradient(180deg,#0c1b2b,#081320);
  padding:18px 20px;margin:0 0 16px;position:relative;text-align:left;
  font-size:14px;color:#9fb6c8;line-height:1.55}
.dhcpoll[hidden]{display:none}
.dhcpoll h3{margin:0 0 6px;font-size:1rem;letter-spacing:.04em;color:#e6f2ff;text-wrap:balance}
.dhcpoll p{margin:0 0 8px}
.dhcpoll .note{font-size:12.5px;color:#d7a93b;margin:0 0 12px}
.dhcpoll .opts{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 4px}
.dhcpoll button.opt{font:inherit;font-size:13px;cursor:pointer;padding:9px 14px;min-height:44px;
  display:flex;flex-direction:column;align-items:flex-start;gap:1px;line-height:1.2;
  background:transparent;border:1px solid rgba(0,200,160,.25);color:#c8d8e8;
  transition:border-color .18s,background .18s,color .18s}
.dhcpoll button.opt:hover{border-color:#00c8a0;color:#00c8a0}
.dhcpoll button.opt b{font-size:14px;font-weight:600}
.dhcpoll button.opt span{font-size:10.5px;letter-spacing:.06em;opacity:.6}
.dhcpoll button.opt.mine{background:#00c8a0;border-color:#00c8a0;color:#07111d}
.dhcpoll button.opt.mine span{opacity:.75}
.dhcpoll .shut{position:absolute;top:8px;right:10px;background:none;border:0;cursor:pointer;
  color:#446074;font-size:18px;line-height:1;padding:6px 8px}
.dhcpoll .shut:hover{color:#9fb6c8}
/* Results. A bar per option, widths from the server, no library. */
.dhcpoll .res{margin:10px 0 0;display:grid;grid-template-columns:auto 1fr auto;
  gap:6px 10px;align-items:center;font-size:12.5px}
.dhcpoll .res .bar{background:rgba(255,255,255,.07);height:8px;position:relative}
.dhcpoll .res .bar i{display:block;height:100%;background:#00c8a0;width:0;
  transition:width .6s cubic-bezier(.3,.8,.3,1)}
.dhcpoll .res .k{color:#c8d8e8;white-space:nowrap}
.dhcpoll .res .n{color:#5a7888;font-variant-numeric:tabular-nums;white-space:nowrap}
.dhcpoll .thanks{color:#00c8a0;margin:0 0 6px}
@media (prefers-reduced-motion:reduce){.dhcpoll .res .bar i{transition:none}}
</style>
<div class="dhcpoll" id="dhcpoll" data-slug="<?php echo htmlspecialchars($poll['slug']); ?>">
  <button type="button" class="shut" id="dhcpoll-shut" aria-label="Close">&times;</button>
  <h3><?php echo htmlspecialchars($poll['title']); ?></h3>
  <p><?php echo htmlspecialchars($poll['intro']); ?></p>
  <p class="note"><?php echo htmlspecialchars($poll['note']); ?></p>

  <div class="opts" id="dhcpoll-opts">
    <?php foreach ($poll['options'] as $o): ?>
      <button type="button" class="opt<?php echo $mine === $o['id'] ? ' mine' : ''; ?>"
              data-id="<?php echo htmlspecialchars($o['id']); ?>">
        <b><?php echo htmlspecialchars($o['label']); ?></b>
        <span><?php echo htmlspecialchars($o['sub']); ?></span>
      </button>
    <?php endforeach; ?>
  </div>

  <?php
  /*
   * RESULTS ONLY AFTER VOTING. Showing the running total first tells people
   * what the right answer is, and a price poll that does that measures
   * agreement rather than willingness.
   */
  ?>
  <p class="thanks" id="dhcpoll-thanks"<?php echo $mine === '' ? ' hidden' : ''; ?>>
    Thanks - that is recorded. You can change it.</p>
  <div class="res" id="dhcpoll-res"<?php echo $mine === '' ? ' hidden' : ''; ?>>
    <?php if ($res) echo dhc_poll_bars($poll, $res); ?>
  </div>
</div>
<script>
(function () {
  var box = document.getElementById('dhcpoll');
  if (!box) return;
  var res = document.getElementById('dhcpoll-res');
  var ta  = document.getElementById('dhcpoll-thanks');

  /* Dismissal is remembered in this browser only. It is a preference about a
     panel, not a fact about the person, so it does not belong in the
     database -- and if it fails to save, the worst case is being asked once
     more on another device. */
  try { if (localStorage.getItem('dhcpoll:' + box.dataset.slug + ':shut') === '1') box.hidden = true; }
  catch (e) {}

  document.getElementById('dhcpoll-shut').onclick = function () {
    box.hidden = true;
    try { localStorage.setItem('dhcpoll:' + box.dataset.slug + ':shut', '1'); } catch (e) {}
  };

  document.getElementById('dhcpoll-opts').addEventListener('click', function (e) {
    var b = e.target.closest('button.opt');
    if (!b) return;
    var body = new URLSearchParams();
    body.append('slug', box.dataset.slug);
    body.append('choice', b.dataset.id);
    fetch('ajax/dhc-poll-vote.php', { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body.toString() })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) return;
        box.querySelectorAll('button.opt').forEach(function (o) {
          o.classList.toggle('mine', o.dataset.id === b.dataset.id);
        });
        res.innerHTML = d.html || '';
        res.hidden = false;
        ta.hidden = false;
        /* Widths are set after insertion so the bars grow from zero rather
           than appearing already full. */
        requestAnimationFrame(function () {
          res.querySelectorAll('i[data-w]').forEach(function (i) { i.style.width = i.dataset.w; });
        });
      })
      .catch(function () {});
  });
}());
</script>
<?php
}

/**
 * The bars, rendered server-side so the endpoint and the first page load
 * cannot disagree about how a result looks.
 *
 * PERCENTAGES OF THE TOTAL, with the raw count beside them: a bar with no
 * number behind it is a bar that reads as authoritative on four votes.
 */
function dhc_poll_bars($poll, $res) {
	$total = max(1, (int) $res['total']);
	$out = '';
	foreach ($poll['options'] as $o) {
		$n   = isset($res['by'][$o['id']]) ? (int) $res['by'][$o['id']]['all'] : 0;
		$h   = isset($res['by'][$o['id']]) ? (int) $res['by'][$o['id']]['holders'] : 0;
		$pct = round($n / $total * 100);
		$out .= '<span class="k">' . htmlspecialchars($o['label']) . '</span>'
		      . '<span class="bar"><i data-w="' . $pct . '%"></i></span>'
		      . '<span class="n">' . $n . ' &middot; ' . $h . ' with Fighters</span>';
	}
	$out .= '<span class="k"></span><span class="n" style="grid-column:2/4">'
	      . (int) $res['total'] . ' answered</span>';
	return $out;
}

endif;
