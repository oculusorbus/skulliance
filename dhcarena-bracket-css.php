<?php
/* The bracket's styling, shared by the player page and the admin view.
   Square edges and the platform's own gradients, like everything else. */
if (defined('DHCAB_CSS')) return; define('DHCAB_CSS', 1); ?>
<style>
.dhcab { display: flex; gap: 10px; align-items: stretch; overflow-x: auto;
         padding: 4px 0 10px; }
/* Each round is half as tall a list as the one before, so the columns
   centre against each other the way a bracket should read. */
.dhcab-round { display: flex; flex-direction: column; min-width: 190px; flex: 1 0 190px; }
.dhcab-rname { font-size: .64rem; text-transform: uppercase; letter-spacing: .12em;
               color: rgba(255,255,255,.38); margin: 0 0 8px; text-align: center; }
.dhcab-col { display: flex; flex-direction: column; justify-content: space-around;
             flex: 1; gap: 10px; }
.dhcab-m { background: rgba(255,255,255,.03); border: 1px solid rgba(255,255,255,.1);
           padding: 4px; }
.dhcab-p { display: flex; align-items: center; gap: 7px; padding: 5px 6px;
           background: var(--msp-ghost, linear-gradient(180deg, rgba(255,255,255,.07) 0,
                        rgba(255,255,255,0) 60%)), rgba(0,0,0,.25);
           border-left: 3px solid transparent; min-width: 0; }
.dhcab-p + .dhcab-p { margin-top: 3px; }
.dhcab-p.is-win   { border-left-color: #00c8a0; background:
                    var(--msp-fill, linear-gradient(180deg, rgba(255,255,255,.26) 0,
                      rgba(255,255,255,.05) 46%, rgba(0,0,0,.16) 100%)), rgba(0,200,160,.14); }
.dhcab-p.is-you   { outline: 1px solid rgba(0,200,160,.45); }
.dhcab-p.is-tbd   { opacity: .4; }
.dhcab-av   { width: 22px; height: 22px; border-radius: 50%; object-fit: cover; flex: 0 0 auto; }
.dhcab-name { font-size: .78rem; font-weight: 600; color: #fff; flex: 1; min-width: 0;
              overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.dhcab-seed { font-size: .6rem; color: rgba(255,255,255,.35); flex: 0 0 auto; }
.dhcab-tbd  { color: rgba(255,255,255,.3); font-size: .8rem; }
/* The Crew they actually fielded, which is what makes it a record. */
.dhcab-crew { display: flex; gap: 2px; flex: 0 0 auto; }
.dhcab-crew img { width: 16px; height: 16px; object-fit: cover;
                  border: 1px solid rgba(255,255,255,.18); }
.dhcab-when { font-size: .62rem; color: rgba(255,255,255,.4); text-align: center;
              padding: 4px 2px 1px; }
@media (max-width: 640px) {
  /* A bracket cannot shrink past legibility, so it scrolls sideways
     rather than stacking into something that is no longer a bracket. */
  .dhcab-round { min-width: 164px; flex: 0 0 164px; }
  .dhcab-name { font-size: .72rem; }
}
</style>
