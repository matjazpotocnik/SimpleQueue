jQuery(function() {
	const tabs = document.getElementById('simplequeue-tabs');
	if (!tabs) return;
	for (const item of tabs.children) {
		item.classList.toggle('uk-active', !!item.querySelector('a[aria-current="page"]'));
	}
	// Let the browser follow the link without UIkit treating it as an in-page tab.
	tabs.addEventListener('click', event => event.stopPropagation(), true);
});