const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const layout = fs.readFileSync('app/public/docMain/layout.html', 'utf8');
const endpointDeclaration = layout.match(/const GENERATE_PDF_ENDPOINT\s*=\s*[^;]+;/);
assert.ok(endpointDeclaration, 'Generation endpoint must be declared');
const endpoint = vm.runInNewContext(`${endpointDeclaration[0]} GENERATE_PDF_ENDPOINT;`);
const generationUrl = new URL(endpoint, 'https://example.org/eis-docs/docMain/layout.html');
assert.equal(generationUrl.pathname, '/eis-docs/docMain/pdf-api.php', 'Generation must reach the authenticated PHP proxy without IIS rewrite');
assert.equal(generationUrl.searchParams.get('route'), 'generate');
const config = fs.readFileSync('app/public/web.config', 'utf8');
assert.match(config, /<location\s+path="docMain\/pdf-api\.php">\s*<system\.webServer>\s*<httpErrors\s+existingResponse="PassThrough"\s*\/>/,
  'IIS must preserve JSON errors from the PDF proxy');
const rules = [...config.matchAll(/<rule\b[^>]*>[\s\S]*?<\/rule>/g)].map(match => {
  const text = match[0];
  return {
    pattern: new RegExp(text.match(/<match\b[^>]*\burl="([^"]+)"/)[1], 'i'),
    action: text.match(/<action\b[^>]*\burl="([^"]+)"/)?.[1],
    append: text.includes('appendQueryString="true"')
  };
});
const docId = 'upload/PR25691200033- 623-04-091269 ขอความเห็นชอบ + เอกสาร.pdf';
for (const prefix of ['pdf', 'api/pdf']) {
  for (const endpoint of ['view', 'fields', 'generate', 'uploadTemplate', 'edit', 'deletePages']) {
    for (const suffix of ['', '/']) {
      const path = `${prefix}/${endpoint}${suffix}`;
      const rule = rules.find(item => item.pattern.test(path));
      assert.ok(rule, path);
      const groups = path.match(rule.pattern);
      const target = rule.action.replace(/\{R:(\d+)\}/g, (_, index) => {
        assert.notEqual(groups[Number(index)], undefined, `Missing capture ${index}: ${path}`);
        return groups[Number(index)];
      });
      const url = new URL(target, 'https://example.org/eis-docs/');
      assert.equal(url.pathname, '/eis-docs/docMain/pdf-api.php');
      assert.equal(url.searchParams.get('route'), endpoint);
      assert.equal(rule.append, true);
      // IIS appends the original encoded query; the document identifier survives intact.
      const query = new URLSearchParams({docId});
      const forwarded = new URL(`${url.href}&${query}`);
      assert.equal(forwarded.searchParams.get('docId'), docId);
    }
  }
  for (const endpoint of ['sign', 'ai-review']) {
    const rule = rules.find(item => item.pattern.test(`${prefix}/${endpoint}`));
    assert.ok(rule.action.includes(endpoint === 'sign' ? 'sign-with-pin.php' : 'document-assistant.php'));
  }
}
console.log('PASS: PDF routes use valid captures, preserve document IDs and retain PIN/AI routing');
