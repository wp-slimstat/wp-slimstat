## Why

<!-- The goal in plain words, 1–3 sentences. -->

## What changed

<!-- 1–5 bullets describing what changed first. Detailed analysis belongs in commit bodies or linked reports. -->

## Scope

<!-- What this PR covers, and what it deliberately leaves out. -->

## Blast radius

<!-- Which requests run this code, how often it can write (DB / wp_options), and the failure case.
     Is this a one-way door (schema, stored format, migration) or a two-way door? -->

## Verification

<!-- Each check from your test plan, run and ticked with its measured result:
       - [x] L1 npm run preflight → all checks green
       - [x] L3 node bin/drive.mjs page / → HTTP 200, zero Set-Cookie, SlimStatParams rendered
       - [x] L2 node bin/drive.mjs hit → HTTP 200, row verified, +0 wp_options writes
     A check that could not run: write "Inconclusive: …" in plain text, never leave an open box.
     Nothing visible changed? State "Nothing visible changed" and list the L1/L2 checks that ran.
     See .agents/skills/verify-slimstat/SKILL.md for the full workflow.
     CI fails a body missing any section, or (once ready for review) with an unticked box. -->
