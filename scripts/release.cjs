const fs = require('node:fs');
const dir = process.argv.includes('--versioned') ? 'dist/0.9.2/oac-commerce' : 'dist/oac-commerce';
if (fs.existsSync(dir)) throw Error('The release directory already exists.');
for (const file of [
	'.htaccess',
	'LICENSE-shadcn.txt',
	'oac-commerce.php',
	'includes/course-type.php',
	'includes/class-course-pages.php',
	'includes/class-account.php',
	'includes/class-payment-webhook.php',
	'includes/class-checkout.php',
	'includes/class-enrolment-processor.php',
	'assets/checkout.js',
	'assets/checkout.css',
	'assets/cart.js',
	'assets/cart.css',
	'assets/ghl-checkout-bridge.js',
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
