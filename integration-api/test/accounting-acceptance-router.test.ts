import { describe, expect, it, vi } from "vitest";
import acceptance from "../src/accounting-acceptance-router";

describe("isolated accounting acceptance worker boundary", () => {
  it("rejects every route except the authenticated read-only snapshot", async () => {
    const env = {} as Env;
    for (const [method, path] of [
      ["POST", "/v1/document-recognition/documents"],
      ["GET", "/v1/document-recognition/pending"],
      ["POST", "/v1/accounting/sales-invoices"],
      ["GET", "/v1/accounting/business-health"],
      ["GET", "/health/status"],
    ] as const) {
      const response = await acceptance.fetch(new Request("https://test.example" + path, { method }), env);
      expect(response.status).toBe(404);
      expect(response.headers.get("Cache-Control")).toBe("no-store, private");
      expect(await response.json()).toMatchObject({ error: { code: "test_worker_route_not_allowed" } });
    }
  });

  it("routes the allowed snapshot through the existing authenticated read-only handler", async () => {
    const env = {
      BREBO_SHARED_SECRET: "test-shared-secret-with-sufficient-length",
      MONEYBIRD_ADMINISTRATION_ID: "999",
      MONEYBIRD_ACCESS_TOKEN: "private-token",
      MONEYBIRD_ACCOUNTING_PROVIDER_READ_ENABLED: "disabled",
    } as Env;
    const response = await acceptance.fetch(
      new Request("https://test.example/v1/accounting/provider/snapshot"),
      env,
    );
    expect(response.status).toBe(401);
  });
});
