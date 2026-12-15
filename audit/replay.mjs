import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync,writeFileSync,rmSync,existsSync} from 'node:fs';
import {createHash} from 'node:crypto';
const read=p=>readFileSync(p,'utf8');
const results=JSON.parse(read('audit/results.json'));
const patches=JSON.parse(read('audit/patches.json'));
const root='.trials';
assert(!existsSync(root),'Move existing .trials out of the way before replay');
await import('./verify.mjs');
await import('./setup.mjs');
try {
    const runs=JSON.parse(read(`${root}/key.json`));
    for (const row of runs.log) {
        const saved=results.log.find(x=>x.arm===row.arm&&!x.used);
        saved.used=true;
        assert.equal(row.nonText,saved.nonText);
        const cwd=`${root}/${row.i}`;
        const patch=patches[saved.label];
        assert.equal(createHash('sha256').update(patch).digest('hex'),saved.patch);
        execFileSync('git',['apply','-'],{cwd,input:patch});
        writeFileSync(`${cwd}/.git/reads`,saved.reads.join('\n')+'\n');
        saved.replayIndex=row.i;
    }
    await import('./probe.mjs');
    for(const row of JSON.parse(read(`${root}/results.json`)).log){
        const saved=results.log.find(x=>x.replayIndex===row.i);
        assert.equal(row.bundle,saved.bundle);
        assert.equal(row.patch,saved.patch);
        assert.deepEqual(row.tests,saved.tests);
        const cwd=`${root}/${row.i}`;
        writeFileSync(`${cwd}/tests/js/repaired.test.mjs`,read('tests/js/traffic-filters.test.mjs'),{flag:'wx'});
        execFileSync(process.execPath,['--test','tests/js/repaired.test.mjs'],{cwd});
    }
    console.log('Reproduced 9 patches, bundles, automated scores and repaired fixture passes. Read logs and human-readable judge scores are historical inputs.');
} finally {
    rmSync(root,{recursive:true,force:true});
}
