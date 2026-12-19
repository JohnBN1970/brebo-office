import { env } from "cloudflare:test";
import { afterEach, describe, expect, it, vi } from "vitest";
import acceptance from "../src/accounting-acceptance-router";
import { hmacSha256Hex, sha256Hex } from "../src/crypto";

const path = "/v1/accounting/provider/snapshot";
const secret = "test-shared-secret-with-sufficient-length";

function acceptanceEnv() {
  return {
    ...env,
    BREBO_SHARED_SECRET: secret,
    MONEYBIRD_ADMINISTRATION_ID: "999",
    MONEYBIRD_ACCESS_TOKEN: "private-token",
    MONEYBIRD_ACCOUNTING_PROVIDER_READ_ENABLED: "enabled",
  };
}

async function signedRequest(query = ""): Promise<Request> {
  const requestId = crypto.randomUUID();
  const timestamp = String(Math.floor(Date.now() / 1000));
  const canonical = ["GET", path, await sha256Hex(""), timestamp, requestId].join("\n");
  const signature = await hmacSha256Hex(secret, canonical);
  return new Request("https://test.example" + path + query, {
    headers: {
      "X-BREBO-Request-Id": requestId,
      "X-BREBO-Timestamp": timestamp,
      "X-BREBO-Signature": "v1=" + signature,
    },
  });
}

describe("isolated accounting acceptance worker boundary", () => {
  afterEach(() => vi.unstubAllGlobals());

  it("rejects other routes and every non-GET snapshot method without provider access", async () => {
    const fetchMock = vi.fn();
    vi.stubGlobal("fetch", fetchMock);
    for (const [method, target] of [
      ["POST", path], ["PUT", path], ["PATCH", path],
      ["DELETE", path], ["HEAD", path], ["OPTIONS", path],
      ["POST", "/v1/document-recognition/documents"],
      ["GET", "/v1/document-recognition/pending"],
      ["POST", "/v1/accounting/sales-invoices"],
      ["GET", "/v1/accounting/business-health"],
      ["POST", "/v1/agent/propose"],
      ["GET", "/health/status"],
      ["GET", path + "/"],
    ] as const) {
      const response = await acceptance.fetch(
        new Request("https://test.example" + target, { method }), acceptanceEnv(),
      );
      expect(response.status).toBe(404);
      expect(response.headers.get("Cache-Control")).toBe("no-store, private");
      expect(await response.json()).toMatchObject({ error: { code: "test_worker_route_not_allowed" } });
    }
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it("rejects missing and invalid HMAC authentication without provider access", async () => {
    const fetchMock = vi.fn();
    vi.stubGlobal("fetch", fetchMock);
    const invalid = await signedRequest();
    invalid.headers.set("X-BREBO-Signature", "v1=" + "0".repeat(64));
    for (const request of [new Request("https://test.example" + path), invalid]) {
      const response = await acceptance.fetch(request, acceptanceEnv());
      expect(response.status).toBe(401);
      expect(response.headers.get("Cache-Control")).toBe("no-store, private");
      expect(await response.json()).toMatchObject({ error: { code: "invalid_signature" } });
    }
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it("rejects query parameters even on a correctly signed request", async () => {
    const fetchMock = vi.fn();
    vi.stubGlobal("fetch", fetchMock);
    const response = await acceptance.fetch(await signedRequest("?document_id=100"), acceptanceEnv());
    expect(response.status).toBe(400);
    expect(response.headers.get("Cache-Control")).toBe("no-store, private");
    expect(await response.json()).toMatchObject({ error: { code: "invalid_request" } });
    expect(fetchMock).not.toHaveBeenCalled();
  });
});
