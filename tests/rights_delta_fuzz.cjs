/* rights_delta_fuzz.cjs: the engine against the cases of rights_delta_oracle.py. */
global.window={}; global.document={readyState:'complete',addEventListener(){},getElementById(){return null},getElementsByName(){return[]},querySelector(){return null},querySelectorAll(){return[]},body:{addEventListener(){}}};
/* the cases are read first: with no case file it stops before loading an engine (tests/engine_min_js.cjs runs every
   suite without arguments; CI runs this one on js/engine.min.js by name) */
const fs=require('fs'); if(!process.argv[2]){console.log('usage: rights_delta_fuzz.cjs <cases.json> [engine.min.js]');process.exit(2);}
const cs0=JSON.parse(fs.readFileSync(process.argv[2],'utf8'));
const E=require(process.cwd()+'/js/'+(process.argv[3]||'engine.js'));
const L=(E&&E.deltaLogic)||(global.window.INSPIREUniversalValidator||{}).deltaLogic; if(!L){console.log('no export',Object.keys(E||{}).slice(0,20));process.exit(1)}
const cs=cs0; let bad=0; const t=Date.now();
cs.forEach((c,i)=>{const r=L.verdict({max:c.max,maxPct:c.maxPct,direction:c.dir,decimalComma:c.comma,earlierComma:c.ecomma,strict:c.strict},c.value,c.earlier); if(r.verdict!==c.want&&bad++<12)console.log(JSON.stringify([i,c,r]));});
console.log(`JS ${process.argv[3]||'engine.js'}: ${cs.length} cases, ${bad} differ, ${(Date.now()-t)/1000} s`);
process.exit(bad ? 1 : 0);
