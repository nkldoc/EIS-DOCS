// Exercise the bundled PDF.js parser with an in-memory 500-page PDF (>20 MB).
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const pdfjs=require('../app/public/js/pdf.min.js');
pdfjs.GlobalWorkerOptions.workerSrc=require.resolve('../app/public/js/pdf.worker.min.js');
const pageCount=500,parts=[Buffer.from('%PDF-1.7\n')],offsets=[0];
let length=parts[0].length;
function object(id,body){offsets[id]=length;const buffer=Buffer.concat([Buffer.from(`${id} 0 obj\n`),Buffer.isBuffer(body)?body:Buffer.from(body),Buffer.from('\nendobj\n')]);parts.push(buffer);length+=buffer.length;}
object(1,'<< /Type /Catalog /Pages 2 0 R >>');
object(2,`<< /Type /Pages /Count ${pageCount} /Kids [${Array.from({length:pageCount},(_,i)=>`${3+i*2} 0 R`).join(' ')}] >>`);
const content=Buffer.from('0 0 m 100 100 l S\n'.repeat(2600));
for(let i=0;i<pageCount;i++){
  object(3+i*2,`<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ${i===pageCount-1?'842 595':'595 842'}] /Resources << >> /Contents ${4+i*2} 0 R >>`);
  object(4+i*2,Buffer.concat([Buffer.from(`<< /Length ${content.length} >>\nstream\n`),content,Buffer.from('endstream')]));
}
const xref=length;
parts.push(Buffer.from(`xref\n0 ${offsets.length}\n0000000000 65535 f \n${offsets.slice(1).map(offset=>String(offset).padStart(10,'0')+' 00000 n \n').join('')}trailer\n<< /Size ${offsets.length} /Root 1 0 R >>\nstartxref\n${xref}\n%%EOF`));
const fixture=Buffer.concat(parts);
assert.ok(fixture.length>20*1024*1024);
(async()=>{
  const task=pdfjs.getDocument({data:new Uint8Array(fixture),isEvalSupported:false});
  try{
    const pdf=await task.promise;assert.equal(pdf.numPages,pageCount);
    const first=await pdf.getPage(1),last=await pdf.getPage(pageCount);
    assert.equal(first.getViewport({scale:1}).width,595);
    assert.equal(last.getViewport({scale:1}).width,842);
    assert.ok((await first.getOperatorList()).fnArray.length>0);
    const html=fs.readFileSync(`${__dirname}/../app/public/docMain/layout.html`,'utf8');
    const start=html.indexOf('                async function cachePdfPageSizes(');
    let yields=0;
    const context=vm.createContext({pageSizes:{},pdfLoading:{show(){}},EisPdf:{nextFrame:async()=>{yields++;await new Promise(resolve=>setImmediate(resolve));}}});
    vm.runInContext(html.slice(start,html.indexOf("                const dialog = document.getElementById('jsonDialog');",start)),context);
    await context.cachePdfPageSizes(pdf);
    assert.equal(Object.keys(context.pageSizes).length,pageCount);
    assert.equal(context.pageSizes[500].displayHeight,595);
    assert.ok(yields>=25,'Long metadata scans must yield to the UI');
    console.log(`PASS: actual PDF.js parses ${(fixture.length/1048576).toFixed(1)} MB / 500 pages, drawing operators, mixed sizes and responsive metadata scan`);
  }finally{await task.destroy();}
})().catch(error=>{console.error(error);process.exitCode=1;});
