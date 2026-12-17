import { env } from "cloudflare:test";
import { afterEach, describe, expect, it, vi } from "vitest";
import router from "../src/router";
import { hmacSha256Hex, sha256Hex } from "../src/crypto";

const path = "/v1/accounting/sales-invoices";
const secret = "test-shared-secret-with-sufficient-length";
const financeEnv = { ...env, AI: { toMarkdown: vi.fn() }, BREBO_SHARED_SECRET: secret,
  MONEYBIRD_ADMINISTRATION_ID: "999", MONEYBIRD_ACCESS_TOKEN: "private-token" };

async function signed(body: string) {
  const requestId = crypto.randomUUID();
  const timestamp = String(Math.floor(Date.now() / 1000));
  const signature = await hmacSha256Hex(secret, ["POST", path, await sha256Hex(body), timestamp, requestId].join("\n"));
  return new Request("https://example.test" + path, { method: "POST", body, headers: {
    "Content-Type": "application/json", "X-BREBO-Request-Id": requestId,
    "X-BREBO-Timestamp": timestamp, "X-BREBO-Signature": "v1=" + signature,
  } });
}

describe("native Office verified dispatch through the existing Worker", () => {
  afterEach(() => vi.unstubAllGlobals());
  it("replays only an identical completed command and blocks changed payloads", async () => {
    const sales_invoice = { contact_id: "42", reference: "BREBO-FIXTURE", currency: "EUR", invoice_date: "2026-12-17",
      due_date: "2027-01-16", prices_are_incl_tax: false };
    const command = { idempotency_key: "office-sales-invoice-" + crypto.randomUUID(), sales_invoice,
      expected: { net_cents: "10000", gross_cents: "12100" } };
    const draft = { id: "999999999999999999", ...sales_invoice, state: "draft", invoice_id: null,
      total_price_excl_tax: "100.0", total_price_incl_tax: "121.00" };
    const issued = { ...draft, invoice_id: "FIXTURE-001", state: "open", sent_at: "2026-12-17" };
    const mock = vi.fn().mockResolvedValueOnce(Response.json(draft)).mockResolvedValueOnce(Response.json(issued));
    vi.stubGlobal("fetch", mock);
    const body = JSON.stringify(command);
    const first = await router.fetch(await signed(body), financeEnv);
    expect(first.status).toBe(200);
    expect(await first.json()).toMatchObject({ sales_invoice: { contact_id: "42", id: draft.id } });
    const retry = await router.fetch(await signed(body), financeEnv);
    expect(retry.status).toBe(200);
    expect(retry.headers.get("X-BREBO-Idempotent-Replay")).toBe("true");
    const changed = await router.fetch(await signed(JSON.stringify({ ...command, expected: { ...command.expected, gross_cents: "12200" } })), financeEnv);
    expect(changed.status).toBe(409);
    expect(mock).toHaveBeenCalledTimes(2);
  });
});
