/* Local session aggregates only. No transport, visitor tracking or database writes. */
(function () {
    'use strict';
    var config = window.SlimStatPromotions || {};
    // Keep translated labels and badges together without covering the report.
    var menuLabels = document.querySelectorAll('#adminmenu .wp-has-current-submenu .slimstat-menu-label');
    function fitMenu() {
        var width = 160;
        menuLabels.forEach(function (label) { width = Math.max(width, Math.ceil(label.getBoundingClientRect().width) + 24); });
        document.body.style.setProperty('--slimstat-menu-width', Math.min(width, window.innerWidth - 48) + 'px');
    }
    if (menuLabels.length) {
        document.body.classList.add('slimstat-menu-fit');
        fitMenu();
        window.addEventListener('resize', fitMenu);
        if (typeof ResizeObserver === 'function') {
            var menuObserver = new ResizeObserver(fitMenu);
            menuLabels.forEach(function (label) { menuObserver.observe(label); });
        }
    }
    var storageKey = 'slimstat-promotions:' + (config.release || '') + ':' + (config.scope || '');
    document.querySelectorAll('#adminmenu a[href*="page=slimpro"]').forEach(function (link) {
        var url = new URL(link.href, location.href);
        url.searchParams.set('utm_campaign', 'menu'); url.searchParams.set('utm_content', 'sidebar');
        link.href = url.href;
    });
    var counts = {};
    try { counts = JSON.parse(sessionStorage.getItem(storageKey) || '{}'); } catch (e) { counts = {}; }
    function record(link, event) {
        if (!config.scope || document.visibilityState !== 'visible') return;
        var url = new URL(link.href || location.href, location.href);
        var campaign = link.dataset.promotionCampaign || url.searchParams.get('utm_campaign');
        var content = link.dataset.promotionContent || url.searchParams.get('utm_content');
        if (!campaign || !content) return;
        var key = [config.page, campaign, content, config.edition, event].join(':');
        if (event === 'impression' && counts[key]) return;
        counts[key] = (counts[key] || 0) + 1;
        try { sessionStorage.setItem(storageKey, JSON.stringify(counts)); } catch (e) { /* Storage can be disabled. */ }
        document.dispatchEvent(new CustomEvent('slimstat:promotion', {detail: {
            event: event, page: config.page, campaign: campaign, content: content, edition: config.edition, release: config.release || ''
        }}));
    }
    var observed = new WeakSet();
    function attributeLinks() {
        // Include plugin metadata and AJAX links; only our exact website hosts qualify below.
        document.querySelectorAll('a[href*="wp-slimstat.com"]').forEach(function (link) {
            var url;
            try { url = new URL(link.href); } catch (e) { return; }
            if (!/^https?:$/.test(url.protocol) || url.username || url.password ||
                ['wp-slimstat.com', 'www.wp-slimstat.com', 'my.wp-slimstat.com'].indexOf(url.hostname) === -1) return;
            var params = {utm_source: 'wp-slimstat', utm_medium: 'link', utm_campaign: config.page || 'plugin', utm_content: 'content-link'};
            var changed = false;
            Object.keys(params).forEach(function (key) {
                if (!(url.searchParams.get(key) || '').trim()) { url.searchParams.set(key, params[key]); changed = true; }
            });
            if (changed) link.href = url.href;
        });
    }
    var observer = typeof IntersectionObserver === 'function' ? new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
            if (entry.isIntersecting && entry.intersectionRatio >= 0.5) record(entry.target, 'impression');
        });
    }, {threshold: 0.5}) : null;
    function scan() {
        attributeLinks();
        if (!observer || !config.scope) return;
        document.querySelectorAll('a[href*="utm_campaign="][href*="utm_content="], [data-promotion-campaign]').forEach(function (link) {
            if (!observed.has(link)) { observed.add(link); observer.observe(link); }
        });
    }
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') {
            document.querySelectorAll('a[href*="utm_campaign="][href*="utm_content="], [data-promotion-campaign]').forEach(function (link) {
                if (observer) { observer.unobserve(link); observer.observe(link); }
            });
        }
    });
    document.addEventListener('click', function (event) {
        var button = event.target.closest('.slimstat-custom-db-notice .notice-dismiss');
        if (!button) return;
        // Core removes notices immediately; retain this one until its dismissal is saved.
        event.preventDefault();
        event.stopImmediatePropagation();
        var notice = button.closest('.slimstat-custom-db-notice');
        button.disabled = true;
        fetch(notice.dataset.ajaxUrl, {method: 'POST', credentials: 'same-origin', body: new URLSearchParams({
            action: 'slimstat_dismiss_notice', key: notice.dataset.noticeKey,
            stamp: notice.dataset.noticeStamp, snooze: notice.dataset.noticeSnooze,
            nonce: notice.dataset.noticeNonce
        })}).then(function (response) { if (!response.ok) throw new Error(); return response.json(); }).then(function (result) {
            if (!result.success) throw new Error();
            notice.remove();
        }).catch(function () {
            button.disabled = false;
            var status = notice.querySelector('.slimstat-notice-dismiss-status');
            status.classList.remove('screen-reader-text');
            status.textContent = config.dismissError || '';
        });
    }, true);
    document.addEventListener('click', function (event) {
        var dismiss = event.target.closest('.slimstat-release-dismiss');
        if (dismiss) {
            var bar = dismiss.closest('#slimstat-notice-latest-news');
            if (dismiss.disabled) return;
            var keepFocus = bar.contains(document.activeElement);
            var focusMoved = false;
            var onFocus = function (e) { if (!bar.contains(e.target)) focusMoved = true; };
            document.addEventListener('focusin', onFocus);
            var controller = new AbortController();
            var timeout = setTimeout(function () { controller.abort(); }, 20000);
            dismiss.disabled = true;
            fetch(bar.dataset.ajaxUrl, {method: 'POST', credentials: 'same-origin', signal: controller.signal, body: new URLSearchParams({
                action: 'slimstat_dismiss_notice', key: bar.dataset.noticeKey,
                stamp: bar.dataset.noticeStamp, snooze: '0', nonce: bar.dataset.noticeNonce
            })}).then(function (response) { if (!response.ok) throw new Error(); return response.json(); }).then(function (result) {
                if (!result.success) throw new Error();
                record(bar, 'dismiss');
                bar.remove();
                if (keepFocus && !focusMoved) {
                    var heading = document.querySelector('#wpbody-content .wrap h1');
                    if (heading) {
                        var previousTabindex = heading.getAttribute('tabindex');
                        heading.setAttribute('tabindex', '-1');
                        heading.focus({preventScroll: true});
                        heading.addEventListener('blur', function () {
                            if (previousTabindex === null) heading.removeAttribute('tabindex');
                            else heading.setAttribute('tabindex', previousTabindex);
                        }, {once: true});
                    }
                }
            }).catch(function () {
                dismiss.disabled = false;
                bar.querySelector('[role="status"]').textContent = config.dismissError || '';
            }).finally(function () {
                clearTimeout(timeout);
                document.removeEventListener('focusin', onFocus);
            });
        }
        var link = event.target.closest('a[href]');
        if (link) record(link, 'click');
    });
    scan();
    new MutationObserver(scan).observe(document.body, {childList: true, subtree: true});
}());
