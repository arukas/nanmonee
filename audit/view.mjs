import {appendFileSync,readFileSync} from 'node:fs';
import {execFileSync} from 'node:child_process';
const names=execFileSync('git',['ls-files'],{encoding:'utf8'}).trim().split('\n');
for(const name of process.argv.slice(2)){
 if(name==='list') console.log(names.filter(x=>x.endsWith('.md')).join('\n'));
 else if(names.includes(name)) console.log(readFileSync(name,'utf8'));
 else throw Error('no such file');
 appendFileSync('.git/reads',name+'\n');
}
