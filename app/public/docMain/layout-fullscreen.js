/* Keep the iframe mounted: reparenting it would reload the PDF and editor. */
(() => {
  const frame = document.getElementById('layoutFrame');
  const embed = frame?.closest('.pdf-layout-embed');
  if (!embed) return;
  let expanded = false;
  let scrollPosition = 0;
  function setExpanded(value) {
    if (value === expanded) return;
    if (value) scrollPosition = window.scrollY;
    expanded = value;
    embed.classList.toggle('is-fullscreen', expanded);
    document.body.classList.toggle('layout-fullscreen-open', expanded);
    frame.contentWindow.postMessage({type:'EIS_DOCS_LAYOUT_FULLSCREEN_STATE', expanded}, location.origin);
    if (!expanded) window.scrollTo({top:scrollPosition, behavior:'instant'});
    frame.focus({preventScroll:true});
  }
  window.addEventListener('message', event => {
    if (event.origin !== location.origin || event.source !== frame.contentWindow) return;
    if (event.data?.type === 'EIS_DOCS_TOGGLE_LAYOUT_FULLSCREEN') setExpanded(!expanded);
    if (event.data?.type === 'EIS_DOCS_CLOSE_LAYOUT_FULLSCREEN') setExpanded(false);
  });
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && !document.querySelector('dialog[open]')) setExpanded(false);
  });
})();
