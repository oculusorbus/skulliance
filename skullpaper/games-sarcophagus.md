# Sarcophagus

Sarcophagus is a **pinball table** - three playfields stacked one above the other, played with two flippers and a plunger. It is the second entirely client-side game here after [[games-skullracer]]: the whole table runs in your browser, physics and all, and only reports back once, when the last ball drains.

`pinball.php` is the game, reached from the site nav (Play > Sarcophagus). It works whether you are logged in or just visiting - the table carries no login gate at all, so it is fully public.

`sarcophagusgame.php` is the public front door, the same split [[games-skullracer]] and [[games-cryptcrawl]] use: a page you can hand to anyone, with the three playfields on it and a button into the game. It is what the **Share** button on the game-over card links to, because that page carries the social card and the table itself does not - so a shared result renders the three boards full size on X without anything being uploaded per post. The share text carries your score, the deepest floor you reached, and any Wardens you felled.

## The Three Floors

A game is **3 balls**. The table is not one playfield but three, and the whole point is to climb:

* **THE PIT** is where you start, and the only floor with a fatal drain. Everything you lose, you lose here.
* **THE CRYPT** is the home floor - the middle of the table and where most of a good game is played.
* **THE VAULT** is the payoff, and the safest: nothing drains out of the top floor.

You climb by shooting the ramp that leaves the floor you are on. The climb pays on its own, and each floor pays in a different currency - the Pit has the longest chain window on the table, so the floor with the most objects is also the one where a long chain is actually achievable.

The **multiplier** is what makes the climb worth making rather than just a bigger number. Each floor raises its own ceiling: **10x in the Pit, 25x in the Crypt, 49x in the Vault**. The Vault's is deliberately not 99 - the last stretch is what multiball and the jackpot are for.

A line under the score always names **one thing to shoot at**, and it names the most valuable one available right now rather than listing five. A table that offers five things at once offers none.

## SKULL, Locks and the Raid

Five lit targets spell **SKULL**, scattered across all three floors. Complete the word and you are paid for it, your multiplier jumps, you get six seconds of ball save to actually use it, and the **lock lights**.

One SKULL qualifies the lock. It does not buy one lock - the lamp stays lit until the raid starts, so you qualify once and then make the lock shot **three times**. The lock is a committed shot, a small saucer in the top left corner, so three of them is a real ask. Collecting SKULL again pays more each time.

Three locks starts a **multiball raid**. The first raid serves two extra balls; from the third raid on it serves three.

## The Warden

The Warden is the table's boss, and killing him is **a qualified kill, not a lucky one**: the lock has to be lit and the three locks made. He comes apart, the table shakes, and he gets back up - and until the crypt is clear again, he cannot be killed a second time. That rule exists because without it he was not a boss at all. Balls piled up in a sealed floor that nothing could drain out of, a second raid landed on top of the first, and the table became a player holding both flippers down while eight balls went nowhere.

The lock shot still pays while he is sealed. It just cannot open a door that is already open.

## The Ossuary, and the Chamber Above It

Killing the Warden the third time does not end anything. It opens the lid.

**The Ophan** waits in the Ossuary, a fourth room above the Vault, and he is the first boss on this table that is a fight rather than a target. He is a skull that opens into a single mechanical eye, guarded by two wheels of blades, which is where the name comes from: the ophanim are the wheels. The face has to be broken, then opened, then the rings that guard the core have to be stripped off it - five on the outer ring, four on the inner - before the core can be shot at all. You get four balls for that room alone, and a fifth if a Super Jackpot is lit when you arrive. They are not your game balls: the room borrows the balls you arrived with and gives them back on the way out, so reaching the boss costs you nothing and losing in there costs you the award, not your game.

A run that used the admin level keys is marked and cannot post a score. Everything else counts.

**The Chambers** sit above that, and the only way in is through the Ossuary: take the core shot and you arrive in her room rather than back in the Vault. Four balls, because the room is harder. Reaching either room counts as the deepest floor you reached, on the share card and in the Discord post, win or lose.

She sits flanked by two of her court, and their legs are the rails - the lane that runs around them is an orbit, so a shot up the side comes over the top and down the other flank. The court cannot be killed. Take a head off one, though, and that one stops throwing at you for the rest of the fight, which is the difference between a difficult shot and a decorative one.

She takes two things before she comes apart, and either order works:

* **The breastplate, then the heart.** The two domes on her chest are bumpers. Hit them hard - a soft shot rings and does not count - and after four the plate gives and her chest opens. The thing burning inside is then the target.
* **Her head.** It is armoured while the plate is on, and hitting it only makes her look at you. Once the chest is open, five hits take it off.

The way out is the hole she leaves when her head comes off, and it only lights when both the heart and the head are done. Her body stays where it falls.

But the room is not over while her court still has a head. If you reach the way out with one of them still whole, she gets back up: the plate, the heart and the head are all back, the court stays as you left it, and you fight her again with the balls you have left. Nothing is refilled, so every rematch is paid for in balls. The room only ends once both of her court are headless. She comes back out of the dark first: she rushes at you, upright and growing until she runs past the edges of the screen, and the room fades back in around her.

Win or lose against her, her door shuts behind you. The next qualifying Warden kill takes you back down to the Ossuary, and beating the Ophan sends you straight up to her again.

Her court throw their weapons at you the whole time, faster with every crack in the plate, and she throws her own once the chest is open, faster the closer she is to dying. A weapon in the air hits like something with weight: a hit knocks the ball back the way it came, like a slingshot, hard enough to turn it around. It cannot drain you on its own.

## Modes

Five timed modes, taken in a fixed order because that order is the difficulty ramp - the first one is the only mode most players will ever see, so it has to be one they can finish:

* **MINE COLLAPSE** (30s) - everything scores.
* **ARMORY BURN** (35s) - burn the Reaper, on the standup targets.
* **CRYPT RISING** (40s) - bury the bank, on the drop targets. The longest clock on the table, because six drop targets is the biggest ask.
* **TOWER SIEGE** (35s) - survive, with no ball save.
* **PORTAL BREACH** (40s) - hit the orbits. Last, because the orbit is the one shot on this table you cannot stumble into.

Any mode can also be ended at the Crypt scoop. That is the mercy rule and not the objective: the shot that started a mode can always end it, so no mode can strand you on a target you cannot find.

## Controls

**Desktop:** left flipper is **←**, **A** or **Z**; right flipper is **→**, **D** or **/**; the plunger is **Space**, **↑**, **↓**, **W** or **Enter** - so the whole table is playable one-handed from the arrow cluster without reaching across the keyboard. Both buttons drive every floor's flippers at once, whichever floor the ball is on.

**Pause** sits under the table between the two volume sliders, and **P** does the same thing on a keyboard. It stops the simulation while still drawing, so a frozen frame is the real game and not a stale buffer, and it stops the soundtrack with it.

**Two volumes, not one.** FX and MUSIC have a slider each, because the usual reason to reach for the sound in a pinball game is to keep the table and lose the soundtrack, or the other way round. Dragging FX to zero mutes the game the same way the mute does everywhere else on the platform; the music level is this game's own and says nothing about any other. Both are remembered.

**A run survives your phone locking.** Take a call mid-game and come back to find the app has reloaded, and your score, SKULLs, Wardens, raids and multiplier are all still there, on the next ball. The ball that was in play is gone - there is no saved position for a ball in flight, and giving it back would make backgrounding the app a free retry on any ball going badly. If the interruption took your last ball, the run simply ends and still counts.

Hold the plunger to pull it further back. A soft plunge and a full one arrive in different places, and both are scored: a full pull is the **BONEYARD** skill shot, a soft one is **SKULL LANE**.

**Mobile:** the left half of the screen is the left flipper and the right half is the right one, with the plunger bar below the table. The table renders full width rather than shrinking to fit around the page furniture, and the layout leaves the plunger clear of Safari's URL bar.

**No sound on an iPhone?** Check the ringer switch on the side of the phone - the game's audio follows it. Audio also starts on your first touch of the screen, including a touch and hold, because the phone only lets a page begin audio from a gesture it recognises.

## CARBON & Leaderboard

Finishing a game earns a flat **1,000 CARBON**, paid once the last ball drains - separate from the weekly pool below, the same two-tier shape [[games-skullracer]] and [[games-cryptcrawl]] use. Logged-in players only; a guest's game plays and scores exactly the same, there is just no account to save it to or pay into. The game-over card tells you what the game was worth, and says **NEW BEST** when it beat your own previous best.

Every finished game feeds the Sarcophagus leaderboard, ranked by **your own best single score**, with Wardens felled as the tiebreak and SKULLs after that. One score, not a sum - summing would rank persistence rather than play, which the activity boards already do properly, and would make the board unwinnable for anyone who arrived late in the week. See [[platform-leaderboards]].

* **All-Time** shows your career best.
* **Weekly** resets each cycle and pays a **50,000 CARBON** pool - the same pool as [[games-obscura]] and each of [[games-skullracer]]'s two boards. First place takes the pool, second half of it, third a third, dividing down the board from there. Convertible to DIAMOND at 100:1 - see [[staking-crafting]].

The board also shows your raids, your SKULL collections and your Warden kills. It does not show the deepest floor you reached: getting to the Vault is easy enough that practically nobody loses a game on the first two decks, so that column said the same thing for almost everyone. The floor you reached is still named in the Discord post for the game itself, where it is a fact about that run. The game-over card has a **Leaderboard** button that opens the weekly board directly, so you can see where a run landed without going hunting through the filters.

## Traits

Finishing a game is also a **[[games-dhc-fighters]] trait drop** - up to **three a day**, the same daily cap every game here shares. Unlike the CARBON, a trait has a **score floor of 1,000,000**: a game has to actually go somewhere. Below that the game still saves, still ranks and still pays its CARBON, and the card tells you why no trait came.

Which trait category it pays rotates daily, so no category is ever tethered to one game: a category you want is reachable through whichever game you actually enjoy. Above the floor your score grades the **odds** rather than whether you get a drop - the bands sit at 2 million, 10 million and 40 million.

## Playing as a Guest

Sarcophagus is playable **logged out**. A guest's game plays identically and shows the same game-over card; it just never reaches the leaderboard, earns no CARBON, and drops no trait. Log in to have your games saved and counted.
