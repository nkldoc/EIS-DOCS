const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const root=`${__dirname}/../app/public/docMain`;
const context=vm.createContext({window:{},requestAnimationFrame:fn=>setTimeout(fn,0),setTimeout,Blob});
vm.runInContext(fs.readFileSync(`${root}/pdf-performance.js`,'utf8'),context);
const api=context.window.EisPdf;
const delay=ms=>new Promise(resolve=>setTimeout(resolve,ms));
async function until(test){for(let i=0;i<200;i++){if(test())return;await delay(5);}throw new Error('Timed out waiting for PDF test');}
class Element {
  constructor(tag='div'){this.tag=tag;this.children=[];this.dataset={};this.style={};this.attrs={};this.events={};this.hidden=false;this.scrollTop=0;this.offsetTop=0;this.width=0;this.height=0;this.flags=new Set();this.classList={toggle:(name,value)=>value?this.flags.add(name):this.flags.delete(name)};}
  setAttribute(key,value){this.attrs[key]=value;}
  addEventListener(name,handler){this.events[name]=handler;}
  appendChild(child){child.parent=this;this.children.push(child);}
  replaceChildren(...children){this.children=[];children.forEach(child=>this.appendChild(child));}
  querySelectorAll(selector){return this.children.flatMap(child=>[...(selector.startsWith('.')?child.className===selector.slice(1):child.tag===selector)?[child]:[],...child.querySelectorAll(selector)]);}
  querySelector(selector){return this.querySelectorAll(selector)[0]||null;}
  append(...children){children.forEach(child=>this.appendChild(child));}
  remove(){if(this.parent)this.parent.children=this.parent.children.filter(child=>child!==this);}
  getContext(){return {};}
  get clientWidth(){if(this.tag==='main')return 1000;if(this.parent?.flags.has('grid'))return 180;return parseFloat(this.style.width)||1000;}
  getBoundingClientRect(){
    if(this.tag==='main')return {top:0,bottom:600,height:600};
    const index=Number(this.dataset.page)-1;
    const grid=this.parent?.flags.has('grid');const height=grid?275:parseFloat(this.style.height)||1400;
    const top=(grid?Math.floor(index/5)*291:index*(height+12))-(this.parent?.scrollTop||0);
    this.offsetTop=top+(this.parent?.scrollTop||0);
    return {top,bottom:top+height,height};
  }
}
(async()=>{
  for(const [width,height,dpr,budget] of [[20000,30000,3,4000000],[595,842,3,250000],[1,100000,2,4000000]]){
    const ratio=api.canvasRatio(width,height,dpr,budget);
    assert.ok(width*height*ratio*ratio<=budget+1);assert.ok(Math.max(width,height)*ratio<=8192);
  }
  let active=0,max=0;
  const queue=api.createQueue(2);
  const jobs=Array.from({length:20},(_,i)=>queue.run(i,async job=>{active++;max=Math.max(max,active);await delay(2);active--;return job.isCurrent();}));
  await Promise.all(jobs);await queue.idle();assert.equal(max,2);
  let cancelled=false;
  const running=queue.run('running',async job=>{job.setCancel(()=>cancelled=true);await delay(10);return job.isCurrent();});
  const second=queue.run('second',async()=>delay(10));
  const pending=queue.run('pending',()=>{throw new Error('Cancelled job ran');});
  await delay(1);queue.clear();await Promise.all([running,second,pending]);await queue.idle();assert.equal(cancelled,true);
  const blob=await api.readBlob({headers:{get:()=>4},body:{getReader:()=>({read:async()=>chunks.shift(),releaseLock(){}})}},(loaded,total)=>progress.push([loaded,total]));
  assert.equal(blob.size,4);assert.deepEqual(progress.at(-1),[4,4]);

  const elements=new Map();const get=id=>{if(!elements.has(id))elements.set(id,new Element(id==='pages'?'main':'button'));return elements.get(id);};
  const allCanvases=[],calls=[],phases=[];let concurrent=0,peak=0;
  const document={getElementById:get,createElement:tag=>{const element=new Element(tag);if(tag==='canvas')allCanvases.push(element);return element;}};
  const pdf={numPages:500,getPage:async number=>{
    calls.push(number);
    return {getViewport:({scale})=>({width:595*scale,height:842*scale}),cleanup(){},render(){
      concurrent++;peak=Math.max(peak,concurrent);let reject,cancelled=false;
      const promise=new Promise((resolve,r)=>{reject=r;setTimeout(()=>{concurrent--;cancelled?reject(Object.assign(new Error('cancelled'),{name:'RenderingCancelledException'})):resolve();},3);});
      return {promise,cancel(){cancelled=true;}};
    }};
  }};
  const viewer=vm.createContext({
    window:{document,addEventListener(){}},document,parent:{postMessage(){}},
    location:{search:'?file=/large.pdf',href:'https://example.test/viewer',origin:'https://example.test'},
    URL,URLSearchParams,devicePixelRatio:3,requestAnimationFrame:fn=>setTimeout(fn,0),setTimeout,clearTimeout,
    pdfjsLib:{GlobalWorkerOptions:{},getDocument:()=>({promise:Promise.resolve(pdf),destroy:async()=>{}})},
    EisPdf:{...api,loading:()=>({show:message=>phases.push(message),hide:()=>phases.push('ready'),fail:message=>{throw new Error(message);}})},
  });
  vm.runInContext(fs.readFileSync(`${root}/review-pdf-viewer.js`,'utf8'),viewer);
  await until(()=>phases.includes('ready'));
  assert.equal(get('pages').children.length,500);assert.ok(calls.length<10,'First paint must not fetch all 500 pages');
  get('gridView').onclick();await until(()=>phases.filter(item=>item==='ready').length===2);await delay(100);
  assert.ok(peak<=2,'Concurrent PDF render limit exceeded');
  const firstGridCanvases=get('pages').children.flatMap(sheet=>sheet.children.filter(child=>child.tag==='canvas'));
  assert.ok(firstGridCanvases.length>1);
  get('pages').scrollTop=20000;get('pages').events.scroll();await delay(150);
  assert.ok(firstGridCanvases.every(canvas=>canvas.width===0),'Offscreen canvases must release backing storage');
  assert.ok(get('pages').children.filter(sheet=>sheet.querySelector('canvas')).length<=36);
  get('singleView').onclick();get('gridView').onclick();await delay(150);
  assert.ok(peak<=2);assert.ok(allCanvases.every(canvas=>canvas.width*canvas.height<=2006000),'Canvas pixel budget exceeded');
  await until(()=>concurrent===0);
  peak=0;
  const layoutHtml=fs.readFileSync(`${root}/layout.html`,'utf8');
  let observer,selectedPage,editorPage;
  const grid=new Element(),layoutQueue=api.createQueue(2);
  const layoutContext=vm.createContext({
    document,documentPdf:pdf,pageGrid:grid,page:new Element(),stage:new Element(),
    pageSizes:{},fields:[],totalPages:500,currentPage:1,coords:{},singleViewBtn:new Element(),gridViewBtn:new Element(),
    thumbnailQueue:layoutQueue,EisPdf:api,window:{devicePixelRatio:3},fitPdfToStage(){},showPage:page=>selectedPage=page,
    bookmarkPage:new Element(),updatePageNavigation(){},syncStageBookmarkEditor:()=>editorPage=layoutContext.currentPage,
    IntersectionObserver:class{constructor(callback){this.callback=callback;this.cards=[];observer=this;}observe(card){this.cards.push(card);}disconnect(){}},
  });
  const gridStart=layoutHtml.indexOf('                let gridObserver = null;');
  vm.runInContext(layoutHtml.slice(gridStart,layoutHtml.indexOf("                singleViewBtn.addEventListener",gridStart)),layoutContext);
  layoutContext.showGridView();assert.equal(observer.cards.length,500);
  observer.callback(observer.cards.slice(0,12).map(target=>({target,isIntersecting:true})));
  await layoutQueue.idle();assert.ok(peak<=2);
  assert.ok(observer.cards.slice(0,12).every(card=>card.dataset.rendered==='1'));
  observer.callback(observer.cards.slice(0,12).map(target=>({target,isIntersecting:false})));
  assert.ok(observer.cards.slice(0,12).every(card=>card.querySelector('canvas').width===0));
  observer.cards[17].events.click();
  assert.equal(selectedPage,18);assert.equal(editorPage,18);assert.equal(layoutContext.bookmarkPage.value,18);
  layoutContext.showSingleView();await layoutQueue.idle();
  console.log('PASS: bounded queues/cancellation, pixel budgets, streamed progress, 500-page first paint, review/layout grid eviction and rapid switches');
})().catch(error=>{console.error(error);process.exitCode=1;});
const chunks=[{value:new Uint8Array([1,2]),done:false},{value:new Uint8Array([3,4]),done:false},{done:true}],progress=[];
