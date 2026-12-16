var slimstatClosestPoint = false;
document.addEventListener("DOMContentLoaded", function () {
    // Chart data is only trusted when it sits in the markup the plugin prints:
    // data element, then its legend container, then its canvas. A same-named element
    // placed in post content has no such neighbours and is ignored.
    function getChartDataElement(chartId) {
        var candidates = document.querySelectorAll('[id^="slimstat_chart_data_"]');
        for (var c = 0; c < candidates.length; c++) {
            var candidate = candidates[c];
            if (candidate.id !== "slimstat_chart_data_" + chartId) continue;
            var legend = candidate.nextElementSibling;
            // The comparison toggle is inserted between the data element and the legend once the chart renders.
            while (legend && legend.classList.contains("slimstat-toggle-prev-datasets")) {
                legend = legend.nextElementSibling;
            }
            var canvas = legend ? legend.nextElementSibling : null;
            if (legend && legend.id === "slimstat-postbox-custom-legend_" + chartId && canvas && canvas.tagName === "CANVAS" && canvas.id === "slimstat_chart_" + chartId) {
                return candidate;
            }
        }
        return null;
    }

    function getChartDataElements() {
        var found = [];
        var candidates = document.querySelectorAll('[id^="slimstat_chart_data_"]');
        for (var c = 0; c < candidates.length; c++) {
            var chartId = candidates[c].id.replace("slimstat_chart_data_", "");
            if (getChartDataElement(chartId) === candidates[c]) found.push(candidates[c]);
        }
        return found;
    }

    var chartElements = getChartDataElements();
    var charts = {};
    var GRANULARITY_STORAGE_KEY = "slimstat_chart_granularity";

    function reinitializeCharts(id) {
        var updatedChartElements = [getChartDataElement(id)];
        for (var i = 0; i < updatedChartElements.length; i++) {
            var element = updatedChartElements[i];
            if (!element) continue;
            var chartId = id;
            var existingChart = charts[chartId];
            if (existingChart && typeof existingChart.destroy === "function") {
                existingChart.destroy();
            }
            initializeChart(element, chartId);
            setupGranularitySelect(chartId);
        }
    }

    window.reinitializeSlimStatCharts = reinitializeCharts;

    Array.prototype.forEach.call(chartElements, function (element) {
        var chartId = element.id.replace("slimstat_chart_data_", "");
        initializeChart(element, chartId);
        setupGranularitySelect(chartId);
    });

    // Migrate old per-chart sessionStorage keys to shared localStorage
    try {
        var keys = [];
        for (var i = 0; i < sessionStorage.length; i++) {
            var key = sessionStorage.key(i);
            if (key && key.indexOf("slimstat_chart_granularity_") === 0) {
                keys.push(key);
            }
        }
        if (keys.length > 0 && !localStorage.getItem(GRANULARITY_STORAGE_KEY)) {
            localStorage.setItem(GRANULARITY_STORAGE_KEY, sessionStorage.getItem(keys[0]));
        }
        for (var j = 0; j < keys.length; j++) {
            sessionStorage.removeItem(keys[j]);
        }
    } catch (e) {}

    function initializeChart(element, chartId) {
        var args = JSON.parse(element.getAttribute("data-args"));
        var data = JSON.parse(element.getAttribute("data-data"));
        var prevData = JSON.parse(element.getAttribute("data-prev-data"));
        var daysBetween = parseInt(element.getAttribute("data-days-between"), 10);
        var chartLabels = JSON.parse(element.getAttribute("data-chart-labels"));
        var translations = JSON.parse(element.getAttribute("data-translations"));
        var totals = JSON.parse(element.getAttribute("data-totals") || "{}");
        var chartType = element.getAttribute("data-chart-type") || "line";

        var labels = data.labels;
        var prevLabels = data.prev_labels;

        // Fix: Check for null/undefined datasets before using them
        var datasets = prepareDatasets(data.datasets, chartLabels, labels, data.today, false, chartType);
        var prevDatasets = prepareDatasets(prevData.datasets, chartLabels, prevData.labels, null, true, chartType);
        prevDatasets = prevDatasets.filter(function (ds) {
            return (
                Array.isArray(ds.data) &&
                ds.data.some(function (v) {
                    return v > 0;
                })
            );
        });

        // Fix for infinite height: set a default height if not present (for widgets or non-dashboard usage)
        var chartCanvas = document.getElementById("slimstat_chart_" + chartId);
        if (chartCanvas && (!chartCanvas.style.height || chartCanvas.offsetHeight > 2000)) {
            chartCanvas.style.height = "260px";
            chartCanvas.style.maxHeight = "320px";
            chartCanvas.style.minHeight = "180px";
        }
        var ctx = chartCanvas.getContext("2d");
        var chart = createChart(ctx, labels, prevLabels, datasets, prevDatasets, totals, args.granularity, data.today, translations, daysBetween, chartId, chartType, data.period_end);
        charts[chartId] = chart;
        renderCustomLegend(chart, chartId, datasets, prevDatasets, totals, translations);
    }

    function setupGranularitySelect(chartId) {
        var select = document.getElementById("slimstat_granularity_" + chartId);
        if (!select) return;
        // Guard against duplicate bindings (reinitializeCharts calls this again)
        if (select.dataset.slimstatGranularityBound === "1") return;
        select.dataset.slimstatGranularityBound = "1";

        // Restore persisted granularity from localStorage (shared across all charts)
        var saved = null;
        try { saved = localStorage.getItem(GRANULARITY_STORAGE_KEY); } catch (e) {}
        if (saved && saved !== select.value) {
            var option = null;
            var savedOptions = select.options;
            for (var so = 0; so < savedOptions.length; so++) {
                if (savedOptions[so].value === saved) { option = savedOptions[so]; break; }
            }
            if (option && !option.disabled) {
                select.value = saved;
                fetchChartData(chartId, saved);
            }
        }

        var debounceTimeout;
        select.addEventListener("change", function () {
            var granularity = select.value;
            try { localStorage.setItem(GRANULARITY_STORAGE_KEY, granularity); } catch (e) {}

            // Sync all other chart dropdowns on the page
            var allSelects = document.querySelectorAll(".slimstat-granularity-select");
            for (var i = 0; i < allSelects.length; i++) {
                var otherSelect = allSelects[i];
                if (otherSelect === select) continue;
                var otherOption = null;
                for (var oo = 0; oo < otherSelect.options.length; oo++) {
                    if (otherSelect.options[oo].value === granularity) { otherOption = otherSelect.options[oo]; break; }
                }
                if (otherOption && !otherOption.disabled && otherSelect.value !== granularity) {
                    otherSelect.value = granularity;
                    var otherId = otherSelect.id.replace("slimstat_granularity_", "");
                    fetchChartData(otherId, granularity);
                }
            }

            clearTimeout(debounceTimeout);
            debounceTimeout = setTimeout(function () {
                fetchChartData(chartId, granularity);
            }, 300);
        });
    }

    function fetchChartData(chartId, granularity) {
        var element = getChartDataElement(chartId);
        var chartCanvas = document.getElementById("slimstat_chart_" + chartId);
        var inside = chartCanvas ? chartCanvas.closest(".inside") : null;
        var chartWrap = chartCanvas ? chartCanvas.closest(".slimstat-chart-wrap") : null;

        if (!element || !chartCanvas || !inside || !chartWrap) {
            console.warn("SlimStat: Could not find chart elements for chart " + chartId);
            return;
        }

        var args = JSON.parse(element.getAttribute("data-args"));

        var loadingIndicator = document.createElement("p");
        loadingIndicator.classList.add("loading");
        var spinner = document.createElement("i");
        spinner.classList.add("slimstat-font-spin4", "animate-spin");
        loadingIndicator.appendChild(spinner);
        inside.appendChild(loadingIndicator);
        chartWrap.style.display = "none";

        var xhr = new XMLHttpRequest();
        xhr.open("POST", slimstat_chart_vars.ajax_url, true);
        xhr.setRequestHeader("Content-Type", "application/x-www-form-urlencoded");

        xhr.onreadystatechange = function () {
            if (xhr.readyState === 4) {
                // A report refresh replaces these nodes while this response is in flight.
                if (getChartDataElement(chartId) !== element || document.getElementById("slimstat_chart_" + chartId) !== chartCanvas) return;
                if (xhr.status === 200) {
                    var result = JSON.parse(xhr.responseText);
                    if (!result.success) {
                        console.error("AJAX error:", result.data.message);
                        return;
                    }
                    element.dataset.granularity = granularity;

                    var oldToggleButtons = document.querySelectorAll(".slimstat-postbox-chart--item-" + chartId);
                    for (var i = 0; i < oldToggleButtons.length; i++) {
                        oldToggleButtons[i].remove();
                    }

                    var args2 = result.data.args;
                    var data2 = result.data.data;
                    var totals2 = result.data.totals;
                    var prev_data2 = result.data.prev_data;
                    var days_between2 = result.data.days_between;
                    var chart_labels2 = result.data.chart_labels;
                    var translations2 = result.data.translations;

                    var labels = data2.labels;
                    var chartType2 = element.dataset.chartType || "line";
                    var datasets = prepareDatasets(data2.datasets, chart_labels2, labels, data2.today, false, chartType2);
                    var prevDatasets = prepareDatasets(prev_data2.datasets, chart_labels2, prev_data2.labels, null, true, chartType2);

                    // Destroy previous chart and create a new one to ensure correct tick callback
                    var prevChart = charts[chartId];
                    if (prevChart) prevChart.destroy();
                    var ctx = chartCanvas.getContext("2d");
                    var chart = createChart(ctx, labels, data2.prev_labels, datasets, prevDatasets, totals2, granularity, data2.today, translations2, days_between2, chartId, chartType2, data2.period_end);
                    charts[chartId] = chart;

                    renderCustomLegend(chart, chartId, datasets, prevDatasets, totals2, translations2);

                    element.dataset.args = JSON.stringify(args2);
                    element.dataset.data = JSON.stringify(data2);
                    element.dataset.prevData = JSON.stringify(prev_data2);
                    element.dataset.daysBetween = days_between2;
                    element.dataset.chartLabels = JSON.stringify(chart_labels2);
                    element.dataset.translations = JSON.stringify(translations2);

                    loadingIndicator.remove();
                    chartWrap.style.display = "block";
                } else {
                    console.error("XHR error:", xhr.statusText);
                }
            }
        };
        // The report form can change after this chart was rendered. Let the server's
        // normal filter parser read its current values; widgets keep their own scope.
        var activeFilters = null;
        if (document.getElementById("slimstat-filters-form") && typeof window.SlimStatGetFiltersForAjax === "function") {
            activeFilters = window.SlimStatGetFiltersForAjax();
            delete args.filters;
        }
        var params = "action=" + encodeURIComponent("slimstat_fetch_chart_data") + "&nonce=" + encodeURIComponent(slimstat_chart_vars.nonce) + "&args=" + encodeURIComponent(JSON.stringify(args)) + "&granularity=" + encodeURIComponent(granularity);
        Object.keys(activeFilters || {}).forEach(function (name) {
            params += "&" + encodeURIComponent(name) + "=" + encodeURIComponent(activeFilters[name]);
        });
        xhr.send(params);
    }

    function prepareDatasets(rawDatasets, chartLabels, labels, today, isPrevious, chartType) {
        if (typeof isPrevious === "undefined") {
            isPrevious = false;
        }
        if (typeof chartType === "undefined") {
            chartType = "line";
        }
        if (rawDatasets === undefined || rawDatasets === null) {
            return [];
        }

        var colors = ["#e8294c", "#2b76f6", "#ffacb6", "#24cb7d", "#942bf6"];
        var result = [];
        var i = 0;
        for (var key in rawDatasets) {
            if (!Object.prototype.hasOwnProperty.call(rawDatasets, key)) {
                continue;
            }
            var values = rawDatasets[key];
            if (!Array.isArray(values)) {
                var entries = [];
                for (var k in values) {
                    if (Object.prototype.hasOwnProperty.call(values, k) && !isNaN(k) && Number(k) >= 0) {
                        entries.push([k, values[k]]);
                    }
                }
                entries.sort(function (a, b) {
                    return Number(a[0]) - Number(b[0]);
                });
                var mapped = [];
                for (var eIdx = 0; eIdx < entries.length; eIdx++) {
                    mapped.push(entries[eIdx][1]);
                }
                values = mapped;
            }
            if (Array.isArray(values)) {
                values = values.slice(0, labels.length);
            }

            var labelText = key;
            if (Array.isArray(chartLabels) && typeof chartLabels[i] !== "undefined" && chartLabels[i] !== null) {
                labelText = chartLabels[i];
            }

            (function (iCopy, labelTextCopy, valuesCopy, keyCopy) {
                var color = colors[iCopy % colors.length];
                var dataset = {
                    label: isPrevious ? wp.i18n.sprintf(slimstat_chart_vars.previous_series, labelTextCopy) : labelTextCopy,
                    key: keyCopy,
                    isPrevious: isPrevious,
                    data: valuesCopy,
                    borderColor: color,
                    backgroundColor: chartType === "bar" ? color + "40" : "transparent",
                    borderWidth: isPrevious ? 1 : 2,
                    fill: chartType === "bar" ? true : false,
                    tension: chartType === "line" ? 0.3 : 0,
                    cubicInterpolationMode: "monotone", // Smooth without overshooting: no dip below 0, no peak above the data (QA R11).
                    pointBorderColor: "transparent",
                    pointBackgroundColor: color,
                    pointBorderWidth: 2,
                    pointRadius: chartType === "bar" ? 0 : 0,
                    pointHoverRadius: 4,
                    pointHoverBorderWidth: 2,
                    hitRadius: 10,
                    pointHitRadius: 10,
                };

                // Add segment configuration only for line charts
                if (chartType === "line") {
                    dataset.segment = {
                        borderDash: (function (isPrev) {
                            return function (ctx) {
                                if (isPrev) {
                                    return [3, 3];
                                }
                                return labels[ctx.p1DataIndex] === "'" + today + "'" ? [5, 3] : [];
                            };
                        })(isPrevious),
                    };
                }

                // Add bar-specific properties
                if (chartType === "bar") {
                    dataset.borderRadius = 6;
                    dataset.borderSkipped = false;
                    dataset.categoryPercentage = 0.8;
                    dataset.barPercentage = 0.9;

                    // Add peak highlighting for bar charts
                    dataset.backgroundColor = function (context) {
                        var value = context.parsed.y;
                        var maxValue = Math.max.apply(Math, context.dataset.data);
                        if (value === maxValue && value > 0) {
                            return color + "CC";
                        }
                        return color + "40";
                    };
                }

                result.push(dataset);
            })(i, labelText, values, key);
            i++;
        }
        return result;
    }

    function isAllZeroDatasets(datasets) {
        if (!Array.isArray(datasets) || datasets.length === 0) {
            return true;
        }
        for (var i = 0; i < datasets.length; i++) {
            var ds = datasets[i];
            if (!ds || !Array.isArray(ds.data)) {
                continue;
            }
            for (var j = 0; j < ds.data.length; j++) {
                var v = ds.data[j];
                if (v !== null && Number.isFinite(Number(v)) && Number(v) !== 0) {
                    return false;
                }
            }
        }
        return true;
    }

    function createChart(ctx, labels, prevLabels, datasets, prevDatasets, total, unitTime, today, translations, daysBetween, chartId, chartType, periodEnd) {
        var isRTL = document.documentElement.dir === "rtl" || document.body.classList.contains("rtl");

        var customCrosshair = {
            id: "customCrosshair",
            afterEvent: function (chart, args) {
                chart._lastEvent = args.event;
            },
            afterDraw: function (chart) {
                var event = chart._lastEvent;
                if (!event) return;

                var ctx2 = chart.ctx;
                var top = chart.chartArea.top;
                var bottom = chart.chartArea.bottom;
                var activePoints = chart.getElementsAtEventForMode(event.native || event, "nearest", { intersect: false }, false);
                if (!activePoints || !activePoints.length) return;
                var pt = activePoints[0].element;
                if (!pt || typeof pt.x !== "number") return;
                ctx2.save();
                ctx2.lineWidth = 1;
                ctx2.setLineDash([2, 2]);
                ctx2.strokeStyle = "rgba(0, 0, 0, 0.3)";
                ctx2.beginPath();
                ctx2.moveTo(pt.x, top);
                ctx2.lineTo(pt.x, bottom);
                ctx2.stroke();
                ctx2.restore();
            },
        };

        var maxTicks = 8;
        var uniqueTickIndexes = [];
        var xTickRotation = 0;
        var xAutoSkip = false;

        if (["daily", "monthly", "hourly", "weekly"].indexOf(unitTime) !== -1) {
            if (unitTime === "weekly") {
                maxTicks = 8;
            }
            if (unitTime === "monthly") {
                maxTicks = 6;
            }

            if (labels.length % 2 !== 0) {
                maxTicks += 1;
            }

            if (jQuery("body").hasClass("index-php")) {
                maxTicks = 5;
            }

            if (labels.length > maxTicks) {
                var tickIndexes = [0];
                var step = (labels.length - 1) / (maxTicks - 1);
                for (var i = 1; i < maxTicks - 1; i++) {
                    var idx = Math.round(i * step);
                    if (tickIndexes.indexOf(idx) === -1) {
                        tickIndexes.push(idx);
                    } else {
                        var nextIdx = idx + 1;
                        while (nextIdx < labels.length - 1 && tickIndexes.indexOf(nextIdx) !== -1) {
                            nextIdx++;
                        }
                        if (nextIdx < labels.length - 1) {
                            tickIndexes.push(nextIdx);
                        }
                    }
                }
                tickIndexes.push(labels.length - 1);
                var seen = {};
                uniqueTickIndexes = [];
                for (var ui = 0; ui < tickIndexes.length; ui++) {
                    var val = tickIndexes[ui];
                    if (!seen[val]) {
                        seen[val] = true;
                        uniqueTickIndexes.push(val);
                    }
                }
                uniqueTickIndexes.sort(function (a, b) {
                    return a - b;
                });
                if (uniqueTickIndexes.length > maxTicks) {
                    var toRemove = uniqueTickIndexes.length - maxTicks;
                    var middle = Math.floor(uniqueTickIndexes.length / 2);
                    uniqueTickIndexes.splice(middle, toRemove);
                }
            }
        } else {
            uniqueTickIndexes = [];
            for (var k2 = 0; k2 < labels.length; k2++) {
                uniqueTickIndexes.push(k2);
            }
        }

        var minLabelSpacingPx = 60;
        var chartWidth = ctx.canvas.offsetWidth || ctx.canvas.width;
        var tickCount = labels.length <= maxTicks ? labels.length : uniqueTickIndexes.length;
        var approxSpacing = chartWidth / (tickCount - 1);

        if (approxSpacing > minLabelSpacingPx) {
            xTickRotation = 0;
        } else if (window.innerWidth < 600) {
            xTickRotation = 35;
        } else if (unitTime === "weekly") {
            xTickRotation = 0;
        }

        function customTickCallback(value, index, values) {
            if (labels.length <= maxTicks || uniqueTickIndexes.indexOf(index) !== -1) {
                var label = this.getLabelForValue(value).replace(/'/g, "");
                try {
                    return slimstatGetLabel(label, false, unitTime, translations, false, periodEnd);
                } catch (e) {
                    console.warn("SlimStat: Error processing label:", label, e);
                    return label;
                }
            }
            return "";
        }

        // Prepare datasets with chart type
        var preparedDatasets = datasets.concat(prevDatasets);
        var isEmptyCurrent = isAllZeroDatasets(datasets);

        if (isEmptyCurrent && labels.length === 0) {
            labels = [""];
            for (var ed = 0; ed < preparedDatasets.length; ed++) {
                if (!Array.isArray(preparedDatasets[ed].data)) {
                    preparedDatasets[ed].data = [0];
                } else if (preparedDatasets[ed].data.length === 0) {
                    preparedDatasets[ed].data = [0];
                }
            }
        }

        if (isEmptyCurrent) {
            preparedDatasets.unshift({
                label: "",
                key: "__empty__",
                skipLegend: true,
                type: "line",
                data: labels.map(function () {
                    return 0;
                }),
                borderColor: "#c3c4c7",
                backgroundColor: "transparent",
                borderWidth: 2,
                fill: false,
                tension: 0,
                pointRadius: 0,
                pointHoverRadius: 0,
                pointHitRadius: 0,
                hitRadius: 0,
            });
        }

        for (var d = 0; d < preparedDatasets.length; d++) {
            var ds = preparedDatasets[d];
            if (chartType === "bar") {
                // Only set backgroundColor if it's not already a function (for peak highlighting)
                if (typeof ds.backgroundColor !== "function") {
                    ds.backgroundColor = ds.backgroundColor || ds.borderColor + "40";
                }
                ds.borderRadius = 6;
                ds.borderSkipped = false;
                ds.categoryPercentage = 0.8;
                ds.barPercentage = 0.9;
            }
        }

        var yScale = {
            ticks: {
                font: {
                    family: "Open Sans, sans-serif",
                },
                color: "#222",
            },
            grid: {
                display: false,
            },
        };

        // An empty period sits on a 0–1 axis: a flat grey line at zero, never an axis that
        // dips to -1 under a red line that reads as an error (audit E1).
        if (isEmptyCurrent && isAllZeroDatasets(prevDatasets)) {
            yScale.min = 0;
            yScale.max = 1;
            yScale.ticks.stepSize = 1;
        }

        return new Chart(ctx, {
            type: chartType || "line",
            data: {
                labels: labels,
                datasets: preparedDatasets,
            },
            options: {
                layout: { padding: 20 },
                locale: "en-US",
                direction: isRTL ? "rtl" : "ltr",
                plugins: {
                    legend: {
                        display: false,
                        rtl: isRTL,
                        textDirection: isRTL ? "rtl" : "ltr",
                        labels: {
                            textAlign: isRTL ? "right" : "left",
                            font: {
                                family: "Open Sans, sans-serif",
                            },
                            color: "#222",
                        },
                    },
                    tooltip: {
                        enabled: false,
                        external: createTooltip(labels, prevLabels, translations, daysBetween, chartId),
                        rtl: isRTL,
                        textDirection: isRTL ? "rtl" : "ltr",
                        bodyAlign: isRTL ? "right" : "left",
                        titleAlign: isRTL ? "right" : "left",
                        footerAlign: isRTL ? "right" : "left",
                        backgroundColor: "#fff",
                        borderColor: "#e0e0e0",
                        borderWidth: 1,
                        titleFont: {
                            family: "Open Sans, sans-serif",
                        },
                        bodyFont: {
                            family: "Open Sans, sans-serif",
                        },
                        titleColor: "#222",
                        bodyColor: "#222",
                    },
                },
                scales: {
                    x: {
                        reverse: isRTL,
                        ticks: {
                            callback: customTickCallback,
                            minRotation: 0,
                            maxRotation: xTickRotation,
                            autoSkip: xAutoSkip,
                            maxTicksLimit: labels.length,
                            align: "center",
                            font: {
                                family: "Open Sans, sans-serif",
                            },
                            color: "#222",
                        },
                        grid: {
                            display: true,
                        },
                    },
                    y: {
                        ticks: yScale.ticks,
                        grid: yScale.grid,
                        min: yScale.min,
                        max: yScale.max,
                    },
                },
                maintainAspectRatio: false,
                responsive: true,
                animations: {
                    x: {
                        duration: 250,
                        easing: "easeOutCubic",
                    },
                },
                interaction: {
                    intersect: false,
                    mode: "index",
                },
            },
            plugins: [customCrosshair],
        });
    }

    function renderCustomLegend(chart, chartId, currentDatasets, previousDatasets, totals, translations) {
        var legendContainer = document.getElementById("slimstat-postbox-custom-legend_" + chartId);
        legendContainer.innerHTML = "";
        for (var di = 0; di < chart.data.datasets.length; di++) {
            (function (index) {
                var dataset = chart.data.datasets[index];
                if (dataset.skipLegend) {
                    return;
                }
                if (dataset.isPrevious) {
                    return;
                }

                var key = dataset.key;
                var currentValue = totals.current && totals.current[key] != null ? totals.current[key] : 0;
                var previousValue = totals.previous && totals.previous[key] != null ? totals.previous[key] : 0;

                var legendItem = document.createElement("div");
                legendItem.className = "slimstat-postbox-chart--item";

                var addSpan = function (className, text, style) {
                    var span = document.createElement("span");
                    span.className = className;
                    if (text !== null) span.textContent = text;
                    if (style) span.style.cssText = style;
                    legendItem.appendChild(span);
                };
                addSpan("slimstat-postbox-chart--item-label", String(dataset.label));
                addSpan("slimstat-postbox-chart--item--color", null, "background-color: " + dataset.borderColor);
                addSpan("slimstat-postbox-chart--item-value", currentValue.toLocaleString());
                if (totals.previous && totals.previous[key] != null) {
                    addSpan("slimstat-postbox-chart--item--color", null, "background-image: repeating-linear-gradient(to right, " + dataset.borderColor + ", " + dataset.borderColor + " 4px, transparent 0px, transparent 6px); background-size: auto 6px; height: 2px; margin-bottom: 0px; margin-left: 10px;");
                    addSpan("slimstat-postbox-chart--item-value", previousValue.toLocaleString());
                }

                legendItem.addEventListener("click", function () {
                    var currentMeta = chart.getDatasetMeta(index);
                    var previousMeta = previousDatasets[index] ? chart.getDatasetMeta(index + currentDatasets.length) : null;
                    var togglePrevBtn = document.querySelector(".slimstat-toggle-prev-datasets.slimstat-postbox-chart--item-" + chartId);
                    var showPrevious = !!(togglePrevBtn && togglePrevBtn.classList.contains("active"));

                    currentMeta.hidden = !currentMeta.hidden;
                    legendItem.classList.toggle("slimstat-postbox-chart--item-hidden");

                    if (previousMeta) {
                        previousMeta.hidden = showPrevious ? currentMeta.hidden : true;
                    }

                    chart.update();
                });

                legendContainer.appendChild(legendItem);
            })(di);
        }

        var hasPreviousData = false;
        for (var pi = 0; pi < previousDatasets.length; pi++) {
            var ds = previousDatasets[pi];
            if (ds && Array.isArray(ds.data)) {
                for (var pv = 0; pv < ds.data.length; pv++) {
                    if (ds.data[pv] > 0) {
                        hasPreviousData = true;
                        break;
                    }
                }
            }
            if (hasPreviousData) break;
        }
        if (!hasPreviousData) return;

        var existingToggles = document.querySelectorAll("#slimstat-postbox-custom-legend_" + chartId + " .slimstat-toggle-prev-datasets");
        for (var et = 0; et < existingToggles.length; et++) {
            existingToggles[et].remove();
        }

        var togglePrevBtn = document.createElement("span");
        togglePrevBtn.innerText = translations.previous_period;
        togglePrevBtn.className = "active slimstat-toggle-prev-datasets slimstat-postbox-chart--item-" + chartId + " more-info-icon slimstat-tooltip-trigger corner";
        togglePrevBtn.title = translations.previous_period_tooltip || "Tap here to show/hide comparison.";

        if (!togglePrevBtn.querySelector(".slimstat-tooltip-content")) {
            var tooltip = document.createElement("span");
            tooltip.className = "slimstat-tooltip-content";
            var tooltipTitle = document.createElement("strong");
            tooltipTitle.textContent = String(translations.previous_period);
            tooltip.appendChild(tooltipTitle);
            tooltip.appendChild(document.createElement("br"));
            tooltip.appendChild(document.createTextNode(String(translations.previous_period_tooltip || "Tap here to show/hide comparison.")));
            togglePrevBtn.appendChild(tooltip);
        }

        var previousVisible = true;

        togglePrevBtn.addEventListener("click", function () {
            previousVisible = !previousVisible;

            for (var di2 = 0; di2 < chart.data.datasets.length; di2++) {
                var dataset2 = chart.data.datasets[di2];
                if (dataset2.isPrevious) {
                    var correspondingCurrentMeta = chart.getDatasetMeta(di2 - currentDatasets.length);
                    chart.getDatasetMeta(di2).hidden = previousVisible ? correspondingCurrentMeta.hidden : true;
                }
            }

            togglePrevBtn.classList.toggle("active");
            chart.update();
        });

        legendContainer.parentNode.insertBefore(togglePrevBtn, legendContainer);
    }

    function getEndOfWeek(dateInput, startOfWeek, respectEndOfPeriod) {
        if (typeof startOfWeek === "undefined") {
            startOfWeek = 1;
        }
        if (typeof respectEndOfPeriod === "undefined") {
            respectEndOfPeriod = false;
        }
        var date = new Date(dateInput);
        var day = date.getUTCDay(); // Labels are UTC dates, as formatDate() prints them.
        var diff = (7 - startOfWeek + day) % 7;
        // The week's last day, not the next week's first: "Sep 14 - Sep 20", then "Sep 21 - ..." (QA R11).
        var weekEnd = new Date(date.getTime() + (6 - diff) * 24 * 60 * 60 * 1000);
        if (respectEndOfPeriod) {
            var today2 = new Date(respectEndOfPeriod);

            if (weekEnd.getTime() > today2.getTime()) {
                return new Date(respectEndOfPeriod);
            }
        }
        return weekEnd;
    }

    function slimstatGetLabel(label, long, unitTime, translations, justTranslation, periodEnd) {
        if (!label) return "";
        if (typeof long === "undefined") {
            long = true;
        }
        if (typeof justTranslation === "undefined") {
            justTranslation = false;
        }
        label = label.replace(/'/g, "");

        var now = new Date();
        function getMonthYear(date) {
            return {
                month: date.toLocaleString("default", { month: "long" }),
                shortMonth: date.toLocaleString("default", { month: "short" }),
                year: date.getFullYear(),
            };
        }

        function extendObj(base, opts) {
            var res = {};
            for (var k in base) {
                if (Object.prototype.hasOwnProperty.call(base, k)) {
                    res[k] = base[k];
                }
            }
            if (opts) {
                for (var k2 in opts) {
                    if (Object.prototype.hasOwnProperty.call(opts, k2)) {
                        res[k2] = opts[k2];
                    }
                }
            }
            return res;
        }
        function formatDate(date, opts) {
            var options = extendObj({ timeZone: "UTC" }, opts);
            return date.toLocaleDateString("default", options);
        }
        function formatDateTime(date, opts) {
            var options = extendObj({ timeZone: "UTC" }, opts);
            return date.toLocaleString("default", options);
        }

        if (unitTime === "monthly") {
            var labelToParse = justTranslation || label;
            var monthYearRegex = /^([A-Za-z]+)\s+(\d{4})$/;
            var match = (labelToParse || "").match(monthYearRegex);
            if (match) {
                try {
                    var monthName = match[1];
                    var year = parseInt(match[2], 10);
                    var monthIndex = new Date(monthName + " 1, 2000").getMonth();
                    var d = new Date(year, monthIndex, 1);
                    var my = getMonthYear(d);
                    var isThisMonth = now.getMonth() === d.getMonth() && now.getFullYear() === my.year;
                    var baseLabel = my.month + ", " + my.year;
                    var shortBaseLabel = my.shortMonth + ", " + my.year;
                    var extra = isThisMonth ? " (" + translations.now + ")" : "";
                    var formattedLabel = label + ' <span class="slimstat-postbox-chart--item--prev">' + baseLabel + "</span>";

                    if (long) {
                        return justTranslation ? formattedLabel : baseLabel + extra;
                    } else {
                        return justTranslation ? formattedLabel : shortBaseLabel;
                    }
                } catch (e) {
                    console.warn("SlimStat: Error processing monthly label:", label, e);
                    return label;
                }
            }
            // Debug: Log labels that don't match the expected format
            if (console && console.debug) {
                console.debug("SlimStat: Monthly label does not match expected format:", label);
            }
            // If the label doesn't match the expected format, return it as-is to prevent "Invalid Date, NaN"
            return label;
        } else if (unitTime === "weekly") {
            var rawDate = (justTranslation || label).replace(/\//g, "-");
            var d2 = new Date(rawDate + "T00:00:00Z");
            var limit = slimstat_chart_vars.end_date_string;
            if (periodEnd) limit = new Date(periodEnd * 1000).toISOString();
            else if (limit) limit = limit.replace(/\//g, "-").replace(" ", "T") + "Z";
            var weekEnd = getEndOfWeek(rawDate + "T00:00:00Z", slimstat_chart_vars.start_of_week, limit);
            var weekStart = formatDate(d2, { month: long ? "long" : "short", day: "numeric" });
            var weekEndFormatted = formatDate(weekEnd, { month: long ? "long" : "short", day: "numeric" });

            var weekRange = weekEndFormatted === weekStart ? weekStart : weekStart + " - " + weekEndFormatted;
            // The week in progress has fewer days in it than the rest; say so where its total is read.
            var todayIso = new Date().toISOString().slice(0, 10);
            var isThisWeek = long && rawDate <= todayIso && todayIso <= weekEnd.toISOString().slice(0, 10);
            return isThisWeek ? weekRange + " (" + translations.now + ")" : weekRange;
        } else if (unitTime === "daily") {
            var rawDate2 = (justTranslation || label).replace(/\//g, "-");
            var d3 = new Date(rawDate2 + "T00:00:00Z");
            var isToday = new Date().toISOString().slice(0, 10) === rawDate2;
            var longFormat = formatDateTime(d3, {
                weekday: "long",
                month: "long",
                day: "numeric",
                year: "numeric",
            });
            var shortFormat = formatDate(d3, {
                month: "short",
                day: "2-digit",
            }).replace(/-/g, "/");
            var finalFormatted = long ? longFormat : shortFormat;
            var formattedLabel2 = label + ' <span class="slimstat-postbox-chart--item--prev">' + finalFormatted + "</span>";

            return justTranslation ? (long && isToday ? formattedLabel2 + " (" + translations.today + ")" : formattedLabel2) : long && isToday ? finalFormatted + " (" + translations.today + ")" : finalFormatted;
        } else if (unitTime === "hourly") {
            var rawDate3 = (justTranslation || label).replace(/\//g, "-").replace(" ", "T") + "Z";
            if (!rawDate3) return label;
            var d4 = new Date(rawDate3);
            var hour = d4.getUTCHours();
            var minutes = d4.getUTCMinutes();
            var minutesStr = minutes < 10 ? "0" + minutes : String(minutes);
            var datePart2 = long ? formatDateTime(d4, { weekday: "long", month: "long", day: "numeric", year: "numeric" }) : formatDate(d4, { month: "short", day: "2-digit" }).replace(/-/g, "/");
            var isSameHour = new Date().toISOString().slice(0, 10) === rawDate3 && new Date().getUTCHours() === d4.getUTCHours();
            var nowStr = new Date().toLocaleTimeString("default", { hour: "numeric", minute: "2-digit", hourCycle: "h23" });
            var labelStr = long ? (isSameHour ? datePart2 + " " + hour + ":" + minutesStr + "-" + nowStr + " (" + translations.now + ")" : datePart2 + " " + hour + ":" + minutesStr + "-" + (hour + 1) + ":" + minutesStr) : datePart2 + " " + hour + ":" + minutesStr;
            var formattedLabel3 = label + ' <span class="slimstat-postbox-chart--item--prev">' + datePart2 + " " + hour + ":" + minutesStr + "</span>";

            return justTranslation ? formattedLabel3 : labelStr;
        } else if (unitTime === "yearly") {
            var labelToParse2 = justTranslation || label;
            var yearMatch = (labelToParse2 || "").match(/^(\d{4})$/);
            if (yearMatch) {
                var year2 = parseInt(yearMatch[1], 10);
                var d5 = new Date(year2, 0, 1);
                var isThisYear = now.getFullYear() === d5.getFullYear();
                var formattedLabel4 = label + ' <span class="slimstat-postbox-chart--item--prev">' + d5.getFullYear() + "</span>";

                return justTranslation ? formattedLabel4 : isThisYear && long ? d5.getFullYear() + " (" + (translations.this_year || "This Year") + ")" : "" + d5.getFullYear();
            }
            return label;
        }

        return label;
    }

    function createTooltip(labels, prevLabels, translations, daysBetween, chartId) {
        return function (context) {
            var dataElement = getChartDataElement(chartId);
            if (!dataElement) return;
            var unitTime = dataElement.dataset.granularity;
            var data = JSON.parse(dataElement.getAttribute("data-data"));
            prevLabels = data.prev_labels;
            var tooltipEl = document.getElementById("slimstat-chartjs-tooltip");
            if (!tooltipEl) {
                tooltipEl = document.createElement("div");
                tooltipEl.id = "slimstat-chartjs-tooltip";
                tooltipEl.innerHTML = "<table></table>";
                document.body.appendChild(tooltipEl);
            }

            var chart = context.chart;
            var tooltip = context.tooltip;

            if (tooltip.opacity === 0) {
                tooltipEl.style.opacity = 0;
                return;
            }

            tooltipEl.classList.remove("above", "below", "no-transform");
            if (tooltip.yAlign) tooltipEl.classList.add(tooltip.yAlign);
            else tooltipEl.classList.add("no-transform");

            var titleLines = tooltip.title || [];

            var escapeText = function (value) {
                var node = document.createElement('span'); node.textContent = String(value); return node.innerHTML;
            };
            var grouped = [];
            tooltip.dataPoints.forEach(function (point, index) {
                if (point.dataset.skipLegend || point.dataset.isPrevious) return;
                var previous = tooltip.dataPoints.find(function (candidate) {
                    return candidate.dataset.isPrevious && candidate.dataset.key === point.dataset.key;
                });
                grouped.push({
                    label: escapeText(point.dataset.label), value: escapeText(point.formattedValue),
                    prevValue: previous ? escapeText(previous.formattedValue) : null,
                    prevDate: previous ? prevLabels[previous.dataIndex] : null,
                    color: point.dataset.borderColor || tooltip.labelColors[index].borderColor
                });
            });
            // A hidden/missing current series must not hide a visible comparison.
            tooltip.dataPoints.forEach(function (point) {
                if (!point.dataset.isPrevious || tooltip.dataPoints.some(function (candidate) {
                    return !candidate.dataset.isPrevious && candidate.dataset.key === point.dataset.key;
                })) return;
                grouped.push({label: escapeText(point.dataset.label), value: escapeText(point.formattedValue),
                    prevValue: null, prevDate: null, date: prevLabels[point.dataIndex], color: point.dataset.borderColor});
            });

            var innerHtml = "<thead>";
            for (var t = 0; t < titleLines.length; t++) {
                var title = titleLines[t];
                innerHtml += '<tr><th style="font-weight: bold; font-size: 14px; padding-bottom: 6px; text-align: left;">' + slimstatGetLabel(title.replace(/'/g, ""), true, unitTime, translations, false, data.period_end) + "</th></tr>";
            }
            innerHtml += "</thead><tbody>";

            for (var g = 0; g < grouped.length; g++) {
                var item = grouped[g];
                var color = { backgroundColor: item.color };
                innerHtml += '<tr data-index="' + g + '" class="slimstat-postbox-chart--item"><td><div class="slimstat-postbox-chart--item--color" style="background-color: ' + color.backgroundColor + '; margin-bottom: 3px; margin-right: 10px;"></div><span class="slimstat-tooltip-item-title">' + item.label + '</span>: <span class="slimstat-tooltip-item-content">' + item.value + "</span>";
                if (item.date) innerHtml += ' <span class="slimstat-postbox-chart--item--prev">' + slimstatGetLabel(item.date, true, unitTime, translations, false, data.previous_end) + '</span>';
                if (item.prevValue !== null && item.prevDate) {
                    var hex = color.backgroundColor.replace("#", "");
                    var rgb = hex
                        .match(/.{1,2}/g)
                        .map(function (x) {
                            return parseInt(x, 16);
                        })
                        .join(",");
                    innerHtml += '<br><span class="slimstat-postbox-chart--item--color" style="display:inline-block;width:18px;height:2px;background-image:repeating-linear-gradient(to right, rgba(' + rgb + ",0.7), rgba(" + rgb + ',0.7) 4px, transparent 0px, transparent 6px);background-size:auto 6px;opacity:1;margin-bottom:0px;margin-left:0px;vertical-align:middle;"></span> <span class="slimstat-tooltip-item-title" style="font-size:12px;opacity:.7;">' + slimstatGetLabel(item.prevDate, false, unitTime, translations, false, data.previous_end) + ': </span><span class="slimstat-tooltip-item-content" style="font-size:12px;opacity:.7;">' + item.prevValue + "</span>";
                }
                innerHtml += "</td></tr>";
            }
            innerHtml += "</tbody>";
            innerHtml += '<div class="align-indicator" style="' + "width: 15px;" + "height: 15px;" + "background-color: #fff;" + "border-bottom-left-radius: 5px;" + "display: inline-block;" + "position: absolute;" + "bottom: -8px;" + "border-bottom: solid 1px #e0e0e0;" + "border-left: solid 1px #e0e0e0;" + "transform: rotate(-45deg);" + "transition: left 0.1s ease;" + '"></div>';

            tooltipEl.querySelector("table").innerHTML = innerHtml;

            var chartRect = chart.canvas.getBoundingClientRect();
            var tooltipWidth = tooltipEl.offsetWidth;
            var tooltipHeight = tooltipEl.offsetHeight;
            var left = chartRect.left + window.pageXOffset + tooltip.caretX - tooltipWidth / 2;
            var dataPointYs = [];
            for (var dp = 0; dp < tooltip.dataPoints.length; dp++) {
                dataPointYs.push(tooltip.dataPoints[dp].element.y);
            }
            var highestY = dataPointYs[0];
            for (var h = 1; h < dataPointYs.length; h++) {
                if (dataPointYs[h] < highestY) highestY = dataPointYs[h];
            }
            var top = chartRect.top + window.pageYOffset + highestY - tooltipHeight - 24;

            var chartLeft = chartRect.left + window.pageXOffset;
            var chartRight = chartRect.right + window.pageXOffset;
            if (left < chartLeft + 4) {
                left = chartLeft + 4;
            }
            if (left + tooltipWidth > chartRight - 4) {
                left = chartRight - tooltipWidth - 4;
            }
            tooltipEl.style.opacity = 1;
            tooltipEl.style.position = "absolute";
            tooltipEl.style.left = left + "px";
            tooltipEl.style.top = top + "px";

            var alignIndicator = tooltipEl.querySelector(".align-indicator");
            if (alignIndicator) {
                var indicatorWidth = alignIndicator.offsetWidth;
                var tooltipLeft = left;
                var mouseX = chartRect.left + window.pageXOffset + tooltip.caretX;
                var indicatorLeft = mouseX - tooltipLeft - indicatorWidth / 2;
                var minLeft = 4;
                var maxLeft = tooltipWidth - indicatorWidth - 4;
                indicatorLeft = Math.max(minLeft, Math.min(indicatorLeft, maxLeft));
                alignIndicator.style.left = indicatorLeft + "px";
            }
        };
    }
});
