"""One-line JSON logs. Anything that looks like a bearer token is scrubbed before it is written."""
import json
import logging
import re
import sys

_BEARER = re.compile(r"Bearer\s+[A-Za-z0-9._~+/=-]+", re.I)
_JWT = re.compile(r"eyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]*")

logger = logging.getLogger("orchestrator")


def clean(v):
    return _JWT.sub("***", _BEARER.sub("Bearer ***", v)) if isinstance(v, str) else v


class JsonFormatter(logging.Formatter):
    def format(self, record: logging.LogRecord) -> str:
        out = {"ts": self.formatTime(record, "%Y-%m-%dT%H:%M:%S"), "level": record.levelname, "event": clean(record.getMessage())}
        out.update({k: clean(v) for k, v in getattr(record, "fields", {}).items()})
        return json.dumps(out, default=str)


def setup_logging(level: str = "INFO") -> None:
    h = logging.StreamHandler(sys.stdout)
    h.setFormatter(JsonFormatter())
    logger.handlers[:] = [h]
    logger.setLevel(level.upper())
    logger.propagate = False


def log(event: str, level: int = logging.INFO, **fields) -> None:
    logger.log(level, event, extra={"fields": fields})
