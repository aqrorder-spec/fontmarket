# Plan — ASSET-S3 Batch N: S3-M13 font package processing hardening (eligibility + safe ZIP extraction + subprocess controls)

**Date:** 2026-12-28 · **Batch:** ASSET-S3-N · **Checkpoint:** S3-M13 of `docs/audit/ASSET-S3/ASSET-S3-REAUDIT-REMEDIATION-M11-M15.md` (§6)
**Baseline:** the S3-M12 closure `c448bfd` (CI 52160600980 + matrix 52160600989 + harn09 52160601177 all green)
**Addresses:** the re-audit's M13 findings — the preview candidate flow is unguarded at the use-case level, safe extraction (the M05 inspector validates but never extracts) is unproven, and the WOFF2 toolchain's `exec()` has no timeout/resource control.

## 1. M13-A — the eligibility guard (work order §6.1)

**The gap:** `findVersionIdsNeedingPreview()` narrows by ready status, but `GeneratePreviewDerivative::handle()` itself performs ZERO eligibility validation — a direct call with a non-ready version, a PDF/PNG master, or a source-bundle ZIP flows straight into the toolchain lane. "Query repository boleh mempersempit kandidat, tetapi application use case tetap wajib melakukan validasi."

**The design:**
1. `AssetRules::PREVIEW_SOURCE_EXTENSIONS = ['otf', 'ttf', 'woff', 'woff2']` (the font-family subset of the FORMATS allowlist; NEEDS_REVIEW posture).
2. `GeneratePreviewDerivative::handle()` gains the use-case guard AFTER the policy check (the frozen M06 disabled-first semantics untouched): version status MUST be READY and the master's extension MUST be in PREVIEW_SOURCE_EXTENSIONS — a refusal records the SAME row as `unavailable` with the reason (the M06 never-throw pattern: the master is never touched, the readiness never at stake; a later healthy run recovers the row).
3. The candidate query narrows further: `findVersionIdsNeedingPreview()` joins `assets` and restricts `kind = 'font-file'` (a source-bundle/readme/license attachment is never preview material at the query layer either).

**Lanes:** requires-ready; requires-font-asset (the source-bundle zip); requires-supported-format (pdf/png/unknown); accepts-supported-master (otf + ttf processed); respects-binary-policy (unchanged); direct-call-cannot-bypass.

## 2. M13-B — the safe ZIP extraction (work order §6.2)

**The gap:** the M05 `SafePackageInspector` VALIDATES archives from declared central-directory facts (a bomb never inflates), but no extraction exists — "ZIP inspector memvalidasi archive, tetapi safe extraction dan pemilihan font di dalam package belum terbukti."

**The design — a SEPARATE abstraction (never a merged inspector/extractor):**
- `SafePackageExtractorInterface` (Domain contract): `extractFontFiles(string $archiveLocalPath, callable $consumer): mixed` — extracts ONLY the allowlisted font files into a FRESH unique workspace, hands the `ExtractedFontFile` list (original name, workspace path, byte count) to the consumer, and ALWAYS removes the workspace afterwards (success, rejection, every failure — the callback shape makes the finally-cleanup structural).
- `SafePackageExtractor` (Infrastructure, pure-PHP — NO ext-zip, the frozen-extension rule): parses the central directory with the M05 safety posture (every entry checked — an unsafe entry ANYWHERE rejects the whole archive: malformed structure, multi-disk, zip64, encrypted, unsupported method, unsafe names (traversal/absolute/drive/NUL), symlink/special modes, nested archives, per-entry ratio bombs, aggregate uncompressed bombs, entry-count bombs), then extracts only the `.otf/.ttf/.woff/.woff2` entries: local-header located, method 0 stored / method 8 gzinflate, **CRC-32 verified against the declared value**, size verified, **magic-bytes verified** (the AssetRules FORMATS signatures — extension is never trusted alone), per-entry byte cap (MAX_UPLOAD_BYTES — the same ceiling an uploaded font could reach, never an invented number), workspace-containment via realpath + symlink refusal (the workspace base or any intermediate being a symlink fails closed), duplicate-normalized-path collision rejection, deterministic name-sorted selection order.

**Lanes:** zip-slip; absolute paths; symlink entries; nested archive; too many entries; expanded-size limit; ratio bomb; duplicate normalized paths; unexpected file types never extracted; only allowed fonts extracted (+ the content round-trip); workspace always removed (success + consumer-throws); pre-existing symlink in the workspace path fails closed; CRC corruption rejected; deflate entries extracted; deterministic order.

## 3. M13-C — the WOFF2 subprocess controls (work order §6.3)

**The gap:** `Woff2SubsetToolchain` uses `exec()` — no wall-clock timeout, unbounded captured output, no termination, no partial-output cleanup.

**The design — the bounded process runner:** `proc_open` with the double-`escapeshellarg` command (the existing posture), an ISOLATED cwd (the system temp dir, never the repo), pipe descriptors, a **wall-clock deadline loop** (`stream_select` + 200ms ticks): over the deadline → `proc_terminate` (SIGKILL) + close + partial-output cleanup + the typed timeout failure; **bounded capture** (the captured stdout+stderr is capped — a huge toolchain rant never fills the worker's memory; the captured message rides the failure with an explicit truncated marker); non-zero exit → the typed failure; exit-0-without-output → the typed failure (the output file MUST exist); **the output-size pre-check** (the produced file over MAX_PREVIEW_BYTES is refused and cleaned — defense in depth ahead of the caller's own gate); every failure path unlinks the partial output. The binary stays null-by-default (the owner's PG-S3-10 pin decision unchanged); the toolchain version/provenance/license recording stays the owner-side register item.

**Lanes (real fake executables — bash scripts):** the hang terminates at the deadline; the captured output is bounded + marked truncated; the non-zero exit is a typed failure; the missing output is a typed failure; the oversized output is refused and cleaned; the partial output is cleaned on failure; paths with spaces/specials never inject (the copy fake round-trips the bytes); the unconfigured binary stays the typed unavailable lane.

## 4. Boundaries

Zero schema paths (PK/FK audit N/A); the frozen M06 semantics (disabled-first policy, the failure matrix, the master-safety invariants) untouched; the M05 inspector untouched (the extractor is a NEW sibling, never a merged surface); no composer change; the toolchain binary stays owner-side (PG-S3-10); no production credentials. Regression = the full suite + the S3 local proof lane.
