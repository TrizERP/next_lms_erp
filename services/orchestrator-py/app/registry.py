"""Agent registry: identity, purpose, capabilities, product scope, permissions and version.

Registering an agent here makes it *routable*; it does not make it runnable. The agents themselves live in Laravel's Central Agent
Registry (see ``GET /agents`` of the Autonomous Development API) and the router also honours that per-institute availability.
"""
from __future__ import annotations

import re
import threading
from typing import Literal

from pydantic import BaseModel, Field, field_validator

Product = Literal["k12", "g2g", "enterprise_brain"]
ALL_PRODUCTS: tuple[Product, ...] = ("k12", "g2g", "enterprise_brain")

_VERSION = re.compile(r"^\d+\.\d+\.\d+$")


def version_key(v: str) -> tuple[int, int, int]:
    a, b, c = v.split(".")
    return int(a), int(b), int(c)


class AgentDefinition(BaseModel):
    agent_key: str = Field(pattern=r"^[a-z][a-z0-9_]{2,63}$")  # identity; equals Laravel's agent_key
    name: str
    purpose: str
    role: str
    capabilities: list[str] = Field(min_length=1)  # e.g. "task.coding"
    product_scope: list[Product] = Field(min_length=1)
    permissions: list[str] = Field(default_factory=list)  # what the agent needs the caller to hold
    version: str = "1.0.0"
    enabled: bool = True

    @field_validator("version")
    @classmethod
    def _semver(cls, v: str) -> str:
        if not _VERSION.match(v):
            raise ValueError("version must look like 1.0.0")
        return v

    @field_validator("capabilities")
    @classmethod
    def _caps(cls, v: list[str]) -> list[str]:
        for c in v:
            if not re.match(r"^[a-z]+(\.[a-z_]+)+$", c):
                raise ValueError(f"capability {c!r} must look like 'task.coding'")
        return v


class AgentRegistry:
    """Holds every version of every agent. Thread-safe; lookups return the newest enabled version."""

    def __init__(self) -> None:
        self._agents: dict[str, dict[str, AgentDefinition]] = {}
        self._lock = threading.Lock()

    def register(self, agent: AgentDefinition) -> AgentDefinition:
        with self._lock:
            versions = self._agents.setdefault(agent.agent_key, {})
            if agent.version in versions and versions[agent.version] != agent:
                raise ValueError(f"{agent.agent_key} {agent.version} is already registered with different contents; bump the version")
            versions[agent.version] = agent
        return agent

    def get(self, agent_key: str, version: str | None = None) -> AgentDefinition | None:
        with self._lock:
            versions = self._agents.get(agent_key, {})
            if version:
                return versions.get(version)
            enabled = [a for a in versions.values() if a.enabled]
            return max(enabled, key=lambda a: version_key(a.version), default=None)

    def latest_any(self, agent_key: str) -> AgentDefinition | None:
        with self._lock:
            return max(self._agents.get(agent_key, {}).values(), key=lambda a: version_key(a.version), default=None)

    def disable(self, agent_key: str) -> None:
        """Withdraw an agent: every version stops being routable (history is kept)."""
        with self._lock:
            for v, a in self._agents.get(agent_key, {}).items():
                self._agents[agent_key][v] = a.model_copy(update={"enabled": False})

    def list(self, include_old_versions: bool = False) -> list[AgentDefinition]:
        with self._lock:
            out: list[AgentDefinition] = []
            for versions in self._agents.values():
                ordered = sorted(versions.values(), key=lambda a: version_key(a.version), reverse=True)
                out.extend(ordered if include_old_versions else ordered[:1])
            return sorted(out, key=lambda a: a.agent_key)

    def with_capability(self, capability: str, product: str) -> list[AgentDefinition]:
        return [a for a in self.list() if a.enabled and capability in a.capabilities and product in a.product_scope]


def agent_contract_hash(a: AgentDefinition) -> tuple:
    return (a.name, a.purpose, a.role, tuple(a.capabilities), tuple(a.product_scope), tuple(a.permissions))


def bump_patch(v: str) -> str:
    a, b, c = version_key(v)
    return f"{a}.{b}.{c + 1}"


def sync_agents(reg: AgentRegistry, discovered: list[AgentDefinition]) -> list[AgentDefinition]:
    """Bring the registry in line with what Laravel's contract says right now. An agent whose description changed gets a new
    patch version (old versions are kept); an unchanged one is left alone; one Laravel no longer lists is disabled."""
    seen = set()
    out = []
    for d in discovered:
        seen.add(d.agent_key)
        current = reg.get(d.agent_key)  # newest *enabled* version
        if current and agent_contract_hash(current) == agent_contract_hash(d):
            out.append(current)
            continue
        latest = reg.latest_any(d.agent_key)  # also covers an agent that was withdrawn and has come back
        out.append(reg.register(d.model_copy(update={"version": bump_patch(latest.version)}) if latest else d))
    for a in reg.list():
        if a.agent_key not in seen and a.enabled:
            reg.disable(a.agent_key)
    return out
