<?php /* The admin panel's styling, shared by the three pages. Scoped under
         .adm so nothing here can reach the rest of the platform.

         .adm is a flex child of header.php's .row at full width, because
         the only column classes in dist/flexbox.css are .col1of2 and
         .col1of3 (flex: 33%) and neither suits a wide table. */ ?>
<style>
.adm{flex:1 1 100%;min-width:0;padding:20px;color:#c8d8e8;
     font:400 15px/1.6 Arial,Helvetica,sans-serif}
.adm h2{color:#00c8a0;letter-spacing:.04em;text-transform:uppercase;margin:0;font-size:1.3rem}
.adm h3{font-size:1.05rem;letter-spacing:.03em;text-transform:uppercase;color:#c8d8e8;margin:0 0 4px}
.adm h4{font-size:.9rem;letter-spacing:.03em;text-transform:uppercase;color:#5a7888;margin:18px 0 0}
.adm-head{display:flex;flex-wrap:wrap;gap:14px;align-items:baseline;justify-content:space-between;
          padding:0 0 14px;border-bottom:1px solid rgba(0,200,160,.14);margin-bottom:18px}
/* ONE ROW PER GROUP. The strip is a column of groups now, not a wrapped
   line of chips: a grid so every category label shares one column and the
   tabs all start on the same left edge, which is what makes the rows read
   as rows rather than as six separate wrapped lines. */
.adm-tabs{display:grid;grid-template-columns:auto 1fr;gap:7px 14px;align-items:baseline}
.adm-tabgroup{display:contents}
.adm-tabcat{font-size:.62rem;letter-spacing:.16em;text-transform:uppercase;color:#3f5e70;
            white-space:nowrap;padding-top:3px}
.adm-tabrow{display:flex;gap:6px;flex-wrap:wrap}
.adm-tabs a{padding:9px 14px;border:1px solid rgba(0,200,160,.14);color:#5a7888;
            text-decoration:none;font-size:.82rem}
.adm-tabs a.on{background:#00c8a0;color:#07111d;border-color:#00c8a0;font-weight:bold}
/* THE LABEL COLUMN GOES ON A PHONE. At 430px it costs a third of the width
   and the groups still read: six short rows with a heading above each is
   the same information in the space there actually is. */
@media (max-width:560px){
  .adm-tabs{display:block}
  .adm-tabgroup{display:block;margin:0 0 10px}
  .adm-tabcat{display:block;padding:0 0 5px}
}
.adm-msg{margin:12px 0;padding:11px 14px;border-left:3px solid;font-size:.88rem}
.adm-msg.bad{border-color:#e0705f;background:rgba(224,112,95,.1);color:#e0705f}
.adm-msg.good{border-color:#00c8a0;background:rgba(0,200,160,.1);color:#00c8a0}
/* A SAVE THAT WORKED AND STILL NEEDS READING. Amber, not red: nothing was
   refused, but something about what was saved will surprise you later. */
.adm-msg.warn{border-color:#e8b24a;background:rgba(232,178,74,.1);color:#e8b24a}
.adm-pick{display:flex;gap:10px;align-items:center;margin:0 0 18px;flex-wrap:wrap}
.adm-pick label{font-size:.72rem;letter-spacing:.14em;text-transform:uppercase;color:#5a7888}
/* INSURANCE, AND THE REASON THE PANEL WAS INVISIBLE. dist/flexbox.css
   carries a BARE ELEMENT rule -- `section { opacity: 0 }` with a
   `section.active { opacity: 1 }` revealed by a scroll observer in
   skulliance.js. The admin cards were <section> and these pages do not
   load that script, so every card rendered at full size with nothing
   painted in it: present in the DOM, correctly laid out, completely
   invisible. The cards are <div> now; this keeps anything nested under
   .adm visible even if a <section> comes back. */
.adm section{opacity:1}
.adm-card{background:#0a1929;border:1px solid rgba(0,200,160,.14);padding:20px;margin:0 0 18px}
.adm-form{display:flex;flex-direction:column;gap:14px;margin-top:12px}
.adm-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:14px}
.adm label{display:flex;flex-direction:column;gap:5px;font-size:.74rem;letter-spacing:.1em;
           text-transform:uppercase;color:#5a7888;min-width:0}
.adm-wide{width:100%}
.adm input,.adm select,.adm textarea{background:#07111d;border:1px solid rgba(0,200,160,.18);
  color:#c8d8e8;padding:9px 10px;font:400 14px/1.4 Arial,sans-serif;text-transform:none;
  letter-spacing:0;border-radius:0;max-width:100%}
.adm input:focus,.adm select:focus,.adm textarea:focus{outline:2px solid #00c8a0;outline-offset:1px}
.adm small{font-size:.72rem;letter-spacing:0;text-transform:none;color:#5a7888;line-height:1.45}
.adm button{background:#00c8a0;color:#07111d;border:0;padding:11px 20px;font-weight:bold;
            cursor:pointer;align-self:flex-start;font-size:.85rem}
.adm button:hover{background:#00e0b4}

/*
 * BUTTONS MUST BE PRESSABLE ON THE WORD, NOT JUST THE PADDING.
 *
 * REPORTED, repeatedly: "when you click on the font it prevents you from
 * pressing the button, so you have to hover around the font in the blank
 * space and then it highlights and then it works." Two separate causes, and
 * neither is obvious from reading the markup -- every admin button is a plain
 * <button> with a text node inside it.
 *
 * 1. THE TEXT IS SELECTABLE. A button label is ordinary selectable text, so a
 *    press that moves a pixel becomes a text-selection drag instead of a
 *    click, and a press that lands on an existing selection clears it rather
 *    than activating. Padding has no text, so clicking there always works --
 *    which is exactly the reported workaround, and the reason this looks like
 *    an intermittent fault rather than a rule.
 *
 * 2. CHILD ELEMENTS BECOME THE TARGET. Measured on admin-mint.php: the wallet
 *    button's click resolved to IMG.wallet-nav-icon, not the button. It
 *    bubbles, so a plain onclick survives -- but any handler reading
 *    e.target, and every :hover styled on the button itself, does not.
 *
 * touch-action and the tap-highlight line are for the phone, where the owner
 * usually is: without them a tap waits ~300ms for a possible double-tap and
 * paints a grey box that reads as a glitch.
 */
.adm button, .adm .adm-btn, .adm input[type=submit]{
  -webkit-user-select:none;user-select:none;
  touch-action:manipulation;-webkit-tap-highlight-color:transparent}
/* The icon, the span, the svg -- the press belongs to the button. */
.adm button > *, .adm .adm-btn > *{pointer-events:none}

/*
 * AND IT HAS TO SAY IT HEARD YOU. The other half of the same report: "there's
 * not enough feedback to tell if it happened." A hover colour is not feedback
 * on a phone, which has no hover at all -- so the press itself is what has to
 * answer, immediately, before any request comes back.
 */
.adm button:active, .adm .adm-btn:active, .adm input[type=submit]:active{
  transform:translateY(1px);filter:brightness(.88)}
.adm button:focus-visible, .adm .adm-btn:focus-visible{
  outline:2px solid #00e0b4;outline-offset:2px}
/* A disabled control must not look pressable, and must not eat the press. */
.adm button:disabled, .adm .adm-btn:disabled{
  opacity:.45;cursor:not-allowed;transform:none;filter:none}

/*
 * A COMFORTABLE TARGET. The owner is usually on a phone; 44px is the size a
 * thumb hits without aiming. It is a MINIMUM, so nothing already larger moves.
 */
.adm button, .adm .adm-btn, .adm input[type=submit]{min-height:44px}
.adm-table button, .adm-table .adm-btn{min-height:0}
.adm-note{font-size:.84rem;color:#5a7888;margin:10px 0 0}
.adm-note .warn{color:#e8b14c}
.adm-icon{width:26px;height:26px;vertical-align:middle;margin-left:6px}
/*
 * TABLES ON A PHONE.
 *
 * REPORTED, with a screenshot: an admin table ran off the right edge and
 * the buttons in its last column -- the only controls on the card -- were
 * past it. Then: "that's most admin pages actually."
 *
 * The cause is one line. Every admin table carries `min-width:620px`, so
 * on a 390px phone every one of them is wider than the screen. That is
 * the right call for a table of DATA -- six columns squeezed into 390px
 * is unreadable, and scrolling a table sideways is a thing people
 * understand -- but it only works if two things are true, and neither
 * was:
 *
 *   IT HAS TO SCROLL IN ITS OWN BOX, not take the page with it. Only
 *   four of the thirteen admin tables are wrapped in .adm-tablewrap; the
 *   rest push the whole document sideways, which is why the chrome goes
 *   with them. So the table scrolls itself at phone widths, wrapper or
 *   no wrapper.
 *
 *   AND IT HAS TO LOOK SCROLLABLE. There is no scrollbar on a phone
 *   until you touch it, so a cut-off column reads as a broken page
 *   rather than as a hint. A fade on the right edge says there is more.
 */
.adm-tablewrap{overflow-x:auto;margin-top:12px;-webkit-overflow-scrolling:touch}
.adm-table{border-collapse:collapse;width:100%;min-width:620px;font-size:.86rem}
@media (max-width:620px){
  /* Scrolls itself, so an unwrapped table cannot drag the page sideways. */
  .adm-table{display:block;overflow-x:auto;-webkit-overflow-scrolling:touch}
  .adm-tablewrap{position:relative}
  .adm-tablewrap::after{content:'';position:absolute;top:0;right:0;bottom:0;width:26px;
    pointer-events:none;background:linear-gradient(to right,rgba(7,17,29,0),rgba(7,17,29,.92))}
  /* A control is not data: a button nobody can reach may as well not be
     there, so the last column never shrinks below its own content. */
  .adm-table td:last-child,.adm-table th:last-child{white-space:nowrap}
}
/* And the admin column itself never scrolls the document. */
.adm{max-width:100%;overflow-x:hidden}
.adm-table th{text-align:left;padding:9px 10px;border-bottom:1px solid rgba(0,200,160,.14);
  color:#5a7888;font-size:.68rem;letter-spacing:.12em;text-transform:uppercase;font-weight:normal}
.adm-table td{padding:8px 10px;border-bottom:1px solid rgba(0,200,160,.06)}
.adm-table .mono{font-family:ui-monospace,Menlo,monospace;font-variant-numeric:tabular-nums}
/* WHERE AN ASK STANDS, in the colours this panel already means them in:
   amber for a thing that is finished and worth reading (.adm-msg.warn),
   dim for one still in progress. Red is wrong here -- nobody did anything
   wrong by not writing a testimonial. */
.adm-table .tst-never{color:#e8b24a}
.adm-table .tst-spent{color:#e8b24a;opacity:.8}
.adm-table .tst-open{color:#5a7888}
/* A LINK THAT WENT SOMEWHERE ELSE IS RED; a page reached with nothing
   pressed is amber. The second one has ordinary explanations -- a form,
   a redirect -- and colouring both the same would hide which rows are
   the bug being chased. */
/* A block somebody copies out: monospace, its own ground, and it scrolls
   sideways rather than widening the panel on a phone. */
.adm-pre{margin:10px 0;padding:11px 13px;background:#07131f;border:1px solid rgba(0,200,160,.14);
  border-radius:3px;font:12px/1.5 ui-monospace,Menlo,monospace;color:#c7d3dc;
  overflow-x:auto;white-space:pre}
.adm-table .nt-wrong{color:#e0705f}
.adm-table .nt-nolink{color:#e8b24a}
.adm-table .trunc{max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.adm-table a{color:#00c8a0}
.ok-dot{color:#00c8a0}.bad-dot{color:#e0705f}
.adm-table tr[draggable]{cursor:default}
.adm-table .grip{cursor:grab;color:#5a7888;letter-spacing:-2px;user-select:none;width:20px}
.adm-table .grip:active{cursor:grabbing}
.adm-table tr.dragging{opacity:.45;background:rgba(0,200,160,.08)}
.adm-table .nudge{white-space:nowrap}
.adm-table .nudge button{background:transparent;border:1px solid rgba(0,200,160,.18);color:#00c8a0;
  padding:2px 7px;font-size:.8rem;cursor:pointer;align-self:auto;font-weight:normal}
.adm-table .nudge button:hover:not(:disabled){background:rgba(0,200,160,.12)}
.adm-table .nudge button:disabled{color:#2b3f50;border-color:rgba(0,200,160,.06);cursor:default}
.adm-chainslug{font-family:ui-monospace,Menlo,monospace;font-size:.7rem;color:#5a7888;
  text-transform:none;letter-spacing:0;margin-left:8px}
.adm-inline{flex-direction:row;align-items:center;gap:9px;text-transform:none;letter-spacing:0;
  font-size:.86rem;color:#c8d8e8}
.adm-inline input{width:auto}
#reorder-actions{display:flex;gap:14px;align-items:center}
#reorder-actions a{color:#5a7888}
/* The current art on the edit form. Sized to be a REFERENCE while
   writing a description, not a gallery -- big enough to make out what
   the thing is doing, small enough that the description field stays on
   screen beside it. */
.adm-art{border-top:1px solid rgba(0,200,160,.14);padding-top:14px}
.adm-art>strong{display:block;font-size:.72rem;letter-spacing:.09em;
  text-transform:uppercase;color:#7a9eb0;margin-bottom:10px}
.adm-art-row{display:flex;flex-wrap:wrap;gap:14px;align-items:flex-start}
.adm-art figure{margin:0}
.adm-art img,.adm-art video{display:block;max-width:230px;max-height:230px;
  width:auto;height:auto;background:#0a1929;border:1px solid rgba(0,200,160,.18)}
.adm-art figcaption{font-size:.72rem;color:#5a7888;padding-top:5px}
.adm-art-tag{color:#00c8a0}
.adm-art-none{color:#e8b14c;font-size:.84rem;margin:0}
.adm-art small{display:block;color:#5a7888;font-size:.78rem;margin-top:10px}
@media (max-width:560px){.adm-head{flex-direction:column;align-items:flex-start}
  .adm-art img,.adm-art video{max-width:100%}}
/* The revision box, directly under the quote it revises. */
.adm-revise{display:flex;flex-direction:column;gap:8px;margin:0 0 14px}
.adm-revise textarea{width:100%;box-sizing:border-box;padding:9px 11px;border-radius:7px;
  border:1px solid rgba(0,200,160,.22);background:#07131f;color:#e8f2fa;font:inherit;
  font-size:13px;line-height:1.5;resize:vertical}
.adm-revise textarea:focus{outline:none;border-color:#00c8a0}
.adm-revise button{align-self:flex-start}
.adm-edited{font-size:.78rem;color:#4fdcb8}
.adm-asked{font-size:.74rem;letter-spacing:.06em;text-transform:uppercase;color:#5a7888;margin:0 0 6px}
</style>
