const fs = require('node:fs');
const dir = 'dist/oac-commerce';
if (fs.existsSync(dir)) throw Error('Move the previous dist/oac-commerce aside before packaging.');
for (const file of [
	'.htaccess',
	'LICENSE-shadcn.txt',
	'oac-commerce.php',
	'assets/cart.js',
	'assets/cart.css',
	'build/index.js',
	'build/index.css',
	'build/index.asset.php',
	...[
		'admin',
		'cart',
		'enrolment',
		'verification',
		'catalogue-admin',
		'catalogue',
		'config',
		'ghl-api',
		'mappings',
		'operations',
		'rest',
		'settings',
	].map((name) => 'includes/class-' + name + '.php'),
]) {
	fs.cpSync(file, dir + '/' + file);
}
console.log('Review ' + dir + ' before any authorized deployment.');
