# Minting a Fighter

**Minting turns your Fighter into a real asset on Cardano, held in your own
wallet — yours to keep, to trade, or to sell.**

A Fighter you assemble is a record on this platform: numbered, named, playable
in the [[games-dhc-arena]] and against [[games-dhc-bosses]]. That record is
a record on this platform. Minting also makes it a token on the Cardano
blockchain — one you hold in your own wallet, can trade or sell, and that
travels with you wherever you take it.

Minting is **optional**. Everything a Fighter does on the platform, it does
whether or not it has ever been minted.

> **Right now this runs on the test network.** Preprod tokens cost nothing,
> are worth nothing, and sit under a different policy from the real
> collection. We are running it in public on purpose: fifty people with
> different wallets find in an afternoon what one person clicking through
> finds in a month.

---

## How to mint one

Open **Mint** from the menu, or press the ⛓ button on any Fighter of yours in
the [[platform-gallery]]. That link carries the Fighter with it, so the mint
page opens with the right one already chosen.

The page shows you **one step at a time** and says what each will and will not
do. Everything before the signature is reversible and costs nothing.

1. **Pick the Fighter.** It has to be named — every Fighter in this collection
   is called something its builder chose, and the name goes into the token.
   The list starts filtered to the ones that can actually be minted today.
2. **Ask to mint it.** A human looks at it first. See below. Nothing is built
   or charged by asking, and you can change your mind afterwards.
3. **Connect your wallet.** This lets the page read what your wallet holds. It
   cannot move anything, and it cannot spend without you signing.
4. **Prepare the artwork.** The full-resolution picture is rendered and pinned
   to IPFS, so the token points at something that outlives us.
5. **Build.** The transaction is written against what is in your wallet right
   now, and you are shown the exact cost in both dollars and ADA.
6. **Sign.** Your wallet asks. This is the step that goes on chain.
7. **Wait for the block.** The page watches and tells you when it has *landed*
   rather than when it was *sent* — those are two different facts. Then it
   shows you the Fighter, the transaction, and a button to post it on X.

---

## Every Fighter gets a quick look first

This is not a test you can fail. A Fighter is composited from nine independent
layers, and pieces can collide in ways no rule catches — a weapon drawn over
an arm, headgear sitting wrong on a head — but only at full resolution, which
is not the size you built it at. So each one is looked at before it mints.

**Nearly everything goes straight through.** The check is about the collection
staying visually coherent, not about whether your Fighter deserves to exist.

If one is held back you are told exactly what collides and what is being done
about it — usually reordering those two layers at our end, after which you can
mint it. A hold is almost always our bug, not your build.

Approval is announced in the Discord **⛓ mints** channel, and so is every
mint that lands. Refusals are not announced; that is between you and whoever
reviewed it.

---

## Names are unique

No two Fighters on the platform may share a name. The assembler checks while
you type, and the mint checks again — because the name is written into the
token and permanent once it is there.

---

## What it costs, and who gets it

The price is set in **US dollars** and converted to ADA at the moment you
build, using a live rate from two independent sources that must agree. The
figure you are shown is the figure written into the transaction you sign.

The money is split, on chain, in the same transaction:

- Most of it goes **straight to the artist**, [Maxingo](https://x.com/MMAXI404),
  who draws every trait. No invoicing, no waiting on us.
- The rest goes to the **Skulliance treasury**, which is what pays for
  building and running all of this.

There is also the Cardano network fee itself, a fraction of an ADA, which goes
to the network and not to us.

### Holder discounts

Discounts come out of the **treasury's share only** — the artist's cut is a
guarantee, not an estimate, so no discount can ever reduce it.

| | |
|---|---|
| Member | 5% |
| Elite | 10% |
| Inner Circle | 15% |
| Each Diamond Skull | 5% |
| Holding the original DHC2 collection | 5% |

They stack, and they are **capped at 25%** — which is exactly the treasury's
share, so the most discounted mint on the platform still pays the artist in
full and simply gives the treasury nothing. Inner Circle plus two Diamond
Skulls reaches the cap exactly, and five skulls reach it with no tier at all. See [[diamond-skulls]] and [[staking-membership]].

---

## What the token actually is

A **CIP-68** NFT, which is the Cardano standard for a token whose details can
be updated later. It is really two tokens: a *reference* token that holds the
Fighter's details, and the *user* token that sits in your wallet. You hold the
second one.

This is why Fighters can be minted at all. A Fighter can be re-rendered if the
art is improved or a trait is renamed, and the token follows — without that,
minting would freeze every Fighter at whatever the art looked like the day it
was minted.

The details written into the token are only what is necessary: its name, its
number, the artwork, and its traits. Nothing else.

---

## After it is minted

- **The Fighter is locked.** It cannot be rebuilt, renamed or disassembled,
  because the chain says what it is and the two must not disagree.
- **It keeps playing.** Arena, bosses, rarity — all unchanged.
- **Its number is retired.** No future Fighter takes that serial.
- **Selling it transfers it.** The platform follows the token: whoever holds
  it is who the Fighter belongs to here.
