/* Storage optimization screen: does the next piece of work while the page is open. */
(function () {
	'use strict';

	var config = window.SlimStatStorage;
	var bar = document.getElementById('slimstat-storage-progress');
	var label = document.getElementById('slimstat-storage-label');
	var rows = document.getElementById('slimstat-storage-rows');
	var left = document.getElementById('slimstat-storage-left');
	var copy = document.getElementById('slimstat-storage-copy');
	var last = '';
	var worked = false;
	var start = null;

	if (copy) {
		copy.addEventListener('click', function () {
			var details = document.getElementById('slimstat-storage-details');
			details.select();
			if (document.execCommand('copy')) { // Also works on sites without HTTPS.
				document.getElementById('slimstat-storage-copied').textContent = config.copied;
			}
		});
	}

	// Speed is measured in the current step only: comparing is faster than copying.
	function timeLeft(progress) {
		var now = Date.now();
		if (null === progress.percent) {
			return '';
		}
		if (!start || start.label !== progress.label) {
			start = { label: progress.label, time: now, percent: progress.percent };
		}
		var done = progress.percent - start.percent;
		if (done < 0.5 || now - start.time < 20000) {
			return '';
		}
		var minutes = Math.ceil((100 - progress.percent) * (now - start.time) / done / 60000);
		return minutes < 2 ? config.soon : config.left.replace('%d', minutes);
	}

	function show(progress) {
		if (label.textContent !== progress.label) { // Read out when the step changes, not for every row.
			label.textContent = progress.label;
		}
		rows.textContent = progress.rows;
		left.textContent = timeLeft(progress);
		if (null === progress.percent) {
			bar.removeAttribute('value');
		} else {
			bar.value = progress.percent;
		}
	}

	function next() {
		var body = new FormData();
		body.append('action', 'slimstat_storage_continue');
		body.append('_ajax_nonce', config.nonce);
		fetch(config.url, { method: 'POST', credentials: 'same-origin', body: body }).then(function (response) {
			if (403 === response.status && worked) { // Signed out, or the page was open for a day.
				window.location.href = config.page;
			}
			if (!response.ok) {
				throw new Error(String(response.status));
			}
			return response.json();
		}).then(function (answer) {
			var seen = JSON.stringify(answer.data);
			worked = true;
			if (!answer.data.running) {
				window.location.href = config.page;
				return;
			}
			show(answer.data);
			window.setTimeout(next, seen === last ? 5000 : 250); // No progress: the database may need a moment.
			last = seen;
		}).catch(function () {
			left.textContent = config.retry;
			window.setTimeout(next, 10000);
		});
	}

	if (bar && bar.hasAttribute('data-running')) {
		next();
	}
}());
