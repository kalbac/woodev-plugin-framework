"""Run the XML exposure probes against a disposable, loopback-only WordPress."""

import argparse
import http.client
import json
from pathlib import Path
import socket
import struct
import subprocess
import time
from urllib.parse import urlsplit


def request(base, path, method="GET", headers=None):
    connection = http.client.HTTPConnection(base.hostname, base.port, timeout=10)
    try:
        connection.request(method, path, headers=headers or {})
        response = connection.getresponse()
        try:
            body = response.read()
        except http.client.IncompleteRead as error:
            body = error.partial
        return response.status, body
    finally:
        connection.close()


def probe(publish, base, mode="", method="GET", headers=None, status=200, measured=False):
    listing = json.loads(subprocess.check_output([publish, "publish", "2000"]))
    path = "/?" + urlsplit(listing["url"]).query
    if status == 404:
        path = path[:-64] + "0" * 64
    actual, body = request(base, path + mode, method, headers)
    assert actual == status, (mode, method, actual, status)
    if mode == "&probe=length":
        assert body == b"<", body
    elif mode == "&probe=short":
        assert body == b"<short", body
    elif mode == "&probe=prior":
        assert body.startswith(b"prior bytes"), body[:30]
    elif method == "HEAD":
        assert body == b"", body[:30]
    elif status != 404:
        assert body == b"<catalogue><item>" + b"x" * 2000 + b"</item></catalogue>", body[:30]
    receipt = json.loads(request(base, "/?stamp=" + str(listing["id"]))[1])
    if measured:
        assert isinstance(receipt, int) and receipt > 0, (mode, receipt)
        if not mode:
            time.sleep(1.05)
            assert request(base, path) == (200, body)
            assert json.loads(request(base, "/?stamp=" + str(listing["id"]))[1]) == receipt
    else:
        assert receipt is None, (mode, method, receipt)
    print("PASS", method, mode or "default", actual, "recorded" if measured else "unconfirmed")


def abort(publish, base, status_file):
    status_file.unlink(missing_ok=True)
    listing = json.loads(subprocess.check_output([publish, "publish", "4000000"]))
    path = "/?" + urlsplit(listing["url"]).query + "&probe=abort"
    with socket.create_connection((base.hostname, base.port), timeout=5) as connection:
        connection.sendall(f"GET {path} HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n".encode())
        time.sleep(0.1)
        connection.setsockopt(socket.SOL_SOCKET, socket.SO_LINGER, struct.pack("ii", 1, 0))

    assert json.loads(request(base, "/?stamp=" + str(listing["id"]))[1]) is None
    status = int(status_file.read_text())
    assert status & 1, status
    print("PASS TCP reset reported CONNECTION_ABORTED and left exposure unconfirmed")


def opt_out(publish, base):
    listing = json.loads(subprocess.check_output([publish, "publish", "2000"]))
    path = "/?" + urlsplit(listing["url"]).query
    old_body = request(base, path)[1]
    assert isinstance(json.loads(request(base, "/?stamp=" + str(listing["id"]))[1]), int)
    for action in ("fail-opt-out", "opt-out"):
        subprocess.check_output([publish, action, str(listing["id"]), "2100"])
        status, body = request(base, path)
        assert status == 200 and body == (
            old_body if action == "fail-opt-out"
            else b"<catalogue><item>" + b"x" * 2100 + b"</item></catalogue>"
        )
        assert json.loads(request(base, "/?stamp=" + str(listing["id"]))[1]) is None
        print("PASS", action, "published the expected XML with current exposure unconfirmed")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("publish", help="Fixture launcher accepting publish BYTES")
    parser.add_argument("default", type=urlsplit, help="Local server with output_buffering=4096")
    parser.add_argument("unlimited", type=urlsplit, help="Local server with output_buffering=On")
    parser.add_argument("abort_status", type=Path, help="abort-status in the fixture directory")
    args = parser.parse_args()
    for server in (args.default, args.unlimited):
        if server.scheme != "http" or server.hostname not in ("localhost", "127.0.0.1", "::1"):
            parser.error("Probe servers must be loopback HTTP URLs")
    base = args.default
    probe(args.publish, base, measured=True)
    probe(args.publish, args.unlimited, measured=True)
    probe(args.publish, base, "&probe=plain", measured=True)
    probe(args.publish, base, "&probe=unbuffered", measured=True)
    for mode in ("opaque", "nested", "prior", "length", "short"):
        probe(args.publish, base, "&probe=" + mode)
    probe(args.publish, base, status=404)
    probe(args.publish, base, "&probe=non200", status=206)
    probe(args.publish, base, method="HEAD")
    probe(args.publish, base, "&_method=GET", method="HEAD")
    probe(args.publish, base, method="POST", headers={"X-HTTP-Method-Override": "GET"})
    abort(args.publish, base, args.abort_status)
    opt_out(args.publish, base)


if __name__ == "__main__":
    main()
