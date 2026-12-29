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

include 'header.php';
admin_chrome('traitaudit');
?>
<?php include 'admin-css.php'; ?>

<?php
/* ---------------------------------------------------------------- *
 * THE INDEX
 * ---------------------------------------------------------------- */
$ta_file = __DIR__ . '/dhc/web/trait-index.json';
$ta_idx  = is_file($ta_file) ? (json_decode(file_get_contents($ta_file), true) ?: array()) : array();
$ta_cats = dhcf_categories();
$ta_tether = defined('DHCF_TETHERED') ? DHCF_TETHERED : array();
if (!is_array($ta_tether)) $ta_tether = array();

$ta_total = 0;
foreach ($ta_idx as $c => $items) $ta_total += count($items);

/* ---------------------------------------------------------------- *
 * THE RULES
 *
 * Each returns a finding or nothing. They are separate functions so a
 * rule that turns out to be wrong can be removed without disturbing the
 * rest, and so each one's reasoning sits with its own test.
 * ---------------------------------------------------------------- */

/* Every name in a category, so series rules can look sideways. */
function ta_names($items) {
	$out = array();
	foreach ($items as $slug => $v) $out[$slug] = isset($v['name']) ? (string) $v['name'] : '';
	return $out;
}

/* The base of a numbered name: "DH Nebula #02" -> "DH Nebula". */
function ta_base($name) {
	return trim(preg_replace('/\s*#?\d+\s*$/', '', $name));
}
function ta_num($name) {
	return preg_match('/#?(\d+)\s*$/', $name, $m) ? $m[1] : null;
}

function ta_check($cat, $slug, $name, $names, $tether) {
	$f = array();

	/* 1. A LOST APOSTROPHE. The slug was made from a possessive and the
	      apostrophe did not survive, so "XLON's" became "XLON s" -- or
	      "XLONs", or in one case "XLONs s". Three spellings of one word
	      across nine traits. */
	if (preg_match('/\bs\s+s\b/i', $name) || preg_match('/\b([A-Z]{2,})\s+s\b/', $name)
	    || preg_match('/\b([A-Z]{2,})s\b/', $name)) {
		$fix = $name;
		$fix = preg_replace('/\b([A-Z]{2,})s\s+s\b/', '$1\'s', $fix);
		$fix = preg_replace('/\b([A-Z]{2,})\s+s\b/', '$1\'s', $fix);
		$fix = preg_replace('/\b([A-Z]{2,})s\b(?!\')/', '$1\'s', $fix);
		if ($fix !== $name) $f[] = array('apostrophe', 'Possessive lost when the slug was made', $fix);
	}

	/* 2. A BARE TRAILING NUMBER. The set uses "#n" nearly everywhere; a
	      few carry a naked digit, which reads as part of the name. */
	if (preg_match('/[^#\d]\s\d+$/', $name)) {
		$f[] = array('number', 'Trailing number with no #', preg_replace('/\s(\d+)$/', ' #$1', $name));
	}

	/* 3. PADDING THAT DISAGREES WITH ITS OWN SERIES. "DH Nebula #1",
	      "#02", "#3" are one series written three ways. */
	$base = ta_base($name); $num = ta_num($name);
	if ($num !== null && $base !== '') {
		$widths = array();
		foreach ($names as $s2 => $n2) {
			if (ta_base($n2) !== $base) continue;
			$n = ta_num($n2);
			if ($n !== null) $widths[strlen($n)] = true;
		}
		if (count($widths) > 1) {
			$f[] = array('padding', 'Series numbered with mixed zero-padding',
			             $base . ' #' . str_pad((string) (int) $num, 2, '0', STR_PAD_LEFT));
		}
	}

	/* 4. A SERIES WHOSE FIRST MEMBER IS UNNUMBERED. "Alien Zombie" and
	      "Alien Zombie #02" are 1 and 2 of the same thing, and only one
	      of them says so. */
	if ($num === null) {
		foreach ($names as $s2 => $n2) {
			if ($s2 === $slug) continue;
			if (ta_base($n2) === $name && ta_num($n2) !== null) {
				$f[] = array('series', 'Others in this series are numbered, this one is not',
				             $name . ' #01');
				break;
			}
		}
	}

	/* 5. STILL A SLUG. */
	if ($name === $slug || preg_match('/-/', $name)) {
		if ($name === $slug) $f[] = array('raw', 'The name is the slug, never humanised',
		                                  ucwords(str_replace('-', ' ', $slug)));
	}

	/* 6. A LOWERCASE WORD THAT IS NOT A JOINING WORD. */
	$small = array('and','of','the','in','on','a','an','to','s');
	foreach (preg_split('/\s+/', $name) as $w) {
		if ($w === '' || !preg_match('/^[a-z]/', $w)) continue;
		if (in_array(strtolower($w), $small, true)) continue;
		$f[] = array('case', 'Lowercase word in a title-cased set', ucwords($name));
		break;
	}

	/* 7. A TETHERED HALF NAMED LIKE A VARIANT. The back half of a weapon
	      is named Strap or Sash everywhere except three, where it is a
	      trailing 1 -- which reads as variant one of two, not as the
	      piece the weapon hangs from. */
	if (isset($tether[$slug]) && preg_match('/\s\d+$/', $name)) {
		$f[] = array('tether', 'Second half of a tethered weapon, named like a variant',
		             ta_base($name) . ' Strap');
	}

	/* 8. SPELLING AND HOUSE STYLE, by exact word. */
	$sp = array('Sorceror' => 'Sorcerer', 'Ddos' => 'DDoS', 'Centinel' => 'Sentinel');
	foreach ($sp as $bad => $good) {
		if (strpos($name, $bad) !== false) {
			$f[] = array('spelling', 'Spelling: ' . $bad . ' -> ' . $good, str_replace($bad, $good, $name));
		}
	}

	/* 9. THE NAME SAYS SOMETHING THE SLUG DOES NOT, which means one of
	      the two was edited alone. */
	$nslug = preg_replace('/[^a-z0-9]+/', '-', strtolower($name));
	$nw = array_filter(explode('-', $nslug));
	$sw = array_filter(explode('-', $slug));
	$extra = array_diff($nw, $sw);
	$extra = array_filter($extra, function ($w) { return strlen($w) > 2 && !ctype_digit($w); });
	if ($extra) {
		$f[] = array('mismatch', 'In the name but not the slug: ' . implode(', ', $extra), '');
	}

	return $f;
}

/* Run it. */
$ta_found = array(); $ta_by_rule = array();
foreach ($ta_cats as $cat) {
	if (empty($ta_idx[$cat])) continue;
	$names = ta_names($ta_idx[$cat]);
	foreach ($ta_idx[$cat] as $slug => $v) {
		$name = isset($v['name']) ? (string) $v['name'] : '';
		foreach (ta_check($cat, $slug, $name, $names, $ta_tether) as $hit) {
			$ta_found[] = array('cat' => $cat, 'slug' => $slug, 'name' => $name,
			                    'rule' => $hit[0], 'why' => $hit[1], 'fix' => $hit[2]);
			$ta_by_rule[$hit[0]] = ($ta_by_rule[$hit[0]] ?? 0) + 1;
		}
	}
}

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

$ta_rule_label = array(
	'apostrophe' => 'Lost possessive',
	'number'     => 'Number format',
	'padding'    => 'Mixed zero-padding',
	'series'     => 'Unnumbered first of series',
	'raw'        => 'Still a slug',
	'case'       => 'Capitalisation',
	'tether'     => 'Tethered half misnamed',
	'spelling'   => 'Spelling',
	'mismatch'   => 'Name and slug disagree',
);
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
