const base = require('@wordpress/scripts/config/webpack.config');
base.module.rules.unshift({
	test: /sonner[\\/]dist[\\/]index.mjs$/,
	use: require.resolve('./scripts/sonner.cjs'),
});
base.module.rules.unshift({
	test: /@radix-ui[\\/].*\.mjs$/,
	use: require.resolve('./scripts/jsx.cjs'),
});
module.exports = base;
