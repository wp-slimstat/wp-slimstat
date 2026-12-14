/* Slimstat admin insights. @license GPL-2.0-or-later */
(function () {
	'use strict';
	function mount(panel) {
		if (panel.dataset.mounted) return;
		panel.dataset.mounted = '1';
		var content = panel.querySelector('.slimstat-insight__content');
		var error = panel.querySelector('.slimstat-insight__error');
		var loading = false, loaded = false, failed = false, last = 0, controller;
		function visible() {
			var box = panel.getBoundingClientRect();
			return !document.hidden && box.height > 0 && box.bottom > 0 && box.top < window.innerHeight;
		}
		function load(force) {
			if (loading || !panel.isConnected || (!force && (!visible() || failed || (loaded && (!Number(panel.dataset.refresh) || Date.now() - last < 60000))))) return;
			loading = true;
			content.setAttribute('aria-busy', 'true');
			controller = new AbortController();
			var timeout = window.setTimeout(function () { controller.abort(); }, 20000);
			var body = new URLSearchParams({action: panel.dataset.action, security: panel.dataset.nonce, id: panel.dataset.id});
			fetch(panel.dataset.url, {method: 'POST', credentials: 'same-origin', body: body, signal: controller.signal})
				.then(function (response) { if (!response.ok) throw new Error('request'); return response.json(); })
				.then(function (response) {
					if (!response.success || !response.data || typeof response.data.html !== 'string') throw new Error('response');
					// The authenticated endpoint returns escaped, server-rendered markup.
					// Avoid replacing the chart while someone is reading its expanded data table.
					if (!loaded || (!content.contains(document.activeElement) && !content.querySelector('details[open]'))) content.innerHTML = response.data.html;
					loaded = true; failed = false; last = Date.now(); error.hidden = true;
				})
				.catch(function () { failed = true; error.hidden = false; if (!loaded) content.textContent = ''; })
				.finally(function () { window.clearTimeout(timeout); loading = false; content.setAttribute('aria-busy', 'false'); });
		}
		function retry() { load(true); }
		panel.querySelector('[data-retry]').addEventListener('click', retry);
		var observer = window.IntersectionObserver ? new IntersectionObserver(function () { load(false); }) : null;
		if (observer) observer.observe(panel);
		function onVisible() { load(false); }
		document.addEventListener('visibilitychange', onVisible);
		function cleanup() {
			if (controller) controller.abort();
			window.clearInterval(timer);
			if (observer) observer.disconnect();
			document.removeEventListener('visibilitychange', onVisible);
			panel.querySelector('[data-retry]').removeEventListener('click', retry);
			delete panel.dataset.mounted;
		}
		panel.addEventListener('slimstat:insight-unmount', cleanup, {once: true});
		var timer = Number(panel.dataset.refresh) ? window.setInterval(function () {
			if (!panel.isConnected) {
				cleanup();
				return;
			}
			load(false);
		}, 60000) : null;
		load(false);
	}
	function scan() { document.querySelectorAll('.slimstat-insight[data-action]').forEach(mount); }
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', scan); else scan();
	// Editor panels can mount after the initial document is ready.
	document.addEventListener('slimstat:insights-mounted', scan);
}());
