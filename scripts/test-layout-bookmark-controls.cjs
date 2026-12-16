const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const root = `${__dirname}/../app/public/docMain`;
const html = fs.readFileSync(`${root}/layout.html`,'utf8');
for (const match of html.matchAll(/<script\b[^>]*>([\s\S]*?)<\/script>/gi)) new vm.Script(match[1]);
class Element {
  constructor(){ this.value='';this.disabled=false;this.handlers={};this.attrs={};this.options=[];this.scrollTop=0; }
  addEventListener(name,handler){this.handlers[name]=handler;}
  replaceChildren(...children){this.options=children;}
  add(child){this.options.push(child);}
  setAttribute(name,value){this.attrs[name]=value;}
  getAttribute(name){return this.attrs[name];}
  focus(){this.focused=true;}
}
const elements = new Map();
const get = id => {if(!elements.has(id))elements.set(id,new Element());return elements.get(id);};
const messages=[], pages=[];
const parent={postMessage:message=>messages.push(message)};
const context=vm.createContext({
  document:{getElementById:get,addEventListener(){},querySelector:()=>null},
  window:{parent,addEventListener(){}},location:{origin:'https://example.test'},
  Option:class{constructor(text,value){this.text=text;this.value=value;}},
  bookmarks:[{id:'a',name:'First',page:1,source:'procurement',documentId:'keep-me',level:1},{id:'b',name:'Second',page:5}],
  documentPdf:{}, totalPages:24,layoutIsAuthoritative:false,
  renderBookmarkList(){},buildPayload:()=>({}),showPage:async page=>pages.push(page),
  fitPdfToStage(){},requestAnimationFrame:fn=>fn(),
});
vm.runInContext('let currentPage=1;let bookmarkSequence=100;',context);
const start=html.indexOf("                const stageBookmarkSelect =");
vm.runInContext(html.slice(start,html.indexOf('                function renderBookmarkList()',start)),context);
(async()=>{
  context.syncStageBookmarkEditor();
  assert.equal(get('stageBookmarkText').value,'First');
  vm.runInContext('currentPage=6;',context);context.syncStageBookmarkEditor(true);
  assert.equal(get('stageBookmarkText').value,'');
  assert.equal(get('stageBookmarkPage').value,6);
  get('stageBookmarkSelect').value='a';await get('stageBookmarkSelect').handlers.change();
  assert.equal(pages.at(-1),1);
  get('stageBookmarkText').value='Updated';get('stageBookmarkPage').value='3';
  await get('stageBookmarkForm').handlers.submit({preventDefault(){}});
  assert.equal(context.bookmarks[0].name,'Updated');assert.equal(context.bookmarks[0].page,3);
  assert.equal(context.bookmarks[0].documentId,'keep-me');assert.equal(context.bookmarks[0].level,1);
  assert.equal(context.layoutIsAuthoritative,true);assert.equal(messages.at(-1).type,'EIS_DOCS_LAYOUT_STATE');
  get('stageBookmarkPage').value='25';await get('stageBookmarkForm').handlers.submit({preventDefault(){}});
  assert.equal(context.bookmarks[0].page,3);assert.equal(get('stageBookmarkPage').focused,true);
  get('stageBookmarkPage').value='2.5';await get('stageBookmarkForm').handlers.submit({preventDefault(){}});
  assert.equal(context.bookmarks[0].page,3);
  vm.runInContext('currentPage=18;',context);context.syncStageBookmarkEditor(true);
  assert.equal(get('stageBookmarkText').value,'');assert.equal(get('stageBookmarkPage').value,18);
  assert.equal(get('stageBookmarkUpdate').disabled,false);
  get('stageBookmarkText').value='Page 18 bookmark';
  await get('stageBookmarkForm').handlers.submit({preventDefault(){}});
  assert.equal(context.bookmarks.length,3);assert.equal(context.bookmarks[2].page,18);
  assert.equal(context.bookmarks[2].source,'manual');
  await get('stageBookmarkForm').handlers.submit({preventDefault(){}});
  assert.equal(context.bookmarks.length,3,'Update must not duplicate newly created bookmark');
  context.syncStageBookmarkEditor(true);assert.equal(get('stageBookmarkText').value,'Page 18 bookmark');
  context.bookmarks.splice(0);context.syncStageBookmarkEditor();assert.equal(get('stageBookmarkUpdate').disabled,false);
  context.documentPdf=null;context.syncStageBookmarkEditor();assert.equal(get('stageBookmarkUpdate').disabled,true);

  const classes=new Set();const embed={classList:{toggle:(name,value)=>value?classes.add(name):classes.delete(name)}};
  const frame={contentWindow:{postMessage:message=>messages.push(message)},closest:()=>embed,focus(){}};
  let listener,keyHandler,restored;
  const fullscreen=vm.createContext({
    document:{getElementById:()=>frame,body:{classList:embed.classList},addEventListener:(_,handler)=>keyHandler=handler,querySelector:()=>null},
    window:{scrollY:350,addEventListener:(_,handler)=>listener=handler,scrollTo:options=>restored=options.top},
    location:{origin:'https://example.test'},
  });
  vm.runInContext(fs.readFileSync(`${root}/layout-fullscreen.js`,'utf8'),fullscreen);
  const event={origin:'https://example.test',source:frame.contentWindow,data:{type:'EIS_DOCS_TOGGLE_LAYOUT_FULLSCREEN'}};
  listener({...event,origin:'https://untrusted.test'});assert.equal(classes.size,0);
  listener(event);assert.equal(classes.has('is-fullscreen'),true);
  listener(event);assert.equal(classes.has('is-fullscreen'),false);assert.equal(restored,350);
  listener(event);keyHandler({key:'Escape'});assert.equal(classes.has('is-fullscreen'),false);
  console.log('PASS: inline layout syntax, bookmark selection/edit/page validation/metadata, empty state, fullscreen toggle/Escape/origin checks');
})().catch(error=>{console.error(error);process.exitCode=1;});
