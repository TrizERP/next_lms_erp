import pytest

from app.discovery import definitions_from_contract
from app.registry import AgentDefinition, AgentRegistry, sync_agents
from tests.fake_laravel import CONTRACT
from app.router import AgentRouter, RoutingError, capability_for_task_type
from app.workflow import analyse_dependencies, flatten_tasks


def default_registry():
    reg = AgentRegistry()
    sync_agents(reg, definitions_from_contract(CONTRACT, ["k12", "g2g", "enterprise_brain"]))
    return reg


def test_registry_is_built_from_the_contract_and_resyncs_with_version_bumps():
    reg = default_registry()
    assert reg.get("dev_manager").capabilities == ["planning.delegate", "planning.intake"]
    assert reg.get("dev_testing").capabilities == ["task.testing"] and reg.get("dev_testing").version == "1.0.0"
    changed = {**CONTRACT, "agents": {**CONTRACT["agents"], "dev_testing": {**CONTRACT["agents"]["dev_testing"], "purpose": "Runs tests, now with coverage."}}}
    sync_agents(reg, definitions_from_contract(changed, ["k12"]))
    assert reg.get("dev_testing").version == "1.0.1" and reg.get("dev_testing", "1.0.0").purpose == "Runs tests."
    gone = {**CONTRACT, "agents": {k: v for k, v in CONTRACT["agents"].items() if k != "dev_testing"}}
    sync_agents(reg, definitions_from_contract(gone, ["k12"]))
    assert reg.get("dev_testing") is None  # no longer published => disabled, never routed


def test_default_registry_has_the_six_development_agents_with_full_metadata():
    reg = default_registry()
    keys = {a.agent_key for a in reg.list()}
    assert keys == {"dev_manager", "dev_requirement_analyst", "dev_code_development", "dev_testing", "dev_code_review", "dev_github_integration"}
    for a in reg.list():
        assert a.purpose and a.capabilities and a.product_scope and a.version


def test_versioning_newest_wins_and_a_changed_version_must_be_bumped():
    reg = default_registry()
    base = reg.get("dev_testing")
    with pytest.raises(ValueError):
        reg.register(base.model_copy(update={"purpose": "changed"}))
    reg.register(base.model_copy(update={"purpose": "changed", "version": "1.1.0"}))
    assert reg.get("dev_testing").version == "1.1.0"
    assert reg.get("dev_testing", "1.0.0").purpose != "changed"
    reg.register(reg.get("dev_testing").model_copy(update={"version": "2.0.0", "enabled": False}))
    assert reg.get("dev_testing").version == "1.1.0"  # a disabled version is never served


def test_invalid_definitions_are_refused():
    with pytest.raises(ValueError):
        AgentDefinition(agent_key="x", name="n", purpose="p", role="r", capabilities=["bad"], product_scope=["k12"])


@pytest.mark.parametrize("task_type,agent", [("analysis", "dev_requirement_analyst"), ("coding", "dev_code_development"), ("testing", "dev_testing"), ("review", "dev_code_review"), ("integration", "dev_github_integration")])
def test_router_picks_the_agent_for_each_task_type(task_type, agent):
    r = AgentRouter(default_registry()).route(capability_for_task_type(task_type), "k12")
    assert r.agent.agent_key == agent


def test_router_refuses_unavailable_unpermitted_and_unknown():
    router = AgentRouter(default_registry())
    with pytest.raises(RoutingError, match="not registered or available"):
        router.route("task.coding", "k12", unavailable=["dev_code_development"])
    with pytest.raises(RoutingError, match="lacks permission"):
        router.route("task.coding", "k12", granted_permissions=["something:else"])
    with pytest.raises(RoutingError, match="no enabled agent"):
        router.route("task.nothing", "k12")
    with pytest.raises(RoutingError, match="unknown task type"):
        capability_for_task_type("deploy")


def test_router_respects_product_scope_and_prefers_the_assigned_agent():
    reg = AgentRegistry()
    mk = lambda key, products: AgentDefinition(agent_key=key, name=key, purpose="p", role="coding", capabilities=["task.coding"], product_scope=products)
    reg.register(mk("coder_a", ["k12"]))
    reg.register(mk("coder_b", ["k12", "g2g"]))
    router = AgentRouter(reg)
    assert router.route("task.coding", "g2g").agent.agent_key == "coder_b"
    assert router.route("task.coding", "k12", prefer="coder_b").agent.agent_key == "coder_b"
    assert router.route("task.coding", "k12").agent.agent_key == "coder_a"  # deterministic tie-break


def test_dependency_analysis():
    t = lambda i, status, deps=(): {"id": i, "status": status, "depends_on": list(deps), "subtasks": []}
    d = analyse_dependencies([t(1, "completed"), t(2, "assigned", [1]), t(3, "pending", [2])])
    assert d["ready"] == [2] and d["waiting"] == {"3": [2]} and d["order"] == [1, 2, 3] and not d["has_cycle"]
    assert analyse_dependencies([t(1, "pending", [2]), t(2, "pending", [1])])["has_cycle"]
    assert analyse_dependencies([t(1, "pending", [9])])["missing"] == [9]
    assert [x["id"] for x in flatten_tasks([{"id": 1, "subtasks": [{"id": 2, "subtasks": []}]}])] == [1, 2]


def test_claims_are_read_from_the_token_with_no_fallback_institute():
    from app.auth import AuthError, read_claims
    from tests.fake_laravel import make_token

    c = read_claims(make_token(user=7, institute="259"))
    assert (c.user_id, c.institute_id) == ("7", "259")
    assert read_claims(make_token(institute="1,0")).institute_id == "1"  # the first institute, as Laravel's default selection
    for bad in ["", "a.b", "a.b.c", make_token(institute=""), make_token(institute="abc"), make_token(institute="0"), make_token(exp_in=-5), make_token(user=0)]:
        with pytest.raises(AuthError):
            read_claims(bad)
