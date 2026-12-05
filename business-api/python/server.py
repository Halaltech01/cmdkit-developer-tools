"""CommandKit Business API — a complete, runnable Python server (standard library only).

It answers all 22 actions from an in-memory demo store, so you can see exactly what
CommandKit expects, then swap the store for your own database calls (Django, Flask,
FastAPI: the logic is the same).

    CK_API_KEY=your-key python3 server.py              # listens on :8788
    PORT=9000 CK_API_KEY=your-key python3 server.py
"""
import hashlib
import hmac
import json
import os
import re
import sys
import time
from datetime import datetime, timedelta, timezone
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

KEY = os.environ.get("CK_API_KEY", "")
PORT = int(os.environ.get("PORT", "8788"))
HOST = os.environ.get("HOST", "127.0.0.1")
CHECK_SIGNATURE = os.environ.get("CK_CHECK_SIGNATURE", "1") != "0"
if len(KEY) < 16:
    sys.exit("Set CK_API_KEY (at least 16 characters) — the key from your Business Assistant page.")

# ── Demo store (replace with your database) ───────────────────────────────
STORE = json.loads((Path(__file__).parent.parent / "demo-data" / "store.json").read_text("utf-8"))
LAGOS = timezone(timedelta(hours=1))


def iso(dt: datetime) -> str:
    return dt.astimezone(LAGOS).replace(microsecond=0).isoformat()


_now = datetime.now(LAGOS)
for _t in STORE["transactions"]:
    _t["created_at"] = iso(_now - timedelta(minutes=_t["minutes_ago"]))
BLACKLIST: dict = {}
DONE: dict = {}


class ApiError(Exception):
    def __init__(self, code, message, data=None):
        super().__init__(message)
        self.code, self.message, self.data = code, message, data


def local_phone(s) -> str:
    d = re.sub(r"\D", "", str(s or ""))
    if len(d) == 13 and d.startswith("234"):
        d = "0" + d[3:]
    if len(d) == 10 and not d.startswith("0"):
        d = "0" + d
    return d


def customer(cid):
    return next((c for c in STORE["customers"] if str(c["id"]) == str(cid)), None)


def txn(t, with_customer=False):
    x = {k: v for k, v in t.items() if k != "minutes_ago"}
    if with_customer:
        x["customer"] = customer(t["customer_id"])
    return x


def recent_for(cid, n=3):
    n = max(0, min(20, int(n or 0)))
    mine = sorted((t for t in STORE["transactions"] if str(t["customer_id"]) == str(cid)), key=lambda t: t["minutes_ago"])
    return [txn(t) for t in mine[:n]]


def parse(s) -> datetime:
    return datetime.fromisoformat(str(s).replace("Z", "+00:00"))


def in_range(at, frm, to) -> bool:
    return parse(frm) <= parse(at) < parse(to)


def once(key, work):
    """Money actions: the same idempotency_key twice does the work once and returns the first result."""
    if not key:
        raise ApiError("bad_request", "idempotency_key is required")
    if key not in DONE:
        DONE[key] = work()
    return DONE[key]


# ── The actions ───────────────────────────────────────────────────────────
def ping(p):
    return {"name": STORE["name"], "timezone": STORE["timezone"], "version": "1.0", "actions": list(ACTIONS), "levels": STORE["levels"]}


def customer_find(p):
    q = str(p.get("q", "")).strip().lower()
    phone = local_phone(q)
    found = [c for c in STORE["customers"]
             if (len(phone) >= 10 and c["phone"] == phone) or c["email"].lower() == q or c["username"].lower() == q or str(c["id"]) == q]
    return {"customers": [dict(c, transactions=recent_for(c["id"], p.get("transactions", 3))) for c in found[:5]]}


def customer_get(p):
    c = customer(p.get("id"))
    if not c:
        raise ApiError("not_found", "No such customer")
    return {"customer": dict(c, transactions=recent_for(c["id"], p.get("transactions", 3)))}


def transaction_get(p):
    t = next((x for x in STORE["transactions"] if x["reference"] == p.get("reference")), None)
    if not t:
        raise ApiError("not_found", "No such transaction")
    return {"transaction": txn(t, True)}


def transactions_list(p):
    rows = sorted((t for t in STORE["transactions"]
                   if in_range(t["created_at"], p["from"], p["to"]) and (not p.get("status") or t["status"] == p["status"])),
                  key=lambda t: t["minutes_ago"])
    limit = max(1, min(500, int(p.get("limit", 20))))
    return {"total": len(rows), "transactions": [txn(t) for t in rows[:limit]]}


def sales_summary(p):
    out = {k: {"count": 0, "amount": 0} for k in ("sales", "failed", "pending", "refunded", "funding")}
    out.update(profit=0, new_customers=0, top_products=[])
    top: dict = {}
    for t in STORE["transactions"]:
        if not in_range(t["created_at"], p["from"], p["to"]):
            continue
        k = "funding" if t["service"] == "funding" else ("sales" if t["status"] == "success" else t["status"])
        out[k]["count"] += 1
        out[k]["amount"] += t["amount"]
        if k != "sales":
            continue
        out["profit"] += t["profit"] or 0
        row = top.setdefault(t["product"], {"product": t["product"], "count": 0, "amount": 0, "profit": 0})
        row["count"] += 1
        row["amount"] += t["amount"]
        row["profit"] += t["profit"] or 0
    out["top_products"] = sorted(top.values(), key=lambda r: -r["count"])[:5]
    out["new_customers"] = sum(1 for c in STORE["customers"] if in_range(c["joined_at"], p["from"], p["to"]))
    return out


def money(p, sign):
    def work():
        c = customer(p.get("customer_id"))
        if not c:
            raise ApiError("not_found", "No such customer")
        amt = float(p.get("amount") or 0)
        if amt <= 0:
            raise ApiError("bad_amount", "Amount must be more than 0")
        if sign < 0 and amt > c["balance"]:
            raise ApiError("insufficient_balance", "Not enough balance", {"balance": c["balance"]})
        before = c["balance"]
        c["balance"] = round(c["balance"] + sign * amt, 2)
        return {"balance_before": before, "balance_after": c["balance"]}
    return once(p.get("idempotency_key"), work)


def _find_txn(ref):
    t = next((x for x in STORE["transactions"] if x["reference"] == ref), None)
    if not t:
        raise ApiError("not_found", "No such transaction")
    return t


def transaction_refund(p):
    def work():
        t = _find_txn(p.get("reference"))
        if t["status"] == "refunded":
            raise ApiError("already_refunded", "This order was already refunded")
        c = customer(t["customer_id"])
        c["balance"] += t["amount"]
        t["status"], t["profit"] = "refunded", 0
        return {"transaction": txn(t), "balance_after": c["balance"]}
    return once(p.get("idempotency_key"), work)


def transaction_mark_success(p):
    def work():
        t = _find_txn(p.get("reference"))
        t["status"] = "success"
        return {"transaction": txn(t)}
    return once(p.get("idempotency_key"), work)


def plans_list(p):
    words = str(p.get("q", "")).lower().split()
    return {"plans": [x for x in STORE["plans"] if all(w in f'{x["network"]} {x["type"]} {x["name"]}'.lower() for w in words)]}


def plan_update_price(p):
    plan = next((x for x in STORE["plans"] if str(x["id"]) == str(p.get("id"))), None)
    if not plan:
        raise ApiError("not_found", "No such plan")
    lv = str(p.get("level", "")).lower()
    if lv not in plan["prices"]:
        raise ApiError("bad_level", f"Unknown price level: {p.get('level')}")
    old, plan["prices"][lv] = plan["prices"][lv], float(p.get("price"))
    return {"old_price": old, "new_price": plan["prices"][lv]}


def plan_set_active(p):
    ids = {str(i) for i in p.get("ids", [])}
    changed = 0
    for x in STORE["plans"]:
        if str(x["id"]) in ids:
            x["active"], changed = bool(p.get("active")), changed + 1
    return {"changed": changed}


def switch_set(p):
    ids = p.get("ids", [])
    changed = 0
    for s in STORE["switches"]:
        if s["id"] in ids:
            s["on"], changed = bool(p.get("on")), changed + 1
    return {"changed": changed, "ids": ids}


def set_status(p, status):
    def work():
        c = customer(p.get("customer_id"))
        if not c:
            raise ApiError("not_found", "No such customer")
        c["status"] = status
        return {"customer": c}
    return once(p.get("idempotency_key"), work)


def customer_upgrade(p):
    def work():
        c = customer(p.get("customer_id"))
        if not c:
            raise ApiError("not_found", "No such customer")
        lv = next((l for l in STORE["levels"] if l.lower() == str(p.get("level", "")).lower()), None)
        if not lv:
            raise ApiError("bad_level", f"We don’t have a level called {p.get('level')}")
        if lv == "Vendor" and c["balance"] < 1000:
            raise ApiError("not_allowed", "Vendors need at least ₦1,000 in their wallet")
        old, c["level"] = c["level"], lv
        return {"old_level": old, "new_level": lv}
    return once(p.get("idempotency_key"), work)


def blacklist_add(p):
    def work():
        n = local_phone(p.get("number"))
        if len(n) < 10:
            raise ApiError("bad_number", "That isn’t a phone number")
        BLACKLIST[n] = {"number": n, "service": p.get("service"), "reason": p.get("reason", ""), "by": p.get("by", ""), "added_at": iso(datetime.now(LAGOS))}
        return {"number": n}
    return once(p.get("idempotency_key"), work)


def blacklist_remove(p):
    def work():
        n = local_phone(p.get("number"))
        if BLACKLIST.pop(n, None) is None:
            raise ApiError("not_found", "That number isn’t on the blacklist")
        return {"number": n}
    return once(p.get("idempotency_key"), work)


ACTIONS = {
    "ping": ping,
    "customer.find": customer_find,
    "customer.get": customer_get,
    "transaction.get": transaction_get,
    "transactions.list": transactions_list,
    "sales.summary": sales_summary,
    "wallet.credit": lambda p: money(p, +1),
    "wallet.debit": lambda p: money(p, -1),
    "transaction.refund": transaction_refund,
    "transaction.mark_success": transaction_mark_success,
    "plans.list": plans_list,
    "plan.update_price": plan_update_price,
    "plan.set_active": plan_set_active,
    "switches.list": lambda p: {"switches": STORE["switches"]},
    "switch.set": switch_set,
    "providers.balances": lambda p: {"providers": STORE["providers"]},
    "customer.block": lambda p: set_status(p, "blocked"),
    "customer.unblock": lambda p: set_status(p, "active"),
    "customer.upgrade": customer_upgrade,
    "blacklist.add": blacklist_add,
    "blacklist.remove": blacklist_remove,
    "blacklist.list": lambda p: {"total": len(BLACKLIST), "numbers": list(reversed(list(BLACKLIST.values())))},
}


# ── HTTP: check the key and signature, then answer ────────────────────────
def verify(headers, raw: bytes):
    if not hmac.compare_digest(headers.get("Authorization", ""), f"Bearer {KEY}"):
        return "Wrong key"
    if not CHECK_SIGNATURE:
        return None
    ts = headers.get("X-CK-Timestamp", "")
    if not ts.isdigit() or abs(time.time() - int(ts)) > 300:
        return "Old or missing timestamp"
    want = "sha256=" + hmac.new(KEY.encode(), ts.encode() + b"." + raw, hashlib.sha256).hexdigest()
    return None if hmac.compare_digest(want, headers.get("X-CK-Signature", "")) else "Bad signature"


class Handler(BaseHTTPRequestHandler):
    def _send(self, code, body):
        data = json.dumps(body, ensure_ascii=False).encode()
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def do_GET(self):
        self._send(405, {"ok": False, "error": {"code": "method", "message": "Use POST"}})

    def do_POST(self):
        raw = self.rfile.read(min(int(self.headers.get("Content-Length", 0)), 1_000_000))
        bad = verify(self.headers, raw)
        if bad:
            return self._send(401, {"ok": False, "error": {"code": "unauthorized", "message": bad}})
        try:
            body = json.loads(raw or b"{}")
        except ValueError:
            return self._send(400, {"ok": False, "error": {"code": "bad_json", "message": "Body is not JSON"}})
        fn = ACTIONS.get(body.get("action"))
        if not fn:
            return self._send(200, {"ok": False, "error": {"code": "unknown_action", "message": f"Not supported: {body.get('action')}"}})
        try:
            self._send(200, {"ok": True, "data": fn(body)})
        except ApiError as e:
            self._send(200, {"ok": False, "error": {"code": e.code, "message": e.message}, **({"data": e.data} if e.data else {})})

    def log_message(self, fmt, *args):  # quieter
        sys.stderr.write("%s %s\n" % (self.address_string(), fmt % args))


if __name__ == "__main__":
    print(f"CommandKit Business API (demo) on http://{HOST}:{PORT}")
    ThreadingHTTPServer((HOST, PORT), Handler).serve_forever()
