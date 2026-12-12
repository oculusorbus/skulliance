# Robinhood Chain — the migration, run by hand

Design and reasoning: `multichain.md`. This is the whole database change for
adding Robinhood Chain as chain 5, and it is one `INSERT` plus one row per
collection, because the XRPL and Polygon work already did the structural
part.

**Nothing here is destructive and nothing has a down-time window.** Run it
mid-day if you like.

---

## 1. The chain row

```sql
INSERT INTO blockchains (id, slug, name, api_base, explorer_nft, ipfs_gateway, active)
VALUES (5, 'robinhood', 'Robinhood Chain',
        'https://rpc.mainnet.chain.robinhood.com',
        'https://robinhoodchain.blockscout.com/token/%s',
        'https://ipfs.io/ipfs/',
        1);
```

> **`explorer_nft` here is the COLLECTION page, not one token's.** Blockscout
> addresses a single NFT as `/token/<contract>/instance/<tokenId>` -- two
> parts, and `nfts.asset_id` on an EVM chain is `contract:tokenId`, so a
> one-`%s` template cannot express it: substituting the whole id produced
> `/token/0xabc%3A12`, a dead page. `nftExplorerUrl()` now BUILDS the EVM
> item URL for both chain 4 and chain 5 and no longer defers to this column
> for either. The row is left as it is because the template is still right
> for the collection, which is what `collectionMarketUrl()` falls back to
> when a collection has no OpenSea slug.

> Columns taken from `multichain-schema.md`, the migration that was actually
> run — not from `multichain.md` §3a, whose sketch carries an `address_re`
> that was never created. `getChainSetting()` whitelists exactly `api_base`,
> `explorer_nft` and `ipfs_gateway`.

`api_base` is the **public RPC**. Robinhood documents it for wallet
connectivity and getting started rather than production traffic. That is
fine for what this does — 6,000 tokens is 24 Multicall3 calls once a night,
and the cost is set by collection size, not by how many holders have linked
a wallet — but it is the single point of failure on this chain. The fix when
it becomes one is a provider URL in this one column, not a deploy.

## 2. The collection

One row per contract, with the **contract address as `policy`**, exactly as
Polygon does it.

```sql
INSERT INTO collections (blockchain_id, project_id, name, policy, rate, marketplace_slug)
VALUES (5, <project_id>, 'PERPs',
        '0x09d540a877a1bd07e4808e54e9de33e634cd5119', <rate>, 'perpsquad');
```

**Or use the admin page**, which could not do this until the mint day itself:
`admin-collections.php` carried its own `array(1 => 'Cardano', 2 => 'XRPL', 3
=> 'Solana')` and refused every other chain as "Unknown chain", so no EVM
collection had ever been registered through it. It reads `blockchains` now
(`adm_chains()` / `adm_evm_chains()` in admin-lib.php) and validates an EVM
contract as `0x` plus 40 hex, **stored lowercase** -- the duplicate check on
`policy` is a string comparison, so two spellings of one contract would both
be accepted and each row would claim the same NFTs.

`marketplace_slug` is the OpenSea slug. It is worth setting on this chain:
`collectionMarketUrl()` reaches OpenSea by slug for chain 5 and falls back to
the Blockscout token page when there is none.

### The official mint, read from the chain on the day it sold out

| check | result |
|---|---|
| contract | `0x09d540a877a1bd07e4808e54e9de33e634cd5119` |
| `eth_chainId` | `0x1237` = 4663 |
| `supportsInterface(0x80ac58cd)` | 1 -- ERC-721 |
| `supportsInterface(0xd9b67a26)` | 0 -- not ERC-1155 |
| `name()` / `symbol()` | `PERPs` / `PERPS` |
| `totalSupply()` | 6000 |
| token ids | 1..6000 inclusive (`ownerOf(0)` and `ownerOf(6001)` both revert) |
| `poly_owner_map()`, unmodified | 6000/6000 tokens, 2967 unique owners, 6.4s, 0 failed chunks |
| OpenSea's own count | 2968 owners |

**1-indexed, which is what `poly_owner_map()` assumes** -- it walks `1` to
`totalSupply()`, so a 0-indexed collection would silently miss token 0 and
ask for one that does not exist. Checked rather than assumed.

The one-owner difference against OpenSea is index lag between two snapshots
of a collection with 6,858 sales, not a reading fault; the test mint matched
exactly at 189 when nothing was trading.

## 3. What was verified before any of this was written

Against the live chain and the real **PERPs test mint**, not from
documentation:

| check | result |
|---|---|
| `eth_chainId` | `0x1237` = 4663 |
| Multicall3 at `0xcA11…CA11` | deployed, 3808 bytes |
| `supportsInterface(0x80ac58cd)` | 1 — ERC-721 |
| `supportsInterface(0xd9b67a26)` | 0 — not ERC-1155 |
| `totalSupply()` | 200 |
| `poly_owner_map()`, unmodified | 200/200 tokens, 189 unique owners, 439ms, 0 failed chunks |

189 is the number OpenSea reports for that collection. That is what makes it
a check rather than a well-formed guess.

The test mint contract is `0xe1045a0f3391f4cc91e9ef341d09b600e3ecb78c`. It is
**not** registered anywhere in this repo — it is a 200-token test collection,
and the row above is for the real mint.

## 4. Proving it on the day, before the pass runs

```
php verify.php verify=robinhood probe=1
```

Reads the chain and every registered collection and writes **nothing**. It
prints supply, tokens mapped and unique owners per collection, and says so
plainly when nobody owns any of it — which for a live collection means the
`policy` is not the contract.

Then the real pass, or just wait for the nightly:

```
php verify.php verify=robinhood
```

## 5. One thing that is deliberately not per-chain

**An EVM address is an EVM address.** A wallet linked for Polygon is the same
keypair that holds PERPs, so the Robinhood pass reads wallets from every EVM
chain (`getAllAddresses()` takes a list) and stamps the rows it writes with
chain 5. Nobody reconnects a wallet they have already connected, and
`ajax/polygon-link.php` verifies both chains at connect time.

The rows stay separate even though the wallets do not: `removeUsers($conn,
ROBINHOOD_CHAIN_ID)` clears only chain 5, which is the hazard `multichain.md`
§5a exists for.
