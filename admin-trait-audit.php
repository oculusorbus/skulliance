<?php
/*
 * admin-trait-audit.php -- every DHC trait name, checked against itself.
 *
 * WHY A PAGE AND NOT A LIST. Two reasons, and the second is the one that
 * matters. A list written today is wrong the first time a trait is added,
 * and these are being prepared for a mint -- the set will move before it
 * ships. And naming cannot be judged without the ART: "does this name
 * describe the picture" is the whole question for half the findings, so
 * the picture is beside every row.
 *
 * WHAT IT DOES NOT DO is rename anything. Names live in
 * dhc/web/trait-index.json, which is written by the art pipeline, and a
 * page that edited it would be a second writer of a file with one owner.
 * This reports, proposes, and hands over text to paste.
 *
 * THE RULES ARE DELIBERATELY MECHANICAL. Each one answers a question
 * that can be checked rather than felt -- a lost apostrophe, a series
 * numbered three different ways, a name that is still a slug. Anything
 * needing taste is left to the owner with the art in front of him, which
 * is why every finding carries a thumbnail and a suggestion rather than
 * a verdict.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
require_once __DIR__ . '/dhcfighters-config.php';
admin_require();

/*
 * EXPORT THE SETTLED DECISIONS, so they can be applied to
 * dhc/web/trait-index.json in the repo and deployed outward.
 *
 * Not applied here, and not because it would be hard. trait-index.json
 * is a TRACKED file: if this server rewrote it, the next deploy's
 * --ff-only pull would refuse to run against an edited working tree.
 * So the decisions leave as data and the rename arrives as a commit,
 * which is also how it ends up reviewable.
 *
 * Open traits are left out. An open question is not a decision.
 */
if (isset($_GET['export']) && $_GET['export'] === 'names') {
	require_once __DIR__ . '/lib/trait-audit-lib.php';
	header('Content-Type: application/json');
	$out = array('exported_at' => gmdate('c'), 'renames' => array());
	foreach (ta_review_state($conn) as $r) {
		if ($r['state'] === 'open') continue;
		$to = (string) ($r['outcome'] ?? '');
		if ($to === '' || $to === $r['name']) continue;
		$out['renames'][] = array('cat' => $r['cat'], 'slug' => $r['slug'],
		                          'from' => $r['name'], 'to' => $to, 'how' => $r['state']);
	}
	echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	exit;
}

include 'header.php';
admin_chrome('traitaudit');
?>
<?php include 'admin-css.php'; ?>

<?php
/* ---------------------------------------------------------------- *
 * THE RULES LIVE IN lib/trait-audit-lib.php, because the artist's page
 * at trait-review.php reads the same ones. Two copies would mean the
 * owner reviewing answers to questions the artist was never asked.
 * ---------------------------------------------------------------- */
require_once __DIR__ . '/lib/trait-audit-lib.php';

$ta_idx   = ta_index();
$ta_cats  = dhcf_categories();
$ta_found = ta_findings();
$ta_rows  = ta_traits_to_review();

$ta_total = 0;
foreach ($ta_idx as $items) $ta_total += count($items);

$ta_by_rule = array();
foreach ($ta_found as $r) $ta_by_rule[$r['rule']] = ($ta_by_rule[$r['rule']] ?? 0) + 1;

/* What the artist has said so far. */
ta_install($conn);
$ta_ans = ta_answers($conn);

/* Names used by more than one trait in the SAME category: in a mint,
   two different pictures under one label are indistinguishable. */
$ta_dupes = array();
foreach ($ta_cats as $cat) {
	if (empty($ta_idx[$cat])) continue;
	$seen = array();
	foreach ($ta_idx[$cat] as $slug => $v) {
		$n = strtolower(trim($v['name'] ?? ''));
		if ($n === '') continue;
		$seen[$n][] = $slug;
	}
	foreach ($seen as $n => $slugs) if (count($slugs) > 1) $ta_dupes[] = array($cat, $n, $slugs);
}

$ta_rule_label = ta_rule_labels();
$ta_filter = isset($_GET['rule']) ? (string) $_GET['rule'] : '';
?>

<h1 class="adm-h1">TRAIT NAME AUDIT</h1>
<p class="adm-note"><b><?php echo (int) $ta_total; ?></b> traits across
<?php echo count($ta_cats); ?> categories. <b><?php echo count($ta_found); ?></b> findings
on <b><?php echo count(array_unique(array_map(function ($r) { return $r['cat'] . '/' . $r['slug']; }, $ta_found))); ?></b>
of them. Nothing here is changed by this page &mdash; names live in
<code>dhc/web/trait-index.json</code>, which the art pipeline owns.</p>

<div class="adm-card">
  <h4>By rule</h4>
  <p class="adm-note">
    <a href="admin-trait-audit.php" class="<?php echo $ta_filter === '' ? 'ta-on' : ''; ?>">all</a>
    <?php foreach ($ta_by_rule as $r => $n): ?>
      &nbsp;|&nbsp;<a href="admin-trait-audit.php?rule=<?php echo urlencode($r); ?>"
         class="<?php echo $ta_filter === $r ? 'ta-on' : ''; ?>"><?php
         echo htmlspecialchars($ta_rule_label[$r] ?? $r); ?> (<?php echo (int) $n; ?>)</a>
    <?php endforeach; ?>
  </p>
</div>

<?php if ($ta_dupes): ?>
<div class="adm-card">
  <h4>One name, two pictures</h4>
  <p class="adm-note">Same label on more than one trait in the same category. In minted
  metadata these are indistinguishable.</p>
  <?php foreach ($ta_dupes as $d): ?>
    <p class="adm-note"><b><?php echo htmlspecialchars($d[0]); ?></b> &mdash;
      &ldquo;<?php echo htmlspecialchars($d[1]); ?>&rdquo;:
      <code><?php echo htmlspecialchars(implode('</code>, <code>', $d[2])); ?></code></p>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php
$ta_on = ta_onchain_diffs();
$ta_on_by = array();
foreach ($ta_on as $r) $ta_on_by[$r['kind']][] = $r;
$ta_on_label = array(
	'padding'     => 'Numbered differently',
	'punctuation' => 'Punctuated or spaced differently',
	'case'        => 'Capitalised differently',
	'wording'     => 'Different words',
);
?>
<?php if ($ta_on): ?>
<div class="adm-card">
  <h4>Written differently from the original 226</h4>
  <?php $ta_on_open = count(array_filter($ta_on, function ($r) { return $r['settled'] === ''; })); ?>
  <p class="adm-note"><b><?php echo count($ta_on); ?></b> traits that the minted collection
  already named, spelled another way here. <b>The new set is not bound by any of it</b> &mdash;
  nothing has minted and the names are ours. But where the two disagree it should be because
  somebody chose to, not because nobody looked.
  <?php if ($ta_on_open !== count($ta_on)): ?><br><b><?php echo (int) $ta_on_open; ?></b>
  still unconfirmed; the rest are marked as chosen.<?php endif; ?></p>
  <div class="adm-tablewrap">
  <table class="adm-table ta-tbl">
    <tr><th></th><th>Trait</th><th>Here</th><th>Minted as</th><th>Audit says</th></tr>
    <?php foreach ($ta_on_label as $kind => $label): if (empty($ta_on_by[$kind])) continue; ?>
      <tr><td colspan="5"><b><?php echo htmlspecialchars($label); ?></b>
        <small>(<?php echo count($ta_on_by[$kind]); ?>)</small></td></tr>
      <?php foreach ($ta_on_by[$kind] as $r): ?>
      <tr>
        <td><img class="ta-art" loading="lazy"
                 src="dhc/web/250/<?php echo htmlspecialchars($r['cat'] . '/' . $r['slug']); ?>.png"
                 alt="" onerror="this.style.visibility='hidden'"></td>
        <td><small><?php echo htmlspecialchars($r['cat']); ?></small><br>
            <code><?php echo htmlspecialchars($r['slug']); ?></code></td>
        <td><?php echo htmlspecialchars($r['now']); ?></td>
        <td><?php echo htmlspecialchars($r['was']); ?>
            <br><small><?php echo (int) $r['pieces']; ?> minted</small></td>
        <td><?php if ($r['settled'] !== ''): ?>
              <span class="ok-dot">chosen</span>
              <small><?php echo htmlspecialchars($r['settled']); ?></small>
            <?php else: echo $r['fix'] !== ''
              ? '<b>' . htmlspecialchars($r['fix']) . '</b>'
              : '<small class="adm-note">nothing &mdash; not flagged</small>'; endif; ?></td>
      </tr>
      <?php endforeach; ?>
    <?php endforeach; ?>
  </table>
  </div>
  <p class="adm-note"><small>Matched on a key that ignores case, punctuation, spacing and leading
  zeros, so a row only appears when both spellings mean the same trait.</small></p>
</div>
<?php endif; ?>

<?php
$ta_ser = ta_series();
$ta_gaps = array_filter($ta_ser, function ($s) { return !empty($s['missing']); });
?>
<div class="adm-card">
  <h4>Every numbered set, and what each member ends up as</h4>
  <p class="adm-note">A number that already exists is kept; an unnumbered member takes the
  lowest free slot. <b><?php echo count($ta_ser); ?></b> sets.
  <?php if ($ta_gaps): ?><b class="warn"><?php echo count($ta_gaps); ?></b> with a hole in the
  sequence &mdash; nothing can be renamed to close those, so they need a decision.<?php endif; ?></p>
  <div class="adm-tablewrap">
  <table class="adm-table ta-tbl">
    <tr><th>Set</th><th>Members</th><th>Missing</th></tr>
    <?php foreach ($ta_ser as $s): ?>
    <tr<?php echo $s['missing'] ? ' style="background:rgba(232,178,74,.08)"' : ''; ?>>
      <td><small><?php echo htmlspecialchars($s['cat']); ?></small><br>
          <b><?php echo htmlspecialchars($s['base']); ?></b></td>
      <td><?php foreach ($s['rows'] as $m) {
            $want = ta_numbered($s['base'], $m['want']);
            echo '<div><code>#' . sprintf('%02d', $m['want']) . '</code> '
               . htmlspecialchars($m['name'])
               . ($m['name'] === $want ? '' : ' <span class="warn">&rarr; ' . htmlspecialchars($want) . '</span>')
               . '</div>';
          } ?></td>
      <td><?php echo $s['missing']
            ? '<b class="warn">#' . implode(', #', array_map(function ($n) { return sprintf('%02d', $n); }, $s['missing'])) . '</b>'
            : '<span class="adm-note">none</span>'; ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  </div>
  <p class="adm-note"><small>Model designations &mdash; MK100, C38, C73, ZX350, V12 &mdash; are
  deliberately not read as series numbers. A number only counts when a space sits before it.</small></p>
</div>

<div class="adm-card">
  <h4>Eight questions about the whole collection</h4>
  <p class="adm-note">House rules that each decide several names at once, asked once on the
  artist's page rather than on every card.</p>
  <?php foreach (ta_conventions() as $c): $ca = $ta_ans['_house/' . $c['key']] ?? null; ?>
    <p class="adm-note"><b><?php echo htmlspecialchars($c['question']); ?></b>
      &mdash; <?php echo implode(' / ', array_map('htmlspecialchars', $c['options'])); ?>
      <?php if ($ca): ?>
        <br><span class="ok-dot">answered</span>
        <b><?php echo htmlspecialchars($ca['decision'] === 'keep' ? 'not sure' : $ca['suggested']); ?></b>
        <?php echo $ca['note'] !== '' ? ' &mdash; <small>' . htmlspecialchars($ca['note']) . '</small>' : ''; ?>
      <?php endif; ?></p>
  <?php endforeach; ?>
</div>

<div class="adm-card">
  <h4>The artist's page</h4>
  <p class="adm-note">
    <a href="trait-review.php" target="_blank" rel="noopener"><b>skulliance.io/staking/trait-review.php</b></a>
    &mdash; public, no login, one card per trait with the art, the reason and a suggestion.
    They can accept it, write their own, or say leave it. Answers land below as they are made.
  </p>
  <?php $ta_tr_ans = array_filter($ta_ans, function ($k) { return strpos($k, '_house/') !== 0; }, ARRAY_FILTER_USE_KEY); ?>
  <p class="adm-note"><b><?php echo count($ta_tr_ans); ?></b> of <?php echo count($ta_rows); ?>
    answered<?php
      $who = array_filter(array_unique(array_map(function ($a) { return trim($a['who']); }, $ta_tr_ans)));
      echo $who ? ' &mdash; by ' . htmlspecialchars(implode(', ', $who)) : '';
    ?>.
    <br><small>Anyone with that link can answer it. Nothing is renamed by it; every row is a
    suggestion waiting on you.</small></p>
</div>

<?php if ($ta_ans): ?>
<div class="adm-card">
  <h4>What came back</h4>
  <div class="adm-tablewrap">
  <table class="adm-table ta-tbl">
    <tr><th></th><th>Trait</th><th>Now</th><th>Said</th><th>Note</th></tr>
    <?php foreach ($ta_rows as $r): $k = $r['cat'] . '/' . $r['slug'];
          if (empty($ta_ans[$k])) continue; $a = $ta_ans[$k]; ?>
    <tr>
      <td><img class="ta-art" loading="lazy" src="dhc/web/250/<?php echo htmlspecialchars($k); ?>.png"
               alt="" onerror="this.style.visibility='hidden'"></td>
      <td><small><?php echo htmlspecialchars($r['cat']); ?></small><br>
          <code><?php echo htmlspecialchars($r['slug']); ?></code></td>
      <td><?php echo htmlspecialchars($r['name']); ?></td>
      <td><?php
        if ($a['decision'] === 'agree')  echo '<span class="ok-dot">use</span> <b>' . htmlspecialchars($r['fix']) . '</b>';
        else if ($a['decision'] === 'rename') echo '<span class="warn">their name</span> <b>' . htmlspecialchars($a['suggested']) . '</b>';
        else echo '<span class="adm-note">leave as is</span>';
      ?></td>
      <td><small><?php echo htmlspecialchars($a['note']); ?></small></td>
    </tr>
    <?php endforeach; ?>
  </table>
  </div>
</div>
<?php endif; ?>

<div class="adm-tablewrap">
<table class="adm-table ta-tbl">
  <tr><th></th><th>Trait</th><th>Now</th><th>Issue</th><th>Suggestion</th></tr>
  <?php foreach ($ta_found as $r): if ($ta_filter !== '' && $r['rule'] !== $ta_filter) continue; ?>
  <tr>
    <td><img class="ta-art" loading="lazy"
             src="dhc/web/250/<?php echo htmlspecialchars($r['cat'] . '/' . $r['slug']); ?>.png"
             alt="" onerror="this.style.visibility='hidden'"></td>
    <td><small><?php echo htmlspecialchars($r['cat']); ?></small><br>
        <code><?php echo htmlspecialchars($r['slug']); ?></code></td>
    <td><?php echo htmlspecialchars($r['name']); ?></td>
    <td><small><?php echo htmlspecialchars($ta_rule_label[$r['rule']] ?? $r['rule']); ?>:
        <?php echo htmlspecialchars($r['why']); ?></small></td>
    <td><?php echo $r['fix'] !== '' ? '<b>' . htmlspecialchars($r['fix']) . '</b>' : '<small>needs a look at the art</small>'; ?></td>
  </tr>
  <?php endforeach; ?>
</table>
</div>

<style>
.ta-tbl td { vertical-align:middle; }
.ta-art { width:54px; height:54px; object-fit:contain; background:#0b0f14; border-radius:4px; }
.ta-on { color:#00c8a0; font-weight:bold; }
.ta-tbl code { font-size:.72rem; }
@media (max-width:620px) { .ta-art { width:40px; height:40px; } .ta-tbl { font-size:.78rem; } }
</style>
</html>
