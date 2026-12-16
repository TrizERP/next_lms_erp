import json
from functools import lru_cache
from typing import Annotated

from pydantic import field_validator, model_validator
from pydantic_settings import BaseSettings, NoDecode, SettingsConfigDict


class Settings(BaseSettings):
    """Everything environment-specific comes from the environment / .env. There is no URL, tenant or agent in this file."""

    model_config = SettingsConfigDict(env_file=".env", extra="ignore")

    service_name: str = "triz-orchestrator-py"
    service_version: str = "0.2.0"

    # Named backends, e.g. {"local": "http://127.0.0.1:8000", "live": "https://..."}; the active one is BACKEND_ENV
    # (falling back to APP_ENV). A request may pick another *named* one with X-Backend-Environment, never an arbitrary URL.
    backend_environments: dict[str, str]
    backend_env: str = ""
    app_env: str = ""
    laravel_ai_prefix: str = "api/ai"  # the backend's ai.route_prefix

    sqlite_path: str = "data/checkpoints.sqlite"
    http_timeout_seconds: float = 60.0
    run_timeout_seconds: float = 1900.0

    max_retries: int = 3
    retry_backoff_seconds: float = 1.0
    max_advance_cycles: int = 25
    rate_limit_per_minute: int = 120
    product_scope: list[str] = ["k12", "g2g", "enterprise_brain"]
    log_level: str = "INFO"

    # -- Session-token verification (see app/auth.py). The SAME secret Laravel signs with, supplied by the environment only; nothing here
    # invents or defaults one. Empty = claims are read unverified, and the MCP routes (which never call Laravel to re-check) refuse to run.
    jwt_secret: str = ""
    jwt_algorithm: str = "HS256"
    jwt_issuer: str = ""    # when set, the token's `iss` must equal it
    jwt_audience: str = ""  # when set, the token's `aud` must include it
    jwt_leeway_seconds: int = 0

    # -- MCP client (see app/mcp_client.py). The pilot allow-list mirrors Laravel's config/mcp.php `clients.orchestrator`; both must permit a tool.
    mcp_path: str = "api/mcp"
    mcp_client_name: str = "orchestrator"
    mcp_client_secret: str = ""  # shared with Laravel's MCP_ORCHESTRATOR_SECRET; when set every MCP request is signed
    mcp_allowed_tools: Annotated[list[str], NoDecode] = [
        "github.repository.get", "github.pulls.list", "github.file.read", "github.issue.comment",
        "orchestration.agents", "orchestration.run_status",
    ]
    mcp_sandbox_only: bool = True
    mcp_max_retries: int = 2
    mcp_default_timeout_seconds: float = 30.0
    mcp_max_timeout_seconds: float = 120.0
    mcp_max_result_bytes: int = 262144
    mcp_catalog_ttl_seconds: float = 60.0

    @field_validator("mcp_allowed_tools", mode="before")
    @classmethod
    def _tools(cls, v):
        if isinstance(v, str):
            v = json.loads(v) if v.strip().startswith("[") else [t for t in v.split(",")]
        return [t.strip().lower() for t in v if t.strip()]

    @field_validator("backend_environments", mode="before")
    @classmethod
    def _parse(cls, v):
        return json.loads(v) if isinstance(v, str) else v

    @model_validator(mode="after")
    def _check(self):
        if not self.backend_environments:
            raise ValueError("BACKEND_ENVIRONMENTS must name at least one backend")
        for name, url in self.backend_environments.items():
            if not url.startswith(("http://", "https://")):
                raise ValueError(f"backend environment {name!r} is not an http(s) URL")
        if self.active_environment not in self.backend_environments:
            raise ValueError(f"active environment {self.active_environment!r} (BACKEND_ENV/APP_ENV) is not in BACKEND_ENVIRONMENTS")
        return self

    @property
    def active_environment(self) -> str:
        return self.backend_env or self.app_env or next(iter(self.backend_environments))

    def mcp_url(self, environment: str | None = None) -> str:
        env = environment or self.active_environment
        if env not in self.backend_environments:
            raise KeyError(env)
        return f"{self.backend_environments[env].rstrip('/')}/{self.mcp_path.strip('/')}"

    def autonomous_dev_url(self, environment: str | None = None) -> str:
        env = environment or self.active_environment
        if env not in self.backend_environments:
            raise KeyError(env)
        return f"{self.backend_environments[env].rstrip('/')}/{self.laravel_ai_prefix.strip('/')}/autonomous-dev"


@lru_cache
def get_settings() -> Settings:
    return Settings()  # type: ignore[call-arg]
