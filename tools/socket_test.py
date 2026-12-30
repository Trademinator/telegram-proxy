"""Local RFC6455 fixture. Manual frames allow deliberately withholding Pong."""
import json
import os
import secrets
import socket
import ssl
import struct
import subprocess
import sys
import time
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

root = Path(sys.argv[1])
assert os.environ.get("PROXY_DISPOSABLE_INTEGRATION") == "1"
keys_by_id = {name: secrets.token_hex(32) for name in ("Alpha", "alpha", "fragments", "future", "managed")}
ipc_key = secrets.token_hex(32)
(root / "bridge.key").write_text(ipc_key)
context = ssl.create_default_context(cafile=str(root / "server.pem"))
socket.setdefaulttimeout(9)


def read(stream, size):
    data = stream.read(size)
    assert len(data) == size, "unexpected disconnect"
    return data


def send(stream, data, opcode=1):
    mask = os.urandom(4)
    size = len(data)
    length = bytes([128 + size]) if size < 126 else struct.pack("!BH", 254, size)
    stream.write(bytes([128 + opcode]) + length + mask +
                 bytes(b ^ mask[i % 4] for i, b in enumerate(data)))


def receive(stream, opcode=1):
    code, size = read(stream, 2)
    assert code == 128 + opcode, (code, opcode)
    if size == 126:
        size = int.from_bytes(read(stream, 2), "big")
    return read(stream, size)


def exchange(name, op, **fields):
    body = json.dumps(dict(protocol_version="1", kind="request", operation=op,
                           instance_id=name, id="test", **fields))
    auth = "" if op in ("register", "authenticate") else "Bearer " + keys_by_id[name]
    result = subprocess.check_output([os.environ["PHP_BIN"], "tools/test_control.php"],
                                     input=json.dumps([body, auth]).encode())
    return json.loads(result).get("error", "success")


def control(name, op, **fields):
    assert exchange(name, op, **fields) == "success"


def race(operation, field, failure):
    candidates = [secrets.token_hex(32) for _ in range(2)]
    with ThreadPoolExecutor(max_workers=2) as pool:
        outcomes = list(pool.map(lambda value: exchange("race", operation, **{field: value}), candidates))
    assert sorted(outcomes) == sorted(["success", failure]), outcomes
    keys_by_id["race"] = candidates[outcomes.index("success")]
    control("race", "authenticate", secret=keys_by_id["race"])
    assert exchange("race", "authenticate", secret=candidates[outcomes.index(failure)]) == "unauthenticated"


def client(name, key=None):
    sock = context.wrap_socket(socket.create_connection(("127.0.0.1", port)),
                               server_hostname="localhost")
    stream = sock.makefile("rwb", buffering=0)
    sock.close()
    stream.write(b"GET /ws/ HTTP/1.1\r\nHost: localhost\r\nUpgrade: websocket\r\n"
                 b"Connection: Upgrade\r\nSec-WebSocket-Version: 13\r\n"
                 b"Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n\r\n")
    assert b"101" in stream.readline()
    while read_line := stream.readline():
        if read_line == b"\r\n":
            break
    send(stream, json.dumps(dict(protocol_version="1", operation="authenticate",
                                 kind="request", id="auth", instance_id=name,
                                 secret=key or keys_by_id[name])).encode())
    return stream


def negotiate(stream):
    reply = json.loads(receive(stream))
    assert reply["kind"] == "success" and reply["reply_to"] == "auth"
    send(stream, b'{"protocol_versions":["1"]}')
    assert json.loads(receive(stream)) == {"protocol_version": "1"}
    return stream


def push(data):
    link.sendall(struct.pack("!I", len(data)) + data)


def take():
    return read(reader, int.from_bytes(read(reader, 4), "big"))


def request(name, update, age=0):
    now = int(time.time())
    return json.dumps(dict(protocol_version="1", kind="request", id="req-" + update,
                           instance_id=name, priority="normal", telegram_date=now-age,
                           received_at=now, deadline_at=now+30,
                           telegram=dict(bot_id="1", user_id="2", chat_id="-2",
                                         message_id="3", update_id=update),
                           payload="opaque\n\u2603")).encode()


def response(data):
    record = json.loads(data)
    for field in ("telegram_date", "received_at", "deadline_at"):
        del record[field]
    record.update(kind="response", reply_to=record["id"], id="response")
    return json.dumps(record).encode()


for name, secret in keys_by_id.items():
    control(name, "register", secret=secret)

race("register", "secret", "registration_conflict")
race("rotate_credentials", "new_secret", "unauthenticated")
print("Concurrent registration and rotation: PASS")

for tcp in (False, True):
    cmd = [os.environ.get("PHP_BIN", "php"), "artisan", "proxy:socket", str(root)]
    proc = subprocess.Popen(cmd + (["--tcp"] if tcp else []), stdout=subprocess.PIPE)
    try:
        address, ipc = proc.stdout.readline().decode().split()
        port = int(address.split(":")[-1])
        if tcp:
            link = socket.create_connection(("127.0.0.1", int(ipc.split(":")[-1])))
        else:
            link = socket.socket(socket.AF_UNIX)
            link.connect(str(root / "bridge.sock"))
        reader = link.makefile("rb")
        push(ipc_key.encode())
        assert take() == b"ready"
        a = negotiate(client("Alpha"))
        b = negotiate(client("alpha"))
        for name, stream in [("Alpha", a), ("alpha", b)]:
            data = request(name, "2" if tcp else "1")
            push(data)
            assert receive(stream) == data
            reply = response(data)
            send(stream, reply)
            assert take() == reply
        push(request("offline", "3"))
        assert take() == b"unavailable offline req-3"
        if not tcp:
            assert json.loads(receive(client("Alpha", "0"*64)))["error"] == "unauthenticated"
            assert json.loads(receive(client("Alpha", keys_by_id["alpha"])))["error"] == "unauthenticated"
            managed = negotiate(client("managed"))
            pending = client("managed")
            receive(managed, 9)
            fresh = secrets.token_hex(32)
            control("managed", "rotate_credentials", new_secret=fresh)
            push(request("managed", "4"))
            assert take() == b"unavailable managed req-4"
            receive(managed, 8)
            assert json.loads(receive(pending))["error"] == "unauthenticated"
            assert json.loads(receive(client("managed")))["error"] == "unauthenticated"
            keys_by_id["managed"] = fresh
            managed = negotiate(client("managed"))
            control("managed", "revoke_instance")
            send(managed, response(request("managed", "5")))
            receive(managed, 8)
            assert json.loads(receive(client("managed")))["error"] == "unauthenticated"
            other = client("Alpha")
            send(a, receive(a, 9), 10)
            assert json.loads(receive(other))["error"] == "connection_conflict"
            send(a, b"test", 9)
            assert receive(a, 10) == b"test"
            start = time.monotonic()
            replacement = client("Alpha")
            receive(a, 9)
            negotiate(replacement)
            assert time.monotonic() - start >= 4.95
            receive(a, 8)
            # A new connection cannot replay the same Telegram update or forward stale input.
            push(request("Alpha", "1"))
            assert take() == b"rejected Alpha req-1"
            push(request("Alpha", "6", age=120))
            assert take() == b"rejected Alpha req-6"
            fresh_data = request("Alpha", "7")
            push(fresh_data)
            assert receive(replacement) == fresh_data
            send(replacement, response(request("alpha", "7")))
            receive(replacement, 8)
            wrong_side = negotiate(client("Alpha"))
            send(wrong_side, request("Alpha", "8"))
            receive(wrong_side, 8)
            unmatched = negotiate(client("Alpha"))
            send(unmatched, response(fresh_data))
            receive(unmatched, 8)
            print("Freshness, replay, instance binding, direction and disconnect isolation: PASS")
            fragments = negotiate(client("fragments"))
            fragments.write(b"\x01\x80abcd" + b"\x00\x80abcd" * 128)
            receive(fragments, 8)
            unsupported = client("future")
            receive(unsupported)
            send(unsupported, b'{"protocol_versions":["99"]}')
            receive(unsupported, 8)
            redis = ["redis-cli", "-s", str(root / "redis.sock"), "-n", "2"]
            keys = subprocess.check_output(redis + ["--scan", "--pattern", "*proxy:leases:*"]).splitlines()
            assert len(keys) == 1
            subprocess.check_call(redis + ["del", keys[0]])
            push(request("alpha", "9"))
            assert take() == b"unavailable alpha req-9"
            receive(b, 8)
            b = negotiate(client("alpha"))
            send(b, b"", 8)
            receive(b, 8)
        else:
            receive(a, 9)
            receive(a, 8)
    finally:
        proc.terminate()
        assert proc.wait(timeout=5) == 0
        assert not (root / "bridge.sock").exists()
    link.close()
    reader.close()
    if not tcp:
        for setting in ("heartbeat_seconds", "missed_heartbeats"):
            subprocess.run([cmd[0], "artisan", "proxy:settings", setting, "1"], check=True)
print("WSS simulation, duplicate ownership, heartbeat and Unix/TCP IPC: PASS")
