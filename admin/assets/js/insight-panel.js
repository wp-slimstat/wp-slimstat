/* Slimstat admin insights. @license GPL-2.0-or-later */
(function () {
	'use strict';
	function mount(panel) {
		if (panel.dataset.mounted) return;
		panel.dataset.mounted = '1';
		var content = panel.querySelector('.slimstat-insight__content');
		var error = panel.querySelector('.slimstat-insight__error');
		var loading = false, loaded = false, failed = false, last = 0, controller, timer, dismissed = false, dismissController;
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
					// Replacing children preserves focus on the region itself after dismissal.
					var reading = document.activeElement !== content && content.contains(document.activeElement);
					if (force || !loaded || (!reading && !content.querySelector('details[open]'))) content.innerHTML = response.data.html;
					if (dismissed) content.querySelectorAll('.slimstat-insight__pro').forEach(function (preview) { preview.remove(); });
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
		function dismiss(event) {
			var button = event.target.closest('[data-dismiss-preview]');
			if (!button || !content.contains(button) || button.disabled || dismissController) return;
			var preview = button.closest('[data-preview-key]');
			var status = preview.querySelector('.slimstat-insight__dismiss-error');
			var restoreFocus = preview.contains(document.activeElement);
			function movedFocus(event) { if (!preview.contains(event.target)) restoreFocus = false; }
			document.addEventListener('focusin', movedFocus);
			button.disabled = true;
			status.hidden = true;
			dismissController = new AbortController();
			var request = dismissController;
			var timeout = window.setTimeout(function () { request.abort(); }, 20000);
			fetch(panel.dataset.url, {method: 'POST', credentials: 'same-origin', signal: request.signal, body: new URLSearchParams({
				action: 'slimstat_dismiss_notice', key: preview.dataset.previewKey,
				stamp: button.dataset.stamp, snooze: '0', nonce: button.dataset.nonce
			})}).then(function (response) { if (!response.ok) throw new Error('request'); return response.json(); })
				.then(function (result) {
					if (!result.success || request.signal.aborted) throw new Error('response');
					dismissed = true;
					content.querySelectorAll('.slimstat-insight__pro').forEach(function (item) { item.remove(); });
					if (restoreFocus && panel.isConnected) { content.setAttribute('tabindex', '-1'); content.focus(); }
				}).catch(function () { button.disabled = false; status.hidden = false; })
				.finally(function () {
					window.clearTimeout(timeout);
					document.removeEventListener('focusin', movedFocus);
					dismissController = null;
				});
		}
		content.addEventListener('click', dismiss);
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
			if (dismissController) dismissController.abort();
			window.clearTimeout(timer);
			if (observer) observer.disconnect();
			document.removeEventListener('visibilitychange', onVisible);
			window.removeEventListener('scroll', onVisible);
			window.removeEventListener('resize', onVisible);
			panel.querySelector('[data-retry]').removeEventListener('click', retry);
			content.removeEventListener('click', paginate);
			content.removeEventListener('click', dismiss);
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
