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
from pathlib import Path

root = Path(sys.argv[1])
assert os.environ.get("PROXY_DISPOSABLE_INTEGRATION") == "1"
client_key, ipc_key = secrets.token_hex(32), secrets.token_hex(32)
(root / "clients.key").write_text(client_key)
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


def client(name, key=client_key):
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
                                 secret=key)).encode())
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


def envelope(name):
    return json.dumps(dict(protocol_version="1", type="event", id="evt",
                           instance_id=name, priority="normal",
                           telegram=dict(bot_id="1", chat_id="-2", message_id="3"),
                           payload="opaque\n\u2603")).encode()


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
            data = envelope(name)
            push(data)
            assert receive(stream) == data
            send(stream, data)
            assert take() == data
        push(envelope("offline"))
        assert take() == b"unavailable offline evt"
        if not tcp:
            assert json.loads(receive(client("Alpha", "0"*64)))["error"] == "unauthenticated"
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
            push(envelope("Alpha"))
            assert receive(replacement) == envelope("Alpha")
            send(replacement, envelope("alpha"))
            receive(replacement, 8)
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
            push(envelope("alpha"))
            assert take() == b"unavailable alpha evt"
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
