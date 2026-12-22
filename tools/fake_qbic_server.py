#!/usr/bin/env python3
"""Fake Qbic TD-1050/TD-1060 LED API for testing the Spacepad Qbic LED driver without hardware.

Models what QbicLedDriver (app/lib/services/led/qbic_led_driver.dart) expects on localhost:8080:

  POST /v1/oauth2/token   JSON (or form) body
                          {"grant_type":"password","username":"admin","password":...}
                          {"grant_type":"refresh_token","refresh_token":...}
                          -> 200 {"access_token","refresh_token","token_type":"Bearer","expires_in"}
                          -> 400 {"detail":"Invalid_client"} on a wrong password or refresh token
  GET  /v1/led            -> 200 {"results":[<led names>]}           (needs a valid Bearer token)
  POST /v1/led/<name>     body {"red","green","blue"} 0..255 -> 200 {} and remembers the colour
  GET  /v1/led/<name>     -> 200 {"red","green","blue"} with the last colour
  no or expired token     -> 401 {"detail":"Invalid Authorization"}

Modes, to exercise the error paths:
  ok        normal behaviour (default)
  error     every LED call answers 500
  slow      every request waits --delay seconds before answering (driver times out after 2 s)
  noleds    GET /v1/led returns an empty list
  badjson   the token endpoint answers with broken JSON

Usage:
  python3 tools/fake_qbic_server.py [--port 8080] [--password 12345678] [--token-ttl 60]
                                    [--leds front_led,side_led] [--mode ok]

On an Android emulator run `adb reverse tcp:8080 tcp:8080` so localhost:8080 in the app reaches
this server. The driver is only picked on a device whose model name is a TD-1050/TD-1060, so on an
emulator use a build that forces QbicLedDriver, or the Dart test harness against this server.
"""

import argparse
import json
import secrets
import sys
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs

lock = threading.Lock()
cfg = {}
tokens = {}          # access token -> expiry (epoch seconds)
refresh_tokens = set()
leds = {}            # name -> (r, g, b)
stats = {"token": 0, "refresh": 0, "list": 0, "set": 0, "unauthorized": 0}


def swatch(r, g, b):
    return f"\033[48;2;{r};{g};{b}m      \033[0m #{r:02X}{g:02X}{b:02X}"


def issue_tokens():
    access, refresh = secrets.token_hex(8), secrets.token_hex(8)
    tokens[access] = time.time() + cfg["token_ttl"]
    refresh_tokens.add(refresh)
    return {"access_token": access, "refresh_token": refresh, "token_type": "Bearer",
            "expires_in": cfg["token_ttl"]}


class Handler(BaseHTTPRequestHandler):
    server_version = "FakeQbic/1.0"

    def log_message(self, fmt, *args):
        pass

    def reply(self, status, payload=None, raw=None):
        body = raw if raw is not None else json.dumps(payload if payload is not None else {}).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)
        print(f"  -> {status}")

    def body(self):
        length = int(self.headers.get("Content-Length") or 0)
        raw = self.rfile.read(length) if length else b""
        if "application/x-www-form-urlencoded" in (self.headers.get("Content-Type") or ""):
            return {k: v[0] for k, v in parse_qs(raw.decode()).items()}
        try:
            data = json.loads(raw or b"{}")
            return data if isinstance(data, dict) else None
        except ValueError:
            return None

    def authorized(self):
        auth = self.headers.get("Authorization") or ""
        token = auth[7:] if auth.startswith("Bearer ") else None
        with lock:
            expiry = tokens.get(token)
            if expiry is None or expiry < time.time():
                stats["unauthorized"] += 1
                return False
        return True

    def handle_any(self, method):
        print(f"{method} {self.path}  auth={'yes' if self.headers.get('Authorization') else 'no'}")
        if cfg["mode"] == "slow":
            time.sleep(cfg["delay"])
        path = self.path.split("?")[0].rstrip("/")

        if path == "/v1/oauth2/token" and method == "POST":
            return self.token()
        if not path.startswith("/v1/led"):
            return self.reply(404, {"detail": "Not found"})
        if not self.authorized():
            return self.reply(401, {"detail": "Invalid Authorization"})
        if cfg["mode"] == "error":
            return self.reply(500, {"detail": "Internal error"})

        if path == "/v1/led" and method == "GET":
            stats["list"] += 1
            return self.reply(200, {"results": [] if cfg["mode"] == "noleds" else list(leds)})

        name = path[len("/v1/led/"):]
        if name not in leds:
            return self.reply(404, {"detail": f"Unknown LED {name}"})
        if method == "GET":
            r, g, b = leds[name]
            return self.reply(200, {"red": r, "green": g, "blue": b})

        data = self.body()
        try:
            rgb = tuple(int(data[k]) for k in ("red", "green", "blue"))
            if not all(0 <= v <= 255 for v in rgb):
                raise ValueError
        except (TypeError, KeyError, ValueError):
            return self.reply(400, {"detail": "red, green and blue must be 0..255"})
        with lock:
            leds[name] = rgb
            stats["set"] += 1
        print(f"  LED {name:<10} {swatch(*rgb)}")
        return self.reply(200, {})

    def token(self):
        data = self.body()
        if cfg["mode"] == "badjson":
            return self.reply(200, raw=b'{"access_token":"leaky"')
        if data is None:
            return self.reply(400, {"detail": "Invalid JSON"})
        grant = data.get("grant_type")
        with lock:
            if grant == "password":
                stats["token"] += 1
                ok = data.get("username") == "admin" and data.get("password") == cfg["password"]
                print(f"  password grant ({'ok' if ok else 'wrong password'})")
            elif grant == "refresh_token":
                stats["refresh"] += 1
                ok = data.get("refresh_token") in refresh_tokens
                if ok:
                    refresh_tokens.discard(data["refresh_token"])
                print(f"  refresh grant ({'ok' if ok else 'unknown token'})")
            else:
                ok = False
            if not ok:
                return self.reply(400, {"detail": "Invalid_client"})
            return self.reply(200, issue_tokens())

    def do_GET(self):
        self.handle_any("GET")

    def do_POST(self):
        self.handle_any("POST")


def main():
    parser = argparse.ArgumentParser(description="Fake Qbic LED API")
    parser.add_argument("--host", default="127.0.0.1")
    parser.add_argument("--port", type=int, default=8080)
    parser.add_argument("--password", default="12345678", help="the panel's admin password")
    parser.add_argument("--token-ttl", type=int, default=3600, help="seconds an access token lives")
    parser.add_argument("--leds", default="front_led,side_led")
    parser.add_argument("--mode", choices=["ok", "error", "slow", "noleds", "badjson"], default="ok")
    parser.add_argument("--delay", type=float, default=3.0, help="seconds to stall in slow mode")
    args = parser.parse_args()
    cfg.update(password=args.password, token_ttl=args.token_ttl, mode=args.mode, delay=args.delay)
    leds.update({name: (0, 0, 0) for name in args.leds.split(",") if name})
    sys.stdout.reconfigure(line_buffering=True)

    server = ThreadingHTTPServer((args.host, args.port), Handler)
    server.daemon_threads = True
    print(f"Fake Qbic LED API on http://{args.host}:{args.port} (mode: {args.mode}, "
          f"token ttl: {args.token_ttl}s, leds: {', '.join(leds)})")
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        pass
    finally:
        print(f"stats: {stats}")


if __name__ == "__main__":
    main()
