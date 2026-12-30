function SlimStatReportBody(id) {
    return jQuery("#" + id + " .inside");
}

/** Encode selected filters before navigation so reload and history can restore them. */
function SlimStatFilterUrl(url, form) {
    const target = new URL(url, window.location.href);
    Array.from(target.searchParams.keys()).forEach(name => {
        if (name.startsWith('fs[')) target.searchParams.delete(name);
    });
    form.querySelectorAll('input[name]').forEach(input => {
        if (input.name.startsWith('fs[')) target.searchParams.set(input.name, input.value);
    });
    return target;
}

if (typeof SlimStatAdminParams == "undefined") {
    SlimStatAdminParams = {
        async_load: "no",
        refresh_interval: 0,
        datepicker_image: "",
    };
}

// Clear Cache Button Handler
jQuery(document).on("click", "#slimstat-clear-cache", function (e) {
    e.preventDefault();
    var $btn = jQuery(this);
    $btn.prop("disabled", true);
    $btn.after('<span class="loading" style="vertical-align: middle; position: relative; top: 3px;"> &nbsp; <i class="slimstat-font-spin4 animate-spin"></i> &nbsp; </span>');
    jQuery
        .ajax({
            method: "POST",
            url: ajaxurl,
            data: {
                action: "slimstat_clear_cache",
                security: typeof SlimStatAdminParams.clear_cache_nonce !== "undefined" ? SlimStatAdminParams.clear_cache_nonce : "",
            },
            dataType: "json",
        })
        .done(function (result) {
            alert(result.data || window.wpSlimstatI18n.__("Cache cleared!", "wp-slimstat"));
        })
        .fail(function (xhr) {
            alert(window.wpSlimstatI18n.__("Cache clear failed!", "wp-slimstat"));
        })
        .always(function () {
            $btn.prop("disabled", false);
            $btn.next(".loading").remove();
        });
});

/**
 * Check the viewer's saved segment against the server-provided personal-field list.
 * @param {Element} body Heatmaps report container.
 * @returns {boolean} Whether this selection must stay out of copied AI prompts.
 */
function SlimStatHeatmapPersonalFilter(body) {
    const who = body.querySelector('.ss-hmv [name="who"]');
    const button = body.querySelector('.slimstat-ai-prompt');
    if (!who || !button || !who.value.startsWith("fs:")) return false;
    const personal = (button.dataset.personalFilters || "").split(",");
    return who.value.slice(3).split("&&&").some((filter) => personal.includes(filter.trim().split(/\s+/)[0]));
}

jQuery(function () {
    const body = document.querySelector(".ss-hm");
    const who = body && body.querySelector('.ss-hmv [name="who"]');
    const button = body && body.querySelector('.slimstat-ai-prompt');
    if (!who || !button) return;
    body.querySelector('.ss-hmv-bar').append(button);
    const analysis = body.querySelector('.slimstat-ai-analyze');
    if (analysis) body.querySelector('.ss-hmv-bar').append(analysis);
    const update = () => { button.hidden = SlimStatHeatmapPersonalFilter(body); if (analysis) analysis.hidden = button.hidden; };
    who.addEventListener("change", update);
    window.addEventListener("popstate", update);
    update();
});

/**
 * Extract displayed aggregate data, including active chart series and report filters.
 * Locked previews, loading states and personal heatmap segments produce no rows.
 * @param {Element|null} body Report body, Ecommerce dashboard or Heatmaps container.
 * @returns {string[]} Clipboard rows formatted as "cell | cell" lines.
 */
function SlimStatReportRows(body) {
    const { __, sprintf } = window.wpSlimstatI18n;
    if (!body || body.querySelector(".slimstat-empty")) return [];
    const text = (node) => node.textContent.trim().replace(/\s+/g, " ");
    const visible = (node) => !node.closest("[hidden]") && getComputedStyle(node).visibility !== "hidden";
    const cells = (row) => Array.from(row.cells).filter((cell) => !cell.hidden).map(text).join(" | ");
    if (body.matches(".ss-hm")) {
        const viewer = body.querySelector(".ss-hmv");
        if (viewer) {
            const status = viewer.querySelector(".ss-hmv-state");
            // A blocked preview still has aggregate data; a failed data request does not.
            const failed = !status.hidden && status.querySelector("button") && !status.querySelector("a");
            if (SlimStatHeatmapPersonalFilter(body) || failed || viewer.querySelector('.ss-hmv-frame.is-loading, .ss-hmv-frame[aria-busy="true"]')) return [];
            const scope = viewer.querySelector(".ss-hmv-scope");
            if (!scope || !text(scope)) return [];
            const rows = [text(viewer.querySelector(".ss-hmv-title")), text(scope)];
            const device = viewer.querySelector('[data-device][aria-selected="true"]');
            /* translators: %s: selected device filter, such as Mobile, Desktop or All devices. */
            if (device) rows.push(sprintf(__("Device: %s", "wp-slimstat"), device.firstChild.textContent.trim()));
            if (viewer.querySelector('[name="range"]').value === "custom") {
                /* translators: 1: first day (YYYY-MM-DD), 2: last day (YYYY-MM-DD). */
                rows.push(sprintf(__("Period: %1$s – %2$s", "wp-slimstat"), viewer.querySelector('[name="from"]').value, viewer.querySelector('[name="to"]').value));
            }
            /* translators: %s: selected visitor segment or saved filter. */
            rows.push(sprintf(__("Visitors: %s", "wp-slimstat"), text(viewer.querySelector('[name="who"] option:checked'))));
            const show = viewer.querySelector('[name="show"]:checked');
            /* translators: %s: selected heatmap overlay (clicks or scroll depth). */
            rows.push(sprintf(__("View: %s", "wp-slimstat"), text(show.closest("label"))));
            if (show.value === "clicks") rows.push(text(viewer.querySelector('[name="type"] option:checked')));
            viewer.querySelectorAll(".ss-hmv-side section").forEach((section) => {
                rows.push(text(section.querySelector("h2")));
                rows.push(...Array.from(section.querySelectorAll("li"), (item) => item.innerText.trim().split(/\s*\n\s*/).join(" | ")));
            });
            return rows;
        }
        const table = body.querySelector(".ss-hm-table");
        if (table.hidden || table.getAttribute("aria-busy") === "true") return [];
        const rows = Array.from(table.tBodies[0].rows).filter((row) => row.querySelector(".ss-hm-page"));
        if (!rows.length) return [];
        return [table.tHead.rows[0], ...rows].map((row) => Array.from(row.cells).slice(0, -1).filter((cell) => !cell.hidden).map((cell) => cell.querySelector(".ss-hm-device-locked") ? __("Available with Pro", "wp-slimstat") : cell.innerText.trim().replace(/\s*\n\s*/g, " | ")).join(" | "));
    }
    if (body.matches("[data-ecommerce]")) {
        const performance = body.querySelector("[data-series]");
        if (!performance || body.getAttribute("aria-busy") === "true") return [];
        const rows = Array.from(body.querySelectorAll(".ss-ec-kpi:not([data-pro-locked])"), (kpi) => Array.from(kpi.children).filter(visible).map(text).join(" | "));
        rows.push(text(body.querySelector(".ss-ec-currency summary")), text(body.querySelector("[data-chart-description]")));
        // The exact-values table represents the active chart even while its disclosure is closed.
        rows.push(...Array.from(body.querySelectorAll(".ss-ec-exact tr"), cells));
        const comparison = body.querySelector(".ss-ec-comparison");
        if (comparison && !comparison.hidden) rows.push(text(comparison));
        body.querySelectorAll(".ss-ec-report").forEach((panel) => {
            if (!visible(panel)) return;
            rows.push(text(panel.querySelector(".ss-ec-report-question")));
            rows.push(...Array.from(panel.querySelectorAll(".ss-ec-rankings > li")).filter(visible).map((row) => row.innerText.trim().split(/\s*\n\s*/).join(" | ")));
            rows.push(...Array.from(panel.querySelectorAll(".ss-ec-footnote, .ss-ec-report-info p"), text));
        });
        rows.push(...Array.from(body.querySelectorAll(".ss-ec-quality summary, .ss-ec-quality-body p, .ss-ec-scope, .ss-ec-definitions dt, .ss-ec-definitions dd"), text));
        return rows;
    }
    const forms = body.querySelector(".ss-forms");
    if (forms) {
        if (forms.querySelector('[role="alert"], .ss-forms-empty')) return [];
        const rows = Array.from(forms.querySelectorAll(".ss-forms-funnel > div"), text);
        forms.querySelectorAll("table").forEach((table) => {
            if (table.closest(".ss-forms-pro") && !table.closest("[data-forms-premium]")) return;
            rows.push(...Array.from(table.rows, cells));
        });
        rows.push(...Array.from(forms.querySelectorAll(".ss-forms-definitions dt, .ss-forms-definitions dd"), text));
        return rows;
    }
    const chart = body.querySelector("[data-data]");
    if (chart) {
        // Series hidden from the legend stay out; the previous period comes in while it is shown.
        const live = window.Chart && window.Chart.getChart(body.querySelector("canvas"));
        const shown = live ? live.data.datasets.filter((ds, i) => !ds.skipLegend && live.isDatasetVisible(i)) : [];
        if (!shown.length) return [];
        const data = JSON.parse(chart.dataset.data || "{}");
        const total = (ds) => ((data.totals || []).find((row) => row.period === (ds.isPrevious ? "previous" : "current")) || {})[ds.key];
        // Previous-period values line up by position, so each row also names the day they are from.
        const prev = shown.some((ds) => ds.isPrevious) ? data.prev_labels || [] : null;
        const dates = (current, previous) => (prev ? [current, previous] : [current]);
        return [
            [...dates(__("Date", "wp-slimstat"), __("Previous date", "wp-slimstat")), ...shown.map((ds) => ds.label)],
            ...live.data.labels.map((label, i) => [...dates(String(label).replace(/'/g, ""), prev && prev[i]), ...shown.map((ds) => ds.data[i])]),
            [...dates(__("Total", "wp-slimstat"), ""), ...shown.map(total)],
        ].map((cells) => cells.join(" | "));
    }
    const rows = Array.from(body.querySelectorAll("p"), (p) => p.innerText.trim().split(/\s*\n\s*/).join(" | ")).filter(Boolean);
    return rows.length ? rows : body.innerText.split("\n").map((line) => line.trim()).filter(Boolean);
}

// ✨ Copy Prompt: the report's rows plus the site's name, tagline and address. It goes to the
// clipboard only; the user decides which AI tool, if any, receives it. Period and filters are
// read from the picker and filter list on screen, so the prompt describes the rows it carries.
jQuery(document).on("click", "button.slimstat-ai-prompt", async function (e) {
    e.preventDefault();
    const { __, sprintf } = window.wpSlimstatI18n;
    const button = this;
    const box = button.closest("[data-ecommerce], .ss-hm, .postbox");
    const body = box.matches(".postbox") ? SlimStatReportBody(box.id)[0] : box;
    const label = button.innerHTML;
    // Busy, not disabled: a disabled button drops keyboard focus, and the toast's Close returns it here.
    if (button.getAttribute("aria-disabled") === "true") return;
    const show = (text) => {
        button.setAttribute("aria-disabled", "true");
        button.textContent = text;
        setTimeout(() => { button.innerHTML = label; button.removeAttribute("aria-disabled"); }, 2500);
    };
    if (button.dataset.report === 'slim_p10_01') {
        const feedback = box.querySelector('.ss-ec-copy-feedback');
        if (feedback) { feedback.textContent = ''; feedback.hidden = true; }
        try {
            const selection = window.SlimStatAiContext(button);
            button.setAttribute("aria-disabled", "true");
            const data = await wp.apiFetch({ path: '/slimstat/v1/ai/prompt', method: 'POST', data: selection });
            if (JSON.stringify(window.SlimStatAiContext(button)) !== JSON.stringify(selection)) throw new Error(__('The report selection changed. Try copying again.', 'wp-slimstat'));
            const copied = await window.SlimStatCopyText(data.prompt);
            show(copied ? '✓ ' + __('Copied', 'wp-slimstat') : __('Copy failed', 'wp-slimstat'));
            document.dispatchEvent(new CustomEvent('slimstat:ai-copy', { detail: { copied, trigger: button } }));
        } catch (error) {
            show(__('Copy failed', 'wp-slimstat'));
            if (feedback) { feedback.textContent = error?.message || __('The report could not be prepared. Try again.', 'wp-slimstat'); feedback.hidden = false; }
        }
        return;
    }
    const rows = SlimStatReportRows(body);
    if (!rows.length) return show(__("No data to copy", "wp-slimstat"));

    // Visitor text cannot open or close a section of the prompt.
    const inert = (text) => text.replace(/</g, "&lt;").replace(/>/g, "&gt;");
    const range = box.querySelector(".ss-hmv") ? null : document.querySelector(".slimstat-date-range-input");
    const filters = Array.from(document.querySelectorAll(".slimstat-filter-list li"), (li) => inert(li.innerText.trim())).filter(Boolean);
    if (box.matches(".ss-hm") && !box.querySelector(".ss-hmv")) {
        const device = box.querySelector('[name="device"]');
        const search = box.querySelector('[name="q"]');
        /* translators: %s: selected device filter, such as Mobile, Desktop or All devices. */
        filters.push(sprintf(__("Device: %s", "wp-slimstat"), inert(device.selectedOptions[0].textContent)));
        /* translators: %s: text used to search page addresses. */
        if (search.value.trim()) filters.push(sprintf(__("Search: %s", "wp-slimstat"), inert(search.value.trim())));
    }
    const pagination = box.querySelector(".pagination, .ss-hm-pager:not([hidden]) span");
    const prompt = [
        SlimStatAdminParams.ai_instructions.intro,
        "",
        "<website_context>",
        /* translators: 1: site title, 2: site address. */
        sprintf(__("Site: %1$s (%2$s)", "wp-slimstat"), SlimStatAdminParams.site_name, SlimStatAdminParams.site_url),
        /* translators: %s: site tagline. */
        SlimStatAdminParams.site_description ? sprintf(__("Description: %s", "wp-slimstat"), SlimStatAdminParams.site_description) : null,
        "</website_context>",
        "",
        "<report>",
        /* translators: %s: report title. */
        sprintf(__("Report: %s", "wp-slimstat"), button.dataset.title),
        /* translators: %s: what the report shows. */
        button.dataset.about ? sprintf(__("About: %s", "wp-slimstat"), button.dataset.about) : null,
        /* translators: 1: first day (YYYY-MM-DD), 2: last day (YYYY-MM-DD). */
        range ? sprintf(__("Period: %1$s – %2$s", "wp-slimstat"), range.dataset.start, range.dataset.end) : null,
        /* translators: %s: the active filters, separated by semicolons, or "none". */
        sprintf(__("Filters: %s", "wp-slimstat"), filters.length ? filters.join("; ") : __("none", "wp-slimstat")),
        /* translators: %s: the pagination text, such as "1–20 of 45". */
        pagination ? sprintf(__("Rows shown: %s", "wp-slimstat"), pagination.innerText.trim()) : null,
        body.querySelector(".slimstat-pct") ? __("Percentages in brackets are SlimStat’s: each row’s share of the period total, not of this list.", "wp-slimstat") : null,
        "</report>",
        "",
        "<data>",
        ...rows.map(inert),
        "</data>",
        "",
        "<task>",
        ...SlimStatAdminParams.ai_instructions.tasks,
        "</task>",
        "",
        "<rules>",
        ...SlimStatAdminParams.ai_instructions.rules,
        "</rules>",
    ].filter((line) => line !== null).join("\n");

    const copied = await window.SlimStatCopyText(prompt);
    show(copied ? "✓ " + __("Copied", "wp-slimstat") : __("Copy failed", "wp-slimstat"));
    document.dispatchEvent(new CustomEvent('slimstat:ai-copy', { detail: { copied, trigger: button } }));
});

/**
 * Copy text with a selection fallback for plain HTTP or denied clipboard permissions.
 *
 * @param {string} text Plain text to copy.
 * @returns {Promise<boolean>} True only when a clipboard method succeeds.
 */
window.SlimStatCopyText = async function (text) {
    let copied = false;
    try {
        if (navigator.clipboard) {
            await navigator.clipboard.writeText(text);
            copied = true;
        }
    } catch (_) { /* Plain HTTP and denied clipboard permissions use a selection below. */ }
    if (!copied) {
        const area = document.createElement("textarea");
        area.value = text;
        area.setAttribute("readonly", "");
        area.style.cssText = "position:fixed;opacity:0";
        (document.querySelector('dialog[open]') || document.body).appendChild(area);
        area.select();
        try { copied = document.execCommand("copy"); } catch (_) { /* Reported below. */ }
        area.remove();
    }
    return copied;
};

// ----- TABLE OF CONTENTS -----------------------------------------------------------
//
// 1. Data Refresh
// 2. Filters
// 3. Access Log
// 4. Customizer
// 5. Miscellaneous
// 6. Init Third-party Libraries
// 7. Init SlimStat Pro Modal
// 8. Conditional Fields System
//
// -----------------------------------------------------------------------------------

/**
 * Conditional Fields System
 *
 * A dynamic system for showing/hiding form fields based on other field values.
 *
 * Usage:
 * Add data attributes to fields that should be conditionally shown/hidden:
 * - data-conditional-field="field_id" - The field ID that controls visibility
 * - data-conditional-value="value" - The value(s) that should show this field (comma-separated for multiple)
 * - data-conditional-type="equals|not_equals|checked|not_checked|in|not_in" - Comparison type
 *
 * Example:
 * <tr data-conditional-field="gdpr_enabled" data-conditional-type="checked">
 *   <td>This row shows when gdpr_enabled is checked</td>
 * </tr>
 *
 * <tr data-conditional-field="consent_integration" data-conditional-value="slimstat_banner,wp_consent_api" data-conditional-type="in">
 *   <td>This row shows when consent_integration is either 'slimstat_banner' or 'wp_consent_api'</td>
 * </tr>
 */
(function ($) {
    "use strict";

    var ConditionalFields = {
        /**
         * Get the current value of a field
         * @param {string} fieldId - The field ID
         * @returns {string|boolean} The current value
         */
        getFieldValue: function (fieldId) {
            var $field = $("#" + fieldId);

            if ($field.length === 0) {
                return null;
            }

            // Checkbox/toggle
            if ($field.is(":checkbox") || $field.hasClass("slimstat-checkbox-toggle")) {
                return $field.is(":checked");
            }

            // Select
            if ($field.is("select")) {
                return $field.val() || "";
            }

            // Radio buttons
            if ($field.is(":radio")) {
                return $('input[name="' + $field.attr("name") + '"]:checked').val() || "";
            }

            // Text/Number inputs
            return $field.val() || "";
        },

        /**
         * Check a single condition
         * @param {string} fieldId - The field ID
         * @param {string} conditionType - The condition type
         * @param {string} expectedValue - The expected value
         * @returns {boolean} True if condition is met
         */
        checkSingleCondition: function (fieldId, conditionType, expectedValue) {
            var currentValue = this.getFieldValue(fieldId);

            if (currentValue === null) {
                return false;
            }

            switch (conditionType) {
                case "checked":
                    return currentValue === true;

                case "not_checked":
                    return currentValue === false;

                case "equals":
                    return String(currentValue) === String(expectedValue);

                case "not_equals":
                    return String(currentValue) !== String(expectedValue);

                case "in":
                    if (!expectedValue) {
                        return false;
                    }
                    var values = String(expectedValue)
                        .split(",")
                        .map(function (v) {
                            return String(v).trim();
                        });
                    return values.indexOf(String(currentValue)) !== -1;

                case "not_in":
                    if (!expectedValue) {
                        return true;
                    }
                    var notInValues = String(expectedValue)
                        .split(",")
                        .map(function (v) {
                            return String(v).trim();
                        });
                    return notInValues.indexOf(String(currentValue)) === -1;

                case "empty":
                    return !currentValue || String(currentValue).trim() === "";

                case "not_empty":
                    return currentValue && String(currentValue).trim() !== "";

                default:
                    return false;
            }
        },

        /**
         * Check if a condition is met (supports multiple conditions with AND logic)
         * @param {jQuery} $element - The element with conditional attributes
         * @returns {boolean} True if condition is met
         */
        checkCondition: function ($element) {
            // Support multiple conditions (AND logic)
            var fields = $element.data("conditional-field");
            var types = $element.data("conditional-type") || "equals";
            var values = $element.data("conditional-value");

            // If multiple fields are specified (comma-separated), check all of them
            if (fields && fields.indexOf(",") !== -1) {
                var fieldArray = fields.split(",").map(function (f) {
                    return f.trim();
                });
                var typeArray = types.split(",").map(function (t) {
                    return t.trim();
                });
                var valueArray = values
                    ? values.split("|||").map(function (v) {
                          return v.trim();
                      })
                    : [];

                // Check all conditions (AND logic)
                for (var i = 0; i < fieldArray.length; i++) {
                    var fieldId = fieldArray[i];
                    var conditionType = typeArray[i] || "equals";
                    var expectedValue = valueArray[i] || "";

                    if (!this.checkSingleCondition(fieldId, conditionType, expectedValue)) {
                        return false;
                    }
                }
                return true;
            }

            // Single condition (backward compatibility)
            var fieldId = fields;
            var conditionType = types;
            var expectedValue = values;

            return this.checkSingleCondition(fieldId, conditionType, expectedValue);
        },

        /**
         * Update visibility of a conditional element
         * @param {jQuery} $element - The element to show/hide
         */
        updateVisibility: function ($element) {
            var conditionMet = this.checkCondition($element);
            var $row = $element.closest("tr");

            if (conditionMet) {
                $row.removeClass("hidden").show();
            } else {
                $row.hide();
            }
        },

        /**
         * Update all conditional fields based on a trigger field
         * @param {string} triggerFieldId - The field ID that triggered the update
         */
        updateAllConditionals: function (triggerFieldId) {
            var self = this;
            // Update fields that directly depend on this trigger
            $('[data-conditional-field="' + triggerFieldId + '"]').each(function () {
                self.updateVisibility($(this));
            });
            // Update fields that have multiple conditions (including this trigger)
            $('[data-conditional-field*="' + triggerFieldId + '"]').each(function () {
                var $element = $(this);
                var fields = $element.data("conditional-field");
                // Only update if this field is part of a multi-condition
                if (fields && fields.indexOf(",") !== -1 && fields.indexOf(triggerFieldId) !== -1) {
                    self.updateVisibility($element);
                }
            });
        },

        /**
         * Initialize all conditional fields
         */
        init: function () {
            var self = this;
            var processedFields = {}; // Track which fields already have listeners

            // Find all elements with conditional attributes
            $("[data-conditional-field]").each(function () {
                var $element = $(this);
                var fields = $element.data("conditional-field");

                // Update initial visibility
                self.updateVisibility($element);

                // Handle multi-condition (comma-separated fields)
                var fieldArray = [];
                if (fields && fields.indexOf(",") !== -1) {
                    fieldArray = fields.split(",").map(function (f) {
                        return f.trim();
                    });
                } else {
                    fieldArray = [fields];
                }

                // Set up event listeners for each trigger field
                fieldArray.forEach(function (fieldId) {
                    if (!fieldId || processedFields[fieldId]) {
                        return; // Skip if already processed
                    }
                    processedFields[fieldId] = true;

                    var $triggerField = $("#" + fieldId);
                    if ($triggerField.length > 0) {
                        // Remove existing listeners to avoid duplicates
                        $triggerField.off("change.conditionalFields");

                        // Add change listener
                        $triggerField.on("change.conditionalFields", function () {
                            self.updateAllConditionals(fieldId);
                        });
                    }
                });
            });
        },
    };

    // Initialize on document ready
    jQuery(function () {
        ConditionalFields.init();
    });

    // Expose to global scope for manual initialization if needed
    window.SlimStatConditionalFields = ConditionalFields;
})(jQuery);

jQuery(function () {
    // Report bodies scroll independently, including summaries without any links.
    jQuery('.postbox[id^="slim_"] > .inside').attr('tabindex', '0');

    // Show Tracking Request Method only when Tracking Mode = Client
    function toggleTrackingRequestMethod() {
        var clientMode = jQuery("#javascript_mode").prop("checked");
        var $row = jQuery("#tracking_request_method").closest("tr");
        if (clientMode) {
            $row.fadeIn(250);
        } else {
            $row.fadeOut(0);
        }
    }
    toggleTrackingRequestMethod();
    // A radio fires change only on the option being checked, so listen on both.
    jQuery(document).on("change", 'input[name="options[javascript_mode]"]', toggleTrackingRequestMethod);

    // Geolocation provider-based UI toggles
    function toggleGeoUi() {
        var provider = jQuery("#geolocation_provider").val();
        var $licenseRow = jQuery("#maxmind_license_key").closest("tr");
        var $dbActionsRow = jQuery("#slimstat-update-geoip-database").length ? jQuery("#slimstat-update-geoip-database").closest("tr") : jQuery();

        if (provider === "maxmind") {
            $licenseRow.css("display", "table-row");
            $dbActionsRow.css("display", "table-row");
        } else if (provider === "dbip") {
            $licenseRow.css("display", "none");
            $dbActionsRow.css("display", "table-row");
        } else if (provider === "cloudflare" || provider === "disable") {
            $licenseRow.css("display", "none");
            $dbActionsRow.css("display", "none");
        }
    }
    // Initialize and bind change
    toggleGeoUi();
    jQuery(document).on("change", "#geolocation_provider", toggleGeoUi);

    // ----- BEGIN: ACCESS LOG -------------------------------------------------------
    //
    SlimStatAdmin.access_log_count_down();

    // remove legacy enable_maxmind toggle handler (migrated to provider-based)

    // GeoIP Database Manually Update
    jQuery("#slimstat-update-geoip-database").on("click", function (e) {
        e.preventDefault();

        var $geoipUpdateButton = jQuery(this);

        if ($geoipUpdateButton.hasClass("disabled")) {
            return;
        }

        $geoipUpdateButton.after('<span class="loading" style="vertical-align: middle; position: relative; top: 3px;"> &nbsp; <i class="slimstat-font-spin4 animate-spin"></i> &nbsp; </span>');
        $geoipUpdateButton.addClass("disabled");

        jQuery
            .ajax({
                method: "POST",
                url: ajaxurl,
                data: {
                    action: "slimstat_update_geoip_database",
                    security: jQuery("#slimstat-geoip-nonce").val(),
                },
                dataType: "json",
            })
            .done(function (result) {
                alert(result.data);
            })
            .fail(function () {
                alert($geoipUpdateButton.attr("data-error-message"));
            })
            .always(function () {
                $geoipUpdateButton.next(".loading").remove();
                $geoipUpdateButton.removeClass("disabled");
            });
    });

    // Check GeoIP Database
    jQuery("#slimstat-check-geoip-database").on("click", function (e) {
        e.preventDefault();

        var $geoipCheckButton = jQuery(this);

        if ($geoipCheckButton.hasClass("disabled")) {
            return;
        }

        $geoipCheckButton.after('<span class="loading" style="vertical-align: middle; position: relative; top: 3px;"> &nbsp; <i class="slimstat-font-spin4 animate-spin"></i> &nbsp; </span>');
        $geoipCheckButton.addClass("disabled");

        jQuery
            .ajax({
                method: "POST",
                url: ajaxurl,
                data: {
                    action: "slimstat_check_geoip_database",
                    security: jQuery("#slimstat-geoip-nonce").val(),
                },
                dataType: "json",
            })
            .done(function (result) {
                alert(result.data);
            })
            .fail(function () {
                alert($geoipCheckButton.attr("data-error-message"));
            })
            .always(function () {
                $geoipCheckButton.next(".loading").remove();
                $geoipCheckButton.removeClass("disabled");
            });
    });

    // ----- BEGIN: DATA REFRESH -----------------------------------------------------
    //

    // Reload a report's data if it is (re)activated via the checkbox under Screen Options
    jQuery("input.hide-postbox-tog[id^=slim_p], #slim_forms_01-hide").on("click.postboxes", function () {
        if (jQuery(this).prop("checked") && jQuery("#" + jQuery(this).val()).length) {
            refresh = SlimStatAdmin.refresh_report(jQuery(this).val());
            refresh();
        }
    });

    // Reload a report's data if the corresponding refresh/pagination button is clicked
    jQuery(document).on("click", "[id^=slim_] .refresh", function (e) {
        e.preventDefault();

        var id = jQuery(this).parents(".postbox").attr("id");

        // Is this a pagination link? Pagination anchors carry fs[start_from]
        // in their href; the manual refresh icon does not. We use this to
        // distinguish "navigate to a new page" (scroll to top of new page)
        // from "refresh in place" (preserve the user's reading position).
        var isPagination = false;
        if (typeof jQuery(this).attr("href").split("?")[1] == "string") {
            clean_filters = SlimStatAdmin.get_query_string_filters(jQuery(this).attr("href").split("?")[1].substring(1));
            if (typeof clean_filters["fs[start_from]"] == "string") {
                isPagination = true;
                jQuery('<input>', { type: 'hidden', name: 'fs[start_from]', class: 'slimstat-post-filter slimstat-temp-filter', value: clean_filters['fs[start_from]'] }).appendTo('#slimstat-filters-form');
            }
        }

        // #156 / #258 — pass scrollToTop so refresh_report() can decide where
        // to set scrollTop AFTER the AJAX swap completes. The previous code
        // reset scrollTop=0 synchronously here, which (a) caused a visible
        // jump while the AJAX was still in flight and (b) defeated the
        // #258-B3 scroll preservation for manual refresh button clicks on
        // slim_p7_02 (the user wants their reading position preserved on
        // manual refresh, but reset to 0 on pagination "next page").
        var refresh = SlimStatAdmin.refresh_report(id, { scrollToTop: isPagination });
        refresh();

        // Remove any temporary filters set here above
        jQuery(".slimstat-temp-filter").remove();
    });

    // Asynchronous reports are loaded dynamically after the page loads
    if (SlimStatAdminParams.async_load == "on") {
        var pendingReports = [];
        var activeReports = 0;
        function loadReports() {
            while (activeReports < 3 && pendingReports.length) {
                var reportId = pendingReports.shift();
                // Pagination or a manual refresh may have loaded this queued report already.
                if (jQuery("#" + reportId).data("slimstat-refresh")) continue;
                var batchIds = [];
                var freeIds = SlimStatAdminParams.batch_report_ids || [];
                if (freeIds.indexOf(reportId) !== -1) {
                    batchIds.push(reportId);
                    pendingReports = pendingReports.filter(function (id) {
                        if (jQuery('#' + id).data('slimstat-refresh')) return false;
                        if (batchIds.length < 25 && freeIds.indexOf(id) !== -1) {
                            batchIds.push(id);
                            return false;
                        }
                        return true;
                    });
                }
                activeReports++;
                var loading = batchIds.length ? SlimStatAdmin.refresh_reports(batchIds) : SlimStatAdmin.refresh_report(reportId)();
                jQuery.when(loading).always(function () {
                    activeReports--;
                    loadReports();
                });
            }
        }
        var reportObserver = window.IntersectionObserver ? new window.IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    reportObserver.unobserve(entry.target);
                    pendingReports.push(entry.target.id);
                }
            });
            loadReports();
        }, { rootMargin: '200px' }) : null;
        // The live panel is left out: it refreshes itself.
        jQuery("div[id^=slim_p], #slim_forms_01").each(function () {
            // Customize uses report IDs for layout placeholders, without a report body.
            if (!SlimStatReportBody(this.id).length) return;
            // Skip Charts
            if (jQuery(this).find(".chart-placeholder, .refresh-timer").length == 0) {
                SlimStatReportBody(jQuery(this).attr("id")).html('<p class="loading"><i class="slimstat-font-spin4 animate-spin"></i></p>');
                if (reportObserver) {
                    reportObserver.observe(this);
                } else {
                    pendingReports.push(this.id);
                }
            }
        });
        loadReports();
    }

    //
    // ----- END: DATA REFRESH -------------------------------------------------------

    // ----- BEGIN: FILTERS ----------------------------------------------------------
    //

    // Custom Searchable Select Component
    // Translatable via the shared accessor (admin/assets/js/i18n.js, the
    // 'slimstat-i18n' dependency). Call sites pass the 'wp-slimstat' domain.
    const __ = window.wpSlimstatI18n.__;
    class SlimStatSearchableSelect {
        constructor(element, options = {}) {
            // Validate element exists
            if (!element) {
                throw new Error("SlimStatSearchableSelect: element is required");
            }

            this.element = element;
            this.options = {
                placeholder: __("Select value...", "wp-slimstat"),
                searchPlaceholder: __("Search...", "wp-slimstat"),
                noResultsText: __("No results found", "wp-slimstat"),
                noMatchesText: __("No matches. Select Apply to filter by this value.", "wp-slimstat"),
                loadingText: __("Loading...", "wp-slimstat"),
                allowClear: true,
                ...options,
            };

            this.selectedValue = "";
            this.selectedText = "";
            this.selectedOption = null;
            this.isOpen = false;
            this.filteredOptions = [];
            this.allOptions = [];
            // Latched on the first setOptions() call so a later server-side
            // search can clear back to the "like first open" list.
            this.initialOptions = null;

            this.init();
        }

        init() {
            const hadFocus = document.activeElement === this.element;
            const selection = hadFocus ? [this.element.selectionStart, this.element.selectionEnd] : null;
            this.createWrapper();
            this.setDisabled(this.isDisabled());
            this.bindEvents();
            // Seed the display + selected state from any value the host input
            // already carries (edit mode / template prefill). Without this a
            // freshly-built widget always shows the placeholder even though the
            // input holds a saved value, so the value appears to vanish. Custom
            // values that aren't in the (possibly not-yet-loaded) option list are
            // kept as typed text; setOptions() highlights them if a match arrives. (#4)
            this.seedFromInputValue();
            // Async options can arrive while the user is typing in the original input.
            if (hadFocus) {
                this.open();
                const searchInput = this.searchContainer.querySelector("input");
                searchInput.value = this.element.value;
                searchInput.setSelectionRange(...selection);
            }
        }

        seedFromInputValue() {
            const v = this.element ? this.element.value : "";
            if (v === "" || v == null) {
                return;
            }
            this.selectedValue = v;
            this.selectedText = v;
            // Leave selectedOption null until the options load — keeps a custom
            // value valid (syncTypedValue/getValue semantics) and lets setOptions()
            // promote it to a real option if one matches.
            this.selectedOption = null;
            this.updateDisplayFromValue(v);
        }

        createWrapper() {
            // Create wrapper structure
            this.wrapper = document.createElement("div");
            this.wrapper.className = "slimstat-searchable-select";

            this.selectWrapper = document.createElement("div");
            this.selectWrapper.className = "slimstat-select-wrapper";

            this.display = document.createElement("button");
            this.display.type = "button";
            this.display.setAttribute("aria-expanded", "false");
            this.display.className = "slimstat-select-display slimstat-placeholder";
            const fieldLabel = this.element.getAttribute("aria-label") || this.element.labels?.[0]?.textContent;
            if (fieldLabel) {
                const labelSpan = document.createElement("span");
                labelSpan.className = "screen-reader-text";
                labelSpan.textContent = fieldLabel.trim() + ": ";
                this.display.appendChild(labelSpan);
            }
            // Create elements safely to prevent XSS
            const textSpan = document.createElement("span");
            textSpan.className = "slimstat-select-text";
            textSpan.textContent = this.options.placeholder;

            const arrowSpan = document.createElement('span');
            arrowSpan.className = 'slimstat-select-arrow';
            arrowSpan.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 16 16"><polyline points="4 6 8 10 12 6"></polyline></svg>';

            this.display.appendChild(textSpan);
            this.display.appendChild(arrowSpan);

            this.dropdown = document.createElement("div");
            this.dropdown.className = "slimstat-select-dropdown";
            this.dropdown.style.display = "none";

            this.searchContainer = document.createElement("div");
            this.searchContainer.className = "slimstat-select-search";
            // Create search input safely to prevent XSS
            const searchInput = document.createElement("input");
            searchInput.type = "text";
            searchInput.placeholder = this.options.searchPlaceholder;
            searchInput.setAttribute("aria-label", this.options.searchPlaceholder);
            this.searchContainer.appendChild(searchInput);

            this.optionsContainer = document.createElement("div");
            this.optionsContainer.className = "slimstat-select-options";

            this.dropdown.appendChild(this.searchContainer);
            this.dropdown.appendChild(this.optionsContainer);

            this.selectWrapper.appendChild(this.display);
            this.selectWrapper.appendChild(this.dropdown);
            this.wrapper.appendChild(this.selectWrapper);

            // Ensure the original input has the name attribute before hiding
            if (!this.element.hasAttribute("name")) {
                this.element.setAttribute("name", "v");
            }

            // Insert wrapper before original element
            this.element.parentNode.insertBefore(this.wrapper, this.element);

            // Move the original element inside the wrapper to keep it in the form
            // but keep it hidden and maintain it as part of the form submission
            this.wrapper.appendChild(this.element);
            this.element.style.display = "none";
        }

        bindEvents() {
            // Display click to toggle dropdown
            this.display.addEventListener("click", (e) => {
                e.stopPropagation();
                this.toggle();
            });

            // Search input
            const searchInput = this.searchContainer.querySelector("input");
            searchInput.addEventListener("input", (e) => {
                const term = e.target.value;
                // When the user clears a server-search term back below the 2-char
                // threshold, put the pre-fetched list back so the dropdown returns
                // to the "like first open" state instead of staying narrowed.
                if (this.options.serverSearchAction && term.trim().length < 2) {
                    this.restoreInitialOptions();
                }
                // Always filter the currently-loaded options immediately, ranked, so
                // the dropdown narrows to relevant matches on every keystroke. The
                // server search (when it fires) then refines/extends this set; it must
                // not leave the FULL unfiltered list showing during the AJAX wait —
                // that hid the real "/pricing" matches behind unrelated values. (#21)
                this.filterOptions(term);
                this.syncTypedValue(term);
                this.scheduleServerSearch(term);
            });

            searchInput.addEventListener("blur", () => {
                this.dispatchChange();
            });

            searchInput.addEventListener("keydown", (e) => {
                if (e.key === "Escape") {
                    this.close();
                } else if (e.key === "Enter") {
                    // Commit without submitting the form; restoring focus also
                    // dispatches change through the search input's blur handler.
                    e.preventDefault();
                    this.close();
                }
            });

            // Click outside to close. Store the bound handler so destroy() can
            // remove it — otherwise each dimension change leaks an instance whose
            // closure pins the wrapper + option list (see destroy()).
            this._onDocumentClick = (e) => {
                if (!this.wrapper.contains(e.target)) {
                    this.close();
                }
            };
            document.addEventListener("click", this._onDocumentClick);

            // Prevent dropdown from closing when clicking inside
            this.dropdown.addEventListener("click", (e) => {
                e.stopPropagation();
            });
        }

        setOptions(options) {
            // Normalize options to always be objects with value, label, and icon
            this.allOptions = options.map((opt) => {
                if (typeof opt === "string") {
                    return { value: opt, label: opt, icon: null };
                }
                return {
                    value: opt.value || opt,
                    label: opt.label || opt.value || opt,
                    icon: opt.icon || null,
                };
            });
            // Latch on the first call — the dimension-change handler passes the
            // pre-fetched 500-item list, and later server-search replacements
            // must not overwrite it so the user can clear back to this state.
            if (this.initialOptions === null) {
                this.initialOptions = this.allOptions.slice();
            }
            // Reconcile a pre-seeded/typed value with the freshly-loaded options:
            // highlight a matching option, but never clear a custom value that
            // isn't in the list (it stays selectable + saveable). This makes the
            // async option load non-destructive to the displayed value. (#4)
            if (this.element && this.element.value !== "" && this.element.value != null) {
                const match = this.allOptions.find((o) => o.value === this.element.value);
                if (match) {
                    this.selectedOption = match;
                    this.selectedValue = match.value;
                    this.selectedText = match.label;
                } else if (!this.selectedValue) {
                    this.selectedValue = this.element.value;
                    this.selectedText = this.element.value;
                }
            }
            this.filteredOptions = [...this.allOptions];
            this.renderOptions();
        }

        setLoading(loading = true) {
            if (loading) {
                // Create loading element safely to prevent XSS
                this.optionsContainer.innerHTML = "";
                const loadingDiv = document.createElement("div");
                loadingDiv.className = "slimstat-select-loading";
                loadingDiv.textContent = this.options.loadingText;
                this.optionsContainer.appendChild(loadingDiv);
            }
        }

        filterOptions(searchTerm) {
            const term = searchTerm.toLowerCase().trim();

            if (!term) {
                this.filteredOptions = [...this.allOptions];
            } else {
                // Keep substring matches, but rank them so exact and prefix matches
                // surface first — searching "/pricing" must show /pricing, /pricing/,
                // /pricing?utm… ahead of incidental contains-matches, never below
                // unrelated values. Tiers: 0 exact, 1 prefix, 2 contains. (#21)
                this.filteredOptions = this.allOptions
                    .filter((option) => option.label.toLowerCase().includes(term) || option.value.toLowerCase().includes(term))
                    .map((option, index) => ({ option, index, rank: this.matchRank(option, term) }))
                    .sort((a, b) => (a.rank - b.rank) || (a.index - b.index)) // stable within a tier
                    .map((entry) => entry.option);
            }

            this.renderOptions();
        }

        // Relevance tier for a term match: 0 exact, 1 prefix, 2 contains. Lower
        // sorts first. Compares both the option's value and its display label. (#21)
        matchRank(option, term) {
            const value = (option.value || "").toLowerCase();
            const label = (option.label || "").toLowerCase();
            if (value === term || label === term) return 0;
            if (value.startsWith(term) || label.startsWith(term)) return 1;
            return 2;
        }

        renderOptions() {
            this.optionsContainer.innerHTML = "";

            if (this.filteredOptions.length === 0) {
                // Create no results element safely to prevent XSS
                const noResultsDiv = document.createElement("div");
                noResultsDiv.className = "slimstat-select-no-results";
                noResultsDiv.setAttribute("data-testid", "slimstat-no-results");
                const searchInputEl = this.searchContainer.querySelector("input");
                const userHasTyped = searchInputEl && searchInputEl.value.trim().length > 0;
                const hasData = this.allOptions.length > 0;
                // On server-search dropdowns the user can apply a value that isn't in
                // the list, so keep inviting "click Apply" whenever they've typed — even
                // after a server search returns no matches and empties allOptions
                // (otherwise the hint silently reverts to the generic no-results text). See #298.
                const acceptsTypedValue = !!this.options.serverSearchAction;
                noResultsDiv.textContent = (userHasTyped && (hasData || acceptsTypedValue))
                    ? this.options.noMatchesText
                    : this.options.noResultsText;
                this.optionsContainer.appendChild(noResultsDiv);
                return;
            }

            this.filteredOptions.forEach((option) => {
                const optionElement = document.createElement("button");
                optionElement.type = "button";
                optionElement.className = "slimstat-select-option";
                if (option.value === this.selectedValue) {
                    optionElement.classList.add("slimstat-selected");
                }

                // Add icon if available
                if (option.icon) {
                    const iconElement = document.createElement("img");
                    iconElement.className = "slimstat-option-icon";
                    iconElement.src = option.icon;
                    iconElement.alt = "";
                    iconElement.width = 20;
                    iconElement.height = 20;
                    optionElement.appendChild(iconElement);
                }

                // Add label text
                const labelElement = document.createElement("span");
                labelElement.className = "slimstat-option-label";
                labelElement.textContent = option.label;
                optionElement.appendChild(labelElement);

                optionElement.addEventListener("click", () => {
                    this.selectOption(option);
                });
                this.optionsContainer.appendChild(optionElement);
            });
        }

        selectOption(option) {
            if (this.isDisabled()) return;
            this.selectedValue = option.value;
            this.selectedText = option.label;
            this.selectedOption = option;

            // Update display
            const textElement = this.display.querySelector(".slimstat-select-text");
            textElement.innerHTML = ""; // Clear existing content

            // Add icon if available
            if (option.icon) {
                const iconElement = document.createElement("img");
                iconElement.className = "slimstat-option-icon";
                iconElement.src = option.icon;
                iconElement.alt = "";
                iconElement.width = 16;
                iconElement.height = 16;
                iconElement.style.marginRight = "6px";
                textElement.appendChild(iconElement);
            }

            // Add label text
            const labelSpan = document.createElement("span");
            labelSpan.textContent = option.label;
            textElement.appendChild(labelSpan);

            this.display.classList.remove("slimstat-placeholder");

            // Update hidden input with the value
            this.element.value = option.value;

            // Ensure the name attribute is set
            if (!this.element.hasAttribute("name")) {
                this.element.setAttribute("name", "v");
            }

            // Trigger change event on original element
            const changeEvent = new Event("change", { bubbles: true });
            this.element.dispatchEvent(changeEvent);

            this.close();
        }

        clear() {
            this.selectedValue = "";
            this.selectedText = "";
            this.selectedOption = null;

            // Reset display
            const textElement = this.display.querySelector(".slimstat-select-text");
            textElement.innerHTML = ""; // Clear any icons
            textElement.textContent = this.options.placeholder;
            this.display.classList.add("slimstat-placeholder");

            // Clear hidden input
            this.element.value = "";

            // Trigger change event
            const changeEvent = new Event("change", { bubbles: true });
            this.element.dispatchEvent(changeEvent);
        }

        isDisabled() {
            // is_empty / is_not_empty operators mark the value field inert.
            return this.element.disabled || this.element.readOnly || this.selectWrapper.style.pointerEvents === "none";
        }

        setDisabled(disabled) {
            if (disabled) this.close();
            this.display.disabled = disabled;
            this.selectWrapper.style.pointerEvents = disabled ? "none" : "auto";
            this.selectWrapper.style.opacity = disabled ? "0.5" : "1";
        }

        syncTypedValue(value) {
            if (this.isDisabled()) return;
            // Typing over a prior selection invalidates it. Clear the full selected
            // state so close() reflects the typed value (not the stale label),
            // getValue() returns the typed value, and the dropdown stops highlighting
            // the old option.
            if (this.selectedOption && this.selectedOption.value !== value) {
                this.selectedValue = "";
                this.selectedText = "";
                this.selectedOption = null;
            }
            this.element.value = value;
        }

        dispatchChange() {
            const changeEvent = new Event("change", { bubbles: true });
            this.element.dispatchEvent(changeEvent);
        }

        updateDisplayFromValue(value) {
            const textElement = this.display.querySelector(".slimstat-select-text");
            textElement.innerHTML = "";
            const labelSpan = document.createElement("span");
            labelSpan.textContent = value;
            textElement.appendChild(labelSpan);
            this.display.classList.remove("slimstat-placeholder");
        }

        willServerSearch(searchTerm) {
            if (!this.options.serverSearchAction || !this.options.serverSearchDimension) return false;
            if (this.isDisabled()) return false;
            return (searchTerm || "").trim().length >= 2;
        }

        restoreInitialOptions() {
            if (!this.initialOptions) return;
            if (this.allOptions === this.initialOptions) return;
            this.allOptions = this.initialOptions.slice();
        }

        scheduleServerSearch(searchTerm) {
            if (!this.options.serverSearchAction || !this.options.serverSearchDimension) return;
            if (this.isDisabled()) return;

            const term = (searchTerm || "").trim();

            if (this._searchDebounce) {
                clearTimeout(this._searchDebounce);
                this._searchDebounce = null;
            }

            if (this._searchAbort) {
                try { this._searchAbort.abort(); } catch (e) { /* no-op */ }
                this._searchAbort = null;
            }

            // Under 2 chars: fall back to legacy full DISTINCT from the initial fetch.
            if (term.length < 2) return;

            this._searchDebounce = setTimeout(() => {
                this.runServerSearch(term);
            }, 250);
        }

        runServerSearch(term) {
            const hasAbort = typeof AbortController !== "undefined";
            this._searchAbort = hasAbort ? new AbortController() : null;
            const signal = this._searchAbort ? this._searchAbort.signal : null;
            const timeRange = this.options.serverSearchTimeRange || { type: "last_28_days", from: "", to: "" };

            jQuery.ajax({
                method: "POST",
                url: (typeof ajaxurl !== "undefined") ? ajaxurl : "",
                data: {
                    action: this.options.serverSearchAction,
                    dimension: this.options.serverSearchDimension,
                    security: this.options.serverSearchNonce || "",
                    time_range_type: timeRange.type,
                    time_range_from: timeRange.from,
                    time_range_to: timeRange.to,
                    search: term
                },
                dataType: "json",
                timeout: 15000,
                xhr: function () {
                    const xhr = jQuery.ajaxSettings.xhr();
                    if (signal) {
                        signal.addEventListener("abort", () => {
                            try { xhr.abort(); } catch (e) { /* no-op */ }
                        });
                    }
                    return xhr;
                }
            })
                .done((response) => {
                    // Discard stale responses if the user has kept typing.
                    const searchInputEl = this.searchContainer.querySelector("input");
                    const currentTerm = searchInputEl ? searchInputEl.value.trim() : "";
                    if (currentTerm !== term) {
                        return;
                    }
                    if (response && response.success && Array.isArray(response.data)) {
                        this.setOptions(response.data);
                    }
                })
                .fail(() => {
                    // On network failure fall back silently to existing client list.
                });
        }

        getValue() {
            return this.selectedValue;
        }

        setValue(value) {
            const option = this.allOptions.find((opt) => opt.value === value);
            if (option) {
                this.selectOption(option);
            }
        }

        toggle() {
            if (this.isOpen) {
                this.close();
            } else {
                this.open();
            }
        }

        open() {
            if (this.isOpen || this.isDisabled()) return;

            this.isOpen = true;
            this.display.setAttribute("aria-expanded", "true");
            this.selectWrapper.classList.add("slimstat-select-open");
            this.dropdown.style.display = "block";

            // Focus search input
            const searchInput = this.searchContainer.querySelector("input");
            searchInput.focus();
            searchInput.select();

            // Reset filter
            this.filterOptions("");
        }

        close() {
            if (!this.isOpen) return;

            this.isOpen = false;
            this.display.setAttribute("aria-expanded", "false");
            // Return keyboard focus before hiding its current control. Outside
            // clicks keep focus on the control the user moved to.
            if (this.dropdown.contains(document.activeElement)) {
                this.display.focus();
            }
            this.selectWrapper.classList.remove("slimstat-select-open");
            this.dropdown.style.display = "none";

            // Clear search
            const searchInput = this.searchContainer.querySelector("input");
            searchInput.value = "";

            // If the user typed a value but didn't click an option, reflect it
            // in the closed display so they see their input committed.
            if (!this.selectedOption && this.element.value) {
                this.updateDisplayFromValue(this.element.value);
            }
        }

        destroy() {
            if (this._searchDebounce) {
                clearTimeout(this._searchDebounce);
                this._searchDebounce = null;
            }
            if (this._searchAbort) {
                try { this._searchAbort.abort(); } catch (e) { /* no-op */ }
                this._searchAbort = null;
            }

            if (this.isOpen) {
                this.close();
            }

            // Remove the document-level click listener so the instance (and the
            // wrapper/option list its closure references) can be garbage-collected.
            if (this._onDocumentClick) {
                document.removeEventListener("click", this._onDocumentClick);
                this._onDocumentClick = null;
            }

            // Safely remove wrapper and restore original element
            if (this.wrapper && this.element) {
                if (this.wrapper.parentNode) {
                    this.wrapper.parentNode.insertBefore(this.element, this.wrapper);
                }

                this.element.style.display = "";
                // Load-bearing: blanking the value lets the filter page reset the
                // field when the dimension changes (it destroys + rebuilds the
                // widget). Callers that must KEEP the value across a rebuild
                // (e.g. the goals/funnels modals on edit) capture it before
                // destroy() and restore it before the next mount. Don't make this
                // conditional here without auditing those callers. (#4)
                this.element.value = "";

                if (this.wrapper.parentNode) {
                    this.wrapper.parentNode.removeChild(this.wrapper);
                }
            }

            // Drop references so GC can reclaim the option list + DOM subtree
            // even if an external holder retains the instance.
            this.allOptions = null;
            this.filteredOptions = null;
            this.selectedOption = null;
            this.initialOptions = null;
        }
    }

    // Expose for use by other scripts (e.g., goals-funnels.js)
    window.SlimStatSearchableSelect = SlimStatSearchableSelect;

    // Initialize searchable select instance
    let searchableSelectInstance = null;

    /**
     * Helper function to get current time range for AJAX requests
     * Returns object with type, from, and to parameters
     */
    function getTimeRangeForAjax() {
        var urlParams = new URLSearchParams(window.location.search);
        var timeRange = {
            type: 'last_28_days', // default
            from: '',
            to: ''
        };
        // The picker shows the window the reports queried; tab links carry it as fs[...], never as type.
        var picker = document.querySelector('.slimstat-date-range-input[data-start][data-end]');

        if (picker) {
            timeRange.type = 'custom';
            timeRange.from = picker.getAttribute('data-start');
            timeRange.to = picker.getAttribute('data-end');
        }
        // Then, check URL parameters
        else if (urlParams.has('type')) {
            var typeParam = urlParams.get('type');
            if (typeParam === 'custom' && urlParams.has('from') && urlParams.has('to')) {
                timeRange.type = 'custom';
                timeRange.from = urlParams.get('from');
                timeRange.to = urlParams.get('to');
            } else if (typeParam !== 'custom') {
                timeRange.type = typeParam;
            }
        }
        // If no URL params, check sessionStorage
        else {
            var savedRange = sessionStorage.getItem('slimstat_date_range');
            if (savedRange) {
                try {
                    var parsed = JSON.parse(savedRange);
                    if (parsed.preset) {
                        timeRange.type = parsed.preset;
                    }
                    // For custom ranges from sessionStorage
                    if (parsed.preset === 'custom' && parsed.startDate && parsed.endDate) {
                        timeRange.from = moment(parsed.startDate).format('YYYY-MM-DD');
                        timeRange.to = moment(parsed.endDate).format('YYYY-MM-DD');
                    }
                } catch (e) {
                    // If parsing fails, use default
                    console.warn('SlimStat: Could not parse saved date range for filter options', e);
                }
            }
        }

        return timeRange;
    }

    // Expose for use by other scripts (e.g., goals-funnels.js)
    window.SlimStatGetTimeRangeForAjax = getTimeRangeForAjax;

    /**
     * Collect the active global report filters (the hidden fs[...] inputs) for an
     * AJAX request, mirroring how refresh_report() harvests them, so a sub-report
     * loaded out-of-band (e.g. a lazily-loaded funnel tab) honors the same filters
     * as the rest of the page. The DATE/window filters are stripped — callers that
     * need the date pass it separately (the time_range and gf_utime params); funnels
     * pin the window verbatim, so re-sending the date here would only risk a mismatch.
     * Returns a plain object { "fs[browser]": "equals firefox", ... }.
     */
    function getFiltersForAjax() {
        // Date + pagination/meta keys are sent via dedicated params, not as column
        // filters. Source the skip-list from the server's canonical
        // NON_COLUMN_FILTER_KEYS (localized) so it never drifts from parse_filters().
        var nonColumn = SlimStatAdminParams.non_column_filter_keys || [
            "strtotime", "minute", "hour", "day", "month", "year",
            "interval", "interval_hours", "interval_minutes", "limit_results", "start_from"
        ];
        var skip = {};
        for (var k = 0; k < nonColumn.length; k++) {
            skip["fs[" + nonColumn[k] + "]"] = 1;
        }
        var out = {};
        var inputs = jQuery("#slimstat-filters-form .slimstat-post-filter").toArray();
        for (var i in inputs) {
            var name = inputs[i]["name"];
            if (!name || skip[name]) continue;
            out[name] = inputs[i]["value"];
        }
        return out;
    }

    // Expose for use by other scripts (e.g., goals-funnels.js)
    window.SlimStatGetFiltersForAjax = getFiltersForAjax;

    let pendingFilterOptions;
    // Handle dimension change to load filter options dynamically
    jQuery("#slimstat-filter-name").on("change", function () {
        var dimension = jQuery(this).val();
        // An older traffic request must never replace a newer dimension's choices.
        if (pendingFilterOptions) pendingFilterOptions.abort();

        // Destroy existing searchable select FIRST before doing anything
        if (searchableSelectInstance) {
            searchableSelectInstance.destroy();
            searchableSelectInstance = null;
        }

        // Get fresh reference to the input element after destroy
        var $textInput = jQuery("#slimstat-filter-value");

        if (!dimension) {
            return;
        }

        const store = this.selectedOptions[0]?.hasAttribute('data-store-filter');
        const operator = document.getElementById('slimstat-filter-operator');
        if (operator && (store || operator.hasAttribute('data-store-filter'))) {
            operator.toggleAttribute('data-store-filter', store);
            for (const option of operator.options) {
                option.disabled = store && option.value !== 'equals' && !(option.value === 'is_empty' && dimension !== 'addon_ecommerce_currency');
            }
            if (store) operator.value = 'equals';
            jQuery(operator).trigger('change');
        }
        if (store) {
            const select = searchableSelectInstance = new SlimStatSearchableSelect($textInput[0]);
            select.setOptions(window.SlimStatEcommerce.filterOptions(dimension, options => { if (select === searchableSelectInstance) select.setOptions(options); }));
            return;
        }

        // Show loading state
        $textInput.attr("placeholder", __("Loading options...", "wp-slimstat")).attr("name", "v");

        // Get the current time range from URL parameters or sessionStorage
        var timeRangeData = getTimeRangeForAjax();

        // Fetch options via AJAX
        pendingFilterOptions = jQuery.ajax({
            method: "POST",
            url: ajaxurl,
            data: {
                action: "slimstat_get_filter_options",
                dimension: dimension,
                security: jQuery("#meta-box-order-nonce").val(),
                time_range_type: timeRangeData.type,
                time_range_from: timeRangeData.from,
                time_range_to: timeRangeData.to,
            },
            dataType: "json",
            timeout: 30000, // 30 second timeout to prevent hanging requests
        })
            .done(function (response) {
                if (response.success) {
                    // Verify the element still exists
                    if (!$textInput.length || !$textInput[0]) {
                        return;
                    }

                    try {
                        // Determine the appropriate "no results" message
                        var noResultsText = __('No matching options found', 'wp-slimstat');

                        // Check if we have no data due to time range filter
                        if (response.data && response.data.length === 0) {
                            noResultsText = __('No data in this time range', 'wp-slimstat');
                        }

                        // Initialize searchable select (even if no options)
                        searchableSelectInstance = new SlimStatSearchableSelect($textInput[0], {
                            placeholder: __('Select value...', 'wp-slimstat'),
                            searchPlaceholder: __('Search options...', 'wp-slimstat'),
                            noResultsText: noResultsText,
                            noMatchesText: __('No matches. Select Apply to filter by this value.', 'wp-slimstat'),
                            loadingText: __('Loading options...', 'wp-slimstat'),
                            serverSearchAction: 'slimstat_get_filter_options',
                            serverSearchDimension: dimension,
                            serverSearchNonce: jQuery("#meta-box-order-nonce").val(),
                            serverSearchTimeRange: timeRangeData
                        });

                        // Set the options from the AJAX response (empty array if no data)
                        searchableSelectInstance.setOptions(response.data || []);

                        $textInput.attr("name", "v");
                    } catch (error) {
                        // Fall back to regular text input if searchable select fails
                        console.error('SlimStat: Failed to initialize searchable select', error);
                        $textInput.attr("placeholder", __('Enter value...', 'wp-slimstat')).attr("name", "v");
                    }
                } else {
                    // On error response, fall back to text input
                    $textInput.attr("placeholder", __('Enter value...', 'wp-slimstat')).attr("name", "v");
                }
            })
            .fail(function (jqXHR, textStatus, errorThrown) {
                // On error, fall back to text input
                $textInput.attr("placeholder", __("Enter value...", "wp-slimstat")).attr("name", "v");
            });
    });

    // Make input field read-only if certain operators are selected
    jQuery("#slimstat-filter-operator").on("change", function () {
        var operator = this.value;
        var $textInput = jQuery("#slimstat-filter-value");

        var valueless = SlimStatAdminParams.valueless_operators || ["is_empty", "is_not_empty"];
        if (valueless.indexOf(operator) !== -1) {
            // Clear any stale typed value so it cannot leak into the filter URL — the
            // SQL builder ignores the value for these operators anyway. See #305.
            $textInput.attr("readonly", "readonly").val("");

            // Disable searchable select if it exists
            if (searchableSelectInstance) {
                searchableSelectInstance.setDisabled(true);
            }
        } else {
            $textInput.removeAttr("readonly");

            // Enable searchable select if it exists
            if (searchableSelectInstance) {
                searchableSelectInstance.setDisabled(false);
            }
        }
    });

    // Toggle the Date Filters dropdown menu
    jQuery("#slimstat-date-filters > a").on("click", function (e) {
        e.preventDefault();
        jQuery("#slimstat-date-filters > .dropdown").slideToggle(250);
        jQuery("#datepicker-backdrop").fadeToggle(250);
    });

    // Toggle the Date Filters dropdown menu
    jQuery("#datepicker-backdrop").on("click", function (e) {
        jQuery("#slimstat-date-filters > .dropdown").slideToggle(250);
        jQuery("#datepicker-backdrop").fadeToggle(250);
    });

    // Initialize the datepicker library and button (built-in)
    if (typeof jQuery(".slimstat-filter-date").datepicker == "function") {
        jQuery(".slimstat-filter-date").datepicker({
            buttonImage: SlimStatAdminParams.datepicker_image,
            buttonImageOnly: true,
            changeMonth: true,
            changeYear: true,
            dateFormat: "yy-m-d",
            maxDate: new Date(),
            showOn: "both",
            buttonText: "< >",
            prevText: "<",
            nextText: ">",

            onClose: function (dateText, inst) {
                if (dateText.length) {
                    jQuery("#slimstat-filter-hour").val(0);
                    jQuery("#slimstat-filter-day").val(dateText.split("-")[2]);
                    jQuery("#slimstat-filter-month").val(dateText.split("-")[1]);
                    jQuery("#slimstat-filter-year").val(dateText.split("-")[0]);
                    jQuery("#slimstat-filter-interval").val(-1);
                }
            },
        });
    }

    // Save filters
    jQuery(document).on("click", "#slimstat-save-filter", function (e) {
        e.preventDefault();

        data = {
            action: "slimstat_manage_filters",
            security: jQuery("#meta-box-order-nonce").val(),
            type: "save",
            filter_array: jQuery(this).attr("data-filter-array"),
        };

        var element = jQuery(this);
        jQuery.post(ajaxurl, data, function (response) {
            element.text(response).delay(1500).hide(0);
        });
    });

    // Load saved filters: open a dialog with a list of filters
    jQuery(document).on("click", "#slimstat-load-saved-filters", function (e) {
        e.preventDefault();
        var inner_html = "";

        data = {
            action: "slimstat_manage_filters",
            security: jQuery("#meta-box-order-nonce").val(),
            type: "load",
            page: SlimStatAdmin.get_current_tab(),
        };

        var dialog_title = jQuery(this).attr("title"); // passed as an attribute so that it can be localized
        jQuery.post(ajaxurl, data, function (response) {
            jQuery("#slimstat-modal-dialog")
                .dialog({
                    dialogClass: "slimstat",
                    title: dialog_title,
                })
                .html(response)
                .dialog("open");
        });
    });

    // Both actions depend on the handlers above, even when the report renders first.
    jQuery("#slimstat-save-filter, #slimstat-load-saved-filters").prop("disabled", false);

    // Delete saved filters
    jQuery(document).on("click", ".slimstat-delete-filter", function (e) {
        e.preventDefault();

        data = {
            action: "slimstat_manage_filters",
            security: jQuery("#meta-box-order-nonce").val(),
            page: SlimStatAdmin.get_current_tab(),
            type: "delete",
            filter_id: jQuery(this).attr("data-filter-id"),
        };

        jQuery.post(ajaxurl, data, function (response) {
            jQuery("#slim_filters_overlay").parent().html(response);
        });
    });

    // Keep POST-selected filters when the browser restores a report with a GET request.
    if (jQuery("#slimstat-filters-form").length) {
        var currentUrl = SlimStatFilterUrl(window.location.href, document.getElementById('slimstat-filters-form'));
        window.history.replaceState(window.history.state, '', currentUrl);
    }

    // Since we handle all "filter links" as POST requests (see code here above), we need to add dummy form tag to the dashboard,
    // for when our reports are displayed on that page
    // Pages without the filter bar (AI Analysis, Email Report, Settings) pass the shared dates and filters they arrived with on to the next report.
    if (!jQuery("#slimstat-filters-form").length) {
        jQuery('<form id="slimstat-filters-form" method="post"/>').appendTo("body");
        SlimStatAdmin.add_url_filters_to_form(window.location.href);
    }

    jQuery('#slimstat-filters-form').on('submit', function () {
        const target = SlimStatFilterUrl(this.action, this);
        if (target.searchParams.get('page') === 'slimview7') {
            const current = new URLSearchParams(location.search);
            for (const key of ['ec_compare', 'ec_view']) {
                if (current.has(key)) target.searchParams.set(key, current.get(key));
                else target.searchParams.delete(key);
            }
        }
        this.action = target.href;
    });

    jQuery(document).on("click", ".slimstat-filter-link, #toplevel_page_slimview1 a, #wp-admin-bar-slimstat-header li a:not([target='_blank'])", function (e) {
        // Another handler claimed this click (the country-to-city drilldown opens a dialog).
        if (e.isDefaultPrevented()) {
            return true;
        }

        url = jQuery(this).attr("href");

        // If this link doesn't have a valid HREF attribute, bail
        if (typeof url != "string") {
            return true;
        }

        e.preventDefault();

        jQuery("form#slimstat-filters-form").attr("action", url.split("?")[0] + "?page=" + SlimStatAdmin.get_current_tab(url.split("?")[1]));

        SlimStatAdmin.add_url_filters_to_form(url, typeof jQuery(this).attr("data-reset-filters") != "undefined", jQuery(this).hasClass("slimstat-filter-temp"));

        if (SlimStatAdmin.get_current_tab(url.split("?")[1]) !== "slimforms") {
            jQuery('#slimstat-filters-form [name="fs[addon_form]"]').remove();
        }
        jQuery("#slimstat-filters-form").trigger("submit");

        // Remove any temporary filters set here above
        jQuery(".slimstat-temp-filter").remove();

        return false;
    });

    //
    // ----- END: FILTERS ------------------------------------------------------------

    // ----- BEGIN: ACCESS LOG -----------------------------------------------------
    //

    // Delete a pageview when the corresponding button is clicked.
    // Since this content can be reloaded dynamically, we use the .on call with the classname
    jQuery(document).on("click", ".slimstat-delete-entry", function (e) {
        e.preventDefault();

        data = {
            action: "slimstat_delete_pageview",
            security: jQuery("#meta-box-order-nonce").val(),
            pageview_id: jQuery(this).attr("data-pageview-id"),
        };

        var parent = jQuery(this).parents("p");
        jQuery.post(ajaxurl, data, function (response) {
            parent.fadeOut(500);
        });
    });

    // // Modal Window / Whois
    jQuery(document).on("click", ".whois", function (e) {
        e.preventDefault();

        // If admin is using HTTPS and IP lookup service is not, open a new window/tab, instead of an overlay dialog
        if (document.location.href.substr(0, document.location.href.indexOf("://")).toLowerCase() == "https" && jQuery(this).attr("href").substr(0, jQuery(this).attr("href").indexOf("://")).toLowerCase() == "http") {
            window.open(jQuery(this).attr("href"), "_blank");
            return -1;
        }

        jQuery("#slimstat-modal-dialog")
            .dialog({
                dialogClass: "slimstat",
                title: jQuery(this).attr("title"),
            })
            .html('<iframe id="ip2location" src="' + jQuery(this).attr("href") + '" width="100%" height="630"></iframe>');
        jQuery("#slimstat-modal-dialog").dialog("open");
    });

    //
    // ----- END: ACCESS LOG -------------------------------------------------------

    // ----- BEGIN: CUSTOMIZER -------------------------------------------------------
    //

    function slimstatSaveLayout() {
        var data = {
            action: "meta-box-order",
            _ajax_nonce: jQuery("#meta-box-order-nonce").val(),
            page: SlimStatAdminParams.page_location + "_page_slimlayout" + (SlimStatAdminParams.layout_scope === "network" ? "-network" : ""),
            slimstat_layout_scope: SlimStatAdminParams.layout_scope,
            _slimstat_nonce: SlimStatAdminParams.network_layout_nonce,
            page_columns: 0,
        };
        jQuery(".slimstat-layout .meta-box-sortables").each(function () {
            var area = this.id.split("-")[0];
            data["order[" + area + "]"] = jQuery(this).sortable("toArray").join(",");
            jQuery(this).find(".slimstat-report-location").val(area);
        });
        jQuery.post(ajaxurl, data);
    }

    if (jQuery(".slimstat-layout").length && jQuery(".meta-box-sortables").length) {
        jQuery(".slimstat-layout .meta-box-sortables").sortable({
            connectWith: ".meta-box-sortables",
            items: ".postbox",
            placeholder: "sortable-placeholder",
            handle: ".hndle",
            cursor: "move",
            delay: 150,
            distance: 5,
            tolerance: "pointer",
            forcePlaceholderSize: true,
            helper: "clone",
            opacity: 0.65,
            stop: slimstatSaveLayout,
        });
    }

    // Native selects also restore inactive reports without requiring a drag gesture.
    jQuery(".slimstat-layout").on("change", ".slimstat-report-location", function () {
        var destination = jQuery("#postbox-container-" + this.value + " .meta-box-sortables");
        if (destination.length !== 1) return;
        jQuery(this).closest(".postbox").appendTo(destination);
        slimstatSaveLayout();
    });

    jQuery(".slimstat-layout .slimstat-header-buttons button").on("click", function (e) {
        e.preventDefault();
        var $btn = jQuery(this);
        if ($btn.hasClass("slimstat-font-docs")) {
            var del = $btn.data("delete-label");
            $btn.parents(".postbox").clone(true).appendTo($btn.parents(".meta-box-sortables"))
                .find(".slimstat-font-docs").removeClass("slimstat-font-docs").addClass("slimstat-font-trash").attr({ title: del, "aria-label": del });
        } else if ($btn.hasClass("slimstat-font-minus-circled")) {
            $btn.parents(".postbox").appendTo(jQuery("#postbox-container-inactive .meta-box-sortables"));
            $btn.remove();
        } else {
            $btn.parents(".postbox").remove();
        }
        slimstatSaveLayout();
    });

    // ----- END: CUSTOMIZER ---------------------------------------------------------

    // ----- BEGIN: MISCELLANEOUS ----------------------------------------------------
    //



    function slimstatOpenHelp(fallbackUrl) {
        var helpToggle = document.getElementById("contextual-help-link");
        if (helpToggle) {
            var wasExpanded = helpToggle.getAttribute("aria-expanded") === "true";
            helpToggle.click();

            if (!wasExpanded) {
                window.setTimeout(function () {
                    var helpPanel = document.getElementById("contextual-help-wrap");
                    if (helpPanel) {
                        if (!helpPanel.hasAttribute("tabindex")) {
                            helpPanel.setAttribute("tabindex", "-1");
                        }
                        try {
                            helpPanel.focus({ preventScroll: true });
                        } catch (err) {
                            helpPanel.focus();
                        }
                    }
                }, 50);
            }

            return true;
        }

        if (fallbackUrl) {
            window.open(fallbackUrl, "_blank", "noopener");
        }

        return false;
    }

    jQuery(document).on("click", "[data-slimstat-help-trigger]", function (e) {
        e.preventDefault();
        slimstatOpenHelp(jQuery(this).data("slimstatHelpFallback"));
    });

    jQuery(document).on("keydown", "[data-slimstat-help-trigger]", function (e) {
        var element = this;
        slimstatHandleA11yActivation(e, function () {
            slimstatOpenHelp(jQuery(element).data("slimstatHelpFallback"));
        });
    });


    // Hide a notice and send the corresponding ajax request to the server
    jQuery(document).on("click", "[id^=slimstat-notice-] button", function (e) {
        data = {
            action: jQuery(this).parent().attr("id").replace(/-/g, "_"),
            security: jQuery("#meta-box-order-nonce").val(),
        };

        jQuery.ajax({
            url: ajaxurl,
            type: "post",
            async: true,
            data: data,
        });
    });

    //
    // ----- END: MISCELLANEOUS ------------------------------------------------------

    // ----- BEGIN: INIT THIRD-PARTY LIBRARIES ---------------------------------------
    //

    // QTip
    jQuery(document).on("mouseover", ".slimstat-tooltip-trigger", function (e) {
        if (typeof jQuery(this).attr("data-hasqtip") != "undefined") {
            return true;
        }

        tooltip_content = jQuery(this).find(".slimstat-tooltip-content:not(.expanded)");

        if (typeof tooltip_content == "undefined" || tooltip_content == null || tooltip_content.length == 0) {
            // A title attribute is plain text, and attr() returns it entity-decoded.
            // qTip inserts content.text as HTML, so escape it first.
            tooltip_content = jQuery("<div>").text(jQuery(this).attr("title") || "").html();
        } else {
            tooltip_content = tooltip_content[0].innerHTML;
        }

        if (typeof tooltip_content != "undefined" && tooltip_content.length) {
            jQuery(this).qtip(
                {
                    overwrite: false,
                    content: {
                        text: tooltip_content,
                    },
                    show: {
                        event: e.type,
                        ready: true,
                    },
                    hide: {
                        delay: 250,
                        fixed: true,
                    },
                    position: {
                        my: "bottom right",
                        at: "top left",
                        adjust: {
                            x: 5,
                        },
                        viewport: jQuery(window),
                    },
                    style: {
                        classes: "qtip-dark qtip-rounded",
                    },
                },
                e
            );
        }
    });

    // Modal Window
    if (typeof jQuery("#slimstat-modal-dialog").dialog == "function") {
        jQuery("#slimstat-modal-dialog").dialog({
            autoOpen: false,
            closeOnEscape: true,
            closeText: __("Close", "wp-slimstat"),
            draggable: true,
            modal: true,
            open: function () {
                jQuery(this).parent().find(".ui-dialog-titlebar-close").attr("aria-label", __("Close", "wp-slimstat"));
                jQuery(".ui-widget-overlay, .close-dialog").on("click", function () {
                    jQuery("#slimstat-modal-dialog").dialog("close");
                });
            },
            position: { my: "top center" },
            resizable: false,
        });
    }

    // BootstrapSwitch (pretty checkboxes in settings)

    // TagEditor
    jQuery("textarea.slimstat-taglist").tagEditor({
        forceLowercase: false,
        maxLength: 1000,
    });

    // Code Editor
    if (typeof wp.codeEditor == "object") {
        jQuery("[data-code-editor]").each(function () {
            var editorSettings = wp.codeEditor.defaultSettings ? _.clone(wp.codeEditor.defaultSettings) : {};
            editorSettings.codemirror = _.extend({}, editorSettings.codemirror, {
                indentUnit: 2,
                lineNumbers: true,
                mode: jQuery(this).attr("data-code-editor"),
                tabSize: 2,
            });

            var editor = wp.codeEditor.initialize(jQuery(this), editorSettings);
        });
    }
});

// ----- BEGIN: SLIMSTATADMIN HELPER FUNCTIONS ---------------------------------------
var SlimStatAdmin = {
    // #258 — The "live" Access Log report has special-case behavior across
    // refresh_report() (date-strip + scroll preservation) and the count-down
    // scheduler (hover/wheel pause, refresh-timer mount detection). Defining
    // its id once here documents the contract and avoids hardcoded literals
    // sprinkled across the file.
    ACCESS_LOG_REPORT_ID: "slim_p7_02",

    _lastManualRefreshTime: 0,
    // #258 — Hook installed by access_log_count_down() so refresh_report() can
    // rearm the auto-refresh scheduler after a manual refresh / pagination /
    // Screen Options re-activation. Without this, the next auto-refresh tick
    // could fire well within refresh_interval seconds of the manual refresh.
    _resetAutoRefreshSchedule: null,

    refresh_reports: function (ids) {
        var requests = [];
        var pending = ids.map(function (id) {
            var response = jQuery.Deferred();
            var item = { id: id, response: response };
            // Reuse the single-report renderer, including charts, pagination and stale-response guards.
            var loaded = SlimStatAdmin.refresh_report(id, { request: function (data) {
                item.data = data;
                return response.promise();
            } })();
            item.token = jQuery('#' + id).data('slimstat-refresh');
            requests.push(item);
            return loaded;
        });
        if (!requests.length) return jQuery.Deferred().resolve().promise();
        var data = jQuery.extend({}, requests[0].data, { action: 'slimstat_load_reports', report_ids: ids, granularities: {} });
        delete data.report_id;
        delete data.granularity;
        requests.forEach(function (item) { data.granularities[item.id] = item.data.granularity || ''; });
        var fallback = [];
        function retryNext() {
            var item = fallback.shift();
            if (!item) return;
            if (jQuery('#' + item.id).data('slimstat-refresh') !== item.token) {
                item.response.reject();
                retryNext();
                return;
            }
            // One fallback per batch at a time keeps the outer three-request bound intact.
            jQuery.ajax({ method: 'POST', url: ajaxurl, data: item.data })
                .done(function (html) { item.response.resolve(html); })
                .fail(function () { item.response.reject(); })
                .always(retryNext);
        }
        jQuery.ajax({ method: 'POST', url: ajaxurl, data: data, dataType: 'json' })
            .done(function (payload) {
                requests.forEach(function (item) {
                    var html = payload && payload.success && payload.data && payload.data[item.id];
                    if (typeof html === 'string') item.response.resolve(html);
                    else fallback.push(item);
                });
            })
            .fail(function (xhr) {
                // Navigation/network cancellation has no HTTP response; do not fan it out into new requests.
                if (xhr.status === 0) {
                    requests.forEach(function (item) { item.response.reject(); });
                } else {
                    fallback = requests.slice();
                }
            })
            .always(retryNext);
        return jQuery.when.apply(jQuery, pending);
    },

    refresh_report: function (id, opts) {
        opts = opts || {};
        if (id === 'slim_p10_01' && window.SlimStatEcommerce) {
            return function () { return window.SlimStatEcommerce.refresh(opts); };
        }
        return function () {
            var defer = jQuery.Deferred();
            var report = jQuery("#" + id);
            if (id === "slim_forms_01" && window.SlimStatFormsReport) window.SlimStatFormsReport.destroy();
            report.data("slimstat-refresh", defer);
            var granularity = jQuery("#" + id + " .slimstat-granularity-select").val();
            // Fallback to localStorage when the select is missing or about to be destroyed
            if (!granularity && jQuery("#" + id).hasClass("chart")) {
                try { granularity = localStorage.getItem("slimstat_chart_granularity"); } catch(e) {}
            }
            // #258 B3 — Skip the spinner injection for the Access Log so the user's
            // scroll position is not destroyed before the AJAX even returns.
            if (id != SlimStatAdmin.ACCESS_LOG_REPORT_ID) {
                SlimStatReportBody(id).html('<p class="loading"><i class="slimstat-font-spin4 animate-spin"></i></p>');
            }

            var data = {
                action: "slimstat_load_report",
                security: jQuery("#meta-box-order-nonce").val(),
                page: SlimStatAdmin.get_current_tab() || (jQuery("body").hasClass("index-php") ? "dashboard" : ""),
                report_id: id,
                granularity: granularity,
            };

            // Ask for network scope explicitly when this is the network report
            // screen. The nonce is minted server-side only for a super admin, and
            // Pro re-checks the capability, so this says "which scope", not "may I".
            // Absent nonce = single-site, which is the safe default.
            if (SlimStatAdminParams.network_scope_nonce) {
                data.slimstat_network_scope = 1;
                data.slimstat_network_nonce = SlimStatAdminParams.network_scope_nonce;
            }

            // Append the data from the hidden form
            var filters_input = jQuery("#slimstat-filters-form .slimstat-post-filter").toArray();
            for (var i in filters_input) {
                data[filters_input[i]["name"]] = filters_input[i]["value"];
            }

            // #287 — Only strip date filters on the live auto-refresh pulse
            // (called via refresh_report(ACCESS_LOG_REPORT_ID, { forceRecent: true })).
            // Pagination, Screen Options re-activation, and initial async load
            // must preserve any custom date range the user selected.
            if (id == SlimStatAdmin.ACCESS_LOG_REPORT_ID && opts.forceRecent) {
                // Remove both prefixed (fs[]) and non-prefixed date filters
                delete data.hour;
                delete data.day;
                delete data.month;
                delete data.year;
                delete data.interval;
                delete data.interval_hours;
                delete data["fs[hour]"];
                delete data["fs[day]"];
                delete data["fs[month]"];
                delete data["fs[year]"];
                delete data["fs[interval]"];
                delete data["fs[interval_hours]"];
            }

            // Set in-flight guard for Access Log requests
            if (id == SlimStatAdmin.ACCESS_LOG_REPORT_ID) {
                SlimStatAdmin._isAccessLogInFlight = true;
            }

            var request = opts.request ? opts.request(data) : jQuery.ajax({ method: "POST", url: ajaxurl, data: data });
            request
                .done(function (response) {
                    if (report.data("slimstat-refresh") !== defer) return;
                    var filteredResponse = jQuery("<div>").html(response);

                    if (id !== "slim_p8_02" && id !== "slim_p8_01") {
                        // Async shells have no footer yet. Keep it outside the replaceable body
                        // so a spinner or a delayed content animation cannot erase navigation.
                        var pagination = filteredResponse.find(".pagination").detach();
                        report.find(".pagination").remove();
                        report.append(pagination);
                    }

                    if (jQuery("#" + id).hasClass("chart") || filteredResponse.find('[id^="slimstat_chart_data_"]').length) {
                        SlimStatReportBody(id).html(filteredResponse.html());
                        // Re-initialize chart after DOM insertion — inline scripts
                        // from the AJAX response may have run in a detached context
                        if (typeof window.reinitializeSlimStatCharts === "function") {
                            window.reinitializeSlimStatCharts(id);
                        }
                    } else if (id === "slim_forms_01") {
                        SlimStatReportBody(id).html(filteredResponse.html());
                        if (window.SlimStatFormsReport) window.SlimStatFormsReport.init();
                    } else if (id == SlimStatAdmin.ACCESS_LOG_REPORT_ID) {
                        // #258 B3 — Scroll-preserving swap for the Access Log.
                        // The fadeOut/fadeIn dance and scroll-resetting spinner are
                        // omitted here so the user's reading position survives the
                        // refresh. Native scrollTop on .inside is preserved across
                        // jQuery.html() (children replace, parent stays).
                        // For pagination clicks (opts.scrollToTop), reset to 0
                        // AFTER the swap completes so the user lands at the top
                        // of the new page without a visible mid-AJAX jump.
                        var savedScrollTop = opts.scrollToTop
                            ? 0
                            : (jQuery("#" + id + " .inside").scrollTop() || 0);
                        SlimStatReportBody(id).html(filteredResponse.html());
                        jQuery("#" + id + " .inside").scrollTop(savedScrollTop);
                        SlimStatAdmin._lastManualRefreshTime = Date.now();
                        // #258 — Rearm the auto-refresh scheduler so the next tick
                        // is `refresh_interval` seconds AFTER this refresh, not
                        // after the previous auto-tick (avoids double-refresh
                        // when a manual click lands mid-cycle).
                        if (typeof SlimStatAdmin._resetAutoRefreshSchedule === "function") {
                            SlimStatAdmin._resetAutoRefreshSchedule();
                        }
                    } else {
                        // Direct swap like the chart branch: a fade held every widget ~1 s after its data arrived (#408).
                        var body = SlimStatReportBody(id).html(filteredResponse.html());
                        if (opts.scrollToTop) body.scrollTop(0); // #156: pagination lands at the top
                    }
                })
                .always(function () {
                    // Clear in-flight guard for Access Log requests
                    if (id == SlimStatAdmin.ACCESS_LOG_REPORT_ID && report.data("slimstat-refresh") === defer) {
                        SlimStatAdmin._isAccessLogInFlight = false;
                    }
                    defer.resolve();
                });

            return defer.promise();
        };
    },

    access_log_count_down: function () {
        // #258 — Honor refresh_interval setting, pause on user interaction, preserve scroll.
        // The previous implementation hardcoded a 60-second wall-clock cycle and ignored
        // SlimStatAdminParams.refresh_interval. It also fired refreshes mid-scroll, wiping
        // the user's reading position. See issues #258 and #287.
        //
        // Architecture:
        //   - Two independent schedulers, intentionally decoupled:
        //       1. scheduleNextRefresh()    — drives the Access Log refresh on the configured
        //                                     interval, dispatches `slimstat:access_log_refresh`
        //       2. scheduleAdminBarPulse()  — drives the admin-bar online-visitors update on a
        //                                     fixed 60-second wall-clock cadence, dispatches the
        //                                     existing `slimstat:minute_pulse` so the admin-bar
        //                                     listener (which exists on every admin page) keeps
        //                                     working regardless of refresh_interval
        //   - hoverPaused / userActiveUntil gate suspends the Access Log refresh while the user
        //     is hovering or actively scrolling the panel
        //   - visibilitychange suspends the Access Log refresh when the tab is hidden

        // Named constants — replace magic numbers scattered through the function.
        var ACCESS_LOG_ID              = SlimStatAdmin.ACCESS_LOG_REPORT_ID;
        var ACCESS_LOG_INSIDE_SELECTOR = "#" + ACCESS_LOG_ID + " .inside";
        var EVENT_ACCESS_LOG_REFRESH   = "slimstat:access_log_refresh";
        var EVENT_MINUTE_PULSE         = "slimstat:minute_pulse";
        var ADMINBAR_PULSE_MS          = 60000;
        var COUNTDOWN_TICK_MS          = 1000;
        var INTERACTION_BACKOFF_MS     = 1000;
        var MANUAL_REFRESH_SUPPRESS_MS = 2000;
        var USER_ACTIVE_GRACE_MS       = 2000;

        // ─── 1. Admin-bar pulse — runs on EVERY admin page ────────────────────
        // The admin-bar online-visitors listener is mounted on every wp-admin
        // page, so this scheduler must run unconditionally regardless of
        // whether the Access Log panel is present.
        function scheduleAdminBarPulse() {
            var now = new Date();
            var msUntilNextMinute = (60 - now.getSeconds()) * 1000 - now.getMilliseconds();
            if (msUntilNextMinute <= 0) msUntilNextMinute += ADMINBAR_PULSE_MS;
            setTimeout(function tick() {
                window.dispatchEvent(new CustomEvent(EVENT_MINUTE_PULSE));
                setTimeout(tick, ADMINBAR_PULSE_MS);
            }, msUntilNextMinute);
        }

        // Admin bar online-visitors updater — fires on every 60s wall-clock pulse,
        // independent of the Access Log refresh cadence. Unchanged behavior.
        window.addEventListener(EVENT_MINUTE_PULSE, function () {
            var onlineVisitorsElement = document.getElementById("slimstat-online-visitors-count");
            var hasAdminBar = document.querySelector(".slimstat-adminbar__stats-grid");
            var securityNonce = jQuery("#meta-box-order-nonce").val();

            if ((onlineVisitorsElement || hasAdminBar) && securityNonce) {
                jQuery.ajax({
                    url: ajaxurl,
                    type: "POST",
                    data: {
                        action: "slimstat_get_adminbar_stats",
                        security: securityNonce
                    },
                    success: function (response) {
                        if (response.success && response.data) {
                            if (onlineVisitorsElement && response.data.online) {
                                var formatted = response.data.online.formatted;
                                if (typeof window.slimstatAnimateElement === "function") {
                                    window.slimstatAnimateElement(onlineVisitorsElement, formatted);
                                }
                            }
                            if (typeof window.slimstatUpdateAdminBar === "function") {
                                window.slimstatUpdateAdminBar(response.data);
                            }
                        }
                    },
                    error: function (xhr, status, error) {
                        console.error("Failed to update admin bar stats:", error);
                    }
                });
            }
        });

        scheduleAdminBarPulse();

        // ─── 2. Early-exit on non-Access-Log admin pages ──────────────────────
        // The rest of this function (delegated handlers, MutationObserver,
        // visibilitychange listener, scheduler closure state) is only useful
        // when the Access Log report is mounted. Skip it on every other
        // wp-admin page to avoid registering observers and listeners that
        // would never fire.
        if (!document.getElementById(ACCESS_LOG_ID)) {
            return;
        }

        var refreshIntervalSec = parseInt(SlimStatAdminParams.refresh_interval, 10) || 0;
        var lastRefreshAt = Date.now();
        var refreshTimerHandle = null;
        var countdownDisplayHandle = null;
        var hoverPaused = false;
        var hoverStartedAt = 0;
        var userActiveUntil = 0;
        var lastDisplayedCountdown = "";
        // Cached jQuery reference — refreshed when MutationObserver detects a
        // new .refresh-timer node (pagination rebuild). Avoids a DOM query on
        // every 1Hz countdown tick and every refresh-tick guard.
        var $refreshTimer = jQuery("#" + ACCESS_LOG_ID + " .pagination .refresh-timer");

        function scheduleNextRefresh() {
            if (refreshTimerHandle) {
                clearTimeout(refreshTimerHandle);
                refreshTimerHandle = null;
            }
            if (refreshIntervalSec <= 0) return; // disabled
            // Use remaining time instead of full interval so mid-cycle
            // callers (mouseleave, visibilitychange) resume correctly.
            var elapsed = Date.now() - lastRefreshAt;
            var remainingMs = Math.max(0, refreshIntervalSec * 1000 - elapsed);
            refreshTimerHandle = setTimeout(onRefreshTick, remainingMs);
        }

        // #258 — Public hook so refresh_report() can rearm the scheduler after
        // a manual / pagination / Screen Options refresh, preventing the next
        // auto-tick from firing too soon after an out-of-band refresh.
        SlimStatAdmin._resetAutoRefreshSchedule = function () {
            lastRefreshAt = Date.now();
            scheduleNextRefresh();
        };

        // In-flight guard: prevents auto-refresh from firing while a
        // manual/pagination AJAX request is still pending.
        SlimStatAdmin._isAccessLogInFlight = false;

        // Returns true when the Access Log is showing page 1 (no
        // "previous page" arrows in the pagination bar).
        function isAccessLogOnPage1() {
            return !accessLogNode.querySelector(
                ".pagination .slimstat-font-angle-left, .pagination .slimstat-font-angle-double-left"
            );
        }

        // Stop auto-refresh entirely (used when navigating to page 2+).
        // MutationObserver restarts it when the user returns to page 1.
        SlimStatAdmin._stopAutoRefresh = function () {
            if (refreshTimerHandle) {
                clearTimeout(refreshTimerHandle);
                refreshTimerHandle = null;
            }
            if (countdownDisplayHandle) {
                clearInterval(countdownDisplayHandle);
                countdownDisplayHandle = null;
            }
            $refreshTimer.html('');
            jQuery("#" + ACCESS_LOG_ID + " .refresh-countdown").hide();
            lastDisplayedCountdown = '';
        };

        function onRefreshTick() {
            // #258 B2 — defer if user is hovering or actively scrolling
            if (hoverPaused || Date.now() < userActiveUntil) {
                refreshTimerHandle = setTimeout(onRefreshTick, INTERACTION_BACKOFF_MS);
                return;
            }
            // Skip if a manual/pagination request is already in flight
            if (SlimStatAdmin._isAccessLogInFlight) {
                refreshTimerHandle = setTimeout(onRefreshTick, INTERACTION_BACKOFF_MS);
                return;
            }
            // Suppress for 2s after a manual refresh (preserves prior behavior)
            if (Date.now() - SlimStatAdmin._lastManualRefreshTime < MANUAL_REFRESH_SUPPRESS_MS) {
                refreshTimerHandle = setTimeout(onRefreshTick, MANUAL_REFRESH_SUPPRESS_MS);
                return;
            }
            // Only fire on page 1 — skip if user has paginated
            if (!isAccessLogOnPage1()) {
                return;
            }
            // Only fire if the timer is still mounted (panel still on page)
            if ($refreshTimer.length > 0) {
                window.dispatchEvent(new CustomEvent(EVENT_ACCESS_LOG_REFRESH));
            }
            lastRefreshAt = Date.now();
            scheduleNextRefresh();
        }

        function updateCountdownDisplay() {
            if (refreshIntervalSec <= 0) {
                if (lastDisplayedCountdown !== "") {
                    $refreshTimer.html("");
                    lastDisplayedCountdown = "";
                }
                return;
            }
            // Freeze the ticker while the user is interacting
            if (hoverPaused || Date.now() < userActiveUntil) return;
            var elapsed = Math.floor((Date.now() - lastRefreshAt) / 1000);
            var remaining = Math.max(0, refreshIntervalSec - elapsed);
            var mm = Math.floor(remaining / 60);
            var ss = remaining % 60;
            var next = mm + ":" + (ss < 10 ? "0" : "") + ss;
            // Diff cache — skip the DOM write when the rendered string is
            // unchanged from the previous tick. Prevents 1Hz layout
            // invalidation on the pagination bar.
            if (next === lastDisplayedCountdown) return;
            lastDisplayedCountdown = next;
            $refreshTimer.html(next);
        }

        function startCountdownDisplay() {
            if (countdownDisplayHandle) {
                clearInterval(countdownDisplayHandle);
            }
            lastDisplayedCountdown = "";
            countdownDisplayHandle = setInterval(updateCountdownDisplay, COUNTDOWN_TICK_MS);
            updateCountdownDisplay();
        }

        // #258 / #287 — Refresh the Access Log when our setting-driven scheduler fires.
        // forceRecent: true keeps the live behavior of always returning current data,
        // independent of the user's selected date range.
        // Defense-in-depth: re-check hoverPaused here because onRefreshTick()'s
        // setTimeout can win a race against the mouseenter handler in the event
        // loop — the tick fires before hoverPaused is set, dispatches this event,
        // and one refresh leaks through. This second gate catches that case.
        window.addEventListener(EVENT_ACCESS_LOG_REFRESH, function () {
            if (hoverPaused || Date.now() < userActiveUntil) return;
            if ($refreshTimer.length > 0) {
                var refresh = SlimStatAdmin.refresh_report(ACCESS_LOG_ID, { forceRecent: true });
                refresh();
            }
        });

        // #258 B2 — Pause on hover and on active wheel / touch scrolling.
        // mouseenter: set hoverPaused AND kill the pending onRefreshTick
        // timeout so a queued tick can't race the flag and fire a refresh.
        // mouseleave: clear hoverPaused and reschedule the next tick.
        jQuery(document)
            .on("mouseenter", ACCESS_LOG_INSIDE_SELECTOR, function () {
                hoverPaused = true;
                hoverStartedAt = Date.now();
                if (refreshTimerHandle) {
                    clearTimeout(refreshTimerHandle);
                    refreshTimerHandle = null;
                }
            })
            .on("mouseleave", ACCESS_LOG_INSIDE_SELECTOR, function () {
                hoverPaused = false;
                // Shift lastRefreshAt forward by the hover duration so the
                // countdown resumes from where it froze, not from the actual
                // elapsed time (which would cause a visible jump).
                if (hoverStartedAt > 0) {
                    lastRefreshAt += Date.now() - hoverStartedAt;
                    hoverStartedAt = 0;
                }
                if (refreshIntervalSec > 0 && !refreshTimerHandle && isAccessLogOnPage1()) {
                    scheduleNextRefresh();
                }
            })
            .on("wheel touchmove touchstart", ACCESS_LOG_INSIDE_SELECTOR, function () {
                userActiveUntil = Date.now() + USER_ACTIVE_GRACE_MS;
            });

        // #258 B2 — Pause when the tab is hidden (mirrors live-analytics.js)
        document.addEventListener("visibilitychange", function () {
            if (document.hidden) {
                if (refreshTimerHandle) {
                    clearTimeout(refreshTimerHandle);
                    refreshTimerHandle = null;
                }
            } else if (refreshIntervalSec > 0 && $refreshTimer.length > 0 && isAccessLogOnPage1()) {
                lastRefreshAt = Date.now();
                scheduleNextRefresh();
            }
        });

        // Restart the scheduler if the refresh-timer DOM is added mid-session
        // (e.g. after refresh_report() rebuilds the pagination bar). Scoped
        // to the Access Log postbox so we don't observe Gutenberg, list-table,
        // or other admin-page mutations.
        var accessLogNode = document.getElementById(ACCESS_LOG_ID);
        if (accessLogNode) {
            var observer = new MutationObserver(function (mutationsList) {
                mutationsList.forEach(function (mutation) {
                    mutation.addedNodes.forEach(function (node) {
                        if (node.nodeType !== 1 || !node.classList) return;
                        // Detect the refresh-timer itself OR a parent
                        // (.pagination) that contains one — covers both
                        // direct insertion and full pagination rebuilds.
                        var isTimer = node.classList.contains("refresh-timer");
                        var containsTimer = !isTimer && (
                            node.classList.contains("pagination") ||
                            (node.querySelector && node.querySelector(".refresh-timer"))
                        );
                        if (isTimer || containsTimer) {
                            $refreshTimer = jQuery("#" + ACCESS_LOG_ID + " .pagination .refresh-timer");
                            if (refreshIntervalSec <= 0 || $refreshTimer.length === 0) return;

                            // Only auto-refresh on page 1 — if "previous"
                            // arrows exist, the user has paginated away.
                            if (!isAccessLogOnPage1()) {
                                SlimStatAdmin._stopAutoRefresh();
                                return;
                            }

                            jQuery("#" + ACCESS_LOG_ID + " .refresh-countdown").show();
                            lastRefreshAt = Date.now();
                            startCountdownDisplay();
                            scheduleNextRefresh();
                        }
                    });
                });
            });
            observer.observe(accessLogNode, { childList: true, subtree: true });
        }

        // Bootstrap on initial load — only on page 1
        if ($refreshTimer.length > 0 && refreshIntervalSec > 0 && isAccessLogOnPage1()) {
            lastRefreshAt = Date.now();
            startCountdownDisplay();
            scheduleNextRefresh();
        }
    },
    get_query_string_filters: function (url) {
        // Parse the URL and update the form_filters object accordingly
        query_string_pairs = url.substring(url.indexOf("?") + 1).split("&");
        clean_filters = {};

        for (i in query_string_pairs) {
            decoded_pair = decodeURIComponent(query_string_pairs[i].replace(/\+/g, "%20"));

            if (decoded_pair.indexOf("fs[") == -1) {
                continue;
            }

            a_pair = decoded_pair.split("=");
            if (a_pair[0].length) {
                clean_filters[a_pair[0]] = a_pair.slice(1).join("=");
            }
        }

        return clean_filters;
    },

    add_url_filters_to_form: function (url, delete_existing_filters, is_temporary) {
        clean_filters = SlimStatAdmin.get_query_string_filters(url);

        is_temporary_class = "";
        if (typeof is_temporary != "undefined") {
            is_temporary_class = " slimstat-temp-filter";
        }

        // Manipulate the existing list of filters (hidden input fields), if we don't want to delete them
        if (typeof delete_existing_filters == "undefined" || !delete_existing_filters) {
            var valueless = SlimStatAdminParams.valueless_operators || ["is_empty", "is_not_empty"];
            for (i in clean_filters) {
                var parts = clean_filters[i].trim().split(" ");
                // A single token means operator-only with no value. Drop it UNLESS the
                // operator is value-less by design (is_empty/is_not_empty). See #305.
                if (parts.length === 1 && valueless.indexOf(parts[0]) === -1) {
                    jQuery('input[name="' + i + '"]').remove();
                } else if (jQuery('input[name="' + i + '"]').length > 0) {
                    jQuery('input[name="' + i + '"]').attr("value", clean_filters[i]);
                } else {
                    jQuery('<input>', { type: 'hidden', name: i, class: 'slimstat-post-filter' + is_temporary_class, value: clean_filters[i] }).appendTo('#slimstat-filters-form');
                }
            }
        }
        // Start from a clean slate
        else {
            // Saved segments replace dimensions, while the selected date range stays active.
            jQuery(".slimstat-post-filter:not(.slimstat-date-filter)").remove();

            for (i in clean_filters) {
                jQuery('<input>', { type: 'hidden', name: i, class: 'slimstat-post-filter' + is_temporary_class, value: clean_filters[i] }).appendTo('#slimstat-filters-form');
            }
        }
    },

    // Get the value of a given key in the query string passed via the URL
    get_current_tab: function (query_string) {
        query_string = typeof query_string == "undefined" ? window.location.search.substring(1) : query_string;
        var regex = new RegExp("page(=([^&#]*)|&|#|$)");

        values = regex.exec(query_string);

        if (typeof values != "undefined" && values != null && typeof values[2] == "string") {
            return decodeURIComponent(values[2].replace(/\+/g, " "));
        }

        return "";
    },
};
// ----- END: SLIMSTATADMIN HELPER FUNCTIONS -----------------------------------------

/* qTip2 v3.0.3 | https://qtip2.com | Released under the MIT and GPL licenses. */
!(function (a, b, c) {
    !(function (a) {
        "use strict";
        "function" == typeof define && define.amd ? define(["jquery"], a) : jQuery && !jQuery.fn.qtip && a(jQuery);
    })(function (d) {
        "use strict";

        function e(a, b, c, e) {
            (this.id = c), (this.target = a), (this.tooltip = D), (this.elements = { target: a }), (this._id = Q + "-" + c), (this.timers = { img: {} }), (this.options = b), (this.plugins = {}), (this.cache = { event: {}, target: d(), disabled: C, attr: e, onTooltip: C, lastClass: "" }), (this.rendered = this.destroyed = this.disabled = this.waiting = this.hiddenDuringWait = this.positioning = this.triggering = C);
        }

        function f(a) {
            return a === D || "object" !== d.type(a);
        }

        function g(a) {
            return !(d.isFunction(a) || (a && a.attr) || a.length || ("object" === d.type(a) && (a.jquery || a.then)));
        }

        function h(a) {
            var b, c, e, h;
            return f(a)
                ? C
                : (f(a.metadata) && (a.metadata = { type: a.metadata }),
                  "content" in a &&
                      ((b = a.content),
                      f(b) || b.jquery || b.done ? ((c = g(b) ? C : b), (b = a.content = { text: c })) : (c = b.text),
                      "ajax" in b &&
                          ((e = b.ajax),
                          (h = e && e.once !== C),
                          delete b.ajax,
                          (b.text = function (a, b) {
                              var f = c || d(this).attr(b.options.content.attr) || "Loading...",
                                  g = d
                                      .ajax(d.extend({}, e, { context: b }))
                                      .then(e.success, D, e.error)
                                      .then(
                                          function (a) {
                                              return a && h && b.set("content.text", a), a;
                                          },
                                          function (a, c, d) {
                                              b.destroyed || 0 === a.status || b.set("content.text", c + ": " + d);
                                          }
                                      );
                              return h ? f : (b.set("content.text", f), g);
                          })),
                      "title" in b && (d.isPlainObject(b.title) && ((b.button = b.title.button), (b.title = b.title.text)), g(b.title || C) && (b.title = C))),
                  "position" in a && f(a.position) && (a.position = { my: a.position, at: a.position }),
                  "show" in a && f(a.show) && (a.show = a.show.jquery ? { target: a.show } : a.show === B ? { ready: B } : { event: a.show }),
                  "hide" in a && f(a.hide) && (a.hide = a.hide.jquery ? { target: a.hide } : { event: a.hide }),
                  "style" in a && f(a.style) && (a.style = { classes: a.style }),
                  d.each(P, function () {
                      this.sanitize && this.sanitize(a);
                  }),
                  a);
        }

        function i(a, b) {
            for (var c, d = 0, e = a, f = b.split("."); (e = e[f[d++]]); ) d < f.length && (c = e);
            return [c || a, f.pop()];
        }

        function j(a, b) {
            var c, d, e;
            for (c in this.checks) if (this.checks.hasOwnProperty(c)) for (d in this.checks[c]) this.checks[c].hasOwnProperty(d) && (e = new RegExp(d, "i").exec(a)) && (b.push(e), ("builtin" === c || this.plugins[c]) && this.checks[c][d].apply(this.plugins[c] || this, b));
        }

        function k(a) {
            return T.concat("").join(a ? "-" + a + " " : " ");
        }

        function l(a, b) {
            return b > 0 ? setTimeout(d.proxy(a, this), b) : void a.call(this);
        }

        function m(a) {
            this.tooltip.hasClass($) ||
                (clearTimeout(this.timers.show),
                clearTimeout(this.timers.hide),
                (this.timers.show = l.call(
                    this,
                    function () {
                        this.toggle(B, a);
                    },
                    this.options.show.delay
                )));
        }

        function n(a) {
            if (!this.tooltip.hasClass($) && !this.destroyed) {
                var b = d(a.relatedTarget),
                    c = b.closest(U)[0] === this.tooltip[0],
                    e = b[0] === this.options.show.target[0];
                if ((clearTimeout(this.timers.show), clearTimeout(this.timers.hide), (this !== b[0] && "mouse" === this.options.position.target && c) || (this.options.hide.fixed && /mouse(out|leave|move)/.test(a.type) && (c || e))))
                    try {
                        a.preventDefault(), a.stopImmediatePropagation();
                    } catch (f) {}
                else
                    this.timers.hide = l.call(
                        this,
                        function () {
                            this.toggle(C, a);
                        },
                        this.options.hide.delay,
                        this
                    );
            }
        }

        function o(a) {
            !this.tooltip.hasClass($) &&
                this.options.hide.inactive &&
                (clearTimeout(this.timers.inactive),
                (this.timers.inactive = l.call(
                    this,
                    function () {
                        this.hide(a);
                    },
                    this.options.hide.inactive
                )));
        }

        function p(a) {
            this.rendered && this.tooltip[0].offsetWidth > 0 && this.reposition(a);
        }

        function q(a, c, e) {
            d(b.body).delegate(a, (c.split ? c : c.join("." + Q + " ")) + "." + Q, function () {
                var a = w.api[d.attr(this, S)];
                a && !a.disabled && e.apply(a, arguments);
            });
        }

        function r(a, c, f) {
            var g,
                i,
                j,
                k,
                l,
                m = d(b.body),
                n = a[0] === b ? m : a,
                o = a.metadata ? a.metadata(f.metadata) : D,
                p = "html5" === f.metadata.type && o ? o[f.metadata.name] : D,
                q = a.data(f.metadata.name || "qtipopts");
            try {
                q = "string" == typeof q ? d.parseJSON(q) : q;
            } catch (r) {}
            if (((k = d.extend(B, {}, w.defaults, f, "object" == typeof q ? h(q) : D, h(p || o))), (i = k.position), (k.id = c), "boolean" == typeof k.content.text)) {
                if (((j = a.attr(k.content.attr)), k.content.attr === C || !j)) return C;
                k.content.text = j;
            }
            if ((i.container.length || (i.container = m), i.target === C && (i.target = n), k.show.target === C && (k.show.target = n), k.show.solo === B && (k.show.solo = i.container.closest("body")), k.hide.target === C && (k.hide.target = n), k.position.viewport === B && (k.position.viewport = i.container), (i.container = i.container.eq(0)), (i.at = new y(i.at, B)), (i.my = new y(i.my)), a.data(Q)))
                if (k.overwrite) a.qtip("destroy", !0);
                else if (k.overwrite === C) return C;
            return a.attr(R, c), k.suppress && (l = a.attr("title")) && a.removeAttr("title").attr(aa, l).attr("title", ""), (g = new e(a, k, c, !!j)), a.data(Q, g), g;
        }

        function s(a) {
            return a.charAt(0).toUpperCase() + a.slice(1);
        }

        function t(a, b) {
            var d,
                e,
                f = b.charAt(0).toUpperCase() + b.slice(1),
                g = (b + " " + ta.join(f + " ") + f).split(" "),
                h = 0;
            if (sa[b]) return a.css(sa[b]);
            for (; (d = g[h++]); ) if ((e = a.css(d)) !== c) return (sa[b] = d), e;
        }

        function u(a, b) {
            return Math.ceil(parseFloat(t(a, b)));
        }

        function v(a, b) {
            (this._ns = "tip"), (this.options = b), (this.offset = b.offset), (this.size = [b.width, b.height]), (this.qtip = a), this.init(a);
        }

        var w,
            x,
            y,
            z,
            A,
            B = !0,
            C = !1,
            D = null,
            E = "x",
            F = "y",
            G = "width",
            H = "height",
            I = "top",
            J = "left",
            K = "bottom",
            L = "right",
            M = "center",
            N = "flipinvert",
            O = "shift",
            P = {},
            Q = "qtip",
            R = "data-hasqtip",
            S = "data-qtip-id",
            T = ["ui-widget", "ui-tooltip"],
            U = "." + Q,
            V = "click dblclick mousedown mouseup mousemove mouseleave mouseenter".split(" "),
            W = Q + "-fixed",
            X = Q + "-default",
            Y = Q + "-focus",
            Z = Q + "-hover",
            $ = Q + "-disabled",
            _ = "_replacedByqTip",
            aa = "oldtitle",
            ba = {
                ie: (function () {
                    var a, c;
                    for (a = 4, c = b.createElement("div"); (c.innerHTML = "<!--[if gt IE " + a + "]><i></i><![endif]-->") && c.getElementsByTagName("i")[0]; a += 1);
                    return a > 4 ? a : NaN;
                })(),
                iOS: parseFloat(("" + (/CPU.*OS ([0-9_]{1,5})|(CPU like).*AppleWebKit.*Mobile/i.exec(navigator.userAgent) || [0, ""])[1]).replace("undefined", "3_2").replace("_", ".").replace("_", "")) || C,
            };
        (x = e.prototype),
            (x._when = function (a) {
                return d.when.apply(d, a);
            }),
            (x.render = function (a) {
                if (this.rendered || this.destroyed) return this;
                var b = this,
                    c = this.options,
                    e = this.cache,
                    f = this.elements,
                    g = c.content.text,
                    h = c.content.title,
                    i = c.content.button,
                    j = c.position,
                    k = [];
                return (
                    d.attr(this.target[0], "aria-describedby", this._id),
                    (e.posClass = this._createPosClass((this.position = { my: j.my, at: j.at }).my)),
                    (this.tooltip = f.tooltip =
                        d("<div/>", { id: this._id, class: [Q, X, c.style.classes, e.posClass].join(" "), width: c.style.width || "", height: c.style.height || "", tracking: "mouse" === j.target && j.adjust.mouse, role: "alert", "aria-live": "polite", "aria-atomic": C, "aria-describedby": this._id + "-content", "aria-hidden": B })
                            .toggleClass($, this.disabled)
                            .attr(S, this.id)
                            .data(Q, this)
                            .appendTo(j.container)
                            .append((f.content = d("<div />", { class: Q + "-content", id: this._id + "-content", "aria-atomic": B })))),
                    (this.rendered = -1),
                    (this.positioning = B),
                    h && (this._createTitle(), d.isFunction(h) || k.push(this._updateTitle(h, C))),
                    i && this._createButton(),
                    d.isFunction(g) || k.push(this._updateContent(g, C)),
                    (this.rendered = B),
                    this._setWidget(),
                    d.each(P, function (a) {
                        var c;
                        "render" === this.initialize && (c = this(b)) && (b.plugins[a] = c);
                    }),
                    this._unassignEvents(),
                    this._assignEvents(),
                    this._when(k).then(function () {
                        b._trigger("render"), (b.positioning = C), b.hiddenDuringWait || (!c.show.ready && !a) || b.toggle(B, e.event, C), (b.hiddenDuringWait = C);
                    }),
                    (w.api[this.id] = this),
                    this
                );
            }),
            (x.destroy = function (a) {
                function b() {
                    if (!this.destroyed) {
                        this.destroyed = B;
                        var a,
                            b = this.target,
                            c = b.attr(aa);
                        this.rendered && this.tooltip.stop(1, 0).find("*").remove().end().remove(),
                            d.each(this.plugins, function () {
                                this.destroy && this.destroy();
                            });
                        for (a in this.timers) this.timers.hasOwnProperty(a) && clearTimeout(this.timers[a]);
                        b.removeData(Q).removeAttr(S).removeAttr(R).removeAttr("aria-describedby"), this.options.suppress && c && b.attr("title", c).removeAttr(aa), this._unassignEvents(), (this.options = this.elements = this.cache = this.timers = this.plugins = this.mouse = D), delete w.api[this.id];
                    }
                }

                return this.destroyed ? this.target : ((a === B && "hide" !== this.triggering) || !this.rendered ? b.call(this) : (this.tooltip.one("tooltiphidden", d.proxy(b, this)), !this.triggering && this.hide()), this.target);
            }),
            (z = x.checks =
                {
                    builtin: {
                        "^id$": function (a, b, c, e) {
                            var f = c === B ? w.nextid : c,
                                g = Q + "-" + f;
                            f !== C && f.length > 0 && !d("#" + g).length ? ((this._id = g), this.rendered && ((this.tooltip[0].id = this._id), (this.elements.content[0].id = this._id + "-content"), (this.elements.title[0].id = this._id + "-title"))) : (a[b] = e);
                        },
                        "^prerender": function (a, b, c) {
                            c && !this.rendered && this.render(this.options.show.ready);
                        },
                        "^content.text$": function (a, b, c) {
                            this._updateContent(c);
                        },
                        "^content.attr$": function (a, b, c, d) {
                            this.options.content.text === this.target.attr(d) && this._updateContent(this.target.attr(c));
                        },
                        "^content.title$": function (a, b, c) {
                            return c ? (c && !this.elements.title && this._createTitle(), void this._updateTitle(c)) : this._removeTitle();
                        },
                        "^content.button$": function (a, b, c) {
                            this._updateButton(c);
                        },
                        "^content.title.(text|button)$": function (a, b, c) {
                            this.set("content." + b, c);
                        },
                        "^position.(my|at)$": function (a, b, c) {
                            "string" == typeof c && (this.position[b] = a[b] = new y(c, "at" === b));
                        },
                        "^position.container$": function (a, b, c) {
                            this.rendered && this.tooltip.appendTo(c);
                        },
                        "^show.ready$": function (a, b, c) {
                            c && ((!this.rendered && this.render(B)) || this.toggle(B));
                        },
                        "^style.classes$": function (a, b, c, d) {
                            this.rendered && this.tooltip.removeClass(d).addClass(c);
                        },
                        "^style.(width|height)": function (a, b, c) {
                            this.rendered && this.tooltip.css(b, c);
                        },
                        "^style.widget|content.title": function () {
                            this.rendered && this._setWidget();
                        },
                        "^style.def": function (a, b, c) {
                            this.rendered && this.tooltip.toggleClass(X, !!c);
                        },
                        "^events.(render|show|move|hide|focus|blur)$": function (a, b, c) {
                            this.rendered && this.tooltip[(d.isFunction(c) ? "" : "un") + "bind"]("tooltip" + b, c);
                        },
                        "^(show|hide|position).(event|target|fixed|inactive|leave|distance|viewport|adjust)": function () {
                            if (this.rendered) {
                                var a = this.options.position;
                                this.tooltip.attr("tracking", "mouse" === a.target && a.adjust.mouse), this._unassignEvents(), this._assignEvents();
                            }
                        },
                    },
                }),
            (x.get = function (a) {
                if (this.destroyed) return this;
                var b = i(this.options, a.toLowerCase()),
                    c = b[0][b[1]];
                return c.precedance ? c.string() : c;
            });
        var ca = /^position\.(my|at|adjust|target|container|viewport)|style|content|show\.ready/i,
            da = /^prerender|show\.ready/i;
        (x.set = function (a, b) {
            if (this.destroyed) return this;
            var c,
                e = this.rendered,
                f = C,
                g = this.options;
            return (
                "string" == typeof a ? ((c = a), (a = {}), (a[c] = b)) : (a = d.extend({}, a)),
                d.each(a, function (b, c) {
                    if (e && da.test(b)) return void delete a[b];
                    var h,
                        j = i(g, b.toLowerCase());
                    (h = j[0][j[1]]), (j[0][j[1]] = c && c.nodeType ? d(c) : c), (f = ca.test(b) || f), (a[b] = [j[0], j[1], c, h]);
                }),
                h(g),
                (this.positioning = B),
                d.each(a, d.proxy(j, this)),
                (this.positioning = C),
                this.rendered && this.tooltip[0].offsetWidth > 0 && f && this.reposition("mouse" === g.position.target ? D : this.cache.event),
                this
            );
        }),
            (x._update = function (a, b) {
                var c = this,
                    e = this.cache;
                return this.rendered && a
                    ? (d.isFunction(a) && (a = a.call(this.elements.target, e.event, this) || ""),
                      d.isFunction(a.then)
                          ? ((e.waiting = B),
                            a.then(
                                function (a) {
                                    return (e.waiting = C), c._update(a, b);
                                },
                                D,
                                function (a) {
                                    return c._update(a, b);
                                }
                            ))
                          : a === C || (!a && "" !== a)
                          ? C
                          : (a.jquery && a.length > 0 ? b.empty().append(a.css({ display: "block", visibility: "visible" })) : b.html(a),
                            this._waitForContent(b).then(function (a) {
                                c.rendered && c.tooltip[0].offsetWidth > 0 && c.reposition(e.event, !a.length);
                            })))
                    : C;
            }),
            (x._waitForContent = function (a) {
                var b = this.cache;
                return (
                    (b.waiting = B),
                    (d.fn.imagesLoaded ? a.imagesLoaded() : new d.Deferred().resolve([]))
                        .done(function () {
                            b.waiting = C;
                        })
                        .promise()
                );
            }),
            (x._updateContent = function (a, b) {
                this._update(a, this.elements.content, b);
            }),
            (x._updateTitle = function (a, b) {
                this._update(a, this.elements.title, b) === C && this._removeTitle(C);
            }),
            (x._createTitle = function () {
                var a = this.elements,
                    b = this._id + "-title";
                a.titlebar && this._removeTitle(),
                    (a.titlebar = d("<div />", { class: Q + "-titlebar " + (this.options.style.widget ? k("header") : "") })
                        .append((a.title = d("<div />", { id: b, class: Q + "-title", "aria-atomic": B })))
                        .insertBefore(a.content)
                        .delegate(".qtip-close", "mousedown keydown mouseup keyup mouseout", function (a) {
                            d(this).toggleClass("ui-state-active ui-state-focus", "down" === a.type.substr(-4));
                        })
                        .delegate(".qtip-close", "mouseover mouseout", function (a) {
                            d(this).toggleClass("ui-state-hover", "mouseover" === a.type);
                        })),
                    this.options.content.button && this._createButton();
            }),
            (x._removeTitle = function (a) {
                var b = this.elements;
                b.title && (b.titlebar.remove(), (b.titlebar = b.title = b.button = D), a !== C && this.reposition());
            }),
            (x._createPosClass = function (a) {
                return Q + "-pos-" + (a || this.options.position.my).abbrev();
            }),
            (x.reposition = function (c, e) {
                if (!this.rendered || this.positioning || this.destroyed) return this;
                this.positioning = B;
                var f,
                    g,
                    h,
                    i,
                    j = this.cache,
                    k = this.tooltip,
                    l = this.options.position,
                    m = l.target,
                    n = l.my,
                    o = l.at,
                    p = l.viewport,
                    q = l.container,
                    r = l.adjust,
                    s = r.method.split(" "),
                    t = k.outerWidth(C),
                    u = k.outerHeight(C),
                    v = 0,
                    w = 0,
                    x = k.css("position"),
                    y = { left: 0, top: 0 },
                    z = k[0].offsetWidth > 0,
                    A = c && "scroll" === c.type,
                    D = d(a),
                    E = q[0].ownerDocument,
                    F = this.mouse;
                if (d.isArray(m) && 2 === m.length) (o = { x: J, y: I }), (y = { left: m[0], top: m[1] });
                else if ("mouse" === m) (o = { x: J, y: I }), (!r.mouse || this.options.hide.distance) && j.origin && j.origin.pageX ? (c = j.origin) : !c || (c && ("resize" === c.type || "scroll" === c.type)) ? (c = j.event) : F && F.pageX && (c = F), "static" !== x && (y = q.offset()), E.body.offsetWidth !== (a.innerWidth || E.documentElement.clientWidth) && (g = d(b.body).offset()), (y = { left: c.pageX - y.left + ((g && g.left) || 0), top: c.pageY - y.top + ((g && g.top) || 0) }), r.mouse && A && F && ((y.left -= (F.scrollX || 0) - D.scrollLeft()), (y.top -= (F.scrollY || 0) - D.scrollTop()));
                else {
                    if (("event" === m ? (c && c.target && "scroll" !== c.type && "resize" !== c.type ? (j.target = d(c.target)) : c.target || (j.target = this.elements.target)) : "event" !== m && (j.target = d(m.jquery ? m : this.elements.target)), (m = j.target), (m = d(m).eq(0)), 0 === m.length)) return this;
                    m[0] === b || m[0] === a ? ((v = ba.iOS ? a.innerWidth : m.width()), (w = ba.iOS ? a.innerHeight : m.height()), m[0] === a && (y = { top: (p || m).scrollTop(), left: (p || m).scrollLeft() })) : P.imagemap && m.is("area") ? (f = P.imagemap(this, m, o, P.viewport ? s : C)) : P.svg && m && m[0].ownerSVGElement ? (f = P.svg(this, m, o, P.viewport ? s : C)) : ((v = m.outerWidth(C)), (w = m.outerHeight(C)), (y = m.offset())), f && ((v = f.width), (w = f.height), (g = f.offset), (y = f.position)), (y = this.reposition.offset(m, y, q)), ((ba.iOS > 3.1 && ba.iOS < 4.1) || (ba.iOS >= 4.3 && ba.iOS < 4.33) || (!ba.iOS && "fixed" === x)) && ((y.left -= D.scrollLeft()), (y.top -= D.scrollTop())), (!f || (f && f.adjustable !== C)) && ((y.left += o.x === L ? v : o.x === M ? v / 2 : 0), (y.top += o.y === K ? w : o.y === M ? w / 2 : 0));
                }
                return (
                    (y.left += r.x + (n.x === L ? -t : n.x === M ? -t / 2 : 0)),
                    (y.top += r.y + (n.y === K ? -u : n.y === M ? -u / 2 : 0)),
                    P.viewport ? ((h = y.adjusted = P.viewport(this, y, l, v, w, t, u)), g && h.left && (y.left += g.left), g && h.top && (y.top += g.top), h.my && (this.position.my = h.my)) : (y.adjusted = { left: 0, top: 0 }),
                    j.posClass !== (i = this._createPosClass(this.position.my)) && ((j.posClass = i), k.removeClass(j.posClass).addClass(i)),
                    this._trigger("move", [y, p.elem || p], c)
                        ? (delete y.adjusted,
                          e === C || !z || isNaN(y.left) || isNaN(y.top) || "mouse" === m || !d.isFunction(l.effect)
                              ? k.css(y)
                              : d.isFunction(l.effect) &&
                                (l.effect.call(k, this, d.extend({}, y)),
                                k.queue(function (a) {
                                    d(this).css({ opacity: "", height: "" }), ba.ie && this.style.removeAttribute("filter"), a();
                                })),
                          (this.positioning = C),
                          this)
                        : this
                );
            }),
            (x.reposition.offset = function (a, c, e) {
                function f(a, b) {
                    (c.left += b * a.scrollLeft()), (c.top += b * a.scrollTop());
                }

                if (!e[0]) return c;
                var g,
                    h,
                    i,
                    j,
                    k = d(a[0].ownerDocument),
                    l = !!ba.ie && "CSS1Compat" !== b.compatMode,
                    m = e[0];
                do "static" !== (h = d.css(m, "position")) && ("fixed" === h ? ((i = m.getBoundingClientRect()), f(k, -1)) : ((i = d(m).position()), (i.left += parseFloat(d.css(m, "borderLeftWidth")) || 0), (i.top += parseFloat(d.css(m, "borderTopWidth")) || 0)), (c.left -= i.left + (parseFloat(d.css(m, "marginLeft")) || 0)), (c.top -= i.top + (parseFloat(d.css(m, "marginTop")) || 0)), g || "hidden" === (j = d.css(m, "overflow")) || "visible" === j || (g = d(m)));
                while ((m = m.offsetParent));
                return g && (g[0] !== k[0] || l) && f(g, 1), c;
            });
        var ea = (y = x.reposition.Corner =
            function (a, b) {
                (a = ("" + a)
                    .replace(/([A-Z])/, " $1")
                    .replace(/middle/gi, M)
                    .toLowerCase()),
                    (this.x = (a.match(/left|right/i) || a.match(/center/) || ["inherit"])[0].toLowerCase()),
                    (this.y = (a.match(/top|bottom|center/i) || ["inherit"])[0].toLowerCase()),
                    (this.forceY = !!b);
                var c = a.charAt(0);
                this.precedance = "t" === c || "b" === c ? F : E;
            }).prototype;
        (ea.invert = function (a, b) {
            this[a] = this[a] === J ? L : this[a] === L ? J : b || this[a];
        }),
            (ea.string = function (a) {
                var b = this.x,
                    c = this.y,
                    d = b !== c ? ("center" === b || ("center" !== c && (this.precedance === F || this.forceY)) ? [c, b] : [b, c]) : [b];
                return a !== !1 ? d.join(" ") : d;
            }),
            (ea.abbrev = function () {
                var a = this.string(!1);
                return a[0].charAt(0) + ((a[1] && a[1].charAt(0)) || "");
            }),
            (ea.clone = function () {
                return new y(this.string(), this.forceY);
            }),
            (x.toggle = function (a, c) {
                var e = this.cache,
                    f = this.options,
                    g = this.tooltip;
                if (c) {
                    if (/over|enter/.test(c.type) && e.event && /out|leave/.test(e.event.type) && f.show.target.add(c.target).length === f.show.target.length && g.has(c.relatedTarget).length) return this;
                    e.event = d.event.fix(c);
                }
                if ((this.waiting && !a && (this.hiddenDuringWait = B), !this.rendered)) return a ? this.render(1) : this;
                if (this.destroyed || this.disabled) return this;
                var h,
                    i,
                    j,
                    k = a ? "show" : "hide",
                    l = this.options[k],
                    m = this.options.position,
                    n = this.options.content,
                    o = this.tooltip.css("width"),
                    p = this.tooltip.is(":visible"),
                    q = a || 1 === l.target.length,
                    r = !c || l.target.length < 2 || e.target[0] === c.target;
                return (
                    (typeof a).search("boolean|number") && (a = !p),
                    (h = !g.is(":animated") && p === a && r),
                    (i = h ? D : !!this._trigger(k, [90])),
                    this.destroyed
                        ? this
                        : (i !== C && a && this.focus(c),
                          !i || h
                              ? this
                              : (d.attr(g[0], "aria-hidden", !a),
                                a ? (this.mouse && (e.origin = d.event.fix(this.mouse)), d.isFunction(n.text) && this._updateContent(n.text, C), d.isFunction(n.title) && this._updateTitle(n.title, C), !A && "mouse" === m.target && m.adjust.mouse && (d(b).bind("mousemove." + Q, this._storeMouse), (A = B)), o || g.css("width", g.outerWidth(C)), this.reposition(c, arguments[2]), o || g.css("width", ""), l.solo && ("string" == typeof l.solo ? d(l.solo) : d(U, l.solo)).not(g).not(l.target).qtip("hide", new d.Event("tooltipsolo"))) : (clearTimeout(this.timers.show), delete e.origin, A && !d(U + '[tracking="true"]:visible', l.solo).not(g).length && (d(b).unbind("mousemove." + Q), (A = C)), this.blur(c)),
                                (j = d.proxy(function () {
                                    a ? (ba.ie && g[0].style.removeAttribute("filter"), g.css("overflow", ""), "string" == typeof l.autofocus && d(this.options.show.autofocus, g).focus(), this.options.show.target.trigger("qtip-" + this.id + "-inactive")) : g.css({ display: "", visibility: "", opacity: "", left: "", top: "" }), this._trigger(a ? "visible" : "hidden");
                                }, this)),
                                l.effect === C || q === C
                                    ? (g[k](), j())
                                    : d.isFunction(l.effect)
                                    ? (g.stop(1, 1),
                                      l.effect.call(g, this),
                                      g.queue("fx", function (a) {
                                          j(), a();
                                      }))
                                    : g.fadeTo(90, a ? 1 : 0, j),
                                a && l.target.trigger("qtip-" + this.id + "-inactive"),
                                this))
                );
            }),
            (x.show = function (a) {
                return this.toggle(B, a);
            }),
            (x.hide = function (a) {
                return this.toggle(C, a);
            }),
            (x.focus = function (a) {
                if (!this.rendered || this.destroyed) return this;
                var b = d(U),
                    c = this.tooltip,
                    e = parseInt(c[0].style.zIndex, 10),
                    f = w.zindex + b.length;
                return (
                    c.hasClass(Y) ||
                        (this._trigger("focus", [f], a) &&
                            (e !== f &&
                                (b.each(function () {
                                    this.style.zIndex > e && (this.style.zIndex = this.style.zIndex - 1);
                                }),
                                b.filter("." + Y).qtip("blur", a)),
                            (c.addClass(Y)[0].style.zIndex = f))),
                    this
                );
            }),
            (x.blur = function (a) {
                return !this.rendered || this.destroyed ? this : (this.tooltip.removeClass(Y), this._trigger("blur", [this.tooltip.css("zIndex")], a), this);
            }),
            (x.disable = function (a) {
                return this.destroyed ? this : ("toggle" === a ? (a = !(this.rendered ? this.tooltip.hasClass($) : this.disabled)) : "boolean" != typeof a && (a = B), this.rendered && this.tooltip.toggleClass($, a).attr("aria-disabled", a), (this.disabled = !!a), this);
            }),
            (x.enable = function () {
                return this.disable(C);
            }),
            (x._createButton = function () {
                var a = this,
                    b = this.elements,
                    c = b.tooltip,
                    e = this.options.content.button,
                    f = "string" == typeof e,
                    g = f ? e : "Close tooltip";
                b.button && b.button.remove(),
                    e.jquery ? (b.button = e) : (b.button = d("<a />", { class: "qtip-close " + (this.options.style.widget ? "" : Q + "-icon"), title: g, "aria-label": g }).prepend(d("<span />", { class: "ui-icon ui-icon-close", html: "&times;" }))),
                    b.button
                        .appendTo(b.titlebar || c)
                        .attr("role", "button")
                        .click(function (b) {
                            return c.hasClass($) || a.hide(b), C;
                        });
            }),
            (x._updateButton = function (a) {
                if (!this.rendered) return C;
                var b = this.elements.button;
                a ? this._createButton() : b.remove();
            }),
            (x._setWidget = function () {
                var a = this.options.style.widget,
                    b = this.elements,
                    c = b.tooltip,
                    d = c.hasClass($);
                c.removeClass($), ($ = a ? "ui-state-disabled" : "qtip-disabled"), c.toggleClass($, d), c.toggleClass("ui-helper-reset " + k(), a).toggleClass(X, this.options.style.def && !a), b.content && b.content.toggleClass(k("content"), a), b.titlebar && b.titlebar.toggleClass(k("header"), a), b.button && b.button.toggleClass(Q + "-icon", !a);
            }),
            (x._storeMouse = function (a) {
                return ((this.mouse = d.event.fix(a)).type = "mousemove"), this;
            }),
            (x._bind = function (a, b, c, e, f) {
                if (a && c && b.length) {
                    var g = "." + this._id + (e ? "-" + e : "");
                    return d(a).bind((b.split ? b : b.join(g + " ")) + g, d.proxy(c, f || this)), this;
                }
            }),
            (x._unbind = function (a, b) {
                return a && d(a).unbind("." + this._id + (b ? "-" + b : "")), this;
            }),
            (x._trigger = function (a, b, c) {
                var e = new d.Event("tooltip" + a);
                return (e.originalEvent = (c && d.extend({}, c)) || this.cache.event || D), (this.triggering = a), this.tooltip.trigger(e, [this].concat(b || [])), (this.triggering = C), !e.isDefaultPrevented();
            }),
            (x._bindEvents = function (a, b, c, e, f, g) {
                var h = c.filter(e).add(e.filter(c)),
                    i = [];
                h.length &&
                    (d.each(b, function (b, c) {
                        var e = d.inArray(c, a);
                        e > -1 && i.push(a.splice(e, 1)[0]);
                    }),
                    i.length &&
                        (this._bind(h, i, function (a) {
                            var b = this.rendered ? this.tooltip[0].offsetWidth > 0 : !1;
                            (b ? g : f).call(this, a);
                        }),
                        (c = c.not(h)),
                        (e = e.not(h)))),
                    this._bind(c, a, f),
                    this._bind(e, b, g);
            }),
            (x._assignInitialEvents = function (a) {
                function b(a) {
                    return this.disabled || this.destroyed
                        ? C
                        : ((this.cache.event = a && d.event.fix(a)),
                          (this.cache.target = a && d(a.target)),
                          clearTimeout(this.timers.show),
                          void (this.timers.show = l.call(
                              this,
                              function () {
                                  this.render("object" == typeof a || c.show.ready);
                              },
                              c.prerender ? 0 : c.show.delay
                          )));
                }

                var c = this.options,
                    e = c.show.target,
                    f = c.hide.target,
                    g = c.show.event ? d.trim("" + c.show.event).split(" ") : [],
                    h = c.hide.event ? d.trim("" + c.hide.event).split(" ") : [];
                this._bind(
                    this.elements.target,
                    ["remove", "removeqtip"],
                    function () {
                        this.destroy(!0);
                    },
                    "destroy"
                ),
                    /mouse(over|enter)/i.test(c.show.event) && !/mouse(out|leave)/i.test(c.hide.event) && h.push("mouseleave"),
                    this._bind(e, "mousemove", function (a) {
                        this._storeMouse(a), (this.cache.onTarget = B);
                    }),
                    this._bindEvents(g, h, e, f, b, function () {
                        return this.timers ? void clearTimeout(this.timers.show) : C;
                    }),
                    (c.show.ready || c.prerender) && b.call(this, a);
            }),
            (x._assignEvents = function () {
                var c = this,
                    e = this.options,
                    f = e.position,
                    g = this.tooltip,
                    h = e.show.target,
                    i = e.hide.target,
                    j = f.container,
                    k = f.viewport,
                    l = d(b),
                    q = d(a),
                    r = e.show.event ? d.trim("" + e.show.event).split(" ") : [],
                    s = e.hide.event ? d.trim("" + e.hide.event).split(" ") : [];
                d.each(e.events, function (a, b) {
                    c._bind(g, "toggle" === a ? ["tooltipshow", "tooltiphide"] : ["tooltip" + a], b, null, g);
                }),
                    /mouse(out|leave)/i.test(e.hide.event) &&
                        "window" === e.hide.leave &&
                        this._bind(l, ["mouseout", "blur"], function (a) {
                            /select|option/.test(a.target.nodeName) || a.relatedTarget || this.hide(a);
                        }),
                    e.hide.fixed
                        ? (i = i.add(g.addClass(W)))
                        : /mouse(over|enter)/i.test(e.show.event) &&
                          this._bind(i, "mouseleave", function () {
                              clearTimeout(this.timers.show);
                          }),
                    ("" + e.hide.event).indexOf("unfocus") > -1 &&
                        this._bind(j.closest("html"), ["mousedown", "touchstart"], function (a) {
                            var b = d(a.target),
                                c = this.rendered && !this.tooltip.hasClass($) && this.tooltip[0].offsetWidth > 0,
                                e = b.parents(U).filter(this.tooltip[0]).length > 0;
                            b[0] === this.target[0] || b[0] === this.tooltip[0] || e || this.target.has(b[0]).length || !c || this.hide(a);
                        }),
                    "number" == typeof e.hide.inactive && (this._bind(h, "qtip-" + this.id + "-inactive", o, "inactive"), this._bind(i.add(g), w.inactiveEvents, o)),
                    this._bindEvents(r, s, h, i, m, n),
                    this._bind(h.add(g), "mousemove", function (a) {
                        if ("number" == typeof e.hide.distance) {
                            var b = this.cache.origin || {},
                                c = this.options.hide.distance,
                                d = Math.abs;
                            (d(a.pageX - b.pageX) >= c || d(a.pageY - b.pageY) >= c) && this.hide(a);
                        }
                        this._storeMouse(a);
                    }),
                    "mouse" === f.target &&
                        f.adjust.mouse &&
                        (e.hide.event &&
                            this._bind(h, ["mouseenter", "mouseleave"], function (a) {
                                return this.cache ? void (this.cache.onTarget = "mouseenter" === a.type) : C;
                            }),
                        this._bind(l, "mousemove", function (a) {
                            this.rendered && this.cache.onTarget && !this.tooltip.hasClass($) && this.tooltip[0].offsetWidth > 0 && this.reposition(a);
                        })),
                    (f.adjust.resize || k.length) && this._bind(d.event.special.resize ? k : q, "resize", p),
                    f.adjust.scroll && this._bind(q.add(f.container), "scroll", p);
            }),
            (x._unassignEvents = function () {
                var c = this.options,
                    e = c.show.target,
                    f = c.hide.target,
                    g = d.grep([this.elements.target[0], this.rendered && this.tooltip[0], c.position.container[0], c.position.viewport[0], c.position.container.closest("html")[0], a, b], function (a) {
                        return "object" == typeof a;
                    });
                e && e.toArray && (g = g.concat(e.toArray())), f && f.toArray && (g = g.concat(f.toArray())), this._unbind(g)._unbind(g, "destroy")._unbind(g, "inactive");
            }),
            d(function () {
                q(U, ["mouseenter", "mouseleave"], function (a) {
                    var b = "mouseenter" === a.type,
                        c = d(a.currentTarget),
                        e = d(a.relatedTarget || a.target),
                        f = this.options;
                    b ? (this.focus(a), c.hasClass(W) && !c.hasClass($) && clearTimeout(this.timers.hide)) : "mouse" === f.position.target && f.position.adjust.mouse && f.hide.event && f.show.target && !e.closest(f.show.target[0]).length && this.hide(a), c.toggleClass(Z, b);
                }),
                    q("[" + S + "]", V, o);
            }),
            (w = d.fn.qtip =
                function (a, b, e) {
                    var f = ("" + a).toLowerCase(),
                        g = D,
                        i = d.makeArray(arguments).slice(1),
                        j = i[i.length - 1],
                        k = this[0] ? d.data(this[0], Q) : D;
                    return (!arguments.length && k) || "api" === f
                        ? k
                        : "string" == typeof a
                        ? (this.each(function () {
                              var a = d.data(this, Q);
                              if (!a) return B;
                              if ((j && j.timeStamp && (a.cache.event = j), !b || ("option" !== f && "options" !== f))) a[f] && a[f].apply(a, i);
                              else {
                                  if (e === c && !d.isPlainObject(b)) return (g = a.get(b)), C;
                                  a.set(b, e);
                              }
                          }),
                          g !== D ? g : this)
                        : "object" != typeof a && arguments.length
                        ? void 0
                        : ((k = h(d.extend(B, {}, a))),
                          this.each(function (a) {
                              var b, c;
                              return (
                                  (c = d.isArray(k.id) ? k.id[a] : k.id),
                                  (c = !c || c === C || c.length < 1 || w.api[c] ? w.nextid++ : c),
                                  (b = r(d(this), c, k)),
                                  b === C
                                      ? B
                                      : ((w.api[c] = b),
                                        d.each(P, function () {
                                            "initialize" === this.initialize && this(b);
                                        }),
                                        void b._assignInitialEvents(j))
                              );
                          }));
                }),
            (d.qtip = e),
            (w.api = {}),
            d.each(
                {
                    attr: function (a, b) {
                        if (this.length) {
                            var c = this[0],
                                e = "title",
                                f = d.data(c, "qtip");
                            if (a === e && f && f.options && "object" == typeof f && "object" == typeof f.options && f.options.suppress) return arguments.length < 2 ? d.attr(c, aa) : (f && f.options.content.attr === e && f.cache.attr && f.set("content.text", b), this.attr(aa, b));
                        }
                        return d.fn["attr" + _].apply(this, arguments);
                    },
                    clone: function (a) {
                        var b = d.fn["clone" + _].apply(this, arguments);
                        return (
                            a ||
                                b
                                    .filter("[" + aa + "]")
                                    .attr("title", function () {
                                        return d.attr(this, aa);
                                    })
                                    .removeAttr(aa),
                            b
                        );
                    },
                },
                function (a, b) {
                    if (!b || d.fn[a + _]) return B;
                    var c = (d.fn[a + _] = d.fn[a]);
                    d.fn[a] = function () {
                        return b.apply(this, arguments) || c.apply(this, arguments);
                    };
                }
            ),
            d.ui ||
                ((d["cleanData" + _] = d.cleanData),
                (d.cleanData = function (a) {
                    for (var b, c = 0; (b = d(a[c])).length; c++)
                        if (b.attr(R))
                            try {
                                b.triggerHandler("removeqtip");
                            } catch (e) {}
                    d["cleanData" + _].apply(this, arguments);
                })),
            (w.version = "3.0.3"),
            (w.nextid = 0),
            (w.inactiveEvents = V),
            (w.zindex = 1e6),
            (w.defaults = {
                prerender: C,
                id: C,
                overwrite: B,
                suppress: B,
                content: { text: B, attr: "title", title: C, button: C },
                position: {
                    my: "top left",
                    at: "bottom right",
                    target: C,
                    container: C,
                    viewport: C,
                    adjust: { x: 0, y: 0, mouse: B, scroll: B, resize: B, method: "flipinvert flipinvert" },
                    effect: function (a, b) {
                        d(this).animate(b, { duration: 200, queue: C });
                    },
                },
                show: { target: C, event: "mouseenter", effect: B, delay: 90, solo: C, ready: C, autofocus: C },
                hide: { target: C, event: "mouseleave", effect: B, delay: 0, fixed: C, inactive: C, leave: "window", distance: C },
                style: { classes: "", widget: C, width: C, height: C, def: B },
                events: { render: D, move: D, show: D, hide: D, toggle: D, visible: D, hidden: D, focus: D, blur: D },
            });
        var fa,
            ga,
            ha,
            ia,
            ja,
            ka = "margin",
            la = "border",
            ma = "color",
            na = "background-color",
            oa = "transparent",
            pa = " !important",
            qa = !!b.createElement("canvas").getContext,
            ra = /rgba?\(0, 0, 0(, 0)?\)|transparent|#123456/i,
            sa = {},
            ta = ["Webkit", "O", "Moz", "ms"];
        qa
            ? ((ia = a.devicePixelRatio || 1),
              (ja = (function () {
                  var a = b.createElement("canvas").getContext("2d");
                  return a.backingStorePixelRatio || a.webkitBackingStorePixelRatio || a.mozBackingStorePixelRatio || a.msBackingStorePixelRatio || a.oBackingStorePixelRatio || 1;
              })()),
              (ha = ia / ja))
            : (ga = function (a, b, c) {
                  return "<qtipvml:" + a + ' xmlns="urn:schemas-microsoft.com:vml" class="qtip-vml" ' + (b || "") + ' style="behavior: url(#default#VML); ' + (c || "") + '" />';
              }),
            d.extend(v.prototype, {
                init: function (a) {
                    var b, c;
                    (c = this.element = a.elements.tip = d("<div />", { class: Q + "-tip" }).prependTo(a.tooltip)),
                        qa
                            ? ((b = d("<canvas />").appendTo(this.element)[0].getContext("2d")), (b.lineJoin = "miter"), (b.miterLimit = 1e5), b.save())
                            : ((b = ga("shape", 'coordorigin="0,0"', "position:absolute;")),
                              this.element.html(b + b),
                              a._bind(
                                  d("*", c).add(c),
                                  ["click", "mousedown"],
                                  function (a) {
                                      a.stopPropagation();
                                  },
                                  this._ns
                              )),
                        a._bind(a.tooltip, "tooltipmove", this.reposition, this._ns, this),
                        this.create();
                },
                _swapDimensions: function () {
                    (this.size[0] = this.options.height), (this.size[1] = this.options.width);
                },
                _resetDimensions: function () {
                    (this.size[0] = this.options.width), (this.size[1] = this.options.height);
                },
                _useTitle: function (a) {
                    var b = this.qtip.elements.titlebar;
                    return b && (a.y === I || (a.y === M && this.element.position().top + this.size[1] / 2 + this.options.offset < b.outerHeight(B)));
                },
                _parseCorner: function (a) {
                    var b = this.qtip.options.position.my;
                    return a === C || b === C ? (a = C) : a === B ? (a = new y(b.string())) : a.string || ((a = new y(a)), (a.fixed = B)), a;
                },
                _parseWidth: function (a, b, c) {
                    var d = this.qtip.elements,
                        e = la + s(b) + "Width";
                    return (c ? u(c, e) : u(d.content, e) || u((this._useTitle(a) && d.titlebar) || d.content, e) || u(d.tooltip, e)) || 0;
                },
                _parseRadius: function (a) {
                    var b = this.qtip.elements,
                        c = la + s(a.y) + s(a.x) + "Radius";
                    return ba.ie < 9 ? 0 : u((this._useTitle(a) && b.titlebar) || b.content, c) || u(b.tooltip, c) || 0;
                },
                _invalidColour: function (a, b, c) {
                    var d = a.css(b);
                    return !d || (c && d === a.css(c)) || ra.test(d) ? C : d;
                },
                _parseColours: function (a) {
                    var b = this.qtip.elements,
                        c = this.element.css("cssText", ""),
                        e = la + s(a[a.precedance]) + s(ma),
                        f = (this._useTitle(a) && b.titlebar) || b.content,
                        g = this._invalidColour,
                        h = [];
                    return (
                        (h[0] = g(c, na) || g(f, na) || g(b.content, na) || g(b.tooltip, na) || c.css(na)),
                        (h[1] = g(c, e, ma) || g(f, e, ma) || g(b.content, e, ma) || g(b.tooltip, e, ma) || b.tooltip.css(e)),
                        d("*", c)
                            .add(c)
                            .css("cssText", na + ":" + oa + ";" + la + ":0" + pa + ";"),
                        h
                    );
                },
                _calculateSize: function (a) {
                    var b,
                        c,
                        d,
                        e = a.precedance === F,
                        f = this.options.width,
                        g = this.options.height,
                        h = "c" === a.abbrev(),
                        i = (e ? f : g) * (h ? 0.5 : 1),
                        j = Math.pow,
                        k = Math.round,
                        l = Math.sqrt(j(i, 2) + j(g, 2)),
                        m = [(this.border / i) * l, (this.border / g) * l];
                    return (m[2] = Math.sqrt(j(m[0], 2) - j(this.border, 2))), (m[3] = Math.sqrt(j(m[1], 2) - j(this.border, 2))), (b = l + m[2] + m[3] + (h ? 0 : m[0])), (c = b / l), (d = [k(c * f), k(c * g)]), e ? d : d.reverse();
                },
                _calculateTip: function (a, b, c) {
                    (c = c || 1), (b = b || this.size);
                    var d = b[0] * c,
                        e = b[1] * c,
                        f = Math.ceil(d / 2),
                        g = Math.ceil(e / 2),
                        h = { br: [0, 0, d, e, d, 0], bl: [0, 0, d, 0, 0, e], tr: [0, e, d, 0, d, e], tl: [0, 0, 0, e, d, e], tc: [0, e, f, 0, d, e], bc: [0, 0, d, 0, f, e], rc: [0, 0, d, g, 0, e], lc: [d, 0, d, e, 0, g] };
                    return (h.lt = h.br), (h.rt = h.bl), (h.lb = h.tr), (h.rb = h.tl), h[a.abbrev()];
                },
                _drawCoords: function (a, b) {
                    a.beginPath(), a.moveTo(b[0], b[1]), a.lineTo(b[2], b[3]), a.lineTo(b[4], b[5]), a.closePath();
                },
                create: function () {
                    var a = (this.corner = (qa || ba.ie) && this._parseCorner(this.options.corner));
                    return (this.enabled = !!this.corner && "c" !== this.corner.abbrev()), this.enabled && ((this.qtip.cache.corner = a.clone()), this.update()), this.element.toggle(this.enabled), this.corner;
                },
                update: function (b, c) {
                    if (!this.enabled) return this;
                    var e,
                        f,
                        g,
                        h,
                        i,
                        j,
                        k,
                        l,
                        m = this.qtip.elements,
                        n = this.element,
                        o = n.children(),
                        p = this.options,
                        q = this.size,
                        r = p.mimic,
                        s = Math.round;
                    b || (b = this.qtip.cache.corner || this.corner),
                        r === C ? (r = b) : ((r = new y(r)), (r.precedance = b.precedance), "inherit" === r.x ? (r.x = b.x) : "inherit" === r.y ? (r.y = b.y) : r.x === r.y && (r[b.precedance] = b[b.precedance])),
                        (f = r.precedance),
                        b.precedance === E ? this._swapDimensions() : this._resetDimensions(),
                        (e = this.color = this._parseColours(b)),
                        e[1] !== oa ? ((l = this.border = this._parseWidth(b, b[b.precedance])), p.border && 1 > l && !ra.test(e[1]) && (e[0] = e[1]), (this.border = l = p.border !== B ? p.border : l)) : (this.border = l = 0),
                        (k = this.size = this._calculateSize(b)),
                        n.css({
                            width: k[0],
                            height: k[1],
                            lineHeight: k[1] + "px",
                        }),
                        (j = b.precedance === F ? [s(r.x === J ? l : r.x === L ? k[0] - q[0] - l : (k[0] - q[0]) / 2), s(r.y === I ? k[1] - q[1] : 0)] : [s(r.x === J ? k[0] - q[0] : 0), s(r.y === I ? l : r.y === K ? k[1] - q[1] - l : (k[1] - q[1]) / 2)]),
                        qa
                            ? ((g = o[0].getContext("2d")), g.restore(), g.save(), g.clearRect(0, 0, 6e3, 6e3), (h = this._calculateTip(r, q, ha)), (i = this._calculateTip(r, this.size, ha)), o.attr(G, k[0] * ha).attr(H, k[1] * ha), o.css(G, k[0]).css(H, k[1]), this._drawCoords(g, i), (g.fillStyle = e[1]), g.fill(), g.translate(j[0] * ha, j[1] * ha), this._drawCoords(g, h), (g.fillStyle = e[0]), g.fill())
                            : ((h = this._calculateTip(r)),
                              (h = "m" + h[0] + "," + h[1] + " l" + h[2] + "," + h[3] + " " + h[4] + "," + h[5] + " xe"),
                              (j[2] = l && /^(r|b)/i.test(b.string()) ? (8 === ba.ie ? 2 : 1) : 0),
                              o
                                  .css({
                                      coordsize: k[0] + l + " " + k[1] + l,
                                      antialias: "" + (r.string().indexOf(M) > -1),
                                      left: j[0] - j[2] * Number(f === E),
                                      top: j[1] - j[2] * Number(f === F),
                                      width: k[0] + l,
                                      height: k[1] + l,
                                  })
                                  .each(function (a) {
                                      var b = d(this);
                                      b[b.prop ? "prop" : "attr"]({ coordsize: k[0] + l + " " + k[1] + l, path: h, fillcolor: e[0], filled: !!a, stroked: !a }).toggle(!(!l && !a)), !a && b.html(ga("stroke", 'weight="' + 2 * l + 'px" color="' + e[1] + '" miterlimit="1000" joinstyle="miter"'));
                                  })),
                        a.opera &&
                            setTimeout(function () {
                                m.tip.css({ display: "inline-block", visibility: "visible" });
                            }, 1),
                        c !== C && this.calculate(b, k);
                },
                calculate: function (a, b) {
                    if (!this.enabled) return C;
                    var c,
                        e,
                        f = this,
                        g = this.qtip.elements,
                        h = this.element,
                        i = this.options.offset,
                        j = {};
                    return (
                        (a = a || this.corner),
                        (c = a.precedance),
                        (b = b || this._calculateSize(a)),
                        (e = [a.x, a.y]),
                        c === E && e.reverse(),
                        d.each(e, function (d, e) {
                            var h, k, l;
                            e === M ? ((h = c === F ? J : I), (j[h] = "50%"), (j[ka + "-" + h] = -Math.round(b[c === F ? 0 : 1] / 2) + i)) : ((h = f._parseWidth(a, e, g.tooltip)), (k = f._parseWidth(a, e, g.content)), (l = f._parseRadius(a)), (j[e] = Math.max(-f.border, d ? k : i + (l > h ? l : -h))));
                        }),
                        (j[a[c]] -= b[c === E ? 0 : 1]),
                        h.css({ margin: "", top: "", bottom: "", left: "", right: "" }).css(j),
                        j
                    );
                },
                reposition: function (a, b, d) {
                    function e(a, b, c, d, e) {
                        a === O && j.precedance === b && k[d] && j[c] !== M ? (j.precedance = j.precedance === E ? F : E) : a !== O && k[d] && (j[b] = j[b] === M ? (k[d] > 0 ? d : e) : j[b] === d ? e : d);
                    }

                    function f(a, b, e) {
                        j[a] === M ? (p[ka + "-" + b] = o[a] = g[ka + "-" + b] - k[b]) : ((h = g[e] !== c ? [k[b], -g[b]] : [-k[b], g[b]]), (o[a] = Math.max(h[0], h[1])) > h[0] && ((d[b] -= k[b]), (o[b] = C)), (p[g[e] !== c ? e : b] = o[a]));
                    }

                    if (this.enabled) {
                        var g,
                            h,
                            i = b.cache,
                            j = this.corner.clone(),
                            k = d.adjusted,
                            l = b.options.position.adjust.method.split(" "),
                            m = l[0],
                            n = l[1] || l[0],
                            o = { left: C, top: C, x: 0, y: 0 },
                            p = {};
                        this.corner.fixed !== B && (e(m, E, F, J, L), e(n, F, E, I, K), (j.string() === i.corner.string() && i.cornerTop === k.top && i.cornerLeft === k.left) || this.update(j, C)), (g = this.calculate(j)), g.right !== c && (g.left = -g.right), g.bottom !== c && (g.top = -g.bottom), (g.user = this.offset), (o.left = m === O && !!k.left), o.left && f(E, J, L), (o.top = n === O && !!k.top), o.top && f(F, I, K), this.element.css(p).toggle(!((o.x && o.y) || (j.x === M && o.y) || (j.y === M && o.x))), (d.left -= g.left.charAt ? g.user : m !== O || o.top || (!o.left && !o.top) ? g.left + this.border : 0), (d.top -= g.top.charAt ? g.user : n !== O || o.left || (!o.left && !o.top) ? g.top + this.border : 0), (i.cornerLeft = k.left), (i.cornerTop = k.top), (i.corner = j.clone());
                    }
                },
                destroy: function () {
                    this.qtip._unbind(this.qtip.tooltip, this._ns), this.qtip.elements.tip && this.qtip.elements.tip.find("*").remove().end().remove();
                },
            }),
            (fa = P.tip =
                function (a) {
                    return new v(a, a.options.style.tip);
                }),
            (fa.initialize = "render"),
            (fa.sanitize = function (a) {
                if (a.style && "tip" in a.style) {
                    var b = a.style.tip;
                    "object" != typeof b && (b = a.style.tip = { corner: b }), /string|boolean/i.test(typeof b.corner) || (b.corner = B);
                }
            }),
            (z.tip = {
                "^position.my|style.tip.(corner|mimic|border)$": function () {
                    this.create(), this.qtip.reposition();
                },
                "^style.tip.(height|width)$": function (a) {
                    (this.size = [a.width, a.height]), this.update(), this.qtip.reposition();
                },
                "^content.title|style.(classes|widget)$": function () {
                    this.update();
                },
            }),
            d.extend(B, w.defaults, { style: { tip: { corner: B, mimic: C, width: 6, height: 6, border: B, offset: 0 } } }),
            (P.viewport = function (c, d, e, f, g, h, i) {
                function j(a, b, c, e, f, g, h, i, j) {
                    var k = d[f],
                        s = u[a],
                        t = v[a],
                        w = c === O,
                        x = s === f ? j : s === g ? -j : -j / 2,
                        y = t === f ? i : t === g ? -i : -i / 2,
                        z = q[f] + r[f] - (n ? 0 : m[f]),
                        A = z - k,
                        B = k + j - (h === G ? o : p) - z,
                        C = x - (u.precedance === a || s === u[b] ? y : 0) - (t === M ? i / 2 : 0);
                    return w ? ((C = (s === f ? 1 : -1) * x), (d[f] += A > 0 ? A : B > 0 ? -B : 0), (d[f] = Math.max(-m[f] + r[f], k - C, Math.min(Math.max(-m[f] + r[f] + (h === G ? o : p), k + C), d[f], "center" === s ? k - x : 1e9)))) : ((e *= c === N ? 2 : 0), A > 0 && (s !== f || B > 0) ? ((d[f] -= C + e), l.invert(a, f)) : B > 0 && (s !== g || A > 0) && ((d[f] -= (s === M ? -C : C) + e), l.invert(a, g)), d[f] < q[f] && -d[f] > B && ((d[f] = k), (l = u.clone()))), d[f] - k;
                }

                var k,
                    l,
                    m,
                    n,
                    o,
                    p,
                    q,
                    r,
                    s = e.target,
                    t = c.elements.tooltip,
                    u = e.my,
                    v = e.at,
                    w = e.adjust,
                    x = w.method.split(" "),
                    y = x[0],
                    z = x[1] || x[0],
                    A = e.viewport,
                    B = e.container,
                    D = { left: 0, top: 0 };
                return A.jquery && s[0] !== a && s[0] !== b.body && "none" !== w.method ? ((m = B.offset() || D), (n = "static" === B.css("position")), (k = "fixed" === t.css("position")), (o = A[0] === a ? A.width() : A.outerWidth(C)), (p = A[0] === a ? A.height() : A.outerHeight(C)), (q = { left: k ? 0 : A.scrollLeft(), top: k ? 0 : A.scrollTop() }), (r = A.offset() || D), ("shift" === y && "shift" === z) || (l = u.clone()), (D = { left: "none" !== y ? j(E, F, y, w.x, J, L, G, f, h) : 0, top: "none" !== z ? j(F, E, z, w.y, I, K, H, g, i) : 0, my: l })) : D;
            });
    });
})(window, document);

/* caret v1.3.3 | https://github.com/accursoft/caret | Copyright (c) 2009 Gideon Sireling. Released under the BSD3 license. */
!(function (e) {
    e.fn.caret = function (e) {
        var t = this[0],
            n = "true" === t.contentEditable;
        if (0 == arguments.length) {
            if (window.getSelection) {
                if (n) {
                    t.focus();
                    var o = window.getSelection().getRangeAt(0),
                        r = o.cloneRange();
                    return r.selectNodeContents(t), r.setEnd(o.endContainer, o.endOffset), r.toString().length;
                }
                return t.selectionStart;
            }
            if (document.selection) {
                if ((t.focus(), n)) {
                    var o = document.selection.createRange(),
                        r = document.body.createTextRange();
                    return r.moveToElementText(t), r.setEndPoint("EndToEnd", o), r.text.length;
                }
                var e = 0,
                    c = t.createTextRange(),
                    r = document.selection.createRange().duplicate(),
                    a = r.getBookmark();
                for (c.moveToBookmark(a); 0 !== c.moveStart("character", -1); ) e++;
                return e;
            }
            return t.selectionStart ? t.selectionStart : 0;
        }
        if ((-1 == e && (e = this[n ? "text" : "val"]().length), window.getSelection)) n ? (t.focus(), window.getSelection().collapse(t.firstChild, e)) : t.setSelectionRange(e, e);
        else if (document.body.createTextRange)
            if (n) {
                var c = document.body.createTextRange();
                c.moveToElementText(t), c.moveStart("character", e), c.collapse(!0), c.select();
            } else {
                var c = t.createTextRange();
                c.move("character", e), c.select();
            }
        return n || t.focus(), e;
    };
})(jQuery);

/* jQuery tagEditor v1.0.21 | https://github.com/Pixabay/jQuery-tagEditor | Copyright (c) 2013 Pixabay. Licensed under the MIT license. */
!(function (t) {
    (t.fn.tagEditorInput = function () {
        var e = " ",
            i = t(this),
            a = parseInt(i.css("fontSize")),
            r = t("<span/>").css({ position: "absolute", top: -9999, left: -9999, width: "auto", fontSize: i.css("fontSize"), fontFamily: i.css("fontFamily"), fontWeight: i.css("fontWeight"), letterSpacing: i.css("letterSpacing"), whiteSpace: "nowrap" }),
            l = function () {
                if (e !== (e = i.val())) {
                    r.text(e);
                    var t = r.width() + a;
                    20 > t && (t = 20), t != i.width() && i.width(t);
                }
            };
        return r.insertAfter(i), i.bind("keyup keydown focus", l);
    }),
        (t.fn.tagEditor = function (e, a, r) {
            function l(t) {
                return t.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;").replace(/'/g, "&#39;");
            }
            var n,
                o = t.extend({}, t.fn.tagEditor.defaults, e),
                c = this;
            if (((o.dregex = new RegExp("[" + o.delimiter.replace("-", "-") + "]", "g")), "string" == typeof e)) {
                var s = [];
                return (
                    c.each(function () {
                        var i = t(this),
                            l = i.data("options"),
                            n = i.next(".tag-editor");
                        if ("getTags" == e) s.push({ field: i[0], editor: n, tags: n.data("tags") });
                        else if ("addTag" == e) {
                            if (l.maxTags && n.data("tags").length >= l.maxTags) return !1;
                            t('<li><div class="tag-editor-spacer">&nbsp;' + l.delimiter[0] + '</div><div class="tag-editor-tag"></div><div class="tag-editor-delete"><i></i></div></li>')
                                .appendTo(n)
                                .find(".tag-editor-tag")
                                .html('<input type="text" maxlength="' + l.maxLength + '">')
                                .addClass("active")
                                .find("input")
                                .val(a)
                                .blur(),
                                r ? t(".placeholder", n).remove() : n.click();
                        } else
                            "removeTag" == e
                                ? (t(".tag-editor-tag", n)
                                      .filter(function () {
                                          return t(this).text() == a;
                                      })
                                      .closest("li")
                                      .find(".tag-editor-delete")
                                      .click(),
                                  r || n.click())
                                : "destroy" == e && i.removeClass("tag-editor-hidden-src").removeData("options").off("focus.tag-editor").next(".tag-editor").remove();
                    }),
                    "getTags" == e ? s : this
                );
            }
            return (
                window.getSelection &&
                    t(document)
                        .off("keydown.tag-editor")
                        .on("keydown.tag-editor", function (e) {
                            if (8 == e.which || 46 == e.which || (e.ctrlKey && 88 == e.which)) {
                                try {
                                    var a = getSelection(),
                                        r = "INPUT" != document.activeElement.tagName ? t(a.getRangeAt(0).startContainer.parentNode).closest(".tag-editor") : 0;
                                } catch (e) {
                                    r = 0;
                                }
                                if (a.rangeCount > 0 && r && r.length) {
                                    var l = [],
                                        n = a.toString().split(r.prev().data("options").dregex);
                                    for (i = 0; i < n.length; i++) {
                                        var o = t.trim(n[i]);
                                        o && l.push(o);
                                    }
                                    return (
                                        t(".tag-editor-tag", r).each(function () {
                                            ~t.inArray(t(this).text(), l) && t(this).closest("li").find(".tag-editor-delete").click();
                                        }),
                                        !1
                                    );
                                }
                            }
                        }),
                c.each(function () {
                    function e() {
                        !o.placeholder || c.length || t(".deleted, .placeholder, input", s).length || s.append('<li class="placeholder"><div>' + o.placeholder + "</div></li>");
                    }
                    function i(i) {
                        var a = c.toString();
                        (c = t(".tag-editor-tag:not(.deleted)", s)
                            .map(function (e, i) {
                                var a = t.trim(t(this).hasClass("active") ? t(this).find("input").val() : t(i).text());
                                return a ? a : void 0;
                            })
                            .get()),
                            s.data("tags", c),
                            r.val(c.join(o.delimiter[0])),
                            i || (a != c.toString() && o.onChange(r, s, c)),
                            e();
                    }
                    function a(e) {
                        for (var a, n = e.closest("li"), d = e.val().replace(/ +/, " ").split(o.dregex), g = e.data("old_tag"), f = c.slice(0), h = !1, u = 0; u < d.length; u++)
                            if (
                                ((v = t.trim(d[u]).slice(0, o.maxLength)),
                                o.forceLowercase && (v = v.toLowerCase()),
                                (a = o.beforeTagSave(r, s, f, g, v)),
                                (v = a || v),
                                a !== !1 &&
                                    v &&
                                    (o.removeDuplicates &&
                                        ~t.inArray(v, f) &&
                                        t(".tag-editor-tag", s).each(function () {
                                            t(this).text() == v && t(this).closest("li").remove();
                                        }),
                                    f.push(v),
                                    n.before('<li><div class="tag-editor-spacer">&nbsp;' + o.delimiter[0] + '</div><div class="tag-editor-tag">' + l(v) + '</div><div class="tag-editor-delete"><i></i></div></li>'),
                                    o.maxTags && f.length >= o.maxTags))
                            ) {
                                h = !0;
                                break;
                            }
                        e.attr("maxlength", o.maxLength).removeData("old_tag").val(""), h ? e.blur() : e.focus(), i();
                    }
                    var r = t(this),
                        c = [],
                        s = t("<ul " + (o.clickDelete ? 'oncontextmenu="return false;" ' : "") + 'class="tag-editor"></ul>').insertAfter(r);
                    r
                        .addClass("tag-editor-hidden-src")
                        .data("options", o)
                        .on("focus.tag-editor", function () {
                            s.click();
                        }),
                        s.append('<li style="width:1px">&nbsp;</li>');
                    var d = '<li><div class="tag-editor-spacer">&nbsp;' + o.delimiter[0] + '</div><div class="tag-editor-tag"></div><div class="tag-editor-delete"><i></i></div></li>';
                    s.click(function (e, i) {
                        var a,
                            r,
                            l = 99999;
                        if (!window.getSelection || "" == getSelection())
                            return o.maxTags && s.data("tags").length >= o.maxTags
                                ? (s.find("input").blur(), !1)
                                : ((n = !0),
                                  t("input:focus", s).blur(),
                                  n
                                      ? ((n = !0),
                                        t(".placeholder", s).remove(),
                                        i && i.length
                                            ? (r = "before")
                                            : t(".tag-editor-tag", s).each(function () {
                                                  var n = t(this),
                                                      o = n.offset(),
                                                      c = o.left,
                                                      s = o.top;
                                                  e.pageY >= s && e.pageY <= s + n.height() && (e.pageX < c ? ((r = "before"), (a = c - e.pageX)) : ((r = "after"), (a = e.pageX - c - n.width())), l > a && ((l = a), (i = n)));
                                              }),
                                        "before" == r ? t(d).insertBefore(i.closest("li")).find(".tag-editor-tag").click() : "after" == r ? t(d).insertAfter(i.closest("li")).find(".tag-editor-tag").click() : t(d).appendTo(s).find(".tag-editor-tag").click(),
                                        !1)
                                      : !1);
                    }),
                        s.on("click", ".tag-editor-delete", function () {
                            if (t(this).prev().hasClass("active")) return t(this).closest("li").find("input").caret(-1), !1;
                            var a = t(this).closest("li"),
                                l = a.find(".tag-editor-tag");
                            return o.beforeTagDelete(r, s, c, l.text()) === !1
                                ? !1
                                : (l.addClass("deleted").animate({ width: 0 }, o.animateDelete, function () {
                                      a.remove(), e();
                                  }),
                                  i(),
                                  !1);
                        }),
                        o.clickDelete &&
                            s.on("mousedown", ".tag-editor-tag", function (a) {
                                if (a.ctrlKey || a.which > 1) {
                                    var l = t(this).closest("li"),
                                        n = l.find(".tag-editor-tag");
                                    return o.beforeTagDelete(r, s, c, n.text()) === !1
                                        ? !1
                                        : (n.addClass("deleted").animate({ width: 0 }, o.animateDelete, function () {
                                              l.remove(), e();
                                          }),
                                          i(),
                                          !1);
                                }
                            }),
                        s.on("click", ".tag-editor-tag", function (e) {
                            if (o.clickDelete && (e.ctrlKey || e.which > 1)) return !1;
                            if (!t(this).hasClass("active")) {
                                var i = t(this).text(),
                                    a = Math.abs((t(this).offset().left - e.pageX) / t(this).width()),
                                    r = parseInt(i.length * a),
                                    n = t(this)
                                        .html('<input type="text" maxlength="' + o.maxLength + '" value="' + l(i) + '">')
                                        .addClass("active")
                                        .find("input");
                                if ((n.data("old_tag", i).tagEditorInput().focus().caret(r), o.autocomplete)) {
                                    var c = t.extend({}, o.autocomplete),
                                        d = "select" in c ? o.autocomplete.select : "";
                                    (c.select = function (e, i) {
                                        d && d(e, i),
                                            setTimeout(function () {
                                                s.trigger("click", [t(".active", s).find("input").closest("li").next("li").find(".tag-editor-tag")]);
                                            }, 20);
                                    }),
                                        n.autocomplete(c);
                                }
                            }
                            return !1;
                        }),
                        s.on("blur", "input", function (d) {
                            d.stopPropagation();
                            var g = t(this),
                                f = g.data("old_tag"),
                                h = t.trim(g.val().replace(/ +/, " ").replace(o.dregex, o.delimiter[0]));
                            if (h) {
                                if (h.indexOf(o.delimiter[0]) >= 0) return void a(g);
                                if (h != f)
                                    if ((o.forceLowercase && (h = h.toLowerCase()), (cb_val = o.beforeTagSave(r, s, c, f, h)), (h = cb_val || h), cb_val === !1)) {
                                        if (f) return g.val(f).focus(), (n = !1), void i();
                                        try {
                                            g.closest("li").remove();
                                        } catch (d) {}
                                        f && i();
                                    } else
                                        o.removeDuplicates &&
                                            t(".tag-editor-tag:not(.active)", s).each(function () {
                                                t(this).text() == h && t(this).closest("li").remove();
                                            });
                            } else {
                                if (f && o.beforeTagDelete(r, s, c, f) === !1) return g.val(f).focus(), (n = !1), void i();
                                try {
                                    g.closest("li").remove();
                                } catch (d) {}
                                f && i();
                            }
                            g.parent().html(l(h)).removeClass("active"), h != f && i(), e();
                        });
                    var g;
                    s.on("paste", "input", function () {
                        t(this).removeAttr("maxlength"),
                            (g = t(this)),
                            setTimeout(function () {
                                a(g);
                            }, 30);
                    });
                    var f;
                    s.on("keypress", "input", function (e) {
                        o.delimiter.indexOf(String.fromCharCode(e.which)) >= 0 &&
                            ((f = t(this)),
                            setTimeout(function () {
                                a(f);
                            }, 20));
                    }),
                        s.on("keydown", "input", function (e) {
                            var i = t(this);
                            if (((37 == e.which || (!o.autocomplete && 38 == e.which)) && !i.caret()) || (8 == e.which && !i.val())) {
                                var a = i.closest("li").prev("li").find(".tag-editor-tag");
                                return a.length ? a.click().find("input").caret(-1) : !i.val() || (o.maxTags && s.data("tags").length >= o.maxTags) || t(d).insertBefore(i.closest("li")).find(".tag-editor-tag").click(), !1;
                            }
                            if ((39 == e.which || (!o.autocomplete && 40 == e.which)) && i.caret() == i.val().length) {
                                var l = i.closest("li").next("li").find(".tag-editor-tag");
                                return l.length ? l.click().find("input").caret(0) : i.val() && s.click(), !1;
                            }
                            if (9 == e.which) {
                                if (e.shiftKey) {
                                    var a = i.closest("li").prev("li").find(".tag-editor-tag");
                                    if (a.length) a.click().find("input").caret(0);
                                    else {
                                        if (!i.val() || (o.maxTags && s.data("tags").length >= o.maxTags))
                                            return (
                                                r.attr("disabled", "disabled"),
                                                void setTimeout(function () {
                                                    r.removeAttr("disabled");
                                                }, 30)
                                            );
                                        t(d).insertBefore(i.closest("li")).find(".tag-editor-tag").click();
                                    }
                                    return !1;
                                }
                                var l = i.closest("li").next("li").find(".tag-editor-tag");
                                if (l.length) l.click().find("input").caret(0);
                                else {
                                    if (!i.val()) return;
                                    s.click();
                                }
                                return !1;
                            }
                            if (!(46 != e.which || (t.trim(i.val()) && i.caret() != i.val().length))) {
                                var l = i.closest("li").next("li").find(".tag-editor-tag");
                                return l.length ? l.click().find("input").caret(0) : i.val() && s.click(), !1;
                            }
                            if (13 == e.which) return s.trigger("click", [i.closest("li").next("li").find(".tag-editor-tag")]), o.maxTags && s.data("tags").length >= o.maxTags && s.find("input").blur(), !1;
                            if (36 != e.which || i.caret()) {
                                if (35 == e.which && i.caret() == i.val().length) s.find(".tag-editor-tag").last().click();
                                else if (27 == e.which) return i.val(i.data("old_tag") ? i.data("old_tag") : "").blur(), !1;
                            } else s.find(".tag-editor-tag").first().click();
                        });
                    for (var h = o.initialTags.length ? o.initialTags : r.val().split(o.dregex), u = 0; u < h.length && !(o.maxTags && u >= o.maxTags); u++) {
                        var v = t.trim(h[u].replace(/ +/, " "));
                        v && (o.forceLowercase && (v = v.toLowerCase()), c.push(v), s.append('<li><div class="tag-editor-spacer">&nbsp;' + o.delimiter[0] + '</div><div class="tag-editor-tag">' + l(v) + '</div><div class="tag-editor-delete"><i></i></div></li>'));
                    }
                    i(!0),
                        o.sortable &&
                            t.fn.sortable &&
                            s.sortable({
                                distance: 5,
                                cancel: ".tag-editor-spacer, input",
                                helper: "clone",
                                update: function () {
                                    i();
                                },
                            });
                })
            );
        }),
        (t.fn.tagEditor.defaults = { initialTags: [], maxTags: 0, maxLength: 50, delimiter: ",;", placeholder: "", forceLowercase: !0, removeDuplicates: !0, clickDelete: !1, animateDelete: 175, sortable: !0, autocomplete: null, onChange: function () {}, beforeTagSave: function () {}, beforeTagDelete: function () {} });
})(jQuery);

// Settings deep links should put keyboard focus on the requested control.
jQuery(function () {
    if (location.hash === '#heatmap_capture') {
        const field = document.getElementById('heatmap_capture');
        if (field) { field.focus({ preventScroll: true }); field.scrollIntoView({ block: 'center' }); }
    }
});
