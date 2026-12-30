<?php
/*
 * admin-dhc-names.php -- are any two Fighters called the same thing?
 *
 * WHY THIS EXISTS. Fighter names are unique from now on: dhcf_save_fighter()
 * and dhcf_rename_fighter() both refuse a name another live Fighter holds,
 * and dhcmint_gate() refuses to mint one. None of that is retroactive. The
 * rule arrived after hundreds of Fighters had already been built and named
 * with no check at all, so the question "is the table actually clean" is a
 * separate question from "is the rule in place", and only this page answers
 * it.
 *
 * WHAT COUNTS AS THE SAME NAME is dhcf_clean_name()'s reckoning, not the
 * column's: case-insensitive, with runs of whitespace collapsed. Rows written
 * before that function existed were never canonicalised, so "Red  Reaper" and
 * "red reaper" are both already in the table's idea of distinct and are not
 * in ours. Grouping on the stored string would report a clean table and be
 * wrong.
 *
 * DISASSEMBLED FIGHTERS ARE NOT COUNTED. They do not hold their serial, their
 * trait combination or their name -- the character no longer exists.
 *
 * IT CHANGES NOTHING. Renaming somebody else's Fighter out from under them is
 * not a thing an admin page should do quietly; what the owner needs is the
 * list, and who to ask.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
require_once __DIR__ . '/dhcfighters-lib.php';
admin_require();

include 'header.php';
admin_chrome('dhcnames');
?>
<?php include 'admin-css.php'; ?>

<?php
$dupes = dhcf_duplicate_names($conn);

/* The denominators, so "0 duplicates" means something. A table with four
   named Fighters in it being clean is not news. */
$named = 0; $live = 0;
$r = @$conn->query("SELECT COUNT(*) n, SUM(name IS NOT NULL AND TRIM(name) <> '') m
                    FROM dhc_fighters WHERE disassembled_at IS NULL");
if ($r && $row = $r->fetch_assoc()) { $live = (int)$row['n']; $named = (int)$row['m']; }

$affected = 0;
foreach ($dupes as $rows) $affected += count($rows);
?>

<h1 class="adm-h1">FIGHTER NAMES</h1>
<p class="adm-note">
  Fighter names are unique going forward &mdash; the assembler, the rename
  prompt and the mint all refuse a name another live Fighter holds. This page
  is about the ones that were named <b>before</b> that rule existed.
</p>

<div class="adm-card">
  <h4><?php echo $dupes ? 'Duplicates' : 'No duplicates'; ?></h4>
  <p class="adm-note">
    <?php printf('%d live Fighter%s, %d with a given name.',
      $live, $live === 1 ? '' : 's', $named); ?>
    <?php if ($dupes): ?>
      <b class="warn"><?php printf('%d name%s shared by %d Fighters.',
        count($dupes), count($dupes) === 1 ? ' is' : 's are', $affected); ?></b>
      Each of these can still be minted by whichever one is renamed last.
    <?php else: ?>
      Every given name is held by exactly one Fighter.
    <?php endif; ?>
  </p>

  <?php if ($dupes): ?>
  <table class="adm-table">
    <tr><th>Name</th><th>Number</th><th>Built by</th><th>As stored</th></tr>
    <?php foreach ($dupes as $rows): ?>
      <?php foreach ($rows as $i => $f): ?>
      <tr>
        <td><?php echo $i === 0 ? '<b>' . htmlspecialchars(dhcf_clean_name($f['name'])) . '</b>' : ''; ?></td>
        <td><?php echo htmlspecialchars(dhcf_default_name((int)$f['serial'])); ?></td>
        <td><?php echo htmlspecialchars($f['username']); ?></td>
        <?php /* The raw column beside the canonical form, because a pair that
                 differs only in spacing looks like a page bug otherwise. */ ?>
        <td><code><?php echo htmlspecialchars($f['name']); ?></code></td>
      </tr>
      <?php endforeach; ?>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>

<div class="adm-card">
  <h4>What happens to one</h4>
  <p class="adm-note">
    Nothing, until somebody tries to mint it. The mint refuses a Fighter whose
    name another live Fighter also holds and says so, which turns a permanent
    problem into a rename. The pair stays visible here either way, so a name
    two players both want can be settled with them rather than by whoever
    reaches the mint first.
  </p>
</div>
</html>
