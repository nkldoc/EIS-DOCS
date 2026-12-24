const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync('app/public/docMain/app.js', 'utf8');
const target = {dataset: {}, replaceChildren(...children) { this.children = children; }};
const state = {pages: [], selectedPageId: null};
const context = vm.createContext({
  pdfMergeEditor: state, URL, location: {href: 'https://example.org/eis-docs/docMain/'},
  $: () => target, pdfMergePageTitle: () => 'PDF page',
  document: {createElement: tag => ({tag, style: {}})}
});
vm.runInContext(source.slice(source.indexOf('  function renderPdfMergePreview()'), source.indexOf('  function renderPdfMergePages()')), context);
const render = () => vm.runInContext('renderPdfMergePreview()', context);
state.pages = [{id: 'a', type: 'source', docId: 'file with spaces.pdf', pageIndex: 2}];
state.selectedPageId = 'a';
render();
assert.equal(target.children[0].tag, 'iframe');
const url = new URL(target.children[0].src);
assert.equal(url.pathname, '/eis-docs/api/pdf/view');
assert.equal(url.searchParams.get('docId'), 'file with spaces.pdf');
assert.equal(url.hash, '#page=3&view=FitH');
const frame = target.children[0];
render();
assert.equal(target.children[0], frame);
state.pages = [];
render();
assert.equal(target.children.length, 0);
assert.equal(target.dataset.url, undefined);
state.pages = [{id: 'a', type: 'blank', text: '<b>plain text</b>', paperSize: 'LETTER', orientation: 'landscape', fontSize: 18, alignment: 'right'}];
render();
assert.equal(target.children[0].textContent, '<b>plain text</b>');
assert.equal(target.children[0].style.aspectRatio, '792 / 612');
assert.equal(target.children[0].style.textAlign, 'right');
assert.equal(target.children[0].style.fontSize, '18pt');
console.log('PASS: source page URL, preview reuse/reset, blank paper orientation and safe text');
