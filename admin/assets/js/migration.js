(function ($) {
    function renderList(steps) {
        var $ul = $("#slimstat-migration-list").empty();
        var $online = $("#slimstat-online-migration-list").empty();
        var $optional = $("#slimstat-optional-migration-list").empty();
        // Render diagnostics first, then planned steps
        var diag = (SlimstatMigration && SlimstatMigration.diagnostics) || [];
        if (diag.length) {
            diag.forEach(function (d) {
                var $li = $("<li/>");
                var icon = d.exists ? "yes" : "warning";
                var color = d.exists ? "green" : "#d63638";
                $li.append('<span class="dashicons dashicons-' + icon + '" style="color:' + color + ';margin-right:6px;"></span>');
                $li.append("<code>" + d.key + "</code> ");
                $li.append('<span style="color:#666;">(' + d.columns + ")</span>");
                $ul.append($li);
            });
            // Separator line
            $ul.append('<li style="border-bottom:1px solid #eee;margin:6px 0;"></li>');
        }
        steps.forEach(function (s) {
            var $li = $("<li/>", { id: "slimstat-step-" + s.id, class: "slimstat-migration-step" });
            // A long description sits under a plain-text summary, in a "Details" disclosure.
            // desc stays html: index steps wrap the index and table names in <code>.
            var $label = $("<div/>", { class: "label" }).append(
                $("<div/>", { class: "slimstat-step-heading" }).append(
                    $("<strong/>").text(s.name),
                    $("<span/>", { class: "status", role: "status" })
                )
            );
            if (s.summary) {
                $label.append(
                    $("<p/>").text(s.summary),
                    $("<details/>").append(
                        $("<summary/>").text(SlimstatMigration.labels.details || "Details"),
                        $("<p/>", { html: s.desc })
                    )
                );
            } else {
                $label.append($("<p/>", { html: s.desc }));
            }
            $li.append($label);
            $li.append($("<p/>", { class: "slimstat-step-message", "aria-live": "polite" }));
            // An OFFERED step gets its own control and is skipped by "Start Migration".
            // Without the button it would be listed and unstartable, which is how the first
            // version of this shipped: excluded from the run loop and given nothing to replace
            // it, so "optional" meant "visible and impossible".
            if (s.optional) {
                $li.addClass(s.online ? "slimstat-step-optional slimstat-step-online" : "slimstat-step-optional");
                $li.append(
                    $("<button/>", {
                        class: "button slimstat-run-step",
                        type: "button",
                        "data-migration": s.id,
                        text: SlimstatMigration.labels.runThisStep || "Run this step"
                    })
                );
            }
            (s.optional ? (s.online && $online.length ? $online : $optional) : $ul).append($li);
        });
    }
    function setProgress(done, total) {
        // Multiply first, divide once. A progress bar is a percentage of two counts like any
        // other, and Math.round of a value one ULP below the half rounds the wrong way in V8 the
        // same as it does in PHP 8.4+. ADR-17; PITFALLS 72.
        var pct = total ? Math.round((100 * done) / total) : 0;
        var $wrap = $(".slimstat-migration .progress");
        $(".slimstat-migration .bar").css("width", pct + "%");
        $("#slimstat-progress-percent").text(pct + "%");
        $wrap.attr("aria-valuenow", pct);
    }
    function updateMetrics(done, total, startTs) {
        var remaining = Math.max(total - done, 0);
        $("#slimstat-metrics-total").text(total);
        $("#slimstat-metrics-completed").text(done);
        $("#slimstat-metrics-remaining").text(remaining);
        if (startTs) {
            var elapsedMs = Date.now() - startTs;
            var sec = Math.floor(elapsedMs / 1000);
            var mm = String(Math.floor(sec / 60)).padStart(2, "0");
            var ss = String(sec % 60).padStart(2, "0");
            $("#slimstat-metrics-elapsed").text(mm + ":" + ss);
        }
    }
    function setStatusBadge(state) {
        var $badge = $(".slimstat-status-badge");
        $badge.removeClass("slimstat-badge-idle slimstat-badge-running slimstat-badge-success slimstat-badge-error");
        if (state === "running") $badge.addClass("slimstat-badge-running").text(SlimstatMigration.labels.runningShort || "Running");
        else if (state === "success") $badge.addClass("slimstat-badge-success").text(SlimstatMigration.labels.done || "Done");
        else if (state === "error") $badge.addClass("slimstat-badge-error").text(SlimstatMigration.labels.failed || "Failed");
        else $badge.addClass("slimstat-badge-idle").text(SlimstatMigration.labels.idle || "Idle");
    }
    function setStatusText(state) {
        var $text = $(".slimstat-status-text");
        var label = $text.data("label-" + state) || "";
        if (label) $text.text(label);
    }
    // IIFE SCOPE, not runAll()'s. runStep() is called by BOTH the run loop and the
    // offered-step click handler, and that handler is a sibling of runAll() rather than
    // inside it — declaring these helpers in runAll() made the click handler throw
    // ReferenceError after it had already disabled the button and started the spinner, so
    // the offered migration was unrunnable and said nothing. `node --check` passes on that,
    // which is why a syntax gate could not see it.
    // Both migration requests: same endpoint, same nonce, same budget. The per-step call
    // is the one that matters — MigrationManager::runOne() is where the ALGORITHM=COPY
    // rebuild happens, so it is the request that meets a proxy's 504, not the final sweep.
    function postMigration(extra) {
        return $.ajax({
            url: SlimstatMigration.ajaxUrl,
            type: "POST",
            data: $.extend({ action: "slimstat_run_migrations", _ajax_nonce: SlimstatMigration.nonce }, extra || {}),
            // Without a timeout the request never settles and the spinner reads as
            // "still working" forever. 15 minutes is a rebuild budget, not a guess.
            timeout: 15 * 60 * 1000
        });
    }

    // Bounded on WALL CLOCK first, pass count second. "Keep going while the server says so"
    // is a loop whose exit condition lives on the other end of the network, so it needs a
    // bound on this side — and a pass count is not one: PASS_SECONDS bounds only the
    // stamping loop, while a pass also pays its ALTER and its probes, and postMigration's
    // own timeout is 15 minutes. 120 passes is therefore up to 30 hours, not the ~20
    // minutes the count suggests. The clock is what makes the stated bound true.
    var MAX_PASSES = 120;
    var MAX_RETRY_MS = 20 * 60 * 1000;

    function runStep(id, onSettled, pass, since) {
        pass = pass || 1;
        since = since || Date.now();

        postMigration({ migration: id }).done(function (resp) {
            var ok = !!(resp && resp.success);
            var more = !!(resp && resp.data && resp.data.remaining);

            if (ok && more && pass < MAX_PASSES && (Date.now() - since) < MAX_RETRY_MS) {
                runStep(id, onSettled, pass + 1, since);
                return;
            }

            var message = resp && resp.data;
            message = typeof message === "string" ? message : message && message.message;
            onSettled(ok && !more, ok && more ? SlimstatMigration.labels.notComplete :
                (!ok ? (typeof message === "string" && message ? message : SlimstatMigration.labels.notComplete) : null));
        }).fail(function (xhr, textStatus) {
            onSettled(null, transportMessage(xhr, textStatus));
        });
    }

    function transportMessage(xhr, textStatus) {
        if ("timeout" === textStatus) {
            return SlimstatMigration.labels.timedOut;
        }
        return SlimstatMigration.labels.requestFailed + " (" + ((xhr && xhr.status) || textStatus) + ")";
    }
    function setStepStatus(id, state, message) {
        var $step = $("#slimstat-step-" + id);
        var $status = $step.find(".status").attr("data-state", state).text(SlimstatMigration.labels[state]);
        if (state === "inProgress") $status.append($("<span/>", { class: "spinner is-active" }));
        var $message = $step.find(".slimstat-step-message").empty().text(message || "");
        var repairTarget = id === "repair-legacy-column-widths" ? "#slimstat-manual-column-repair" :
            (id === "add-user-agent-dimension" ? "#slimstat-manual-browser-repair" : null);
        if (state === "failed" && repairTarget && $(repairTarget).length) {
            $message.append(" ", $("<a/>", {
                href: repairTarget, text: SlimstatMigration.labels.repairHelp
            }));
        }
    }
    function setActionButtonsBusy(busy) {
        $("#slimstat-start-migration, #slimstat-run-online-optimizations, .slimstat-run-step").each(function () {
            var $b = $(this);
            if (busy) {
                $b.prop("disabled", true);
            } else if ("1" !== $b.attr("data-done")) {
                $b.prop("disabled", false);
            }
        });
    }

    function syncOnlineAllButton() {
        var remaining = $("#slimstat-online-migration-list .slimstat-run-step").filter(function () {
            return "1" !== $(this).attr("data-done");
        }).length;
        if (0 === remaining && $("#slimstat-online-migration-list .slimstat-run-step").length > 0) {
            $("#slimstat-run-online-optimizations").attr("data-done", "1").prop("disabled", true);
        }
    }

    function runAll() {
        // OWED ONLY. "Start Migration" applies what the site is owed; an offered step has its
        // own button. Filtering here rather than in the loop keeps `total` and the progress
        // bar honest — counting steps that will never run made the bar stop short of 100%.
        var steps = ((SlimstatMigration && SlimstatMigration.steps) || []).filter(function (s) {
            return !s.optional;
        });
        var i = 0,
            done = 0,
            total = steps.length;
        var startTs = Date.now();
        setActionButtonsBusy(true);
        setProgress(0, total);
        updateMetrics(0, total, startTs);
        setStatusBadge("running");
        setStatusText("running");
        updateStatus(SlimstatMigration.labels.running);
        var elapsedTimer = setInterval(function () {
            updateMetrics(done, total, startTs);
        }, 1000);

        // A long backfill cannot finish inside one request, and it must not pretend to.
        //
        // The server now answers `remaining: true` when a step made progress but has more to
        // do. Before that, a pass that stamped 500 tuples correctly and left 4,000 returned
        // false, the UI painted it red as "Failed", and the admin was given no reason to think
        // clicking again would help. Re-posting the SAME step is the whole fix: each pass takes
        // and releases its own single-flight claim, so a stalled pass cannot deadlock the next.
        //
        // One exit for "the run is over". Badge, text and button state are decided here and
        // nowhere else — two hand-written copies is how the else branch came to claim success.
        function finishRun(state, message) {
            updateStatus(message);
            $("#slimstat-status-note").removeClass("notice-info notice-error notice-success").addClass("error" === state ? "notice-error" : "notice-success");
            $("#slimstat-back-dashboard").show();
            if ("error" !== state) {
                $("#slimstat-start-migration").attr("data-done", "1");
            }
            $("#slimstat-start-migration").toggle("error" === state);
            setActionButtonsBusy(false);
            $(".spinner").removeClass("is-active");
            setStatusBadge(state);
            setStatusText("error" === state ? "failed" : "done");
            updateMetrics(done, total, startTs);
            clearInterval(elapsedTimer);
        }

        function next() {
            if (i >= total) {
                // All individual steps completed, now run the final migration
                postMigration().done(function (resp) {
                    var success = !!(resp && resp.success);
                    var data = resp && resp.data;

                    if (success && data && data.all_complete) {
                        finishRun("success", data.message || SlimstatMigration.labels.allFinished);

                        // Keep the completed state visible for review.
                        $("#slimstat-status-note").removeClass("notice-info notice-error").addClass("notice-success");
                        $(".slimstat-migration-notice-show").remove();
                    } else {
                        // Reached exactly when the run did not complete.
                        finishRun("error", (data && data.message) || SlimstatMigration.labels.notComplete);
                    }
                }).fail(function (xhr, textStatus) {
                    finishRun("error", transportMessage(xhr, textStatus));
                });
                return;
            }
            var step = steps[i];
            setStepStatus(step.id, "inProgress");
            runStep(step.id, function (ok, message) {
                if (null === ok) {
                    setStepStatus(step.id, "failed", message);
                    // Deliberately does NOT call next(). A transport failure means this step's
                    // outcome is unknown — it may still be running server-side — and starting
                    // the next rebuild concurrently with one that may be alive is the exact
                    // contention the single-flight claim exists to prevent.
                    finishRun("error", message);
                    return;
                }

                setStepStatus(step.id, ok ? "done" : "failed", message);
                done += ok ? 1 : 0;
                setProgress(done, total);
                updateMetrics(done, total, startTs);
                if (!ok) {
                    setStatusBadge("error");
                    setStatusText("failed");
                    $("#slimstat-status-note")
                        .removeClass("notice-info")
                        .addClass("notice-error")
                        .text(message || SlimstatMigration.labels.failedHelp || "A step failed. Please check logs and retry.");
                }
                i++;
                next();
            });
        }
        next();
    }
    function runOnlineOptimizations() {
        var queue = ((SlimstatMigration && SlimstatMigration.steps) || []).filter(function (s) {
            if (!s.optional || !s.online) {
                return false;
            }
            var $btn = $("#slimstat-step-" + s.id + " .slimstat-run-step");
            return "1" !== $btn.attr("data-done");
        });
        var $status = $("#slimstat-online-status");
        if (!queue.length) {
            syncOnlineAllButton();
            $status.removeClass("is-error").addClass("is-done").text(SlimstatMigration.labels.onlineOptimizationsDone || "All selected online optimizations are complete.");
            return;
        }

        setActionButtonsBusy(true);
        $status.removeClass("is-error is-done").text(SlimstatMigration.labels.runningOnlineOptimizations || "Running online optimizations…");

        var idx = 0;
        function nextOnline() {
            if (idx >= queue.length) {
                syncOnlineAllButton();
                setActionButtonsBusy(false);
                $status.removeClass("is-error").addClass("is-done").text(SlimstatMigration.labels.onlineOptimizationsDone || "All selected online optimizations are complete.");
                return;
            }
            var step = queue[idx];
            var $stepBtn = $("#slimstat-step-" + step.id + " .slimstat-run-step");
            setStepStatus(step.id, "inProgress");
            runStep(step.id, function (ok, message) {
                if (null === ok || !ok) {
                    setStepStatus(step.id, "failed", message);
                    setActionButtonsBusy(false);
                    $status.removeClass("is-done").addClass("is-error").text(message || SlimstatMigration.labels.onlineOptimizationsFailed || "An online optimization could not complete.");
                    return;
                }
                setStepStatus(step.id, "done");
                $stepBtn.attr("data-done", "1").prop("disabled", true);
                idx++;
                nextOnline();
            });
        }
        nextOnline();
    }

    function updateStatus(text) {
        $("#slimstat-status-note").text(text);
    }
    $(function () {
        var allSteps = (SlimstatMigration && SlimstatMigration.steps) || [];
        renderList(allSteps);
        // Initialize required-step metrics from required steps only (excluding optional rows).
        var initialTotal = allSteps.filter(function (s) {
            return !s.optional;
        }).length;
        updateMetrics(0, initialTotal, null);
        setProgress(0, initialTotal);
        $("#slimstat-start-migration").on("click", function (e) {
            e.preventDefault();
            $(this).prop("disabled", true);
            $(this).find(".spinner").addClass("is-active");
            runAll();
        });

        $("#slimstat-run-online-optimizations").on("click", function (e) {
            e.preventDefault();
            runOnlineOptimizations();
        });

        // One OFFERED step, started deliberately by the admin. Posts the same endpoint with the
        // same nonce and the same 15-minute budget as a step inside the run loop — the work is
        // identical, only the decision to do it differs.
        $(document).on("click", ".slimstat-run-step", function (e) {
            e.preventDefault();

            var $btn = $(this);
            var id = $btn.data("migration");
            setActionButtonsBusy(true);
            setStepStatus(id, "inProgress");

            // Same runner as a step inside the run loop. The offered steps are the two that
            // rebuild whole tables, so they are the ones most likely to need several passes —
            // running them through a second, simpler request handler is how the two paths
            // would drift.
            runStep(id, function (ok, message) {
                if (null === ok || !ok) {
                    setStepStatus(id, "failed", message);
                    setActionButtonsBusy(false);
                    return;
                }

                setStepStatus(id, "done");
                // Re-enabled only on failure, so a completed step cannot be started twice by
                // a second click while the page still shows it.
                $btn.attr("data-done", "1").prop("disabled", true);
                syncOnlineAllButton();
                setActionButtonsBusy(false);
            });
        });

    });
})(jQuery);
