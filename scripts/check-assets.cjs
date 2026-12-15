const fs = require('node:fs');
const assert = require('node:assert/strict');
const meta = fs.readFileSync('build/index.asset.php', 'utf8');
const js = fs.readFileSync('build/index.js', 'utf8');
for (const dep of ['react', 'react-dom', 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n'])
	assert(meta.includes("'" + dep + "'"), dep);
assert(!meta.includes('react-jsx-runtime'), 'WordPress 6.3 needs classic JSX');
assert(
	!/react-dom\.production|react\.production|__SECRET_INTERNALS_DO_NOT_USE|Minified React error/.test(
		js,
	),
);
assert(fs.statSync('build/index.css').size > 0);
assert(js.length < 400000, 'Review bundle for unexpected runtime dependencies');
assert(!js.includes(':where(html['));
console.log(meta, js.length + ' JS characters');
const css = require('postcss').parse(fs.readFileSync('build/index.css', 'utf8'));
css.walkRules((rule) =>
	assert(
		rule.selectors.every((s) => s.trim().startsWith('#oac-admin')),
		rule.selector,
	),
);
