/* Bound PDF render concurrency and canvas memory on desktop and touch devices. */
window.EisPdf = (() => {
  function canvasRatio(width, height, desired = 1, maxPixels = 4000000) {
    return Math.min(desired, Math.sqrt(maxPixels / Math.max(1, width * height)), 8192 / Math.max(width, height));
  }
  function createQueue(limit = 2) {
    const jobs = new Map(), pending = [], running = new Set(), waiters = [];
    function pump() {
      while (running.size < limit && pending.length) {
        const job = pending.shift();
        if (!job.current) continue;
        running.add(job);
        Promise.resolve().then(() => job.work({isCurrent:()=>job.current, setCancel:cancel=>{job.cancel=cancel;if(!job.current)cancel();}}))
          .then(job.resolve, job.reject).finally(() => {
            running.delete(job);
            if (jobs.get(job.key) === job) jobs.delete(job.key);
            pump();
          });
      }
      if (!running.size && !pending.length) waiters.splice(0).forEach(resolve=>resolve());
    }
    function cancel(key) {
      const job = jobs.get(key);
      if (!job) return;
      job.current = false;
      job.cancel?.();
      if (!running.has(job)) { const index=pending.indexOf(job);if(index>=0)pending.splice(index,1);job.resolve(false); }
      jobs.delete(key);
      pump();
    }
    return {
      run(key, work) {
        if (jobs.has(key)) return jobs.get(key).promise;
        const job = {key,work,current:true};
        job.promise = new Promise((resolve,reject)=>Object.assign(job,{resolve,reject}));
        jobs.set(key,job);pending.push(job);pump();return job.promise;
      },
      cancel,
      clear() { Array.from(jobs.keys()).forEach(cancel); },
      idle() { return running.size || pending.length ? new Promise(resolve=>waiters.push(resolve)) : Promise.resolve(); },
    };
  }
  const nextFrame = () => new Promise(resolve=>requestAnimationFrame(()=>setTimeout(resolve,0)));
  function loading(host = document.body) {
    const overlay=document.createElement('div');overlay.className='pdf-loading-overlay';overlay.hidden=true;
    overlay.innerHTML='<div class="pdf-loading-card" role="status" aria-live="polite"><span class="pdf-loading-spinner" aria-hidden="true"></span><strong></strong><progress max="100"></progress><small></small><button type="button" hidden>ลองใหม่</button></div>';
    host.appendChild(overlay);
    const title=overlay.querySelector('strong'),progress=overlay.querySelector('progress'),detail=overlay.querySelector('small'),button=overlay.querySelector('button');
    return {
      show(message,loaded=0,total=0) {
        overlay.hidden=false;title.textContent=message;button.hidden=true;progress.hidden=false;
        if(total>0){progress.value=Math.min(100,Math.round(loaded/total*100));detail.textContent=`${progress.value}% · ${(loaded/1048576).toFixed(1)} / ${(total/1048576).toFixed(1)} MB`;}
        else {progress.removeAttribute('value');detail.textContent=loaded>0?`${(loaded/1048576).toFixed(1)} MB`: 'กรุณารอสักครู่';}
      },
      hide(){overlay.hidden=true;},
      fail(message,retry){overlay.hidden=false;title.textContent=message;progress.hidden=true;detail.textContent='';button.hidden=false;button.textContent=retry?'ลองใหม่':'ปิด';button.onclick=()=>{overlay.hidden=true;retry?.();};},
    };
  }
  async function readBlob(response, onProgress) {
    if (!response.body?.getReader) return response.blob();
    const reader=response.body.getReader(),chunks=[];
    const total=Number(response.headers.get('Content-Length'))||0;
    let loaded=0;
    try {
      while(true){const part=await reader.read();if(part.done)break;chunks.push(part.value);loaded+=part.value.byteLength;onProgress(loaded,total);}
      return new Blob(chunks,{type:'application/pdf'});
    } finally {reader.releaseLock();}
  }
  return {canvasRatio,createQueue,nextFrame,loading,readBlob};
})();
