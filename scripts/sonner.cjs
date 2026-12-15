module.exports = (source) => {
	const clean = source.replace(/wt\(`:where\(html[^`]+`\)/, '');
	if (clean === source) throw Error('Review Sonner CSS injection');
	return clean;
};
