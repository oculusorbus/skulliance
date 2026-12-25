<?php
/**
 * nft-audit-harness.php -- the audit, RUN against a chain made of string.
 *
 * REPORTED: "pigman has 38 nfts and it's showing 26... the verify player
 * thing on admin is saying nothing is different according to the chain."
 *
 * WHY THIS IS RUN. The whole value of a diagnostic is that you can trust
 * what it says, and every way of getting one wrong is quiet:
 *
 *   A FAILED LOOKUP RENDERING AS AN EMPTY WALLET. That is the same lie
 *   the verifier told -- "nothing is different" -- one level down, and
 *   it would send somebody chasing a catalogue problem that does not
 *   exist.
 *
 *   APPLYING THE VERIFIER'S OWN FILTER. If the audit also drops assets
 *   whose policy is untracked, it agrees with the verifier perfectly and
 *   explains nothing.
 *
 *   MISCOUNTING. The three ways an asset falls out have to add up to the
 *   gap, or the page is just a different wrong number.
 *
 *   php nft-audit-harness.php
 */

$fails = 0;
function ok($cond, $what) {
	global $fails;
	if (!$cond) { $fails++; echo "FAIL  $what\n"; }
}

require_once __DIR__ . '/lib/koios.php';
require_once __DIR__ . '/lib/nft-audit.php';

require_once __DIR__ . '/harness-strip.php';
$libRaw = (string) file_get_contents(__DIR__ . '/lib/nft-audit.php');
/* COMMENTS STRIPPED. The SQL checks below look for UPDATE and DELETE,
   and this file's own header quotes the UPDATE it is explaining --
   a comment that matches the thing it describes is a check that
   passes for the wrong reason, or fails for one. */
$lib   = harness_strip_comments($libRaw);
$page  = (string) file_get_contents(__DIR__ . '/admin-nft-audit.php');

/* ---- a database and a chain, both made of string --------------------- */
class NaRes {
	public $num_rows; private $rows;
	public function __construct($rows) { $this->rows = $rows; $this->num_rows = count($rows); }
	public function fetch_assoc() { return array_shift($this->rows); }
}
class NaConn {
	public $collections = array();   /* policy => array(id, name) */
	public $catalogue   = array();   /* "cid|assetname" => owner user_id */
	public function real_escape_string($s) { return addslashes($s); }
	public function query($sql) {
		if (strpos($sql, 'FROM collections') !== false) {
			$rows = array();
			foreach ($this->collections as $p => $c) {
				$rows[] = array('id' => $c[0], 'policy' => $p, 'name' => $c[1]);
			}
			return new NaRes($rows);
		}
		if (strpos($sql, 'FROM nfts') !== false) {
			preg_match('/collection_id = (\d+)/', $sql, $c);
			preg_match("/asset_name = '([^']*)'/", $sql, $n);
			$k = (isset($c[1]) ? $c[1] : '') . '|' . (isset($n[1]) ? $n[1] : '');
			return new NaRes(array_key_exists($k, $this->catalogue)
				? array(array('user_id' => $this->catalogue[$k])) : array());
		}
		return new NaRes(array());
	}
}

/*
 * na_chain_assets() is the one thing that reaches the network, so it is
 * handed in instead -- which is why the fetch and the comparison are
 * separate in the first place. Everything below exercises the SAME
 * comparison the page runs, not a re-implementation of it.
 */
function na_fake_audit($conn, $user_id, $chain) {
	return na_audit($conn, $user_id, array(), $chain);
}

echo "the chain is asked without the verifier's filters\n";
/*
 * THE FILTER IS THE WHOLE POINT. verifyNFTs() drops anything whose
 * policy is not in collections before it starts; an audit that does the
 * same agrees with it perfectly and explains nothing.
 */
ok(strpos($lib, 'in_array($token->policy_id, $policies)') === false,
   'the audit applies the verifier\'s policy filter, so it can only ever agree with the '
 . 'verifier and never explain a gap');
ok(strpos($lib, 'asset_list=not.is.null') !== false,
   'the audit does not ask for the same thing the verifier asks for, so the two can '
 . 'disagree about what is in the wallet for reasons that are nothing to do with the bug');
ok(strpos($lib, 'koios_headers()') !== false,
   'the audit builds its own headers rather than using the platform\'s, so it can fail '
 . 'authentication where the verifier succeeds');

echo "\na failed lookup is said out loud, not rendered as an empty wallet\n";
ok(strpos($lib, "\$out['error'] = 'Koios did not answer for '") !== false,
   'a lookup that failed returns an empty asset list, which renders as "0 on chain" -- the '
 . 'same lie the verifier told, one level down');
ok(strpos($lib, "if (\$chain['error']) return \$rep;") !== false,
   'the audit carries on comparing after the chain failed to answer');
ok(strpos($page, 'The chain did not answer') !== false,
   'the page does not show that the lookup failed, so a network problem reads as a '
 . 'catalogue problem');

echo "\nthe three ways an asset falls out, and they add up\n";
$conn = new NaConn();
$conn->collections = array(
	'poltracked' => array(7, 'Skulliance'),
	'polsecond'  => array(9, 'Fighters'),
);
/* 26 of his, 4 belonging to somebody else, 3 with no row, 5 untracked. */
$conn->catalogue = array();
$chainAssets = array('poltracked' => array(), 'polsecond' => array(), 'poluntracked' => array());
for ($i = 0; $i < 26; $i++) { $n = 'mine' . $i; $conn->catalogue['7|' . $n] = 42; $chainAssets['poltracked'][] = $n; }
for ($i = 0; $i < 4;  $i++) { $n = 'theirs' . $i; $conn->catalogue['9|' . $n] = 99; $chainAssets['polsecond'][] = $n; }
for ($i = 0; $i < 3;  $i++) { $chainAssets['polsecond'][] = 'absent' . $i; }
for ($i = 0; $i < 5;  $i++) { $chainAssets['poluntracked'][] = 'wild' . $i; }

$rep = na_fake_audit($conn, 42, array('assets' => $chainAssets, 'error' => '', 'utxos' => 1));
ok($rep['on_chain'] === 38,
   'the audit says ' . $rep['on_chain'] . ' on chain where 38 were put there, so it is '
 . 'dropping assets of its own');
ok($rep['counted'] === 26,
   'the audit counts ' . $rep['counted'] . ' as theirs where 26 are, so it does not agree '
 . 'with the number the platform shows and cannot explain it');
ok($rep['missing'] === 12,
   'the audit accounts for ' . $rep['missing'] . ' missing where 12 are, so the three '
 . 'verdicts do not add up to the gap and the page is just a different wrong number');
ok($rep['counted'] + $rep['missing'] === $rep['on_chain'],
   'counted plus missing does not equal what is on chain, so an asset is being counted '
 . 'twice or not at all');

/* Each verdict lands on the right policy. */
$by = array();
foreach ($rep['rows'] as $r) $by[$r['policy']] = $r;
ok(isset($by['poluntracked']) && $by['poluntracked']['verdict'] === NA_UNTRACKED,
   'a policy that is not in collections is not reported as untracked, which is the single '
 . 'most likely answer and the one the verifier can never give');
ok(isset($by['poluntracked']) && $by['poluntracked']['tracked'] === false
   && $by['poluntracked']['absent'] === 5,
   'the untracked policy does not report all five of its assets as uncounted');
ok(isset($by['polsecond']) && $by['polsecond']['theirs'] === 4,
   'rows still owned by a previous owner are not reported, so a player who bought NFTs '
 . 'second-hand looks like a catalogue problem');
ok(isset($by['polsecond']) && $by['polsecond']['absent'] === 3,
   'assets with no catalogue row are not reported');
ok(isset($by['poltracked']) && $by['poltracked']['verdict'] === NA_OK
   && $by['poltracked']['mine'] === 26,
   'the collection that is working is not reported as working, so there is no baseline to '
 . 'read the broken ones against');
/*
 * WORST FIRST, or the answer is three screens down on a phone -- which
 * is where this gets read. Checked as an ORDERING, not against a named
 * policy: the first version of this assertion picked the untracked one
 * by hand and was simply wrong, because the collection with four
 * second-hand rows and three missing ones has the bigger gap.
 */
$prevGap = PHP_INT_MAX; $ordered = true;
foreach ($rep['rows'] as $r) {
	$gap = $r['absent'] + $r['theirs'];
	if ($gap > $prevGap) $ordered = false;
	$prevGap = $gap;
}
ok($ordered,
   'the rows are not in descending order of how many assets they lose, so the answer is '
 . 'somewhere down the page');
ok(($rep['rows'][0]['absent'] + $rep['rows'][0]['theirs']) === 7,
   'the row with the biggest gap is not first');

echo "\na clean player reads as clean\n";
$conn2 = new NaConn();
$conn2->collections = array('polone' => array(7, 'Skulliance'));
$conn2->catalogue = array('7|a' => 42, '7|b' => 42);
$clean = na_fake_audit($conn2, 42, array('assets' => array('polone' => array('a', 'b')),
                                         'error' => '', 'utxos' => 1));
ok($clean['missing'] === 0 && $clean['counted'] === 2,
   'a player whose wallet matches the catalogue exactly is still reported as having a gap');
ok($clean['rows'][0]['verdict'] === NA_OK, 'a matching collection is not reported as counted');

echo "\nand the audit itself writes nothing\n";
/*
 * SCOPED TO THE AUDIT FUNCTIONS, not the file. na_evm_reassign() is a
 * deliberate repair and is SUPPOSED to write -- a wrongly-owned row
 * cannot heal itself, because updateNFT() declines to move a row that
 * has an owner. The property worth protecting is that LOOKING at a
 * problem never changes it, so the two questions are pinned separately
 * from the one action.
 */
$naStart = strpos($lib, 'function na_audit(');
$naEnd   = strpos($lib, 'function na_evm_reassign(');
$naRead  = substr($lib, $naStart, ($naEnd !== false ? $naEnd : strlen($lib)) - $naStart);
ok($naStart !== false && $naRead !== '', 'the audit functions could not be isolated');
ok(!preg_match('/\b(INSERT|UPDATE|DELETE)\b/i', $naRead),
   'the audit writes to the database. It is a question asked while somebody is in the chat '
 . 'window, and it must be safe to run on anybody, repeatedly');

echo "\nand the repair writes only where it was told to\n";
/* JUST na_evm_reassign(), not everything after it: na_evm_dupes() lives
   further down and deletes on purpose, so an open-ended slice would make
   the no-DELETE check below pass or fail for the wrong function. */
$fixEnd = strpos($lib, 'function na_evm_resync(');
$fix = $naEnd !== false
     ? substr($lib, $naEnd, ($fixEnd !== false ? $fixEnd - $naEnd : strlen($lib) - $naEnd)) : '';
ok($fix !== '', 'na_evm_reassign() is gone -- a row written to the wrong account then has '
 . 'no way back, because a normal pass never moves a row that has an owner');
ok(preg_match('/\bUPDATE\s+nfts\s+SET\s+user_id/i', $fix) === 1,
   'the repair does not actually move ownership');
ok(!preg_match('/\b(DELETE|DROP|TRUNCATE)\b/i', $fix),
   'the repair deletes something. It moves ownership and nothing else');
/* FROM A FRESH READ. Trusting ids posted back from the page would let a
   stale form move a token the player has since sold. */
ok(strpos($fix, 'na_evm_audit($conn, $user_id, $chain, $opt, $map_fn)') !== false,
   'the repair does not re-read the chain before writing, so it would act on whatever the '
 . 'page last displayed rather than on what is true now');
ok(strpos($fix, "if (!\$row['ok']) continue;") !== false,
   'the repair moves rows even when the chain read failed for that contract, which is how '
 . 'a bad read becomes a mass reassignment');
echo "\nthe sweep is counted before it is written\n";
$syncAt  = strpos($lib, 'function na_evm_resync(');
$dupAt   = strpos($lib, 'function na_evm_dupes(');
$sync = $syncAt !== false ? substr($lib, $syncAt, ($dupAt ?: strlen($lib)) - $syncAt) : '';
ok($sync !== '', 'na_evm_resync() is gone -- a per-player repair never reaches the players '
 . 'nobody thinks to check');
ok(strpos($sync, 'if ($apply) {') !== false,
   'the sweep writes unconditionally, so the count that is supposed to show the damage '
 . 'first would already have done it');
ok(strpos($sync, "if (!\$row['ok']) { \$rep['rows'][] = \$row; continue; }") !== false,
   'the sweep acts on a contract it could not read in full. Every token the map did not '
 . 'reach reads as owner-unknown, so that un-owns them in bulk');

echo "\nduplicates are removed, and only the later copies\n";
$dup = $dupAt !== false ? substr($lib, $dupAt) : '';
ok($dup !== '', 'na_evm_dupes() is gone. One ERC-721 token is one row, and the resync '
 . 'cannot see a second one because it reads a single row per token');
ok(strpos($dup, '$keep  = array_shift($ids);') !== false,
   'the duplicate cleanup does not keep the oldest row. The oldest is the one anything '
 . 'else in the database is most likely to point at');
ok(strpos($dup, 'ORDER BY id ASC') !== false,
   'the duplicate rows are not ordered, so which copy survives is whatever the database '
 . 'happened to return first');
ok(strpos($dup, 'FROM diamond_skulls WHERE nft_id') !== false,
   'the cleanup will delete a row that diamond_skulls points at, trading corruption for a '
 . 'dangling reference');
ok(strpos($dup, 'if ($apply && $extra) {') !== false,
   'the duplicate cleanup deletes without being confirmed');

/* AND ONLY WHEN ASKED. */
ok(strpos($pageCode = preg_replace('!/\*.*?\*/!s', '', $page), "!empty(\$_POST['reassign'])") !== false,
   'the audit page can repair without being asked to in so many words');
/* ANCHORED ON A CALL, not on the word: the page's own header explains
   why verifyNFTs() cannot answer this, and an unanchored check matches
   the prose. */
ok(strpos($pageCode, 'verifyNFTs($') === false && strpos($pageCode, 'removeUser($') === false,
   'the audit page runs a verification, so looking at a problem changes it');
ok(!preg_match('/\b(INSERT|UPDATE|DELETE)\s+(INTO|FROM|`?\w+`?\s+SET)/i', $pageCode),
   'the audit page writes to the database directly. Every write belongs behind '
 . 'na_evm_reassign(), which re-reads the chain first');

echo "\n" . ($fails ? "$fails FAILED" : 'all passed') . "\n";
exit($fails ? 1 : 0);
