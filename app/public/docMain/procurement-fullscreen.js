/* Expand the existing picker without cloning inputs or losing their handlers. */
(() => {
  const picker = document.getElementById('procurementPicker');
  const button = document.getElementById('procurementExpand');
  if (!picker || !button) return;
  const dialog = document.createElement('dialog');
  dialog.className = 'procurement-fullscreen';
  dialog.setAttribute('aria-labelledby', 'procurementHeading');
  document.body.append(dialog);
  let placeholder;
  let pageScroll = 0;
  let listScroll = 0;
  const list = document.getElementById('procurementDocumentList');
  button.addEventListener('click', () => {
    if (dialog.open) {
      dialog.close();
      return;
    }
    pageScroll = window.scrollY;
    listScroll = list.scrollTop;
    placeholder = document.createComment('procurement picker original position');
    picker.before(placeholder);
    dialog.append(picker);
    document.body.classList.add('procurement-fullscreen-open');
    button.textContent = '↙ ย่อกลับ';
    button.title = 'ย่อกลับตำแหน่งเดิม (Esc)';
    button.setAttribute('aria-expanded', 'true');
    dialog.showModal();
    list.scrollTop = listScroll;
    button.focus({preventScroll: true});
  });
  // Native dialog handles Escape, keyboard focus containment and nested dialogs.
  dialog.addEventListener('close', () => {
    const currentListScroll = list.scrollTop;
    placeholder.replaceWith(picker);
    document.body.classList.remove('procurement-fullscreen-open');
    button.textContent = '⛶ เปิดเต็มจอ';
    button.title = 'เปิดเต็มจอ';
    button.setAttribute('aria-expanded', 'false');
    list.scrollTop = currentListScroll;
    window.scrollTo({top: pageScroll, behavior: 'instant'});
    button.focus({preventScroll: true});
  });
})();
