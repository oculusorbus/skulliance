/*
 * pinball-blueprint.js -- the table's own geometry, as a picture.
 *
 * WHY THIS EXISTS. Levels 2 and 3 trace their paint almost exactly
 * and level 1 never has, and the reason is simply that those two were
 * drawn OVER a render of this geometry and level 1 was drawn from a
 * description. Measured, level 1's art is not merely offset from the
 * table -- it is internally inconsistent with it: in the same region
 * its painted outer wall needs the art moved DOWN 84px while its
 * painted inlane needs it moved UP 22px. No translation, scale or
 * warp satisfies both, which is why four separate attempts to move
 * the physics onto the art each fixed one rail and broke another.
 *
 * So the art gets regenerated against this instead, and this script
 * is how that picture is made -- re-runnable after any geometry
 * change rather than redrawn by hand.
 *
 *   node pinball-blueprint.js out.png                  clean, white on black
 *   node pinball-blueprint.js out.png bg.jpg '#00e5ff'  over existing art
 *
 * 832x1248, which is the generator's own size and exactly 2:3 -- the
 * same shape as the 6.00 x 9.00 camera window, so nothing is cropped
 * or letterboxed on the way in or out.
 *
 * THE BATS ARE IN IT. The last blueprint deliberately left them out,
 * and the generator filled the gap by inventing its own pair in the
 * wrong place -- which is why that board has two things on it that
 * look like flippers and only one of them is.
 */
var fs=require('fs'),os=require('os'),path=require('path'),cp=require('child_process');
var ROOT='/Users/jeremiahbarber/Documents/GitHub/skulliance', OUT=process.argv[2];
var BG=process.argv[3]||'', COL=process.argv[4]||'#ffffff';
/*
 * THE CANVAS CAN BE PRE-SQUASHED, and that is not a hack, it is the
 * only way to get a correct board out of a generator that will not
 * leave 3:4.
 *
 * Measured on two attempts in a row: the layout came back landing on
 * every target once stretched to 2:3, but the mouth bore measured
 * 95x99 in the raw file -- true circles drawn on a 3:4 canvas. So
 * stretching it to fit the table would put the POSITIONS right and
 * make every round thing 12.5% tall.
 *
 * Rendering the guide into 864x1152 instead draws the same geometry
 * with x at 144 px/unit and y at 128, so its circles come out as
 * ellipses 1.125 wide. A generator that matches that guide natively
 * produces art which, stretched back to 2:3 by the plate build,
 * lands correct AND undistorted. It is given the frame it insists on
 * and the distortion is pre-paid.
 */
var CW=parseInt(process.argv[5]||'832',10), CH=parseInt(process.argv[6]||'1248',10);
var P=['<!doctype html><meta charset=utf-8><style>html,body{margin:0;background:#000}canvas{display:block}</style>',
'<canvas id=c width='+CW+' height='+CH+'></canvas>',
(BG?'<img id=bg src="'+BG+'" style="display:none">':''),
'<script src="dist/planck-1.4.2.min.js"><\/script>',
'<script src="pinball-engine.js"><\/script>','<script src="pinball-entities.js"><\/script>',
'<script>',
'var cv=document.getElementById("c"), x=cv.getContext("2d");',
'var g=new Pinball(); g.newGame(); var T=Pinball.T;',
'var KX='+CW+'/6.00, KY='+CH+'/9.00;',                       /* 832px across 6 world units */
'function px(wx){return wx*KX;} function py(wy){return (8.20-wy)*KY;}',
'x.fillStyle="#000"; x.fillRect(0,0,'+CW+','+CH+');',
(BG?'var im=document.getElementById("bg"); if(im&&im.complete) x.drawImage(im,0,0,'+CW+','+CH+');':''),
'x.lineCap="round"; x.lineJoin="round";',
'function chain(pts,w,col){ x.strokeStyle=col; x.lineWidth=w; x.beginPath();',
'  for(var i=0;i<pts.length;i++){ var p=pts[i]; if(i)x.lineTo(px(p.x),py(p.y)); else x.moveTo(px(p.x),py(p.y)); } x.stroke(); }',
'g.table.statics.forEach(function(st){',
'  if(!st.pts) return; var d=Math.floor(st.pts[0].y/T.PITCH); if(d!==0) return;',
'  var t=st.tag||"";',
'  var w = /cabinet|shell|dome|wall/.test(t) ? 7 : /orbit|rail|lane/.test(t) ? 6 : 5;',
'  chain(st.pts, w, "'+COL+'");',
'});',
'(g.table.sling||[]).forEach(function(s){ if(Math.floor(s.pts[0].y/T.PITCH)!==0) return;',
'  x.strokeStyle="'+COL+'"; x.lineWidth=6; x.beginPath();',
'  s.pts.forEach(function(p,i){ i?x.lineTo(px(p.x),py(p.y)):x.moveTo(px(p.x),py(p.y)); });',
'  x.closePath(); x.stroke(); });',
'(g.table.standups||[]).forEach(function(s){ if(Math.floor(s.pts[0].y/T.PITCH)!==0) return;',
'  x.strokeStyle="'+COL+'"; x.lineWidth=5; x.beginPath();',
'  s.pts.forEach(function(p,i){ i?x.lineTo(px(p.x),py(p.y)):x.moveTo(px(p.x),py(p.y)); });',
'  x.closePath(); x.stroke(); });',
'(g.table.posts||[]).forEach(function(p){ if(Math.floor(p.y/T.PITCH)!==0) return;',
'  x.strokeStyle="'+COL+'"; x.lineWidth=5; x.beginPath(); x.ellipse(px(p.x),py(p.y),p.r*KX,p.r*KY,0,0,6.283); x.stroke(); });',
'(g.table.scoops||[]).forEach(function(s){ if(Math.floor(s.y/T.PITCH)!==0) return;',
'  x.strokeStyle="'+COL+'"; x.lineWidth=7; x.beginPath(); x.ellipse(px(s.x),py(s.y),s.r*KX,s.r*KY,0,0,6.283); x.stroke(); });',
'(g.table.bumpers||[]).forEach(function(b){ if(Math.floor(b.y/T.PITCH)!==0) return;',
'  x.strokeStyle="'+COL+'"; x.lineWidth=6; x.beginPath(); x.ellipse(px(b.x),py(b.y),b.r*KX,b.r*KY,0,0,6.283); x.stroke(); });',
/* THE BATS, at rest -- omitted from the last blueprint, which is why
   the generator invented its own and painted them in the wrong place */
'[g.decks[0].flipL, g.decks[0].flipR].forEach(function(f){',
'  var bd=f.body, pos=bd.getPosition(), a=bd.getAngle();',
'  for(var fx=bd.getFixtureList(); fx; fx=fx.getNext()){',
'    var sh=fx.getShape(); if(!sh.m_vertices) continue;',
'    x.strokeStyle="'+COL+'"; x.lineWidth=6; x.beginPath();',
'    sh.m_vertices.forEach(function(v,i){',
'      var wx=pos.x+v.x*Math.cos(a)-v.y*Math.sin(a), wy=pos.y+v.x*Math.sin(a)+v.y*Math.cos(a);',
'      i?x.lineTo(px(wx),py(wy)):x.moveTo(px(wx),py(wy)); });',
'    x.closePath(); x.stroke();',
'  }',
'  x.beginPath(); x.ellipse(px(pos.x),py(pos.y),0.09*KX,0.09*KY,0,0,6.283); x.stroke();',
'});',
'document.title="ok";','<\/script>'].join('\n');
var pg=path.join(ROOT,'.bp.html'); fs.writeFileSync(pg,P);
var prof=fs.mkdtempSync(path.join(os.tmpdir(),'bp-'));
try{ cp.execSync('"/Applications/Google Chrome.app/Contents/MacOS/Google Chrome" --headless --disable-gpu --no-sandbox --hide-scrollbars'+
  ' --user-data-dir="'+prof+'" --screenshot="'+OUT+'" --window-size='+CW+','+CH+' --virtual-time-budget=6000 "file://'+pg+'" 2>/dev/null'); }
catch(e){}
finally{ try{fs.rmSync(prof,{recursive:true,force:true});}catch(e){} try{fs.unlinkSync(pg);}catch(e){} }
console.log(fs.existsSync(OUT)?'wrote '+OUT:'failed');
