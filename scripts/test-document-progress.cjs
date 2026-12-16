// Execute the aggregate SQL with standard SQLite operations; SQL Server itself is not contacted.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const {spawnSync} = require('node:child_process');
const source = fs.readFileSync(`${__dirname}/../app/public/docMain/documents.php`,'utf8');
const start = source.indexOf('    SELECT COUNT(*) AS signer_count, COALESCE(SUM(units.is_done), 0) AS signed_count');
assert.ok(start > 0);
const query = source.slice(start,source.indexOf('\n) progress',start)).replace('h.docs_id','?');
const row = (user,review=1,sign=0,approve=0,status='PENDING',decision=null) => [1,user,review,sign,approve,status,decision];
const repeated = Array.from({length:30},(_,index)=>row(`user-${Math.floor(index/6)}`));
const cases = [
  {rows:repeated, expected:[5,0]},
  {rows:repeated.map((r,i)=>i===0?[...r.slice(0,5),'DONE',null]:r),expected:[5,0]},
  {rows:repeated.map((r,i)=>i<6?[...r.slice(0,5),'DONE',null]:r),expected:[5,1]},
  {rows:[...repeated,row('user-0',1,1)],expected:[6,0]},
  {rows:repeated.map(r=>[...r.slice(0,5),'DONE',null]),expected:[5,5]},
  {rows:[row('a',1,0,0,'DONE','REJECT')],expected:[1,0]},
  {rows:[row('a',null,null,null),row('a',0,0,0)],expected:[1,0]},
  {rows:[],expected:[0,0]},
];
const python = `import sys,json,sqlite3
job=json.load(sys.stdin)
db=sqlite3.connect(':memory:')
db.execute("ATTACH DATABASE ':memory:' AS dbo")
db.execute('CREATE TABLE dbo.DOCS_DTL(docs_id int,user_id text,review_action int,sign_action int,approve_action int,sign_status text,decision text)')
out=[]
for case in job['cases']:
 db.execute('DELETE FROM dbo.DOCS_DTL')
 db.executemany('INSERT INTO dbo.DOCS_DTL VALUES (?,?,?,?,?,?,?)',case['rows'])
 out.append(list(db.execute(job['query'],[1]).fetchone()))
print(json.dumps(out))`;
const result=spawnSync('python',['-c',python],{input:JSON.stringify({query,cases}),encoding:'utf8'});
assert.equal(result.status,0,result.stderr);
assert.deepEqual(JSON.parse(result.stdout),cases.map(item=>item.expected));
console.log('PASS: progress counts unique person/duty, complete vs partial repeated work, different duties, rejected and empty routes');
