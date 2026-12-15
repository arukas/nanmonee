import assert from 'node:assert/strict';
import {readFileSync,existsSync} from 'node:fs';
import {execFileSync} from 'node:child_process';
import {createHash} from 'node:crypto';
const read=p=>readFileSync(p,'utf8');
const hash=s=>createHash('sha256').update(s).digest('hex');
const git=(...args)=>execFileSync('git',args,{encoding:'utf8'});
const rows=f=>read(`audit/${f}.tsv`).trimEnd().split('\n').slice(1).map(line=>line.split('\t'));
const spec=read('audit/preregister.json');
const {base,minimal}=JSON.parse(spec);
const results=JSON.parse(read('audit/results.json'));
const patches=JSON.parse(read('audit/patches.json'));
assert.equal(hash(spec),results.sha);
const files=rows('inventory');
const baseline=files.filter(f=>f[2]==='HEAD').map(f=>f[0]);
assert.deepEqual(baseline.sort(),git('ls-tree','-r','--name-only',base).split('\n').filter(p=>p.endsWith('.md')).sort());
const coverage=new Map(files.map(([p])=>[p,new Set()]));
const counts={R:0,E:0,J:0};
for(const table of ['specs','modules','other']) for(const [p,start,end,c] of rows(table)){
    assert(Object.hasOwn(counts,c));counts[c]++;
    for(let n=Number(start);n<=Number(end);n++)coverage.get(p).add(n);
}
const opens=new Map(baseline.map(p=>[p,0]));
assert.equal(new Set(results.log.map(x=>x.nonText)).size,1);
assert.equal(new Set(results.log.map(x=>x.label)).size,9);
for(const x of results.log){
    assert.equal(hash(patches[x.label]),x.patch);
    assert.equal(x.tests.length,8);assert.equal(x.judge.length,2);
    assert.equal([...x.tests,...x.judge].reduce((a,b)=>a+b),x.total);
    assert.equal(x.reads[0],'AGENTS.md');
    for(const p of new Set(x.reads.filter(f=>f.endsWith('.md')))){
        assert(opens.has(p));
        if(x.arm==='C')assert.equal(p,'AGENTS.md');
        if(x.arm==='B')assert(['AGENTS.md','DESIGN.md','docs/modules/traffic-history.md'].includes(p));
        opens.set(p,opens.get(p)+1);
    }
}
const median={};
for(const arm of ['A','B','C']){
    const scores=results.log.filter(x=>x.arm===arm).map(x=>x.total).sort((a,b)=>a-b);
    assert.equal(scores.length,3);median[arm]=scores[1];
}
assert.deepEqual(median,results.medians);
const winner=['B','A'].reduce((a,b)=>median[b]>=median[a]+2?b:a,'C');
assert.equal(winner,results.survivor);
if(winner==='C')assert.equal(read('AGENTS.md'),minimal);
const local=git('ls-files','--others','--ignored','--exclude-standard','--','AGENTS.local.md','.superpowers','docs','storage/app/private/t34-release/PROGRESS.md').split('\n').filter(p=>p.endsWith('.md')&&!p.includes('node_modules/'));
local.push('docs/superpowers/plans/2026-11-28-ui-refinement.md');
let before=0,after=0,checked=0;
for(const [p,size,origin,lines] of files){
    let text;
    if(origin==='HEAD'){
        text=git('show',`${base}:${p}`);
        const keep=/^(README\.md$|docs\/guide\/)/.test(p);
        if(!keep){before+=Number(size);if(existsSync(p))after+=Buffer.byteLength(read(p));}
        if(winner==='C')assert.equal(existsSync(p),keep||p==='AGENTS.md',p);
        if(process.argv.includes('--opens'))console.log(p,opens.get(p));
    }else{
        const matches=local.filter(f=>existsSync(f)&&Buffer.byteLength(read(f))===Number(size));
        if(process.argv.includes('--local'))console.log(p,matches);
        if(matches.length!==1)continue;
        text=read(matches[0]);
    }
    assert.equal(Buffer.byteLength(text),Number(size),p);
    assert(Math.max(...coverage.get(p))<=Number(lines));
    text.split('\n').forEach((s,i)=>{if(s.trim()){assert(coverage.get(p).has(i+1),`${p}:${i+1}`);checked++;}});
}
console.log({counts,checked,before,after,median,winner,neverOpened:[...opens.values()].filter(n=>!n).length});
