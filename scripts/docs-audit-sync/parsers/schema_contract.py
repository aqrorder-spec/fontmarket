"""Schema Contract Matrix parser (work order §11.2): per-engine contract
outcomes, parity result and migration inventory count. A single engine failure
is a parity FAILURE — reported as both engine outcomes, never softened."""
import re


def parse(text):
    metrics = {
        "mysql_contract": None,
        "mariadb_contract": None,
        "parity": None,
        "migrations_count": None,
    }
    warnings = []
    if not text or not text.strip():
        warnings.append("missing_evidence")
        return {"parser": "schema_contract", "confidence": "LOG_DERIVED",
                "metrics": metrics, "warnings": warnings}
    m = re.search(r"MySQL[^\\n]*?contract[^\n]*(PASS|FAIL)", text)
    if m:
        metrics["mysql_contract"] = m.group(1)
    m = re.search(r"MariaDB[^\\n]*?contract[^\n]*(PASS|FAIL)", text)
    if m:
        metrics["mariadb_contract"] = m.group(1)
    m = re.search(r"parity:\s*(PASS|FAIL)", text)
    if m:
        metrics["parity"] = m.group(1)
    m = re.search(r"(\d+)\s+migrations\b", text)
    if m:
        metrics["migrations_count"] = int(m.group(1))
    if metrics["parity"] is None and (metrics["mysql_contract"] or metrics["mariadb_contract"]):
        contracts = [c for c in (metrics["mysql_contract"], metrics["mariadb_contract"]) if c]
        metrics["parity"] = "PASS" if all(c == "PASS" for c in contracts) else "FAIL"
    if all(v is None for v in metrics.values()):
        warnings.append("missing_evidence")
    return {"parser": "schema_contract", "confidence": "LOG_DERIVED",
            "metrics": metrics, "warnings": warnings}
