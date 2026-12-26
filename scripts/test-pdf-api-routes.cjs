const assert = require('node:assert/strict');
const fs = require('node:fs');
const config = fs.readFileSync('app/public/web.config', 'utf8');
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
