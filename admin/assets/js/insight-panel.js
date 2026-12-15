/* Slimstat admin insights. @license GPL-2.0-or-later */
(function () {
	'use strict';
	function mount(panel) {
		if (panel.dataset.mounted) return;
		panel.dataset.mounted = '1';
		var content = panel.querySelector('.slimstat-insight__content');
		var error = panel.querySelector('.slimstat-insight__error');
		var loading = false, loaded = false, failed = false, last = 0, controller, timer;
		function visible() {
			var box = panel.getBoundingClientRect();
			return !document.hidden && box.height > 0 && box.bottom > 0 && box.top < window.innerHeight;
		}
		function load(force) {
			if (loading || !panel.isConnected || (!force && (!visible() || failed || (loaded && (!Number(panel.dataset.refresh) || Date.now() - last < 60000))))) return;
			window.clearTimeout(timer);
			loading = true;
			content.setAttribute('aria-busy', 'true');
			controller = new AbortController();
			var timeout = window.setTimeout(function () { controller.abort(); }, 20000);
			var body = new URLSearchParams({action: panel.dataset.action, security: panel.dataset.nonce, id: panel.dataset.id, cursor: panel.dataset.cursor || ''});
			fetch(panel.dataset.url, {method: 'POST', credentials: 'same-origin', body: body, signal: controller.signal})
				.then(function (response) { if (!response.ok) throw new Error('request'); return response.json(); })
				.then(function (response) {
					if (!response.success || !response.data || typeof response.data.html !== 'string') throw new Error('response');
					// The authenticated endpoint returns escaped, server-rendered markup.
					// Avoid replacing the chart while someone is reading its expanded data table.
					if (force || !loaded || (!content.contains(document.activeElement) && !content.querySelector('details[open]'))) content.innerHTML = response.data.html;
					if (force && panel.dataset.action === 'slimstat_order_insights') { content.setAttribute('tabindex', '-1'); content.focus(); }
					loaded = true; failed = false; last = Date.now(); error.hidden = true;
				})
				.catch(function () { failed = true; error.hidden = false; if (!loaded) content.textContent = ''; })
				.finally(function () {
					window.clearTimeout(timeout); loading = false; content.setAttribute('aria-busy', 'false');
					// Schedule from completion so request latency cannot skip alternate minute ticks.
					if (!failed && Number(panel.dataset.refresh) && panel.isConnected) timer = window.setTimeout(function () { last = 0; load(false); }, 60000);
				});
		}
		function retry() { load(true); }
		panel.querySelector('[data-retry]').addEventListener('click', retry);
		function paginate(event) {
			var button = event.target.closest('[data-cursor]');
			if (button && content.contains(button) && !loading) { panel.dataset.cursor = button.dataset.cursor; load(true); }
		}
		content.addEventListener('click', paginate);
		var observer = window.IntersectionObserver ? new IntersectionObserver(function () { load(false); }) : null;
		if (observer) observer.observe(panel);
		function onVisible() { load(false); }
		document.addEventListener('visibilitychange', onVisible);
		if (!observer) {
			window.addEventListener('scroll', onVisible, {passive: true});
			window.addEventListener('resize', onVisible);
		}
		function cleanup() {
			if (controller) controller.abort();
			window.clearTimeout(timer);
			if (observer) observer.disconnect();
			document.removeEventListener('visibilitychange', onVisible);
			window.removeEventListener('scroll', onVisible);
			window.removeEventListener('resize', onVisible);
			panel.querySelector('[data-retry]').removeEventListener('click', retry);
			content.removeEventListener('click', paginate);
			delete panel.dataset.mounted;
		}
		panel.addEventListener('slimstat:insight-unmount', cleanup, {once: true});

		load(false);
	}
	function scan() { document.querySelectorAll('.slimstat-insight[data-action]').forEach(mount); }
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', scan); else scan();
	// Editor panels can mount after the initial document is ready.
	document.addEventListener('slimstat:insights-mounted', scan);
}());
