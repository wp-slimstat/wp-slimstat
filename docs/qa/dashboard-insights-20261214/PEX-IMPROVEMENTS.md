# PEX feedback — SlimStat placements

This report concerns the PEX testing framework, not SlimStat implementation changes. No PEX framework source was changed. Runs used the local PEX server, authenticated disposable WordPress site, synthetic analytics, and the functionality, UX/UI, and conversion pillars. Findings below distinguish confirmed framework behavior from mission-authoring mistakes.

## 1. Mobile scrolling can skip the goal and repeatedly target a non-scrollable element

- **Reproduction:** Run the Dashboard FREE mobile mission at 390 × 844, starting at `/wp-admin/index.php`. Ask the worker to find “SlimStat: today at a glance” and read its top pages. Use run `03a1547cd384455ea9722e5cb1d559db` as the recorded example.
- **Evidence:** The first target was unnamed `pex71`, a div at document y=3097 with `scrollable:false`. Targeted scrolling moved the document directly to y=3303, skipping the new widget at approximately y=1597. Subsequent actions targeted an older chart region without advancing the document. Artifacts are under `pex-data/artifacts/03a1547cd384455ea9722e5cb1d559db/`.
- **Impact:** The worker interpreted an off-screen, intentionally deferred panel as stuck loading. A direct mobile browser check scrolled the actual panel into view, received an HTTP 200 analytics response, and displayed the expected 18 visits and 36 pageviews. The required scenario oracle correctly prevented a false pass; the worker's diagnosis was unreliable.
- **Recommendation:** Reject scroll targets marked non-scrollable. Prefer bounded document scrolling, inspect each viewport, and detect repeated actions with no scroll-position change. Do not diagnose loading failure until the target region has actually been visible. Expose viewport intersection alongside element geometry.
- **Workaround tested:** A follow-up mission explicitly requests 300-pixel document scrolling and inspection after each step. The rerun `59e3a961213e40b1ae46b2dc30a1ce0b` completed all scenario checks, including navigation to Overview. The original failure remains recorded.

## 2. AI-provider timeouts obscure otherwise usable browser evidence

- **Reproduction/evidence:** Earlier local runs using Codex dynamic selection and a fixed `gpt-5.6-sol` model timed out during worker decisions. The fixed-model run `07e4ef0345d84c3d8c5503773503ac07` recorded an approximately 110.9-second timeout; complete run records are retained in this directory. Claude dynamic selection proceeded on the same target.
- **Impact:** The mission can consume its wall-clock budget without testing the next interaction. This is an execution limitation, not a product failure.
- **Recommendation:** Expose decision-call deadlines and retry/fallback behavior in run summaries. Preserve the last browser state and distinguish provider failure from application timeout. Allow an interrupted decision to resume without replaying destructive user actions.

## 3. Documentation version does not match the installed framework

- **Evidence:** The installed service reports PEX 1.13.0; the supplied README identifies 1.5.2.
- **Impact:** Users cannot confidently map documented mission fields and behavior to the running version.
- **Recommendation:** Generate the displayed version from package metadata and document schema changes alongside releases.

## Mission-authoring corrections, not PEX bugs

- An initial `until` condition of “At a Glance” matched WordPress's own widget. Later missions use the unique SlimStat panel heading and a scoped text check.
- A broad instruction continued searching after navigating to Overview. Later missions separate panel discovery, reading metrics, and destination verification.
- Earlier “FREE” missions used an installed Pro plugin with an invalid license. Those results are explicitly historical license-state tests. Final FREE captures deactivate Pro; licensed captures use a local license fixture that prevents calls to the real management service.
- Existing WordPress/WooCommerce accessibility warnings outside the new panels are recorded as baseline observations, not introduced SlimStat defects. Scoped checks of the changed panels are recorded independently.

## Product findings handled separately

PEX prompted changes to the editor's content order, clearer metric labels, and the Dashboard link label “Open Overview.” Pro purchase previews are suppressed when Pro is already installed. These are SlimStat changes and will be documented with their own regression results and screenshots.

Additional timeout evidence: Pro-order run `369b65462e0b4db5a38261af959bda5c` exhausted its wall-clock budget after a slow scroll and a 118.9-second AI decision with no token usage returned. The same scenario rerun as `a45d876fa6994744a90f368824b96223` completed successfully. The machine had competing workloads; this evidence does not isolate the provider from host contention.

Sparse-state rerun `a10adbcef3734fe0ba81f9b8c45f966b` stopped on its first AI action after 110.7 seconds, before entering any login data. Review then took 201.1 seconds; zero of four scenario checks were established. The captured login page was usable. This is further provider/worker timeout evidence, not a SlimStat failure; the original run is retained and a fresh run is queued.

## 4. Login action claims a field was filled after a click-only action

- **Reproduction:** In sparse-state retry `d18731ca1ee543829be89bda3c0d4029`, ask the worker to sign in using stored fixture credentials. Its first action is `click` on the username input with a nonempty `value`. Clicking correctly leaves the field unchanged, recorded as `state_changed:false`.
- **Evidence:** The next decision says “Username already filled” and types the password. It then submits with the username still empty, remains on the login page, and later hits a 110.5-second provider timeout. Zero of four scenario checks were established. The run’s action and observation records are retained.
- **Impact:** The worker can misdiagnose a usable login flow and never exercise the requested product journey.
- **Recommendation:** Reject a nonempty `value` on click actions or require an explicit fill/type action. Before submitting, verify that required input fields are filled using the observed field state; never infer a successful fill from an action’s intent. Surface repeated unchanged states to the planner.
- **Workaround:** Direct Playwright login with the same credentials succeeded. An authenticated PEX persona is used to rerun the analytics scenario; this does not count the failed automated login as passed.

Authenticated sparse rerun `66f432e9cba8460e87c954a019be0839` established all four analytics checks. The failed login attempts remain framework evidence rather than being relabeled as passed. Final order reruns also passed their scenario checks: FREE `c2ac57454eef448f88f2739b89e01283`, licensed Pro `5904671f106942baaee54e93ce4d5df5`.
