const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync(`${__dirname}/../admin/assets/js/migration.js`, 'utf8');

function createHarness(steps, ajaxResponder) {
    class El {
        constructor(tag, attrs = {}) {
            this.tag = tag.toLowerCase();
            this.attrs = {};
            this.props = {};
            this.classes = new Set();
            this.children = [];
            this.parent = null;
            this.textContent = '';
            this.htmlContent = '';
            this.handlers = {};
            for (const [k, v] of Object.entries(attrs)) {
                if (k === 'class') String(v).split(/\s+/).filter(Boolean).forEach((c) => this.classes.add(c));
                else if (k === 'text') this.textContent = String(v);
                else if (k === 'html') this.htmlContent = String(v);
                else this.attrs[k] = String(v);
            }
        }
        append(child) {
            if (child instanceof El) {
                child.parent = this;
                this.children.push(child);
            } else if (child != null) {
                this.htmlContent += String(child);
            }
        }
        allDescendants() {
            const out = [];
            for (const c of this.children) {
                out.push(c, ...c.allDescendants());
            }
            return out;
        }
        matches(sel) {
            const parts = sel.trim().split(/\s+/);
            if (parts.length === 1) return this.matchesSimple(parts[0]);
            if (!this.matchesSimple(parts[parts.length - 1])) return false;
            let anc = this.parent;
            let idx = parts.length - 2;
            while (anc && idx >= 0) {
                if (anc.matchesSimple(parts[idx])) idx--;
                anc = anc.parent;
            }
            return idx < 0;
        }
        matchesSimple(simple) {
            if (simple.startsWith('#')) return this.attrs.id === simple.slice(1);
            if (simple.startsWith('.')) return this.classes.has(simple.slice(1));
            return this.tag === simple.toLowerCase();
        }
    }

    const root = new El('div', { class: 'slimstat-migration' });
    const add = (parent, tag, attrs) => {
        const el = new El(tag, attrs);
        parent.append(el);
        return el;
    };
    add(root, 'div', { id: 'slimstat-status-note' });
    add(root, 'span', { id: 'slimstat-metrics-total' });
    add(root, 'span', { id: 'slimstat-metrics-completed' });
    add(root, 'span', { id: 'slimstat-metrics-remaining' });
    add(root, 'span', { id: 'slimstat-metrics-elapsed' });
    add(root, 'div', { class: 'progress' });
    add(root, 'div', { class: 'bar' });
    add(root, 'span', { id: 'slimstat-progress-percent' });
    add(root, 'span', { class: 'slimstat-status-badge' });
    add(root, 'span', { class: 'slimstat-status-text' });
    add(root, 'button', { id: 'slimstat-start-migration' });
    add(root, 'button', { id: 'slimstat-run-online-optimizations' });
    add(root, 'span', { id: 'slimstat-online-status' });
    add(root, 'ul', { id: 'slimstat-migration-list' });
    add(root, 'ul', { id: 'slimstat-online-migration-list' });
    add(root, 'ul', { id: 'slimstat-optional-migration-list' });
    add(root, 'a', { id: 'slimstat-back-dashboard' });

    const doc = { _isDoc: true, delegated: [] };
    const queryAll = (selector, scopeEl = root) => {
        const sels = selector.split(',').map((s) => s.trim()).filter(Boolean);
        const pool = [scopeEl, ...scopeEl.allDescendants()];
        const seen = new Set();
        const found = [];
        for (const s of sels) {
            for (const el of pool) {
                if (!seen.has(el) && el.matches(s)) {
                    seen.add(el);
                    found.push(el);
                }
            }
        }
        return found;
    };

    const wrap = (els) => {
        const list = Array.isArray(els) ? els : els ? [els] : [];
        const obj = {
            length: list.length,
            [Symbol.iterator]: () => list[Symbol.iterator](),
            0: list[0],
            empty() {
                list.forEach((e) => { e.children = []; e.textContent = ''; e.htmlContent = ''; });
                return obj;
            },
            append(...args) {
                for (const el of list) {
                    for (const a of args) {
                        if (a && a._isJQ) a._els.forEach((c) => el.append(c));
                        else el.append(a);
                    }
                }
                return obj;
            },
            text(v) {
                if (arguments.length === 0) return list[0] ? list[0].textContent : '';
                list.forEach((e) => { e.textContent = String(v); });
                return obj;
            },
            css() { return obj; },
            show() { return obj; },
            toggle() { return obj; },
            remove() { return obj; },
            addClass(cls) {
                String(cls).split(/\s+/).filter(Boolean).forEach((c) => list.forEach((e) => e.classes.add(c)));
                return obj;
            },
            removeClass(cls) {
                String(cls).split(/\s+/).filter(Boolean).forEach((c) => list.forEach((e) => e.classes.delete(c)));
                return obj;
            },
            attr(k, v) {
                if (arguments.length === 1) return list[0] ? list[0].attrs[k] : undefined;
                list.forEach((e) => { e.attrs[k] = String(v); });
                return obj;
            },
            prop(k, v) {
                if (arguments.length === 1) return list[0] ? Boolean(list[0].props[k]) : false;
                list.forEach((e) => { e.props[k] = v; });
                return obj;
            },
            data(k) {
                return list[0] ? list[0].attrs['data-' + k] : undefined;
            },
            find(sel) {
                const res = [];
                list.forEach((e) => queryAll(sel, e).forEach((m) => { if (m !== e && !res.includes(m)) res.push(m); }));
                return wrap(res);
            },
            filter(fn) {
                return wrap(list.filter((e, i) => fn.call(e, i, e)));
            },
            each(fn) {
                list.forEach((e, i) => fn.call(e, i, e));
                return obj;
            },
            on(ev, selOrFn, fn) {
                if (list[0] === doc && typeof selOrFn === 'string') {
                    doc.delegated.push({ ev, sel: selOrFn, fn });
                } else {
                    const cb = typeof selOrFn === 'function' ? selOrFn : fn;
                    list.forEach((e) => { (e.handlers[ev] = e.handlers[ev] || []).push(cb); });
                }
                return obj;
            },
            _isJQ: true,
            _els: list,
        };
        return obj;
    };

    const readyCallbacks = [];
    const inflight = [];

    function jQuery(arg, attrs) {
        if (typeof arg === 'function') {
            readyCallbacks.push(arg);
            return;
        }
        if (arg === doc) return wrap(doc);
        if (arg instanceof El) return wrap(arg);
        if (typeof arg === 'string') {
            const tagMatch = arg.match(/^<([a-z0-9]+)\/?>$/i);
            if (tagMatch) return wrap(new El(tagMatch[1], attrs));
            return wrap(queryAll(arg));
        }
        return wrap([]);
    }
    jQuery.extend = (...objs) => Object.assign({}, ...objs);
    jQuery.ajax = (opts) => {
        const d = {
            _done: [],
            _fail: [],
            _resolved: null,
            _rejected: null,
            done(fn) {
                if (this._resolved) fn(...this._resolved);
                else this._done.push(fn);
                return this;
            },
            fail(fn) {
                if (this._rejected) fn(...this._rejected);
                else this._fail.push(fn);
                return this;
            },
        };
        const req = {
            opts,
            resolve(resp) { d._resolved = [resp]; d._done.forEach((fn) => fn(resp)); },
            reject(xhr, status) { d._rejected = [xhr, status]; d._fail.forEach((fn) => fn(xhr, status)); },
        };
        inflight.push(req);
        if (ajaxResponder) ajaxResponder(req);
        return d;
    };

    const context = {
        jQuery,
        document: doc,
        Date,
        setInterval: () => 1,
        clearInterval: () => {},
        SlimstatMigration: {
            ajaxUrl: '/wp-admin/admin-ajax.php',
            nonce: 'n1',
            steps,
            diagnostics: [],
            labels: {
                running: 'Running...',
                runningShort: 'Running',
                inProgress: 'In progress',
                done: 'Done',
                failed: 'Failed',
                idle: 'Idle',
                details: 'Details',
                runThisStep: 'Run this step',
                notComplete: 'Not complete',
                timedOut: 'Timed out',
                requestFailed: 'Request failed',
                failedHelp: 'Failed help',
                repairHelp: 'Repair help',
                allFinished: 'All finished',
                runningOnlineOptimizations: 'Running online optimizations...',
                onlineOptimizationsDone: 'All online optimizations finished.',
                onlineOptimizationsFailed: 'Online optimization failed.',
            },
        },
    };
    vm.createContext(context);
    vm.runInContext(source, context);
    readyCallbacks.forEach((fn) => fn());

    const click = (selector) => {
        const els = queryAll(selector);
        assert(els.length > 0, `expected element for ${selector}`);
        const el = els[0];
        const evt = { preventDefault() {} };
        (el.handlers.click || []).forEach((fn) => fn.call(el, evt));
        doc.delegated.forEach((d) => {
            if (d.ev === 'click' && el.matches(d.sel)) d.fn.call(el, evt);
        });
    };

    return { jQuery, queryAll, click, inflight };
}

const sampleSteps = [
    { id: 'req-1', name: 'Required Step', desc: 'Req', optional: false, online: false },
    { id: 'online-1', name: 'Online 1', summary: 'Fast index 1', desc: 'Details 1', optional: true, online: true },
    { id: 'online-2', name: 'Online 2', summary: 'Fast index 2', desc: 'Details 2', optional: true, online: true },
    { id: 'heavy-1', name: 'Heavy 1', summary: 'Table rebuild', desc: 'Details heavy', optional: true, online: false },
];

// 1. Initial metrics count REQUIRED steps only, and steps route to their respective lists.
{
    const h = createHarness(sampleSteps);
    assert.equal(h.jQuery('#slimstat-metrics-total').text(), '1', 'initialTotal must count only required steps');
    assert.equal(h.jQuery('#slimstat-metrics-remaining').text(), '1', 'initial remaining must count only required steps');
    assert.equal(h.queryAll('#slimstat-migration-list .slimstat-migration-step').length, 1);
    assert.equal(h.queryAll('#slimstat-online-migration-list .slimstat-migration-step').length, 2);
    assert.equal(h.queryAll('#slimstat-optional-migration-list .slimstat-migration-step').length, 1);
}

// 2. Clicking one optional button locks ALL action buttons while in flight and restores unfinished ones on settle.
{
    const h = createHarness(sampleSteps);
    h.click('#slimstat-step-online-1 .slimstat-run-step');
    assert.equal(h.inflight.length, 1);
    assert.equal(h.inflight[0].opts.data.migration, 'online-1');
    assert.equal(h.jQuery('#slimstat-start-migration').prop('disabled'), true, 'start button must disable during single step');
    assert.equal(h.jQuery('#slimstat-run-online-optimizations').prop('disabled'), true, 'online-all button must disable during single step');
    assert.equal(h.jQuery('#slimstat-step-online-2 .slimstat-run-step').prop('disabled'), true, 'sibling step button must disable');
    assert.equal(h.jQuery('#slimstat-step-heavy-1 .slimstat-run-step').prop('disabled'), true, 'advanced step button must disable');

    h.inflight[0].resolve({ success: true, data: { remaining: false } });
    assert.equal(h.jQuery('#slimstat-step-online-1 .slimstat-run-step').prop('disabled'), true, 'completed step stays disabled');
    assert.equal(h.jQuery('#slimstat-step-online-2 .slimstat-run-step').prop('disabled'), false, 'remaining online step re-enabled');
    assert.equal(h.jQuery('#slimstat-run-online-optimizations').prop('disabled'), false, 'online-all stays enabled while online-2 remains');
    assert.equal(h.jQuery('#slimstat-start-migration').prop('disabled'), false, 'start button re-enabled');
}

// 3. "Run Online Optimizations" runs online steps sequentially, stops on failure with server message, and allows retry to completion.
{
    const posted = [];
    let failSecondOnce = true;
    const h = createHarness(sampleSteps, (req) => {
        const id = req.opts.data.migration;
        posted.push(id);
        if (id === 'online-2' && failSecondOnce) {
            failSecondOnce = false;
            req.resolve({ success: false, data: { message: 'The database table was busy (lock timeout).' } });
            return;
        }
        req.resolve({ success: true, data: { remaining: false } });
    });

    h.click('#slimstat-run-online-optimizations');
    assert.deepEqual(posted, ['online-1', 'online-2'], 'must run online steps in order and never touch req-1 or heavy-1');
    assert.equal(h.jQuery('#slimstat-online-status').text(), 'The database table was busy (lock timeout).');
    assert.equal(h.jQuery('#slimstat-step-online-2 .slimstat-step-message').text(), 'The database table was busy (lock timeout).');
    assert.equal(h.jQuery('#slimstat-step-online-1 .slimstat-run-step').prop('disabled'), true, 'online-1 already done');
    assert.equal(h.jQuery('#slimstat-step-online-2 .slimstat-run-step').prop('disabled'), false, 'failed online-2 re-enabled for retry');
    assert.equal(h.jQuery('#slimstat-run-online-optimizations').prop('disabled'), false, 'online-all re-enabled for retry');

    // Retry clicks "Run Online Optimizations" again -> skips already-done online-1 and finishes online-2.
    h.click('#slimstat-run-online-optimizations');
    assert.deepEqual(posted, ['online-1', 'online-2', 'online-2'], 'retry must skip completed online-1 and run only remaining online-2');
    assert.equal(h.jQuery('#slimstat-online-status').text(), 'All online optimizations finished.');
    assert.equal(h.jQuery('#slimstat-run-online-optimizations').prop('disabled'), true, 'online-all disables once every online step is done');
    assert.equal(h.jQuery('#slimstat-step-heavy-1 .slimstat-run-step').prop('disabled'), false, 'advanced heavy step stays untouched and enabled');
}

console.log('PASS: migration UI separates required/online/advanced steps, locks buttons during runs, and handles online batch retry');
