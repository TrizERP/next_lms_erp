"""Run the requirement-to-task workflow against the REAL backend through this service (in-process).

  set ORCH_TOKEN=<administrator JWT>          (kept out of the command line and out of shell history)
  python scripts/run_sample.py --project-id <id> --title ... --body ... [--environment local|live]

Use the logged-in administrator's own session token. The backend URL comes from BACKEND_ENVIRONMENTS / BACKEND_ENV in .env. Nothing is approved for you: each pending approval is
shown and you type approve or reject. This writes real rows (requirement, tasks, executions, approvals) through Laravel,
so use a test institute and a project you are happy to add a requirement to.
"""
from __future__ import annotations

import argparse
import asyncio
import os
import sys
import tempfile

import httpx

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
from app.config import get_settings  # noqa: E402
from app.main import create_app  # noqa: E402


async def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--project-id", type=int, required=True)
    ap.add_argument("--environment")
    ap.add_argument("--title", required=True)
    ap.add_argument("--body", required=True, help="the requirement text (5-4000 chars)")
    ap.add_argument("--product", default="k12")
    a = ap.parse_args()
    token = os.environ.get("ORCH_TOKEN")
    if not token:
        print("Set ORCH_TOKEN to an administrator JWT."); return 2

    settings = get_settings().model_copy(update={"sqlite_path": os.path.join(tempfile.mkdtemp(), "sample.sqlite")})
    app = create_app(settings)
    headers = {"Authorization": f"Bearer {token}"}  # the institute is the token's; it is never passed separately
    if a.environment:
        headers["X-Backend-Environment"] = a.environment

    async with app.router.lifespan_context(app), httpx.AsyncClient(transport=httpx.ASGITransport(app=app), base_url="http://svc", timeout=None) as http:
        sub = await http.post("/tasks", headers=headers, json={
            "task_type": "development_requirement", "product": a.product,
            "input": {"project_id": a.project_id, "title": a.title, "body": a.body}})
        if sub.status_code >= 400:
            print(sub.status_code, sub.text); return 1
        task_id = sub.json()["task_id"]
        print("submitted", task_id)

        seen = 0
        while True:
            v = (await http.get(f"/tasks/{task_id}", headers=headers)).json()
            for t in v["trace"][seen:]:
                print(f"  [{t['node']}] {t['note']}" + (f"  (agent: {t['agent']})" if t.get("agent") else ""))
            seen = len(v["trace"])
            if v["status"] == "awaiting_approval":
                for ap_ in v["pending"]["approvals"]:
                    print(f"  >> approval #{ap_['id']} ({ap_['kind']}): {ap_['summary']}")
                answer = input("     approve or reject? ").strip().lower()
                if answer not in ("approve", "reject"):
                    print("     not a decision; stopping (resume later with the decision endpoint)"); return 1
                await http.post(f"/tasks/{task_id}/decision", headers=headers, json={"decision": answer})
            elif v["status"] == "awaiting_clarification":
                answers = [input(f"     {q} ") for q in v["pending"]["questions"]]
                await http.post(f"/tasks/{task_id}/clarifications", headers=headers, json={"answers": answers})
            elif v["status"] in ("completed", "failed", "rejected", "cancelled", "interrupted"):
                break
            await asyncio.sleep(2)

        print(f"\nfinal status: {v['status']}" + (f" - {v['error']}" if v["error"] else ""))
        for t in v["tasks"]:
            print(f"  {t['reference']}  {t['task_type']:<11} {t['status']:<10} agent={t['agent']}  depends_on={t['depends_on']}")
        return 0 if v["status"] == "completed" else 1


if __name__ == "__main__":
    raise SystemExit(asyncio.run(main()))
