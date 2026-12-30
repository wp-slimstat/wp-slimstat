const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const text=fs.readFileSync(`${__dirname}/adapters/zest-wp-consent.php`,'utf8');
const source=text.split("<<<'JS'\n")[1].split('\nJS')[0];
let proof=null;const events={},sent=[];
const env=vm.createContext({window:{Zest:{getConsentProof:()=>proof},wp_set_consent:(...args)=>sent.push(args)},document:{addEventListener:(name,fn)=>events[name]=fn,dispatchEvent(){}},CustomEvent:class{},Date});
vm.runInContext(source,env);
assert.deepEqual(sent.splice(0),[['statistics','deny'],['statistics-anonymous','deny']]);
for(const event of ['zest:ready','zest:consent','zest:reject','zest:change']){
 for(const analytics of [true,false,'true',null]){
  proof={version:'1.0',timestamp:Date.now(),categories:{analytics}};events[event]();
  assert.deepEqual(sent.splice(0),[['statistics',analytics===true?'allow':'deny'],['statistics-anonymous',analytics===true?'allow':'deny']]);
 }
}
for(const value of [null,{categories:{analytics:true}}, {version:'1.0',timestamp:0,categories:{analytics:true}}, {version:'1.0',timestamp:String(Date.now()),categories:{analytics:true}}]) {
 proof=value;events['zest:change']();assert(sent.splice(0).every(pair=>pair[1]==='deny'));
}
delete env.window.Zest;events['zest:ready']();assert(sent.splice(0).every(pair=>pair[1]==='deny'));
console.log('PASS: Zest events map only saved analytics choices; missing engine and invalid choices deny');
