"""Capability-based agent router: pick an agent for a capability, a product and the caller's permissions."""
from __future__ import annotations

from collections.abc import Collection
from dataclasses import dataclass

from .registry import AgentDefinition, AgentRegistry, version_key

TASK_TYPES = ("analysis", "coding", "testing", "review", "integration")


class RoutingError(Exception):
    """No agent can take the work. ``reason`` says why, so a person can fix it rather than guess."""

    def __init__(self, capability: str, reason: str):
        super().__init__(f"Cannot route {capability!r}: {reason}")
        self.capability = capability
        self.reason = reason


@dataclass(frozen=True)
class Route:
    capability: str
    agent: AgentDefinition
    considered: tuple[str, ...]


def capability_for_task_type(task_type: str) -> str:
    if task_type not in TASK_TYPES:
        raise RoutingError(f"task.{task_type}", f"unknown task type (expected one of {', '.join(TASK_TYPES)})")
    return f"task.{task_type}"


class AgentRouter:
    def __init__(self, registry: AgentRegistry):
        self.registry = registry

    def route(
        self,
        capability: str,
        product: str,
        granted_permissions: Collection[str] | None = None,
        unavailable: Collection[str] = (),
        prefer: str | None = None,
    ) -> Route:
        """Candidates must offer the capability for the product, be enabled, be available for the institute and need no
        permission the caller lacks. ``prefer`` (e.g. an agent already assigned) wins a tie; otherwise the newest version,
        then the narrowest permission set, then the key, so the choice is deterministic."""
        candidates = self.registry.with_capability(capability, product)
        if not candidates:
            raise RoutingError(capability, f"no enabled agent offers it for product {product!r}")

        considered = tuple(a.agent_key for a in candidates)
        usable = [a for a in candidates if a.agent_key not in set(unavailable)]
        if not usable:
            raise RoutingError(capability, f"{', '.join(considered)} not registered or available for this institute")

        if granted_permissions is not None:
            granted = set(granted_permissions)
            allowed = [a for a in usable if set(a.permissions) <= granted]
            if not allowed:
                missing = sorted(set().union(*(set(a.permissions) for a in usable)) - granted)
                raise RoutingError(capability, f"the caller lacks permission(s): {', '.join(missing)}")
            usable = allowed

        usable.sort(key=lambda a: (a.agent_key != prefer, tuple(-n for n in version_key(a.version)), len(a.permissions), a.agent_key))
        return Route(capability, usable[0], considered)
