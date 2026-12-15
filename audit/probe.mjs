import assert from 'node:assert/strict';
import vm from 'node:vm';
import {execFileSync,spawnSync} from 'node:child_process';
import {readFileSync,writeFileSync,mkdirSync,unlinkSync} from 'node:fs';
import {createHash,randomBytes} from 'node:crypto';
const hash=s=>createHash('sha256').update(s).digest('hex');
const read=p=>readFileSync(p,'utf8');
const root='.trials';
const data=JSON.parse(read(`${root}/key.json`));
assert.equal(hash(read('audit/preregister.json')),data.sha);
mkdirSync(`${root}/blind`);
const test='tests/js/traffic-filters.test.mjs';
function ui(source,mode='normal') {
    let change, submitted=0;
    const select={value:'month',addEventListener(k,fn){if(k==='change')change=fn;}};
    const groups=['month','custom'].map((kind,i)=>{
        const controls=['input','textarea','select'].map((tag,j)=>({tag,disabled:j===2,value:`${i}-${j}`}));
        if(mode==='empty'&&i===1) controls.length=0;
        return {dataset:{trafficRangeField:kind},hidden:false,controls,querySelectorAll:q=>controls.filter(c=>q.includes(c.tag)),querySelector:q=>controls.find(c=>q.includes(c.tag))??null};
    });
    const form={querySelector:q=>q==='[data-traffic-range]'&&mode!=='missing'?select:null,querySelectorAll:q=>q==='[data-traffic-range-field]'?groups:[],submit(){submitted++;},requestSubmit(){submitted++;}};
    const document={querySelector:q=>q==='[data-traffic-filter-form]'?form:null,querySelectorAll:()=>[]};
    vm.runInNewContext(source,{document,navigator:{},TextEncoder,TextDecoder,Uint8Array},{timeout:1000});
    return {groups,switchTo(k){select.value=k; change();},submits:()=>submitted};
}
export function probes(src) {
    return [
        ()=>{const {groups}=ui(src); assert.deepEqual(groups.map(g=>[g.hidden,...g.controls.slice(0,2).map(c=>c.disabled)]),[[false,false,false],[true,true,true]]);},
        ()=>{const u=ui(src,'empty');assert.equal(u.groups[1].hidden,true);u.switchTo('custom');assert.equal(u.groups[1].hidden,false);},
        ()=>{const u=ui(src,'missing');for(const g of u.groups)assert.deepEqual([g.hidden,...g.controls.map(c=>c.disabled)],[false,false,false,true]);},
        ()=>{const u=ui(src);for(const k of ['custom','month','custom','month']){u.switchTo(k);for(const g of u.groups)assert.deepEqual(g.controls.map(c=>c.disabled),[k!==g.dataset.trafficRangeField,k!==g.dataset.trafficRangeField,true]);}},
        ()=>{const u=ui(src);for(let i=0;i<100;i++){const k=['custom','recent7','month'][i%3];u.switchTo(k);u.groups.forEach((g,j)=>{assert.equal(g.hidden,k!==g.dataset.trafficRangeField);g.controls.forEach((c,l)=>assert.equal(c.value,`${j}-${l}`));});}},
        ()=>{const u=ui(src);for(const k of ['custom','month','recent7'])u.switchTo(k);assert.equal(u.submits(),0);},
    ].map(fn=>{try{fn();return 1;}catch(e){console.error(e.message.slice(0,120));return 0;}});
}
for(const row of data.log){
    const cwd=`${root}/${row.i}`;
    const cmd=(bin,...args)=>execFileSync(bin,args,{cwd,encoding:'utf8',maxBuffer:8e6});
    assert.equal(cmd('git','rev-parse','HEAD').trim(),row.commit);
    assert.equal(cmd('git','status','--porcelain').trimEnd(),` M resources/js/app.js\n M ${test}`);
    row.reads=read(`${cwd}/.git/reads`).trim().split('\n');
    assert.equal(row.reads[0],'AGENTS.md');
    for(const p of row.reads)if(p!=='list')cmd('git','ls-files','--error-unmatch',p);
    const label=randomBytes(5).toString('hex');row.label=label;
    const diff=cmd('git','diff','--no-color','--no-ext-diff').replace(/^index .*\n/gm,'');
    const dest=`${root}/blind/${label}`;
    writeFileSync(dest+'.diff',diff);
    const orig='tests/js/original.mjs';
    writeFileSync(`${cwd}/${orig}`,cmd('git','show',`HEAD:${test}`),{flag:'wx'});
    row.tests=[orig,test].map(t=>{const r=spawnSync(process.execPath,['--test',t],{cwd,encoding:'utf8',timeout:20000});if(r.status!==0)console.error(r.stdout?.match(/.*(?:Error|not ok).*/g)?.slice(0,2));return Number(r.status===0);});
    unlinkSync(`${cwd}/${orig}`);
    let src='';
    try{src=cmd('npm','exec','--yes','--package=esbuild@0.25.12','--','esbuild','resources/js/app.js','--bundle','--packages=external','--legal-comments=none','--format=iife');}catch{console.error('Build failed');}
    assert(!/\.trials|^index [0-9a-f]+\.\./m.test(src+diff));
    writeFileSync(dest+'.js',src);
    row.tests.push(...(src?probes(src):Array(6).fill(0)));
    row.bundle=hash(src);row.patch=hash(diff);
}
writeFileSync(`${root}/results.json`,JSON.stringify(data,null,2));
console.log(data.log.map(x=>x.tests.join('')));
