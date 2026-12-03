"""A key-free stand-in for a buyer's wallet, for agent-checkout-e2e.js only.

It signs nothing. It "publishes" the send the agent asked for by handing the block's fields to the stub node
(STUB_NODE_URL, a 127.0.0.1 server inside the test) and returns a hash made from those fields, so the test can
check that the representative, amount and destination the agent chose are the ones the plugin settles on.
STUB_PUBLISH_CONFIRMED=false makes the node report the block unconfirmed until the test confirms it.
"""
import hashlib
import json
import os
import urllib.request


def sign(order):
    node = os.environ["STUB_NODE_URL"]
    assert node.startswith("http://127.0.0.1:"), node
    text = "|".join([order["orderId"], order["payTo"], order["amount_raw"], order["representative"] or ""])
    block_hash = hashlib.sha256(text.encode("utf-8")).hexdigest().upper()
    block = {
        "subtype": "send",
        "confirmed": os.environ.get("STUB_PUBLISH_CONFIRMED", "true"),
        "amount": order["amount_raw"],
        "contents": {"type": "state", "link_as_account": order["payTo"], "representative": order["representative"]},
    }
    body = json.dumps({"action": "test_publish", "hash": block_hash, "block": block, "order": order}).encode()
    req = urllib.request.Request(node, data=body, headers={"content-type": "application/json"}, method="POST")
    with urllib.request.urlopen(req, timeout=10) as r:
        assert r.status == 200
    return block_hash
