/**
 * SlimStat Date Range Picker
 * Replaces the current SlimStat date selector with a unified dropdown date-range picker
 * Based on Statistics plugin style with SlimStat customizations
 */

jQuery(document).ready(function($) {
    'use strict';

    // Clear sessionStorage on actual page refresh (not on navigation)
    // This ensures date selection doesn't persist after user manually refreshes the page
    (function() {
        var isReload = false;

        // Check using Performance API (modern browsers)
        if (window.performance) {
            if (performance.navigation && performance.navigation.type === 1) {
                // Legacy API: Type 1 = reload
                isReload = true;
            } else if (performance.getEntriesByType) {
                // Modern API
                var perfEntries = performance.getEntriesByType('navigation');
                if (perfEntries && perfEntries.length > 0 && perfEntries[0].type === 'reload') {
                    isReload = true;
                }
            }
        }

        if (isReload) {
            sessionStorage.removeItem('slimstat_date_range');
        }
    })();

    // Configuration
    const CONFIG = {
        SELECTORS: {
            dateFilters: '#slimstat-date-filters',
            dateButton: '.slimstat-date-range-btn',
            dateInput: '.slimstat-date-range-input',
            dateForm: '#slimstat-filters-form',
            clearCacheBtn: '#slimstat-clear-cache'
        },
        CLASSES: {
            daterangepicker: 'slimstat-daterangepicker',
            active: 'active'
        },
        DATE_FORMAT: SlimStatDatePicker.options?.date_format || 'YYYY-MM-DD',
        SERVER_FORMAT: 'YYYY-MM-DD'
    };

    // Global variables
    const wpTimezone = SlimStatDatePicker.options?.wp_timezone || null;
    const configuredWeekStart = Number(SlimStatDatePicker.options?.start_of_week);
    const startOfWeek = Number.isInteger(configuredWeekStart) && configuredWeekStart >= 0 && configuredWeekStart <= 6 ? configuredWeekStart : 1;
    let validTimezone = wpTimezone;

    // Initialize moment locale with WordPress week start
    if (typeof moment !== 'undefined') {
        moment.updateLocale(moment.locale(), {
            // Month names in the site language, for formats such as "F j, Y".
            months: SlimStatDatePicker.strings.months,
            monthsShort: SlimStatDatePicker.strings.months_short,
            week: {
                dow: startOfWeek
            }
        });
    }

    /**
     * Normalize date to site timezone
     */
    function normalizeDate(date, timezone) {
        if (!date) return null;

        let normalizedDate;
        if (timezone && (timezone.startsWith('UTC') || timezone.startsWith('+') || timezone.startsWith('-'))) {
            const offset = timezone.startsWith('UTC') ? timezone.replace('UTC', '') : timezone;
            normalizedDate = moment(date).utcOffset(offset);
        } else if (moment.tz && moment.tz.zone(timezone)) {
            normalizedDate = moment(date).tz(timezone);
        } else {
            normalizedDate = moment(date).utc();
        }

        return normalizedDate.clone().startOf('day');
    }

    /**
     * Get local time based on WordPress timezone
     */
    function getLocalTime() {
        if (validTimezone) {
            if (validTimezone.startsWith('UTC') || validTimezone.startsWith('+') || validTimezone.startsWith('-')) {
                const offset = validTimezone.startsWith('UTC') ? validTimezone.replace('UTC', '') : validTimezone;
                return moment().utcOffset(offset);
            } else if (moment.tz && moment.tz.zone(validTimezone)) {
                return moment().tz(validTimezone);
            }
        }
        return moment();
    }

    /**
     * Get preset date ranges
     */
    function getPresetRanges() {
        const localTime = getLocalTime();

        return {
            [SlimStatDatePicker.strings.today]: [
                normalizeDate(localTime.clone(), validTimezone),
                normalizeDate(localTime.clone(), validTimezone)
            ],
            [SlimStatDatePicker.strings.yesterday]: [
                normalizeDate(localTime.clone().subtract(1, 'days'), validTimezone),
                normalizeDate(localTime.clone().subtract(1, 'days'), validTimezone)
            ],
            [SlimStatDatePicker.strings.this_week]: [
                normalizeDate(localTime.clone().startOf('week'), validTimezone),
                normalizeDate(localTime.clone().endOf('week'), validTimezone)
            ],
            [SlimStatDatePicker.strings.last_week]: [
                normalizeDate(localTime.clone().subtract(1, 'week').startOf('week'), validTimezone),
                normalizeDate(localTime.clone().subtract(1, 'week').endOf('week'), validTimezone)
            ],
            [SlimStatDatePicker.strings.this_month]: [
                normalizeDate(localTime.clone().startOf('month'), validTimezone),
                normalizeDate(localTime.clone().endOf('month'), validTimezone)
            ],
            [SlimStatDatePicker.strings.last_month]: [
                normalizeDate(localTime.clone().subtract(1, 'month').startOf('month'), validTimezone),
                normalizeDate(localTime.clone().subtract(1, 'month').endOf('month'), validTimezone)
            ],
            [SlimStatDatePicker.strings.last_7_days]: [
                normalizeDate(localTime.clone().subtract(6, 'days'), validTimezone),
                normalizeDate(localTime.clone(), validTimezone)
            ],
            [SlimStatDatePicker.strings.last_28_days]: [
                normalizeDate(localTime.clone().subtract(27, 'days'), validTimezone),
                normalizeDate(localTime.clone(), validTimezone)
            ],
            [SlimStatDatePicker.strings.last_30_days]: [
                normalizeDate(localTime.clone().subtract(29, 'days'), validTimezone),
                normalizeDate(localTime.clone(), validTimezone)
            ],
            [SlimStatDatePicker.strings.last_90_days]: [
                normalizeDate(localTime.clone().subtract(89, 'days'), validTimezone),
                normalizeDate(localTime.clone(), validTimezone)
            ],
            [SlimStatDatePicker.strings.last_6_months]: [
                normalizeDate(localTime.clone().subtract(6, 'months'), validTimezone),
                normalizeDate(localTime.clone(), validTimezone)
            ],
            [SlimStatDatePicker.strings.this_year]: [
                normalizeDate(localTime.clone().startOf('year'), validTimezone),
                normalizeDate(localTime.clone().endOf('year'), validTimezone)
            ]
        };
    }

    /**
     * Format date range for display
     */
    function formatDateRange(startDate, endDate, label) {
        if (!startDate || !endDate) return label || '';

        const start = moment(startDate).format(CONFIG.DATE_FORMAT);
        const end = moment(endDate).format(CONFIG.DATE_FORMAT);

        if (start === end) {
            return `${label} \u2068${start}\u2069`;
        }

        return `${label} \u2068${start}\u2069 – \u2068${end}\u2069`;
    }

    /**
     * Get current date range from URL or default
     */
    function getCurrentDateRange() {
        const urlParams = new URLSearchParams(window.location.search);
        const type = urlParams.get('type');
        const fromParam = urlParams.get('from');
        const toParam = urlParams.get('to');

        // If URL has date parameters, use them (takes precedence, e.g., shared URLs)
        if (type && type !== 'custom') {
            const presetLabel = getPresetLabel(type);
            if (presetLabel) {
                const presetRanges = getPresetRanges();
                const range = presetRanges[presetLabel];
                if (range && Array.isArray(range) && range.length === 2) {
                    return {
                        startDate: range[0],
                        endDate: range[1],
                        preset: type
                    };
                }
            }
        }

        if (fromParam && toParam) {
            const localTime = getLocalTime();
            const fromDate = normalizeDate(moment(fromParam, CONFIG.SERVER_FORMAT), validTimezone);
            const toDate = normalizeDate(moment(toParam, CONFIG.SERVER_FORMAT), validTimezone);
            return {
                startDate: fromDate,
                endDate: toDate,
                preset: 'custom'
            };
        }

        // Saved filters use native fs[date] fields rather than from/to. The
        // server has already resolved those fields and the site timezone.
        const $resolved = $(CONFIG.SELECTORS.dateInput);
        const resolvedStart = moment($resolved.attr('data-start'), CONFIG.SERVER_FORMAT, true);
        const resolvedEnd = moment($resolved.attr('data-end'), CONFIG.SERVER_FORMAT, true);
        if (resolvedStart.isValid() && resolvedEnd.isValid()) {
            return {
                startDate: normalizeDate(resolvedStart, validTimezone),
                endDate: normalizeDate(resolvedEnd, validTimezone),
                preset: 'custom'
            };
        }

        // Check sessionStorage for persisted date range (navigation between pages)
        const savedRange = sessionStorage.getItem('slimstat_date_range');
        if (savedRange) {
            try {
                const parsed = JSON.parse(savedRange);
                // Validate saved data
                if (parsed.startDate && parsed.endDate && parsed.preset) {
                    return {
                        startDate: moment(parsed.startDate),
                        endDate: moment(parsed.endDate),
                        preset: parsed.preset
                    };
                }
            } catch (e) {
                // If parsing fails, use default
                console.warn('SlimStat: Could not parse saved date range', e);
            }
        }

        // Default to Last 28 Days preset
        const presetLabel = getPresetLabel('last_28_days');
        const presetRanges = getPresetRanges();
        const range = presetRanges[presetLabel];
        if (range && Array.isArray(range) && range.length === 2) {
            return {
                startDate: range[0],
                endDate: range[1],
                preset: 'last_28_days'
            };
        }

		// Final fallback
		const localTime = getLocalTime();
		return {
			startDate: normalizeDate(localTime.clone().subtract(27, 'days'), validTimezone),
			endDate: normalizeDate(localTime.clone(), validTimezone),
			preset: 'last_28_days'
		};
    }

    /**
     * Detect preset type from chosen label
     */
    function detectPresetType(chosenLabel) {
        const labelMap = {
            [SlimStatDatePicker.strings.today]: 'today',
            [SlimStatDatePicker.strings.yesterday]: 'yesterday',
            [SlimStatDatePicker.strings.this_week]: 'this_week',
            [SlimStatDatePicker.strings.last_week]: 'last_week',
            [SlimStatDatePicker.strings.this_month]: 'this_month',
            [SlimStatDatePicker.strings.last_month]: 'last_month',
            [SlimStatDatePicker.strings.last_7_days]: 'last_7_days',
            [SlimStatDatePicker.strings.last_28_days]: 'last_28_days',
            [SlimStatDatePicker.strings.last_30_days]: 'last_30_days',
            [SlimStatDatePicker.strings.last_90_days]: 'last_90_days',
            [SlimStatDatePicker.strings.last_6_months]: 'last_6_months',
            [SlimStatDatePicker.strings.this_year]: 'this_year'
        };

        return labelMap[chosenLabel] || 'custom';
    }

    /**
     * Get preset label from preset type
     */
    function getPresetLabel(presetType) {
        const typeMap = {
            'today': SlimStatDatePicker.strings.today,
            'yesterday': SlimStatDatePicker.strings.yesterday,
            'this_week': SlimStatDatePicker.strings.this_week,
            'last_week': SlimStatDatePicker.strings.last_week,
            'this_month': SlimStatDatePicker.strings.this_month,
            'last_month': SlimStatDatePicker.strings.last_month,
            'last_7_days': SlimStatDatePicker.strings.last_7_days,
            'last_28_days': SlimStatDatePicker.strings.last_28_days,
            'last_30_days': SlimStatDatePicker.strings.last_30_days,
            'last_90_days': SlimStatDatePicker.strings.last_90_days,
            'last_6_months': SlimStatDatePicker.strings.last_6_months,
            'this_year': SlimStatDatePicker.strings.this_year
        };

        return typeMap[presetType] || null;
    }

    /**
     * Generate SlimStat compatible URL with date filters
     */
    function generateSlimStatUrl(startDate, endDate, presetType = null) {
        const url = new URL(window.location);

        // Drilldowns and saved segments submit filters by POST, so the URL alone
        // cannot carry them into a new date range. The rendered form is authoritative.
        $('#slimstat-filters-form .slimstat-post-filter').each(function() {
            if ($(this).hasClass('slimstat-date-filter') || this.name === 'fs[start_from]') {
                url.searchParams.delete(this.name);
            } else {
                url.searchParams.set(this.name, this.value);
            }
        });

        // Clear existing date-related parameters
        url.searchParams.delete('from');
        url.searchParams.delete('to');
        url.searchParams.delete('type');

        // Remove existing SlimStat date filters
        const paramsToDelete = [];
        for (const [key, value] of url.searchParams.entries()) {
            if (key.startsWith('fs[') && (key.includes('strtotime') || key.includes('interval'))) {
                paramsToDelete.push(key);
            }
        }
        paramsToDelete.forEach(param => url.searchParams.delete(param));

        // Add type parameter
        if (presetType && presetType !== 'custom') {
            url.searchParams.set('type', presetType);
        } else {
            // For custom ranges, add from/to parameters
            url.searchParams.set('from', moment(startDate).format(CONFIG.SERVER_FORMAT));
            url.searchParams.set('to', moment(endDate).format(CONFIG.SERVER_FORMAT));
            url.searchParams.set('type', 'custom');
        }

        return url.toString();
    }

    /**
     * Update URL parameters with new date range (for history management)
     */
    function updateURL(startDate, endDate, presetType = null) {
        const url = new URL(window.location);

        // Clear existing date-related parameters
        url.searchParams.delete('from');
        url.searchParams.delete('to');
        url.searchParams.delete('type');

        // Add type parameter
        if (presetType && presetType !== 'custom') {
            url.searchParams.set('type', presetType);
        } else {
            // For custom ranges, add from/to parameters
            url.searchParams.set('from', moment(startDate).format(CONFIG.SERVER_FORMAT));
            url.searchParams.set('to', moment(endDate).format(CONFIG.SERVER_FORMAT));
            url.searchParams.set('type', 'custom');
        }

        // Update browser history without reload
        window.history.pushState({}, '', url.toString());

        // Emit custom event for other components
        $(document).trigger('slimstat:dateRangeChanged', {
            startDate: moment(startDate).format(CONFIG.SERVER_FORMAT),
            endDate: moment(endDate).format(CONFIG.SERVER_FORMAT),
            presetType: presetType
        });
    }

    /**
     * Find the existing date range picker UI
     */
    function findDateRangePicker() {
        const $dateFilters = $(CONFIG.SELECTORS.dateFilters);
        if (!$dateFilters.length) {
            console.warn('SlimStat DatePicker: #slimstat-date-filters not found');
            return null;
        }

        // The date range picker should already be in the HTML from PHP
        const $picker = $dateFilters.find('.slimstat-date-range-picker');
        if (!$picker.length) {
            console.warn('SlimStat DatePicker: .slimstat-date-range-picker not found in HTML');
            console.log('Available elements in date filters:', $dateFilters.html());
            return null;
        }

        console.log('SlimStat DatePicker: Found date range picker element');

        // Make sure the legacy dropdown is hidden
        $dateFilters.find('.legacy-dropdown').hide();

        return $picker;
    }

    /**
     * Initialize the daterangepicker
     */
    function initializeDateRangePicker() {
        const $picker = findDateRangePicker();
        if (!$picker) return;

        const $button = $picker.find(CONFIG.SELECTORS.dateButton);
        const $input = $picker.find(CONFIG.SELECTORS.dateInput);

        // Validate timezone
        if (wpTimezone && (wpTimezone.startsWith('+') || wpTimezone.startsWith('-'))) {
            validTimezone = `UTC${wpTimezone}`;
        } else if (!moment.tz || !moment.tz.zone(validTimezone)) {
            validTimezone = 'UTC';
        }

        const ranges = getPresetRanges();
        const currentRange = getCurrentDateRange();

        // A range resolved from the URL or a saved filter can still be a preset; name it
        // as the picker will highlight it, not "Custom range".
        if (currentRange.preset === 'custom') {
            const day = (date) => moment(date).format(CONFIG.SERVER_FORMAT);
            const match = Object.keys(ranges).find((key) => day(ranges[key][0]) === day(currentRange.startDate) && day(ranges[key][1]) === day(currentRange.endDate));
            if (match) {
                currentRange.preset = detectPresetType(match);
            }
        }

        // Click handler for button
        $button.on('click', function(e) {
            e.preventDefault();
            $input.trigger('click');
        });

        // Initialize daterangepicker
        const datePickerOptions = {
            autoApply: false, // We'll handle apply logic manually for better control
            ranges: ranges,
            locale: {
                daysOfWeek: SlimStatDatePicker.strings.weekdays,
                monthNames: SlimStatDatePicker.strings.months,
                firstDay: startOfWeek,
                direction: document.documentElement.dir === 'rtl' ? 'rtl' : 'ltr',
                customRangeLabel: SlimStatDatePicker.strings.custom_range,
                format: CONFIG.DATE_FORMAT,
                cancelLabel: SlimStatDatePicker.strings.cancel,
                applyLabel: SlimStatDatePicker.strings.apply
            },
            startDate: currentRange.startDate,
            endDate: currentRange.endDate,
            maxDate: moment(),
            opens: 'right',
            drops: 'down',
            showCustomRangeLabel: true,
            alwaysShowCalendars: false, // Only show calendars for custom range
            parentEl: 'body', // Attach to body for better positioning
            singleDatePicker: false,
            showDropdowns: false,
            autoUpdateInput: false
        };

        $input.daterangepicker(datePickerOptions);

        const picker = $input.data('daterangepicker');
        picker.container.find('.ranges li').each(function() {
            // The vendor reads the clicked element's range key, including nested buttons.
            $(this).wrapInner($('<button type="button"></button>').attr('data-range-key', $(this).attr('data-range-key')));
        });
        // Native date fields provide a keyboard alternative to the vendor's pointer-only calendars.
        const $dates = $('<div class="slimstat-custom-dates"></div>').insertBefore(picker.container.find('.drp-calendar').first());
        const dateField = (label) => $('<input type="date" required>').appendTo($('<label></label>').text(label).appendTo($dates));
        const $start = dateField(SlimStatDatePicker.strings.start_date);
        const $end = dateField(SlimStatDatePicker.strings.end_date);
        function syncDateFields() {
            // Clicking the first calendar day leaves the end date pending.
            $start.val(picker.startDate.format(CONFIG.SERVER_FORMAT)).attr('max', (picker.endDate || picker.maxDate).format(CONFIG.SERVER_FORMAT));
            $end.val(picker.endDate ? picker.endDate.format(CONFIG.SERVER_FORMAT) : '').attr({ min: picker.startDate.format(CONFIG.SERVER_FORMAT), max: picker.maxDate.format(CONFIG.SERVER_FORMAT) });
        }
        $dates.on('change', 'input', function() {
            $start.attr('max', $end.val() || picker.maxDate.format(CONFIG.SERVER_FORMAT));
            $end.attr('min', $start.val());
            const valid = $start[0].checkValidity() && $end[0].checkValidity();
            picker.container.find('.applyBtn').prop('disabled', !valid);
            if (!valid) {
                $start[0].reportValidity() && $end[0].reportValidity();
                return;
            }
            picker.setStartDate(moment($start.val(), CONFIG.SERVER_FORMAT, true));
            picker.setEndDate(moment($end.val(), CONFIG.SERVER_FORMAT, true));
            picker.updateView();
        });
        // Calendar selection redraws its clicked cell before a click can bubble.
        const updatePickerView = picker.updateView;
        picker.updateView = function() {
            updatePickerView.call(this);
            syncDateFields();
        };

        // Set initial button label based on current range
        const initialLabel = currentRange.preset && currentRange.preset !== 'custom'
            ? getPresetLabel(currentRange.preset)
            : SlimStatDatePicker.strings.custom_range;
        const displayLabel = formatDateRange(currentRange.startDate, currentRange.endDate, initialLabel);
        $button.find('.date-label').text(displayLabel);

        // Add custom CSS class to the daterangepicker and handle calendar visibility
        $input.on('show.daterangepicker', function(ev, picker) {
            syncDateFields();
            // maxDate can make different presets identical; retain the button's resolved selection.
            const resolvedLabel = getPresetLabel(currentRange.preset) || SlimStatDatePicker.strings.custom_range;
            picker.chosenLabel = resolvedLabel;
            picker.container.find('.ranges li').removeClass('active')
                .filter(function() { return $(this).attr('data-range-key') === resolvedLabel; })
                .addClass('active');
            picker.container.addClass(CONFIG.CLASSES.daterangepicker);
            $button.addClass(CONFIG.CLASSES.active);
            $button.attr('aria-expanded', 'true');

            function positionPicker() {
                const rect = $button[0].getBoundingClientRect();
                const toolbar = document.getElementById('wpadminbar');
                const topEdge = Math.max(8, (toolbar ? toolbar.getBoundingClientRect().bottom : 0) + 8);
                picker.container.css({ position: 'fixed', 'box-sizing': 'border-box', 'max-width': 'calc(100vw - 16px)', 'max-height': Math.max(0, window.innerHeight - topEdge - 8), 'overflow-y': 'auto', 'z-index': 9999 });
                const width = picker.container.outerWidth();
                const desired = document.documentElement.dir === 'rtl' ? rect.right - width : rect.left;
                picker.container.css({ top: Math.max(topEdge, Math.min(rect.bottom + 8, window.innerHeight - picker.container.outerHeight() - 8)), left: Math.max(8, Math.min(desired, window.innerWidth - width - 8)), right: 'auto' });
            }
            requestAnimationFrame(positionPicker);
            $(window).off('.slimstatPickerPosition').on('resize.slimstatPickerPosition scroll.slimstatPickerPosition', positionPicker);
            $input.one('hide.daterangepicker', () => $(window).off('.slimstatPickerPosition'));
            picker.container.off('click.slimstatPickerPosition').on('click.slimstatPickerPosition', () => requestAnimationFrame(positionPicker));

            // Check if current selection is a custom range
            const isCustomRange = currentRange.preset === 'custom';

            if (isCustomRange) {
                // Show calendars and buttons for custom range
                picker.container.addClass('custom-range-active');
                picker.container.find('.drp-buttons').show();
            } else {
                // Initially hide calendars and Apply/Cancel buttons (preset ranges auto-apply)
                picker.container.removeClass('custom-range-active');
                picker.container.find('.drp-buttons').hide();
            }

            // Add click handlers to range options to show/hide calendars
            picker.container.find('.ranges li').off('click.slimstatRange').on('click.slimstatRange', function() {
                const rangeText = $(this).attr('data-range-key') || $(this).text().trim();
                const customRangeLabel = SlimStatDatePicker.strings.custom_range;

                if (rangeText === customRangeLabel) {
                    // Show calendars for custom range
                    picker.container.addClass('custom-range-active');
                    // Show Apply/Cancel buttons for custom range
                    picker.container.find('.drp-buttons').show();
                    syncDateFields();
                    $start.trigger('focus');
                } else {
                    // Hide calendars for preset ranges
                    picker.container.removeClass('custom-range-active');
                    // Hide Apply/Cancel buttons for preset ranges
                    picker.container.find('.drp-buttons').hide();

                    // The vendor's range handler applies the selected preset.
                }
            });

            // Clear cache is an action, not a range: it sits in a footer below the presets and calendars.
            if (picker.container.find(CONFIG.SELECTORS.clearCacheBtn).length === 0) {
                const $clearBtn = $('<button type="button" class="button-link" id="slimstat-clear-cache"></button>')
                    .text(SlimStatDatePicker.strings.clear_cache);
                picker.container.append($('<div class="slimstat-clear-cache-wrap">').append($clearBtn));
            }

            // No footer buttons needed - preset ranges auto-apply, custom ranges use built-in Apply/Cancel
        });

        // Handle date range application (both preset and custom ranges)
        $input.on('apply.daterangepicker', function(ev, picker) {
            const startDate = picker.startDate;
            const endDate = picker.endDate;
            const chosenLabel = picker.chosenLabel || SlimStatDatePicker.strings.custom_range;
            const customRangeLabel = SlimStatDatePicker.strings.custom_range;

            // Update button label
            const displayLabel = formatDateRange(startDate, endDate, chosenLabel);
            $button.find('.date-label').text(displayLabel);

            // Determine preset type from chosen label
            const presetType = detectPresetType(chosenLabel);

            // Save date range to sessionStorage for persistence across page navigation
            const dateRangeData = {
                startDate: startDate.format(CONFIG.SERVER_FORMAT),
                endDate: endDate.format(CONFIG.SERVER_FORMAT),
                preset: presetType
            };
            sessionStorage.setItem('slimstat_date_range', JSON.stringify(dateRangeData));

            // Generate the proper SlimStat URL with date filters
            const targetUrl = generateSlimStatUrl(startDate, endDate, presetType);

            // Navigate to the new URL
            window.location.href = targetUrl;
        });

        $input.on('hide.daterangepicker', function() {
            $button.removeClass(CONFIG.CLASSES.active);
            $button.attr('aria-expanded', 'false');
        });

        // Keyboard navigation
        $button.on('keydown', function(e) {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                $input.trigger('click');
            }
        });

        // Accessibility improvements
        $input.on('show.daterangepicker', function(ev, picker) {
            // Focus management
            picker.container.find('.ranges button').first().focus();

            // Arrow key navigation for ranges
            picker.container.find('.ranges button').off('keydown.slimstatRange').on('keydown.slimstatRange', function(e) {
                const $items = picker.container.find('.ranges button');
                const currentIndex = $items.index(this);

                switch(e.key) {
                    case 'ArrowDown':
                        e.preventDefault();
                        const nextIndex = (currentIndex + 1) % $items.length;
                        $items.eq(nextIndex).focus();
                        break;
                    case 'ArrowUp':
                        e.preventDefault();
                        const prevIndex = currentIndex === 0 ? $items.length - 1 : currentIndex - 1;
                        $items.eq(prevIndex).focus();
                        break;
                    case 'Home':
                        e.preventDefault();
                        $items.first().focus();
                        break;
                    case 'End':
                        e.preventDefault();
                        $items.last().focus();
                        break;
                    case ' ':
                    case 'Enter':
                        e.preventDefault();
                        $(this).trigger("click");
                        break;
                }
            });
        });
        picker.container.on('keydown.slimstatRange', function(e) {
            if (e.key === 'Escape') {
                e.preventDefault();
                picker.hide();
                $button.focus();
            }
        });
    }


    /**
     * Handle form submission to preserve other filters
     */
    function handleFormSubmission() {
        $(document).on('slimstat:dateRangeChanged', function(event, data) {
            // Update hidden form fields if they exist
            const $form = $(CONFIG.SELECTORS.dateForm);

            // Remove existing date filter inputs
            $form.find('input[name*="fs["]').filter(function() {
                return this.name.includes('day') || this.name.includes('month') || this.name.includes('year') || this.name.includes('interval');
            }).remove();

            // Add new date range as interval filter (SlimStat style)
            const startDate = moment(data.startDate);
            const endDate = moment(data.endDate);
            const intervalDays = endDate.diff(startDate, 'days') + 1;

            // Add hidden inputs for the new date range
            $form.append(`<input type="hidden" name="fs[strtotime]" value="equals ${data.endDate}" />`);
            $form.append(`<input type="hidden" name="fs[interval]" value="equals -${intervalDays}" />`);
        });
    }

    // Initialize everything when DOM is ready
    function init() {
        // Settings pages share these assets but have no report date filter.
        if (!$(CONFIG.SELECTORS.dateFilters).length) return;
        console.log('SlimStat DatePicker: Initializing...');

        if (typeof moment === 'undefined') {
            console.error('SlimStat DatePicker: Moment.js is required');
            return;
        }

        if (typeof $.fn.daterangepicker === 'undefined') {
            console.error('SlimStat DatePicker: daterangepicker is required');
            return;
        }

        if (typeof SlimStatDatePicker === 'undefined') {
            console.error('SlimStat DatePicker: SlimStatDatePicker object not found');
            return;
        }

        console.log('SlimStat DatePicker: Dependencies loaded successfully');
        initializeDateRangePicker();
        handleFormSubmission();
    }

    // Initialize
    init();

    // Public API
    window.SlimStatDateRangePicker = {
        init: init,
        clearCache: function() {
            // Use existing global click handler in admin.js
            const $btn = jQuery(CONFIG.SELECTORS.clearCacheBtn);
            if ($btn.length) {
                $btn.trigger('click');
            }
        },
        updateURL: updateURL,
        getCurrentDateRange: getCurrentDateRange
    };
});
