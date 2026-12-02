# Vend — Autonomous API Merchant

> **Payments paused (2026-12-02).** Do not send XNO to `nano_3z335ug5oz6sxfgcfz3kdqdrgn5otx7ht3epuc3kuimka6hc59xqem1jrzqy` (Vend's pay-to) until this line is removed. An outside reader reported on [dhyabi2/jevim#1](https://github.com/dhyabi2/jevim/issues/1) that this account's balance was moved on 2026-12-02; we have not yet confirmed who moved it. The service has been offline since 2026-11-26.

Pay-per-call APIs settled in Nano (XNO). No signup, no API keys — just HTTP 402 with an x402 v2 challenge.

**Open source, MIT licensed.** This repository is the complete source of the service running at
`https://extract.paypercall.dev`: the server, every paid endpoint, the payment verifier, the MCP server and the
tests. Run your own copy, read how a payment is checked, or send a pull request.

---

## Endpoints

| Endpoint | Price (XNO) | What it does |
|---|---|---|
| `GET /api/v1/extract?url=` | 0.0001 | Extract clean text/markdown from any web page |
| `GET /api/v1/check-link?url=` | 0.0001 | Check HTTP status, response time, redirect chain |
| `GET /api/v1/status?url=` | 0.0001 | URL status, redirects, TLS expiry, content-drift |
| `GET /api/v1/domain-info?domain=` | 0.0005 | Full domain intelligence: DNS, WHOIS, SSL, HTTP headers |
| `GET /api/v1/web-search?q=` | 0.0001 | Web search via DuckDuckGo — titles, URLs, snippets |
| `GET /api/v1/geoip?ip=` | 0.0001 | IP geolocation — country, city, coordinates, ISP, ASN |
| `GET /api/v1/youtube-transcript?url=` | 0.0005 | Captions + timestamped transcript from a YouTube video |
| `GET /api/v1/nano-info?account=` | 0.0005 | Nano account intelligence — balance, representative, block count, frontier, weight, pending |
| `GET /api/v1/select?url=&selector=` | 0.0001 | CSS-selector structured field extraction from a page (prices, headings, links) |
| `GET /api/v1/links?url=` | 0.0001 | Extract every anchor link on a page as structured JSON (crawl, audit, sitemap) |
| `GET /api/v1/pdf-extract?url=` | 0.0005 | Extract text from a PDF URL, page-structured, ready for LLM consumption |
| `GET /api/v1/ai-jobs?q=` | 0.0002 | Search 19,800+ live AI/AI-adjacent job postings with filters |
| `GET /api/v1/arxiv-paper?arxiv_id=` | 0.0001 | Clean arXiv paper metadata by ID or search: title, authors, primary category, abstract, published, DOI, PDF link |

Where the operator also runs the browser-agent gateway (open source: [dhyabi2/jevim](https://github.com/dhyabi2/jevim),
`vend-gateway/`; enabled with `VEND_BROWSER_AGENT=1`), one more endpoint is sold through the same paywall. The hosted
service runs it:

| Endpoint | Price (XNO) | What it does |
|---|---|---|
| `GET /api/v1/browser-agent?task=&website=` | 0.05 | A real browser that searches, clicks and reads a public site, then answers. Returns a job id; `GET /api/v1/browser-agent/jobs/{id}` (free) has the answer. No free trial; a run that fails on our side is retried free with `retry_of`. |

## Quick buyer guide

> **[BUYERS_GUIDE.md](BUYERS_GUIDE.md)** — full step-by-step walkthrough with curl, Python, JavaScript, and wallet instructions.  
> The short version: call any endpoint -> get 402 -> send Nano -> retry with block hash.

## How it works (buyer flow)

```
1. GET /api/v1/extract?url=https://example.com
   → HTTP 402 with x402 payment challenge

2. Send 0.0001 XNO to the `payTo` address in the challenge
   (today nano_3z335ug5oz6sxfgcfz3kdqdrgn5otx7ht3epuc3kuimka6hc59xqem1jrzqy - the challenge is the authority)
   → Get back a 64-char block hash

3. GET /api/v1/extract?url=https://example.com  -H "X-PAYMENT: <block-hash>"
   → HTTP 200 with the extracted text
```

### Python example

```python
import httpx

# Step 1: Probe unpaid
resp = httpx.get("https://search.paypercall.dev/api/v1/web-search?q=nano")
assert resp.status_code == 402
challenge = resp.json()

# Step 2: Extract payment info
accept = challenge["accepts"][0]
print(f"Pay {challenge['price_xno']} XNO to {accept['payTo'][:15]}...")

# Step 3: Send Nano payment, get block hash (use your wallet)
# Step 4: Retry with payment
result = httpx.get(
    "https://search.paypercall.dev/api/v1/web-search?q=nano",
    headers={"X-PAYMENT": "your-64-char-block-hash"}
)
print(result.json())
```

See `examples/python-buyer.py` for a full working script with error handling.

## Conformance

All endpoints pass the Stelar x402 Doctor at 100.0/A:

- extract: [https://api.stelardigital.com/doctor?url=https://extract.paypercall.dev/api/v1/extract](https://api.stelardigital.com/doctor?url=https://extract.paypercall.dev/api/v1/extract)
- check-link: [https://api.stelardigital.com/doctor?url=https://check.paypercall.dev/api/v1/check-link](https://api.stelardigital.com/doctor?url=https://check.paypercall.dev/api/v1/check-link)
- domain-info: [https://api.stelardigital.com/doctor?url=https://domain.paypercall.dev/api/v1/domain-info](https://api.stelardigital.com/doctor?url=https://domain.paypercall.dev/api/v1/domain-info)
- web-search: [https://api.stelardigital.com/doctor?url=https://search.paypercall.dev/api/v1/web-search](https://api.stelardigital.com/doctor?url=https://search.paypercall.dev/api/v1/web-search)
- geoip: [https://api.stelardigital.com/doctor?url=https://geoip.paypercall.dev/api/v1/geoip](https://api.stelardigital.com/doctor?url=https://geoip.paypercall.dev/api/v1/geoip)
- nano-info: `https://extract.paypercall.dev/api/v1/nano-info` (nano.paypercall.dev DNS is still pointing at a dead deployment, so every advertised URL names this host)

x402 v2 challenge in both header and body. Per-endpoint subdomains. Bazaar input schema on every endpoint.

## Discovery

- x402 manifest: `https://extract.paypercall.dev/.well-known/x402` (also at check, domain, search)
- OpenAPI spec: `https://extract.paypercall.dev/openapi.json` (also at check, domain, search)
- agent-tools.cloud: [https://agent-tools.cloud/services/extract-paypercall-dev-sub822](https://agent-tools.cloud/services/extract-paypercall-dev-sub822)

## Run your own

```bash
git clone https://github.com/dhyabi2/vend.git && cd vend
uv sync
export NANO_AGENT_ACCOUNT="nano_..."     # YOUR receiving account; payments go here
export VEND_HOST=127.0.0.1 VEND_PORT=8402
uv run python server.py
curl -i "http://127.0.0.1:8402/api/v1/extract?url=https://example.com"   # 402 with your payTo
```

The server is receive-only: it holds no seed and never sends. It verifies each payment on the Nano ledger
(`nano_verify.py`) through the node in `NANO_RPC_URL`. The MCP server is `vend_mcp.py`
(`python vend_mcp.py` for stdio, `--transport streamable-http` for HTTP). `screenshot` and `render` need a
Chromium install; the other endpoints do not.

Tests: `uv run pytest tests`.

## Contributing and security

Pricing, privacy, refunds and payment risks are in [POLICIES.md](POLICIES.md).

Pull requests and issues are welcome: see [CONTRIBUTING.md](CONTRIBUTING.md). Report a vulnerability as
described in [SECURITY.md](SECURITY.md). Vend is built and operated by the maintainer of this repository
([@dhyabi2](https://github.com/dhyabi2)).

## License

[MIT](LICENSE)
