"""READ-ONLY checks of the integration against the real backend. Writes nothing.

  set ORCH_TOKEN=<administrator JWT>
  python scripts/live_check.py [--environment local]

Verifies: backend reachable, pilot switched on, token is an administrator of the institute, the contract has the shape the
service depends on, the six agents are registered for the institute, and the capability router resolves every task type.
"""
import argparse, asyncio, os, sys

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
from app.auth import AuthError, read_claims  # noqa: E402
from app.config import get_settings  # noqa: E402
from app.discovery import definitions_from_contract, unavailable_from_agents  # noqa: E402
from app.laravel import ApiError, AutonomousDevClient, TransientError  # noqa: E402
from app.registry import AgentRegistry, sync_agents  # noqa: E402
from app.router import TASK_TYPES, AgentRouter, RoutingError  # noqa: E402

ok = True


def check(name, passed, detail=""):
    global ok
    ok &= bool(passed)
    print(f"[{'PASS' if passed else 'FAIL'}] {name}" + (f": {detail}" if detail else ""))


async def main():
    ap = argparse.ArgumentParser(); ap.add_argument("--environment"); a = ap.parse_args()
    token = os.environ.get("ORCH_TOKEN")
    if not token:
        print("Set ORCH_TOKEN."); return 2
    try:
        claims = read_claims(token)
    except AuthError as e:
        print(e.message); return 2
    print(f"caller: user {claims.user_id}, institute {claims.institute_id} (from the token)")
    s = get_settings()
    url = s.autonomous_dev_url(a.environment)
    print("backend:", url)
    c = AutonomousDevClient(url, token, None, s.http_timeout_seconds)
    try:
        contract = await c.workflow()
        check("GET /workflow (admin, pilot on)", True, f"contract version {contract['version']}")
        check("contract shape", all(k in contract for k in ("graph", "agents", "calls")) and "agent_by_task_type" in contract["graph"]["execution"])
        agents = await c.agents()
        down = unavailable_from_agents(agents)
        check("GET /agents: all registered and available", not down and len(agents) == 6, f"unavailable={down}" if down else f"{len(agents)} agents")
        reg = AgentRegistry(); sync_agents(reg, definitions_from_contract(contract, s.product_scope)); r = AgentRouter(reg)
        for t in TASK_TYPES:
            try:
                check(f"route task.{t}", True, r.route(f"task.{t}", s.product_scope[0], unavailable=down).agent.agent_key)
            except RoutingError as e:
                check(f"route task.{t}", False, e.reason)
        projects = await c._call("GET", "/projects?per_page=5")
        check("GET /projects", True, f"{projects['meta']['total']} project(s): " + ", ".join(f"{p['id']}={p['project_key']}" for p in projects["items"]))
    except (ApiError, TransientError) as e:
        check("backend call", False, str(e))
    finally:
        await c.aclose()
    return 0 if ok else 1


raise SystemExit(asyncio.run(main()))
