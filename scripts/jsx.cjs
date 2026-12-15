module.exports = (source) =>
	source.replace(
		/(["'])react\/jsx-runtime\1/g,
		JSON.stringify(require.resolve('../src/runtime.js')),
	);
