# Platform

Beyond staking and games, Skulliance gives you a full set of tools to manage your NFTs, wallets, and stats:

* **[[platform-dashboard]]** - your staked NFT portfolio.
* **[[platform-gallery]]** - discover NFTs and on-platform activity.
* **[[platform-collections]]** - the registry of supported NFT collections.
* **[[platform-leaderboards]]** - competitive rankings across every game mode.
* **[[platform-analytics]]** - personal stats and trends.
* **[[platform-profile]]** - your public achievement profile.
* **[[platform-wallets]]** - connect and manage multiple wallets.
* **[[platform-transactions]]** - your complete points ledger.

These tools are available across the staking platform's navigation and tie together everything you do - staking, missions, realms, games, and the marketplace.

## Launchpad

Logging in lands you on the **Launchpad** - the whole platform on one screen, grouped into Play, Collect and Progress, with a one-click tile for every game, marketplace and tool. It exists so you never have to guess which menu something is under.

New accounts also get a short **Start Here** list (connect a wallet, claim your daily reward, play a game). It disappears on its own once those are done - it is onboarding, not a permanent checklist.

**A new account sees a short Launchpad**: a single row of the things worth doing first, in order - Missions, Realms, DHC Fighters, and a few games that need nothing set up. **Show everything** opens the full grid whenever you want it and remembers that you did. Once your account is set up the short version stops appearing, and if you have been here a while you will never have seen it at all.

**If you have not connected a wallet yet, the connect window opens by itself the first time you land here**, because a row in a checklist is easy to walk past and "how do I stake my NFTs" is the question new members actually ask. It says what connecting does, and **Not now** closes it and leaves you to look around. **It only ever appears once**, whether you connect, close it or ignore it - and never at all once a wallet is linked.

## News

**News** is the running list of what has changed on the platform and what it means for you, in plain words rather than developer shorthand. The newest item also appears on your Launchpad when you log in, so you see it without going looking.

Each update is a panel with a short summary, and **Read more** opens the full article behind it: what was wrong, how it came up, and what changed. **Newer** and **Older** at the foot of an article step straight to the next one, so the record reads end to end without going back to the list.

The list is **20 updates to a page**, newest first, with **Newer** and **Older** at the foot of it. The archive only grows, and a page that loaded every entry ever written would get slower every month - paging it means the page costs the same next year as it does today.

The page is public, so any item is something you can link to. It is published as a normal feed at `skulliance.io/staking/news.xml` if you would rather follow it in a reader.

## My NFTs

Note that **My NFTs** (the old `dashboard.php`) is a view of your staked NFTs, not a dashboard in the usual sense; the Launchpad is the page that role belongs to.

It opens as folders. The first screen is one tile per project you hold - a pile of up to five of your own pieces from inside it, how many you hold, and what they earn a night. Open a project and you get its collections the same way. Open a collection and you get the NFTs.

A level with only one thing in it is skipped, so you are never asked to click a folder to be shown one folder. Every screen is a link you can send or bookmark, and the trail above the title walks back out. If you would rather see the lot at once, "View all as one grid" sits beside the figures.

Clicking an NFT opens a panel about that one piece: its traits, what it earns a night, what it is doing right now, and its record in missions, raids and Gauntlets. Click the picture to see the art full size.

### Refreshing artwork

**Refresh artwork** sits at the bottom of that panel on **Polygon** and **Robinhood Chain**. It re-reads the token's metadata from the contract and updates the name and picture we hold for it.

You need it after a **reveal**. A collection that mints with placeholder art points every token at the same picture, and Skulliance records the name and the image the first time it verifies your NFT - so if that happened before the reveal, your card keeps the placeholder until something goes back for it. The button is that something.

It is not on Cardano or the XRP Ledger, and that is not an omission: metadata on those two chains is fixed when the NFT is minted, so there is nothing new to read.

### Artwork that moves

Some collections mint video or animated artwork rather than a still picture. The panel plays it, and clicking it fills the screen the same way a still image does.

**Saving it to Skulliance is not offered for those.** Saving keeps a copy here so the art loads faster and survives a gateway going away, and that only works for a picture - a video is left to load from IPFS each time. The save panel says "nothing to save" rather than reporting a failure, because nothing failed.

If a whole collection reveals, you do not have to press it per NFT. Tell us and we will re-read the collection for every holder at once.
