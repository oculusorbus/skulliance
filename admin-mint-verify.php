<?php
/*
 * admin-mint-verify.php -- read a minted Fighter back off the chain.
 *
 * WHY NOT JUST LOOK AT AN EXPLORER. CIP-68 metadata is not where an
 * explorer looks. It is a DATUM attached to the reference (100) token,
 * not CIP-25 transaction metadata, and most explorers either do not
 * decode it or show it as raw CBOR. An explorer showing nothing is a
 * false negative and there is no way to tell that from the real thing,
 * which is the worst possible answer when the question is "did the
 * metadata land correctly".
 *
 * So this asks the chain directly, through Koios, and shows what came
 * back NEXT TO what we stored when we built it. Two columns, one
 * question: do they match.
 *
 * IT DOES NOT DECODE THE DATUM YET, deliberately. Writing a CIP-68
 * datum reader with no real sample to test it against is how you ship
 * something subtly wrong and believe it works. This prints what Koios
 * returns, raw, so the decoder can be written against a known shape
 * rather than a guessed one. That is the next step, not this one.
 *
 * READ ONLY, and preprod and mainnet are both offered because the
 * question is identical on either.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
require_once __DIR__ . '/lib/koios.php';
require_once __DIR__ . '/lib/anvil-lib.php';
require_once __DIR__ . '/lib/cardano-lib.php';
require_once __DIR__ . '/dhcfighters-config.php';
require_once __DIR__ . '/lib/dhcmint-lib.php';
admin_require();

include 'header.php';
admin_chrome('mint');
?>
<?php include 'admin-css.php'; ?>

<?php
/** Koios has its own host per network, same as Anvil. */
function mv_koios_base($network) {
	return $network === 'mainnet'
		? 'https://api.koios.rest/api/v1'
		: 'https://preprod.api.koios.rest/api/v1';
}

function mv_koios($network, $endpoint, $payload) {
	$ch = curl_init(mv_koios_base($network) . $endpoint);
	curl_setopt_array($ch, array(
		CURLOPT_POST           => true,
		CURLOPT_POSTFIELDS     => json_encode($payload),
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_TIMEOUT        => 25,
		CURLOPT_CONNECTTIMEOUT => 10,
		CURLOPT_HTTPHEADER     => koios_headers(),
	));
	$body = curl_exec($ch);
	$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);
	return array('status' => $code, 'json' => json_decode((string) $body, true),
	             'raw' => mb_substr((string) $body, 0, 4000));
}

dhcmint_install($conn);

/* Everything that has reached the chain, newest first. */
$mv_rows = array();
$r = @$conn->query("SELECT * FROM dhc_mints WHERE tx_hash <> '' ORDER BY updated_at DESC LIMIT 40");
if ($r) while ($row = $r->fetch_assoc()) $mv_rows[] = $row;

$mv_id  = (int) ($_GET['id'] ?? 0);
$mv_sel = null;
foreach ($mv_rows as $row) if ((int) $row['id'] === $mv_id) $mv_sel = $row;
if (!$mv_sel && $mv_rows) $mv_sel = $mv_rows[0];
?>

<h1 class="adm-h1">VERIFY A MINT</h1>
<p class="adm-note">Reads the asset back off the chain through Koios and shows it beside what
we stored when the transaction was built. CIP-68 metadata lives in a datum on the reference
(100) token, which is why an explorer is not the right place to check it.</p>

<?php if (!$mv_rows): ?>
  <div class="adm-card"><p class="adm-note">Nothing has reached the chain yet.
  Run a rehearsal first.</p></div>
<?php else: ?>

<div class="adm-card">
  <h4>Which mint</h4>
  <p class="adm-note">
    <?php foreach ($mv_rows as $row): ?>
      <a href="?id=<?php echo (int) $row['id']; ?>"
         class="<?php echo $mv_sel && $row['id'] === $mv_sel['id'] ? 'ta-on' : ''; ?>">
        #<?php echo (int) $row['serial']; ?> (<?php echo htmlspecialchars($row['network']); ?>)</a>
      &nbsp;
    <?php endforeach; ?>
  </p>
</div>

<?php
$net   = $mv_sel['network'];
$plain = dhcmint_asset_plain($mv_sel['serial']);
$refHex  = cardano_cip68_asset_name(100, $plain);
$userHex = cardano_cip68_asset_name(222, $plain);
$refUnit  = cardano_unit($mv_sel['policy_id'], $refHex);
$userUnit = cardano_unit($mv_sel['policy_id'], $userHex);

$txInfo  = mv_koios($net, '/tx_info',    array('_tx_hashes' => array($mv_sel['tx_hash'])));
$refInfo = mv_koios($net, '/asset_info', array('_asset_list' => array(array($mv_sel['policy_id'], $refHex))));
$usrInfo = mv_koios($net, '/asset_info', array('_asset_list' => array(array($mv_sel['policy_id'], $userHex))));
?>

<div class="adm-card">
  <h4>Fighter #<?php echo (int) $mv_sel['serial']; ?> on <?php echo htmlspecialchars($net); ?></h4>
  <p class="adm-note">
    state <b><?php echo htmlspecialchars($mv_sel['state']); ?></b><br>
    tx <code style="word-break:break-all"><?php echo htmlspecialchars($mv_sel['tx_hash']); ?></code><br>
    policy <code style="word-break:break-all"><?php echo htmlspecialchars($mv_sel['policy_id']); ?></code><br>
    reference (100) <code style="word-break:break-all"><?php echo htmlspecialchars($refUnit); ?></code><br>
    user (222) <code style="word-break:break-all"><?php echo htmlspecialchars($userUnit); ?></code>
  </p>
  <p class="adm-note">
    <?php
      $onChain = is_array($txInfo['json']) && !empty($txInfo['json']);
      $refSeen = is_array($refInfo['json']) && !empty($refInfo['json']);
      $usrSeen = is_array($usrInfo['json']) && !empty($usrInfo['json']);
    ?>
    <?php echo $onChain ? '<span class="ok-dot">&#10003;</span> the transaction is on chain'
                        : '<b class="warn">&#10007;</b> Koios does not have this transaction (yet)'; ?><br>
    <?php echo $refSeen ? '<span class="ok-dot">&#10003;</span> the reference (100) token exists'
                        : '<b class="warn">&#10007;</b> no reference token found'; ?><br>
    <?php echo $usrSeen ? '<span class="ok-dot">&#10003;</span> the user (222) token exists'
                        : '<b class="warn">&#10007;</b> no user token found'; ?>
    <br><small>A transaction can take a few minutes to appear, and Koios lags the tip slightly.
    "Not yet" and "never" look the same here, so re-check before concluding anything.</small>
  </p>
</div>

<div class="adm-card">
  <h4>What we stored when we built it</h4>
  <pre class="adm-pre" style="white-space:pre-wrap;word-break:break-word"><?php
    $meta = json_decode((string) $mv_sel['metadata'], true);
    echo htmlspecialchars(json_encode($meta ?: array(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
  ?></pre>
  <p class="adm-note">Image CID <code><?php echo htmlspecialchars($mv_sel['image_cid']); ?></code>
    <?php if ($mv_sel['image_cid'] !== ''): ?>
      &mdash; <a href="https://ipfs.io/ipfs/<?php echo urlencode($mv_sel['image_cid']); ?>"
                 target="_blank" rel="noopener">fetch it from a gateway</a>
    <?php endif; ?></p>
</div>

<?php
/*
 * WHAT THE CHAIN SAYS, DECODED -- and this is the authoritative view.
 *
 * WALLETS DISAGREE ABOUT CIP-68 and neither is evidence. Eternl decodes the
 * byte strings and shows text; Lace prints their raw CBOR as hex, header byte
 * and all, while rendering the KEYS as text. Looking at the same token in two
 * wallets produced two different answers and an hour of chasing a difference
 * that was not in the token.
 *
 * So the question "what does the chain actually say" gets an answer that does
 * not depend on anybody's client. The datum is fetched by its hash and
 * decoded here, by the inverse of the function that wrote it.
 *
 * BY HASH, because /tx_info returns inline_datum as null for some outputs
 * while still reporting datum_hash -- /datum_info serves the bytes.
 */
$mv_decoded = null; $mv_datum_hash = ''; $mv_datum_err = '';
if (!empty($mv_sel['tx_hash'])) {
	$ti = json_decode($txInfo['raw'], true);
	$t  = is_array($ti) ? ($ti[0] ?? null) : null;
	foreach ((array) ($t['outputs'] ?? array()) as $o) {
		if (!empty($o['datum_hash'])) { $mv_datum_hash = (string) $o['datum_hash']; break; }
	}
	if ($mv_datum_hash !== '') {
		$dr = ctx_koios((string) $mv_sel['network'], '/datum_info', array('_datum_hashes' => array($mv_datum_hash)));
		$db = $dr['ok'] && is_array($dr['data']) ? ($dr['data'][0]['bytes'] ?? '') : '';
		if ($db === '') $mv_datum_err = $dr['ok'] ? 'the chain has the hash but not yet the bytes' : $dr['error'];
		else $mv_decoded = ctx_decode_cip68_datum($db);
	}
}
?>
<div class="adm-card">
  <h4>What the chain says, decoded</h4>
  <p class="adm-note">
    Read off the chain by datum hash and decoded here, not taken from a wallet.
    <b>Eternl and Lace disagree about CIP-68</b> &mdash; one decodes the byte strings to
    text, the other prints their raw CBOR as hex &mdash; so neither is evidence about
    whether a token is right. This is.
  </p>
  <?php if ($mv_datum_hash !== ''): ?>
    <p class="adm-note">datum hash <code><?php echo htmlspecialchars($mv_datum_hash); ?></code></p>
  <?php endif; ?>
  <?php if ($mv_decoded && !empty($mv_decoded['ok'])): ?>
    <p class="adm-note">constructor 121, <b><?php echo (int) $mv_decoded['fields']; ?></b> fields,
      version <b><?php echo htmlspecialchars((string) $mv_decoded['version']); ?></b>
      <?php if ((int) $mv_decoded['fields'] !== 3): ?>
        &mdash; <b class="warn">CIP-68 wants three (metadata, version, extra)</b>
      <?php endif; ?></p>
    <table class="adm-table">
      <tr><th>Key</th><th>Value</th></tr>
      <?php foreach ($mv_decoded['metadata'] as $k => $v): ?>
        <tr><td><?php echo htmlspecialchars((string) $k); ?></td>
            <td><?php echo htmlspecialchars((string) $v); ?></td></tr>
      <?php endforeach; ?>
    </table>
    <?php
      /* The strongest check available: does the chain agree with what we
         meant to write? Not "does it look right" but "is it the same". */
      $stored = json_decode((string) $mv_sel['metadata'], true);
      $same = is_array($stored) && count($stored) === count($mv_decoded['metadata']);
      if ($same) foreach ($stored as $k => $v) {
        if (!array_key_exists($k, $mv_decoded['metadata'])
            || (string) $mv_decoded['metadata'][$k] !== (string) $v) { $same = false; break; }
      }
    ?>
    <p class="adm-note"><b class="<?php echo $same ? 'ok-dot' : 'warn'; ?>">
      <?php echo $same ? 'Identical to what we built.'
                       : 'DIFFERENT from what we built - compare against the card above.'; ?></b></p>
  <?php elseif ($mv_decoded): ?>
    <p class="adm-note"><b class="warn">Could not decode:</b>
      <?php echo htmlspecialchars((string) $mv_decoded['error']); ?></p>
  <?php else: ?>
    <p class="adm-note"><?php echo htmlspecialchars($mv_datum_err !== '' ? $mv_datum_err
      : 'No datum found for this transaction yet.'); ?></p>
  <?php endif; ?>
</div>

<div class="adm-card">
  <h4>What the chain says, raw</h4>
  <p class="adm-note">Kept because a decoder can only show what it understands, and the
  raw bytes are what you fall back to when something unexpected arrives.</p>
  <?php foreach (array('tx_info' => $txInfo, 'asset_info (100)' => $refInfo,
                       'asset_info (222)' => $usrInfo) as $label => $res): ?>
    <p class="adm-note"><b><?php echo htmlspecialchars($label); ?></b>
      &mdash; HTTP <?php echo (int) $res['status']; ?></p>
    <pre class="adm-pre" style="white-space:pre-wrap;word-break:break-all;max-height:18rem;overflow:auto"><?php
      echo htmlspecialchars($res['raw'] !== '' ? $res['raw'] : '(empty)');
    ?></pre>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="adm-card">
  <h4>A real CIP-68 asset we already track</h4>
  <p class="adm-note">
    The decoder has to be written against a real datum, and the platform already holds
    thousands of assets. If any of them are CIP-68, their reference token is a working sample
    on <b>mainnet</b> &mdash; which beats waiting for our own first mint, and beats guessing.
    <br><small>A CIP-68 asset name begins with a four-byte label: <code>000643b0</code> for the
    reference token, <code>000de140</code> for the user token.</small>
  </p>
  <?php
  /*
   * CARDANO ONLY. The first version of this ordered by id descending and
   * got four EVM assets -- 0x09d5...:4878, a contract address and a token
   * id -- because the newest rows on this platform are Polygon. Both the
   * samples AND the search were looking at the wrong chain.
   */
  $mv_shape = array();
  $r = @$conn->query("SELECT n.asset_id, n.asset_name, c.name AS cname
                        FROM nfts n LEFT JOIN collections c ON c.id = n.collection_id
                       WHERE n.blockchain_id = 1 AND n.asset_id <> ''
                       ORDER BY n.id DESC LIMIT 4");
  if ($r) while ($row = $r->fetch_assoc()) $mv_shape[] = $row;
  ?>
  <p class="adm-note"><b>What asset_id looks like here:</b></p>
  <?php foreach ($mv_shape as $row): ?>
    <p class="adm-note"><code style="word-break:break-all"><?php echo htmlspecialchars($row['asset_id']); ?></code>
      <small>(<?php echo strlen($row['asset_id']); ?> chars)
      &mdash; <?php echo htmlspecialchars($row['asset_name']); ?>
      <?php if (!empty($row['cname'])): ?>in <?php echo htmlspecialchars($row['cname']); ?><?php endif; ?></small></p>
  <?php endforeach; ?>

  <?php
  /* Anything whose asset name carries a CIP-68 label. Both orderings are
     tried because asset_id may be policy+name or something else entirely. */
  $mv_hits = array();
  $r = @$conn->query(
      "SELECT n.asset_id, n.asset_name, c.name AS cname FROM nfts n
         LEFT JOIN collections c ON c.id = n.collection_id
        WHERE n.blockchain_id = 1
          AND (n.asset_id LIKE '%000643b0%' OR n.asset_id LIKE '%000de140%')
        LIMIT 10");
  if ($r) while ($row = $r->fetch_assoc()) $mv_hits[] = $row;

  /*
   * ASK THE POLICY, NOT THE FINGERPRINT.
   *
   * nfts.asset_id is a CIP-14 FINGERPRINT -- asset1wwtf3pp... -- which
   * is a hash of policy and asset name together. The CIP-68 label is
   * not visible in it, so searching fingerprints for 000643b0 could
   * never have matched anything and "none found" meant nothing. Slicing
   * 56 characters off one produced a policy id that was not hex, which
   * is what Koios was objecting to.
   *
   * collections.policy holds the real policy id, which is the thing
   * Koios can actually answer questions about.
   */
  $mv_appr = array();
  $r = @$conn->query(
      "SELECT c.id, c.name, c.policy, COUNT(n.id) AS held
         FROM collections c LEFT JOIN nfts n ON n.collection_id = c.id
        WHERE c.policy <> '' AND c.name LIKE '%pprentice%'
        GROUP BY c.id, c.name, c.policy LIMIT 5");
  if ($r) while ($row = $r->fetch_assoc()) $mv_appr[] = $row;
  ?>
  <?php if ($mv_appr): ?>
    <?php foreach ($mv_appr as $a): ?>
      <p class="adm-note"><b><?php echo htmlspecialchars($a['name']); ?></b>
        &mdash; <?php echo (int) $a['held']; ?> held here<br>
        policy <code style="word-break:break-all"><?php echo htmlspecialchars($a['policy']); ?></code></p>
      <?php
      $apList = preg_match('/^[0-9a-f]{56}$/i', $a['policy'])
        ? mv_koios('mainnet', '/policy_asset_list', array('_asset_policy' => strtolower($a['policy'])))
        : array('status' => 0, 'raw' => '(policy is not a 28-byte hex id)', 'json' => null);
      $c68 = 0; $names = array();
      foreach ((array) ($apList['json'] ?: array()) as $row) {
        $n = (string) ($row['asset_name'] ?? '');
        if (strpos($n, '000643b0') === 0 || strpos($n, '000de140') === 0) $c68++;
        if (count($names) < 6) $names[] = $n;
      }
      ?>
      <p class="adm-note">policy_asset_list &mdash; HTTP <?php echo (int) $apList['status']; ?>,
        <?php echo is_array($apList['json']) ? count($apList['json']) : 0; ?> assets,
        <b class="<?php echo $c68 ? 'ok-dot' : 'warn'; ?>"><?php echo $c68; ?></b> carrying a CIP-68 label.</p>
      <?php if ($names): ?>
        <p class="adm-note"><small>first asset names, hex:<br>
          <?php foreach ($names as $n) echo '<code>' . htmlspecialchars($n) . '</code><br>'; ?></small></p>
      <?php else: ?>
        <pre class="adm-pre" style="white-space:pre-wrap;word-break:break-all;max-height:14rem;overflow:auto"><?php
          echo htmlspecialchars(mb_substr($apList['raw'], 0, 1200)); ?></pre>
      <?php endif; ?>
      <?php
      /*
       * A REAL CIP-68 DATUM. The reference token sits in a UTxO carrying
       * an inline datum, and that datum is the metadata -- so this is the
       * exact shape our own decoder has to read. Fetched from mainnet,
       * from a collection that has been live for a long time, which is a
       * far better specimen than whatever our first rehearsal produces.
       */
      if ($c68 && $names) {
        $pick = '';
        foreach ($names as $n) if (strpos($n, '000643b0') === 0) { $pick = $n; break; }
        if ($pick !== '') {
          $ut = mv_koios('mainnet', '/asset_utxos',
                array('_asset_list' => array(array(strtolower($a['policy']), $pick)),
                      '_extended' => true));
          echo '<p class="adm-note"><b>A real reference token\'s UTxO</b> &mdash; asset name <code>'
             . htmlspecialchars($pick) . '</code>, which is "'
             . htmlspecialchars(@hex2bin(substr($pick, 8)) ?: '?') . '". HTTP '
             . (int) $ut['status'] . '. The inline datum below is what a CIP-68 decoder reads.</p>';
          echo '<pre class="adm-pre" style="white-space:pre-wrap;word-break:break-all;'
             . 'max-height:28rem;overflow:auto">'
             . htmlspecialchars(mb_substr($ut['raw'], 0, 3500)) . '</pre>';
        }
      }
      ?>
    <?php endforeach; ?>
  <?php else: ?>
    <p class="adm-note">No collection here matches "Apprentice" with a policy id on it.</p>
  <?php endif; ?>
  <?php if (!$mv_hits): ?>
    <p class="adm-note"><small>(The fingerprint search finds nothing by design &mdash; a CIP-14
      fingerprint hashes the policy and name together, so a label cannot show through it.
      The policy lookup above is the one that answers this.)</small></p>
  <?php else: ?>
    <p class="adm-note"><span class="ok-dot">Found <?php echo count($mv_hits); ?></span>
      &mdash; fetching the first one's datum from mainnet Koios.</p>
    <?php foreach ($mv_hits as $h): ?>
      <p class="adm-note"><code style="word-break:break-all"><?php echo htmlspecialchars($h['asset_id']); ?></code>
        <small><?php echo htmlspecialchars($h['asset_name']); ?></small></p>
    <?php endforeach; ?>
    <?php
    $u  = $mv_hits[0]['asset_id'];
    $pol = substr($u, 0, 56); $nm = substr($u, 56);
    $samp = mv_koios('mainnet', '/asset_info', array('_asset_list' => array(array($pol, $nm))));
    ?>
    <p class="adm-note"><b>asset_info</b> &mdash; HTTP <?php echo (int) $samp['status']; ?></p>
    <pre class="adm-pre" style="white-space:pre-wrap;word-break:break-all;max-height:22rem;overflow:auto"><?php
      echo htmlspecialchars($samp['raw'] !== '' ? $samp['raw'] : '(empty)'); ?></pre>
  <?php endif; ?>
</div>

<div class="adm-card">
  <h4>What every CIP-68 collection here actually puts in its metadata</h4>
  <p class="adm-note">
    One collection tells you what that collection did, not what is right. CIP-68 specifies the
    <b>structure</b> -- a constructor holding a metadata map and a version -- and Anvil builds
    that for us. What is genuinely ours to choose is the <b>field names inside</b>, which are
    convention rather than spec. So this reads several and compares.
    <br><small>Capped at 25 collections and one asset each; Koios is being asked a real
    question per policy.</small>
  </p>
  <?php
  $mv_cols = array();
  $r = @$conn->query("SELECT c.id, c.name, c.policy FROM collections c
                       WHERE c.policy REGEXP '^[0-9a-fA-F]{56}$'
                       ORDER BY c.id ASC LIMIT 80");
  if ($r) while ($row = $r->fetch_assoc()) $mv_cols[] = $row;

  /*
   * COUNT THE STAGES SEPARATELY. The first version reported "no CIP-68
   * collection answered with a readable metadata map" while the section
   * directly above it was displaying one, because the id-ordered LIMIT
   * had simply not reached it -- and a bare null result cannot tell you
   * that from a broken parser. Each stage is counted so the page says
   * which one ran out.
   */
  $mv_stat = array('scanned' => 0, 'cip68' => 0, 'utxo' => 0, 'parsed' => 0);
  $mv_seen = array();   /* collection => fields */
  $mv_tally = array();  /* field => collections using it */
  foreach ($mv_cols as $c) {
      if ($mv_stat['parsed'] >= 6) break;     /* enough to compare */
      $mv_stat['scanned']++;
      $lst = mv_koios('mainnet', '/policy_asset_list', array('_asset_policy' => strtolower($c['policy'])));
      $ref = '';
      foreach ((array) ($lst['json'] ?: array()) as $row) {
          $n = (string) ($row['asset_name'] ?? '');
          if (strpos($n, '000643b0') === 0) { $ref = $n; break; }
      }
      if ($ref === '') continue;                     /* not CIP-68 */
      $mv_stat['cip68']++;

      $ut = mv_koios('mainnet', '/asset_utxos',
            array('_asset_list' => array(array(strtolower($c['policy']), $ref)), '_extended' => true));
      $fields = array();
      /* Walk whatever Koios handed back for anything shaped like the
         metadata map: a list of {k:{bytes},v:{...}} pairs. */
      $walk = function ($node) use (&$walk, &$fields) {
          if (!is_array($node)) return;
          if (isset($node['map']) && is_array($node['map'])) {
              foreach ($node['map'] as $pair) {
                  if (isset($pair['k']['bytes'])) {
                      $k = @hex2bin((string) $pair['k']['bytes']);
                      if ($k !== false && $k !== '' && preg_match('/^[\x20-\x7e]+$/', $k)) $fields[] = $k;
                  }
              }
          }
          foreach ($node as $v) if (is_array($v)) $walk($v);
      };
      if (is_array($ut['json']) && $ut['json']) $mv_stat['utxo']++;
      $walk($ut['json'] ?: array());
      $fields = array_values(array_unique($fields));
      if (!$fields) continue;
      $mv_stat['parsed']++;

      $mv_seen[$c['name']] = $fields;
      foreach ($fields as $f) $mv_tally[$f] = ($mv_tally[$f] ?? 0) + 1;
  }
  arsort($mv_tally);
  ?>
  <p class="adm-note"><small>scanned <?php echo (int) $mv_stat['scanned']; ?> collection(s)
    &rarr; <?php echo (int) $mv_stat['cip68']; ?> are CIP-68
    &rarr; <?php echo (int) $mv_stat['utxo']; ?> returned a UTxO
    &rarr; <?php echo (int) $mv_stat['parsed']; ?> had a readable metadata map.</small></p>
  <?php if (!$mv_seen): ?>
    <p class="adm-note"><b class="warn">Nothing to compare.</b> Read the counts above: if
    CIP-68 is 0 the scan never reached one, and if it is non-zero but parsed is 0 the walker
    is wrong.</p>
  <?php else: ?>
    <p class="adm-note"><b><?php echo count($mv_seen); ?></b> CIP-68 collection(s) read.</p>
    <div class="adm-tablewrap">
    <table class="adm-table">
      <tr><th>Field</th><th>Used by</th><th>Do we send it?</th></tr>
      <?php
      $ours = array();
      try { $ours = array_keys(dhcmint_metadata(array('serial' => 1, 'name' => 'x'),
                    array('head' => 'mk100'), 'bafyTEST', 'preprod')); } catch (Exception $e) {}
      $oursLower = array_map('strtolower', $ours);
      foreach ($mv_tally as $f => $n):
        $have = in_array(strtolower($f), $oursLower, true); ?>
        <tr>
          <td><code><?php echo htmlspecialchars($f); ?></code></td>
          <td><?php echo (int) $n; ?> of <?php echo count($mv_seen); ?></td>
          <td><?php echo $have ? '<span class="ok-dot">yes</span>'
                               : '<small class="adm-note">no</small>'; ?></td>
        </tr>
      <?php endforeach; ?>
      <?php foreach ($ours as $f): if (isset($mv_tally[$f])) continue; ?>
        <tr>
          <td><code><?php echo htmlspecialchars($f); ?></code></td>
          <td><small class="adm-note">nobody else</small></td>
          <td><span class="ok-dot">ours</span></td>
        </tr>
      <?php endforeach; ?>
    </table>
    </div>
    <?php foreach ($mv_seen as $cname => $fields): ?>
      <p class="adm-note"><b><?php echo htmlspecialchars($cname); ?></b>:
        <small><?php echo htmlspecialchars(implode(', ', $fields)); ?></small></p>
    <?php endforeach; ?>
  <?php endif; ?>
</div>

<style>.ta-on { color:#00c8a0; font-weight:bold; }</style>
</html>
