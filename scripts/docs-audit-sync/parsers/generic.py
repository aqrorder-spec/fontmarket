"""Generic parser for unknown/unregistered workflows: classification only
(work order §11.4). Produces no evidence metrics — an unknown workflow is
never trusted as required release evidence."""


def parse(text):
    return {"parser": "generic", "confidence": "NONE", "warnings": []}
