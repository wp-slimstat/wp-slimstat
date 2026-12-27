---
name: maintain-verification-skill
description: "Periodic pass that keeps WP SlimStat's verify-slimstat skill, feature map, and bin/drive.mjs harness honest: parallel source readers per feature, one live drive pass covering every feature, at most one PR of proven corrections. Use for 'audit the verify skill' or after major merges."
disable-model-invocation: true
---

# Maintain a verification skill

Adapted from pstack's `maintain-verification-skill` (MIT, © 2026 Lauren Tan, <https://github.com/cursor/plugins/tree/main/pstack>; `LICENSE` in `../blast-radius/LICENSE`).

A feature map rots as the plugin evolves. Run this loop periodically or after large merges to keep `.agents/skills/verify-slimstat/` and `bin/drive.mjs` true to the live codebase.

## Outcomes

Pick one and state it clearly:
- **clean** — every feature had source + live coverage; no drift found. No PR.
- **changed** — one PR of proven doc, feature-map, or `bin/drive` corrections.
- **blocked** — coverage could not finish or a fix could not ship safely; state exactly why.

## Edit scope

Only edit `.agents/skills/verify-slimstat/` and `bin/drive*` during a maintenance run. **Never edit product code** during a maintenance pass: a behavior the map describes that the plugin no longer does is either doc drift (update the map) or a product regression (report it to the owner, do not hide it in docs).

## Pass

1. **Index hygiene.** Read `.agents/skills/verify-slimstat/features/README.md` and list sibling `*.md` files. Fix missing, extra, duplicate, or dead links.
2. **Source wave.** Launch one read-only subagent per feature file concurrently. Each reads the real SlimStat source for that feature, flags likely doc drift with `file:line` citations, and returns one concise live-verification recipe.
3. **Reconcile.** Spot-check cited drift and scan recent commits (`git log --stat -n 30`) for user-facing features missing from the map.
4. **Live pass (required even if source looks clean).**
   - Pick a disposable devsite (e.g. `slimstat-perf`) and run `node bin/drive.mjs doctor --site <slug>` before the first drive and after any unexpected failure.
   - Save option state with `node bin/drive.mjs state save before --site <slug>`.
   - Exercise every mapped feature at least once via `bin/drive.mjs`.
   - Hold three invariants: (a) never drive an un-doctored or wedged site; (b) confirm `tests/e2e/out/proof/<branch>/drive.jsonl` and captured artifacts survive cleanup; (c) restore options (`state restore before`) and leave zero synthetic test rows behind.
   - Mark any feature whose prerequisite is missing on the site as `verified-unreachable` with the exact command and unmet precondition.
5. **Triage.** Wrong/outdated user-POV steps → doc drift (fix map). Working plugin behavior `bin/drive.mjs` fails to observe → harness gap (fix `bin/drive/` and re-drive live). Broken plugin behavior → product bug (report to owner, keep out of this PR).
6. **Ship or stop.** Re-read every changed file, run `npm run test:js`, and report features covered, unreachable prerequisites, confirmed drift, and outcome.
