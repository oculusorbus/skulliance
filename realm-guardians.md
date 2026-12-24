# Realm Guardians — design notes

**Status: PROTOTYPE, IN THE NAV** at `/staking/guardians.php` — listed under
Realms as "Guardians" since 2026-09-10, so the community can play it and report
back. It reads a read-only snapshot of the player's real realm and has **no
database writes at all**, no leaderboard, no rewards and no hub card. The
"prototype" chip sits in the HUD rather than only the page heading, because the
heading is hidden under 560px and most arrivals from the nav will be on a phone.

Its only job is still answering *is this fun*; see "If you build this" for what
comes after, and only if the answer is yes.

**The wall is loud, and the noise means something.** Crypt Crawl's weapon sounds
are reused from `audio/sounds/` (free — they already ship, and every file was
curl-verified 200 before being referenced). Armed defenders fire guns, unarmed
ones swing fists, so an empty Armory is **audible** before the counter is
noticed. Volley density follows garrison size and is capped; there is a mute in
the HUD that remembers itself. Cosmetic only — never read by the simulation.

**The horde wears real member avatars** (the user's idea, and it lands): each
attacker is a staker from the `users` table, so you watch people from your own
Discord come over the wall, and the log names whoever breaches it. Read-only,
excludes the current player, and deliberately kept OUT of the simulation — who is
drawn varies per load, so feeding it into the sim would break reproducibility.

**The current design, in one paragraph:** the Realms management loop played in
real time under wave pressure. Your seven realm locations supply the defense —
Barracks feeding soldiers, Armory weapons, Crypt resurrections, Tower its
garrison, Factory items, Mine income, Portal your sorties — and you keep them
stocked while a horde escalates. The soldiers are your NFTs: Realms already
enlists, trains, deploys, kills and resurrects them, so the army is not something
this game has to invent. Your realm sets a baseline position on a shared
ladder; skill pushes you above it, bad runs knock you back, and you never fall
below what your realm has earned you. Defensive by nature: you are guarding the
realm from intruders, which is where the name comes from.

Proposed because the user named tower defense — specifically Kingdom Rush — as a
genre they enjoy, and it is the one genre named that the platform doesn't have.

**Read this document in order.** It is a record of the design being worked out,
so later sections supersede earlier ones and say so. The section immediately
below is the FIRST draft — NFTs as towers, placement-based — kept because the
reasoning in it (especially the case for a deterministic server-side engine) still
holds and is load-bearing for everything after. The design proper starts at
"STRONGER IDEA: build it on Realms".

---

## First draft (superseded): NFTs as towers

A Kingdom Rush-style tower defense where **your staked NFTs are the towers**.

---

### The core (of that first draft)

Enemies march a fixed path. You place towers at fixed nodes along it. Waves
escalate. You survive as long as you can.

**Your NFTs are the towers.** Each of the six core projects maps to a tower
archetype, so your holdings determine what you can field. Rarity and traits set
the stats.

This is the part that makes it a *Skulliance* game rather than a generic TD: a
player with forty skulls doesn't just have a bigger number, they have a wider
**toolbox**. Owning across projects becomes interesting in a way that reward-rate
staking never made it — you field a composition, not a pile.

Open question: what happens to a player with two NFTs. Options are a baseline
"militia" tower everyone gets, or accepting that the game is for established
holders (which the Gauntlets precedent supports). Leaning toward a baseline
tower — a game nobody new can play doesn't recruit anybody.

---

## THE LOAD-BEARING DECISION: the server runs the simulation

Waves are generated from a **weekly seed**. The player places towers; the
**server** simulates the outcome deterministically and hands the client a result
it merely animates. The browser never decides anything.

Three things fall out of that, and all three are the reason to do it this way:

1. **It cannot be cheated.** Skull Racer needed ghost-trace validation precisely
   because the browser owned the truth, and that fought us more than once
   (see the commits around ghost trace validation rejecting real crashes). Obscura
   learned the same lesson from the other direction — the CSS crop shipped the
   whole artwork and asked the browser not to look. If the client computes it,
   the client can lie about it. A leaderboard paying CARBON cannot be built on a
   number the client chose.

2. **Everyone gets the same waves each week.** This is the real prize and the
   thing no current game has. A *shared* challenge produces Discord conversation
   in a way per-player randomness never does — "how far did you get on wave 14?"
   is a thread; "I scored 48,200" is not. Obscura structurally cannot do this
   because every puzzle is private to the player.

3. **It is far cheaper to build than real-time.** No netcode, no tick
   synchronisation, no reconciliation. A deterministic simulation is a loop over
   a data structure.

### WHAT THE GAME ACTUALLY IS: Realms at speed

The user's framing, 2026-09-09, and it names the game better than anything above:

> "Pretty much the entire realms gameplay loop but in real time with accelerated
> timers like Kingdom Rush while the enemy is coming in waves."

Replacing items on locations as they take damage. Initiating upgrades as levels
drop. Resurrecting from the Crypt when the timer fires. Equipping weapons from the
Armory. Deploying to Portal and Tower. Replenishing the garrison when the Tower is
overwhelmed. Pulling items from the Factory to assign to locations. Spending Mine
output on upgrades.

**Realms is already this game, played in slow motion.** Compressing it and putting
a horde on a timer does not add a system — it changes the tempo of one that
exists and is already tuned. Which also means the tutorial is "you already know
how to play", and every hour a player has put into their realm is hours of
learning they get to reuse.

### Real time AND server-authoritative: replay the inputs

Real time collides with the payout constraint. The resolution, and it works only
because the engine is deterministic:

Do **not** send every action to the server (per-action round trips on mobile make
a real-time game feel terrible), and do **not** trust a client-reported outcome.
Instead the client simulates in real time from the seeded wave schedule while
recording an **action log** — `t=43.2s equip weapon from armory`, `t=51.8s
resurrect 3 from crypt`. It submits the log at the end. The server replays that
log against the same seed through the same deterministic engine and derives the
result itself. Divergence is rejection.

This is the Skull Racer lesson done properly: **do not validate the outcome,
replay the inputs.**

Cost, stated up front: the simulation engine must be deterministic AND shared
between client and server. That is the single biggest piece of work in the build,
and everything else depends on it. It is also why the deterministic core is
non-negotiable — a client-authoritative engine has to be thrown away before any
of this is possible.

### Two risks to hold on record

**UI density.** Kingdom Rush juggles roughly four tower types on one screen. Seven
locations, each with several actions, on a phone, under time pressure, is how
"engaging" becomes "frantic and unreadable". Start the prototype with three or
four active locations and add the rest only once it still reads clearly.

**The floor for realm-less players.** They start from scratch, which is correct —
but scratch has to be *playable*, not hopeless. If a new player's first siege is
unwinnable the game recruits nobody. A starter realm, or early waves scaled low
enough that a bare realm clears them, is the difference between "something to
build toward" and "not for me". **Sharper than it first looked:** no realm means
no enlisted soldiers, so there is nothing to deploy at all — a conscript force is
needed, not just gentler waves. See "the NFTs are the soldiers" below.

### Superseded: the phase structure

The first draft of this document said: choose your setup, press go, watch. Fixed
build nodes along the path (the Kingdom Rush idiom, not free placement on an open
grid — free placement lets players invent geometry you cannot balance against).

**That was too thin, and it was the server-authority requirement driving the
design further than it needed to.** In real Kingdom Rush you build *during* waves,
reacting. Commit-then-watch is not a simplified version of that; it is a
different and much smaller game.

**The answer is phases, and it fits the attrition design far better than
placement ever did:**

The siege runs wave by wave. BETWEEN waves the player decides — sortie through
the Portal, spend Factory items, prioritise who the Crypt brings back, buy
reinforcements with Mine income. On commit, the server resolves that wave
deterministically and shows what happened. Then the player decides again against
a changed board.

That gives repeated decisions with visible consequences while the server still
owns every outcome, and it needs **no netcode at all** — each decision point is
an ordinary request. It is the deliberation of a TD without the reflexes, which
suits a platform people play on a phone between other things.

Kept as the **fallback**, not the plan. The user wants real time (see above), and
the action-log replay makes that achievable without giving up server authority.
Phases remain the right answer if the real-time UI proves unreadable on a phone,
or if the shared deterministic engine turns out to be more than the build can
carry — both are live risks, and this is a working design to retreat to rather
than a dead end.

---

## STRONGER IDEA: build it on Realms

Raised by the user 2026-09-09, and it is better than the NFTs-as-towers version
above. Realms is **already a tower defense system that doesn't render**:

- Seven locations per realm — one per core project, plus the Diamond Mine.
  Exactly the tower archetypes the section above proposed inventing.
- Each is upgraded independently with core project points, purchased cap L10,
  pushed past it by successful defense. A tuned upgrade economy, already live.
- They combine into **offense and defense ratings**, and defense is literally
  what a TD scores.

So the tower economy above doesn't need designing. It exists.

**And the sharpest version goes further than sharing a loadout.** A raid today
resolves as an invisible comparison of two ratings. In a TD engine the
defender's realm IS the map and the attacker's raid IS the wave — same numbers,
same outcomes, but watchable. Realm Guardians could be *what a raid looks like*.

### It is an ATTRITION SIEGE, not a placement game

The user's mapping of the seven real locations, 2026-09-09, and it changes the
genre. **Only one of the seven is actually a tower.** The rest are supply lines.
So the core question is not *where* you put things — it is *when* you spend
finite resources. That is a better game for this platform because it is native to
what already exists rather than bolted onto it.

Levels become **rates and caps**, not a single defense number:

| Location | What it governs during a siege |
|----------|--------------------------------|
| Barracks | Soldier pool size, and how fast replacements arrive |
| Armory   | Weapon stock — armed soldiers hit harder, and it runs dry |
| Crypt    | Resurrection: what fraction of your dead return, and how fast |
| Tower    | The one true tower. Ranged damage from above, drawing its garrison from Barracks |
| Factory  | Consumables usable DURING the siege |
| Mine     | In-run income, spent on reinforcements mid-fight |
| Portal   | Sortie range — how far forward you can meet them, and how many times |

Why this is worth more than a rating: realm power stops being one number and
becomes a **shape**. A Barracks-heavy realm grinds waves down with bodies. An
Armory/Tower realm kills fewer things but kills them harder. A Crypt-heavy realm
loses constantly and keeps standing anyway. Those are genuinely different ways to
play, and they emerge from upgrade choices players already make for raid reasons.

**The Portal is the best part of the design.** Meeting invaders in the field
before they reach the walls is a real risk/reward decision — sortie early and you
spare your locations but expose soldiers with no tower support behind them. That
one choice does more work than the whole placement layer proposed further up.

**The Crypt finally gets a job.** Resurrection-as-recycling is a classic attrition
pressure valve, and it turns "where the dead are stored" from flavour into the
mechanic deciding whether a long siege is survivable at all.

The economic chain the user described — Mine produces CARBON, CARBON burns to
DIAMOND, DIAMOND shatters to core project points, points upgrade locations — is
the *between-sieges* loop and already exists on the platform. Inside a siege the
Mine is simply income. Do not wire the in-run currency to real balances; see the
read-only constraint below, which the user arrived at independently ("all this
activity wouldn't actually affect the location levels, soldiers, weapons, items").

**THE RISK THIS DESIGN CARRIES:** if everything is supply-driven, the player may
have nothing to *do* — press deploy, watch numbers resolve. It becomes a
spreadsheet with animation. There must be at least one live decision axis.
Candidates, and probably enough between them: Portal sortie timing, Factory item
usage, and Crypt resurrection priority. **This is the thing the prototype exists
to prove.** If placing and spending isn't fun in a hardcoded scenario, no amount
of realm integration will save it.

### A REALM IS FAST-FORWARD, not a power level

The user's framing, 2026-09-09, and it supersedes the wave-scaling fix below:

> "Having a realm is like hitting fast forward on the game. You can grind from
> the bottom, or jump to higher levels from your realm curation."

Realm power becomes a **starting position** rather than a power multiplier.
Everyone plays the same ladder; a realm lets you skip ahead on it. This is better
than scaling waves to realm strength because there is one shared ladder, one
comparable set of numbers, and nobody is locked out.

The mechanic that falls out of it:

> **Starting wave = your realm-derived tier.** Nothing is saved between runs; see
> "no saved progress" below, which supersedes the earned-position half of this.

Two roads to the same place. Grinders climb by playing; realm-builders climb by
investing; someone doing both moves fastest. Neither path is a wall. It also
answers the realm-less floor problem noted above without a special case: a new
player starts at wave 1 and it is a real game, just a longer road.

### DECIDED: no saved progress. Every run is its own run.

The user's call, 2026-09-10, and it supersedes the ratchet below:

> "Since every realm eventually falls to the horde, I don't think we should be
> saving progress. I think each run should be a separate thing with different
> starting points depending on realm."

**Starting wave comes from realm power and nothing else.** No earned position is
stored, nothing carries between runs, and every siege begins where your realm
says it begins.

Why this is better than the ratchet:

- **Every realm falls eventually**, so a position that only ever ratchets up
  climbs until everyone sits at their ceiling and then stops moving. The ladder
  would stop being a ladder and become a stored number.
- **Every run stays meaningful.** With nothing banked there is no "I already got
  to 60, why replay" -- the only way to have a good run is to have it now.
- **The realm stays the whole progression.** Wanting a deeper start means
  building the realm, which is exactly the incentive the integration exists for.
  A second, in-game progression track would compete with it.
- **It deletes a pile of tuning.** The climb/slip asymmetry, the stakes-at-the-
  floor problem and its rewards-for-progress fix all evaporate; none of them
  exist without a stored position.

Consequence for the board: rank on **waves survived past your starting wave**.
That is comparable across realm sizes without a handicap, and a small realm
pushing twelve waves past its start still beats a large one pushing eight.

The prototype already behaves this way -- it persists nothing at all -- so this
decision required no code change, only the removal of a plan.

### Superseded: the ratchet, a tug of war with a floor

The user's refinement, and it is the core loop:

> "A game you pick up and play and either make progress or get knocked back...
> If you're slipping at the game, you can't go below your realm baseline. And if
> your realm baseline outpaces the game status, you move the needle forward to
> your new baseline."

> **Ladder position = max(what you have earned, your realm baseline).**
> Earned position drifts UP with good runs and DOWN with bad ones. The realm
> baseline only ever pushes it up.

Why this is better than a one-time head start: realm investment keeps mattering.
Upgrading a location **moves the needle immediately** rather than helping only on
some future run, so realm curation and siege play feed each other continuously.

**PROBLEM: the floor removes stakes at the floor.** A player parked exactly on
their realm baseline cannot lose anything — failure costs nothing, so the game
goes weightless precisely where many players will sit.

*Fix, already implied by the design:* tie **rewards to waves gained**, never to
position. Sitting at the floor is then safe but earns nothing, and the pressure
comes from wanting to climb rather than fear of falling. Stakes without
punishment, which suits a platform people play in the gaps of a day.

**Slipping must be slower than climbing.** If a bad run costs what a good run
gains, one distracted week erases a month and people stop opening the game.
Something like: clear a wave, gain a wave; fail, lose one only after two
failures. The numbers are tuning; the asymmetry is not.

**The ladder stalling is a feature.** Eventually everyone meets a wave they
cannot beat and progress flattens. That is the same shape realms already have —
`realms-locations.md` notes transcendent realms stall because the ±3 attack range
leaves them no worthy challengers. Here you stall at your skill ceiling, and the
only ways on are getting better or raising your baseline. Both are exactly the
behaviours the design wants.

**Decide before building the board: what does it rank?**

- *Furthest wave reached* makes the head start a permanent advantage, so realm
  holders top the board by construction. That is a legitimate choice — it is the
  incentive the whole integration is for — but the board then measures investment
  rather than play.
- *Waves gained this run* means a grinder pushing twelve waves past their start
  beats a whale pushing eight past theirs. The whale still reaches a deeper
  absolute wave, still earns more from depth, still gets "I'm at wave 60" — so
  realm investment pays exactly as intended. It simply is not what wins.

**Recommendation: show both numbers, rank on waves gained.** One comparable
leaderboard, realms strongly incentivised, and a new player can top it in their
first month — which is the difference between a game that recruits and one that
only rewards the people already here.

It also makes the weekly reset coherent: a player's start is stable week to week,
so each week is "how far can I push from where I stand" — a fresh race for
everyone regardless of realm size.

### Superseded: scaling waves to realm power

"Those with the strongest realms would dominate." Correct, and it decides whether
this works at all: if realm power determines the outcome, the board ranks who
bought the most upgrades rather than who played well. Same failure mode as
linking collections in Obscura — the board stops measuring what it claims to.

**Scale the waves to realm power.** Everyone gets a challenge proportionate to
their realm, and the board ranks how far you got *relative to your means*: wave
14 on a level-30 realm beats wave 14 on a level-90 realm. A strong realm buys a
harder and more interesting siege, not a guaranteed win. An absolute board can
run alongside the handicapped one if the whales want a trophy.

**Kept only as background.** The fast-forward model above is better and replaces
this: handicap maths is invisible and hard to explain, and players distrust a
board whose ranking they cannot compute in their head. "You start further up the
same ladder" needs no explanation at all.

Precedent worth reusing: `realms-locations.md` notes realms already self-limit at
the top — the ±3 defense-level attack range means transcendent realms stall for
want of challengers. Wave scaling is that same anti-runaway instinct applied to
PvE.

### Two constraints to hold firm

1. **Realm Guardians READS realm state and never writes it.** Raids already own those
   levels. Two systems writing the same numbers will fight, and the bug will
   present as "my realm randomly changed" — which is unfalsifiable from a bug
   report and miserable to chase.
2. **A player with no realm must still be able to play.** A baseline map, or some
   starter garrison. A game nobody new can start does not recruit anyone.

### Order of work

Standalone and PvE first, reading realms read-only. If the siege is fun,
converting raids to run on the same engine is the natural second act. Doing it
the other way round means changing a live, tuned, player-facing system before
knowing whether the core loop is any good.

### ANSWERED: the NFTs are the soldiers, and Realms already did it

This was left open as "do NFTs still matter once locations are the towers".
They matter more than in the first draft, and no design work is needed —
`realms-soldiers.md:3` already says it:

> "Soldiers are the NFTs you enlist into your Realm. They train in the Barracks,
> defend from the Tower, fight on raids, and can die and be resurrected."

That is the siege loop described verbatim. Enlist, train, deploy to the Tower,
die, resurrect from the Crypt. **Realms already did the NFT integration the first
draft proposed inventing**, and did it better: army composition already carries an
economy, with core project NFTs costing 1 slot and partner NFTs 2.

Two consequences:

**The read-only rule gets sharper.** A soldier dying in a siege must NOT kill the
real one or touch its trained state. The siege takes a **snapshot** of the roster
and plays with copies. Get this wrong and a bad run costs someone their raid army
— the two games fighting over the same NFTs is exactly the failure the read-only
constraint exists to prevent, and soldiers are where it would bite hardest
because they are the part that dies.

**The new-player floor is narrower than first assessed.** No realm means no
enlisted soldiers, so a fresh player does not merely start at wave 1 — they start
with nothing to deploy at all. The baseline needs a conscript force (a few
loaner soldiers, weak and untrained) or the entry-level siege is unplayable
rather than just hard. Same risk as noted above, now with a specific fix.

## Leaderboard shape

Ranked on **waves survived**, with something like towers-lost or gold-unspent as
the tie-break.

The weekly seed makes the board directly comparable in a way the other games
aren't — "wave 14 with these towers" is a like-for-like comparison, where
"score 48,200" from a random Skull Swap board is not. This is the strongest
argument for the whole design.

Follow the established weekly pattern: a `reward = 0` flag on the runs table,
paid and flipped by a `rewards.php?skullsiege=1` cron, pool divided down the
board by rank. See the OBSCURA block in `db.php` for the closest template —
board function, reset function, registry entry, both `leaderboards.php`
exclusion chains, Activity source, hub dispatch.

---

## Why it fits the portfolio

Every current game is a **solo session**. Boss Battles is the only communal one
and it's a shared damage pool rather than a shared *challenge* — players
contribute to one total, they don't attempt the same problem.

A weekly seeded siege would be the first thing where players are demonstrably
working on **the same puzzle at the same time**. That's a category the platform
is missing, and it's the category that generates community activity rather than
just leaderboard positions.

---

## The alternative held in reserve

**Daily Obscura.** One shared puzzle for everyone, one guess, posted at a fixed
hour. A fraction of the work — reuses `ajax/obscura-crop.php` as-is — and would
produce daily channel chatter immediately.

It's the safer play and worth doing regardless. But it's an extension of a game
that just shipped rather than a new one, which is why Realm Guardians is the
recommendation when there's appetite for a real build.

---

## If you build this

Start the way Obscura started: **a playable prototype with no CARBON, no
leaderboard, no hub entry, no nav entry.** Just enough to answer the only
question that matters — *is placing the towers actually fun?* — before anything
expensive gets built around it. Obscura spent its whole first pass answering
"are the crops fair?" and that was the right call; everything else was cheap to
add afterwards and would have been expensive to tune blind.

Rough order:

1. Deterministic wave/simulation engine, server-side, seeded. No UI. Verify the
   same seed plus the same inputs always produces the same result.
2. A single hardcoded scenario with **hardcoded location levels** — no realm
   reading yet. Barracks/Armory/Crypt/Tower only; skip Factory, Mine and Portal.
   Ugly is fine.
3. Real-time management of those few locations against a wave clock, client-side
   only, no submission yet. **Play it. Stop here and decide.** The question is
   only ever: is keeping locations stocked under time pressure fun? If not, stop
   — realm integration cannot rescue it.
4. Portal sorties and Factory items, the two live decisions, once the base loop
   holds up.
5. Action log + server replay, so a result can be trusted. Nothing pays out
   before this exists.
6. Read real realm levels (read-only) to derive the starting wave. Nothing is
   persisted between runs — see "no saved progress" above. DONE in the prototype.
7. Weekly seed, leaderboard, CARBON, hub, nav, Skull Paper page.

Note: this file sits in the repo, which is pulled to the webroot — it is
technically fetchable at `/staking/realm-guardians.md`. Nothing sensitive here, but
worth knowing before anything commercially sensitive goes in it.

---

## Maxed out: which locations are a sunk cost

Reported, with a screenshot of a realm: *"in order for players to have a fighting chance, they need to know that certain locations are a sunk cost beyond a certain level... clearly mark locations as maxed out when they are maxed out and disable upgrade."*

**Every rate in this game bottoms out at a `Math.max` floor, and a realm-fed player arrives past most of those floors before the siege starts.** On the realm this was reported from - Tower 29, Barracks 50, Armory 42, Crypt 34, Portal 34, Factory 33, Mine 35 - four of the seven locations were already inert:

| location | floors at | what further levels buy |
|---|---|---|
| Tower | never | garrison cap `3 + L`, and the garrison **is** the damage |
| Mine | 10 | CARBON per delivery `= L` - linear forever |
| Portal | 11 | sortie size `ceil(L/2)` - grows every other level |
| Barracks | 10 | reserve cap only |
| Armory | 13 | weapon and armor caps only |
| Factory | 12 | item cap only |
| Crypt | 18 | nothing at all |

Reconstructed from the upgrade prices in one of that realm's runs (`cost = 45 + 55 × bought this run`): **20,520 CARBON into the Factory and 11,350 into the Armory - about half the run's entire spend - for no effect whatsoever.** The interface showed seven identical cards with seven identical buttons throughout.

**The rule is: an upgrade is worth something if it speeds a line up, or if it creates room in a pool that is currently full.** Nothing else counts.

Note the *currently*. This is live state, not a level threshold. The moment a cache actually fills, that location stops being maxed and its button comes back - which is why the test is written against the pools rather than against a number worked out once. Get that wrong and you lock a player out of the one upgrade that would have helped.

**Tower, Mine and Portal are never maxed**, and that is the point of the whole feature. The Tower's cap is the garrison and `towerDamage()` sums the garrison, so every Tower level is a gun. The Mine pays its own level in CARBON on every delivery. Both are linear forever.

**Marked as well as disabled.** A greyed button on its own reads as *"you cannot afford this"* - the opposite of what is true here, and it would send a player off to earn CARBON for a purchase that does nothing. The card carries a MAXED chip, the button says "Maxed" rather than quoting a price, and `act()` refuses the upgrade outright, because a disabled button is a picture and not a rule.

**One thing the pacing changed.** The paced floors come in a level earlier than the raw formulas suggest: `paced()` rounds to whole ticks, so the Barracks' last two reinforce steps (5 ticks, then 4) both round to 3 and the level between them stops buying anything. Those levels really do nothing now, and it is exactly the sort of number a constant typed from the formula would have got wrong - so the harness measures them rather than restating them.

**And the Free Level obeys the same rule.** Asked straight after this shipped: *"are free levels only applying to non maxed locations?"* They were not - the item drew uniformly from all seven, so on a developed realm with four of them floored it had better than an even chance of landing somewhere it changed nothing, while still flashing the card and writing a line in the log. It looked like a reward either way. It now draws only from locations that aren't maxed, and that pool can never be empty, because the Tower, the Mine and the Portal never are.

`guardians-maxed-harness.js` lifts `locMaxed` and the whole rate-and-cap block out of `guardians.php` and runs it: Tower, Mine and Portal must never report maxed at *any* level to 400; the other four must report maxed exactly at their floor and not one level below; and a full cache must un-max its location on the same frame.

---

## What the board ranks

Reported: *"if a powerful realm reaches a high wave count but with less actual waves, they should still be ranked next to a new player that reached that level from scratch. In the case of a wave tie, the new player with more waves actually played gets the edge. But I don't want a player that invested in their realm for a head start feeling slighted."*

**The wave reached ranks; waves held breaks the tie.** Two players who both fell at wave 92 sit next to each other, and the one who climbed there from wave 3 is listed first.

It used to rank on waves held alone, which is the opposite bias and the reason this changed. A realm built up over months starts at wave 80 and can only ever hold a handful, so the board read as a list of people who had *not* invested. Both numbers say something true - the wave is how far the siege got, the held is how much of it you played - so one ranks and the other ties.

**The tiebreak is taken from the siege that set the best wave**, not from the player's best held anywhere. Those are routinely different runs, because realm power grows *during* a month: an early run might start at wave 40 and hold 20, a later one start at 70 and hold 5. Comparing that player's 20 against somebody who genuinely held 20 on the tying wave would credit a tiebreak they did not earn on the run being ranked. Hence the derived table and the `CASE` in the query - the row being ranked is one siege, and every number on it comes from that siege. The last tiebreak, fewest guardians lost, comes from that same siege too.

The defeat screen moved with it: the wave reached is the headline and the waves held is the line under it, in the same order the board uses, so the screen that tells you how you did and the screen that ranks you cannot tell different stories.

**A failed query is not an empty board.** `mysqli_report` is off, so a query naming a column that no longer exists returns `false` rather than throwing - and the old shape fell straight through to "no sieges have been fought yet", which is a board quietly lying about a month of play. It says so now.

`guardians-board-harness.php` lifts the real SQL out of `db.php` by its markers and runs it against SQLite with rows built for each case: the tie that caused the change, an invested realm that must *not* be slighted, a tiebreak that must come from the ranked siege rather than another one, and a monthly filter that has to reach the derived table or the monthly board is an all-time board wearing a monthly label.

---

## How long a run takes

Reported: *"a decent player is going about 80 rounds and that is taking over an hour... many players just go 10 rounds and let the enemies overwhelm them so they can get a trait. I'd rather have more players than a long grind that gets abandoned."*

**Measured first.** Waves 1 to 80 came to 83 minutes, which matches the report. The time was *not* dead air - only 6% of a late wave had fewer than three attackers on the field. It was body count. Wave 80 sent **144 attackers** at a field that only ever holds about 33 at once, so the other 111 were queued up behind the horizon walking in, and the Tower's total damage over a wave came out almost exactly equal to the horde's total health. The queue and the chewing were binding at the same time.

**The whole thing turns on one line of arithmetic.** Shots needed to clear a wave go as bodies × toughness. Shots available go as the wave's *length* over the firing interval - and the length is itself proportional to the bodies. The bodies cancel. So the leak rate is set by **toughness × firing interval and nothing else**, which is why halving the horde is free and why making it tougher is not.

**So: half the bodies, the Tower firing every 8 ticks instead of 6, and each attacker that gets through costing the wall half again as much.** Each one is exactly as tough as it always was. The wall takes about the same punishment over a wave - that is the number held fixed while everything else was swept - and the wave is over in **64% of the time**. Armor absorbs 1.5× along with the hit, or every piece of armor in the game would have been quietly halved in value inside what is supposed to be a timing change.

**What it costs**, because it was weighed rather than overlooked: the horde is thinner on screen, about 10.8 attackers at once against 13.1. Being outnumbered is where the frenetic part lives, so that is the trade, and nothing in the sweep held the clock, the pressure and the crowd at the same time.

**The ladder and `start = power/5` are deliberately untouched.** A wave number still means what it always meant, so "waves held" is on the same scale and the monthly board stays comparable. Compressing the ladder as well - each new wave equal to two of today's - would roughly halve the run again, but it rescales everyone's score and wants a monthly boundary.

### The pace: everything in ticks, or none of it

Reported the same day the shorter waves shipped: *"the dead time is what allowed a player to recover from the wave that just happened. With the shorter time frame, realms are getting bludgeoned with no chance to restock their management. I just played a round with a head start for my realm in the 70s and I got nuked after 1 round."*

Exactly right, and it was a bug rather than a balance opinion. **Every production line in this game is denominated in ticks**, and the wave-length change touched none of them. A wave became 64% as long and delivered 65% as much of everything - guardians, armor, weapons, items, Portal cycles, Crypt cycles - while the horde hit exactly as hard and the prices stayed where they were. Measured at a strong realm, CARBON per wave fell from 3,064 to 1,997. That is not a timing change, it is a pay cut, and it bites hardest on the opening wave of a run, where you face a wave-70 horde with nothing banked.

**The fix is one number.** `PACE` is the measured ratio of the new wave length to the old, and everything priced in ticks goes through it: all eight production rates, the between-wave respite, and the volley's duration. CARBON from kills is priced per *body* rather than per tick, so it is scaled by the body count instead - half as many arrive, each worth twice as much.

The result is the owner's own framing: *"if done elegantly, we may be able to maintain the feel of the longer grind."* Every per-wave quantity is back within a few percent of the original long game - a wave delivers what it always did, the rest between waves delivers what it always did, and only the wall clock is shorter.

Two of those were not obvious and would have gone unnoticed. **The volley** is a fixed number of ticks, so against a shorter wave it went from covering about a sixth of a wave to about a quarter - a 50% buff to the most expensive thing in the game, arriving by accident inside a timing change. **CARBON from kills** is per body, so halving the horde halved it. Neither shows up in any measurement of what a wave *costs* you.

**And that is what the model was missing.** It measured what a wave takes out of the wall and nothing at all about what a wave pays. There is a second table now - *what a wave delivers* - with the original long game as the reference and every line reported as a percentage of it. It reads the production formulas, the respite, the volley duration and the kill award out of `guardians.php` rather than restating them, and throws if any of them stops being paced. The bug as shipped now fails it: with nothing repaced, the volley reads 155% and the alarm fires.

### How the first attempt passed while being wrong at both ends

Worth recording, because the mistake is not in the game, it is in how it was measured.

The first tuning made attackers 30% tougher and the Tower 20% faster, on the reasoning that a thinner horde needs more weight behind it. Measured at one seed per wave and reported as one total, it read **98% of the old wall pressure** and looked correct.

It was two opposite errors cancelling. Averaged over forty seeds and split at wave 50, that tuning was taking **no damage at all below wave 50** and **three to five times** the old damage above it. The giveaway was in the single-seed table all along: waves 60 and 70 both reported exactly zero wall damage, which is not a difficulty curve, it is a coin landing twice.

The model now averages over 24 seeds and prints the early and late halves apart, because a total cannot see a curve that has been bent. And it parses the three constants out of `guardians.php` instead of restating them, so a model that has drifted from the game throws rather than quietly reporting on a game that no longer exists.

---

## The tower view (on by default, hideable)

A first-person window above the flat battlefield: you are in the Tower, above the wall, looking up the field. The horde comes over the horizon and spreads out; the Portal glows in the middle distance where guardians step through; the turret sits in the foreground and traverses.

**It is a view, not a second simulation.** It reads `S.foes` and `S.sortied` and draws them. It decides nothing, writes nothing, and turning it off mid-run cannot change an outcome. The flat field stays the thing you read a fight from — this is the window.

**It works because the siege is already one-dimensional.** Every foe and guardian owns a `pos` from 100 (the horizon) down to 0 (the wall under your feet). Stand at 0 facing up the line and that *is* a corridor seen from one end, so `pos` becomes depth and the projection is arithmetic rather than a renderer.

**The one thing the simulation does not have is a sideways.** The horde has to arrive spread out, and the line has no width, so the spread is invented here — derived from each entity's own id, so it is identical every frame. A random offset per frame would read as every attacker vibrating in place.

**Every cadence is the flat field's**, read off its own stylesheet rather than chosen:

| What | Where it comes from |
|---|---|
| Movement, 100ms linear | `.rg-foe { transition: left .1s linear }` — and `TICK` is 100 |
| Tower fire, 260ms linear | `.rg-tracer { animation: .26s linear }` |
| Breach pulse, 1.1s | `@keyframes rg-breached` |

So the same attacker is in the same place in both views at the same instant. The interpolation is a straight linear walk from the last step to this one for exactly that reason — an exponential ease looks fine alone and lags behind the field below it.

**The turret aims at the majority of the horde**, weighted by how near each attacker is, because a wall is defended against what is about to reach it rather than against a headcount. It traverses at a fixed rate — a full sweep of the lane takes about four steps — and **shots leave from where the barrel actually points**, not from where it is heading, so a shot taken mid-swing goes where the gun was.

**The tower swivels, so the world slides past a gun that never moves.** The barrel used to swing inside a fixed frame, which is what a gun does when you are standing beside it. You are not — you are bolted inside the thing that rotates, so the gun is the one object in the picture that never moves relative to you, and the field swings past it.

**The turret has mass.** It used to walk toward its bearing at a constant rate and stop dead on arrival — and the bearing it wants is a **staircase**, because `fpvAimPoint()` reads the foes and those only change on a simulation tick. Start, stop, start, stop, ten times a second: every individual step smooth, the whole thing juddering.

It is a **critically damped spring** now, which answers both halves at once. It is a low-pass on the staircase, so the target's jumps come out as one continuous curve; it accelerates away and decelerates in, so there is no dead stop; and critically damped means it never overshoots and never hunts, which a tower should not. Measured against a staircase target, the old walker changed speed by **0.16 lane units in a single frame** and the spring changes by **0.0058**.

Elevation gets its own, slightly quicker spring — it swings far less mass. The integration is semi-implicit and the timestep is clamped, because the explicit form goes unstable on a long frame and a frame *is* long whenever the tab has been in the background: coming back to a tab must not fling the turret.

**A yaw is a pan.** For a camera turning on the spot, a small rotation shifts the whole projected image sideways by very nearly a constant number of pixels, whatever each point's distance. So the field is drawn through one `translate` rather than every object carrying a lateral term — the ground, the lane, the Portal, the horde and the wall swing together and cannot drift apart. The wall pans with them: the *top* of the tower turns, the wall it stands on does not.

Everything after that translate — barrel, shell, instruments — is drawn without the pan, because none of it moves relative to you. The field is drawn wider than the view by more than the pan, or turning would expose the end of the sky. And **the shot leaves straight out of the middle**: aimed down your own barrel, a sideways component would be the round curving away from the gun that fired it.

**You are sitting in the turret, looking down the barrel.** That took three wrong readings to arrive at, and each one is worth recording because each looked plausible on its own:

1. **A rectangle rotated in the picture plane** — a clock hand, pivoting about a point below the frame. Replaced with a projected quad.
2. **Projected, but climbing.** The muzzle was pinned to the **ground plane** at a depth that scaled with the aim, so reaching further out let the rising ground drag the mouth toward the horizon: 47–72% of the way to it. A mortar.
3. **Slung in from the lower right**, as a weapon being carried. Also wrong — *"the tower has a mounted turret that the player sits inside and controls from within."*

The settled shape: the barrel **is the eyeline**. Dead centre, breech just below the frame, mouth out in the field at a **fixed depth and height** that elevates only slightly with the aim. **The depth comes from the taper, not from an angle** — about ten to one from breech to mouth, because looking along a barrel what tells you it recedes is that the near end fills the bottom of the frame and the far end is a small mouth. The first centred attempt tapered three to one and read as a pole.

A **mantlet arch** sits on the bottom edge with the hull falling away either side, so the view is out of a slot in a steel box rather than into open air — without it the barrel floats and the one thing asked for, being *inside* something, is missing.

The lateral is scaled by the barrel's depth over the aim's, so a distant target to one side is a shallow angle and a close one is a wide swing.

**The barrel is a line in the world, not a rotated rectangle.** The first version pivoted a rectangle in the picture plane about a point below the frame, which is literally a clock hand and is not what a gun pointing away from you does — and the bolts held a constant lateral and ran straight up the lane, so the fire left in a direction the gun was not pointing. Both were the same mistake. The barrel is now drawn from a fixed mount to a point at *(lateral, depth)*, projected; the muzzle sits a fixed fraction along that line so the gun keeps one length in the world however far away it is aiming; and the bolts fly the same ray, which is what makes them leave the muzzle and fan outward along the barrel. One function, two users, and they cannot disagree.

**The aim therefore carries a depth as well as a sideways**, which is the other half of the angle: leaving it out is what made the whole thing read as a clock hand. With nothing on the field the gun points out at mid-range rather than at your own feet.

**Wave, wall and CARBON are drawn into the view**, because with the view open the flat HUD is pushed off the top of the screen and "where does the wall stand" becomes a scroll. They sit in the sky — the one part of the picture with nothing in it, since the horizon is at 0.42 and the furthest attacker draws just below it — and the wall gets a **bar as well as a number**, colour-shifting teal to yellow to red, because the question is how close it is to falling and three digits answer that worse than a bar does.

It is a **copy, not a move**: the flat HUD is the only one there is when the view is off, and both read from the same state on the same frame so they cannot disagree. The readout is drawn **over** the damage flash rather than under it — rendered first, the wall number washed red at exactly the moment the wall number matters most.

**Taking damage flashes red; the wall being hit also jolts the camera.** Both are driven from the moment the wall actually loses health. `prefers-reduced-motion` removes the jolt and **keeps the flash** — a shaking viewport is what makes people ill, and the wash is information.

---

## The Tower fires constantly, and the picture now says so

**The Tower fires every 6 ticks — 0.6 seconds — at the nearest living attacker, at any distance.** There is no range gate anywhere in the firing code. A wave spawns all at once, strung back from `pos 100`, so the Tower starts shooting the leader the instant the wave appears, roughly twenty seconds before anything reaches the wall.

**The display used to say otherwise, and it misled the owner.** Tower fire was drawn by one edge-triggered streak per attacker, at the moment it crossed `PORTAL_X`, labelled *cosmetic only*. That was the only tower fire anyone ever saw — so the Portal read as the Tower's range. On a wave of twenty-one attackers that is about **62 real shots against 21 visible streaks**: a third of the fire, all of it bunched on one arbitrary line.

The question that surfaced it: *"if the tower hits harder but only fires when the enemy gets past the portal, how does that hurt the enemies deploying a volley early?"* It doesn't only fire there — but nothing on screen said so.

**The streak is now drawn from the shot itself**, in the firing block, at whatever the Tower actually hit. Both views share the event, so the flat field and the tower view cannot show different fights. Nothing about balance changed; only what you can see.

### Why that matters for volleys

A volley's damage half multiplies `towerDamage()`, which applies to **every one of those shots** — including the ones landing at `pos 90` that were previously invisible. With the Tower visibly firing all the time, the multiplier is obviously doing something all the time, and there is no longer a reason to hoard volleys waiting for a line that never mattered.

Two real constraints remain, and neither is about the Portal:

- **Between waves the field is empty and the Tower does not fire**, so a volley spent in the lull loses its damage half entirely.
- **The multiplier converts to nothing when the Tower already one-shots.** Regulars have `10 + 4×wave` HP, toughs `24 + 4×wave`. Below that threshold the extra damage buys no extra kills, which is why a volley early in a run is effectively just its wall patch.

**The wall patch** (`+pct × 10`, capped at max) is the half that always lands — and is thrown away entirely at full health.

**Volleys do not stack.** A second one overwrites both the multiplier and the timer, so a weaker one pressed over a stronger is a downgrade. The shelf marks that case in yellow while the countdown is draining.

**The boost is Tower fire only.** Guardians sortied past the Portal swing exactly as hard during a volley as without one.

---

## Inside the machine

The view is **on by default**, and **one lid closes and opens it** — a full-width bar sitting flush on top of the view, with an arrow that turns 180° to say which way the next press goes.

It was a close cross on the armour plus a separate slim bar to bring the view back: two controls for one state, and the cross sat *on* the machine, where it read as part of the machine rather than part of the page. One control that is attached to the thing it controls says more than two that are not.

**Attached means the edges meet.** The lid loses its bottom border and its bottom rounding; the view loses its top border and its top rounding; the two halves close into one box with no seam. Shut, the lid takes both back and becomes a complete rounded bar on its own. The state is also carried in `aria-expanded`, updated in the same place the arrow turns, so the two can never disagree — the arrow is the indicator, not the record.

The gap under the view is 4px: the two battlefields are one thing.

**The turret sits inside an armoured shell.** The surround is drawn as the **negative of the aperture** — the whole canvas minus the slot, filled `evenodd` — so the plate is whatever the slot is not and the two can never disagree about where the edge is. Four separate bars would seam at the corners and could not take an angled shape at all. The aperture is an **octagon**: cut corners are what make armour read as armour rather than as a picture frame. The bottom edge dips around the mantlet so the barrel comes out *through* the shell rather than in front of it, and the plate carries panel seams and bolts mirrored about the centre.

**The readout lives along the bottom lip**, as instruments on the plate rather than figures floating over the field. It sat on the top plate first; under the slot is the better side — a gunner's instruments go below the glass, and the top of the view is where the horizon and the far end of the field are. The lip is sized to hold the row rather than the other way round, the mantlet dip is shallow enough to clear it, and the harness reads all three numbers out and compares them, so moving any one without the others fails there.

**The barrel is one tapered body, shaded across its width** — dark at both silhouette edges, bright along the centre line, which is how a cylinder is lit. It previously stroked a highlight down *one* side, which is what made it lopsided.

It was briefly built properly, out of cross-sections: a fume extractor two thirds along, a band near the mouth, a rimmed bore at the end, each an ellipse square to the axis. That is how a barrel is really shaped, and at this size it **read as a stack of ellipses** — the rings are a large fraction of the barrel's length, so they stop being detail on a tube and become the tube. Reverted to the plain wedge. The shading is the one piece of that attempt worth keeping, and it is the piece that fixed the asymmetry.

**The pan has to land the target under the gun.** Reported: *"the turret fire doesn't seem to connect very often with the enemies on the field. It rotates and fires off in empty parts of the field... it feels like wasted ammunition and that their volley is not dealing the extra damage they paid for."*

It was true, and only the picture was lying - the volley multiplier was always being applied to the damage. The pan was a flat `lateral × 0.17 × width`, on the reasoning that a camera yaw shifts every point by the same number of pixels whatever its distance. A yaw does, by `f × tan(angle)` - but the number being fed in was not an angle. `fpvBarrel` is a position *across the lane* in -1..1, and the angle to a given lane position depends entirely on how far away it is.

So the pan was right at exactly one depth and wrong everywhere else. Measured: it lined up at depth 0.19, right on top of the wall, and the error grew with distance to **119px at the horizon** - a quarter of the half-width of the view. The fight happens out in the field, so nearly every shot was drawn going into empty ground.

The fix is to stop deriving the pan and ask where the target actually is: `fpvPan(lat, d)` is whatever it takes to bring `fpvX(d, lat)` to the middle of the slot, which is where the rail is drawn. It is the same `fpvX` the horde is placed with, so the two cannot drift apart. The bleed is read off `FPV_SPREAD` for the same reason - the widest pan is a target at full lateral on the wall, and that is now a number the code works out rather than one somebody has to remember to raise.

**Why the harness did not catch it, which is the part worth keeping.** Every check in that block tested the pan against itself - the shape of the expression, the sign, the size of the bleed. Not one of them asked whether, after the world had been panned, the thing being aimed at was where the shot is drawn. It is driven now, across seven laterals and twenty-one depths, and a pan that ignores depth fails on a separate check that compares the near end of the field with the far end.

**Everybody wears their own face.** Guardians draw their NFT art the same way the horde does, from the same `UNITS` list the flat field reads and indexed the same way, so one guardian is one face in both views. The ring is what says whose side somebody is on: teal for yours, red for theirs. The **Portal** is its own icon rather than a drawn oval, with the oval kept as a fallback — it is the one landmark out there and a missing file must not make it vanish.

**The machine lights up with what you spent.** The barrel glows while a volley is running, and **the amount mirrors the volley's power** — a +25% barely warms, a +100% is lit. The viewport rim glows to mirror **wall reinforcement**, on the same condition the flat field uses for a fortified wall: a live volley, or shields banked, with three shields reading as full.

**One amber, and not a new one.** `#ffcc44` is already the volley countdown bar and already the fortified wall, so the same colour means the same thing in all three places and the tower view cannot disagree with the button you pressed. The harness reads all three out of the stylesheet and compares them.

The rim glows, **not the slot** — washing the aperture would tint the whole field, and the armour is where you feel something you are sitting inside. The barrel's pulse is on the breach rhythm, the one period this view already has, so nothing beats to its own time.

**The merlons are centred.** They stepped from the canvas edge, so where a gap fell was an accident of the width and the two halves of the wall never matched.

**The rails go all the way to the horizon.** A round used to carry the depth of whatever it was fired at and stop there, and the only thing that depth ever did was end the streak early - the start was already the muzzle for every shot. A rail that stops where the thing it killed was standing is a rail being polite about it. The bolt now carries nothing but its own age: every shot out of this gun is the same shot, and it goes through whatever is in the way.

**And that is the only thing that changed.** The whole rail was drawn at once for one version - tail held at the muzzle while the head ran out - on the reasoning that muzzle to vanishing point is only about fifty pixels of screen and a streak crossing that is a flicker. It was reported immediately as a line going straight up, and it is: the gun points down the middle and the world pans, so the muzzle and the vanishing point share an x, and anything drawn between them *is* a vertical bar. A short streak walking that line reads as a round going away from you because the eye follows the movement; the same line held still has nothing to follow. The streak trails the head again, exactly as it did.

**The flat field is welded to the bottom of the view.** It was 4px, which is small and is still a seam - two panels with a line of page showing between them. At zero, with the facing edges taken off, the flat battlefield stops being a second picture and becomes the readout along the bottom of the first. The join is keyed on the view actually being open: shut, the field takes its own top edge back rather than sitting there as a box missing a side.

---

## The last stand, seen from the tower

The first time anything reaches the wall, the realm detonates: the field is swept, a quarter of the wall comes back, and a modal says so while the siege is held. From the tower you now watch it happen.

**It goes off when the modal is dismissed, not when it fires.** The siege is paused behind that card, but this view's frames are not - the canvas keeps animating while you read. Armed at the moment of detonation the whole blast would play out behind the dialog and be over before you closed it. So the card announces it and the field shows it, in that order, and the bang moved with the picture: it used to play with the modal, seconds before there was anything to see.

**And the field it goes off over is empty**, because the sweep has already happened. The horizon lighting up and the field being clear are the same event told twice.

**It is the one thing here with a cadence of its own.** Every other rhythm in this view is read off the flat battlefield's own stylesheet, because the same event is drawn in both places and they must not disagree - but the flat field has no horizon to put a mushroom cloud on, so there is nothing to match. What it must *not* match is a hit: at 260ms, a tracer's length, the wall falling would read as one more shot going out. It runs for 2.9 seconds, which is the time it takes for all three arrivals to land.

**Three arrivals, in the order they travel.** Light, then sound, then the blast front itself, each slower than the last - which is the whole of why it reads as happening *far away* rather than in your face. The sky goes white and nothing has reached you; then the crack of it gets to the tower and jolts it, while the flash is already over; then the front rolls up the field in plain sight; then it reaches the wall and hits **harder** than the crack did, because it is the thing that actually arrives. Dust goes over the merlons as it crosses, because it is going *over* them - a wash that stopped at the parapet would be a front that politely broke against it.

**And it is heard twice, because it is felt twice.** The first bang goes with the dismissal, out in the siege, where everybody gets it whether this view is open or not. The second is the front *arriving* - it belongs to the animation, so it is fired from the animation, on the same frame as the blow that shakes the tower and the dust that goes over the merlons, and louder, because the first was a long way off and this one is at the wall. It is spent when it fires: `u` is past the arrival for every frame of the last third of the blast, about sixty of them, so without a latch the front would land sounding like a machine gun. That is the one mistake in this whole sequence that is loud rather than silent.

**The front used to fade out as it travelled**, which made it faintest at the one moment it was closest, biggest and about to hit - the moment it exists for. Reported as not seeing a wave cross the field or shake the tower a second time, and both halves of that were true: the shake was a single envelope that started loud and tailed off, which is a rumble, not a blow and a pause and a second blow. It holds full strength the whole way in now and ends by passing over you rather than by dimming.

**The cloud climbs and spreads and never comes back down** - a cloud that sinks again is a cloud on a sine wave. The front is placed on the ground plane with the same projection the horde walks on, and only its near half is drawn: a whole ellipse is a ring lying on the ground and reads as a halo, while the half that bulges toward you is a *front*. The ground behind that edge is dirtied as well, because what is coming is a wall of dust and a lone stroke is a wire hoop crossing the field.

**Every brightness in it reaches zero.** Something still lit when its clock runs out is a fireball painted on the horizon for the rest of the siege, with nothing ever coming along to clear it. The clock counts *down*, so the worst a dropped frame or a backgrounded tab can do is end it early.

**Reduced motion gets a gentler flash rather than none.** The red wash of a hit is kept at full strength for that player because it is the only signal the wall is being hurt; this one carries nothing the modal has not already said in words, and a near-white strobe is exactly what somebody asking for less movement is asking to be spared. The shake is dropped, as it is for a hit.

**And it is only armed if somebody is looking.** The clock runs down inside the frame, and the frame does not run with the lid shut - so arming it closed would store a detonation that went off whenever the view was next opened, possibly ten waves later.
