# Gauntlets

Gauntlets is an **NFT roguelike**. Each run, you draw a hand of your NFTs and battle through encounters using a project-versus-project weakness system. Win three encounters in a run for a **sweep**.

## The Run

* Each run draws a **hand of 6** eligible NFTs from your collection, **spread across as many different collections as you hold**. Only collections whose NFTs are **characters** are dealt - posters, passes and art cards are not fighters, and neither are the opponents you are matched against. If you own hundreds of one collection and a few of several others, the hand no longer fills up with the big one - it deals you one card per collection before coming back round for a second. Hold fewer than six collections and the remaining slots are filled from what you do have, so a single-collection holder still draws a full hand.
* Pick an NFT to send into each encounter against an opponent NFT.
* Win and you continue; **3 wins = a sweep** (the best possible result).
* **A loss does not end the run.** A card is spent by fighting, win or lose, so
  a hand of 6 and 3 wins to sweep means you can afford three losses. Your run
  ends when you sweep, or when you have no card left that is both unplayed and
  still standing.
* **Health carries between encounters.** A fighter that comes out at 20 goes
  into the next encounter at 20, and one that goes down is out of the run.
* NFTs you've already played in an unrewarded run are excluded from future hands that week, so you rotate through your collection. **They come back on Thursday at 4pm Central**, when the weekly rewards pay out. If you have played all of yours, the page says so and counts down to the moment they return - New Run is greyed out until then rather than letting you click into an error.

## Matchups (Weakness Chain)

The matchup is a circular weakness chain among the six core projects:

> **6 beats 1 · 5 beats 2 · 4 beats 3 · 2 beats 4 · 1 beats 5 · 3 beats 6**

* **Strong matchup** (you beat the opponent's project): **70%**.
* **Weak matchup** (opponent beats yours): **30%**.
* **Neutral** (same project, or a Diamond Skull is involved): **50%**.
* **Partner NFTs** act as wildcards, mapping to a random core project for the matchup.

**What that percentage does.** It is not a roll any more. An encounter used to be
one coin flip at those odds; now it is a fight over many exchanges, and the
matchup sets **how much health the opponent starts with** instead - 116 on a
strong matchup, 120 on a neutral one, 124 on a weak one, against your 120. A
favourable matchup is a smaller enemy.

Three percent either side sounds like nothing and is not: in an attrition
fight a health edge compounds. Measured over 600 fights at each setting, it
produces roughly **65% / 50% / 31%** between otherwise equal fighters - the
same spirit as the old 70/50/30, except your weapons, your armour and how you
spend your turns now move it. A weak matchup is a worse starting position, not
a verdict.

## Consumables

You play consumables during the fight, and each one costs you that turn
(see [[missions-consumable-items]]):

* **100% / 75% / 50% / 25% Success** heal your fighter by that share of full
  health. They were a win-chance bonus when an encounter was a single roll.
* **Fast Forward** swaps your chosen NFT for another card in your hand - worth
  most when that card is from a different project, since the odds are set by
  the project matchup. The incoming card brings its own health, and the
  matchup is recalculated for it.
* **Double Rewards** doubles the points reward for that encounter.
* **Random Reward** redirects the encounter's reward to a random project's points.

Double Rewards and Random Reward are offered mid-fight on purpose. Committing
one while you can see how the fight is going is a decision; on the old loadout
screen it was a blind bet.

## Scoring & Rewards

* Each win pays **100 points**.
* The **weekly leaderboard** ranks by **sweeps first, then total wins, then fewest losses**.
* The weekly pool is **25,000 CARBON**, divided down the rankings by rank and convertible to DIAMOND at 100:1. See [[staking-crafting]].

![A Gauntlet encounter with win odds and resources](https://www.skulliance.io/staking/images/screenshots/gauntlet.png)
