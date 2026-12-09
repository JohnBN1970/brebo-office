import { env } from "cloudflare:test";
import { describe, expect, it } from "vitest";
import worker from "../src/index";
import { hmacSha256Hex, sha256Hex } from "../src/crypto";

const path = "/v1/agent/propose";
const enabled = { ...env, OFFICE_AGENT_PROPOSALS_ENABLED: "enabled", OFFICE_AGENT_CALCULATION_ENABLED: "enabled" };
const payload = () => ({ actorId: "7", calculationDraftId: "1", task: "Fictieve broncontrole", knowledge: [] });
async function request(data: unknown, id = crypto.randomUUID(), time = Math.floor(Date.now() / 1000)): Promise<Request> {
  const body = JSON.stringify(data);
  const signature = await hmacSha256Hex("test-shared-secret-with-sufficient-length", ["POST", path, await sha256Hex(body), String(time), id].join("\n"));
  return new Request("https://example.test" + path, { method: "POST", body, headers: { "Content-Type": "application/json", "X-BREBO-Request-Id": id, "X-BREBO-Timestamp": String(time), "X-BREBO-Signature": "v1=" + signature } });
}
describe("signed existing agent endpoint", () => {
  it("requires both explicit flags and the existing Office HMAC", async () => {
    const calculationDisabled = { ...enabled, OFFICE_AGENT_CALCULATION_ENABLED: "" };
    expect((await worker.fetch(await request(payload()), env)).status).toBe(404);
    expect((await worker.fetch(await request(payload()), calculationDisabled)).status).toBe(404);
    expect((await worker.fetch(new Request("https://example.test" + path, { method: "POST", body: JSON.stringify(payload()), headers: { "Content-Type": "application/json" } }), enabled)).status).toBe(401);
    expect((await worker.fetch(await request(payload(), crypto.randomUUID(), 1), enabled)).status).toBe(401);
  });
  it("returns structured proposals without executing tools, and rejects replay", async () => {
    const id = crypto.randomUUID();
    const first = await worker.fetch(await request(payload(), id), enabled);
    expect(first.status).toBe(200);
    expect(await first.json()).toMatchObject({ status: "ok", request_id: id, proposal: { humanReviewRequired: true, suggestedTools: [], calculationProposals: [{ line_id: "frame", proposed_value: "17.0000" }] } });
    expect((await worker.fetch(await request(payload(), id), enabled)).status).toBe(409);
  });
  it("requires an explicit separately authorized project identity when draft knowledge is included", async () => {
    const knowledge = [{ id: "a".repeat(32), revision: 2, title: "Fictieve norm", content: "Twee uren per stuk", source: "Fictieve bron", status: "approved", approvedBy: "8", approvedAt: "2026-01-02T00:00:00Z" }];
    expect((await worker.fetch(await request({ ...payload(), knowledge }), enabled)).status).toBe(400);
    expect((await worker.fetch(await request({ ...payload(), knowledge, knowledgeProjectId: "31" }), enabled)).status).toBe(200);
    expect((await worker.fetch(await request({ ...payload(), projectId: "31" }), enabled)).status).toBe(400);
    expect((await worker.fetch(await request({ ...payload(), knowledge: [{ ...knowledge[0], status: "withdrawn" }], knowledgeProjectId: "31" }), enabled)).status).toBe(400);
  });
  it("rejects invalid provider output and preserves existing rate/budget guards", async () => {
    const bad = await worker.fetch(await request({ ...payload(), task: "Providerfout fictief" }), enabled);
    expect(bad.status).toBe(502);
    const guard = env.USAGE_GUARD.getByName("agent-rate-" + crypto.randomUUID());
    const limited = { ...enabled, MAX_ANALYSES_PER_WINDOW: "1", USAGE_GUARD: { getByName: () => guard } } as unknown as Env;
    expect((await worker.fetch(await request(payload()), limited)).status).toBe(200);
    expect((await worker.fetch(await request(payload()), limited)).status).toBe(429);
    const budget = env.USAGE_GUARD.getByName("agent-budget-" + crypto.randomUUID());
    const exhausted = { ...enabled, MONTHLY_TOKEN_BUDGET: "1", USAGE_GUARD: { getByName: () => budget } } as unknown as Env;
    expect((await worker.fetch(await request(payload()), exhausted)).status).toBe(429);
  });
});
