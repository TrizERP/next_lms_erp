"""Start the real server against the configured backend and probe it WITHOUT any credentials. Writes nothing; stops only its own process."""
import os, subprocess, sys, time, urllib.error, urllib.request

root = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
port = 8791
p = subprocess.Popen([sys.executable, "-m", "uvicorn", "app.main:app_factory", "--factory", "--port", str(port)], cwd=root, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)


def call(method, path, headers=None):
    req = urllib.request.Request(f"http://127.0.0.1:{port}{path}", method=method, headers=headers or {}, data=b"{}" if method == "POST" else None)
    try:
        r = urllib.request.urlopen(req); return r.status, r.read().decode()[:160]
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode()[:160]


try:
    for _ in range(50):
        try: urllib.request.urlopen(f"http://127.0.0.1:{port}/health"); break
        except OSError: time.sleep(0.2)
    print("GET  /health", call("GET", "/health"))
    print("GET  /health/ready", call("GET", "/health/ready"))
    print("GET  /tasks  (no token)", call("GET", "/tasks"))
    print("GET  /tasks  (malformed token)", call("GET", "/tasks", {"Authorization": "Bearer not-a-jwt"}))
    print("POST /tasks  (no token)", call("POST", "/tasks", {"Content-Type": "application/json"}))
    print("GET  /agents (no token)", call("GET", "/agents"))
finally:
    p.terminate(); p.wait(10)
