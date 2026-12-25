/* Ecommerce uses the native report endpoint and bundled Chart.js. GPL-2.0-or-later. */
(function ($) {
    'use strict';
    const { __, sprintf } = window.wpSlimstatI18n;
    let chart, request, requestKey, feedbackTimer, serial = 0, reportHashHandled = false;
    const state = { metric: 'net', interval: 'auto', compare: true, tabs: {}, expanded: {}, sort: {}, pages: {}, segments: null, cohorts: false, more: false };
    const root = () => document.querySelector('.ss-ec[data-ecommerce]');
    const announce = (message, visible = false) => {
        const target = document.querySelector('.ss-ec-feedback');
        if (target) {
            target.textContent = message;
            if (visible) {
                target.classList.add('ss-ec-toast'); target.classList.remove('screen-reader-text');
                clearTimeout(feedbackTimer);
                feedbackTimer = setTimeout(() => { target.classList.remove('ss-ec-toast'); target.classList.add('screen-reader-text'); }, 4000);
            }
        }
    };
    function selectTab(tab, focus) {
        const card = tab.closest('.ss-ec-card');
        const more = card.closest('#ss-ec-more'); if (more) more.open = true;
        card.querySelectorAll('[role=tab]').forEach(item => {
            const active = item === tab;
            item.setAttribute('aria-selected', String(active)); item.tabIndex = active ? 0 : -1;
            document.getElementById(item.getAttribute('aria-controls')).hidden = !active;
        });
        state.tabs[card.getAttribute('aria-label')] = tab.id;
        if (focus) tab.focus();
    }
    function expand(panel, open, focus) {
        if (!panel.querySelector('[data-expand]')) return;
        panel.querySelector('[data-expand]').setAttribute('aria-expanded', String(open));
        panel.querySelector('.ss-ec-report-detail').hidden = !open;
        panel.querySelector('[data-expand]').textContent = open ? __('Close report', 'wp-slimstat') : __('See all', 'wp-slimstat');
        state.expanded[panel.dataset.dimension] = open;
        rank(panel);
        if (focus) panel.querySelector('[data-expand]').focus();
    }
    function rank(panel) {
        const metric = panel.querySelector('[data-rank-metric]').value;
        const ascending = panel.querySelector('[data-sort]').getAttribute('aria-pressed') === 'true';
        const rows = Array.from(panel.querySelectorAll('.ss-ec-rankings > li'));
        const expanded = Boolean(state.expanded[panel.dataset.dimension]);
        const size = Number(panel.dataset.pageSize) || 20;
        const page = Math.min(state.pages[panel.dataset.dimension] || 0, Math.max(0, Math.ceil(rows.length / size) - 1));
        state.pages[panel.dataset.dimension] = page;
        const value = row => Number(metric === 'orders' ? row.dataset.rankOrders : row.dataset.rankValue);
        const max = Math.max(0, ...rows.map(row => Math.abs(value(row))));
        rows.sort((a, b) => (value(b) - value(a)) * (ascending ? -1 : 1));
        rows.forEach((row, index) => {
            row.parentElement.append(row);
            row.hidden = expanded ? index < page * size || index >= (page + 1) * size : index >= 5;
            /* translators: 1: order count, 2: formatted monetary amount. */
            row.title = row.dataset.rankOrders === undefined ? row.dataset.rankMoney : sprintf(__('%1$s orders · %2$s', 'wp-slimstat'), row.dataset.rankOrders, row.dataset.rankMoney);
            row.querySelector('.ss-ec-rank-value').textContent = (panel.dataset.dimension === 'coupon' ? __('Discounts', 'wp-slimstat') : __('Net sales', 'wp-slimstat')) + ': ' + row.dataset.rankMoney;
            row.querySelector('.ss-ec-rank-bar').style.setProperty('--ss-ec-share', (max ? 100 * Math.abs(value(row)) / max : 0) + '%');
            row.classList.toggle('is-negative', value(row) < 0);
        });
        const pager = panel.querySelector('.ss-ec-pages');
        pager.hidden = !expanded || rows.length <= size;
        pager.querySelector('[data-page-label]').textContent = sprintf(__('%1$s–%2$s of %3$s', 'wp-slimstat'), page * size + 1, Math.min((page + 1) * size, rows.length), rows.length);
        pager.querySelector('[data-page-step="-1"]').disabled = page === 0;
        pager.querySelector('[data-page-step="1"]').disabled = (page + 1) * size >= rows.length;
        state.sort[panel.dataset.dimension] = { metric, ascending };
    }
    function pointNote(point) {
        return [point.partial ? __('Partial interval', 'wp-slimstat') : '', point.provisional ? __('Provisional', 'wp-slimstat') : ''].filter(Boolean).join(' · ');
    }
    function draw() {
        const dashboard = root(); if (!dashboard) return;
        const performance = dashboard.querySelector('[data-series]'); if (!performance || !window.Chart) return;
        const series = JSON.parse(performance.dataset.series);
        const metric = state.metric;
        const button = dashboard.querySelector('[data-chart-metric="' + metric + '"]');
        dashboard.querySelectorAll('[data-chart-metric]').forEach(item => item.setAttribute('aria-pressed', String(item === button)));
        const label = button.querySelector('span').textContent;
        dashboard.querySelector('[data-chart-title]').textContent = label;
        dashboard.querySelector('[data-value-heading]').textContent = label;
        dashboard.querySelector('[data-chart-description]').textContent = button.dataset.description;
        dashboard.querySelector('.ss-ec-chart-unit').textContent = ['net', 'aov'].includes(metric) ? performance.dataset.currency : (metric === 'rate' ? '%' : '');
        dashboard.querySelectorAll('[data-compare]').forEach(input => { input.checked = state.compare; });
        dashboard.querySelectorAll('[data-comparison-content]').forEach(el => { el.hidden = !state.compare; });
        dashboard.querySelectorAll('[data-chart-metric]:not([data-chart-metric=rate]) small').forEach(el => { el.style.visibility = state.compare ? 'visible' : 'hidden'; });
        const tbody = dashboard.querySelector('[data-chart-table]');
        tbody.replaceChildren();
        series.current.forEach((point, i) => {
            const before = series.previous[i], row = document.createElement('tr');
            const label = p => { const note = pointNote(p); return note ? p.label + ' · ' + note : p.label; };
            const entries = [label(point), point.formatted[metric]];
            if (state.compare) entries.push(label(before), before.formatted[metric]);
            entries.forEach((text, col) => {
                const cell = document.createElement(col ? 'td' : 'th');
                if (!col) cell.scope = 'row'; cell.textContent = text; row.append(cell);
            });
            tbody.append(row);
        });
        let gaps = dashboard.querySelector('[data-chart-gaps]');
        if (!gaps) { gaps = document.createElement('details'); gaps.dataset.chartGaps = ''; performance.querySelector('.ss-ec-canvas').after(gaps); }
        gaps.replaceChildren();
        const summary = document.createElement('summary');
        summary.textContent = __('Unavailable intervals', 'wp-slimstat'); gaps.append(summary);
        const list = document.createElement('ul'); gaps.append(list);
        ['current', ...(state.compare ? ['previous'] : [])].forEach(period => series[period].forEach(point => {
            if (point[metric] !== null) return;
            const item = document.createElement('li'); item.textContent = (period === 'current' ? __('Selected period', 'wp-slimstat') : __('Previous period', 'wp-slimstat')) + ': ' + point.label + ' · ' + point.formatted[metric]; list.append(item);
        }));
        gaps.hidden = !list.children.length;
        const colors = getComputedStyle(dashboard);
        const primary = colors.getPropertyValue('--ss-chart-1').trim();
        const muted = colors.getPropertyValue('--ss-chart-compare').trim();
        const text = colors.getPropertyValue('--ss-text-muted').trim();
        const line = ['rate', 'aov'].includes(metric);
        // A lone measured value has no line segment: keep its marker visible, including zero.
        const isolated = (points, i) => points[i][metric] !== null
            && (!points[i - 1] || points[i - 1][metric] === null)
            && (!points[i + 1] || points[i + 1][metric] === null);
        const datasets = [{
            label: __('Selected period', 'wp-slimstat'), period: 'current', type: line ? 'line' : 'bar',
            data: series.current.map(p => p[metric]), borderColor: primary, backgroundColor: line ? primary + '12' : series.current.map(p => p.partial ? primary + 'cc' : primary),
            borderWidth: line ? 2 : 0, borderRadius: 3, maxBarThickness: 38, fill: line, tension: 0,
            pointRadius: series.current.map((p, i) => p.partial || series.current.length < 3 || isolated(series.current, i) ? 4 : 0), pointStyle: series.current.map(p => p.partial ? 'triangle' : 'circle'), pointHitRadius: 12, spanGaps: false,
        }];
        if (state.compare) datasets.push({
            label: __('Previous period', 'wp-slimstat'), period: 'previous', type: 'line', data: series.previous.map(p => p[metric]),
            borderColor: muted, backgroundColor: muted, borderDash: [5, 4], borderWidth: 2,
            pointBackgroundColor: colors.getPropertyValue('--ss-surface').trim(),
            pointRadius: series.previous.map((p, i) => series.previous.length < 3 || isolated(series.previous, i) ? 4 : 0), pointHitRadius: 12, tension: 0, spanGaps: false, order: -1,
        });
        // Index-mode tooltips skip null points, so an invisible baseline point keeps expired intervals hoverable.
        const gap = series.current.map(p => p[metric] === null ? 0 : null);
        if (gap.some(v => v !== null)) datasets.push({
            label: __('Selected period', 'wp-slimstat'), period: 'current', gap: true, type: 'line', data: gap, showLine: false,
            borderColor: text, backgroundColor: text, pointRadius: 0, pointHoverRadius: 0, pointHitRadius: 12, order: -2,
        });
        dashboard.querySelector('[data-chart-empty]').hidden = series.current.some(p => p[metric] !== null);
        if (chart) chart.destroy();
        chart = new Chart(performance.querySelector('canvas'), {
            type: 'bar', data: { labels: series.current.map(p => p.short), datasets },
            options: {
                responsive: true, maintainAspectRatio: false,
                animation: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? false : { duration: 180 },
                interaction: { intersect: false, mode: 'index' },
                plugins: {
                    legend: { display: false },
                    tooltip: { padding: 12, displayColors: true, callbacks: {
                        title: items => items.length ? series.current[items[0].dataIndex].label : '',
                        label: item => item.dataset.label + ': ' + series[item.dataset.period][item.dataIndex].formatted[metric],
                        afterBody: items => {
                            if (!items.length) return [];
                            const index = items[0].dataIndex, point = series.current[index];
                            const notes = [pointNote(point)];
                            // translators: 1: visits with an order, 2: eligible tracked visits.
                            if (metric === 'rate') notes.push(sprintf(__('%1$s buying / %2$s eligible visits', 'wp-slimstat'), point.buyers, point.visits));
                            if (state.compare) {
                                const before = series.previous[index];
                                notes.push(before.label, pointNote(before));
                                // A null previous point has no tooltip item of its own.
                                if (before[metric] === null) notes.push(__('Previous period', 'wp-slimstat') + ': ' + before.formatted[metric]);
                            }
                            return notes.filter(Boolean);
                        },
                    } },
                },
                scales: {
                    x: { grid: { display: false }, border: { display: false }, ticks: { color: text, maxTicksLimit: 8, maxRotation: 0, font: { size: 11 } } },
                    y: { beginAtZero: true, suggestedMax: metric === 'rate' ? 1 : undefined, border: { display: false }, grid: { color: colors.getPropertyValue('--ss-border-soft').trim() }, ticks: { color: text, maxTicksLimit: 5, precision: metric === 'rate' ? 2 : 0, /* matches the label's digits, so no two ticks read the same */ callback: v => Number(v).toLocaleString(document.documentElement.lang, { maximumFractionDigits: metric === 'rate' ? 2 : 0 }) + (metric === 'rate' ? '%' : ''), font: { size: 11 } } },
                },
            },
        });
    }
    function openLinkedReport() {
        if (reportHashHandled) return;
        if (window.location.hash === '#ss-ec-build-box') {
            const builder = root()?.querySelector('#ss-ec-build-box'); if (!builder) return;
            reportHashHandled = true;
            builder.closest('[data-ec-saved]').open = true; builder.open = true;
            const name = builder.querySelector('input'); name?.focus(); name?.scrollIntoView({ block: 'center' });
            return;
        }
        if (!window.location.hash.startsWith('#ss-ec-panel-')) return;
        const panel = document.getElementById(window.location.hash.slice(1));
        if (!panel || !root()?.contains(panel) || !panel.matches('.ss-ec-report')) return;
        reportHashHandled = true;
        if (Number(panel.dataset.resultLimit) < 1000) setTimeout(() => window.SlimStatEcommerce.refresh(), 0);
        selectTab(document.getElementById(panel.getAttribute('aria-labelledby')), false);
        expand(panel, true, false);
        panel.focus({ preventScroll: true });
        panel.scrollIntoView({ block: 'center' });
    }
    setInterval(() => {
        const updated = root()?.querySelector('.ss-ec-updated'); if (!updated) return;
        const minutes = Math.floor((Date.now() - updated.dataset.at) / 60000);
        updated.textContent = minutes < 1 ? __('Updated just now', 'wp-slimstat') : sprintf(__('Updated %d min ago', 'wp-slimstat'), minutes);
    }, 30000);
    window.addEventListener('hashchange', () => { reportHashHandled = false; openLinkedReport(); });
    function init() {
        const dashboard = root(); if (!dashboard) return;
        // Offer only dimensions with authorized drilldowns, including lazily loaded reports.
        const menu = document.getElementById('slimstat-filter-name');
        if (menu && window.SlimStatAdmin.get_current_tab() === 'slimview7') {
            let group = menu.querySelector('optgroup[data-store-filters]');
            dashboard.querySelectorAll('[data-ec-filter]').forEach(panel => {
                const key = panel.dataset.ecFilter;
                if (!panel.querySelector('a.slimstat-filter-link') || menu.querySelector('option[value="' + key + '"]')) return;
                if (!group) {
                    group = document.createElement('optgroup');
                    group.setAttribute('data-store-filters', '');
                    group.label = __('Ecommerce', 'wp-slimstat');
                    menu.insertBefore(group, menu.options[1] || null);
                }
                const option = new Option(panel.dataset.ecLabel, key);
                option.setAttribute('data-store-filter', '');
                group.append(option);
            });
        }
        const saved = dashboard.querySelector('[data-ec-saved]');
        if (saved && !state.segments) { const initial = JSON.parse(saved.dataset.initial); state.segments = Object.keys(initial.segments || {}).length ? initial.segments : null; state.cohorts = initial.cohorts || state.cohorts; }
        // A saved comparison already includes the secondary data in this response.
        // Set the state before opening the disclosure, so its toggle cannot refresh away a form.
        if (dashboard.querySelector('[data-ec-comparison]')) {
            state.more = true;
            // Keep comparisons through the native date picker and filter form. Never serialize labels.
            const url = new URL(location.href);
            if (state.segments && url.searchParams.get('page') === 'slimview7') {
                const { dimension, a, b } = state.segments;
                if ([a, b].every(value => /^[a-z0-9_-]{0,64}$/i.test(value))) {
                    url.searchParams.set('ec_compare', [dimension, a, b].join(':'));
                    history.replaceState(history.state, '', url);
                }
            }
        }
        const more = dashboard.querySelector('#ss-ec-more');
        if (state.more && more) more.open = true;
        const updated = dashboard.querySelector('.ss-ec-updated'); if (updated) updated.dataset.at = Date.now();
        const interval = dashboard.querySelector('[data-interval]'); if (interval) state.interval = interval.value;
        dashboard.querySelectorAll('.ss-ec-card').forEach(card => {
            const tab = document.getElementById(state.tabs[card.getAttribute('aria-label')]);
            if (tab && card.contains(tab)) selectTab(tab, false);
        });
        dashboard.querySelectorAll('[data-ec-comparison-series]').forEach(canvas => {
            if (!window.Chart) return;
            const series = JSON.parse(canvas.dataset.ecComparisonSeries);
            if (Chart.getChart(canvas)) Chart.getChart(canvas).destroy();
            new Chart(canvas, { type: 'line', data: {
                labels: series[0].points.map(point => point.short),
                datasets: series.map((group, index) => ({ label: group.label, data: group.points.map(point => point.net),
                    borderColor: index ? '#757575' : '#2271b1', borderDash: index ? [5, 4] : [], borderWidth: 2, pointRadius: 2, spanGaps: false }))
            }, options: { responsive: true, maintainAspectRatio: false, animation: false, interaction: { intersect: false, mode: 'index' } } });
        });
        dashboard.querySelectorAll('.ss-ec-report').forEach(panel => {
            const sort = state.sort[panel.dataset.dimension];
            if (sort) { panel.querySelector('[data-rank-metric]').value = sort.metric; panel.querySelector('[data-sort]').setAttribute('aria-pressed', String(sort.ascending)); }
            expand(panel, Boolean(state.expanded[panel.dataset.dimension]), false);
        });
        draw();
        openLinkedReport();
    }
    function failedRefresh(inside) {
        if (!root()) {
            inside.replaceChildren();
            const block = document.createElement('div'); block.className = 'ss-ec ss-ec-state'; block.setAttribute('data-ecommerce', '');
            const feedback = document.createElement('p'); feedback.className = 'ss-ec-feedback'; feedback.setAttribute('role', 'alert');
            const retry = document.createElement('button'); retry.type = 'button'; retry.className = 'button refresh'; retry.textContent = __('Retry', 'wp-slimstat');
            block.append(feedback, retry); inside.append(block);
        }
        const series = root().querySelector('[data-series]');
        if (series) {
            state.interval = JSON.parse(series.dataset.series).interval;
            root().querySelector('[data-interval]').value = state.interval;
        }
        root().querySelectorAll('[data-pending]').forEach(text => { text.textContent = text.dataset.pending; });
        clearTimeout(feedbackTimer);
        root().querySelector('.ss-ec-feedback')?.classList.remove('screen-reader-text', 'ss-ec-toast');
        announce(__('Could not refresh. Any displayed figures are from the previous response. Retry to get current data.', 'wp-slimstat'));
    }
    window.SlimStatEcommerce = {
        // Use the report's exact values and labels without another order query.
        filterOptions: function (dimension, later) {
            const panel = root()?.querySelector('[data-ec-filter="' + CSS.escape(dimension) + '"]');
            // A list under "More reports" may not be loaded yet: load it now and hand its values over.
            if (later && panel?.querySelector('[data-pending]')) {
                state.more = true;
                this.refresh().then(() => later(this.filterOptions(dimension)));
            }
            const options = [];
            panel?.querySelectorAll('a.slimstat-filter-link').forEach(link => {
                const expression = new URL(link.href).searchParams.get('fs[' + dimension + ']');
                if (!expression?.startsWith('equals ')) return;
                const label = link.closest('li')?.querySelector('.ss-ec-rank-name')?.firstChild?.textContent || link.textContent;
                options.push({ value: expression.slice(7), label: label.trim() });
            });
            return options;
        },
        refresh: function () {
            const payload = { action: 'slimstat_load_report', security: $('#meta-box-order-nonce').val(), page: window.SlimStatAdmin.get_current_tab(), report_id: 'slim_p10_01', ecommerce_interval: state.interval };
            $('#slimstat-filters-form .slimstat-post-filter').each(function () { payload[this.name] = this.value; });
            if (window.SlimStatAdminParams.network_scope_nonce) { payload.slimstat_network_scope = 1; payload.slimstat_network_nonce = window.SlimStatAdminParams.network_scope_nonce; }
            payload.ecommerce_sort = state.sort;
            payload.ecommerce_expanded = Object.keys(state.expanded).filter(key => state.expanded[key]);
            payload.ecommerce_more = state.more || state.segments || state.cohorts ? '1' : '0';
            if (state.segments) payload.ecommerce_segments = state.segments;
            if (state.cohorts) payload.ecommerce_cohorts = '1';
            const params = new URLSearchParams(location.search);
            const view = params.get('ec_view');
            if (!state.segments && params.has('ec_compare')) payload.ecommerce_compare = params.get('ec_compare');
            if (view) payload.ecommerce_view = view;
            const key = JSON.stringify(payload);
            if (request && key === requestKey) return request.then(function () {}, function () {});
            const token = ++serial;
            if (request) request.abort();
            requestKey = key;
            const inside = document.querySelector('#slim_p10_01 .inside');
            const active = document.activeElement;
            const focusComparison = active?.closest('[data-ec-segments], [data-ec-preset]');
            const focusInterval = active && active.matches('[data-interval]');
            const focusRefresh = active && active.matches('.ss-ec .refresh');
            const focusDisclosure = active?.matches('details[id]') ? active.id : null;
            const focusMore = active?.matches('#ss-ec-more > summary');
            const focusRank = active?.matches('[data-rank-metric],[data-sort]') ? { dimension: active.closest('[data-dimension]').dataset.dimension, selector: active.matches('[data-sort]') ? '[data-sort]' : '[data-rank-metric]' } : null;
            const focusExpanded = active?.matches('[data-expand]') ? active.closest('[data-dimension]').dataset.dimension : null;
            const manual = Boolean(root());
            if (root()) { root().classList.add('is-loading'); root().setAttribute('aria-busy', 'true'); announce(__('Updating reports…', 'wp-slimstat')); }
            else { inside.innerHTML = '<div class="ss-ec-skeleton" aria-hidden="true"><div></div><div></div><div></div></div>'; inside.setAttribute('aria-busy', 'true'); }
            request = $.ajax({ method: 'POST', url: window.ajaxurl, data: payload, timeout: 45000 })
                .done(response => {
                    if (token !== serial) return;
                    const wrapper = document.createElement('div'); wrapper.innerHTML = response;
                    if (!wrapper.querySelector('[data-ecommerce]')) { failedRefresh(inside); return; }
                    // Capture at response time: a merchant may open or edit a form while data loads.
                    const disclosures = ['[data-ec-saved]', '[data-ec-saved] details', '.ss-ec-comparison-report', '.ss-ec-cohorts'];
                    const open = disclosures.filter(selector => root()?.querySelector(selector)?.open);
                    const drafts = [...(root()?.querySelectorAll('form[data-ec-save]') || [])].map(form => ({
                        fields: [...form.elements].filter(field => field.name).map(field => [field.name, field.value]),
                        focus: form.contains(document.activeElement) ? document.activeElement.name : null,
                    }));
                    root()?.querySelectorAll('canvas').forEach(canvas => window.Chart?.getChart(canvas)?.destroy());
                    chart = null;
                    inside.replaceChildren(...wrapper.childNodes); init();
                    open.forEach(selector => { const detail = root().querySelector(selector); if (detail) detail.open = true; });
                    root().querySelectorAll('form[data-ec-save]').forEach((form, index) => {
                        const draft = drafts[index]; if (!draft) return;
                        draft.fields.forEach(([name, value]) => {
                            const field = form.elements.namedItem(name); if (!field) return;
                            field.value = value;
                            if (name === 'dimension' || name === 'filter_dimension') field.dispatchEvent(new Event('change', { bubbles: true }));
                        });
                        if (draft.focus) form.elements.namedItem(draft.focus)?.focus();
                    });
                    announce(__('Reports refreshed', 'wp-slimstat'), manual);
                    if (focusComparison) root().querySelector('[data-ec-segments] button[type=submit]')?.focus({ preventScroll: true });
                    if (focusInterval) root().querySelector('[data-interval]')?.focus();
                    if (focusRefresh) root().querySelector('.refresh')?.focus();
                    if (focusDisclosure) { const detail = document.getElementById(focusDisclosure); if (detail) { detail.tabIndex = -1; detail.focus({ preventScroll: true }); detail.scrollIntoView({ block: 'center' }); } }
                    if (focusMore) root().querySelector('#ss-ec-more > summary')?.focus({ preventScroll: true });
                    if (focusRank) root().querySelector('[data-dimension="' + focusRank.dimension + '"] ' + focusRank.selector)?.focus();
                    if (focusExpanded) root().querySelector('[data-dimension="' + focusExpanded + '"] [data-expand]')?.focus();
                })
                .fail((_xhr, reason) => {
                    if (token !== serial || reason === 'abort') return;
                    failedRefresh(inside);
                })
                .always(() => {
                    if (token !== serial) return;
                    request = null; inside.removeAttribute('aria-busy');
                    if (root()) { root().classList.remove('is-loading'); root().removeAttribute('aria-busy'); }
                });
            // The native report queue continues after a failed report. Keep its
            // settled-promise contract while retaining the abortable request here.
            return request.then(function () {}, function () {});
        },
    };
    document.addEventListener('click', event => {
        const target = event.target.closest('button,a'); if (!target || !root()?.contains(target)) return;
        if (target.matches('[data-chart-metric]')) {
            if (target.dataset.proLocked) {
                const unlock = root().querySelector('#ss-ec-unlock');
                (unlock.querySelector('a') || unlock).focus();
                return;
            }
            state.metric = target.dataset.chartMetric; draw();
        }
        if (target.matches('[role=tab]')) selectTab(target, false);
        if (target.matches('[data-expand]')) { const panel = target.closest('.ss-ec-report'), open = target.getAttribute('aria-expanded') !== 'true'; expand(panel, open, false); if (open && Number(panel.dataset.resultLimit) < 1000) window.SlimStatEcommerce.refresh(); }
        if (target.matches('[data-page-step]')) { const panel = target.closest('.ss-ec-report'); state.pages[panel.dataset.dimension] += Number(target.dataset.pageStep); rank(panel); }
        if (target.matches('[data-sort]')) { target.setAttribute('aria-pressed', String(target.getAttribute('aria-pressed') !== 'true')); rank(target.closest('.ss-ec-report')); window.SlimStatEcommerce.refresh(); }
        if (target.matches('[data-open-report]')) {
            const panel = root().querySelector('[data-dimension="' + target.dataset.openReport + '"]');
            if (panel) { selectTab(document.getElementById(panel.getAttribute('aria-labelledby')), false); expand(panel, true, false); panel.focus({ preventScroll: true }); panel.scrollIntoView({ block: 'center' }); }
        }
        if (target.matches('a[href^="#"]:not(.refresh)')) {
            const destination = document.querySelector(target.getAttribute('href'));
            if (destination) { event.preventDefault(); if (destination.tagName === 'DETAILS') destination.open = true; for (let parent = destination.parentElement; parent && root()?.contains(parent); parent = parent.parentElement) { if (parent.tagName === 'DETAILS') parent.open = true; } destination.tabIndex = -1; destination.focus(); destination.scrollIntoView({ block: 'center' }); }
        }
        if (target.matches('[data-ec-preset]')) { state.segments = JSON.parse(target.dataset.ecPreset); window.SlimStatEcommerce.refresh(); }
        if (target.matches('[data-ec-clear-comparison]')) {
            state.segments = null;
            const url = new URL(location.href);
            url.searchParams.delete('ec_compare');
            url.searchParams.delete('ec_view');
            history.replaceState(history.state, '', url);
            window.SlimStatEcommerce.refresh();
        }
        if (target.matches('[data-ec-export]')) announce(__('CSV download requested for the current report and filters.', 'wp-slimstat'), true);
    });
    document.addEventListener('change', event => {
        if (!root()?.contains(event.target)) return;
        if (event.target.matches('[data-compare]')) { state.compare = event.target.checked; draw(); }
        if (event.target.matches('[data-interval]')) { state.interval = event.target.value; window.SlimStatEcommerce.refresh(); }
        if (event.target.matches('[data-rank-metric]')) { rank(event.target.closest('.ss-ec-report')); window.SlimStatEcommerce.refresh(); }
    });
    function saveView(container, config, remove) {
        const status = container.querySelector('[data-ec-save-status]');
        const buttons = container.querySelectorAll('button'); buttons.forEach(button => { button.disabled = true; });
        status.textContent = __('Saving…', 'wp-slimstat');
        $.ajax({ url: window.SlimStatAdminParams.ajaxurl || window.ajaxurl, type: 'POST', dataType: 'json',
            data: { action: 'slimstat_store_view', security: container.dataset.security, config: config ? JSON.stringify(config) : '', delete: remove || '' }
        }).done(response => {
            if (!response.success) { status.textContent = response.data?.message || __('Could not save this view.', 'wp-slimstat'); return; }
            if (response.data.url) { window.location.assign(response.data.url); return; }
            container.querySelector('[data-ec-delete="' + remove + '"]')?.closest('li').remove();
            status.textContent = response.data.message;
        }).fail(xhr => { status.textContent = xhr.responseJSON?.data?.message || __('Could not save this view. Try again.', 'wp-slimstat'); })
            .always(() => buttons.forEach(button => { button.disabled = false; }));
    }
    document.addEventListener('click', event => {
        const button = event.target.closest('[data-ec-delete]');
        if (button && root()?.contains(button)) saveView(button.closest('[data-ec-saved]'), null, button.dataset.ecDelete);
    });
    document.addEventListener('submit', event => {
        if (!event.target.matches('[data-ec-save]') || !root()?.contains(event.target)) return;
        event.preventDefault();
        const form = event.target, config = JSON.parse(form.dataset.config);
        Object.assign(config, Object.fromEntries(new FormData(form)));
        config.segments = state.segments || {}; config.cohorts = state.cohorts;
        saveView(form.closest('[data-ec-saved]'), config);
    });
    document.addEventListener('change', event => {
        const form = event.target.closest('form[data-ec-metrics]');
        if (!form || event.target.name !== 'dimension') return;
        const supported = JSON.parse(form.dataset.ecMetrics)[event.target.value] || [];
        const select = form.elements.metric;
        [...select.options].forEach(option => { option.disabled = !supported.includes(option.value); });
        if (!supported.includes(select.value)) select.value = supported[0];
    });
    document.addEventListener('change', event => {
        if (!event.target.matches('[data-ec-filter-dimension]')) return;
        const form = event.target.closest('form'), select = form.querySelector('[data-ec-filter-value]');
        const options = JSON.parse(form.dataset.options)[event.target.value] || [];
        select.replaceChildren(...options.map(row => new Option(row.label, row.value)));
        select.required = !!event.target.value;
        if (event.target.value && !options.length) select.append(new Option(__('No matching groups. Change the date range or filters.', 'wp-slimstat'), ''));
        select.setCustomValidity(event.target.value && !options.length ? __('Choose an available group.', 'wp-slimstat') : '');
        form.querySelector('[data-ec-filter-label]').hidden = !event.target.value;
    });
    document.addEventListener('toggle', event => {
        if (['ss-ec-more', 'ss-ec-build-box'].includes(event.target.id) && event.target.open && !state.more) {
            state.more = true; window.SlimStatEcommerce.refresh();
        }
    }, true);
    document.addEventListener('submit', event => {
        if (event.target.matches('[data-ec-cohorts]')) { event.preventDefault(); state.cohorts = true; window.SlimStatEcommerce.refresh(); return; }
        if (!event.target.matches('[data-ec-segments]')) return;
        event.preventDefault();
        const form = event.target;
        state.segments = Object.fromEntries(new FormData(form));
        window.SlimStatEcommerce.refresh();
    });
    document.addEventListener('change', event => {
        if (!event.target.matches('[data-ec-segment-dimension]')) return;
        const form = event.target.closest('form');
        const options = JSON.parse(form.dataset.options)[event.target.value] || [];
        form.querySelectorAll('[data-ec-segment-value]').forEach((select, index) => {
            select.replaceChildren(...options.map(row => new Option(row.label, row.value)));
            select.selectedIndex = Math.min(index, options.length - 1);
        });
    });
    document.addEventListener('keydown', event => {
        if (!root()?.contains(event.target)) return;
        const tab = event.target.closest('[role=tab]');
        if (tab && ['ArrowLeft','ArrowRight','Home','End'].includes(event.key)) {
            event.preventDefault(); const tabs = Array.from(tab.parentElement.children); const rtl = document.documentElement.dir === 'rtl';
            let next = tabs.indexOf(tab) + ((event.key === 'ArrowRight') !== rtl ? 1 : -1);
            if (event.key === 'Home') next = 0; if (event.key === 'End') next = tabs.length - 1;
            selectTab(tabs[(next + tabs.length) % tabs.length], true);
        }
        if (event.key === 'Escape') {
            const details = event.target.closest('details[open]');
            const panel = event.target.closest('.ss-ec-report');
            if (details) { details.open = false; details.querySelector('summary').focus(); }
            else if (panel && state.expanded[panel.dataset.dimension]) expand(panel, false, true);
        }
    });
    $(init);
})(jQuery);
