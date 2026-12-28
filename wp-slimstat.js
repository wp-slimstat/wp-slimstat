
/**
 * SlimStat: Browser tracking helper (refactored for maintainability)
 * Public API surface preserved (SlimStat.*) while internals modernized and scoped.
 * NOTE: Legacy browsers still supported via simple polyfills below.
 */
// eslint-disable-next-line no-var
var OFFLINE_MAX_AGE = 30 * 60 * 1000;
var SlimStat = (function () {
    var BASE64_KEY_STR = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789._-";
    var fingerprintHash = "";
    var lastPageviewPayload = "";
    var lastPageviewSentAt = 0;
    var inflightPageview = false;
    // Queue to enforce sequential sending order for tracking requests
    var requestQueue = [];
    var consentGeneration = 0;
    var queueInFlight = false;
    var offlineInFlight = {};
    var MAX_QUEUE_ATTEMPTS = 4;
    var QUEUE_HIGH_WATERMARK = 80; // drop low-priority if exceeded
    var lastInteractionPayload = "";
    var lastInteractionTime = 0;
    var PENDING_INTERACTIONS_LIMIT = 20;

    // Initialize these variables with default values to prevent runtime errors
    var pendingInteractions = [];
    var loadOfflineQueue = function () {
        return [];
    };
    var saveOfflineQueue = function () {};
    var currentSlimStatParams = function () {
        return {};
    };
    var pageviewInProgress = false;

    function bufferInteraction(raw) {
        if (pendingInteractions.length >= PENDING_INTERACTIONS_LIMIT) pendingInteractions.shift();
        pendingInteractions.push(raw);
    }

    function flushPendingInteractions() {
        if (!pendingInteractions.length) return;
        var params = currentSlimStatParams();
        if (!params.id || parseInt(params.id, 10) <= 0) return; // still can't flush
        while (pendingInteractions.length) {
            var raw = pendingInteractions.shift();
            var payload = "action=slimtrack&id=" + params.id + raw;
            sendToServer(payload, true, { priority: "normal", interactionRaw: raw });
        }
    }

    function rebaseQueuedInteractions(id) {
        requestQueue.forEach(function (queued) {
            if (queued.opts && queued.opts.interactionRaw) {
                queued.payload = "action=slimtrack&id=" + id + queued.opts.interactionRaw;
            }
        });
    }

    // Offline persistence helpers will be defined in the outer scope and assigned here
    var OFFLINE_KEY = "slimstat_offline_queue";
    var OFFLINE_REPLAY_KEY = "slimstat_offline_replay";
    var PENDING_SESSION_KEY = "slimstat_pending_session";

    function pendingSessionToken() {
        try {
            var token = sessionStorage.getItem(PENDING_SESSION_KEY) || "";
            if (/^[0-9a-f]{32}$/.test(token)) return token;
            if (!window.crypto || !window.crypto.getRandomValues) return "";
            var bytes = new Uint8Array(16);
            window.crypto.getRandomValues(bytes);
            token = Array.prototype.map.call(bytes, function (byte) {
                return ("0" + byte.toString(16)).slice(-2);
            }).join("");
            sessionStorage.setItem(PENDING_SESSION_KEY, token);
            return token;
        } catch (e) {
            return "";
        }
    }

    // -------------------------- Generic Helpers -------------------------- //
    function utf8Encode(string) {
        string = (string || "").replace(/\r\n/g, "\n");
        var utftext = "";
        for (var n = 0; n < string.length; n++) {
            var c = string.charCodeAt(n);
            if (c < 128) utftext += String.fromCharCode(c);
            else if (c < 2048) {
                utftext += String.fromCharCode((c >> 6) | 192, (c & 63) | 128);
            } else {
                utftext += String.fromCharCode((c >> 12) | 224, ((c >> 6) & 63) | 128, (c & 63) | 128);
            }
        }
        return utftext;
    }

    function base64Encode(input) {
        var output = "";
        var i = 0;
        input = utf8Encode(input);
        while (i < input.length) {
            var chr1 = input.charCodeAt(i++);
            var chr2 = input.charCodeAt(i++);
            var chr3 = input.charCodeAt(i++);
            var enc1 = chr1 >> 2;
            var enc2 = ((chr1 & 3) << 4) | (chr2 >> 4);
            var enc3 = ((chr2 & 15) << 2) | (chr3 >> 6);
            var enc4 = chr3 & 63;
            if (isNaN(chr2)) enc3 = enc4 = 64;
            else if (isNaN(chr3)) enc4 = 64;
            output += BASE64_KEY_STR.charAt(enc1) + BASE64_KEY_STR.charAt(enc2) + BASE64_KEY_STR.charAt(enc3) + BASE64_KEY_STR.charAt(enc4);
        }
        return output;
    }

    function isEmpty(v) {
        if (v === undefined || v === null) return true;
        var t = typeof v;
        if (t === "boolean") return !v;
        if (t === "number") return isNaN(v) || v === 0;
        if (t === "string") return v.length === 0;
        if (Array.isArray(v)) return v.length === 0;
        if (t === "object") return Object.keys(v).length === 0;
        return false;
    }

    function anySubstring(str, needles) {
        if (!str || !needles || !needles.length) return false;
        for (var i = 0; i < needles.length; i++) {
            if (str.indexOf(needles[i].trim()) !== -1) return true;
        }
        return false;
    }

    function getCookie(name) {
        var value = "; " + document.cookie;
        var parts = value.split("; " + name + "=");
        if (parts.length === 2) return parts.pop().split(";").shift();
        return "";
    }

    function addEvent(obj, type, fn) {
        if (!obj) return;
        if (obj.addEventListener) obj.addEventListener(type, fn, false);
        else if (obj.attachEvent) obj.attachEvent("on" + type, fn);
        else obj["on" + type] = fn;
    }

    function getServerLatency() {
        var timing = (window.performance || {}).timing || {};
        if (!timing.responseEnd || !timing.connectEnd) return 0;
        return timing.responseEnd - timing.connectEnd;
    }

    function getPagePerformance() {
        var timing = (window.performance || {}).timing || {};
        if (!timing.loadEventEnd || !timing.responseEnd) return 0;
        return timing.loadEventEnd - timing.responseEnd;
    }

    function getComponentValue(components, key, def) {
        // FingerprintJS v4 API - components is now an object with component names as keys
        if (components && components[key] && components[key].value !== undefined) {
            return components[key].value;
        }
        return def;
    }

    // This function will be defined in the outer scope and assigned to SlimStat
    // function currentSlimStatParams() { ... }

    // -------------------------- Parameters Extraction -------------------------- //
    function extractSlimStatParams() {
        // Preserve runtime-assigned properties (e.g. id set by XHR response)
        // that would be lost when re-parsing from the DOM
        var existingId = window.SlimStatParams && window.SlimStatParams.id;

        var meta = document.querySelector('meta[name="slimstat-params"]');
        if (meta) {
            try {
                window.SlimStatParams = JSON.parse(meta.getAttribute("content")) || {};
            } catch (e) {
                /* ignore */
            }
        } else {
            // Fallback: look through inline scripts (same as legacy)
            var scripts = document.querySelectorAll("script");
            for (var i = scripts.length - 1; i >= 0; i--) {
                var match = scripts[i].textContent.match(/var\s+SlimStatParams\s*=\s*({[\s\S]*?});/);
                if (match) {
                    try {
                        // eslint-disable-next-line no-new-func
                        window.SlimStatParams = new Function("return " + match[1])() || {};
                        break;
                    } catch (e) {
                        /* ignore */
                    }
                }
            }
        }

        // Restore runtime-assigned id if the DOM source didn't include one
        if (existingId && !window.SlimStatParams.id) {
            window.SlimStatParams.id = existingId;
        }

        return currentSlimStatParams();
    }

    // -------------------------- Fingerprint -------------------------- //
    function initFingerprintHash(result) {
        try {
            // FingerprintJS v4 API - result contains visitorId and components
            if (result && result.visitorId) {
                fingerprintHash = result.visitorId;
                return;
            }
            // Graceful fallback
            fingerprintHash = "";
        } catch (e) {
            fingerprintHash = ""; // graceful fallback
        }
    }

    function buildSlimStatData(components) {
        // Components are optional; compute directly if not provided
        // FingerprintJS v4 returns components as an object, not an array
        var hasComponents = components && typeof components === "object" && !Array.isArray(components);

        var screenres = [0, 0];
        try {
            if (hasComponents) {
                screenres = getComponentValue(components, "screenResolution", [0, 0]);
            }
            // Fallback to window.screen if components not available or screenResolution not found
            if (!screenres || screenres[0] === 0) {
                if (window.screen) {
                    screenres = [window.screen.width || 0, window.screen.height || 0];
                }
            }
        } catch (e) {
            screenres = [0, 0];
        }

        var tzOffset = 0;
        try {
            if (hasComponents) {
                tzOffset = getComponentValue(components, "timezoneOffset", 0);
            }
            // Fallback to Date API if components not available or timezoneOffset not found
            if (tzOffset === 0 && !hasComponents) {
                tzOffset = new Date().getTimezoneOffset();
            }
        } catch (e) {
            tzOffset = 0;
        }

        return "&sw=" + screenres[0] + "&sh=" + screenres[1] + "&bw=" + window.innerWidth + "&bh=" + window.innerHeight + "&sl=" + getServerLatency() + "&pp=" + getPagePerformance() + "&fh=" + fingerprintHash + "&tz=" + tzOffset;
    }

    // -------------------------- Transport -------------------------- //
    var TRANSPORT_MEMORY_KEY = "slimstat_transport_memory";
    var STALE_ID_GUARD_KEY = "slimstat_stale_id_guard";
    var TRANSPORT_MEMORY_TTL = 30 * 60 * 1000;
    var STALE_ID_GUARD_TTL = 30 * 1000;

    function loadSessionState(key, fallback) {
        if (slimstatConsentAllowed(currentSlimStatParams()).mode !== "full") return fallback;
        try {
            var raw = sessionStorage.getItem(key);
            if (!raw) return fallback;
            var parsed = JSON.parse(raw);
            return parsed && typeof parsed === "object" ? parsed : fallback;
        } catch (e) {
            return fallback;
        }
    }

    function saveSessionState(key, value) {
        if (slimstatConsentAllowed(currentSlimStatParams()).mode !== "full") return false;
        try {
            sessionStorage.setItem(key, JSON.stringify(value));
            return true;
        } catch (e) {
            return false;
        }
    }

    function clearSessionState(key) {
        try {
            sessionStorage.removeItem(key);
        } catch (e) {
            /* ignore */
        }
    }

    function pruneTransportMemory(state) {
        var now = Date.now();
        var nextState = state && typeof state === "object" ? state : { lastSuccess: null, failures: {} };
        if (!nextState.failures || typeof nextState.failures !== "object") {
            nextState.failures = {};
        }
        Object.keys(nextState.failures).forEach(function (key) {
            if (now - nextState.failures[key] > TRANSPORT_MEMORY_TTL) {
                delete nextState.failures[key];
            }
        });
        if (nextState.lastSuccess && now - nextState.lastSuccess.ts > TRANSPORT_MEMORY_TTL) {
            nextState.lastSuccess = null;
        }
        return nextState;
    }

    function loadTransportMemory() {
        return pruneTransportMemory(loadSessionState(TRANSPORT_MEMORY_KEY, { lastSuccess: null, failures: {} }));
    }

    function saveTransportMemory(state) {
        saveSessionState(TRANSPORT_MEMORY_KEY, pruneTransportMemory(state));
    }

    function rememberTransportSuccess(configuredTransport, transport) {
        var state = loadTransportMemory();
        state.lastSuccess = { configuredTransport: configuredTransport, transport: transport, ts: Date.now() };
        delete state.failures[configuredTransport + ":" + transport];
        saveTransportMemory(state);
    }

    function rememberTransportFailure(configuredTransport, transport) {
        var state = loadTransportMemory();
        state.failures[configuredTransport + ":" + transport] = Date.now();
        saveTransportMemory(state);
    }

    function getPreferredTransport(configuredTransport) {
        var state = loadTransportMemory();
        var success = state.lastSuccess;
        if (!success || success.configuredTransport !== configuredTransport) return configuredTransport;
        var selectedFailureTs = state.failures[configuredTransport + ":" + configuredTransport];
        if (!selectedFailureTs || Date.now() - selectedFailureTs > TRANSPORT_MEMORY_TTL) {
            return configuredTransport;
        }
        return success.transport || configuredTransport;
    }

    function moveTransportToFront(order, preferred) {
        if (!preferred) return order;
        var seenPreferred = false;
        var front = [];
        var rest = [];
        order.forEach(function (transport) {
            if (transport === preferred && !seenPreferred) {
                front.push(transport);
                seenPreferred = true;
            } else {
                rest.push(transport);
            }
        });
        return front.concat(rest);
    }

    function buildTransportOrder(selected, endpoints, requiresIdResponse) {
        var maps = {
            adblock_bypass: ["adblock_bypass", "ajax", "rest_pretty", "rest_query"],
            rest: ["rest_pretty", "rest_query", "ajax", "adblock_bypass"],
            ajax: ["ajax", "rest_pretty", "rest_query", "adblock_bypass"],
        };
        var base = maps[selected] ? maps[selected].slice() : ["rest_pretty", "rest_query", "ajax", "adblock_bypass"];
        if (requiresIdResponse) {
            base = moveTransportToFront(base, getPreferredTransport(selected));
        }
        return base.filter(function (transport, index) {
            return !!endpoints[transport] && base.indexOf(transport) === index;
        });
    }

    function hasIdParam(payload) {
        return /(?:^|&)id=/.test(payload);
    }

    function isFinalizePayload(payload) {
        return /(?:^|&)fv=/.test(payload);
    }

    function isFormPayload(payload) {
        return /(?:^|&)fa=/.test(payload);
    }

    function isInteractionPayload(payload) {
        return /(?:^|&)pos=/.test(payload) || /(?:^|&)no=/.test(payload);
    }

    function extractInteractionRaw(payload) {
        var idx = payload.indexOf("&res=");
        return idx === -1 ? "" : payload.slice(idx);
    }

    function clearCurrentPageviewId() {
        var current = currentSlimStatParams();
        delete current.id;
        try {
            window.slimstatPageviewTracked = false;
        } catch (e) {
            /* ignore */
        }
    }

    function rebuildPageviewPayloadWithoutId(payload) {
        var rebuilt = payload.replace(/^action=slimtrack&id=[^&]*/, buildPageviewBase(currentSlimStatParams()));
        return rebuilt.replace(/&pageview_id=[^&]*/g, "");
    }

    function hasActiveStaleIdGuard() {
        var guard = loadSessionState(STALE_ID_GUARD_KEY, null);
        if (!guard || !guard.ts) return false;
        var currentPath = window.location.pathname + window.location.search;
        return guard.path === currentPath && Date.now() - guard.ts < STALE_ID_GUARD_TTL;
    }

    function setStaleIdGuard() {
        saveSessionState(STALE_ID_GUARD_KEY, {
            path: window.location.pathname + window.location.search,
            ts: Date.now(),
        });
    }

    function clearStaleIdGuard() {
        clearSessionState(STALE_ID_GUARD_KEY);
    }

    function shouldValidateIdWithXHR(useBeacon, payload) {
        if (!useBeacon || !hasIdParam(payload)) return false;
        try {
            return window.slimstatPageviewTracked !== true;
        } catch (e) {
            return true;
        }
    }

    // Consent changed since the payload was built, is missing, or allows only anonymous counts for an identifying payload.
    function payloadBlocked(payload, generation) {
        var consent = slimstatConsentAllowed(currentSlimStatParams());
        return generation !== consentGeneration || !consent.allowed || (consent.mode !== "full" && /(?:^|&)(?:(?:id|sid|fh)=[^&]+|(?:pos|no)=)/.test(payload));
    }

    function sendToServer(payload, useBeacon, opts) {
        if (isEmpty(payload)) return false;
        opts = opts || {};
        if (payloadBlocked(payload, opts.consentGeneration === undefined ? consentGeneration : opts.consentGeneration)) {
            if (typeof opts.onComplete === "function") opts.onComplete(false, true);
            return false;
        }

        // Beacon acceptance does not mean delivery while the browser is offline.
        if (navigator.onLine === false) {
            if (!opts.offlineReplay && !isFormPayload(payload)) storeOffline(payload);
            if (typeof opts.onComplete === "function") opts.onComplete(false);
            return true;
        }

        // All requests now go through the queue to ensure consistent handling.
        // Immediate sends are pushed to the front.
        var item = { payload: payload, useBeacon: useBeacon, opts: opts, attempts: 0, consentGeneration: opts.consentGeneration === undefined ? consentGeneration : opts.consentGeneration };

        // Check for duplicate payloads in queue to prevent duplicates
        var isDuplicate = requestQueue.some(function (qItem) {
            return qItem.payload === payload;
        });
        if (isDuplicate) {
            return false;
        }

        // Queue pressure control: drop oldest non-high if above high watermark
        if (requestQueue.length > QUEUE_HIGH_WATERMARK) {
            for (var i = requestQueue.length - 1; i >= 0 && requestQueue.length > QUEUE_HIGH_WATERMARK; i--) {
                if (requestQueue[i].opts.priority !== "high") requestQueue.splice(i, 1);
            }
        }

        if (opts.immediate || opts.priority === "high") {
            // Avoid duplicates of same payload at head
            if (!requestQueue.length || requestQueue[0].payload !== payload) {
                requestQueue.unshift(item);
            }
        } else {
            requestQueue.push(item);
        }

        // Start processing if not already running
        if (!queueInFlight) {
            processQueue();
        }

        return true;
    }

    function processQueue() {
        if (queueInFlight || !requestQueue.length) return;
        var item = requestQueue.shift();
        if (!item) return;

        queueInFlight = true;

        var done = function (result) {
            var success = result === true || (result && result.success === true);
            var handled = !!(result && result.handled);
            var rejected = !!(result && result.rejected);
            try {
                if (!success && !handled && !rejected && item) {
                    item.attempts = (item.attempts || 0) + 1;
                    if (item.attempts < MAX_QUEUE_ATTEMPTS) {
                        // Re-queue with a delay and exponential backoff
                        var delay = 500 * Math.pow(2, item.attempts);
                        setTimeout(function () {
                            requestQueue.unshift(item);
                            if (!queueInFlight) processQueue();
                        }, delay);
                    } else {
                        // Max attempts reached, move to offline storage
                        if (!item.opts.offlineReplay && !isFormPayload(item.payload)) SlimStat.store_offline(item.payload);
                        if (item.opts && typeof item.opts.onComplete === "function") {
                            item.opts.onComplete(false);
                        }
                    }
                } else {
                    if (item.opts && typeof item.opts.onComplete === "function") {
                        item.opts.onComplete(!!success, rejected);
                    }
                }
            } finally {
                queueInFlight = false;
                // Process next after a micro delay to allow ID assignment, etc.
                setTimeout(processQueue, 50);
            }
        };

        processQueueItem(item, done);
    }

    function processQueueItem(item, callback) {
        var completed = false;
        var complete = callback;
        callback = function (result) {
            if (completed) return;
            completed = true;
            complete(result);
        };
        if (payloadBlocked(item.payload, item.consentGeneration)) {
            callback({ rejected: true });
            return;
        }
        var params = currentSlimStatParams();
        var payload = item.payload;
        // Form observations stay bound to their original page and current consent.
        if (isFormPayload(payload)) {
            var formConsent = SlimStat.consent.checkAllowed(params);
            if (!formConsent.allowed || formConsent.mode !== "full") {
                callback({ success: false, rejected: true });
                return;
            }
        }
        var useBeacon = shouldValidateIdWithXHR(item.useBeacon, payload) ? false : item.useBeacon;
        var requiresIdResponse = isEmpty(params.id) || isNaN(parseInt(params.id, 10)) || parseInt(params.id, 10) <= 0;
        var endpoints = {
            rest_pretty: params.ajaxurl_rest,
            rest_query: params.ajaxurl_rest_query,
            ajax: params.ajaxurl_ajax,
            adblock_bypass: params.ajaxurl_adblock,
        };
        var selected = params.transport;
        var order = buildTransportOrder(selected, endpoints, requiresIdResponse);
        var explicitRejectCode = null;
        var sawExplicitReject = false;

        function rejectStaleItem() {
            if (payloadBlocked(payload, item.consentGeneration)) {
                callback({ rejected: true });
                return true;
            }
            return false;
        }

        // Debug recording: track transport attempts when slimstat_debug is on
        var debugEnabled = params.slimstat_debug === "on";
        var debugAttempts = [];

        function debugRecord(transport, url, status, bodyKind, parsedId, errorCode) {
            if (!debugEnabled) return;
            debugAttempts.push({ transport: transport, url: url, status: status, bodyKind: bodyKind, parsedId: parsedId, errorCode: errorCode });
        }

        function debugFinalize(outcome) {
            if (!debugEnabled) return;
            try {
                window.__slimstatDebug = window.__slimstatDebug || {};
                // Only write lastPageview for initial pageview tracking (not events/interactions)
                if (requiresIdResponse) {
                    window.__slimstatDebug.lastPageview = {
                        selectedTransport: order[0] || selected,
                        attempts: debugAttempts,
                        finalOutcome: outcome
                    };
                }
            } catch (e) { /* ignore */ }
        }

        function handleTransportFailure(transport) {
            if (requiresIdResponse) {
                rememberTransportFailure(selected, transport);
            }
        }

        function handleTransportSuccess(transport) {
            if (requiresIdResponse) {
                rememberTransportSuccess(selected, transport);
            }
            clearStaleIdGuard();
        }

        function handleStaleIdRecovery(transport, url, onFail, xhrOpts) {
            if (rejectStaleItem()) return true;
            if (item.staleIdRecoveryTried || isFormPayload(payload) || !hasIdParam(payload) || isFinalizePayload(payload) || hasActiveStaleIdGuard()) {
                return false;
            }

            item.staleIdRecoveryTried = true;
            setStaleIdGuard();
            clearCurrentPageviewId();

            if (isInteractionPayload(payload)) {
                var raw = (item.opts && item.opts.interactionRaw) || extractInteractionRaw(payload);
                if (raw) {
                    bufferInteraction(raw);
                }
                requiresIdResponse = true;
                payload = buildPageviewBase(currentSlimStatParams(), false) + buildSlimStatData({});
                item.payload = payload;
                debugRecord(transport, url, 200, "stale_id_recovery", null, -101);
                sendXHR(url, onFail, xhrOpts);
                return true;
            }

            requiresIdResponse = true;
            payload = rebuildPageviewPayloadWithoutId(payload);
            item.payload = payload;
            debugRecord(transport, url, 200, "stale_id_retry", null, -101);
            sendXHR(url, onFail, xhrOpts);
            return true;
        }

        function classifyResponseBody(rawBody) {
            var responseBody = (rawBody || "").replace(/^"|"$/g, "").trim();
            var isChecksum = /^\d+\.[0-9a-fA-F]+$/.test(responseBody);
            var isPositiveNumeric = /^\d+$/.test(responseBody) && parseInt(responseBody, 10) > 0;
            var isNegativeNumeric = /^-\d+$/.test(responseBody);
            var parsed = isChecksum || isPositiveNumeric || isNegativeNumeric ? parseInt(responseBody, 10) : NaN;
            var bodyKind = "non_numeric";

            if (responseBody === "") {
                bodyKind = "empty";
            } else if (/^<!doctype html/i.test(responseBody) || /^<html/i.test(responseBody) || responseBody.charAt(0) === "<") {
                bodyKind = "html";
            } else if (isChecksum || isPositiveNumeric) {
                bodyKind = "numeric";
            } else if (isNegativeNumeric || responseBody === "0") {
                bodyKind = "zero_or_negative";
            }

            return {
                responseBody: responseBody,
                parsed: parsed,
                bodyKind: bodyKind,
                isPositive: !isNaN(parsed) && parsed > 0 && (isChecksum || isPositiveNumeric),
                isNegative: !isNaN(parsed) && parsed < 0 && isNegativeNumeric,
                isTransportFailure: responseBody === "" || responseBody === "0" || bodyKind === "html" || bodyKind === "non_numeric",
            };
        }

        function sendXHR(url, onFail, xhrOpts) {
            if (rejectStaleItem()) return false;
            // Send X-WP-Nonce header only when is_logged_in='1' (set by PHP at render time).
            // Anonymous pages: is_logged_in='0' → no nonce header → no 403.
            // Admin-cached pages served to anonymous: is_logged_in='1' (stale) → sends nonce
            // → 403 → retry without nonce → 200 (handled by the retry logic at line 345-349).
            // The nonce is still available in params for consent (banner_consent_nonce).
            xhrOpts = xhrOpts || { useNonce: params.is_logged_in === "1" };
            var xhr;
            try {
                xhr = new XMLHttpRequest();
            } catch (e) {
                if (onFail) onFail();
                return false;
            }
            xhr.open("POST", url, true);
            xhr.setRequestHeader("Content-type", "application/x-www-form-urlencoded");
            xhr.setRequestHeader("X-Requested-With", "XMLHttpRequest");
            if (xhrOpts.useNonce && params.wp_rest_nonce) xhr.setRequestHeader("X-WP-Nonce", params.wp_rest_nonce);
            xhr.withCredentials = true;
            xhr.onreadystatechange = function () {
                if (xhr.readyState === 4) {
                    if (rejectStaleItem()) return;
                    // On 403 (stale nonce / cookie auth rejected), trigger the failover
                    // to the next transport (e.g. admin-ajax.php) instead of retrying
                    // without X-WP-Nonce, which would strip authentication and bypass
                    // Processor::isUserExcluded() for logged-in users.
                    if (xhr.status === 403 && xhrOpts.useNonce) {
                        debugRecord(xhrOpts._transport || "", url, 403, "forbidden", null, null);
                        handleTransportFailure(xhrOpts._transport || "");
                        if (onFail) onFail();
                        return;
                    }
                    if (xhr.status === 200) {
                        var response = classifyResponseBody(xhr.responseText);
                        // A late form answer names the page the form was on; the visitor may have moved on.
                        if (response.isPositive && isFormPayload(payload)) {
                            callback(true);
                            return;
                        }
                        if (response.isPositive) {
                            clearSessionState(PENDING_SESSION_KEY);
                            // Write to current global params (not local ref which may be stale
                            // if extractSlimStatParams replaced window.SlimStatParams)
                            var previousPageId = currentSlimStatParams().id;
                            currentSlimStatParams().id = response.responseBody;
                            if (previousPageId !== response.responseBody) document.dispatchEvent(new CustomEvent("slimstat:pageview"));
                            params.id = response.responseBody; // keep local ref in sync too
                            if (requiresIdResponse) rebaseQueuedInteractions(response.responseBody);
                            // Mark that we've successfully tracked the initial pageview for this load
                            try {
                                window.slimstatPageviewTracked = true;
                            } catch (trackErr) {
                                /* ignore */
                            }
                            handleTransportSuccess(xhrOpts._transport || "");
                            flushPendingInteractions(); // Flush buffered interactions now that we have an ID
                            debugRecord(xhrOpts._transport || "", url, 200, response.bodyKind, response.parsed, null);
                            debugFinalize("success");
                            clearStaleIdGuard();
                            callback(true);
                            return;
                        }

                        debugRecord(
                            xhrOpts._transport || "",
                            url,
                            200,
                            response.bodyKind,
                            isNaN(response.parsed) ? null : response.parsed,
                            response.isNegative ? response.parsed : null
                        );

                        if (response.isNegative) {
                            sawExplicitReject = true;
                            explicitRejectCode = response.parsed;
                            // -101 (stale ID checksum) is recoverable — try stale-id recovery
                            if (response.parsed === -101 && handleStaleIdRecovery(xhrOpts._transport || "", url, onFail, xhrOpts)) {
                                return;
                            }
                            // All other negative codes are definitive server-side rejections
                            // (e.g. -304 IP excluded, -313 bot detected). Do NOT fallback to
                            // other transports — they'll reject identically and waste requests.
                            debugFinalize("rejected");
                            callback({ success: false, rejected: true, errorCode: explicitRejectCode });
                            return;
                        }

                        if (response.isTransportFailure) {
                            handleTransportFailure(xhrOpts._transport || "");
                            if (onFail) onFail();
                            return;
                        }

                        callback(true);
                    } else {
                        // Non-200 status is a failure, trigger retry/failover
                        debugRecord(xhrOpts._transport || "", url, xhr.status, xhr.status === 0 ? "network_error" : "http_error", null, null);
                        handleTransportFailure(xhrOpts._transport || "");
                        if (onFail) onFail();
                    }
                }
            };
            try {
                xhr.send(payload);
            } catch (e) {
                // This catches network errors before send, also a failure
                debugRecord(xhrOpts._transport || "", url, 0, "network_error", null, null);
                handleTransportFailure(xhrOpts._transport || "");
                if (onFail) onFail();
            }
            return true;
        }
        function trySend(i) {
            if (rejectStaleItem()) return false;
            if (i >= order.length) {
                if (sawExplicitReject) {
                    debugFinalize("rejected");
                    callback({ success: false, rejected: true, errorCode: explicitRejectCode });
                    return false;
                }
                debugFinalize("failed");
                callback({ success: false });
                return false;
            }
            var method = order[i];
            var url = endpoints[method];
            if (!url) return trySend(i + 1);
            if (useBeacon && !requiresIdResponse && navigator.sendBeacon && i === 0) {
                // Fire-and-forget is only valid once the pageview ID is known.
                var ok = navigator.sendBeacon(url, payload);
                if (ok) {
                    debugRecord(method, url, 0, "beacon", null, null);
                    debugFinalize("success");
                    callback({ success: true });
                    return true;
                }
                debugRecord(method, url, 0, "beacon_failed", null, null);
                handleTransportFailure(method);
                // If beacon fails, immediately try next method
                return trySend(i + 1);
            }
            return sendXHR(
                url,
                function () {
                    trySend(i + 1);
                },
                { useNonce: params.is_logged_in === "1", _transport: method }
            );
        }
        trySend(0);
    }

    // -------------------------- Interaction Tracking -------------------------- //

    // The one definition of "pressing this submits its form". Three places need it —
    // the click delegation (which must stand aside), the submit listener (which must
    // find the control that fired), and the note classifier — and when they each
    // carried their own, they disagreed: an attribute test sees neither <button> with
    // no type attribute, whose default type IS submit, nor type="image".
    function isSubmitControl(el) {
        // `.type` is the IDL property, so it reports the default rather than the
        // literal attribute. `.form` is load-bearing, not a redundant precondition:
        // a submit control outside a form submits nothing, so no submit event will
        // ever follow and the click must still be tracked.
        return !!(el && el.form && (el.type === "submit" || el.type === "image"));
    }

    // Fallback for browsers or code paths that give no SubmitEvent.submitter.
    function findSubmitControl(form) {
        return form && form.querySelector
            ? form.querySelector('[type="submit"], [type="image"], button:not([type])')
            : null;
    }

    function trackInteraction(event, note, useBeacon) {
        var params = currentSlimStatParams();
        if (event && event.target && event.target.closest && event.target.closest(".slimstat-privacy-settings, #slimstat-gdpr-banner")) return false;
        if (slimstatConsentAllowed(params).mode !== "full") return false;
        if (isEmpty(params.id) || isNaN(parseInt(params.id, 10)) || parseInt(params.id, 10) <= 0) {
            // Buffer interaction until we have an id
            try {
                var minimal = buildInteractionRaw(event, note);
                bufferInteraction(minimal);
            } catch (e) {
                /* ignore */
            }
            return false;
        }
        if (!event || isEmpty(event.type) || event.type === "focus") return false;

        useBeacon = typeof useBeacon === "boolean" ? useBeacon : true;
        var target = event.target || event.srcElement;
        if (!target) return false;
        var ownerForm = target.form || (target.closest ? target.closest("form") : null);
        var privateForm = ownerForm && ownerForm.querySelector('input[data-slimstat-form]');

        var noteObj = {};
        if (!isEmpty(note)) noteObj.note = note;

        // Derive resource URL
        var resourceUrl = "";
        (function derive() {
            if (!target.nodeName) return;
            var node = target.nodeName.toLowerCase();
            if (node === "input" || node === "button") {
                var p = target.parentNode;
                while (p && p.nodeName && p.nodeName.toLowerCase() !== "form") p = p.parentNode;
                if (p) resourceUrl = typeof p.action === "string" ? p.action : (p.getAttribute("action") || location.href);
                return;
            }
            // anchor resolution (support nested nodes)
            if (!target.href || typeof target.href !== "string") {
                var p = target.parentNode;
                while (p && p.nodeName && typeof p.href !== "string") p = p.parentNode;
                if (p) {
                    if (p.hash && p.hostname === location.hostname) resourceUrl = p.hash;
                    else if (typeof p.href === "string") resourceUrl = p.href;
                }
            } else if (target.hash) resourceUrl = target.hash;
            else resourceUrl = target.href;
        })();

        // Element attributes
        if (typeof target.getAttribute === "function") {
            if (!privateForm && target.textContent) noteObj.text = target.textContent.slice(0, 128);
            var title = target.getAttribute("title");
            if (!privateForm && title) noteObj.title = title;
            var idAttr = target.getAttribute("id");
            if (idAttr) noteObj.id = idAttr;
        }
        noteObj.type = event.type;
        // Override type for tel/mailto links and submit buttons
        if (resourceUrl && resourceUrl.indexOf("tel:") === 0) noteObj.type = "tel";
        else if (resourceUrl && resourceUrl.indexOf("mailto:") === 0) noteObj.type = "mailto";
        else if (isSubmitControl(target)) noteObj.type = "submit";

        if (!privateForm && event.type === "keypress") noteObj.key = String.fromCharCode(parseInt(event.which, 10));
        else if (event.type === "mousedown") noteObj.button = event.which === 1 ? "left" : event.which === 2 ? "middle" : "right";

        var doNotTrack = params.dnt ? params.dnt.split(",") : [];
        if (resourceUrl && doNotTrack.length && anySubstring(resourceUrl, doNotTrack)) return false;

        // class-based do not track
        if (doNotTrack.length && target.className && typeof target.className === "string") {
            var classes = target.className.split(" ");
            if (
                classes.some(function (c) {
                    return doNotTrack.indexOf(c) !== -1;
                })
            )
                return false;
        }
        if (doNotTrack.length && target.attributes && target.attributes.rel && target.attributes.rel.value) {
            if (anySubstring(target.attributes.rel.value, doNotTrack)) return false;
        }

        // Coordinates
        var position = "0,0";
        if (!isEmpty(event.pageX) && !isEmpty(event.pageY)) position = event.pageX + "," + event.pageY;
        else if (!isEmpty(event.clientX)) position = event.clientX + (document.body.scrollLeft || 0) + (document.documentElement.scrollLeft || 0) + "," + (event.clientY + (document.body.scrollTop || 0) + (document.documentElement.scrollTop || 0));

        var fingerprintParam = resourceUrl ? "&fh=" + fingerprintHash : "";
        var raw = "&res=" + base64Encode(resourceUrl) + "&pos=" + position + "&no=" + base64Encode(JSON.stringify(noteObj)) + fingerprintParam;
        var payload = "action=slimtrack&id=" + params.id + raw;
        var now = Date.now();
        if (payload === lastInteractionPayload && now - lastInteractionTime < 1000) return false; // dedupe bursts
        lastInteractionPayload = payload;
        lastInteractionTime = now;
        var sent = sendToServer(payload, useBeacon, { interactionRaw: raw });
        if (sent) {
            // Flag that at least one meaningful interaction happened this pageview
            try {
                window.__slimstatHasInteraction = true;
            } catch (e) {
                /* ignore */
            }
        }
        return sent;
    }

    function buildInteractionRaw(event, note) {
        // Reconstruct minimal raw (without id) for buffering.
        var target = (event && (event.target || event.srcElement)) || {};
        var resourceUrl = "";
        try {
            if (typeof target.href === "string") resourceUrl = target.href;
        } catch (e) {
            /* ignore */
        }
        var noteObj = { type: event ? event.type : "unknown" };
        if (note) noteObj.note = note;
        var position = "0,0";
        if (event && !isEmpty(event.pageX) && !isEmpty(event.pageY)) position = event.pageX + "," + event.pageY;
        return "&res=" + base64Encode(resourceUrl) + "&pos=" + position + "&no=" + base64Encode(JSON.stringify(noteObj));
    }

    // -------------------------- Pageview Logic -------------------------- //
    // FP_EXCLUDES retained for backward compatibility, not used by FingerprintJS v4
    var FP_EXCLUDES = {};

    // -------------------------- Consent Helpers -------------------------- //
    var lastConsentSnapshot = null;
    var pendingConsentUpgrade = null;
    var CONSENT_UPGRADE_STATE_KEY = "slimstat_consent_upgrade_state";
    var CONSENT_UPGRADE_TS_KEY = "slimstat_consent_upgrade_ts";

    function getConsentUpgradeStore(key) {
        try {
            return sessionStorage.getItem(key) || "";
        } catch (e) {
            return window[key] || "";
        }
    }

    function setConsentUpgradeStore(key, value) {
        try {
            if (value === "" || value === null || typeof value === "undefined") {
                sessionStorage.removeItem(key);
            } else {
                sessionStorage.setItem(key, value);
            }
        } catch (e) {
            if (value === "" || value === null || typeof value === "undefined") {
                delete window[key];
            } else {
                window[key] = value;
            }
        }
    }

    function markConsentUpgradePending() {
        setConsentUpgradeStore(CONSENT_UPGRADE_STATE_KEY, "pending");
        setConsentUpgradeStore(CONSENT_UPGRADE_TS_KEY, Date.now().toString());
    }

    function markConsentUpgradeDone(success) {
        if (success) {
            setConsentUpgradeStore(CONSENT_UPGRADE_STATE_KEY, "done");
            setConsentUpgradeStore(CONSENT_UPGRADE_TS_KEY, Date.now().toString());
        } else {
            setConsentUpgradeStore(CONSENT_UPGRADE_STATE_KEY, "");
            setConsentUpgradeStore(CONSENT_UPGRADE_TS_KEY, "");
        }
    }

    function hasConsentUpgradeSucceeded() {
        return getConsentUpgradeStore(CONSENT_UPGRADE_STATE_KEY) === "done";
    }

    function claimConsentUpgradeSlot(force) {
        if (force === true) {
            markConsentUpgradePending();
            return true;
        }

        var state = getConsentUpgradeStore(CONSENT_UPGRADE_STATE_KEY);
        if ("done" === state) {
            return false;
        }

        if ("pending" === state) {
            var ts = parseInt(getConsentUpgradeStore(CONSENT_UPGRADE_TS_KEY) || "0", 10);
            if (Date.now() - ts < 5000) {
                return false;
            }
        }

        markConsentUpgradePending();
        return true;
    }

    function requestConsentUpgrade(extraOptions) {
        extraOptions = extraOptions || {};
        var decision = slimstatConsentAllowed(currentSlimStatParams(), { isConsentRetry: true });
        if (!decision.allowed || decision.mode !== "full") {
            return false;
        }
        // A grant can arrive before the anonymous pageview has released its lock.
        // Keep that grant until completion instead of consuming its upgrade slot.
        if (window.sendingSlimStatPageview) {
            pendingConsentUpgrade = extraOptions;
            return false;
        }
        var force = extraOptions.force === true;

        if (!claimConsentUpgradeSlot(force)) {
            return false;
        }

        var requestOptions = {
            isConsentRetry: true,
            consentUpgrade: true,
        };

        if (extraOptions.consent) {
            requestOptions.consent = extraOptions.consent;
        }
        if (extraOptions.consentNonce) {
            requestOptions.consentNonce = extraOptions.consentNonce;
        }

        SlimStat._send_pageview(requestOptions);
        return true;
    }

    function isFunction(value) {
        return typeof value === "function";
    }

    function isObject(value) {
        return value !== null && typeof value === "object";
    }

    function getCookieStrict(name) {
        if (!name) return null;
        try {
            var safeName = name.replace(/([.$?*|{}()\[\]\\\/\+^])/g, "\\$1");
            var pattern = "(?:^|;)\\s*" + safeName + "=([^;]*)";
            var match = document.cookie.match(pattern);
            return match ? decodeURIComponent(match[1]) : null;
        } catch (e) {
            return null;
        }
    }

    function detectWPConsentAPI(category, requireOptIn) {
        try {
            // This setting is a category, not a service name. Service lookup can
            // fall back to another category and override an explicit denial.
            if (isFunction(window.wp_has_consent)) {
                try {
                    // Guard: if no consent_type is registered (CMP hasn't set it),
                    // wp_has_consent() returns true regardless of deny cookies.
                    // An explicitly empty type also overrides the API's fallback.
                    var savedType = window.wp_consent_type;
                    var consentTypeSet = typeof savedType !== "undefined" ? savedType : window.wp_fallback_consent_type;
                    // Strict mode requires a grant even if the CMP defaults to opt-out.
                    var temporaryType = requireOptIn || !consentTypeSet;
                    if (temporaryType) {
                        window.wp_consent_type = "optin";
                    }
                    try {
                        var hasConsent = window.wp_has_consent(category);
                        if (hasConsent) return true;
                        return false;
                    } finally {
                        if (temporaryType) {
                            if (typeof savedType === "undefined") delete window.wp_consent_type;
                            else window.wp_consent_type = savedType;
                        }
                    }
                } catch (err2) {}
            }

            var consentObj = window.wpConsent || window.WPConsent || null;
            if (isObject(consentObj) && isFunction(consentObj.get)) {
                var value = consentObj.get(category);
                if (value === true || value === false) {
                    return !!value;
                }
            }
        } catch (err3) {}
        return null;
    }

    function detectSlimStatBanner(consentCookieName) {
        try {
            var cookieName = consentCookieName || "slimstat_gdpr_consent";
            var value = getCookieStrict(cookieName);
            if (!value) {
                return null;
            }
            if (value === "accepted") {
                return true;
            }
            if (value === "denied") {
                return false;
            }
            // Anything else is not a decision: the server and the banner read only these two values.
            return null;
        } catch (err4) {
            return null;
        }
    }

    function normalizeConsent(raw) {
        var normalized = {
            functional: "deny",
            statistics: "deny",
            statistics_anonymous: "deny",
            marketing: "deny",
        };

        if (typeof raw === "boolean") {
            normalized.statistics = raw ? "allow" : "deny";
            return normalized;
        }

        if (typeof raw === "string") {
            if (raw === "accepted" || raw === "allow" || raw === "grant") {
                normalized.statistics = "allow";
            } else if (raw === "denied" || raw === "deny" || raw === "revoke") {
                normalized.statistics = "deny";
            }
            return normalized;
        }

        if (!isObject(raw) && !Array.isArray(raw)) {
            return normalized;
        }

        var data = raw;
        if (Array.isArray(raw)) {
            data = { allowed: raw };
        }

        if (Array.isArray(data.allowed)) {
            for (var i = 0; i < data.allowed.length; i++) {
                var category = data.allowed[i];
                if (normalized.hasOwnProperty(category)) {
                    normalized[category] = "allow";
                }
            }
            return normalized;
        }

        if (Array.isArray(data.denied)) {
            for (var j = 0; j < data.denied.length; j++) {
                var deniedCategory = data.denied[j];
                if (normalized.hasOwnProperty(deniedCategory)) {
                    normalized[deniedCategory] = "deny";
                }
            }
        }

        var categories = ["functional", "statistics", "statistics_anonymous", "marketing"];
        for (var k = 0; k < categories.length; k++) {
            var cat = categories[k];
            if (data[cat] !== undefined) {
                if (typeof data[cat] === "boolean") {
                    normalized[cat] = data[cat] ? "allow" : "deny";
                } else if (typeof data[cat] === "string") {
                    normalized[cat] = ["allow", "accepted", "grant", "true"].indexOf(data[cat]) !== -1 ? "allow" : "deny";
                }
            } else if (data.groups && data.groups[cat] !== undefined) {
                var groupValue = data.groups[cat];
                if (typeof groupValue === "boolean") {
                    normalized[cat] = groupValue ? "allow" : "deny";
                } else if (typeof groupValue === "string") {
                    normalized[cat] = ["allow", "accepted", "grant", "true"].indexOf(groupValue) !== -1 ? "allow" : "deny";
                }
            } else if (data.decision !== undefined) {
                if (data.decision === "all") {
                    normalized[cat] = "allow";
                } else if (isObject(data.decision) && data.decision[cat] !== undefined) {
                    var decisionValue = data.decision[cat];
                    if (typeof decisionValue === "boolean") {
                        normalized[cat] = decisionValue ? "allow" : "deny";
                    } else if (typeof decisionValue === "string") {
                        normalized[cat] = ["allow", "accepted", "grant", "true"].indexOf(decisionValue) !== -1 ? "allow" : "deny";
                    }
                }
            }
        }

        return normalized;
    }

    function sendConsentChangeToServer(source, parsedConsent, pageviewId, cachedWithdrawal) {
        try {
            var params = currentSlimStatParams();
            var cleanupKey, attempt;
            if (source === "wp_consent_api" && parsedConsent.statistics === "deny") {
                cleanupKey = consentCleanupKey(params);
                try {
                    var pending = localStorage.getItem(cleanupKey);
                    // Retry on the next page, then at most once per clock hour during an outage.
                    var hour = "retry:" + Math.floor(Date.now() / 3600000);
                    if (cachedWithdrawal && (!pending || pending === hour)) return;
                    if (pending) {
                        attempt = pending === "1" ? "pending" : hour;
                        localStorage.setItem(cleanupKey, attempt);
                    }
                } catch (err) {
                    // Explicit withdrawals still work when storage is disabled.
                    if (cachedWithdrawal && !pending) return;
                }
            }
            var confirmCleanup = function (result) {
                // A new grant resets the marker to "1", even if this response arrives later.
                if (attempt && result && result.ok === true && localStorage.getItem(cleanupKey) === attempt) {
                    localStorage.removeItem(cleanupKey);
                }
            };
            var fallbackStarted = false;
            var revokeWithAjax = function () {
                // Some CMPs block analytics REST URLs after withdrawal, including cookie cleanup.
                if (fallbackStarted || source !== "wp_consent_api" || parsedConsent.statistics !== "deny" || !params.ajaxurl_ajax) return;
                if (slimstatConsentAllowed(params, {}).mode === "full") return;
                fallbackStarted = true;
                try {
                    if (typeof window.fetch === "function") {
                        fetch(params.ajaxurl_ajax, {
                            method: "POST", credentials: "same-origin", keepalive: true,
                            headers: { "Content-Type": "application/x-www-form-urlencoded" },
                            body: "action=slimstat_consent_revoked",
                        }).then(function (response) {
                            if (response.ok) return response.json();
                        }).then(function (result) {
                            confirmCleanup({ ok: !!result && result.success === true });
                        }).catch(function () {});
                        return;
                    }
                    var revoke = new XMLHttpRequest();
                    revoke.open("POST", params.ajaxurl_ajax, true);
                    revoke.setRequestHeader("Content-Type", "application/x-www-form-urlencoded");
                    revoke.onload = function () {
                        if (revoke.status >= 200 && revoke.status < 300) {
                            try { confirmCleanup({ ok: JSON.parse(revoke.responseText).success === true }); } catch (err) {}
                        }
                    };
                    revoke.onerror = function () {};
                    revoke.send("action=slimstat_consent_revoked");
                } catch (err) { /* Keep the retry marker if cleanup is still blocked. */ }
            };
            var finishConsentChange = function (result) {
                if (result && result.ok === true) confirmCleanup(result);
                else revokeWithAjax();
            };
            var nonce = params.wp_rest_nonce || "";
            var restUrl = "";

            // Try to get REST URL from params first
            if (params.resturl) {
                restUrl = params.resturl;
            } else if (typeof window.wpApiSettings !== "undefined" && window.wpApiSettings.root) {
                restUrl = window.wpApiSettings.root;
            } else {
                // Fallback: construct REST URL from current site URL
                var siteUrl = window.location.origin;
                if (params.baseurl && params.baseurl !== "/") {
                    var basePath = params.baseurl.replace(/\/$/, "");
                    restUrl = siteUrl + basePath + "/wp-json/";
                } else {
                    restUrl = siteUrl + "/wp-json/";
                }
            }

            // Ensure restUrl ends with /
            if (restUrl && restUrl.charAt(restUrl.length - 1) !== "/") {
                restUrl += "/";
            }

            var endpoint = restUrl + "slimstat/v1/consent-change";
            var payload = {
                source: source,
                parsed: parsedConsent,
                ts: Date.now(),
                nonce: nonce,
            };

            if (pageviewId) {
                payload.pageview_id = String(pageviewId);
            }

            // X-WP-Nonce goes out only with a grant. WordPress core (rest_cookie_check_errors)
            // answers an empty or stale header with 403 before the controller runs, and a
            // withdrawal has to get through on a cached page whose nonce expired: the tracking
            // cookie is HttpOnly, so only the server can delete it. The controller accepts a
            // withdrawal without a valid nonce and still refuses a grant.
            var sendNonceHeader = !!nonce && !!parsedConsent && parsedConsent.statistics === "allow";
            var headers = { "Content-Type": "application/json" };
            if (sendNonceHeader) {
                headers["X-WP-Nonce"] = nonce;
            }

            if (typeof window.fetch === "function") {
                fetch(endpoint, {
                    method: "POST",
                    headers: headers,
                    credentials: "same-origin",
                    keepalive: parsedConsent.statistics === "deny",
                    body: JSON.stringify(payload),
                })
                    .then(function (response) {
                        if (!response.ok) {
                            return;
                        }
                        return response.json();
                    })
                    .then(finishConsentChange)
                    .catch(revokeWithAjax);
            } else {
                var xhr = new XMLHttpRequest();
                xhr.open("POST", endpoint, true);
                xhr.setRequestHeader("Content-Type", "application/json");
                if (sendNonceHeader) {
                    xhr.setRequestHeader("X-WP-Nonce", nonce);
                }
                xhr.onload = function () {
                    if (xhr.status >= 200 && xhr.status < 300) {
                        try {
                            finishConsentChange(JSON.parse(xhr.responseText));
                        } catch (parseError) {
                            revokeWithAjax();
                        }
                    } else revokeWithAjax();
                };
                xhr.onerror = revokeWithAjax;
                xhr.send(JSON.stringify(payload));
            }
        } catch (error) {}
    }

    function consentCleanupKey(params) {
        return "slimstat_consent_cleanup:" + (params.baseurl || "/");
    }

    function emitConsentEvent(detail) {
        if (!detail) {
            return;
        }
        try {
            var event = new CustomEvent("slimstat:consent:updated", { detail: detail });
            document.dispatchEvent(event);
        } catch (err) {
            try {
                var fallback = document.createEvent("CustomEvent");
                fallback.initCustomEvent("slimstat:consent:updated", true, true, detail);
                document.dispatchEvent(fallback);
            } catch (compatError) {
                /* ignore */
            }
        }
    }

    function maybeEmitConsentChange(detail) {
        if (!detail) {
            return;
        }
        var snapshot = detail.allowed + "|" + detail.mode + "|" + detail.reason;
        if (snapshot !== lastConsentSnapshot) {
            // The HttpOnly cookie is invisible here. Remember only that consent allowed one,
            // so a cached page can request cleanup without posting on every first-visit denial.
            var params = currentSlimStatParams();
            if (params.consent_integration === "wp_consent_api") {
                if (detail.reason === "cmp_allowed" && params.set_tracker_cookie === "on") {
                    try {
                        localStorage.setItem(consentCleanupKey(params), "1");
                    } catch (err) { /* Uncached requests also expire the cookie server-side. */ }
                } else if (detail.reason === "cmp_denied") {
                    // A CMP may reload immediately and block this script on the next cached page.
                    sendConsentChangeToServer("wp_consent_api", { statistics: "deny" }, null, (lastConsentSnapshot || "").indexOf("|full|") === -1);
                }
            }
            detail.withdrawn = detail.mode !== "full" && (lastConsentSnapshot || "").indexOf("|full|") !== -1;
            if (detail.mode !== "full") {
                // Delayed retries must not revive data after withdrawal and a later grant.
                consentGeneration++;
                pendingInteractions.length = 0;
                try {
                    localStorage.removeItem("slimstat_offline_queue");
                    sessionStorage.removeItem(OFFLINE_REPLAY_KEY);
                    sessionStorage.removeItem(PENDING_SESSION_KEY);
                } catch (err) { /* Storage may be unavailable. */ }
            }
            lastConsentSnapshot = snapshot;
            // Only emit consent event if it's a meaningful change (not just initial check)
            // This prevents duplicate pageview requests during initial load
            var hasPageviewId = params.id && parseInt(params.id, 10) > 0;

            // If we have a pageview ID, emit the event (consent changed after tracking)
            // If we don't have an ID yet, the initial pageview will handle consent, so skip event
            if (hasPageviewId) {
                emitConsentEvent(detail);
            }
        }
    }

    function slimstatConsentAllowed(params, options) {
        options = options || {};
        var s = params || {};
        var gdprEnabled = s.gdpr_enabled !== "off";
        var anonMode = s.anonymous_tracking === "on";
        var setCookie = s.set_tracker_cookie === "on";
        var anonymizeIP = s.anonymize_ip === "on";
        var hashIP = s.hash_ip === "on";
        var integrationKey = s.consent_integration || "";
        var consentLevel = s.consent_level_integration || "statistics";

        /* debug logging removed */

        try {
            var dntEnabled = s.respect_dnt === "on";
            if (dntEnabled && typeof navigator !== "undefined" && (navigator.doNotTrack === "1" || navigator.doNotTrack === "yes" || navigator.globalPrivacyControl === true)) {
                var blocked = { allowed: false, mode: "blocked", reason: "dnt" };
                maybeEmitConsentChange(blocked);
                return blocked;
            }
        } catch (err) {
            /* ignore */
        }

        // GDPR disabled: do not gate tracking behind CMP/consent checks.
        // Keep anonymous mode behavior if explicitly enabled by admin settings.
        if (!gdprEnabled) {
            if (anonMode) {
                var gdprOffAnon = { allowed: true, mode: "anonymous", reason: "gdpr_disabled_anonymous_mode" };
                maybeEmitConsentChange(gdprOffAnon);
                return gdprOffAnon;
            }
            var gdprOff = { allowed: true, mode: "full", reason: "gdpr_disabled" };
            maybeEmitConsentChange(gdprOff);
            return gdprOff;
        }

        var collectsPII = !!(setCookie || (!anonymizeIP && !hashIP));
        var hasSource = false;
        var cmpAllows = false;
        if (integrationKey === "slimstat_banner" || integrationKey === "slimstat" || (!integrationKey && s.use_slimstat_banner === "on")) {
            hasSource = s.use_slimstat_banner === "on";
            cmpAllows = hasSource && detectSlimStatBanner(s.gdpr_cookie_name || "slimstat_gdpr_consent") === true;
        } else if (["wp_consent_api", "wpconsent", "wp_consent", "real_cookie_banner", "rcb", "realcookie"].indexOf(integrationKey) !== -1) {
            var consent = detectWPConsentAPI(consentLevel, s.consent_strict === "on");
            hasSource = consent !== null;
            cmpAllows = consent === true;
        }
        if (!cmpAllows) markConsentUpgradeDone(false);
        var limitedCounts = s.consent_strict !== "on" && (anonMode || !collectsPII || !hasSource);
        var decision = {
            allowed: cmpAllows || limitedCounts,
            mode: cmpAllows ? "full" : (limitedCounts ? "anonymous" : "blocked"),
            reason: cmpAllows ? "cmp_allowed" : (hasSource ? "cmp_denied" : "cmp_missing"),
        };
        maybeEmitConsentChange(decision);
        return decision;
    }

    function buildPageviewBase(params, allowPendingSession) {
        if (!isEmpty(params.id) && parseInt(params.id, 10) > 0) return "action=slimtrack&id=" + params.id;
        var base = "action=slimtrack&ref=" + base64Encode(document.referrer) + "&res=" + base64Encode(window.location.href);
        if (!isEmpty(params.ci)) base += "&ci=" + params.ci;
        if (!allowPendingSession) clearSessionState(PENDING_SESSION_KEY);
        var pendingSession = allowPendingSession ? pendingSessionToken() : "";
        if (pendingSession) base += "&sid=" + pendingSession;
        return base;
    }

    var fingerprintLibrary = null;
    var fingerprintNonce = document.currentScript && document.currentScript.nonce || '';
    function loadFingerprintLibrary(params) {
        if (!params.fingerprint_url) return Promise.resolve(null);
        if (window.SlimStatFingerprintLibrary) return Promise.resolve(window.SlimStatFingerprintLibrary.default);
        if (!fingerprintLibrary) {
            // A classic local script also works with CDN setups that do not send module CORS headers.
            fingerprintLibrary = new Promise(function (resolve) {
                var script = document.createElement('script'), finished = false;
                var finish = function () {
                    if (finished) return; finished = true; clearTimeout(timeout);
                    var library = window.SlimStatFingerprintLibrary && window.SlimStatFingerprintLibrary.default;
                    if (!library) fingerprintLibrary = null;
                    resolve(library || null);
                };
                var timeout = setTimeout(finish, 2000);
                script.async = true; script.src = params.fingerprint_url;
                if (fingerprintNonce) script.nonce = fingerprintNonce;
                script.onload = finish; script.onerror = finish;
                document.head.appendChild(script);
            });
        }
        return fingerprintLibrary;
    }

    function sendPageview(options) {
        options = options || {};
        extractSlimStatParams();

        // Prevent duplicate requests with stronger locking mechanism
        var requestKey = "slimstat_pageview_" + (options.isNavigation ? "nav" : "init") + "_" + (options.isConsentRetry ? "retry" : "normal");
        if (window.sendingSlimStatPageview || window[requestKey]) {
            return;
        }
        window.sendingSlimStatPageview = true;
        window[requestKey] = true;

        var params = currentSlimStatParams();

        var consentUpgradeParam = "";
        if (options.consentUpgrade) {
            consentUpgradeParam = "&consent_upgrade=1";
            if (params.id) {
                // Send the current pageview ID (with checksum) so the server can
                // update this specific record, same as in the explicit upgrade AJAX.
                consentUpgradeParam += "&pageview_id=" + encodeURIComponent(params.id);
            }
        }

        var consentDecision = slimstatConsentAllowed(params, {
            isNavigation: !!options.isNavigation,
            isConsentRetry: !!options.isConsentRetry,
        });

        if (!consentDecision.allowed) {
            clearSessionState(PENDING_SESSION_KEY);
            window.sendingSlimStatPageview = false;
            delete window[requestKey];
            return;
        }

        if (options.consentUpgrade && consentDecision.mode === "full") {
            consentUpgradeParam = "&consent_upgrade=1";
            if (params.id) {
                // Send the current pageview ID (with checksum) so the server can
                // update this specific record, same as in the explicit upgrade AJAX.
                consentUpgradeParam += "&pageview_id=" + encodeURIComponent(params.id);
            }
        }

        // Check if this is a navigation event (not initial page load)
        var isNavigationEvent = options.isNavigation || false;

        // A server-created ID still needs browser enrichment (fingerprint, size,
        // timing). buildPageviewBase uses that signed ID to update the existing row.

        // For navigation events, we need to track the new page, not the current one
        if (isNavigationEvent) {
            // Force a new pageview for the navigation event
            params.id = null;
        }

        var pageviewConsentGeneration = consentGeneration;
        var preparedConsentMode = consentDecision.mode;
        var payloadBase = buildPageviewBase(
            params,
            consentDecision.mode === "full" && params.set_tracker_cookie === "on"
        );

        if (!payloadBase) {
            window.sendingSlimStatPageview = false;
            delete window[requestKey];
            return;
        }

        // Prevent duplicate pageview requests
        if (pageviewInProgress) {
            window.sendingSlimStatPageview = false;
            delete window[requestKey];
            return;
        }

        // De-duplicate rapid navigations (e.g., WP Interactivity quick transitions)
        var now = Date.now();
        if (payloadBase === lastPageviewPayload && now - lastPageviewSentAt < 150) {
            window.sendingSlimStatPageview = false;
            delete window[requestKey];
            return;
        }

        lastPageviewPayload = payloadBase;
        lastPageviewSentAt = now;
        var waitForId = SlimStat.empty(params.id) || parseInt(params.id, 10) <= 0; // when new pageview
        var useBeacon = !waitForId && !options.consentUpgrade; // creation and consent upgrades need an acknowledged response

        // Avoid parallel initial pageview duplication
        if (inflightPageview && waitForId) {
            window.sendingSlimStatPageview = false;
            delete window[requestKey];
            return;
        }
        inflightPageview = waitForId;
        pageviewInProgress = true;

        // Reset finalization state when starting new pageview
        // Note: finalizationInProgress is now managed in initSlimStatRuntime scope

        // Consolidated flag reset helper to prevent race conditions
        var resetPageviewFlags = function () {
            // Single source of truth for flag resets
            // Delay allows sendToServer queue to process before allowing next pageview
            setTimeout(function () {
                inflightPageview = false;
                pageviewInProgress = false;
                window.sendingSlimStatPageview = false;
                delete window[requestKey];
                if (pendingConsentUpgrade) {
                    var upgrade = pendingConsentUpgrade;
                    pendingConsentUpgrade = null;
                    requestConsentUpgrade(upgrade);
                }
            }, 200);
        };

        var onComplete = function (success) {
            try {
                if (options.consentUpgrade) {
                    markConsentUpgradeDone(!!success && consentDecision.mode === "full");
                }
            } finally {
                resetPageviewFlags();
            }
        };

        // Add consent parameters if provided (from banner accept)
        if (options.consent && (options.consent === "accepted" || options.consent === "denied")) {
            consentUpgradeParam += "&banner_consent=" + encodeURIComponent(options.consent);
            if (options.consentNonce) {
                consentUpgradeParam += "&banner_consent_nonce=" + encodeURIComponent(options.consentNonce);
            }
        }

        function preparationIsCurrent() {
            var currentConsent = slimstatConsentAllowed(currentSlimStatParams());
            return pageviewConsentGeneration === consentGeneration && currentConsent.allowed && currentConsent.mode === preparedConsentMode;
        }

        function sendPrepared(result) {
            initFingerprintHash(result);
            sendToServer(payloadBase + buildSlimStatData(result && result.components || {}) + consentUpgradeParam, useBeacon,
                { immediate: isEmpty(params.id), onComplete: onComplete, consentGeneration: pageviewConsentGeneration });
        }

        var run = function () {
            if (!preparationIsCurrent()) { onComplete(false); return; }
            consentDecision = slimstatConsentAllowed(currentSlimStatParams());
            if (!consentDecision.allowed) { onComplete(false); return; }
            // If anonymous mode is active, skip fingerprinting entirely to ensure no PII is collected/sent
            if (consentDecision.mode === "anonymous") {
                sendPrepared(null);
                return;
            }

            // FingerprintJS v4 async init; if it fails, proceed without fingerprint
            try {
                var fpPromise = loadFingerprintLibrary(currentSlimStatParams()).then(function (library) {
                    // Consent can be withdrawn while the separate local asset is downloading.
                    if (!preparationIsCurrent() || !library || !library.load) return null;
                    return library.load({ monitoring: false });
                });

                // Only proceed with promise chain if we have a valid promise
                if (fpPromise && typeof fpPromise.then === "function") {
                    fpPromise
                        .then(function (fp) {
                            if (!preparationIsCurrent() || !fp) return null;
                            return fp.get();
                        })
                        .then(function (result) {
                            if (!preparationIsCurrent()) { onComplete(false); return; }
                            sendPrepared(result);
                        })
                        .catch(function () {
                            if (!preparationIsCurrent()) { onComplete(false); return; }
                            sendPrepared(null);
                        });
                } else {
                    // Library not available; proceed without fingerprint
                    sendPrepared(null);
                }
            } catch (e) {
                // Catch synchronous errors (shouldn't happen, but defensive)
                sendPrepared(null);
            }
        };
        if (window.requestIdleCallback) window.requestIdleCallback(run, { timeout: 1000 });
        else setTimeout(run, 250);
    }

    // -------------------------- Consent Management -------------------------- //
    // GDPR consent is now handled by external CMP plugins (Complianz, Cookie Notice, etc.)
    // SlimStat integrates via WP Consent API or custom integrations
    // No internal banner or consent UI is provided

    // -------------------------- Offline Data Handling -------------------------- //
    function storeOffline(payload, recordedAt) {
        if (slimstatConsentAllowed(currentSlimStatParams()).mode !== "full") return;
        try {
            var offline = loadOfflineQueue();
            if (!offline.some(function (item) { return item.p === payload; })) {
                offline.push({ p: payload, t: recordedAt === undefined ? Date.now() : recordedAt });
                saveOfflineQueue(offline);
            }
        } catch (e) {
            // Silently fail if localStorage is not available
        }
    }

    function offlineReplays() {
        var pending = loadSessionState(OFFLINE_REPLAY_KEY, []);
        if (!Array.isArray(pending)) return [];
        var recent = pending.filter(function (entry) { return entry && typeof entry.t === "number" && Date.now() - entry.t <= OFFLINE_MAX_AGE; });
        if (recent.length !== pending.length) saveSessionState(OFFLINE_REPLAY_KEY, recent);
        return recent;
    }

    function settleOfflineReplay(original, retry) {
        if (retry) {
            var entry = offlineReplays().filter(function (item) { return item.p === original; })[0];
            if (!entry) return;
            storeOffline(original, entry.t);
            if (!loadOfflineQueue().some(function (entry) { return entry && entry.p === original; })) return;
        }
        saveSessionState(OFFLINE_REPLAY_KEY, offlineReplays().filter(function (entry) { return entry && entry.p !== original; }));
    }

    function restoreOfflineReplays() {
        offlineReplays().forEach(function (entry) {
            if (entry && entry.p && !offlineInFlight[entry.p]) settleOfflineReplay(entry.p, true);
        });
    }

    function flushOfflineQueue() {
        if (slimstatConsentAllowed(currentSlimStatParams()).mode !== "full") return;
        if (navigator.onLine === false) return;
        try {
            restoreOfflineReplays();
            var offline = loadOfflineQueue();
            if (!offline.length) return;

            var params = currentSlimStatParams();
            if (!slimstatConsentAllowed(params).allowed) return;

            // Send offline items in batches to avoid overwhelming the server
            var batchSize = 5;
            var sent = 0;

            for (var i = 0; i < offline.length && sent < batchSize; i++) {
                var item = offline[i];
                if (item && item.p && !offlineInFlight[item.p]) {
                    // Update payload with current ID if it has a placeholder
                    var payload = item.p;
                    if (payload.indexOf("id=pending") !== -1) {
                        if (!params.id || parseInt(params.id, 10) <= 0) continue;
                        payload = payload.replace("id=pending", "id=" + params.id);
                    }
                    if (offlineInFlight[payload]) continue;

                    // A tab-owned durable copy survives reload without another tab replaying it.
                    // shortcut: cross-tab crash recovery and exactly-once delivery need server idempotency.
                    (function (original, replay, recordedAt) {
                        var pending = offlineReplays();
                        pending.push({ p: replay, t: recordedAt });
                        if (!saveSessionState(OFFLINE_REPLAY_KEY, pending)) return;
                        saveOfflineQueue(loadOfflineQueue().filter(function (entry) { return !entry || entry.p !== original; }));
                        if (loadOfflineQueue().some(function (entry) { return entry && entry.p === original; })) {
                            settleOfflineReplay(replay, false);
                            return;
                        }
                        offlineInFlight[replay] = true;
                        var complete = function (success, rejected) {
                            settleOfflineReplay(replay, !success && !rejected);
                            delete offlineInFlight[replay];
                        };
                        var queued = sendToServer(replay, false, {
                            priority: "normal",
                            offlineReplay: true,
                            onComplete: complete,
                        });
                        if (!queued) complete(false, false);
                    })(item.p, payload, item.t);
                    sent++;
                }
            }
        } catch (e) {
            // Silently fail if there are any issues
        }
    }

    // -------------------------- Public API (legacy names preserved) -------------------------- //
    return {
        // legacy constant (used by base64 algorithm)
        base64_key_str: BASE64_KEY_STR,
        // expose fingerprint
        get fingerprint_hash() {
            return fingerprintHash;
        },
        set fingerprint_hash(v) {
            fingerprintHash = v;
        },
        // legacy wrappers
        utf8_encode: utf8Encode,
        base64_encode: base64Encode,
        get_page_performance: getPagePerformance,
        get_server_latency: getServerLatency,
        // Deprecated GDPR UI removed
        add_event: addEvent,
        in_array: anySubstring,
        empty: isEmpty,
        get_cookie: getCookie,
        send_to_server: sendToServer,
        ss_track: trackInteraction,
        // Exposed because the delegation that must stand aside for submit controls
        // lives in the runtime IIFE below, outside this module's scope — the same
        // reason add_event and ss_track are exposed.
        is_submit_control: isSubmitControl,
        find_submit_control: findSubmitControl,
        init_fingerprint_hash: initFingerprintHash,
        get_slimstat_data: buildSlimStatData,
        get_component_value: getComponentValue,
        // Offline data handling
        store_offline: storeOffline,
        flush_offline_queue: flushOfflineQueue,
        consent: {
            checkAllowed: slimstatConsentAllowed,
            emit: emitConsentEvent,
            normalize: normalizeConsent,
            sendChange: sendConsentChangeToServer,
        },
        requestConsentUpgrade: requestConsentUpgrade,
        // New internal helpers (not documented previously)
        _extract_params: extractSlimStatParams,
        _send_pageview: sendPageview,
        // Expose functions for the runtime
        _assign_runtime_helpers: function (helpers) {
            pendingInteractions = helpers.pendingInteractions;
            loadOfflineQueue = helpers.loadOfflineQueue;
            saveOfflineQueue = helpers.saveOfflineQueue;
            currentSlimStatParams = helpers.currentSlimStatParams;
            pageviewInProgress = helpers.pageviewInProgress;
            restoreOfflineReplays();
        },
    };
})();

// Expose SlimStat to the global scope so it remains accessible after esbuild bundling
window.SlimStat = SlimStat;

// Polyfills for ES5 and older browsers
if (!Element.prototype.matches) {
    Element.prototype.matches =
        Element.prototype.matchesSelector ||
        Element.prototype.mozMatchesSelector ||
        Element.prototype.msMatchesSelector ||
        Element.prototype.oMatchesSelector ||
        Element.prototype.webkitMatchesSelector ||
        function (s) {
            var matches = (this.document || this.ownerDocument).querySelectorAll(s),
                i = matches.length;
            // eslint-disable-next-line no-empty
            while (--i >= 0 && matches.item(i) !== this) {}
            return i > -1;
        };
}
if (!String.prototype.trim) {
    String.prototype.trim = function () {
        return this.replace(/^\s+|\s+$/g, "");
    };
}
if (!Array.isArray) {
    Array.isArray = function (arg) {
        return Object.prototype.toString.call(arg) === "[object Array]";
    };
}
if (!window.requestIdleCallback) {
    window.requestIdleCallback = function (callback) {
        return setTimeout(callback, 250);
    };
}

// Main initialization (refactored)
(function initSlimStatRuntime() {
    // Prerender subrequests carry prefetch headers and may never become a visit.
    // Start the existing consent-aware runtime only when this document activates.
    if (document.prerendering) {
        document.addEventListener("prerenderingchange", initSlimStatRuntime, { once: true });
        return;
    }
    // These functions and variables are now defined in this scope
    // and will be shared with the SlimStat object.
    var pendingInteractions = [];
    var OFFLINE_KEY = "slimstat_offline_queue";
    var pageviewInProgress = false;

    // Helper functions for consent detection (local copies for scope access)
    function isFunction(value) {
        return typeof value === "function";
    }

    function isObject(value) {
        return value !== null && typeof value === "object";
    }

    function getCookieStrict(name) {
        if (!name) return null;
        try {
            var safeName = name.replace(/([.$?*|{}()\[\]\\\/\+^])/g, "\\$1");
            var pattern = "(?:^|;)\\s*" + safeName + "=([^;]*)";
            var match = document.cookie.match(pattern);
            return match ? decodeURIComponent(match[1]) : null;
        } catch (e) {
            return null;
        }
    }

    function loadOfflineQueue() {
        if (SlimStat.consent.checkAllowed(currentSlimStatParams()).mode !== "full") return [];
        try {
            var raw = localStorage.getItem(OFFLINE_KEY);
            if (!raw) return [];
            var arr = JSON.parse(raw);
            if (!Array.isArray(arr)) return [];
            var recent = arr.filter(function (entry) {
                return entry && typeof entry.p === "string" && typeof entry.t === "number" && Date.now() - entry.t <= OFFLINE_MAX_AGE;
            });
            if (recent.length !== arr.length) saveOfflineQueue(recent);
            return recent;
        } catch (e) {
            return [];
        }
    }

    function saveOfflineQueue(arr) {
        if (SlimStat.consent.checkAllowed(currentSlimStatParams()).mode !== "full") return;
        try {
            localStorage.setItem(OFFLINE_KEY, JSON.stringify(arr.slice(-200))); // cap
        } catch (e) {
            /* ignore */
        }
    }

    function currentSlimStatParams() {
        // Ensure global object exists
        if (!window.SlimStatParams) window.SlimStatParams = {};
        return window.SlimStatParams;
    }

    // Share these with the SlimStat IIFE
    SlimStat._assign_runtime_helpers({
        pendingInteractions: pendingInteractions,
        loadOfflineQueue: loadOfflineQueue,
        saveOfflineQueue: saveOfflineQueue,
        currentSlimStatParams: currentSlimStatParams,
        pageviewInProgress: pageviewInProgress,
    });

    var requestConsentUpgrade =
        SlimStat.requestConsentUpgrade ||
        function () {
            return false;
        };

    // -------------------------- Heatmap capture -------------------------- //
    // Runs only when the server sent SlimStatParams.hm ({l: "main"|"full", r: rate per 10000}),
    // which needs capture on, this page listed and a heatmap viewer installed. Stored per
    // element: selector plus the offset inside it, so the viewer can place clicks at any width.
    // The server re-checks every gate; this side only keeps the visitor's cost low.
    var HM_FLUSH_AT = 20;
    var HM_MAX_CLICKS = 200;
    var HM_INTERACTIVE = "a,button,input,select,textarea,label,summary,[role=button],[onclick]";
    var HM_UNSTABLE = /\d{3,}|^(is|has|js)-|active|hover|focus|open|current|selected|visible|hidden/;
    var heatmap = null; // { id, key: checksummed id, seq, sel: {selector: index}, s: [], r: [], maxY }
    var heatmapSeq = {}; // last id -> next seq; the id can blink out (stale-id recovery) and come back
    var recentClicks = [];

    function heatmapParams() {
        var hm = currentSlimStatParams().hm;
        return hm && (hm.l === "main" || hm.l === "full") ? hm : null;
    }

    function heatmapId() {
        var id = parseInt(currentSlimStatParams().id, 10);
        return id > 0 ? id : 0;
    }

    function heatmapSampled(id, hm) {
        return ((id % 10000) * 6181) % 10000 < parseInt(hm.r, 10);
    }

    // The batch for the current pageview. Navigation clears or replaces the id, so a batch
    // whose id no longer matches is sent first, under the checksummed id it was captured with.
    function heatmapBatch() {
        var id = heatmapId();
        if (heatmap && heatmap.id && heatmap.id !== id) heatmapFlush(false);
        if (!heatmap) heatmap = { id: 0, key: "", seq: 0, sel: {}, s: [], r: [], maxY: window.innerHeight || 0 };
        if (!heatmap.id && id) {
            // Rows (id, kind, seq) are unique server side; a reused seq would be dropped.
            var base = heatmapSeq[id] || 0;
            heatmap.r.forEach(function (row) {
                row[0] += base;
            });
            heatmap.seq += base;
            heatmap.id = id;
            heatmap.key = String(currentSlimStatParams().id);
        }
        return heatmap;
    }

    function stableToken(token) {
        return /^[A-Za-z][A-Za-z0-9_-]{0,63}$/.test(token) && !HM_UNSTABLE.test(token);
    }

    // #id, or tag.class.class:nth-of-type(n), up to 6 levels joined by " > ", at most 255 chars.
    function heatmapSelector(el) {
        var parts = [];
        var length = 0;
        while (el && el.nodeType === 1 && el !== document.body && el !== document.documentElement && parts.length < 6) {
            var id = el.getAttribute("id");
            var part;
            if (id && stableToken(id)) {
                part = "#" + id;
            } else {
                part = el.nodeName.toLowerCase();
                if (!/^[a-z][a-z0-9-]*$/.test(part)) return parts.join(" > ");
                var classes = (el.getAttribute("class") || "").split(/\s+/).filter(stableToken).slice(0, 2);
                if (classes.length) part += "." + classes.join(".");
                var n = 1;
                var same = false;
                for (var sib = el.parentNode && el.parentNode.firstElementChild; sib; sib = sib.nextElementSibling) {
                    if (sib === el) continue;
                    if (sib.nodeName === el.nodeName) {
                        same = true;
                        if (sib.compareDocumentPosition(el) & 4) n++;
                    }
                }
                if (same) part += ":nth-of-type(" + n + ")";
            }
            if (length + part.length + 3 > 255) break;
            parts.unshift(part);
            length += part.length + 3;
            if (part.charAt(0) === "#") break;
            el = el.parentNode;
        }
        return parts.join(" > ");
    }

    function closestMatch(el, selector) {
        while (el && el.nodeType === 1) {
            if (el.matches(selector)) return el;
            el = el.parentNode;
        }
        return null;
    }

    function heatmapConsentAllowed() {
        var consent = SlimStat.consent.checkAllowed(currentSlimStatParams());
        if (consent && consent.allowed && consent.mode === "full") return true;
        heatmap = null;
        recentClicks = [];
        return false;
    }

    function heatmapClick(e) {
        var hm = heatmapParams();
        if (!hm || !e || e.isTrusted === false || e.detail === 0 || !heatmapConsentAllowed()) return;
        var id = heatmapId();
        if (id && !heatmapSampled(id, hm)) return;
        var target = e.target && e.target.nodeType === 1 ? e.target : e.target && e.target.parentNode;
        if (!target || closestMatch(target, ".noslimstat,[data-slimstat-hm-ignore]")) return;
        try {
            if (window.getSelection && String(window.getSelection()).length) return;
        } catch (err) {
            /* ignore */
        }

        var batch = heatmapBatch();
        if (batch.seq >= HM_MAX_CLICKS) return;
        var anchor = closestMatch(target, HM_INTERACTIVE);
        if (!anchor && hm.l !== "full") return;
        var el = anchor || target;
        var flags = anchor ? 1 : 0;
        if (!anchor) {
            try {
                if (window.getComputedStyle(el).cursor !== "pointer") flags |= 2;
            } catch (err) {
                /* ignore */
            }
        }

        var now = Date.now();
        recentClicks = recentClicks.filter(function (c) {
            return now - c.t < 1000 && Math.abs(c.x - e.clientX) <= 30 && Math.abs(c.y - e.clientY) <= 30;
        });
        recentClicks.push({ t: now, x: e.clientX, y: e.clientY });
        if (recentClicks.length >= 3) flags |= 4;

        var index = -1;
        var selector = heatmapSelector(el);
        if (selector) {
            if (!Object.prototype.hasOwnProperty.call(batch.sel, selector)) {
                // Labels only from interactive elements, never what a visitor typed.
                var label = anchor ? (el.getAttribute("aria-label") || (/^(input|select|textarea)$/i.test(el.nodeName) ? "" : el.textContent) || "") : "";
                batch.sel[selector] = batch.s.length;
                batch.s.push([selector, label.replace(/\s+/g, " ").trim().slice(0, 40)]);
            }
            index = batch.sel[selector];
        }
        var rect = el.getBoundingClientRect();
        var rx = rect.width ? Math.round(((e.clientX - rect.left) / rect.width) * 10000) : 0;
        var ry = rect.height ? Math.round(((e.clientY - rect.top) / rect.height) * 10000) : 0;
        var clamp = function (v) {
            return Math.max(0, Math.min(10000, v));
        };
        batch.r.push([batch.seq++, flags, index, clamp(rx), clamp(ry), Math.max(0, Math.round(e.pageX)), Math.max(0, Math.round(e.pageY)), window.innerWidth || 0, window.innerHeight || 0]);
        if (batch.r.length >= HM_FLUSH_AT) heatmapFlush(false);
    }

    function heatmapScroll() {
        var hm = heatmapParams();
        if (!hm || hm.l !== "full") return;
        var ticking = false;
        window.addEventListener(
            "scroll",
            function () {
                if (ticking) return;
                ticking = true;
                window.requestAnimationFrame(function () {
                    ticking = false;
                    if (!heatmapConsentAllowed()) return;
                    var batch = heatmapBatch();
                    batch.maxY = Math.max(batch.maxY, Math.round((window.pageYOffset || 0) + window.innerHeight));
                });
            },
            { passive: true }
        );
    }

    // The batch as an &hm= parameter, or "" when there is nothing to send. With final, a full
    // level batch carries the scroll row, which also marks the pageview as captured.
    function takeHeatmap(id, final) {
        var hm = heatmapParams();
        var batch = heatmap;
        if (!hm || !batch || !id || (batch.id && batch.id !== id) || !heatmapSampled(id, hm)) return "";
        var scroll = final && hm.l === "full";
        if (!batch.r.length && !scroll) return "";
        if (!heatmapConsentAllowed()) return "";
        var data = { v: 2, vw: window.innerWidth || 0, vh: window.innerHeight || 0, s: batch.s, r: batch.r };
        if (scroll) data.sc = [batch.maxY, Math.round(document.documentElement.scrollHeight || 0)];
        // Selectors are per request; seq keeps counting so retries overwrite, never duplicate.
        batch.r = [];
        batch.s = [];
        batch.sel = {};
        return "&hm=" + encodeURIComponent(JSON.stringify(data));
    }

    function heatmapFlush(final) {
        if (!heatmap || !heatmap.id) return;
        var batch = heatmap;
        heatmapSeq = {}; // an earlier pageview's id never returns, so one entry is enough
        heatmapSeq[batch.id] = batch.seq;
        var raw = takeHeatmap(batch.id, final);
        if (raw) SlimStat.send_to_server("action=slimtrack&id=" + batch.key + raw, true, { priority: "normal" });
        if (batch.id !== heatmapId()) heatmap = null;
    }

    // Track whether we've already finalized the current pageview (avoid duplicate beacons)
    var finalizedPageviews = {};
    // Track currently in-flight finalization requests to avoid races
    var inFlightFinalizations = {};
    // Finalization state management (moved from SlimStat closure to avoid scope issues)
    var finalizationInProgress = false;
    var lastFinalizationReason = "";
    var lastFinalizationTime = 0;
    var FINALIZATION_COOLDOWN = 1000; // 1 second cooldown between finalizations
    // Global interaction flag used to avoid sending a duplicate pageview when the user leaves
    try {
        if (typeof window.__slimstatHasInteraction === "undefined") window.__slimstatHasInteraction = false;
    } catch (e) {
        /* ignore */
    }
    // Global flag to prevent concurrent pageview sends
    try {
        if (typeof window.sendingSlimStatPageview === "undefined") window.sendingSlimStatPageview = false;
        if (typeof window.slimstatPageviewTracked === "undefined") window.slimstatPageviewTracked = false;
    } catch (e) {
        /* ignore */
    }

    function finalizeCurrent(reason) {
        var p = currentSlimStatParams();
        if (!p.id || parseInt(p.id, 10) <= 0 || finalizedPageviews[p.id] || inFlightFinalizations[p.id]) return; // no pageview id yet or already finalized/in-flight

        var now = Date.now();
        if (finalizationInProgress || (reason === lastFinalizationReason && now - lastFinalizationTime < FINALIZATION_COOLDOWN)) return;

        finalizationInProgress = true;
        lastFinalizationReason = reason;
        lastFinalizationTime = now;

        // Mark in-flight to prevent concurrent senders (race protection)
        inFlightFinalizations[p.id] = true;

        // Old behavior: send a simple finalize to let the server compute dt_out.
        // The heatmap batch rides along, so most pageviews cost no extra request.
        // ponytail: clicks after a finalize (tab hidden, then shown again) wait for the next 20.
        if (heatmapParams()) heatmapBatch();
        var payload = "action=slimtrack&id=" + p.id + (reason ? "&fv=" + encodeURIComponent(reason) : "") + takeHeatmap(parseInt(p.id, 10), true);
        SlimStat.send_to_server(payload, true, { priority: "high", immediate: false });

        // Mark finalized and clear in-flight after a short window
        finalizedPageviews[p.id] = true;
        setTimeout(function () {
            delete inFlightFinalizations[p.id];
            finalizationInProgress = false;
        }, 120);
    }

    // Observe for parameter mutations without rescanning every script on unrelated DOM updates.
    function containsParams(node) {
        return node.localName === "script" || node.localName === "meta" ||
            (node.querySelector && node.querySelector('script,meta[name="slimstat-params"]'));
    }
    var observer = new MutationObserver(function (changes) {
        var id = currentSlimStatParams().id;
        if (SlimStat.empty(id) || parseInt(id, 10) <= 0) {
            if (changes.some(function (change) {
                var node = change.type === "characterData" ? change.target.parentNode : change.target;
                return (node && (node.localName === "script" || node.localName === "meta")) ||
                    Array.prototype.some.call(change.addedNodes, containsParams) ||
                    Array.prototype.some.call(change.removedNodes, containsParams);
            })) SlimStat._extract_params();
        }
    });
    // The root exists even when the tracker runs in head, before body is parsed.
    observer.observe(document.documentElement, { childList: true, subtree: true, characterData: true, attributeFilter: ["content", "name"] });

    // Subresources must not hold the initial pageview until the visitor has already left.
    function startInitialPageview() {
        // sendPageview extracts the current parameters before checking consent.
        SlimStat._send_pageview();

        // Flush any offline stored payloads after initial pageview queued
        setTimeout(function () {
            try {
                if (navigator.onLine !== false) SlimStat.flush_offline_queue();
            } catch (e) {}
        }, 500);
    }
    if (document.readyState === "loading") {
        SlimStat.add_event(document, "DOMContentLoaded", startInitialPageview);
    } else {
        startInitialPageview();
    }

    // Tell the server about a WP Consent API decision: only the server can remove the HttpOnly tracking cookie.
    function forwardWpConsentDecision(params, hasConsent) {
        try {
            // Clear consent upgrade state when consent is denied
            if (!hasConsent) {
                if (SlimStat.consent.checkAllowed(params, {}).reason === "cmp_denied") return;
            }

            var parsedConsent = SlimStat.consent.normalize({
                statistics: hasConsent ? "allow" : "deny",
            });

            var pageviewId = null;
            if (params.id && parseInt(params.id, 10) > 0) {
                pageviewId = params.id;
            }

            SlimStat.consent.sendChange("wp_consent_api", parsedConsent, pageviewId);
        } catch (consentError) {}
    }

    // Listen for WP Consent API consent changes and retry pageview if previously blocked
    document.addEventListener("wp_listen_for_consent_change", function (event) {
        try {
            var detail = (event && event.detail) || {};
            var params = currentSlimStatParams();
            var selectedCategory = params.consent_level_integration || "statistics";
            var retryKey = "slimstatConsentRetried_" + selectedCategory;

            if (detail[selectedCategory] && detail[selectedCategory] === "allow" && (!window[retryKey] || window[retryKey] === false)) {
                window[retryKey] = true;
                requestConsentUpgrade();
            } else if (detail[selectedCategory] === "deny" && params.consent_integration === "wp_consent_api") {
                // wp_set_consent() fires only this event, so a withdrawal made in Complianz or CookieYes arrives here.
                // CookieYes also writes "deny" on a first visit, before any decision: nothing to withdraw, no server call.
                // Real Cookie Banner sites arrive here too: that plugin was never a selectable integration, they use this setting.
                window[retryKey] = false;
                var decision = SlimStat.consent.checkAllowed(params, {});
                if (decision.withdrawn && decision.reason !== "cmp_denied") forwardWpConsentDecision(params, false);
            }
        } catch (e) {
            /* ignore */
        }
    });

    // Backwards compatibility: some integrations expose a helper on window
    if (typeof window.wp_listen_for_consent_change === "function") {
        try {
            window.wp_listen_for_consent_change(function (category) {
                var params = currentSlimStatParams();
                var selectedCategory = params.consent_level_integration || "statistics";
                var retryKey = "slimstatConsentRetried_" + selectedCategory;

                if (category === selectedCategory && (!window[retryKey] || window[retryKey] === false)) {
                    window[retryKey] = true;
                    requestConsentUpgrade();
                }
            });
        } catch (e) {
            /* ignore */
        }
    }

    // Listen for consent type definitions to catch late initializations
    document.addEventListener("wp_consent_type_defined", function () {
        try {
            var params = currentSlimStatParams();
            var selectedCategory = params.consent_level_integration || "statistics";
            var retryKey = "slimstatConsentRetried_" + selectedCategory;

            if (!window[retryKey]) {
                if (typeof window.wp_has_consent === "function") {
                    if (window.wp_has_consent(selectedCategory)) {
                        window[retryKey] = true;
                        requestConsentUpgrade();
                    }
                } else {
                    window[retryKey] = true;
                    requestConsentUpgrade();
                }
            }
        } catch (e) {
            /* ignore */
        }
    });

    // Standard WP Consent API event listener
    document.addEventListener("wp_consent_change", function (event) {
        if (event.detail && event.detail.category) {
            var category = event.detail.category;
            var params = currentSlimStatParams();
            var selectedCategory = params.consent_level_integration || "statistics";

            // Use category-specific retry flag to prevent race conditions between CMPs
            var retryKey = "slimstatConsentRetried_" + selectedCategory;
            var consentRetried = window[retryKey] || false;

            var shouldTrack = !consentRetried && category === selectedCategory && (!params.id || parseInt(params.id, 10) <= 0);

            if (shouldTrack) {
                // Double-check with WP Consent API if available
                if (typeof window.wp_has_consent === "function" && !window.wp_has_consent(selectedCategory)) return;
                window[retryKey] = true;
                requestConsentUpgrade();
            }

            // Send consent change to server via REST API
            if (category === selectedCategory) {
                try {
                    var hasConsent = false;
                    if (typeof window.wp_has_consent === "function") {
                        hasConsent = window.wp_has_consent(selectedCategory);
                    } else if (event.detail.consent !== undefined) {
                        hasConsent = event.detail.consent === true || event.detail.consent === "allow";
                    }

                    forwardWpConsentDecision(params, hasConsent);
                } catch (consentError) {}
            }
        }
    });

    // CMP-specific listeners
    // Define tryTrackIfAllowed in outer scope so consent helpers can access it
    function tryTrackIfAllowed(extraOptions) {
        var params = currentSlimStatParams();
        var selectedCategory = params.consent_level_integration || "statistics";
        var integrationKey = params.consent_integration || "";

        if (typeof window.wp_has_consent === "function") {
            try {
                var hasConsent = window.wp_has_consent(selectedCategory);
                if (!hasConsent) {
                    return;
                }
            } catch (err) {
                return;
            }
        }

        if (integrationKey === "real_cookie_banner" || integrationKey === "rcb" || integrationKey === "realcookie") {
            var rcbConsent = SlimStat.consent.checkAllowed(params, { isConsentRetry: true });
            if (!rcbConsent.allowed || rcbConsent.mode !== "full") {
                return;
            }
        }

        requestConsentUpgrade(extraOptions || {});
    }

    // CMP-specific listeners
    (function registerCmpListeners() {
        // Complianz: enable specific category
        document.addEventListener("cmplz_enable_category", function (e) {
            var params = currentSlimStatParams();
            var selectedCategory = params.consent_level_integration || "statistics";
            var cat = (e && e.detail && (e.detail.category || e.detail)) || "";
            if (cat === selectedCategory) tryTrackIfAllowed();
        });

        // Complianz: status event (allow/deny)
        document.addEventListener("cmplz_event_status", function (e) {
            var params = currentSlimStatParams();
            var selectedCategory = params.consent_level_integration || "statistics";
            var d = (e && e.detail) || {};
            var cat = d.category || d.type || "";
            var allowed = d.status === "allow" || d.enabled === true;
            if (cat === selectedCategory && allowed) tryTrackIfAllowed();
        });

        // Real Cookie Banner - multiple event names for compatibility
        var rcbHandlerDebounceTimer = null;
        var rcbHandlerLastCall = 0;
        function handleRCBConsentChange(e) {
            var now = Date.now();
            var params = currentSlimStatParams();
            var integrationKey = params.consent_integration || "";

            if (integrationKey !== "real_cookie_banner" && integrationKey !== "rcb" && integrationKey !== "realcookie") {
                return;
            }

            var selectedCategory = params.consent_level_integration || "statistics";
            var ok = false;
            var consentData = null;

            if (e && e.detail) {
                if (e.detail.consent && selectedCategory in e.detail.consent) {
                    var categoryConsent = e.detail.consent[selectedCategory];
                    if (typeof categoryConsent === "boolean") {
                        ok = categoryConsent;
                        consentData = e.detail.consent;
                    } else if (categoryConsent && categoryConsent.cookie !== null) {
                        ok = true;
                        consentData = e.detail.consent;
                    }
                } else if (e.detail.button && (e.detail.button === "accept_all" || e.detail.button === "accept_essentials" || e.detail.button === "save")) {
                    var consentCheck = SlimStat.consent.checkAllowed(params, {});
                    ok = consentCheck && consentCheck.allowed && consentCheck.mode === "full";
                    if (e.detail.consent) {
                        consentData = e.detail.consent;
                    }
                }
            }

            if (!ok && typeof window.wp_has_consent === "function") {
                ok = !!window.wp_has_consent(selectedCategory);
            }

            // Send consent change to server via REST API
            try {
                var parsedConsent = SlimStat.consent.normalize(consentData || { statistics: ok });
                var pageviewId = null;
                if (params.id && parseInt(params.id, 10) > 0) {
                    pageviewId = params.id;
                }
                SlimStat.consent.sendChange("real_cookie_banner", parsedConsent, pageviewId);
            } catch (rcbError) {}

            if (!ok) {
                var consentCheck = SlimStat.consent.checkAllowed(params, {});
                ok = consentCheck && consentCheck.allowed && consentCheck.mode === "full";
            }

            if (ok) {
                clearTimeout(rcbHandlerDebounceTimer);
                var timeSinceLastCall = now - rcbHandlerLastCall;
                var debounceDelay = timeSinceLastCall < 100 ? 100 - timeSinceLastCall : 0;
                rcbHandlerDebounceTimer = setTimeout(function () {
                    // Rely on tryTrackIfAllowed so the new consent upgrade flow runs uniformly
                    var params = currentSlimStatParams();
                    if (!params.id || parseInt(params.id, 10) <= 0) {
                        tryTrackIfAllowed();
                    } else {
                        SlimStat.requestConsentUpgrade();
                    }
                }, debounceDelay);
                rcbHandlerLastCall = now;
            }
        }

        // Listen for all RCB event variations
        document.addEventListener("RealCookieBannerConsentChanged", handleRCBConsentChange);
        document.addEventListener("rcb-consent-changed", handleRCBConsentChange);
        document.addEventListener("rcb-consent-update", handleRCBConsentChange);
        document.addEventListener("rcb-consent-saved", handleRCBConsentChange);

        // CookieYes (cookie-law-info) events
        // Fire after a short delay to allow WP Consent API state to update
        document.addEventListener("cookieyes_consent_update", function () {
            setTimeout(tryTrackIfAllowed, 50);
        });
        document.addEventListener("cookieyes_preferences_update", function () {
            setTimeout(tryTrackIfAllowed, 50);
        });
        // Older CookieYes/CLI plugins
        document.addEventListener("cli_consent_update", function () {
            setTimeout(tryTrackIfAllowed, 50);
        });
    })();

    // Before unload finalize if we have an active id
    // Use multiple lifecycle signals to improve reliability across SPA / tab discard / mobile browsers
    SlimStat.add_event(document, "visibilitychange", function () {
        // Only finalize if we have an active ID and the page is actually hidden
        var params = currentSlimStatParams();
        if (document.visibilityState === "hidden" && params.id && parseInt(params.id, 10) > 0) {
            debouncedFinalize("visibility");
        }
    });
    SlimStat.add_event(window, "pagehide", function () {
        // Only finalize if we have an active ID
        var params = currentSlimStatParams();
        if (params.id && parseInt(params.id, 10) > 0) {
            debouncedFinalize("pagehide");
        }
    });
    SlimStat.add_event(window, "beforeunload", function () {
        // Only finalize if we have an active ID
        var params = currentSlimStatParams();
        if (params.id && parseInt(params.id, 10) > 0) {
            debouncedFinalize("beforeunload");
        }
    });

    // Add a small delay between finalization attempts to prevent rapid-fire duplicates
    var finalizationTimeout = null;
    function debouncedFinalize(reason) {
        // Don't finalize if already finalized for this pageview ID
        var p = currentSlimStatParams();
        if (!p.id || finalizedPageviews[p.id]) return;

        if (finalizationTimeout) {
            clearTimeout(finalizationTimeout);
        }
        finalizationTimeout = setTimeout(function () {
            finalizeCurrent(reason);
        }, 50);
    }

    // Online event to resend offline queue
    SlimStat.add_event(window, "online", function () {
        SlimStat.flush_offline_queue();
        flushPendingInteractions();
    });

    // Before unload, persist any pending interactions that don't have an ID yet
    SlimStat.add_event(window, "beforeunload", function () {
        var params = currentSlimStatParams();
        if (SlimStat.consent.checkAllowed(params).mode !== "full") { pendingInteractions.length = 0; return; }
        if ((!params.id || parseInt(params.id, 10) <= 0) && pendingInteractions.length > 0) {
            // No ID assigned, so we can't send these. Store them offline.
            // We assume they are for the most recent pageview attempt.
            var offline = loadOfflineQueue();
            pendingInteractions.forEach(function (raw) {
                // To send these later, we need to stub a payload.
                // We'll add a placeholder that the server-side can reconcile.
                var placeholderPayload = "action=slimtrack&id=pending" + raw;
                offline.push({ p: placeholderPayload, t: Date.now() });
            });
            saveOfflineQueue(offline);
            pendingInteractions.length = 0; // Clear buffer
        }
    });

    function setupClickDelegation() {
        SlimStat.add_event(document.body, "click", function (e) {
            try {
                heatmapClick(e);
            } catch (err) {
                /* never let capture break the legacy events below */
            }
            var target = e.target;
            while (target && target !== document.body) {
                // Skip GDPR consent buttons to avoid duplicate processing
                if (target.hasAttribute && target.hasAttribute("data-consent")) {
                    break;
                }
                if (target.matches && target.matches("a,button,input,area")) {
                    // Stand aside: the form's own submit event, below, records this
                    // interaction. Tracking the click too counts every button-clicked
                    // conversion twice, and clicking the button is how most people
                    // submit a form.
                    //
                    // Deliberate consequence: when the submission does not happen —
                    // constraint validation fails, or site code cancels it — no submit
                    // event fires and nothing is recorded. That is the intended
                    // reading. Nothing was submitted, so there is no conversion, and
                    // filing it as a click would put a phantom in the funnel.
                    if (SlimStat.is_submit_control(target)) {
                        break;
                    }
                    SlimStat.ss_track(e, null, null);
                    break;
                }
                target = target.parentNode;
            }
        });

        // No GDPR consent buttons; managed by CMPs

        // Track form submissions, including Enter key and requestSubmit().
        SlimStat.add_event(document.body, "submit", function (e) {
            var form = e.target;
            if (!form || !form.nodeName || form.nodeName.toLowerCase() !== "form") return;

            // Skip consent forms
            if (form.hasAttribute && form.hasAttribute("data-consent")) return;

            // e.submitter names the control that actually triggered this submission;
            // the selector fallback can only guess the first one. The target matters
            // because ss_track derives the tracked resource from it — a button yields
            // its form's action, a form yields nothing.
            var submitBtn = e.submitter || SlimStat.find_submit_control(form);
            var syntheticEvent = {
                type: "submit",
                target: submitBtn || form,
                which: 1
            };
            SlimStat.ss_track(syntheticEvent, null, true);
        });
    }

    function setupNavigationHooks() {
        // WordPress Interactivity API Event
        SlimStat.add_event(document, "wp-interactivity:navigate", function () {
            // Prevent duplicate navigation events
            if (pageviewInProgress) {
                return;
            }

            // Capture current URL; only act if it actually changes
            var oldPathname = window.location.pathname;
            var oldSearch = window.location.search;

            // Defer the new pageview call to allow the DOM and URL to update
            setTimeout(function () {
                var newPathname = window.location.pathname;
                var newSearch = window.location.search;
                if (newPathname !== oldPathname || newSearch !== oldSearch) {
                    var params = currentSlimStatParams();
                    if (params.id && parseInt(params.id, 10) > 0) {
                        debouncedFinalize("navigation");
                    }
                    SlimStat._send_pageview({ isNavigation: true });
                }
            }, 150);
        });

        // History API overrides (fallback for SPAs / Interactivity polyfills)
        if (window.history && history.pushState) {
            var originalPush = history.pushState;
            var originalReplace = history.replaceState;

            var stateChangeHandler = function (isReplace) {
                var oldPathname = window.location.pathname;
                var oldSearch = window.location.search;

                // Apply original function
                var originalFunc = isReplace ? originalReplace : originalPush;
                var originalArgs = Array.prototype.slice.call(arguments, 1);
                var res = originalFunc.apply(this, originalArgs);

                // After a short delay, check if navigation occurred
                setTimeout(function () {
                    var newPathname = window.location.pathname;
                    var newSearch = window.location.search;

                    // A navigation is a change in pathname or a significant change in search params
                    if (newPathname !== oldPathname || newSearch !== oldSearch) {
                        var params = currentSlimStatParams();
                        if (params.id && parseInt(params.id, 10) > 0) {
                            debouncedFinalize("history");
                        }
                        SlimStat._send_pageview({ isNavigation: true });
                    }
                }, 150);

                return res;
            };

            history.pushState = function () {
                var args = Array.prototype.slice.call(arguments);
                args.unshift(false);
                return stateChangeHandler.apply(this, args);
            };

            history.replaceState = function () {
                var args = Array.prototype.slice.call(arguments);
                args.unshift(true);
                return stateChangeHandler.apply(this, args);
            };

            SlimStat.add_event(window, "popstate", function () {
                // Prevent duplicate popstate events
                if (pageviewInProgress) {
                    return;
                }

                // Defer to allow URL to update
                setTimeout(function () {
                    // Always track navigation events for SPA behavior
                    // This ensures navigation is tracked even when server-side tracking is active
                    currentSlimStatParams().id = null;
                    SlimStat._send_pageview({ isNavigation: true });
                }, 150);
            });
        }
    }

    // Setup interaction tracking
    // shortcut: head-loaded clicks before DOMContentLoaded are missed; revisit if pre-ready capture is required.
    if (document.body) setupClickDelegation();
    else SlimStat.add_event(document, "DOMContentLoaded", setupClickDelegation);
    heatmapScroll();
    setupNavigationHooks();

    /**
     * Setup Consent Upgrade Handler
     *
     * Listens for consent events from various CMPs (Consent Management Platforms)
     * and upgrades anonymous tracking to full PII tracking when consent is granted.
     *
     * Flow:
     * 1. User visits site → Anonymous tracking (hashed IP, no cookies)
     * 2. User grants consent → Consent event fired
     * 3. AJAX request sent to upgrade existing pageview record
     * 4. IP hash replaced with real IP, tracking cookie set
     */
    function setupConsentUpgradeHandler() {
        var legacyEvents = ["RCB/OptIn", "RCB/OptIn/All", "cookieyes_consent_update", "cookieyes_preferences_update", "cli_consent_update", "wp_listen_load", "wp_consent_type_functional", "wp_consent_type_statistics", "slimstat_banner_consent"];

        legacyEvents.forEach(function (eventName) {
            document.addEventListener(eventName, function (e) {
                requestConsentUpgrade(e);
            });
        });

        document.addEventListener("slimstat:consent:updated", function (event) {
            if (event && event.detail && event.detail.allowed && event.detail.mode === "full") {
                requestConsentUpgrade();
            }
        });

        SlimStat.requestConsentUpgrade = requestConsentUpgrade;
    }

    function initSlimStatBanner() {
        var bannerInitialized = false;
        var closeTimer = null;

        function attachBannerHandlers() {
            if (bannerInitialized) {
                return;
            }

            var params = currentSlimStatParams();
            if (!params || params.use_slimstat_banner !== "on") {
                return;
            }

            var banner = document.getElementById("slimstat-gdpr-banner");
            if (!banner) {
                return;
            }

            bannerInitialized = true;
            var returnFocus = null;
            var cookieName = params.gdpr_cookie_name || "slimstat_gdpr_consent";
            function showBanner(trigger) {
                // A close scheduled by the previous decision must not shut a banner that was reopened meanwhile.
                clearTimeout(closeTimer);
                returnFocus = trigger || null;
                // Keep cached markup visitor-independent and read the latest choice on every reopen.
                var saved = banner.querySelector(".slimstat-gdpr-choice");
                if (saved) {
                    var current = getCookieStrict(cookieName);
                    saved.textContent = current === "accepted" || current === "denied" ? saved.getAttribute("data-" + current) : "";
                }
                banner.hidden = false;
                banner.classList.remove("hiding");
                banner.classList.add("show");
                document.querySelectorAll(".slimstat-privacy-settings").forEach(function (button) { button.setAttribute("aria-expanded", "true"); });
                if (trigger) banner.querySelector("[data-consent]").focus();
            }
            document.addEventListener("click", function (event) {
                var target = event.target.closest && event.target.closest(".slimstat-privacy-settings");
                if (target) { event.preventDefault(); showBanner(target); }
            });
            banner.addEventListener("slimstat:banner:closed", function () {
                document.querySelectorAll(".slimstat-privacy-settings").forEach(function (button) { button.setAttribute("aria-expanded", "false"); });
                if (returnFocus) returnFocus.focus();
            });
            var choice = getCookieStrict(cookieName);
            if (choice !== "accepted" && choice !== "denied") setTimeout(function () { showBanner(null); }, 50);

            var buttons = banner.querySelectorAll("[data-consent]");
            for (var i = 0; i < buttons.length; i++) {
                (function (button) {
                    if (button.addEventListener) {
                        button.addEventListener(
                            "click",
                            function (event) {
                                if (event && typeof event.preventDefault === "function") {
                                    event.preventDefault();
                                }
                                if (event && typeof event.stopPropagation === "function") {
                                    event.stopPropagation();
                                }
                                var consent = button.getAttribute("data-consent") || "";
                                submitBannerDecision(consent, banner);
                            },
                            false
                        );
                    } else if (button.attachEvent) {
                        button.attachEvent("onclick", function (event) {
                            if (event && typeof event.preventDefault === "function") {
                                event.preventDefault();
                            }
                            if (event && typeof event.stopPropagation === "function") {
                                event.stopPropagation();
                            }
                            var consent = button.getAttribute("data-consent") || "";
                            submitBannerDecision(consent, banner);
                        });
                    } else {
                        button.onclick = function (event) {
                            if (event && typeof event.preventDefault === "function") {
                                event.preventDefault();
                            }
                            if (event && typeof event.stopPropagation === "function") {
                                event.stopPropagation();
                            }
                            var consent = button.getAttribute("data-consent") || "";
                            submitBannerDecision(consent, banner);
                        };
                    }
                })(buttons[i]);
            }
        }

        function submitBannerDecision(consent, bannerEl) {
            if (!consent || (consent !== "accepted" && consent !== "denied")) {
                return;
            }

            var params = currentSlimStatParams();
            var nonce = params.wp_rest_nonce || "";
            var cookieName = params.gdpr_cookie_name || "slimstat_gdpr_consent";
            var cookiePath = params.gdpr_cookie_path || params.baseurl || "/";
            var cookieDomain = params.gdpr_cookie_domain || "";

            // Set cookie immediately
            try {
                var expiry = new Date();
                expiry.setTime(expiry.getTime() + 365 * 24 * 60 * 60 * 1000);
                var cookie = cookieName + "=" + consent + "; path=" + cookiePath + "; expires=" + expiry.toUTCString() + "; SameSite=Lax";
                if (cookieDomain) {
                    cookie += "; domain=" + cookieDomain;
                }
                if (window && window.location && window.location.protocol === "https:") {
                    cookie += "; Secure";
                }
                document.cookie = cookie;
            } catch (cookieError) {
                /* ignore cookie errors */
            }

            // Close banner with animation (before request)
            if (bannerEl && bannerEl.classList) {
                bannerEl.classList.remove("show");
                bannerEl.classList.add("hiding");
            } else if (bannerEl) {
                // Fallback for browsers without classList
                bannerEl.style.transition = "transform 0.3s ease-out, opacity 0.3s ease-out";
                bannerEl.style.transform = "translateY(100%)";
                bannerEl.style.opacity = "0";
            }

            // Keep the controls available for withdrawal on this page and cached pages.
            closeTimer = setTimeout(function () {
                if (bannerEl) {
                    bannerEl.hidden = true;
                    bannerEl.dispatchEvent(new Event("slimstat:banner:closed"));
                }
            }, 350);

            // Dispatch consent event immediately
            if (consent === "accepted") {
                try {
                    if (typeof CustomEvent === "function") {
                        document.dispatchEvent(new CustomEvent("slimstat_banner_consent", { detail: { consent: consent } }));
                    } else {
                        var evt = document.createEvent("Event");
                        evt.initEvent("slimstat_banner_consent", true, true);
                        document.dispatchEvent(evt);
                    }
                } catch (dispatchError) {
                    /* ignore */
                }

                // Send consent change to server via REST API
                try {
                    var parsedConsent = SlimStat.consent.normalize(consent);
                    var pageviewId = null;
                    if (params.id && parseInt(params.id, 10) > 0) {
                        pageviewId = params.id;
                    }
                    SlimStat.consent.sendChange("slimstat_banner", parsedConsent, pageviewId);
                } catch (apiError) {}

                try {
                    requestConsentUpgrade({ consent: consent, consentNonce: nonce });
                } catch (sendError) {}
            } else if (consent === "denied") {
                SlimStat.consent.checkAllowed(params);
                pendingInteractions.length = 0;
                try {
                    localStorage.removeItem("slimstat_offline_queue");
                    sessionStorage.removeItem("slimstat_offline_replay");
                    sessionStorage.removeItem("slimstat_pending_session");
                } catch (storageError) {}
                document.dispatchEvent(new CustomEvent("slimstat_banner_consent", { detail: { consent: consent } }));
                // Send consent change to server via REST API
                try {
                    var parsedConsentDenied = SlimStat.consent.normalize(consent);
                    SlimStat.consent.sendChange("slimstat_banner", parsedConsentDenied, null);
                } catch (apiError) {}

                // Call revocation handler to delete tracking cookie
                try {
                    var ajaxUrl = params.ajaxurl_ajax || "/wp-admin/admin-ajax.php";
                    var revokeXhr = new XMLHttpRequest();
                    revokeXhr.open("POST", ajaxUrl, true);
                    revokeXhr.setRequestHeader("Content-Type", "application/x-www-form-urlencoded");
                    revokeXhr.send("action=slimstat_consent_revoked&nonce=" + encodeURIComponent(nonce));
                    revokeXhr.onload = function () {};
                    revokeXhr.onerror = function () {};
                } catch (revokeError) {
                    /* ignore */
                }
            }
        }

        if (document.readyState && document.readyState !== "loading") {
            attachBannerHandlers();
        }

        if (document.addEventListener) {
            document.addEventListener("DOMContentLoaded", attachBannerHandlers, false);
            window.addEventListener("load", attachBannerHandlers, false);
        } else if (document.attachEvent) {
            document.attachEvent("onreadystatechange", function () {
                if (document.readyState === "complete") {
                    attachBannerHandlers();
                }
            });
            window.attachEvent("onload", attachBannerHandlers);
        } else {
            if (document.readyState === "complete") {
                attachBannerHandlers();
            }
            window.onload = attachBannerHandlers;
        }
    }

    // Initialize consent helpers
    initSlimStatBanner();
    setupConsentUpgradeHandler();
})();
