'use strict';
/* QRID_temporalSum and QRID_temporalMultiply, the twins of php/ExactDecimal.php, against
   a BigInt reference. tests/temporal_adversarial_php.php checks the PHP side against
   its own digit-at-a-time reference, so both runtimes are held to the exact answer.
   Since wargame P6 both work in limbs: the digit-at-a-time loops cost 85-130 ms per
   keystroke for an average over long values. */
const assert=require('assert');
global.window={};
global.document={addEventListener(){},getElementsByName(){return [];},readyState:'complete',body:{addEventListener(){}}};
require('../js/engine.js');
const {sum,multiply}=window.INSPIREUniversalValidator.exactDecimal;
let n=0;
function check(label,cond){n++;assert.ok(cond,label);}

let seed=20261025;
function rnd(max){seed=(seed*1103515245+12345)&0x7fffffff;return seed%max;}
function digits(len){let s='';for(let k=0;k<len;k++)s+=String(rnd(10));return s;}
/* Canonical decimal of a BigInt at a scale, as ExactDecimal formats it. */
function format(big,scale){
  const neg=big<0n;let s=(neg?-big:big).toString();
  if(scale){s=s.padStart(scale+1,'0');s=(s.slice(0,-scale)+'.'+s.slice(-scale)).replace(/0+$/,'').replace(/\.$/,'');}
  return (neg&&s!=='0'?'-':'')+s;
}
function parse(v){
  v=v.trim();const neg=v[0]==='-';v=v.replace(/^[+-]/,'');const [i,f='']=v.split('.');
  const b=BigInt((i+f)||'0');return {big:neg?-b:b,scale:f.length};
}
function refSum(values){
  const parsed=values.map(parse),scale=Math.max(0,...parsed.map(p=>p.scale));
  let total=0n;for(const p of parsed)total+=p.big*10n**BigInt(scale-p.scale);
  return format(total,scale);
}
function refMultiply(a,b){const x=parse(a),y=parse(b);return format(x.big*y.big,x.scale+y.scale);}
function number(maxLen){
  let s=digits(1+rnd(maxLen));if(rnd(4)===0)s='0'.repeat(1+rnd(3))+s;
  if(rnd(2)){const f=rnd(30);s+='.'+digits(f);}
  if(rnd(3)===0)s=(rnd(3)?'-':'+')+s;
  return s;
}

// The table of tests/temporal_adversarial_php.php, so a case added there has a twin here.
for(const [values,want] of [
  [['0.1','0.2'],'0.3'],[['-0.1','0.1'],'0'],[['+5','5.','.5'],'10.5'],[['-0','0.000'],'0'],
  [['999999999999999999','1'],'1000000000000000000'],[['9223372036854775807','1'],'9223372036854775808'],
  [['-9223372036854775808','-1'],'-9223372036854775809'],[['1e5'],null],[['0x10'],null],[[' 7 ','3'],'10'],
  [['100000000000000000000000000000','-99999999999999999999999999999.5'],'0.5'],
  [['0.000000000000000000000000000001','0.000000000000000000000000000002'],'0.000000000000000000000000000003'],
  [['12345678901234567','-12345678901234568'],'-1'],[['5','-5','0.00'],'0'],[['-1.5','-2.5'],'-4']
])check('sum '+JSON.stringify(values),sum(values)===want);

// Carries and borrows across 7-digit limbs, and a total that cancels and changes sign.
let bad=0;
for(let i=0;i<4000;i++){
  const values=[];for(let k=1+rnd(6);k>0;k--)values.push(number(rnd(4)?40:700));
  if(sum(values)!==refSum(values)&&bad++<3)console.error('sum',JSON.stringify(values));
}
for(const values of [['9999999.9999999','0.0000001'],['1'+'0'.repeat(40),'-0.000001'],['-'+'9'.repeat(39),'1'+'0'.repeat(39)],
  ['123456789012345678901234567890','-123456789012345678901234567890','-0.25'],['-10000000','9999999.5','0.5'],
  ['9','-0000000005'],['-0000000000000012','00000000000000000003.5'],['0000000000.000']]){
  if(sum(values)!==refSum(values)){bad++;console.error('sum edge',JSON.stringify(values));}
}
check('limb summation equals the BigInt sum on 4,005 lists',bad===0);

// The 4,096-character limit is checked after every value, on the total at the scale reached
// so far, its sign included, as ExactDecimal::sum checks its string.
const L='1'+digits(4089);
check('a zero that widens the total past 4,096 characters is the limit',sum([L,'0.0000000'])===null);
check('... and one that keeps it at 4,096 is not',sum([L,'0.000000'])===refSum([L,'0.000000']));
check('a negative total counts its sign against the limit',sum(['-'+'9'.repeat(4095),'-1'])===null&&sum(['9'.repeat(4095),'1'])==='1'+'0'.repeat(4095));
check('a total over the limit part way is the limit even if it comes back',sum(['9'.repeat(4096),'9'.repeat(4096),'-'+'9'.repeat(4096)])===null);
check('a value over 4,096 characters is the limit',sum(['1'.repeat(4097)])===null);
check('leading zeros do not count against the limit',sum(['00000000'+'9'.repeat(4088)])==='9'.repeat(4088));
check('a value that is not a decimal stops the sum',sum(['1','2a'])===null&&sum(['1',{}])===null);

bad=0;
for(let i=0;i<3000;i++){
  const a=number(i%100===0?2000:60),b=number(i%100===1?2000:(i%3?7:40));
  if(multiply(a,b)!==refMultiply(a,b)&&bad++<3)console.error('multiply',a,b);
}
for(const a of ['9999999','10000000','99999999999999','100000000000000','9'.repeat(2048)])for(const b of ['9999999','10000000','-1','9'.repeat(2048)]){
  if(multiply(a,b)!==refMultiply(a,b)){bad++;console.error('multiply edge',a.length,b.length);}
}
check('limb multiplication equals the BigInt product on 3,020 pairs',bad===0);
check('multiplication keeps decimal scale and sign',multiply('-0.25','0.4')==='-0.1'&&multiply('12.50','8')==='100'&&multiply('0.0','-5')==='0');
check('multiplication refuses operands over 4,096 digits together',multiply('9'.repeat(2049),'9'.repeat(2048))===null);

// ---- Exact rationals (arithmetic in a condition), against BigInt fractions ----
// QRID_ratOf / QRID_ratArith / QRID_ratCompare / QRID_decimalCompare, twins of
// ExactDecimal::rational / arith / ratCompare / compare; tests/exact_rational_php.php
// holds the PHP side to the same table and its own digit-at-a-time reference.
const {rational,arith,ratCompare,compare}=window.INSPIREUniversalValidator.exactDecimal;
const R=v=>rational(v);
/* A BigInt fraction [n, d], d > 0, of a canonical decimal. */
function frac(v){const p=parse(v);return [p.big,10n**BigInt(p.scale)];}
function refArith(op,x,y){
  const [a,b]=x;if(op==='neg')return [-a,b];if(op==='abs')return [a<0n?-a:a,b];
  const [c,d]=y;
  if(op==='+')return [a*d+c*b,b*d];if(op==='-')return [a*d-c*b,b*d];if(op==='*')return [a*c,b*d];
  if(c===0n)return null;return c<0n?[-a*d,b*-c]:[a*d,b*c];
}
/* The BigInt fraction of a rational the engine returned. */
function ofRat(r){const n=frac(r.numerator),d=frac(r.denominator);return [n[0]*d[1],n[1]*d[0]];}
const sameFrac=(x,y)=>x[0]*y[1]===y[0]*x[1];
const canonical=v=>typeof v==='string'&&v===refSum([v])&&!/^\+/.test(v);
const sign=v=>v<0n?-1:(v>0n?1:0);

check('rational: a decimal is itself over 1, canonical',JSON.stringify(R(' +007.50 '))===JSON.stringify({state:'ok',numerator:'7.5',denominator:'1'}));
check('rational: text and objects are invalid, past 4,096 characters is the limit',
  R('1e3').state==='invalid'&&R('x').state==='invalid'&&R({}).state==='invalid'&&R('1'.repeat(4097)).state==='limit');
// The table of tests/exact_rational_php.php: the same canonical strings in both runtimes.
const T=(op,a,b)=>{const r=arith(op,R(a),b===undefined?null:R(b));return r.state==='ok'?r.numerator+'/'+r.denominator:r.state;};
for(const [op,a,b,want] of [
  ['+','0.1','0.2','0.3/1'],['-','5','7.25','-2.25/1'],['*','-0.25','0.4','-0.1/1'],['/','1','3','1/3'],
  ['/','-1','-2','1/2'],['/','1','-4','-1/4'],['/','2.5','0.5','2.5/0.5'],['/','0','-3','0/3'],['/','7','0','none'],['/','7','-0.000','none'],
  ['neg','0',undefined,'0/1'],['neg','-3.5',undefined,'3.5/1'],['abs','-3.5',undefined,'3.5/1'],['abs','4',undefined,'4/1']
]){const got=T(op,a,b);check('rational table: '+a+' '+op+' '+(b===undefined?'':b)+' = '+want+' (got '+got+')',got===want);}
{
  const third=arith('/',R('1'),R('3'));
  check('rational: 1/3 * 3 is exactly 1',ratCompare(arith('*',third,R('3')),R('1'))===0);
  check('rational: 1/3 + 1/3 + 1/3 is exactly 1',ratCompare(arith('+',arith('+',third,third),third),R('1'))===0);
  check('rational: 0.1 + 0.2 is 0.3, not 0.30000000000000004',ratCompare(arith('+',R('0.1'),R('0.2')),R('0.3'))===0);
  check('rational: 2/3 is above 0.6666666666666666',ratCompare(arith('/',R('2'),R('3')),R('0.6666666666666666'))===1);
  check('rational: -1/2 is below -1/3 (the denominator sign is kept positive)',ratCompare(arith('/',R('1'),R('-2')),arith('/',R('-1'),R('3')))===-1);
  check('decimal compare: -0 and 0.00 are equal, 10 is above 9.99, -10 below -9.99',
    compare('-0','0.00')===0&&compare('10','9.99')===1&&compare('-10','-9.99')===-1&&compare('0.5','.5')===0&&compare('1.10','1.1')===0);
  const L='9'.repeat(2048);
  check('rational: a product past 4,096 digits is the limit, not a wrong answer',arith('*',R(L),R(L+'9')).state==='limit');
  check('rational: a sum past 4,096 digits is the limit',arith('+',R('9'.repeat(4096)),R('1')).state==='limit');
  check('rational: a comparison whose cross product passes 4,096 digits has no answer',
    ratCompare(arith('/',R(L),R('3')),arith('/',R('1'),R(L+'7')))===null);
}
// Random chains of operations against BigInt fractions.
{
  /* xorshift32: the low bits of rr() above repeat too soon to vary chain lengths */
  let xs=20261125;
  const rr=max=>{xs^=xs<<13;xs^=xs>>>17;xs^=xs<<5;return (xs>>>0)%max;};
  const num=maxLen=>{let v='';const len=1+rr(maxLen);for(let k=0;k<len;k++)v+=String(rr(10));if(rr(2)){v+='.';for(let k=rr(12);k>=0;k--)v+=String(rr(10));}
    if(rr(3)===0)v=(rr(3)?'-':'+')+v;return v;};
  let bad=0,ops=0,limits=0,nones=0;
  const OPS=['+','-','*','/','neg','abs'];
  for(let i=0;i<3000;i++){
    let x=R(num(rr(4)?12:60)),fx=frac(x.numerator);
    for(let k=1+rr(8);k>0;k--){
      const op=OPS[rr(OPS.length)];const yv=rr(7)===0?(rr(2)?'0':'-0.00'):num(rr(4)?10:40);const y=R(yv);
      const got=arith(op,x,op==='neg'||op==='abs'?null:y),want=refArith(op,fx,op==='neg'||op==='abs'?null:frac(y.numerator));
      ops++;
      if(want===null){if(got.state!=='none'&&bad++<3)console.error('rational none',op,x,yv);nones++;break;}
      if(got.state==='limit'){limits++;break;}
      if(got.state!=='ok'||!sameFrac(ofRat(got),want)||!canonical(got.numerator)||!canonical(got.denominator)||frac(got.denominator)[0]<=0n){
        if(bad++<3)console.error('rational',op,JSON.stringify(x),yv,JSON.stringify(got));break;
      }
      const z=R(num(12)),c=ratCompare(got,z),w=sign(want[0]*frac(z.numerator)[1]-frac(z.numerator)[0]*want[1]);
      if(c!==null&&c!==w&&bad++<3)console.error('ratCompare',JSON.stringify(got),z.numerator,c,w);
      x=got;fx=want;
    }
  }
  check('rational chains equal BigInt fractions on '+ops+' operations ('+nones+' divisions by zero, '+limits+' limits)',bad===0&&ops>10000&&nones>100);
  bad=0;
  for(let i=0;i<4000;i++){
    const a=num(rr(3)?20:90),b=rr(5)===0?a:num(rr(3)?20:90),pa=frac(refSum([a])),pb=frac(refSum([b]));
    if(compare(refSum([a]),refSum([b]))!==sign(pa[0]*pb[1]-pb[0]*pa[1])&&bad++<3)console.error('compare',a,b);
  }
  check('decimal compare equals the BigInt order on 4,000 pairs',bad===0);
}

// Linear time: before P6 these took 5 s each.
const long=[];for(let i=0;i<700;i++)long.push(digits(4000)+'.'+digits(90));
let t=Date.now();const total=sum(long);const sumMs=Date.now()-t;
check('700 values of 4,090 digits sum exactly',total===refSum(long));
const u='7'+digits(2047),w='3'+digits(2047);
t=Date.now();const product=multiply(u,w);const mulMs=Date.now()-t;
check('two 2,048-digit values multiply exactly',product===refMultiply(u,w));
check('and both in well under a second (got '+sumMs+' ms and '+mulMs+' ms)',sumMs<1000&&mulMs<1000);
console.log(`exact_decimal_js: ${n} checks, 0 failures`);
