"""Who is calling, read from the token the logged-in LMS K12 user already holds (their Laravel session JWT).

Two modes, chosen by whether ``JWT_SECRET`` is configured for this service (the same value Laravel signs with; it is read from the
environment and never written in code or committed):

* **Verified** (secret set): the HMAC signature, ``exp``/``nbf`` and, when configured, ``iss``/``aud`` are checked here, before any
  claim is trusted. Only HS256/HS384/HS512 are accepted, the token's ``alg`` must equal the configured one (so ``alg: none`` and
  algorithm-swap tokens are refused), and a token with no ``exp`` is refused.
* **Unverified** (no secret): claims are only read, as before. That is safe ONLY for routes that then ask Laravel to accept the very
  same token (``verify_caller``); routes that do not (the MCP read routes) refuse to run in this mode (see ``require_verification``).
"""
from __future__ import annotations

import base64
import hashlib
import hmac
import json
import time
from dataclasses import dataclass


class AuthError(Exception):
    def __init__(self, message: str, status: int = 401):
        super().__init__(message)
        self.message = message
        self.status = status


@dataclass(frozen=True)
class Claims:
    user_id: str
    institute_id: str  # the institute Laravel selects by default for this token: the first of sub_institute_id
    expires_at: int | None


def _b64(part: str) -> bytes:
    return base64.urlsafe_b64decode(part + "=" * (-len(part) % 4))


def read_claims(token: str, now: float | None = None) -> Claims:
    parts = token.split(".")
    if len(parts) != 3 or not all(parts):
        raise AuthError("The bearer token is not a valid session token.")
    try:
        payload = json.loads(_b64(parts[1]))
    except Exception:
        raise AuthError("The bearer token is not a valid session token.") from None
    if not isinstance(payload, dict):
        raise AuthError("The bearer token is not a valid session token.")

    exp = payload.get("exp")
    if isinstance(exp, (int, float)) and exp <= (now if now is not None else time.time()):
        raise AuthError("The session token has expired.")

    user = payload.get("id", payload.get("sub"))
    institutes = [i.strip() for i in str(payload.get("sub_institute_id") or "").split(",") if i.strip()]
    if user in (None, "", 0, "0") or not institutes or not institutes[0].isdigit() or int(institutes[0]) <= 0:
        # No fallback institute: a token without one cannot act for anybody.
        raise AuthError("The session token carries no user or institute.")
    return Claims(str(user), institutes[0], int(exp) if isinstance(exp, (int, float)) else None)


_HMAC = {"HS256": hashlib.sha256, "HS384": hashlib.sha384, "HS512": hashlib.sha512}
_BAD = "The bearer token is not a valid session token."


def verify_claims(
    token: str,
    secret: str,
    algorithm: str = "HS256",
    issuer: str = "",
    audience: str = "",
    leeway: int = 0,
    now: float | None = None,
) -> Claims:
    """Verify the signature and the registered claims, then return the same Claims ``read_claims`` would. Raises AuthError."""
    algorithm = (algorithm or "HS256").upper()
    digest = _HMAC.get(algorithm)
    if not secret or digest is None:
        raise AuthError("Token verification is not configured for this service.", 503)
    parts = token.split(".")
    if len(parts) != 3 or not all(parts):
        raise AuthError(_BAD)
    try:
        header = json.loads(_b64(parts[0]))
        signature = _b64(parts[2])
    except Exception:
        raise AuthError(_BAD) from None
    if not isinstance(header, dict) or str(header.get("alg", "")).upper() != algorithm:
        raise AuthError(_BAD)  # covers alg=none and an algorithm swap
    expected = hmac.new(secret.encode(), f"{parts[0]}.{parts[1]}".encode(), digest).digest()
    if not hmac.compare_digest(expected, signature):
        raise AuthError(_BAD)

    try:
        payload = json.loads(_b64(parts[1]))
    except Exception:
        raise AuthError(_BAD) from None
    if not isinstance(payload, dict):
        raise AuthError(_BAD)

    t = now if now is not None else time.time()
    exp, nbf = payload.get("exp"), payload.get("nbf")
    if not isinstance(exp, (int, float)):
        raise AuthError(_BAD)  # a verified token must expire
    if exp + leeway <= t:
        raise AuthError("The session token has expired.")
    if isinstance(nbf, (int, float)) and nbf - leeway > t:
        raise AuthError("The session token is not valid yet.")
    if issuer and payload.get("iss") != issuer:
        raise AuthError(_BAD)
    if audience:
        aud = payload.get("aud")
        auds = aud if isinstance(aud, list) else [aud]
        if audience not in auds:
            raise AuthError(_BAD)

    return read_claims(token, now=0.0)  # exp/nbf were checked above, with leeway
