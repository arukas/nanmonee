import { execFileSync as run } from 'node:child_process';
import { randomInt, createHash } from 'node:crypto';
import { mkdirSync, readFileSync, writeFileSync, rmSync } from 'node:fs';
import { resolve } from 'node:path';
const raw = readFileSync('audit/preregister.json');
const {base, minimal} = JSON.parse(raw);
const sha = createHash('sha256').update(raw).digest('hex');
const dir = resolve('.trials');
mkdirSync(dir);
writeFileSync(resolve(dir,'view.mjs'),readFileSync('audit/view.mjs'));
const arms = [...'AAABBBCCC'];
for (let i=8;i;i--) { const j=randomInt(i+1); [arms[i],arms[j]]=[arms[j],arms[i]]; }
const log=[];
const archive=run('git',['archive',base],{maxBuffer:128*1024*1024});
for (const [i,arm] of arms.entries()) {
    const cwd=resolve(dir,String(i+1)); mkdirSync(cwd);
    const git=(...args)=>run('git',args,{cwd,encoding:'utf8'}).trim();
    run('tar',['-xf','-'],{cwd,input:archive});
    git('init','-q');
    const docs=run('git',['ls-tree','-r','--name-only',base],{encoding:'utf8'}).split('\n').filter(p=>p.endsWith('.md'));
    if (arm!=='A') {
        const domain=readFileSync(resolve(cwd,'AGENTS.md'),'utf8').split('\n').filter(l=>/^- 节点(协议范围|接入遵循)/.test(l));
        for(const name of docs) if (name!=='AGENTS.md' && !(arm==='B' && ['DESIGN.md','docs/modules/traffic-history.md'].includes(name))) rmSync(resolve(cwd,name));
        writeFileSync(resolve(cwd,'AGENTS.md'),minimal+(arm==='B'?domain.join('\n')+'\n':''));
    }
    git('add','-f','.'); git('-c','user.name=Trial','-c','user.email=trial@example.invalid','commit','-qm',sha);
    if(git('status','--porcelain')) throw Error('dirty');
    const tree=git('ls-tree','-r','HEAD').split('\n').filter(l=>!l.endsWith('.md')).join('\n');
    log.push({i:i+1,arm,commit:git('rev-parse','HEAD'),nonText:createHash('sha256').update(tree).digest('hex')});
}
if(new Set(log.map(x=>x.nonText)).size!==1) throw Error('code mismatch');
writeFileSync(resolve(dir,'key.json'),JSON.stringify({sha,log})); console.log(sha,log[0].nonText);
