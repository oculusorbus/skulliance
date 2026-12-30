<?php
/*
 * dhcmint.php -- mint a Fighter as an NFT.
 *
 * WHAT THIS IS. A Fighter lives in this database: assembled from traits you
 * earned, numbered, named, and playable. Minting puts it on Cardano as a
 * CIP-68 token, which makes it yours in a way the platform cannot take back
 * and you can sell to somebody else.
 *
 * TESTNET FIRST, WITH THE COMMUNITY. This runs on preprod before it ever runs
 * on mainnet, deliberately and in public: fifty people with different wallets
 * and different UTxO shapes find in an afternoon what one person clicking
 * through finds in a month. Preprod tokens cost nothing, are worth nothing,
 * and sit under a different policy from the real collection -- which the page
 * says plainly, because somebody will otherwise think they have minted a
 * collectible.
 *
 * THE INSTRUCTIONS ARE ON THIS PAGE, NOT IN A DOC. Switching a wallet to a
 * testnet and finding a faucet is where every support question will come
 * from, and nobody goes and finds a guide -- they ask in Discord. So the
 * steps live exactly where somebody gets stuck.
 *
 * NOTHING HERE DECIDES ANYTHING. Every rule -- whether minting is open,
 * whether this Fighter is approved, what it costs, whether the name is taken
 * -- is enforced in ajax/mint-*.php against the gate. This page is a
 * sequence of buttons and an honest description of what each one does.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/dhcfighters-lib.php';
require_once __DIR__ . '/lib/ipfs-lib.php';
require_once __DIR__ . '/lib/dhcmint-lib.php';

$dm_uid = (int) ($_SESSION['userData']['user_id'] ?? 0);
if (!$dm_uid) { header('Location: index.php'); exit; }

/*
 * PREPROD UNTIL MAINNET IS DELIBERATELY OPENED. The network is not a
 * parameter and not a dropdown: a page that can be pointed at mainnet by
 * editing a URL is a page that will be, and the whole value of a public test
 * is that it cannot cost anybody anything.
 */
$dm_net   = dhcmint_is_open($conn, 'mainnet') ? 'mainnet' : 'preprod';
$dm_test  = $dm_net === 'preprod';
$dm_open  = dhcmint_is_open($conn, $dm_net);
$dm_ready = dhcmint_ready($conn, $dm_net);
$dm_price = dhcmint_price_usd($conn, $dm_net);
$dm_appr  = dhcmint_approval_required($conn, $dm_net);

/* Their Fighters, with whatever each one's mint record says. */
$dm_rows = array();
$r = @$conn->query(sprintf(
	"SELECT f.id, f.serial, f.name, f.traits,
	        m.state, m.tx_hash, m.reject_reason, m.approved_at, m.asset_name
	   FROM dhc_fighters f
	   LEFT JOIN dhc_mints m ON m.fighter_id = f.id AND m.network = '%s'
	  WHERE f.user_id = %d AND f.invalid = 0 AND f.disassembled_at IS NULL
	  ORDER BY f.serial ASC LIMIT 200",
	$conn->real_escape_string($dm_net), $dm_uid));
if ($r) while ($row = $r->fetch_assoc()) $dm_rows[] = $row;

$dm_art = dhcf_art_dir();

include 'header.php';
?>
<style>
.dm-wrap{max-width:1100px;margin:0 auto;padding:0 16px 48px;text-align:left}
.dm-wrap h1{letter-spacing:.08em;text-transform:uppercase;margin:18px 0 6px}
.dm-note{font-size:.9rem;color:#8fa6b8;line-height:1.5;margin:8px 0}
.dm-note b{color:#c8d8e8}
.dm-card{background:#0a1724;border:1px solid rgba(0,200,160,.16);padding:16px;margin:16px 0}
.dm-card h2{font-size:1rem;letter-spacing:.08em;text-transform:uppercase;margin:0 0 10px;color:#00c8a0}
.dm-test{border-color:rgba(232,177,76,.4);background:#1a1508}
.dm-test h2{color:#e8b14c}
.dm-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:14px;margin-top:12px}
.dm-f{border:1px solid rgba(0,200,160,.16);background:#07111d;padding:10px;position:relative}
.dm-f.sel{border-color:#00c8a0;box-shadow:0 0 0 1px #00c8a0 inset}
.dm-art{position:relative;width:100%;aspect-ratio:1;background:#050c14;overflow:hidden}
.dm-art img{position:absolute;inset:0;width:100%;height:100%}
.dm-f .nm{display:block;font-size:.84rem;margin-top:8px;color:#c8d8e8;word-break:break-word}
.dm-f .sn{display:block;font-size:.72rem;color:#5a7888;letter-spacing:.06em}

/* ================================================================== *
 * THE MOMENT IT LANDS
 *
 * Minting is the one thing on this platform that cannot be undone, and
 * the old ending was a line of text in a log. Somebody who has just
 * signed a transaction with their own wallet needs to be told, without
 * ambiguity, that it worked and that the thing is theirs.
 *
 * IT SHOWS THE ART, not a tick. The Fighter is what they minted and it
 * is the only image that means anything here. The layers are cloned
 * from the card they already selected, so there is no second request
 * and nothing to wait for -- the IPFS copy exists, but a gateway that
 * takes four seconds would put a grey box in the middle of the one
 * screen that has to feel certain.
 *
 * TWO STAGES, BECAUSE THERE ARE TWO FACTS. "Sent" is not "on chain": a
 * node accepting a transaction means it is valid, not that it is in a
 * block. So the overlay opens in a waiting state that says exactly
 * that, and only the confirmation gets the celebration. Reassurance
 * that arrives before the thing is true is not reassurance.
 * ================================================================== */
/*
 * THE TWO ALIGN-ITEMS LINES ARE THE WHOLE POINT AND THE ORDER IS THE
 * MECHANISM. `align-items:center` on a fixed overlay splits the excess
 * equally above and below, and a fixed element has nothing above its top
 * edge -- on a short screen the heading goes off the top and there is no
 * scrolling up to somewhere that does not exist. `safe center` centres while
 * it fits and behaves as flex-start the moment it does not; the flex-start
 * line above it is what a browser too old to parse `safe` falls back to.
 * Dropping it would land those browsers on `stretch`. See
 * overlay-centring-harness.php -- this is the same bug five phones have now
 * reported, and this overlay was about to be the sixth.
 */
#dm-done{position:fixed;inset:0;z-index:90;display:none;overflow:auto;
  align-items:flex-start;
  align-items:safe center;
  justify-content:center;
  background:rgba(3,8,14,.93);backdrop-filter:blur(3px);padding:20px}
#dm-done.on{display:flex}
#dm-done .box{width:100%;max-width:420px;text-align:center;position:relative}

/* The art, and a ring that turns while the chain is deciding. */
#dm-done .art{position:relative;width:min(340px,78vw);aspect-ratio:1;margin:0 auto 18px;
  background:#050c14;overflow:hidden;border:1px solid rgba(0,200,160,.3)}
#dm-done .art img{position:absolute;inset:0;width:100%;height:100%}
#dm-done .ring{position:absolute;inset:-11px;border:2px solid transparent;
  border-top-color:#00c8a0;border-radius:50%;animation:dm-spin 1.1s linear infinite}
#dm-done.landed .ring{display:none}
@keyframes dm-spin{to{transform:rotate(360deg)}}

/* Confirmed: the art is lit rather than merely shown. */
#dm-done.landed .art{animation:dm-pop .7s cubic-bezier(.17,.89,.32,1.28) both;
  border-color:#00c8a0;box-shadow:0 0 0 1px #00c8a0,0 0 42px rgba(0,200,160,.45)}
@keyframes dm-pop{0%{transform:scale(.92)}60%{transform:scale(1.04)}100%{transform:scale(1)}}

/* A sweep across the art, once, as it lands -- the chain closing. */
#dm-done .sweep{position:absolute;inset:0;pointer-events:none;opacity:0;
  background:linear-gradient(105deg,transparent 38%,rgba(255,255,255,.55) 50%,transparent 62%)}
#dm-done.landed .sweep{animation:dm-sweep .9s ease-out .15s both}
@keyframes dm-sweep{0%{opacity:0;transform:translateX(-120%)}
  25%{opacity:1}100%{opacity:0;transform:translateX(120%)}}

#dm-done h3{margin:0 0 6px;font-size:1.3rem;letter-spacing:.04em;color:#e6f2ff}
#dm-done.landed h3{color:#00c8a0}
#dm-done .sub{margin:0 0 14px;font-size:.86rem;color:#9fb6c8;line-height:1.5}
#dm-done .idt{font-size:.74rem;color:#5a7888;letter-spacing:.06em;word-break:break-all;
  margin:0 0 16px;font-family:ui-monospace,SFMono-Regular,Menlo,monospace}
#dm-done .idt b{color:#c8d8e8;font-weight:600}
#dm-done .acts{display:flex;gap:8px;justify-content:center;flex-wrap:wrap}
#dm-done .acts a,#dm-done .acts button{font:inherit;font-size:11px;letter-spacing:.08em;
  text-transform:uppercase;text-decoration:none;cursor:pointer;padding:9px 14px;
  border:1px solid #00c8a0;color:#00c8a0;background:transparent}
#dm-done .acts a:hover,#dm-done .acts button:hover{background:#00c8a0;color:#07111d}

/* Sparks. Canvas, because sixty DOM nodes animating is sixty layout
   invalidations, and this fires on a phone the moment a wallet returns. */
#dm-spark{position:absolute;inset:0;width:100%;height:100%;pointer-events:none}

/*
 * NOBODY IS MADE ILL BY A CONFIRMATION. Reduced motion keeps the whole
 * panel -- the art, the words, the link -- and drops only the movement.
 * The information was always the point; the animation was the welcome.
 */
@media (prefers-reduced-motion:reduce){
  #dm-done .ring{animation:none;border-top-color:transparent}
  #dm-done.landed .art,#dm-done.landed .sweep{animation:none}
  #dm-done .sweep{display:none}
}
.dm-tag{display:inline-block;font-size:.66rem;letter-spacing:.08em;text-transform:uppercase;
  padding:2px 6px;margin-top:6px;border:1px solid currentColor}
.dm-minted{color:#00c8a0}.dm-wait{color:#e8b14c}.dm-no{color:#ff5c5c}
.dm-steps{display:flex;flex-wrap:wrap;gap:8px;margin:12px 0}
.dm-steps button{font:inherit;font-size:.78rem;letter-spacing:.08em;text-transform:uppercase;
  padding:11px 18px;min-height:44px;cursor:pointer;border:1px solid #00c8a0;background:#00c8a0;color:#07111d;
  -webkit-user-select:none;user-select:none;touch-action:manipulation}
.dm-steps button:disabled{background:transparent;color:#2b3f50;border-color:#1d2d3d;cursor:not-allowed}
.dm-steps button:active:not(:disabled){transform:translateY(1px);filter:brightness(.9)}
.dm-log{background:#050c14;border:1px solid rgba(0,200,160,.12);padding:12px;font-size:.8rem;
  white-space:pre-wrap;word-break:break-word;max-height:22rem;overflow:auto;color:#8fa6b8}
.dm-wrap ol{margin:8px 0 0 20px;line-height:1.7;color:#8fa6b8;font-size:.9rem}
.dm-wrap ol b{color:#c8d8e8}
.dm-wrap a{color:#00c8a0}
</style>

<div class="dm-wrap">
<h1>Mint a Fighter</h1>

<?php if ($dm_test): ?>
<div class="dm-card dm-test">
  <h2>This is a test on Cardano's testnet</h2>
  <p class="dm-note">
    Nothing here is real and nothing here costs money. These tokens are minted on
    <b>Preprod</b>, a practice network, under a <b>different policy</b> from the real
    collection &mdash; they are not the collectible and they will never be worth anything.
    <br><br>
    We are doing this in public because fifty people with different wallets find problems
    in an afternoon that one person clicking through alone would take a month to meet.
    If something breaks, that is the point. <b>Please say so in Discord</b> &mdash; what you
    clicked and what it said.
  </p>
</div>

<div class="dm-card">
  <h2>Setting up, once</h2>
  <ol>
    <li>Install <a href="https://www.lace.io/" target="_blank" rel="noopener">Lace</a> if you
      do not have it. <b>Use Lace for this</b> &mdash; Eternl asks for your seed phrase when
      you switch it to a testnet, which you should not do.</li>
    <li>In Lace: settings &rarr; Network &rarr; <b>Testnet</b>, then pick
      <b>Preprod</b>. Cardano has two testnets and <b>Preview will not work</b> &mdash;
      it connects perfectly and then fails at the last step, because nothing can tell the
      two apart from your address.</li>
    <li>Copy your Preprod address. It starts <code>addr_test1</code>.</li>
    <li>Get free test ADA from the
      <a href="https://docs.cardano.org/cardano-testnets/tools/faucet" target="_blank" rel="noopener">Cardano faucet</a>
      &mdash; paste the address, choose <b>Preprod</b>, and it sends 10,000 tADA. A mint
      costs about <b>4 tADA</b>, so one request covers you for the whole test.</li>
    <li>Come back here and connect.</li>
  </ol>
  <p class="dm-note">
    When you are done testing, switch Lace back to Mainnet and your real wallet returns.
    It is the same wallet either way &mdash; the network is just a view of it.
  </p>
</div>
<?php endif; ?>

<?php if (!$dm_open || !$dm_ready): ?>
<div class="dm-card">
  <h2>Not open yet</h2>
  <p class="dm-note">Minting is closed at the moment. Watch Discord &mdash; it will be
  announced before it opens.</p>
</div>
<?php else: ?>

<div class="dm-card">
  <h2>1. Choose a Fighter</h2>
  <?php if (!$dm_rows): ?>
    <p class="dm-note">You have not built a Fighter yet.
      <a href="dhcfighters.php">Build one first</a>.</p>
  <?php else: ?>
    <p class="dm-note">
      Every Fighter needs a <b>name</b> before it can be minted &mdash; the number is a
      default, not a name, and everything in this collection is called something its
      builder chose. <a href="dhcfighters.php">Name them here</a>.
      <?php if ($dm_appr): ?>
        <br>Each one is <b>looked at by a human</b> before it mints. Nine layers of art can
        collide in ways no rule catches, and a bad token is forever.
      <?php endif; ?>
    </p>
    <div class="dm-grid">
      <?php foreach ($dm_rows as $f):
        $nm     = trim((string) $f['name']);
        $state  = (string) $f['state'];
        $done   = in_array($state, array('submitted', 'confirmed'), true);
        $traits = json_decode((string) $f['traits'], true) ?: array();
      ?>
        <div class="dm-f" data-id="<?php echo (int) $f['id']; ?>"
             data-serial="<?php echo (int) $f['serial']; ?>"
             data-named="<?php echo $nm !== '' ? '1' : '0'; ?>"
             data-state="<?php echo htmlspecialchars($state); ?>">
          <div class="dm-art">
            <?php foreach (dhcf_layers($traits, __DIR__ . '/' . $dm_art) as $L) {
              $st = ($L['nudge'] ? 'transform:translateY(' . $L['nudge'] . '%);' : '')
                  . dhcf_layer_clip_css($L['clip']);
              echo '<img loading="lazy" alt="" style="' . htmlspecialchars($st) . '" src="'
                 . htmlspecialchars($dm_art . '/250/' . $L['cat'] . '/' . $L['slug'] . '.png') . '">';
            } ?>
          </div>
          <span class="nm"><?php echo htmlspecialchars($nm !== '' ? $nm : 'Not named yet'); ?></span>
          <span class="sn"><?php echo htmlspecialchars(dhcf_default_name((int) $f['serial'])); ?></span>
          <?php if ($done): ?>
            <span class="dm-tag dm-minted">Minted</span>
          <?php elseif ($state === 'requested'): ?>
            <span class="dm-tag dm-wait">Waiting for review</span>
          <?php elseif ($state === 'rejected'): ?>
            <span class="dm-tag dm-no">Not approved</span>
          <?php elseif ($nm === ''): ?>
            <span class="dm-tag dm-no">Needs a name</span>
          <?php elseif (!empty($f['approved_at'])): ?>
            <span class="dm-tag dm-minted">Approved</span>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>

<div class="dm-card">
  <h2>2. Connect your wallet</h2>
  <p class="dm-note">
    <?php if ($dm_test): ?>
      It must be on <b>Preprod</b>. A mainnet wallet is refused by the server, which reads
      the network out of your address rather than trusting the page.
    <?php else: ?>
      Your Fighter's token is sent to this wallet, and it pays the network fee.
    <?php endif; ?>
  </p>
  <div id="dm-wallets" class="dm-steps"></div>
  <p class="dm-note" id="dm-wallet-state">Not connected.</p>
</div>

<div class="dm-card">
  <h2>3. Mint it</h2>
  <p class="dm-note">
    <?php if ($dm_price > 0): ?>
      <b>$<?php echo number_format($dm_price, 2); ?></b>, charged in ADA at the rate when you
      build. You will see the exact figure before you sign anything.
    <?php else: ?>
      Free for this test &mdash; you pay only the network's own fee, a fraction of a tADA.
    <?php endif; ?>
    <br>About <b>4 <?php echo $dm_test ? 't' : ''; ?>ADA</b> of your wallet goes with the
    token itself: Cardano requires a small amount to sit alongside any asset. That is not a
    charge, it is how the ledger works.
  </p>
  <div class="dm-steps">
    <?php if ($dm_appr): ?>
      <button id="dm-request" disabled>Ask to mint</button>
    <?php endif; ?>
    <button id="dm-prepare" disabled>Prepare artwork</button>
    <button id="dm-build"   disabled>Build</button>
    <button id="dm-submit"  disabled>Sign and mint</button>
    <button id="dm-status"  disabled>Check</button>
  </div>
  <pre class="dm-log" id="dm-log">Pick a Fighter to begin.</pre>
</div>
<?php endif; ?>
</div>

<script>
(function () {
  var NET = <?php echo json_encode($dm_net); ?>;
  /* Where to send somebody to see it for themselves. The network is in the
     HOSTNAME -- preprod.cardanoscan and cardanoscan are separate sites, and a
     mainnet link to a preprod hash shows "not found", which reads as a failed
     mint on the one screen that must not be ambiguous. */
  var SCAN    = <?php echo json_encode(dhcmint_explorer_base($dm_net)); ?>;
  var TESTNET = <?php echo $dm_test ? 'true' : 'false'; ?>;
  /* The first gateway that answered when the providers were last measured --
     the same one the Discord announcement uses, so if one is wrong both are
     wrong and it gets noticed once rather than never. */
  var GATEWAY = <?php echo json_encode(dhcmint_gateway_base()); ?>;
  var api = null, tx = null, picked = null;
  var log = document.getElementById('dm-log');
  if (!log) return;

  function say(s, obj) {
    log.textContent += '\n' + s + (obj !== undefined ? '\n' + JSON.stringify(obj, null, 2) : '');
    log.scrollTop = log.scrollHeight;
  }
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
  function btn(id) { return document.getElementById(id); }
  function sync() {
    /* Nothing is pressable until a Fighter is chosen AND a wallet is
       connected -- the server refuses either way, but a button you can press
       into a refusal is a button that reads as broken. */
    ['dm-request','dm-prepare','dm-build','dm-submit','dm-status'].forEach(function (id) {
      var b = btn(id); if (b) b.disabled = !picked || !api;
    });
  }

  document.querySelectorAll('.dm-f').forEach(function (card) {
    card.addEventListener('click', function () {
      if (card.dataset.named !== '1') {
        say('That Fighter has no name yet. Everything in this collection is called '
          + 'something its builder chose - name it on the Fighters page first.');
        return;
      }
      document.querySelectorAll('.dm-f').forEach(function (c) { c.classList.remove('sel'); });
      card.classList.add('sel');
      picked = card.dataset.id;
      log.textContent = 'Chose ' + (card.querySelector('.nm') || {}).textContent;
      sync();
    });
  });

  /*
   * ARRIVING FROM A FIGHTER PANEL. ?fighter=<serial> preselects that one and
   * scrolls to it, because somebody who clicked Mint on a specific Fighter
   * has already chosen -- being dropped at the top of a grid of two hundred
   * and asked to find it again is the platform forgetting what they just did.
   *
   * It CLICKS the card rather than setting `picked` directly, so the landing
   * goes through the same checks as a click: an unnamed Fighter says so here
   * instead of silently selecting and failing three buttons later. The serial
   * is only ever used to find a card already on this page, and the page only
   * draws this user's Fighters -- so a hand-typed serial selects nothing
   * rather than reaching somebody else's.
   */
  (function () {
    var want = (location.search.match(/[?&]fighter=(\d+)/) || [])[1];
    if (!want) return;
    var card = document.querySelector('.dm-f[data-serial="' + want + '"]');
    if (!card) return;
    card.click();
    try { card.scrollIntoView({ block: 'center', behavior: 'smooth' }); } catch (e) {}
  })();

  /* The wallets this browser actually has. CIP-30 puts them on
     window.cardano keyed by name, each with enable(). */
  var box = document.getElementById('dm-wallets');
  var found = [];
  if (window.cardano) {
    Object.keys(window.cardano).forEach(function (k) {
      var w = window.cardano[k];
      if (w && typeof w.enable === 'function' && k !== 'enable') found.push(k);
    });
  }
  if (!box) { /* page closed */ }
  else if (!found.length) {
    box.innerHTML = '<p class="dm-note">No Cardano wallet found in this browser. '
                  + '<a href="https://www.lace.io/" target="_blank" rel="noopener">Install Lace</a>, '
                  + 'then reload this page.</p>';
  } else {
    found.forEach(function (k) {
      var b = document.createElement('button');
      b.textContent = k;
      b.onclick = function () {
        b.disabled = true;
        window.cardano[k].enable().then(function (a) {
          api = a; return api.getNetworkId();
        }).then(function (id) {
          var isMain = id === 1;
          document.getElementById('dm-wallet-state').textContent =
            'Connected to ' + k + ' - ' + (isMain ? 'MAINNET' : 'testnet') + '.';
          if (isMain && NET === 'preprod') {
            say('That wallet is on mainnet. Switch it to Testnet > Preprod and reload.');
            b.disabled = false; api = null; return;
          }
          say('Wallet connected: ' + k);
          sync();
        }).catch(function (e) {
          b.disabled = false;
          say('The wallet would not connect: ' + (e && e.message ? e.message : e));
        });
      };
      box.appendChild(b);
    });
  }

  if (btn('dm-request')) btn('dm-request').onclick = function () {
    say('--- asking for this Fighter to be reviewed');
    post('ajax/mint-request.php', { fighter_id: picked, network: NET })
      .then(function (d) {
        say(d.ok ? 'Asked. You will be told in Discord when it has been looked at.'
                 : 'No: ' + (d.error || 'could not ask'));
      });
  };

  btn('dm-prepare').onclick = function () {
    say('--- drawing it at full size and storing the picture');
    post('ajax/mint-prepare.php', { fighter_id: picked, network: NET })
      .then(function (d) {
        say(d.ok ? 'Artwork stored.' : 'No: ' + (d.error || 'could not prepare'),
            d.ok ? { image: d.image_cid, asset: d.asset_name } : undefined);
      });
  };

  btn('dm-build').onclick = function () {
    if (!api) return say('Connect a wallet first.');
    say('--- building the transaction');
    Promise.all([api.getUtxos(), api.getChangeAddress()]).then(function (res) {
      return post('ajax/mint-build.php', {
        fighter_id: picked, network: NET, change_address: res[1], utxos: res[0] || [] });
    }).then(function (d) {
      if (!d.ok) { say('No: ' + (d.error || 'could not build')); return; }
      tx = d.transaction;
      if (!d.price_usd) { say('Ready to sign.', { network_fee: d.fee_ada + ' ADA' }); return; }
      say('Ready to sign.', { cost: '$' + d.price_usd + ' (' + d.price_ada + ' ADA)',
                              network_fee: d.fee_ada + ' ADA' });
      /*
       * SAY WHY IT IS CHEAPER, ITEM BY ITEM. A discount nobody can see the
       * reasoning for reads as an arbitrary number -- and "5% for your first
       * Diamond Skull, 1% for each after" is the part that makes somebody
       * want a third.
       */
      if (d.discount && d.discount.percent > 0) {
        var lines = (d.discount.parts || []).map(function (p) {
          return '  ' + p.label + ': ' + p.percent + '%';
        });
        if (d.discount.capped) lines.push('  (capped at ' + d.discount.cap + '%)');
        say('You saved ' + d.discount.percent + '% as a holder:\n' + lines.join('\n'));
      }
    }).catch(function (e) { say('Wallet problem: ' + (e && e.message ? e.message : e)); });
  };

  btn('dm-submit').onclick = function () {
    if (!api || !tx) return say('Build it first.');
    say('--- your wallet will ask you to sign');
    api.signTx(tx, true).then(function (witness) {
      say('Signed. Sending it to the chain.');
      return post('ajax/mint-submit.php', { fighter_id: picked, network: NET, witness: witness });
    }).then(function (d) {
      say(d.ok ? 'SENT. Transaction ' + d.tx_hash : 'No: ' + (d.error || 'could not submit'));
      if (!d.ok) return;
      tx = null;
      /* "Sent", not "minted" -- and then watch for the block that makes the
         second word true. */
      mintPending(String(d.tx_hash || ''));
      watchForBlock(String(d.tx_hash || ''));
    }).catch(function (e) { say('Wallet problem: ' + (e && e.message ? e.message : e)); });
  };

  /*
   * THE OVERLAY IS BUILT ONCE AND REUSED, and it is created from script
   * rather than sitting in the page because it is meaningless until a
   * transaction exists -- a dialog in the markup is a dialog that shows up in
   * a screen reader's list of regions on a page where nothing has happened.
   */
  var doneEl = null;
  function doneOverlay() {
    if (doneEl) return doneEl;
    doneEl = document.createElement('div');
    doneEl.id = 'dm-done';
    doneEl.setAttribute('role', 'dialog');
    doneEl.setAttribute('aria-modal', 'true');
    doneEl.setAttribute('aria-labelledby', 'dm-done-h');
    doneEl.innerHTML =
        '<canvas id="dm-spark"></canvas>'
      + '<div class="box">'
      +   '<div class="art"><div class="ring"></div><div class="sweep"></div></div>'
      +   '<h3 id="dm-done-h"></h3>'
      +   '<p class="sub"></p>'
      +   '<p class="idt"></p>'
      +   '<div class="acts">'
      +     '<a class="scan" href="#" target="_blank" rel="noopener">View on Cardanoscan</a>'
      +     '<button type="button" class="shut">Close</button>'
      +   '</div>'
      + '</div>';
    document.body.appendChild(doneEl);
    doneEl.querySelector('.shut').onclick = function () { doneEl.classList.remove('on'); };
    /* Escape closes it. It is celebratory, not a confirmation step -- nothing
       is pending behind it and trapping somebody in it would be rude. */
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') doneEl.classList.remove('on');
    });
    return doneEl;
  }

  /*
   * THE ART COMES FROM THE CARD THEY PICKED. Cloned, so the overlay shows the
   * exact Fighter at the exact layer order the page already drew -- no second
   * render, no gateway, nothing that can be slow at the one moment that must
   * not be.
   */
  function showArt(el) {
    var src = document.querySelector('.dm-f.sel .dm-art');
    var art = el.querySelector('.art');
    art.querySelectorAll('img').forEach(function (i) { i.remove(); });
    if (!src) return;
    src.querySelectorAll('img').forEach(function (i) {
      var c = i.cloneNode(true);
      c.removeAttribute('loading');   /* it is on screen; do not defer it */
      art.appendChild(c);
    });
  }

  /* Waiting on a block. Honest about which of the two facts is true. */
  function mintPending(hash) {
    var el = doneOverlay();
    el.classList.remove('landed');
    showArt(el);
    el.querySelector('h3').textContent = 'Sent to the chain';
    el.querySelector('.sub').textContent =
      'Your wallet signed it and a node accepted it. It is not in a block yet - '
      + 'that usually takes under a minute. Leave this open.';
    el.querySelector('.idt').innerHTML = 'TX <b>' + esc(hash.slice(0, 20)) + '...</b>';
    var scan = el.querySelector('.scan');
    scan.href = SCAN + hash;
    el.classList.add('on');
  }

  /* And the moment it is real. */
  function mintLanded(d) {
    var el = doneOverlay();
    showArt(el);
    var nm = (document.querySelector('.dm-f.sel .nm') || {}).textContent || 'Your Fighter';
    el.querySelector('h3').textContent = 'It is on the blockchain';
    el.querySelector('.sub').textContent =
      nm + ' is minted. The token is in your wallet and it is yours - not held by '
      + 'Skulliance, and not something the platform can take back.'
      + (TESTNET ? ' This is the test network, so it cost nothing and is worth nothing.' : '');
    el.querySelector('.idt').innerHTML =
        (d.asset_name ? 'ASSET <b>' + esc(d.asset_name) + '</b><br>' : '')
      + 'TX <b>' + esc(String(d.tx_hash || '').slice(0, 20)) + '...</b>';
    el.querySelector('.scan').href = SCAN + (d.tx_hash || '');
    el.classList.add('on', 'landed');
    sparks(el);
    realArt(el, d.image_cid);
  }

  /*
   * THEN SWAP IN THE ACTUAL MINTED PICTURE.
   *
   * The clone is the 250px web art: the right Fighter, drawn from a different
   * set of files. The token points at a 2500px render whose torso plates are
   * stamped into the masters, so the two are not pixel-for-pixel the same
   * image -- and this screen is the one saying "this is what you own".
   *
   * So: the clone appears instantly and the real one replaces it WHEN AND IF
   * it arrives. No spinner, no layout shift, no grey box. A gateway having a
   * slow night costs the player nothing, because what is already on screen is
   * the same Fighter.
   */
  function realArt(el, cid) {
    if (!cid) return;
    var img = new Image();
    img.onload = function () {
      var art = el.querySelector('.art');
      if (!art || !el.classList.contains('on')) return;
      art.querySelectorAll('img').forEach(function (i) { i.remove(); });
      img.style.cssText = 'position:absolute;inset:0;width:100%;height:100%';
      art.appendChild(img);
    };
    img.src = GATEWAY + encodeURIComponent(cid);
  }

  function esc(t) {
    return String(t).replace(/[&<>"]/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
    });
  }

  /*
   * SPARKS. Thrown from behind the art, falling with a little gravity, over
   * in a second and a half. Deliberately short: a celebration that outstays
   * its welcome is one people start clicking through.
   */
  function sparks(el) {
    if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    var cv = el.querySelector('#dm-spark'), ctx = cv.getContext && cv.getContext('2d');
    if (!ctx) return;
    var dpr = Math.min(window.devicePixelRatio || 1, 2);
    cv.width = cv.clientWidth * dpr; cv.height = cv.clientHeight * dpr;
    ctx.scale(dpr, dpr);
    var w = cv.clientWidth, h = cv.clientHeight, parts = [], i;
    var box = el.querySelector('.art').getBoundingClientRect();
    var ox = box.left + box.width / 2, oy = box.top + box.height / 2;
    for (i = 0; i < 70; i++) {
      var a = Math.random() * Math.PI * 2, sp = 2.4 + Math.random() * 5.6;
      parts.push({ x: ox, y: oy, vx: Math.cos(a) * sp, vy: Math.sin(a) * sp - 1.6,
                   life: 1, r: 1 + Math.random() * 2.2,
                   c: Math.random() < 0.22 ? '255,255,255' : '0,200,160' });
    }
    /*
     * t0 STARTS NULL, NOT 0, and the loop is entered through
     * requestAnimationFrame rather than by calling frame(0).
     *
     * The first version did both the other way: frame(0) ran with ts = 0, so
     * `if (!t0) t0 = ts` left t0 at 0 -- still falsy -- and the NEXT frame
     * arrived with a real document timestamp in the hundreds of thousands.
     * ts - t0 blew past the 2600ms budget on frame two and the whole
     * celebration was a single frame that vanished.
     */
    var t0 = null;
    requestAnimationFrame(function frame(ts) {
      if (t0 === null) t0 = ts;
      ctx.clearRect(0, 0, w, h);
      var alive = 0;
      for (i = 0; i < parts.length; i++) {
        var p = parts[i];
        if (p.life <= 0) continue;
        alive++;
        p.x += p.vx; p.y += p.vy; p.vy += 0.16; p.vx *= 0.99; p.life -= 0.016;
        ctx.fillStyle = 'rgba(' + p.c + ',' + Math.max(p.life, 0).toFixed(3) + ')';
        ctx.beginPath(); ctx.arc(p.x, p.y, p.r, 0, Math.PI * 2); ctx.fill();
      }
      if (alive && ts - t0 < 2600) requestAnimationFrame(frame);
      else ctx.clearRect(0, 0, w, h);
    });
  }

  /*
   * WATCHING FOR THE BLOCK. Every five seconds for three minutes, then it
   * stops and says so rather than spinning forever -- a ring that never
   * resolves is worse than a sentence admitting we lost track of it. The row
   * is still 'submitted' either way and the hourly sweep will catch it, which
   * is what the message says.
   */
  function watchForBlock(hash) {
    var tries = 0;
    (function tick() {
      post('ajax/mint-status.php', { fighter_id: picked, network: NET })
        .then(function (d) {
          if (d.state === 'confirmed') {
            say('CONFIRMED - it is in a block.');
            if (!d.tx_hash) d.tx_hash = hash;
            mintLanded(d);
            return;
          }
          if (++tries >= 36) {
            say('Still not in a block after three minutes. The transaction was accepted, '
              + 'so it is almost certainly fine - this page just stopped watching.');
            var el = doneOverlay();
            el.querySelector('.sub').textContent =
              'Still waiting after three minutes. The transaction was accepted, so it is '
              + 'almost certainly on its way; check Cardanoscan, or come back to this page.';
            return;
          }
          setTimeout(tick, 5000);
        })
        .catch(function () { if (++tries < 36) setTimeout(tick, 5000); });
    })();
  }

  btn('dm-status').onclick = function () {
    post('ajax/mint-status.php', { fighter_id: picked, network: NET })
      .then(function (d) { say('Where it has got to:', d); });
  };
}());
</script>
</html>
