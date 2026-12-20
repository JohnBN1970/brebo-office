import { env } from "cloudflare:test";
import { describe, expect, it } from "vitest";

describe("Sales invoice dispatch security guard", () => {
  it("accepts a command once and exposes provider_pending on concurrent/repeated begin", async () => {
    const guard = env.SALES_INVOICE_DISPATCH_GUARD.getByName(`security-${crypto.randomUUID()}`);
    const hash = `command-${crypto.randomUUID()}`;
    const now = 1_000;

    const first = await guard.begin(hash, now + 3_600, now);
    expect(first.accepted).toBe(true);
    expect(first.record).toMatchObject({ state: "provider_pending", response_json: null });

    const second = await guard.begin(hash, now + 3_600, now + 1);
    expect(second.accepted).toBe(false);
    expect(second.record.state).toBe("provider_pending");
  });

  it("replays a completed response without creating a new provider attempt", async () => {
    const guard = env.SALES_INVOICE_DISPATCH_GUARD.getByName(`security-${crypto.randomUUID()}`);
    const hash = `command-${crypto.randomUUID()}`;
    const now = 2_000;
    const response = JSON.stringify({ status: "ok", sales_invoice: { id: "mb-123" } });

    expect((await guard.begin(hash, now + 3_600, now)).accepted).toBe(true);
    await guard.complete(hash, response, now + 1);

    const repeated = await guard.begin(hash, now + 3_600, now + 2);
    expect(repeated.accepted).toBe(false);
    expect(repeated.record.state).toBe("completed");
    expect(repeated.record.response_json).toBe(response);
  });

  it("locks uncertain provider outcomes for reconciliation instead of retry", async () => {
    const guard = env.SALES_INVOICE_DISPATCH_GUARD.getByName(`security-${crypto.randomUUID()}`);
    const hash = `command-${crypto.randomUUID()}`;
    const now = 3_000;

    expect((await guard.begin(hash, now + 3_600, now)).accepted).toBe(true);
    await guard.requireReconciliation(hash, now + 1);

    const repeated = await guard.begin(hash, now + 3_600, now + 2);
    expect(repeated.accepted).toBe(false);
    expect(repeated.record.state).toBe("reconciliation_required");
    expect(repeated.record.response_json).toBeNull();
  });

  it("never downgrades a completed command to reconciliation_required", async () => {
    const guard = env.SALES_INVOICE_DISPATCH_GUARD.getByName(`security-${crypto.randomUUID()}`);
    const hash = `command-${crypto.randomUUID()}`;
    const now = 4_000;
    const response = JSON.stringify({ status: "ok", sales_invoice: { id: "mb-456" } });

    await guard.begin(hash, now + 3_600, now);
    await guard.complete(hash, response, now + 1);
    await guard.requireReconciliation(hash, now + 2);

    const repeated = await guard.begin(hash, now + 3_600, now + 3);
    expect(repeated.record.state).toBe("completed");
    expect(repeated.record.response_json).toBe(response);
  });
  it("retains document receipts when an unrelated ordinary command cleans expired records", async () => {
    const guard = env.SALES_INVOICE_DISPATCH_GUARD.getByName("retained-" + crypto.randomUUID());
    const now = 5_000;
    const later = now + 31 * 86400;
    const receipt = JSON.stringify({ document: { provider_document_id: "987654321" } });
    expect((await guard.beginRetained("document", now)).accepted).toBe(true);
    await guard.complete("document", receipt, now + 1);

    await guard.begin("ordinary", later + 60, later);
    const replay = await guard.beginRetained("document", later + 1);
    expect(replay.accepted).toBe(false);
    expect(replay.record).toMatchObject({ state: "completed", response_json: receipt });
  });

  it.each(["provider_pending", "reconciliation_required"] as const)("retains document state %s beyond ordinary expiry", async state => {
    const guard = env.SALES_INVOICE_DISPATCH_GUARD.getByName("retained-" + crypto.randomUUID());
    const now = 6_000;
    const later = now + 31 * 86400;
    await guard.beginRetained("document", now);
    if (state === "reconciliation_required") await guard.requireReconciliation("document", now + 1);

    await guard.begin("ordinary", later + 60, later);
    const retry = await guard.beginRetained("document", later + 1);
    expect(retry.accepted).toBe(false);
    expect(retry.record).toMatchObject({ state, response_json: null });
  });

  it("promotes a still-present expired legacy receipt before cleanup without changing its response", async () => {
    const guard = env.SALES_INVOICE_DISPATCH_GUARD.getByName("retained-" + crypto.randomUUID());
    const now = 7_000;
    const receipt = JSON.stringify({ document: { provider_document_id: "123" } });
    await guard.begin("document", now + 60, now);
    await guard.complete("document", receipt, now + 1);

    const promoted = await guard.beginRetained("document", now + 31 * 86400);
    expect(promoted.accepted).toBe(false);
    expect(promoted.record).toMatchObject({ state: "completed", response_json: receipt });
  });

  it("still expires ordinary dispatch commands while retained records remain", async () => {
    const guard = env.SALES_INVOICE_DISPATCH_GUARD.getByName("retained-" + crypto.randomUUID());
    const now = 8_000;
    await guard.beginRetained("document", now);
    await guard.begin("ordinary", now + 60, now);
    await guard.complete("ordinary", "old receipt", now + 1);

    const renewed = await guard.begin("ordinary", now + 120, now + 61);
    expect(renewed.accepted).toBe(true);
    expect(renewed.record).toMatchObject({ state: "provider_pending", response_json: null });
    expect((await guard.beginRetained("document", now + 62)).accepted).toBe(false);
  });

});
