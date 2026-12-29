# Digital Hell Citizens 2: Skulliance Fighters — mint design

The platform lets a player assemble a Fighter from traits they own. This puts
that Fighter on chain. It is the first time anything built *on* the platform
becomes an asset, and it is a **new policy** — it must never be conflated with
the existing 226-piece DHC2 collection (`DHCF_POLICY`), which the platform only
ever reads, for rarity and buildability.

Nothing has minted. Everything below is reversible until the first token exists.

---

## 1. The shape, and why

### CIP-68, not CIP-25

A Fighter is not a static picture. Traits come off and go on, and the owner
expects the token to keep up. CIP-25 metadata is written into the minting
transaction and is effectively frozen, so a changed Fighter would need a burn
and a re-mint: a new asset, broken provenance, and a rarity table that no longer
describes the collection.

CIP-68 splits one NFT into two tokens that share a name:

| label | token | lives at | holds |
|---|---|---|---|
| `(100)` | reference | an address **we** control | the metadata, as a datum |
| `(222)` | user | the player's wallet | the NFT itself |

Updating is then an ordinary transaction that spends the reference token and
sends it back with new metadata. The asset the player holds never changes
identity, never moves, and does not need their involvement to stay accurate.

### A native script, not a validator

```
{ "type": "all", "scripts": [ { "type": "sig", "keyHash": "<ours>" } ] }
```

One signature. No Plutus. The collection stays portable: anyone with the policy
key can mint or update from any tooling, forever, with no contract to maintain
and no dependency on the service that happens to build our transactions today.

**There is no time lock, deliberately.** A time lock would close the policy and
prove the supply, but players mint on demand — the policy *must* stay open. The
supply story belongs to the database and to what we say publicly, not to the
script. Pretending otherwise would mean choosing between a closed policy and the
product.

### Anvil is a transaction builder and nothing else

Anvil assembles the CBOR; we sign it with a key that never leaves the server and
hand it back to be submitted. **The policy key is ours, the reference address is
ours, and the resulting tokens are ordinary native-script NFTs.** Anvil could be
replaced tomorrow and the collection would not notice. That was the test applied
when choosing between their two mint products:

- **ManageMint** — Anvil holds the policy and the metadata, you pre-load
  collections in their dashboard. Rejected: the collection would be theirs in
  every way that matters, and the metadata is generated per-Fighter from our DB,
  which that model has no room for.
- **Self-served** — we supply the policy script and the metadata per asset.
  Chosen.

---

## 2. The tether

*Decided 2026-12-10, recorded here so it is not re-litigated.*

Holding the NFT **is** owning the Fighter in game.

- Only the current holder can re-snapshot it.
- Trait changes to a **minted** Fighter cannot be saved unless the on-chain
  update is paid for in the same action. DB-only Fighters are unaffected. This
  is what keeps the NFT matching the Fighter a buyer actually receives.
- **Transfer rule.** The Fighter stays with its last confirmed owner — listed,
  lost or stolen, it stays playable — and migrates only when the NFT is
  *positively detected* in another registered player's wallet.
- This must **not** reuse verify's zero-on-absence path. `db.php` sets
  `nfts.user_id = 0` when an asset is not seen in a sweep, which would strip a
  Fighter from someone whose wallet simply did not answer that day.
- Updating requires holding the `(222)` token, so a listed or lost NFT cannot be
  re-snapshotted — the Fighter is effectively frozen while listed, which is the
  correct behaviour for a buyer.

**Still open:** what travels with a Fighter on transfer — crews, rest timers,
match history.

---

## 3. The pieces

| file | what it owns |
|---|---|
| `lib/anvil-lib.php` | the Anvil API |
| `lib/cardano-lib.php` | CBOR, the body hash, the policy witness, CIP-67 labels |
| `lib/dhcmint-lib.php` | asset names, CIP-68 metadata, the full-resolution render, the state machine |
| `lib/ipfs-lib.php` | pinning, provider-agnostic |
| `admin-mint.php` | whether it is ready, and what a mint will say |
| `ajax/mint-*.php` | the player's three steps |
| `admin-mint-rehearsal.php` | doing it once by hand, on preprod only |
| `dhcmint-harness.php` | the checks that need no key and no network |

### The player's three steps

```
prepare   render 2500px -> pin -> verify the pin -> build metadata    state: pinned
build     wallet's UTxOs + change address -> Anvil -> unsigned CBOR   state: built
submit    wallet's witness + ours -> submitted                        state: submitted
status    poll the chain                                              state: confirmed
```

Only the last one is irreversible. Prepare costs an upload and can be repeated
for free — a Fighter already pinned returns the CID it has rather than pinning
twice. Build costs nothing and is expected to be repeated, because UTxOs go
stale and people close tabs.

Three rules the endpoints enforce, and the harness asserts:

- **`mint-submit` takes a witness, never a transaction.** The CBOR it signs
  comes from our own row. A client that could supply both could get the policy
  key to sign anything it liked, which is the entire collection.
- **The destination is the wallet's own change address**, not a field the caller
  chooses, so a tampered request cannot redirect someone else's mint.
- **`submitted` is written before the network call**, because a timeout is not a
  failure and a retry could mint twice.

Plus a **kill switch per network, closed by default** — `dhc_mint_settings`
must contain `open_<network> = yes` before anything mints. Readiness says the
machinery works; the switch says we meant it. The day mainnet finally has a key
is not automatically the day the public may start minting, and the gap between
those two is exactly where an accident lives.

### The Anvil API is tRPC, not REST

This is documented nowhere public — the published docs cover only the JavaScript
SDK. The wire format was read out of `@ada-anvil/sdk-server` on npm:

```
base      https://prod.api.ada-anvil.app     ONE host for every network
auth      x-api-key: <key>
query     GET  /<router>.<procedure>?input=<url-encoded json>
mutation  POST /<router>.<procedure>   body = <json>
success   {"result":{"data": ... }}
failure   {"error":{"message": ... }}
```

**There is no separate testnet host.** The network is a *field*, and a missing
one does not fail — it picks a default, and the default is not preprod. Every
function in `anvil-lib.php` therefore takes an explicit network and
`anvil_network_guard()` refuses anything that is not `preprod` or `mainnet`.
The harness asserts that `testnet`, `preview`, `prod`, `MAINNET` and `""` are
all rejected.

The procedures used: `policy.generate`, `transaction.build`, `wallet.submit`
(a **query**, despite submitting), `transaction.getTxStatus`.

### Signing

A native-script mint is only valid if the policy key witnesses it, so this
cannot be delegated without giving away the collection.

> The memory note saying this server has no `ext/sodium` is **out of date** —
> it was enabled in the PHP Selector on 2026-10-31, and `lib/sodium_compat` is
> vendored behind it for the day a PHP version change resets the extension list.
> `discord-interactions-doctor.php` already depends on that arrangement.

So Ed25519 and BLAKE2b are both available and nothing is hand-rolled.
`cardano-lib.php` does three things and must not grow a fourth: find the
transaction body inside the CBOR, hash it, sign the hash.

**The trap worth knowing:** what gets signed is BLAKE2b-256 of the transaction
*body's own bytes*, exactly as they appear — not the whole transaction, not a
re-encoding. Sign the wrong thing and the node says "invalid witness", which
sounds like a key problem and is not. The harness verifies the signature against
the body hash *and* asserts it does **not** verify against the whole-transaction
hash, because that is the mistake it exists to catch.

### The picture

The mint renders from the **2500px masters**, not the 1000px web art.
`dhcf_render_fighter()` caps at 1000 on purpose — that is the size of the art it
draws from, and it is right for the platform and wrong for a mint.

`dhcmint_render()` walks the **same** `dhcf_layers()` list, so armless torsos,
single-sided arms and two-part companions all behave exactly as the player saw
them, and resolves each layer to its full-resolution original instead. Reusing
that function rather than reimplementing the order is the whole point: the
minted picture must be the picture that was built.

Two things learned the hard way while writing it:

- **42 of the 45 backgrounds are JPEG** at full resolution. Sensible for opaque
  art, and a PNG-only loader silently returned false for all of them.
- **Heads and torsos share filenames** (`C73.png`, `Mk200.png`,
  `Golden_Cyborg.png` and five more). Resolving a source by filename alone picks
  the wrong one for eight torsos. Search order is category-first — the same
  defence `dhc/armless-stamp.php` already needed.

If any layer has no full-resolution master, the render **fails** and names it. A
mint image that quietly fell back to 1000px art would be the sort of mistake
nobody notices until it is immutable.

### Pinning

**Decided: Pinata's free tier, track the file count, move when it fills.**

Pinata because there is already an account, and because the platform's own image
cache already falls back to Pinata's gateway when `ipfs.io` and `dweb.link`
rate-limit this server — so it is the one provider already known to work here
for retrieval as well as storage.

Space is never the constraint — a 5 GB tier holds thousands of Fighters. The
limit that actually arrives is the **500 pinned-file cap** on Pinata's and
Filebase's free plans.

Running out is not an emergency, and that is the whole reason this is a safe
place to start: `ipfs://<CID>` is the file's **fingerprint, not an address at a
company**. Moving to another provider changes nothing in any token already
minted — old files keep their addresses, new files go elsewhere, everything
resolves the same. No migration, no metadata update, invisible to holders.
`admin-mint.php` shows the headroom and warns at four fifths, which on a 500 cap
is a hundred files of notice.

Counted as **distinct CIDs, not mints**: two Fighters with identical traits
produce the same file and cost one, and a Fighter reverting to an earlier look
reuses the file it already had. Content addressing paying rent back.

The known weakness of chaining free tiers for capacity is that each file ends up
in exactly one place, so a provider dropping its free plan would take those files
with it. That is what `dhc/mint/images/` is for: every pinned file kept by CID,
so a provider disappearing costs an **upload**, not the artwork. The vault is the
insurance; the provider is the convenience.

`ipfs-lib.php` is a seam rather than a provider, so switching is a credentials
file rather than a rewrite.

#### If every pinning service vanished

The pictures are still recoverable, and more cheaply than a re-mint. The render
is **byte-deterministic** — the same trait slugs produce the same PNG and
therefore the same CID, verified across repeated runs and stable regardless of
the order the traits arrive in. So the recovery is: re-render, get the identical
CID back, re-pin it anywhere, and **every token that already exists resolves
again** with no transaction, no fee and no involvement from holders.

`cip68Updates` is the fallback for when the bytes genuinely cannot be
reproduced — a future PHP with a different zlib, or revised artwork — and
because we hold the reference tokens, that is a batch job rather than a
negotiation with owners.

That recovery depends on the **slugs** surviving, and they nearly did not.
`dhc_fighters.traits` is the live build and changes the moment a player re-kits;
the metadata stores trait *names*, which the trait audit is actively rewriting.
So `dhc_mints.traits` freezes the exact slugs at mint time and never updates
them. Without it, a re-kitted Fighter's earlier snapshot would exist on chain
with nothing left that could rebuild it.

#### Arweave, and what it would and would not buy

Considered and **not done yet**. The attraction is that an 800px WebP of a
Fighter measures **90 KB**, under ArDrive Turbo's free-upload threshold — so the
`image` field, the one thing a token's identity depends on, could be permanent
at no cost.

Two assumptions sit underneath that, and they are not the same assumption:

- **"Free under 100 KB" is ArDrive the company**, subsidising small uploads. Same
  class of risk as any free tier. If it ends, it costs a cent or two per image —
  which fits inside a mint fee many times over.
- **Permanence is Arweave's endowment economics** — a token-economic mechanism,
  which is more than IPFS has (IPFS has no permanence model at all, only someone
  still choosing to host), but not a physical guarantee.

So the honest framing is not "Arweave is permanent" but **several independent
copies, none of them load-bearing alone**, with the metadata free to carry more
than one locator because the bytes are content-addressed either way.

The figures above come from research in an earlier session and move with the AR
token. **Re-check the threshold and the per-GiB rate before committing**, along
with whether the wallets and marketplaces that matter resolve `ar://` at all.

What actually matters is **keeping the bytes**, not keeping the account. The
metadata says `ipfs://<cid>` and that string is immutable once minted; if the
provider disappears, the CID is still correct and anyone holding the bytes can
serve it. So every pinned file is also written to `dhc/mint/images/` named by
CID. That directory is the insurance; the provider is the convenience.

Every pin is **read back through a public gateway** before the CID is accepted.
A provider that accepts an upload and stores nothing produces a token pointing
at a void, and we would find out when a buyer did.

### State

`dhc_mints`, one row per Fighter **per network**:

```
draft -> pinned -> built -> submitted -> confirmed
                                     \-> failed
```

`UNIQUE (fighter_id, network)` is what stops a double mint — two presses race to
insert and the second loses, rather than both reaching Anvil. Preprod and
mainnet are separate rows on purpose, so a Fighter can be rehearsed and then
minted for real.

---

## 4. What is left before testnet

1. **An IPFS provider.** Pick one, put the credential in
   `credentials/ipfs_credentials.php`, set `$ipfs_provider`. The mint refuses to
   build metadata without a real CID, so this blocks everything.
2. **A preprod reference address.** Any address whose key you hold. Goes in
   `credentials/dhcmint_credentials.php`. A preprod policy seed is already
   generated there — it is throwaway.
3. **Upload the credentials files to the server.** `credentials/` is gitignored,
   so pushing does not deploy them.
4. **Upload the 2500px masters.** `dhc/` is gitignored, so they have never been
   on the server — 211MB across `_originals`, the three delivery folders and
   `mint/torso-noarms`. Without them the mint cannot produce a picture at all.
   This is a readiness row on `admin-mint.php`.
5. **Open the switch**: `INSERT INTO dhc_mint_settings (k,v) VALUES
   ('open_preprod','yes') ON DUPLICATE KEY UPDATE v='yes';`
6. Then `admin-mint.php` goes green for preprod and
   **`admin-mint-rehearsal.php`** walks one Fighter through all three steps with
   a real wallet. That page is hard-coded to preprod — not a dropdown, not a
   parameter — because a rehearsal page that could be pointed at mainnet is one
   that will be.

**Mainnet is deliberately not configured.** The seed is empty because generating
it is a one-way decision: the moment a token exists under it, that policy id is
the collection's identity for good. It should be made on purpose, backed up off
this server, and not inherited from a scaffold.

## 5. Open questions

- **Supply and pricing.** On-demand minting means the policy never closes;
  what we promise publicly about supply is a separate commitment.
- **CIP-27 royalty.** Anvil supports it (`customMeta.777`, address chunked at 64
  characters). Maxi's rate is not set.
- **What travels with a Fighter** on transfer — crews, rest timers, history.
- **Burning.** A `-1` quantity burn is supported. Whether a player may burn a
  Fighter back into its traits is a product question, not a technical one.
