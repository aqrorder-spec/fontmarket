"""HARN-09/HARN-10/HARN-11 evidence parser (work order §11.3). Hard rule
(§11.3): static contract PASS + registry denied + live matrix skipped/blocked
MUST remain STATIC_ONLY_RUNTIME_BLOCKED — it can never become HARN-09 CLOSED.
The classifier's CI evidence and the real MinIO runtime proof stay distinct."""
import re


def parse(text):
    metrics = {
        "static": None,
        "registry_access": None,
        "matrix_state": None,
        "release_gate": None,
        "h11_classifier": None,
        "disposition": "UNKNOWN",
    }
    warnings = []
    if not text or not text.strip():
        warnings.append("missing_evidence")
        return {"parser": "harness_harn09", "confidence": "LOG_DERIVED",
                "metrics": metrics, "warnings": warnings}
    m = re.search(r"(?:compose-contract assertions|static contract)\s*(?:->|:)?\s*(PASS|FAIL)", text)
    if m:
        metrics["static"] = m.group(1)
    m = (re.search(r"registry(?:\s+access)?\s*(?:->|:)\s*"
                 r"(denied|granted-anonymous|granted-credentials)", text)
         or re.search(r"REGISTRY_ACCESS=(\w+)", text))
    if m:
        metrics["registry_access"] = m.group(1)
    m = (re.search(r"runtime(?:\s+matrix)?\s*(?:->|:)\s*([A-Z_]+)", text)
         or re.search(r"runtime-status:\s*([A-Z_]+)", text))
    if m:
        metrics["matrix_state"] = m.group(1)
    else:
        m = re.search(r"matrix skipped:\s*([A-Z_]+)", text)
        if m:
            metrics["matrix_state"] = "BLOCKED"
    m = re.search(r"release[ _-]gate[^\n]{0,80}\b(OPEN|CLOSED)\b", text, re.I)
    if m:
        metrics["release_gate"] = m.group(1)
    m = re.search(r"H11-T06 classifier[^:\n]*:\s*([A-Z\-]+)", text)
    if m:
        metrics["h11_classifier"] = m.group(1)

    if metrics["static"] == "FAIL":
        metrics["disposition"] = "STATIC_FAIL"
    elif metrics["static"] == "PASS" and metrics["registry_access"] == "denied":
        metrics["disposition"] = "STATIC_ONLY_RUNTIME_BLOCKED"
    elif metrics["static"] == "PASS" and metrics["registry_access"] in (
            "granted-anonymous", "granted-credentials"):
        metrics["disposition"] = ("RUNTIME_EVIDENCE"
                                  if metrics["matrix_state"] == "EXECUTED"
                                  else "STATIC_ONLY_RUNTIME_MATRIX_PENDING")
    else:
        warnings.append("missing_evidence")
    return {"parser": "harness_harn09", "confidence": "LOG_DERIVED",
            "metrics": metrics, "warnings": warnings}
