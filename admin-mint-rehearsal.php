<?php
/*
 * admin-mint-rehearsal.php -- mint one Fighter on preprod, by hand.
 *
 * WHAT THIS IS FOR. The four endpoints can be reasoned about but not
 * believed until a real wallet has signed a real transaction and a real
 * node has accepted it. This is the page that does that, once, under
 * supervision, before any of it is offered to a player.
 *
 * PREPROD IS HARD-CODED. Not a dropdown, not a parameter, not a
 * constant that could be edited in a hurry -- the string 'preprod' is
 * written into every call on this page. A rehearsal page that could be
 * pointed at mainnet is a rehearsal page that will be, at the worst
 * possible moment, and the whole value of a rehearsal is that it cannot
 * cost anything.
 *
 * RAW CIP-30, NOT LUCID. wallet.js uses Lucid to read two addresses and
 * has a long comment about why it passes no provider: Lucid's
 * initialisation fetches protocol parameters and throws on current
 * cost models. We need getUtxos, getChangeAddress and signTx, all of
 * which are CIP-30 itself. Going through a library that breaks on
 * startup to reach methods it is only wrapping would be the wrong
 * trade.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
require_once __DIR__ . '/dhcfighters-lib.php';
require_once __DIR__ . '/lib/ipfs-lib.php';
require_once __DIR__ . '/lib/dhcmint-lib.php';
admin_require();

include 'header.php';
admin_chrome('mintrehearse');
?>
<?php include 'admin-css.php'; ?>

<?php
$rh_net   = 'preprod';
$rh_ready = dhcmint_ready($conn, $rh_net);
$rh_open  = dhcmint_is_open($conn, $rh_net);
$rh_uid   = (int) $_SESSION['userData']['user_id'];

$rh_fighters = array();
$r = @$conn->query(sprintf(
	"SELECT id, serial, name FROM dhc_fighters
	  WHERE user_id = %d AND invalid = 0 AND disassembled_at IS NULL
	  ORDER BY serial ASC LIMIT 100", $rh_uid));
if ($r) while ($row = $r->fetch_assoc()) $rh_fighters[] = $row;
?>

<h1 class="adm-h1">MINT REHEARSAL &mdash; PREPROD</h1>
<p class="adm-note">
  This page is <b>locked to preprod</b>. It cannot be pointed at mainnet.
  It walks one of your own Fighters through the three steps a player would take,
  with your wallet paying testnet ADA.
  <br><a href="admin-mint.php">Readiness is on the Mint page</a>.
</p>

<?php if (!$rh_ready || !$rh_open): ?>
<div class="adm-card">
  <h4>Not yet</h4>
  <p class="adm-note">
    <?php if (!$rh_ready): ?>
      Preprod is <b class="warn">not configured</b> &mdash; see the Mint page for which rows are unticked.<br>
    <?php endif; ?>
    <?php if (!$rh_open): ?>
      The preprod gate is <b class="warn">shut</b> &mdash;
      <a href="admin-mint.php">open it on the Mint page</a>.
    <?php endif; ?>
  </p>
</div>
<?php endif; ?>

<div class="adm-card">
  <h4>1. Pick a Fighter</h4>
  <?php if (!$rh_fighters): ?>
    <p class="adm-note">You have no Fighters built.</p>
  <?php else: ?>
    <?php
      /*
       * AN UNNAMED FIGHTER CANNOT BE MINTED, so it is marked here rather than
       * refused three clicks later. dhcf_display_name() falls back to the
       * serial, which made an unnamed Fighter look named in this list and the
       * refusal at Prepare look like a fault in the page.
       */
      $rh_unnamed = 0;
      foreach ($rh_fighters as $f) if (trim((string) $f['name']) === '') $rh_unnamed++;
    ?>
    <select id="rh-fighter" class="adm-input">
      <?php foreach ($rh_fighters as $f): $nm = trim((string) $f['name']); ?>
        <option value="<?php echo (int) $f['id']; ?>"<?php if ($nm === '') echo ' disabled'; ?>>#<?php echo (int) $f['serial']; ?>
          &mdash; <?php echo $nm === '' ? 'no name &mdash; cannot be minted'
                                        : htmlspecialchars($nm); ?></option>
      <?php endforeach; ?>
    </select>
    <?php if ($rh_unnamed): ?>
      <p class="adm-note"><?php printf('%d of your Fighters %s no name.',
        $rh_unnamed, $rh_unnamed === 1 ? 'has' : 'have'); ?>
        Every Fighter in the collection is named by whoever built it, so the mint
        refuses an unnamed one &mdash;
        <a href="dhcfighters.php">name them on the Fighters page</a>.</p>
    <?php endif; ?>
  <?php endif; ?>
</div>

<div class="adm-card">
  <h4>2. Connect a wallet</h4>
  <p class="adm-note">It must be set to <b>Preprod</b> &mdash; <b class="warn">not Preview</b>.
  A mainnet wallet is refused by the server, which reads the network out of the address
  header rather than trusting the page. <b>Preview cannot be refused the same way:</b>
  every Cardano testnet shares network id 0, so a Preview wallet reports as "testnet"
  and its address decodes as preprod. Nothing here can tell them apart. A Preview wallet
  therefore connects cleanly and then fails at Build or Submit, because its UTxOs do not
  exist on preprod &mdash; if Build rejects the inputs, check the network in Lace first.</p>
  <div id="rh-wallets"></div>
  <p class="adm-note" id="rh-wallet-state">Not connected.</p>
</div>

<div class="adm-card">
  <h4>3. Run it</h4>
  <p class="adm-note">Each step is separate so a failure says which one. Only
  <b>Submit</b> is irreversible, and on preprod even that costs nothing real.</p>
  <p class="adm-note">
    <b>A bare asset name in your wallet is not a failed mint.</b> CIP-68 keeps the
    metadata as a datum on the <b>reference token</b>, at an address we control &mdash;
    not on the mint transaction, which is where wallets and explorers traditionally
    look. So the token can arrive showing <code>DHC2F449</code> with no picture and no
    traits while everything is exactly right. Whether it renders depends on whether
    that wallet resolves CIP-68 at all; to find out in advance, open any
    <b>Apprentices</b> NFT on mainnet in the same wallet &mdash; that collection is
    CIP-68 too, so if it draws, yours will.
    <a href="admin-mint-verify.php">Verify a Mint</a> is the authority either way:
    it reads the datum off the reference token rather than asking an explorer.
  </p>
  <p>
    <button class="adm-btn" id="rh-prepare" disabled>Prepare</button>
    <button class="adm-btn" id="rh-build"   disabled>Build</button>
    <button class="adm-btn" id="rh-submit"  disabled>Sign &amp; submit</button>
    <button class="adm-btn" id="rh-status"  disabled>Check status</button>
  </p>
  <p class="adm-note" style="margin-top:14px">
    <b>After it is minted:</b> a Fighter's traits change when it is re-kitted, and the
    chain has to follow. <b>Update</b> rewrites the reference token's datum to match the
    Fighter as it stands now &mdash; re-rendering and re-pinning the artwork first if the
    build changed. The token in the wallet is never touched; it finds its metadata by
    name. This is the whole reason the collection is CIP-68 rather than CIP-25, which
    freezes at mint.
  </p>
  <p>
    <button class="adm-btn" id="rh-update"     disabled>Build update</button>
    <button class="adm-btn" id="rh-update-sub" disabled>Sign &amp; submit update</button>
  </p>
  <pre class="adm-pre" id="rh-log" style="white-space:pre-wrap;word-break:break-word;max-height:26rem;overflow:auto">ready.</pre>
</div>

<script>
(function () {
  var NET = 'preprod';                 // not configurable, deliberately
  var api = null, tx = null;
  var log = document.getElementById('rh-log');
  var fighterSel = document.getElementById('rh-fighter');

  function say(s, obj) {
    log.textContent += '\n' + s + (obj !== undefined ? '\n' + JSON.stringify(obj, null, 2) : '');
    log.scrollTop = log.scrollHeight;
  }
  function fid() { return fighterSel ? fighterSel.value : 0; }

  function post(url, data) {
    var body = new URLSearchParams();
    Object.keys(data).forEach(function (k) {
      if (Array.isArray(data[k])) data[k].forEach(function (v) { body.append(k + '[]', v); });
      else body.append(k, data[k]);
    });
    return fetch(url, { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body.toString() }).then(function (r) { return r.json(); });
  }

  /* The wallets the browser actually has. CIP-30 puts them on
     window.cardano keyed by name, each with enable(). */
  var box = document.getElementById('rh-wallets');
  var found = [];
  if (window.cardano) {
    Object.keys(window.cardano).forEach(function (k) {
      var w = window.cardano[k];
      if (w && typeof w.enable === 'function' && k !== 'enable') found.push(k);
    });
  }
  if (!found.length) {
    box.innerHTML = '<p class="adm-note">No CIP-30 wallet extension found in this browser.</p>';
  } else {
    found.forEach(function (k) {
      var b = document.createElement('button');
      b.className = 'adm-btn'; b.textContent = k;
      b.onclick = function () {
        b.disabled = true;
        window.cardano[k].enable().then(function (a) {
          api = a;
          return api.getNetworkId();
        }).then(function (id) {
          /* 0 is every testnet, 1 is mainnet. Reported for the operator;
             the server checks it again and is the one that matters. */
          document.getElementById('rh-wallet-state').textContent =
            'Connected to ' + k + ' (network id ' + id + ', ' + (id === 1 ? 'MAINNET' : 'testnet') + ').';
          if (id === 1) { say('this wallet is on mainnet; switch it to preprod'); return; }
          ['rh-prepare','rh-build','rh-submit','rh-status','rh-update','rh-update-sub'].forEach(function (x) {
            document.getElementById(x).disabled = false;
          });
          say('wallet connected: ' + k);
        }).catch(function (e) {
          b.disabled = false; say('wallet refused: ' + (e && e.message ? e.message : e));
        });
      };
      box.appendChild(b);
    });
  }

  document.getElementById('rh-prepare').onclick = function () {
    say('--- prepare: render 2500px, pin, read it back');
    post('ajax/mint-prepare.php', { fighter_id: fid(), network: NET })
      .then(function (d) {
        if (!d.ok) { say('failed', d); return; }
        /*
         * THE METADATA IS PRINTED ON ITS OWN, because it is the only part of
         * this response that is permanent. Dumped as one blob, the fields
         * around it -- provider_holds_it, gateway -- read as though they were
         * going on chain too, and the first question asked of this page was
         * whether provider_holds_it would be minted. They are diagnostics
         * about the pin; the metadata is the datum.
         */
        var meta = d.metadata || {};
        say('pinned', { image_cid: d.image_cid, asset_name: d.asset_name,
                        provider_holds_it: d.provider_holds_it, gateway: d.gateway });
        say('--- THIS is what goes on chain (CIP-68 datum):', meta);
      });
  };

  document.getElementById('rh-build').onclick = function () {
    if (!api) return say('connect a wallet first');
    say('--- build: asking the wallet for UTxOs');
    Promise.all([api.getUtxos(), api.getChangeAddress()]).then(function (res) {
      var utxos = res[0] || [];
      say('wallet returned ' + utxos.length + ' UTxO(s)');
      return post('ajax/mint-build.php', {
        fighter_id: fid(), network: NET, change_address: res[1], utxos: utxos });
    }).then(function (d) {
      if (d.ok) { tx = d.transaction; say('built ' + (tx.length / 2) + ' bytes', { asset_name: d.asset_name, policy_id: d.policy_id }); }
      else say('failed', d);
    }).catch(function (e) { say('wallet error: ' + (e && e.message ? e.message : e)); });
  };

  document.getElementById('rh-submit').onclick = function () {
    if (!api || !tx) return say('build first');
    say('--- submit: asking the wallet to sign (partial)');
    api.signTx(tx, true).then(function (witness) {
      say('wallet signed; adding the policy witness server-side');
      return post('ajax/mint-submit.php', { fighter_id: fid(), network: NET, witness: witness });
    }).then(function (d) {
      say(d.ok ? 'SUBMITTED ' + d.tx_hash : 'failed', d);
    }).catch(function (e) { say('wallet error: ' + (e && e.message ? e.message : e)); });
  };

  /*
   * THE UPDATE. Same two-step shape as the mint, and for the same reason: the
   * transaction is built and KEPT server-side, and the browser only ever
   * sends back a witness. Signing a transaction a client handed back would
   * let one substitute a transaction spending the reference token to itself.
   */
  var upd = null;
  document.getElementById('rh-update').onclick = function () {
    if (!api) return say('connect a wallet first');
    say('--- update: re-render if needed, then rewrite the datum');
    Promise.all([api.getUtxos(), api.getChangeAddress()]).then(function (res) {
      return post('ajax/mint-update.php', {
        fighter_id: fid(), network: NET, change_address: res[1], utxos: res[0] || [] });
    }).then(function (d) {
      if (!d.ok) { say('failed', d); return; }
      upd = d.transaction;
      say('built an update' + (d.traits_changed ? ' (the build changed, so the art was re-pinned)' : ''),
          { image_cid: d.image_cid, ref_input: d.ref_input, fee: d.fee });
      say('--- the NEW datum:', d.metadata);
    }).catch(function (e) { say('wallet error: ' + (e && e.message ? e.message : e)); });
  };

  document.getElementById('rh-update-sub').onclick = function () {
    if (!api || !upd) return say('build the update first');
    say('--- update: asking the wallet to sign (partial)');
    api.signTx(upd, true).then(function (witness) {
      say('wallet signed; adding the policy witness server-side');
      return post('ajax/mint-update-submit.php', { fighter_id: fid(), network: NET, witness: witness });
    }).then(function (d) {
      say(d.ok ? 'UPDATE SUBMITTED ' + d.tx_hash : 'failed', d);
      if (d.ok) upd = null;
    }).catch(function (e) { say('wallet error: ' + (e && e.message ? e.message : e)); });
  };

  document.getElementById('rh-status').onclick = function () {
    post('ajax/mint-status.php', { fighter_id: fid(), network: NET })
      .then(function (d) { say('status', d); });
  };
}());
</script>
</html>
