"""Builds agent definitions from what the backend publishes (GET /workflow and GET /agents), never from a list in this repo."""
from __future__ import annotations

from .registry import AgentDefinition

# The one access rule the contract states ("Administrators only"); Laravel enforces it on every call.
ADMIN_PERMISSION = "autonomous_dev:admin"


def definitions_from_contract(contract: dict, product_scope: list[str]) -> list[AgentDefinition]:
    """capabilities = the planning node an agent serves (``planning.<node id>``) plus the task types it is the default for
    (``task.<type>``), both read from the contract's graph. Version = contract version + a patch counter."""
    caps: dict[str, list[str]] = {}
    for node in contract["graph"]["planning"]["nodes"]:
        caps.setdefault(node["agent_key"], []).append(f"planning.{node['id']}")
    for task_type, agent_key in contract["graph"]["execution"]["agent_by_task_type"].items():
        caps.setdefault(agent_key, []).append(f"task.{task_type}")

    base = ".".join((contract["version"].split(".") + ["0", "0"])[:2]) + ".0"
    return [
        AgentDefinition(
            agent_key=key, name=a["name"], purpose=a["purpose"], role=a["role"], capabilities=sorted(set(caps.get(key, []))) or [f"role.{a['role']}"],
            product_scope=product_scope, permissions=[ADMIN_PERMISSION], version=base,
        )
        for key, a in contract["agents"].items()
    ]


def unavailable_from_agents(agents: list[dict]) -> list[str]:
    """Agents Laravel lists as not registered/available for this institute (GET /agents)."""
    return [a["agent_key"] for a in agents if not a.get("available")]
