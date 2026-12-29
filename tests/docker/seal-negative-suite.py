#!/usr/bin/env python3
from __future__ import annotations
import hashlib,json,os,shlex,shutil,subprocess,sys,tempfile
from pathlib import Path

HERE=Path(__file__).resolve().parent
PLUGIN=HERE.parent.parent
REF_A="a"*40; REF_B="b"*40
required=[]; controls=[]

def command(args,env=None):
    return subprocess.run(args,cwd=PLUGIN,env=dict(os.environ,**(env or {})),text=True,capture_output=True)

def shell(script,env=None):
    return command(["bash","-c",script],env)

def check(name,result,code,needle,control=False):
    output=result.stdout+result.stderr
    if result.returncode!=code or needle not in output:
        print(f"SEAL SUITE: {name} expected exit {code} and {needle!r}, got {result.returncode}\n{output}",file=sys.stderr)
        raise SystemExit(1)
    (controls if control else required).append(name)

# The one definition of a capture pair. These three numbers are not arbitrary — they are exactly
# what clears build-packet.py's `corpus_nontrivial`, `window_is_strict_subset` and
# `cardinality_past_cliff` thresholds. A second hand-transcribed copy in a shell stub meant that
# moving a threshold would fix the obvious place and silently leave the stub behind, and T11
# would then go GREEN VACUOUSLY: "no packet built" is also what you get when no packet COULD be
# built.
COMMON={"count_records_id":15000,"rows_in_window":10000,"count_records_resource":3000,
        "top_resource":[{"resource":"/a","counthits":2}]}

def capture_pair(same=False):
    """The two captures. `same` is a NULL CONTROL: one arm, measured twice."""
    before=dict(COMMON,_arm_version="5.5.1",_arm_fingerprint="fingerprint-a")
    after=dict(before) if same else dict(COMMON,_arm_version="6.0.0",_arm_fingerprint="fingerprint-b")
    return before,after

def compare_stub(path,verdict,code):
    """A compare-answers.sh that writes real captures and then returns `code`."""
    before,after=capture_pair()
    body="".join(f"cat > \"$A/{side}.json\" <<'JSON'\n{json.dumps(values)}\nJSON\n"
                 for side,values in (("before",before),("after",after)))
    path.write_text('#!/usr/bin/env bash\n'
                    'A="${WORK_ROOT:-/tmp}/answers/answers/artifacts"; mkdir -p "$A"\n'
                    f'{body}echo "VERDICT: {verdict}"; exit {code}\n')
    path.chmod(0o755); return path

def fixture(root,reports=True,build=True,null=False):
    # REFUSED, not skipped - the same rule this file states about its own subjects. Filing
    # reports needs a MANIFEST, so this combination raised FileNotFoundError from digest()
    # several frames away from the caller that asked for it.
    if reports and not build: raise ValueError("reports require a built packet")
    result=command([str(HERE/"seal.sh"),"flip",str(root),REF_A,(REF_A if null else REF_B),
                    "40","30",("1" if null else "0")])
    if result.returncode: raise RuntimeError(result.stderr)
    run=Path(result.stdout.strip()); art=root/"art"; art.mkdir()
    before,after=capture_pair(same=null)
    (art/"before.json").write_text(json.dumps(before)+"\n")
    (art/"after.json").write_text(json.dumps(after)+"\n")
    if build:
        result=command([str(HERE/"build-packet.sh"),str(run),str(art),REF_A,REF_B])
        if result.returncode: raise RuntimeError(result.stderr)
    if reports: file_reports(run)
    return run,art

# The third copy of this was here. It is seal_common.manifest_digest now, for the reason that
# module's header gives: this suite asserts that a TAMPERED packet_sha256 is refused, so it must
# compute the untampered one exactly the way the producer and the validator do.
from seal_common import manifest_digest as digest  # noqa: E402

def file_reports(run):
    for arm in ("arm-1","arm-2"):
        (run/f"adjudication/{arm}.report.json").write_text(json.dumps({"arm":arm,"packet_sha256":digest(run,arm),"findings":[]})+"\n")
    (run/"adjudication/comparator.report.json").write_text(json.dumps({"saw_mapping":False,
      "arm-1":{"packet_sha256":digest(run,"arm-1")},"arm-2":{"packet_sha256":digest(run,"arm-2")}})+"\n")

with tempfile.TemporaryDirectory(prefix="slimstat-seal-negative-") as temp:
    root=Path(temp)
    run,_=fixture(root/"t0")
    check("T0",command([str(HERE/"seal.sh"),"--unseal",str(run)]),0,"arm-1=",True)
    check("T1",command([sys.executable,str(HERE/"seal-tool.py"),"fairness","0"*50]),1,"T1 FAIL")

    run,_=fixture(root/"t2ii")
    os.chmod(run/".sealed/mapping.json",0o644)
    check("T2-ii",shell(f'source "{HERE}/seal-lib.sh"; seal_assert_private "{run}/.sealed/mapping.json" 600'),3,"is mode 644, required 600")

    run,_=fixture(root/"t2i")
    check("T2-i",shell(f'source "{HERE}/seal-lib.sh"; seal_assert_private "{run}/.sealed/mapping.json" 600; echo PRIVATE_OK'),0,"PRIVATE_OK",True)

    run,_=fixture(root/"t2b")
    check("T2b",shell(f'source "{HERE}/seal-lib.sh"; seal_assert_private "{run}/.sealed/mapping.json" 600',
      {"SLIMSTAT_SEAL_TEST_OWNER":str(os.getuid()+1)}),3,"is owned by uid")

    run,_=fixture(root/"t2c"); os.chmod(run/".sealed",0o755)
    check("T2c",shell(f'source "{HERE}/seal-lib.sh"; seal_assert_private "{run}/.sealed" 700'),3,"is mode 755, required 700")

    run,_=fixture(root/"t3"); (run/"before").mkdir()
    check("T3",shell(f'source "{HERE}/seal-lib.sh"; seal_assert_neutral_names "{run}"'),3,"contains a direction, branch, or version marker")

    run,_=fixture(root/"t3b"); (run/"packet/after.json").write_text("{}\n")
    check("T3b",shell(f'source "{HERE}/seal-lib.sh"; seal_assert_neutral_names "{run}"'),3,"contains a direction, branch, or version marker")

    run,art=fixture(root/"t3c"); (run/"seal.json").write_text("{}\n")
    check("T3c",command([str(HERE/"build-packet.sh"),str(run),str(art),REF_A,REF_B]),3,"pre-S6 seal.json cannot be turned into a blind packet")

    run,_=fixture(root/"t4",reports=False)
    check("T4",command([str(HERE/"seal.sh"),"--unseal",str(run)]),4,"P4 unmet")

    run,_=fixture(root/"t4b"); report=json.load((run/"adjudication/arm-1.report.json").open()); report["packet_sha256"]="0"*64
    (run/"adjudication/arm-1.report.json").write_text(json.dumps(report)+"\n")
    check("T4b",command([str(HERE/"seal.sh"),"--unseal",str(run)]),4,"attests the wrong packet digest")

    run,_=fixture(root/"t4c"); first=command([str(HERE/"seal.sh"),"--unseal",str(run)])
    if first.returncode: raise RuntimeError(first.stderr)
    check("T4c",command([str(HERE/"seal.sh"),"--unseal",str(run)]),4,"P7 unmet")

    run,_=fixture(root/"t5a"); rows=json.load((run/"controls.json").open()); rows[0]["status"]="FAIL"
    (run/"controls.json").write_text(json.dumps(rows)+"\n")
    check("T5a",command([str(HERE/"seal.sh"),"--unseal",str(run)]),4,"status=FAIL")

    run,_=fixture(root/"t5b"); rows=json.load((run/"controls.json").open())[1:]
    (run/"controls.json").write_text(json.dumps(rows)+"\n")
    check("T5b",command([str(HERE/"seal.sh"),"--unseal",str(run)]),4,"control 'arms_differ' is absent")

    run,_=fixture(root/"t6"); (run/"packet/arm-1/leak.json").write_text('{"_arm_version":"x"}\n')
    check("T6",command([str(HERE/"scrub-audit.sh"),str(run/"packet")]),5,"forbidden class 'arm-metadata'")

    run,_=fixture(root/"t6b"); (run/"packet/arm-1/leak.json").write_text('{"live_window_end":true}\n')
    check("T6b",command([str(HERE/"scrub-audit.sh"),str(run/"packet")]),5,"forbidden class 'capability'")

    check("T6c",command([str(HERE/"scrub-audit.sh"),"--selftest","capability"]),6,"class 'capability' did not fire")
    check("T7a",command([sys.executable,str(HERE/"seal-tool.py"),"fairness","0"*50]),1,"T2 FAIL")
    check("T7b",command([sys.executable,str(HERE/"seal-tool.py"),"fairness","01"*25]),1,"T2 FAIL")
    check("T7c",shell(f'source "{HERE}/seal-lib.sh"; seal_validate_entropy aa'),3,"requires 32 bytes")
    check("T7d",command([sys.executable,str(HERE/"seal-tool.py"),"fairness","00101101001110100101100110100110110010110010101101"]),0,"T1 PASS",True)

    subject=root/"bypass.sh"; text=(HERE/"verify-change.sh").read_text().replace("seal_flip ","seal_bypass ")
    subject.write_text(text)
    check("T8",command([str(HERE/"seal-entrypoint-gate.sh")],
      {"SLIMSTAT_SEAL_SUBJECT":str(subject),"SLIMSTAT_SEAL_SKIP_BEHAVIOR":"1","SLIMSTAT_SEAL_RUNS_ROOT":str(root/"none")}),1,"writes a run directory and never calls seal_flip")

    archive=root/"archive"; archive.mkdir(); (archive/"arm-1-6.0.0.answers.json").write_text('{"_arm_version":"6.0.0"}\n')
    check("T9",command([str(HERE/"scrub-audit.sh"),str(archive)]),5,"SCRUB FAILED")

    # T10: an UNDECLARED directory that is not wearing a sealed run's name. Its fixture used to be
    # called R20260824-aaaaaa, which the census now refuses for a different and stronger reason —
    # so the two rules get one test each rather than one test that could pass for either reason.
    orphan=root/"orphan-root"; (orphan/"run99-some-evidence").mkdir(parents=True); empty=root/"empty.txt"; empty.write_text("")
    check("T10",command([str(HERE/"seal-entrypoint-gate.sh")],
      {"SLIMSTAT_SEAL_SKIP_BEHAVIOR":"1","SLIMSTAT_SEAL_RUNS_ROOT":str(orphan),"SLIMSTAT_SEAL_DECLARED_UNSEALED":str(empty)}),1,"has no flip.json and is not declared in runs-not-sealed-comparisons.txt")

    # T10b: THE ALLOWLIST CANNOT EXCUSE A NAME THE SEAL ITSELF ISSUES. The directory below is
    # declared — the strongest thing the allowlist can say about it — and wears the
    # R<date>-<6 hex> shape seal_new_run_dir mints, with no flip.json. That is a run whose seal
    # did not complete, which is the one case a name-based exemption must not be able to wave
    # through, and until this rule existed appending one line was enough to do exactly that.
    named=root/"named-root"; (named/"R20260825-bbbbbb").mkdir(parents=True)
    declared_ok=root/"declared.txt"; declared_ok.write_text("R20260825-bbbbbb\n")
    check("T10b",command([str(HERE/"seal-entrypoint-gate.sh")],
      {"SLIMSTAT_SEAL_SKIP_BEHAVIOR":"1","SLIMSTAT_SEAL_RUNS_ROOT":str(named),"SLIMSTAT_SEAL_DECLARED_UNSEALED":str(declared_ok)}),1,"is named like a sealed run but has no flip.json")

    # ── T11: a comparison that ABORTED must not leave an adjudicable packet ────────────────
    # compare-answers.sh writes both captures BEFORE it evaluates a single control, so on a
    # vacuity abort $ART is fully populated and self-consistent. Measured against the pre-fix
    # entry point with exactly this stub: 2 answer files, controls.json with all nine PASS, and
    # a signed MANIFEST — a packet indistinguishable from a good one, for a run that had just
    # printed ABORTED. seal-tool.py cannot catch it either; it validates the packet, not the
    # verdict that produced it.
    aborting=compare_stub(root/"abort-cmd.sh","ABORTED",1)
    t11_runs=root/"t11-runs"
    check("T11",command([str(HERE/"verify-change.sh"),"HEAD","HEAD~1","10","2"],
      {"SLIMSTAT_RUNS_ROOT":str(t11_runs),"SLIMSTAT_COMPARE_CMD":str(aborting),
       "WORK_ROOT":str(root/"t11-work")}),1,"no packet built")
    leaked=sorted(t11_runs.rglob("packet/*/answers.json")) if t11_runs.is_dir() else []
    if leaked:
        print(f"SEAL SUITE: T11 refused in words and built {len(leaked)} packet files anyway",file=sys.stderr)
        raise SystemExit(1)

    # ── T11b (control): a comparison that REACHED a verdict still builds one ───────────────
    # Without this, T11 is satisfied by an entry point that never builds a packet at all.
    differing=compare_stub(root/"differ-cmd.sh","DIFFERENCES",2)
    t11b_runs=root/"t11b-runs"
    check("T11b",command([str(HERE/"verify-change.sh"),"HEAD","HEAD~1","10","2"],
      {"SLIMSTAT_RUNS_ROOT":str(t11b_runs),"SLIMSTAT_COMPARE_CMD":str(differing),
       "WORK_ROOT":str(root/"t11b-work")}),2,"ANSWERS DIFFER",True)
    if len(sorted(t11b_runs.rglob("packet/*/answers.json")))!=2:
        print("SEAL SUITE: T11b reached a verdict and produced no packet",file=sys.stderr)
        raise SystemExit(1)

    # ── T12: an era marker planted as an answer VALUE ──────────────────────────────────────
    # `_arm_fingerprint` is stripped as a KEY, and 945c4fdf… identified the OLD arm of
    # R20260824-a51bf2 on sight. As a value no structural rule can see it, which is what the
    # sealed literals are for. Note this cannot be a generic hex rule: the same capture carries
    # Unix timestamps in window_start/window_end that any such rule reads as refs.
    run,art=fixture(root/"t12",reports=False,build=False)
    values=json.load((art/"before.json").open())
    values["top_resource"]=[{"resource":"/a","x":"fingerprint-a"}]
    (art/"before.json").write_text(json.dumps(values)+"\n")
    check("T12",command([str(HERE/"build-packet.sh"),str(run),str(art),REF_A,REF_B]),5,"seal-literal")

    # ── T12b (control): real report content that merely LOOKS like a marker ────────────────
    # Every value here is from R20260824-a51bf2's own capture, and every one of them tripped the
    # pre-fix audit — 94 hits per arm, none a leak. The run could not close because of it. A
    # scrubber that refuses this is as broken as one that passes T12.
    run,art=fixture(root/"t12b",reports=False,build=False)
    values=json.load((art/"before.json").open())
    corpus=command([str(HERE/"scrub-audit.sh"),"--false-positive-corpus"])
    if corpus.returncode: raise RuntimeError(corpus.stderr)
    values.update(json.loads(corpus.stdout))
    (art/"before.json").write_text(json.dumps(values)+"\n")
    check("T12b",command([str(HERE/"build-packet.sh"),str(run),str(art),REF_A,REF_B]),0,"blind packet built",True)

    # ── T13 (control): a denied key NESTED in a report row is scrubbed, not merely audited ──
    # The committed scrubber filtered top-level keys only, so a capability key inside a list of
    # report rows reached the packet and was caught downstream by the audit — which destroys the
    # packet rather than cleaning it. The recursive form removes it, so the packet builds AND
    # the key is gone. Asserted on the bytes, because "the audit passed" is also what a
    # scrubber that deleted everything would produce.
    run,art=fixture(root/"t13",reports=False,build=False)
    values=json.load((art/"before.json").open())
    values["top_resource"]=[{"resource":"/a","counthits":2,"live_window_end":123}]
    (art/"before.json").write_text(json.dumps(values)+"\n")
    check("T13",command([str(HERE/"build-packet.sh"),str(run),str(art),REF_A,REF_B]),0,"blind packet built",True)
    packet=(run/"packet/arm-1/answers.json").read_text()
    if "live_window_end" in packet or '"resource":"/a"' not in packet:
        print(f"SEAL SUITE: T13 packet is {packet[:160]}",file=sys.stderr); raise SystemExit(1)

    # ── T14: an era marker planted into the packet AFTER it was built ──────────────────────
    # unseal() re-audits packet/ for exactly this, and it was running a WEAKER rule than the one
    # that built the packet: the literals live in the captures and the fingerprints never enter
    # the mapping, so unseal could not re-derive them. The one check written to catch a late leak
    # was the one that would have missed it. build-packet.py now persists them to
    # .sealed/literals.json at 0600 — the answer key's own mode, since `_arm_fingerprint` is
    # precisely what the blind hides — and unseal reads them back.
    run,_=fixture(root/"t14")
    (run/"packet/arm-1/answers.json").write_text(
        json.dumps({"top_resource":[{"resource":"/a","x":"fingerprint-a"}]})+"\n")
    check("T14",command([str(HERE/"seal.sh"),"--unseal",str(run)]),4,"scrub audit found hits")

    # ── T15: the sealed literals are MISSING rather than weakened ──────────────────────────
    # The first version of the guard above fell back to an audit without them, so a run whose
    # provenance had been removed re-audited under the weaker rule and unsealed cleanly. T14
    # proves the rule is used; this proves it cannot be skipped.
    run,_=fixture(root/"t15")
    (run/".sealed/literals.json").unlink()
    check("T15",command([str(HERE/"seal.sh"),"--unseal",str(run)]),4,"literals.json is absent")

    # ── T16 (control): a NULL CONTROL packet builds ────────────────────────────────────────
    # The literal floor added beside T12 counts distinct era markers and refuses when two arms
    # share one — which is right for a real comparison and exactly backwards for a noise-floor
    # run, where one ref IS both arms. Measured before this control existed: the campaign's own
    # null control died on `3 distinct literals, expected 6`, after a full 129-second capture
    # that had already printed IDENTICAL across 23 reports. A floor that refuses the experiment
    # it was written to protect is worse than no floor, because it fails late and looks strict.
    run,art=fixture(root/"t16",reports=False,build=False,null=True)
    check("T16",command([str(HERE/"build-packet.sh"),str(run),str(art),REF_A,REF_A]),0,"blind packet built",True)

    # ── T17: the arms failed to swap ────────────────────────────────────────────────────────
    # A real comparison whose two captures carry the SAME identity fields is not a comparison.
    # This is the case build-packet's literal floor draws the line on, and until now nothing
    # exercised its refusal: T12 asserts exit 5 from the scrub, not exit 3 from the count, so
    # both branches of the expectation could be deleted with the suite still green.
    run,art=fixture(root/"t17",reports=False,build=False)
    values=json.load((art/"after.json").open())
    values["_arm_version"]="5.5.1"; values["_arm_fingerprint"]="fingerprint-a"
    (art/"after.json").write_text(json.dumps(values)+"\n")
    check("T17",command([str(HERE/"build-packet.sh"),str(run),str(art),REF_A,REF_B]),3,
          "the two arms share an identity field")

    # ── T18: a null control whose two passes disagree ────────────────────────────────────────
    # The mirror, and the reason the expectation is null-aware rather than simply relaxed. One
    # ref measured twice must produce one fingerprint; two means the arm is not deterministic,
    # which is the one thing a noise floor cannot be built on.
    run,art=fixture(root/"t18",reports=False,build=False,null=True)
    values=json.load((art/"after.json").open())
    values["_arm_fingerprint"]="fingerprint-drifted"
    (art/"after.json").write_text(json.dumps(values)+"\n")
    check("T18",command([str(HERE/"build-packet.sh"),str(run),str(art),REF_A,REF_A]),3,
          "a null control's arms must share every identity field")

    # Different commits can legitimately publish the same plugin version.
    for case,code,needle in [("valid",0,"blind packet built"),
                             ("leak",5,"seal-literal"),
                             ("missing",3,"carries no _arm_fingerprint"),
                             ("same-fingerprint",3,"the two arms share an identity field")]:
        run,art=fixture(root/("same-version-"+case),reports=False,build=False)
        values=json.load((art/"after.json").open())
        values["_arm_version"]="5.5.1"
        if case=="leak": values["top_resource"][0]["resource"]="/5.5.1/"
        if case=="missing": values.pop("_arm_fingerprint")
        if case=="same-fingerprint": values["_arm_fingerprint"]="fingerprint-a"
        (art/"after.json").write_text(json.dumps(values)+"\n")
        result=command([str(HERE/"build-packet.sh"),str(run),str(art),REF_A,REF_B])
        if result.returncode!=code or needle not in result.stdout+result.stderr:
            raise RuntimeError((case,result.returncode,result.stdout,result.stderr))
    print("PASS: same-version distinct commits; missing/swapped identity and shared-version leak refused")

    # ── T19: a run below the sampling floor it prints a separation verdict at ────────────────
    # Run 58's null control ran at 1 rep x 1 block against a comparison at 5 x 4. At one sample
    # `min..max` is a point, so "the two ranges are disjoint" holds for any two unequal numbers --
    # it reported `disjoint` on 6 of 7 reports with ZERO code difference and was cited in three
    # documents as licensing a latency claim. The floor is unconditional because the asymmetry
    # cuts both ways: a COMPARISON at 1 x 1 collapses its own ranges just as thoroughly.
    floor={"SLIMSTAT_RUNS_ROOT":str(root/"t19"),"SLIMSTAT_SEAL_DRYRUN":"1"}
    under=dict(floor,SLIMSTAT_TIMING_REPS="1",SLIMSTAT_BLOCKS="1")
    check("T19",command([str(HERE/"verify-change.sh"),"HEAD","HEAD"],dict(under,SLIMSTAT_NULL_CONTROL="1")),3,
          "is below the floor this entry point prints a separation verdict at")
    # T19b is not a duplicate of T19: the floor never reads SLIMSTAT_NULL_CONTROL, and the
    # plausible weakening is to wrap it in one ("controls are cheap, real runs are expensive"),
    # which T19 alone stays green through. Mutation S6-sampling-floor-null-only-01 is the
    # mutant that separates them -- without it this test pins a decision nothing can break,
    # which is the shape PITFALLS keeps recording.
    check("T19b",command([str(HERE/"verify-change.sh"),"HEAD","HEAD~1"],under),3,
          "is below the floor this entry point prints a separation verdict at")

    # ── T19c: the floor does not refuse a correctly configured run ───────────────────────────
    # T11/T11b already traverse the floor at the defaults, so a "refuse everything" mutant goes
    # red there first; this is the local, explicit statement of the same property, next to the
    # tests it qualifies. `env -u` rather than a dict, because command() merges over os.environ
    # -- popping from the override cannot unset an ambient value, and a gate whose polarity is
    # set by the developer's shell is not a guard (seal-entrypoint-gate.py says the same).
    unset="env -u SLIMSTAT_TIMING_REPS -u SLIMSTAT_BLOCKS "
    check("T19c",shell(unset+shlex.quote(str(HERE/"verify-change.sh"))+" HEAD HEAD~1",floor),0,
          "SEAL DRYRUN",True)

    # Exact ZIP qualification must carry every rendered cell in all 5 x 4 captures.
    for case,code,needle in [("complete",0,"blind packet built"),
                             ("readonly",0,"blind packet built"),
                             ("readonly-collision",1,"malformed read-only receipt"),
                             ("readonly-missing",1,"malformed read-only receipt"),
                             ("readonly-changed",1,"corpus changed during capture"),
                             ("readonly-cell-missing",1,"incomplete read-only cell receipts"),
                             ("readonly-unrelated",5,"forbidden class 'direction'"),
                             ("settings-link",0,"blind packet built"),
                             ("settings-link-network",0,"blind packet built"),
                             ("settings-link-substitute",1,"reserved link substitute in source"),
                             ("settings-link-route",1,"unexpected settings link destination"),
                             ("settings-link-normalized",1,"settings links changed during normalization"),
                             ("settings-link-text",5,"forbidden class 'capability'"),
                             ("missing",1,"missing or unexpected rendered captures"),
                             ("partial",1,"rendered report population incomplete"),
                             ("error",1,"rendered report did not answer"),
                             ("leak",5,"seal-literal"),
                             ("context-leak",5,"forbidden class 'capability'")]:
        run,art=fixture(root/("rendered-"+case),reports=False,build=False)
        (art/"artifacts.json").write_text('{}')
        (art/"run.json").write_text(json.dumps({"blocks":4,"timing_reps":5}))
        for side in ("before","after"):
            directory=art/"rendered"/side; directory.mkdir(parents=True)
            for block in range(4):
                for rep in range(5):
                    report={"raw_html":"<p>12</p>","normalized_html":"<p>12</p>","error":None}
                    if case.startswith("settings-link"):
                        report["raw_html"]=report["normalized_html"]='<p>12 <a href="/admin.php?page=slimconfig&amp;tab=2#geolocation_country">Settings</a></p>'
                    if case=="settings-link-substitute":
                        report["raw_html"]=report["normalized_html"]=report["raw_html"].replace('#geolocation_country','#setting-location')
                    if case=="settings-link-network":
                        report["raw_html"]=report["normalized_html"]="<p>12 <a class='noslimstat' href='https://example.test/wp-admin/network/admin.php?page=slimconfig&#038;tab=2#geolocation_country'>Settings</a></p>"
                    if case=="settings-link-route":
                        report["raw_html"]=report["normalized_html"]=report["raw_html"].replace('tab=2','tab=1')
                    if case=="settings-link-normalized":
                        report["normalized_html"]='<p>12</p>'
                    if case=="settings-link-text":
                        report["raw_html"]=report["normalized_html"]='<p>12 #geolocation_country</p>'
                    if case=="error": report["error"]="render failed"
                    if case=="leak": report["normalized_html"]="fingerprint-a"
                    cells={cell:{"report":report} for cell in (
                        "historical-unfiltered","historical-filtered","straddling-unfiltered","straddling-filtered")}
                    if case=="partial": cells["historical-filtered"]={}
                    if case=="missing" and block==3 and rep==4: continue
                    context="live_window_end" if case=="context-leak" else 1793730600
                    snapshot={"report_ids":["report"],"cells":cells,"requested_live_window_end":context}
                    if case.startswith("readonly"):
                        receipt={"before":{"rows":12,"checksum":"receipt-value"},"after":{"rows":12,"checksum":"receipt-value"}}
                        snapshot["corpus_readonly"]=receipt
                        snapshot["corpus_readonly_by_cell"]={cell:dict(receipt) for cell in cells}
                        if case=="readonly-collision": receipt["entry"]={}
                        if case=="readonly-missing": receipt.pop("after")
                        if case=="readonly-changed": receipt["after"]={"rows":13}
                        if case=="readonly-cell-missing": snapshot["corpus_readonly_by_cell"].pop("historical-filtered")
                        if case=="readonly-unrelated": snapshot["before"]="still forbidden"
                    (directory/f"block-{block}-rep-{rep}.json").write_text(json.dumps(snapshot))
        result=command([str(HERE/"build-packet.sh"),str(run),str(art),REF_A,REF_B])
        if result.returncode!=code or needle not in result.stdout+result.stderr:
            raise AssertionError((case,result.returncode,result.stdout,result.stderr))
        if case=="complete":
            public=(run/"packet/arm-1/rendered-reports.json").read_text()
            assert 'raw_html' not in public and len(json.loads(public))==20
            assert 'requested_live_window_end' not in public
            assert all(row['requested_end_epoch']==1793730600 for row in json.loads(public).values())
        if case=="readonly":
            for arm in ("arm-1","arm-2"):
                public=json.loads((run/f"packet/{arm}/rendered-reports.json").read_text())
                for row in public.values():
                    for receipt in [row["corpus_readonly"],*row["corpus_readonly_by_cell"].values()]:
                        assert receipt=={"entry":{"rows":12,"checksum":"receipt-value"},"exit":{"rows":12,"checksum":"receipt-value"}}
                    assert row["cells"]["historical-unfiltered"]["report"]["normalized_html"]=="<p>12</p>"
            assert '"before"' in (art/'rendered/before/block-0-rep-0.json').read_text()
        if case=="settings-link":
            public=json.loads((run/"packet/arm-1/rendered-reports.json").read_text())
            report=public['block-0-rep-0.json']['cells']['historical-unfiltered']['report']
            expected='<p>12 <a href="/admin.php?page=slimconfig&amp;tab=2#setting-location">Settings</a></p>'
            assert report['normalized_html']==expected
            assert report['hash']==hashlib.md5(expected.encode()).hexdigest() and report['bytes']==len(expected.encode())
            assert '#geolocation_country' in (art/'rendered/before/block-0-rep-0.json').read_text()
        if case=="settings-link-network":
            public=json.loads((run/"packet/arm-1/rendered-reports.json").read_text())
            assert public['block-0-rep-0.json']['cells']['historical-unfiltered']['report']['normalized_html']==report['normalized_html'].replace('#geolocation_country','#setting-location')
    print("PASS: complete rendered sealed captures, missing/partial/error refusals and literal-leak control")

expected=["T1","T2-ii","T2b","T2c","T3","T3b","T3c","T4","T4b","T4c","T5a","T5b","T6","T6b","T6c","T7a","T7b","T7c","T8","T9","T10","T10b","T11","T12","T14","T15","T17","T18","T19","T19b"]
if required!=expected or controls!=["T0","T2-i","T7d","T11b","T12b","T13","T16","T19c"]:
    print(f"SEAL SUITE: declaration/execution mismatch required={required} controls={controls}",file=sys.stderr); raise SystemExit(6)
print(f"SEAL SUITE: {len(expected)} declared negative tests, {len(required)} executed, {len(required)} red · "
      f"{len(controls)} controls, {len(controls)} as expected")
