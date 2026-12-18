const fs = require('node:fs');
const header = fs.readFileSync('oac-commerce.php', 'utf8');
const version = (/^\s*\*\s*Version:\s*([0-9.]+)\s*$/m.exec(header) || [])[1];
const constant = (/const VERSION = '([0-9.]+)';/.exec(header) || [])[1];
if (!version || version !== constant) throw Error('Plugin header Version and VERSION constant must match.');
const dir = process.argv.includes('--versioned') ? 'dist/' + version + '/oac-commerce' : 'dist/oac-commerce';
if (fs.existsSync(dir)) throw Error('The release directory already exists: ' + dir);
// Every PHP file in includes/ ships, so a new module can never be left out of a release.
const includes = fs.readdirSync('includes').filter((name) => name.endsWith('.php')).map((name) => 'includes/' + name);
const modules = header.slice(header.indexOf('foreach ( array('), header.indexOf(') as $module'));
for (const [, name] of modules.matchAll(/'([a-z-]+)'/g)) {
	if (!includes.includes('includes/class-' + name + '.php')) throw Error('Bootstrap requires a missing module: ' + name);
}
for (const file of [
	'.htaccess',
	'LICENSE-shadcn.txt',
	'oac-commerce.php',
	'assets/checkout.js',
	'assets/checkout.css',
	'assets/cart.js',
	'assets/cart.css',
	'assets/ghl-checkout-bridge.js',
	'build/index.js',
	'build/index.css',
	'build/index.asset.php',
	...includes,
]) {
	fs.cpSync(file, dir + '/' + file);
}
console.log('Release ' + version + ' written to ' + dir + '. Review it before deployment.');
