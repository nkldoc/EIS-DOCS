(() => {
  'use strict';
  const params = new URLSearchParams(location.search);
  const pages = document.getElementById('pages'), number = document.getElementById('number'), status = document.getElementById('status');
  const loader = EisPdf.loading(), queue = EisPdf.createQueue(2), rendered = new Set(), sizes = new Map();
  let pdf, current = 1, zoom = 1, generation = 0, ticking = false, gridMode = false, sheets = [], loadingTask, layoutBuilding = false;
  function placeholder(sheet, message) {
    const label=document.createElement('span');label.className='pdf-page-placeholder';label.textContent=message;
    sheet.replaceChildren(label);
  }
  function select(page) {
    if (!pdf || !Number.isInteger(page) || page < 1 || page > pdf.numPages) return;
    current=page;number.value=page;
    parent.postMessage({type:'EIS_DOCS_REVIEW_PAGE_CHANGED',page},location.origin);
  }
  function navigate(page) {
    if (!pdf) return;
    page=Math.max(1,Math.min(pdf.numPages,Number(page)||1));
    if(gridMode){setView(false,page);return;}
    select(page);pages.scrollTop=sheets[page-1].offsetTop-pages.offsetTop-12;schedule();
  }
  function render(index) {
    if(rendered.has(index)) return Promise.resolve();
    const version=generation, sheet=sheets[index], document=pdf;
    return queue.run(index,async job=>{
      if(!job.isCurrent() || version!==generation) return;
      placeholder(sheet,'กำลังแสดงหน้า '+(index+1)+'...');
      const page=await document.getPage(index+1);
      if(!job.isCurrent() || version!==generation) return;
      const base=page.getViewport({scale:1});sizes.set(index,{width:base.width,height:base.height});
      sheet.style.aspectRatio=`${base.width} / ${base.height}`;
      if(!gridMode)sheet.style.height=`${sheet.clientWidth*base.height/base.width}px`;
      const scale=sheet.clientWidth/base.width;
      const ratio=EisPdf.canvasRatio(base.width*scale,base.height*scale,Math.min(devicePixelRatio||1,2),gridMode?250000:2000000);
      const viewport=page.getViewport({scale:scale*ratio});
      const canvas=window.document.createElement('canvas');canvas.width=Math.ceil(viewport.width);canvas.height=Math.ceil(viewport.height);
      const task=page.render({canvasContext:canvas.getContext('2d'),viewport});job.setCancel(()=>task.cancel());
      try{await task.promise;if(job.isCurrent() && version===generation){sheet.replaceChildren(canvas);rendered.add(index);}}
      finally{page.cleanup?.();}
    }).catch(error=>{
      if(version===generation && error.name!=='RenderingCancelledException'){
        placeholder(sheet,'โหลดหน้า '+(index+1)+' ไม่สำเร็จ คลิกเพื่อลองใหม่');status.textContent=error.message;
      }
    });
  }
  function update() {
    ticking=false;if(!pdf || !sheets.length || layoutBuilding)return;
    const bounds=pages.getBoundingClientRect(),near=[];let best=current,largest=-1;
    sheets.forEach((sheet,index)=>{
      const rect=sheet.getBoundingClientRect();
      const visible=Math.max(0,Math.min(rect.bottom,bounds.bottom)-Math.max(rect.top,bounds.top));
      if(visible>largest && visible>0){largest=visible;best=index+1;}
      if(rect.bottom>=bounds.top-bounds.height/2 && rect.top<=bounds.bottom+bounds.height/2)near.push({index,distance:Math.abs((rect.top+rect.bottom-bounds.top-bounds.bottom)/2)});
    });
    const keep=new Set(near.sort((a,b)=>a.distance-b.distance).slice(0,gridMode?36:8).map(item=>item.index));
    sheets.forEach((sheet,index)=>{
      if(keep.has(index))render(index);
      else {queue.cancel(index);if(rendered.delete(index)){const canvas=sheet.querySelector('canvas');if(canvas){canvas.width=0;canvas.height=0;}placeholder(sheet,'หน้า '+(index+1));}}
    });
    if(!gridMode && best!==current)select(best);
  }
  function schedule(){if(!ticking){ticking=true;requestAnimationFrame(update);}}
  async function layout(target=current) {
    const version=++generation;layoutBuilding=true;queue.clear();rendered.clear();
    sheets.forEach(sheet=>{const canvas=sheet.querySelector('canvas');if(canvas){canvas.width=0;canvas.height=0;}});
    const first=await pdf.getPage(1);if(version!==generation)return;
    const base=first.getViewport({scale:1}),width=Math.max(180,pages.clientWidth-24)*zoom;
    const elements=[];
    for(let i=1;i<=pdf.numPages;i++){
      const size=sizes.get(i-1)||{width:base.width,height:base.height};
      const sheet=document.createElement('div');sheet.className='page';sheet.dataset.page=i;
      sheet.style.width=`${width}px`;sheet.style.height=`${width*size.height/size.width}px`;sheet.style.aspectRatio=`${size.width} / ${size.height}`;
      if(gridMode){sheet.tabIndex=0;sheet.setAttribute('role','button');sheet.setAttribute('aria-label','เปิดหน้า '+i);if(i===target)sheet.setAttribute('aria-current','page');}
      placeholder(sheet,'หน้า '+i);elements.push(sheet);
      if(i%200===0){await EisPdf.nextFrame();if(version!==generation)return;}
    }
    sheets=elements;pages.replaceChildren(...sheets);layoutBuilding=false;
    target=Math.max(1,Math.min(pdf.numPages,Number(target)||1));select(target);
    pages.scrollTop=gridMode?0:sheets[target-1].offsetTop-pages.offsetTop-12;
    await render(gridMode?0:target-1);if(version!==generation)return;
    if (!rendered.has(gridMode?0:target-1)) {
      loader.fail('แสดงหน้า PDF ไม่สำเร็จ',()=>changeLayout(target));
      return;
    }
    loader.hide();status.textContent='';schedule();
  }
  function changeLayout(target=current){loader.show('กำลังเตรียมมุมมอง PDF...');layout(target).catch(error=>loader.fail(error.message,()=>changeLayout(target)));}
  function setView(grid,target=current){
    if(!pdf)return;gridMode=grid;pages.classList.toggle('grid',grid);
    document.getElementById('singleView').setAttribute('aria-pressed',String(!grid));document.getElementById('gridView').setAttribute('aria-pressed',String(grid));
    document.getElementById('gridHelp').hidden=!grid;document.getElementById('out').disabled=grid;document.getElementById('in').disabled=grid;changeLayout(target);
  }
  document.getElementById('singleView').onclick=()=>{if(gridMode)setView(false);};
  document.getElementById('gridView').onclick=()=>{if(!gridMode)setView(true);};
  pages.addEventListener('scroll',schedule,{passive:true});
  pages.addEventListener('click',event=>{const sheet=event.target.closest('.page');if(sheet){if(gridMode)setView(false,Number(sheet.dataset.page));else{select(Number(sheet.dataset.page));render(current-1);}}});
  pages.addEventListener('keydown',event=>{if(gridMode && ['Enter',' '].includes(event.key)){const sheet=event.target.closest('.page');if(sheet){event.preventDefault();setView(false,Number(sheet.dataset.page));}}});
  number.addEventListener('change',()=>navigate(Number(number.value)));
  document.getElementById('prev').onclick=()=>navigate(current-1);document.getElementById('next').onclick=()=>navigate(current+1);
  document.getElementById('in').onclick=()=>{if(pdf){zoom=Math.min(3,zoom+.25);changeLayout();}};
  document.getElementById('out').onclick=()=>{if(pdf){zoom=Math.max(.5,zoom-.25);changeLayout();}};
  window.addEventListener('message',event=>{if(event.origin===location.origin && event.source===parent && event.data?.type==='EIS_DOCS_REVIEW_GO_TO_PAGE')navigate(event.data.page);});
  let resizeTimer;window.addEventListener('resize',()=>{clearTimeout(resizeTimer);resizeTimer=setTimeout(()=>{if(pdf)changeLayout();},150);});
  async function load(){
    loader.show('กำลังโหลด PDF...');
    try{
      queue.clear();await queue.idle();
      if (loadingTask) await loadingTask.destroy();
      const url=new URL(params.get('file'),location.href);if(url.origin!==location.origin)throw new Error('URL เอกสารไม่ถูกต้อง');
      pdfjsLib.GlobalWorkerOptions.workerSrc='../js/pdf.worker.min.js';
      loadingTask=pdfjsLib.getDocument({url:url.href,rangeChunkSize:262144});
      let downloading=true;
      loadingTask.onProgress=({loaded,total})=>{if(downloading)loader.show('กำลังโหลด PDF...',loaded,total);};
      try {pdf=await loadingTask.promise;} finally {downloading=false;}
      loader.show('กำลังเตรียมหน้าแรก...');
      number.max=pdf.numPages;document.getElementById('total').textContent=`/ ${pdf.numPages}`;
      await layout(Number(params.get('page'))||1);
    }catch(error){status.textContent=error.message;loader.fail('โหลด PDF ไม่สำเร็จ: '+error.message,load);}
  }
  window.addEventListener('pagehide',()=>{queue.clear();loadingTask?.destroy();});
  load();
})();
