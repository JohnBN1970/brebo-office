import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { hmacSha256Hex, sha256Hex } from "../src/crypto";
import { marketingProposals, type MarketingProposalEnv } from "../src/marketing-proposals";
import { createAgentProvider, ProviderTimeoutError } from "../src/openai";
import { agentProposalSchema } from "../src/agent-calculation-proposals";

const provider = vi.hoisted(() => ({ propose: vi.fn() }));
vi.mock("../src/openai", async (original) => ({
  ...await original<typeof import("../src/openai")>(),
  createAgentProvider: vi.fn(() => provider),
}));

const secret = "fictitious-marketing-shared-secret-only";
const path = "/v1/marketing/propose";
const requestId = "11111111-2222-4333-8444-555555555555";

function fixture(overrides: Record<string, unknown> = {}) {
  const useOnce = vi.fn(async () => true);
  const reserve = vi.fn(async () => "accepted");
  const replayNamespace = vi.fn(() => ({ useOnce }));
  const usageNamespace = vi.fn(() => ({ reserve }));
  const env = {
    MARKETING_AI_PROPOSALS_ENABLED: "enabled", BREBO_SHARED_SECRET: secret,
    OPENAI_API_KEY: "fictitious-provider-key", OPENAI_MODEL: "fixture-only",
    MAX_BODY_BYTES: "32768", MAX_CLOCK_SKEW_SECONDS: "300", REPLAY_TTL_SECONDS: "600",
    RATE_WINDOW_SECONDS: "60", MAX_ANALYSES_PER_WINDOW: "30", MONTHLY_TOKEN_BUDGET: "2000000",
    OPENAI_MAX_OUTPUT_TOKENS: "2000", OPENAI_TIMEOUT_MS: "30000",
    REPLAY_GUARD: { getByName: replayNamespace }, USAGE_GUARD: { getByName: usageNamespace },
    ...overrides,
  } as unknown as MarketingProposalEnv;
  return { env, useOnce, reserve, replayNamespace, usageNamespace };
}

function payload(overrides: Record<string, unknown> = {}) {
  return { contract: "marketing-proposal-v1", actorId: "17", task: "Maak uitsluitend een fictief Marketingconcept.",
    draftHash: "a".repeat(64), contentType: "website", ...overrides };
}

async function signed(input: unknown, options: { id?: string; timestamp?: number; path?: string; body?: string } = {}): Promise<Request> {
  const body = options.body ?? JSON.stringify(input);
  const route = options.path ?? path;
  const id = options.id ?? requestId;
  const timestamp = String(options.timestamp ?? Math.floor(Date.now() / 1000));
  const signature = await hmacSha256Hex(secret, ["POST", route, await sha256Hex(body), timestamp, id].join("\n"));
  return new Request("https://example.test" + route, { method: "POST", body, headers: {
    "Content-Type": "application/json", "X-BREBO-Request-Id": id, "X-BREBO-Timestamp": timestamp,
    "X-BREBO-Signature": "v1=" + signature,
  } });
}

beforeEach(() => {
  vi.clearAllMocks();
  provider.propose.mockReset();
  provider.propose.mockResolvedValue({ text: "Fictief voorstel voor menselijke beoordeling.", suggestedTools: [],
    calculationProposals: [], recipeProposals: [] });
  vi.spyOn(globalThis, "fetch").mockRejectedValue(new Error("No network allowed in Marketing unit fixtures"));
});
afterEach(() => { vi.restoreAllMocks(); });

describe("Marketing proposal boundary", () => {
  it("returns a request/hash-bound, tool-free proposal using the shared guards", async () => {
    const f = fixture();
    const input = payload({ task: "Fictieve tekst met € en café." });
    const response = await marketingProposals(await signed(input), f.env);
    expect(response.status).toBe(200);
    expect(response.headers.get("Cache-Control")).toBe("no-store");
    expect(await response.json()).toEqual({
      status: "ok", request_id: requestId, contract: "marketing-proposal-v1", draft_hash: input.draftHash,
      stored: false, sent: false, published: false,
      proposal: { text: "Fictief voorstel voor menselijke beoordeling.", suggestedTools: [], humanReviewRequired: true },
    });
    expect(provider.propose).toHaveBeenCalledExactlyOnceWith({ task: input.task, tools: [] });
    expect(createAgentProvider).toHaveBeenCalledExactlyOnceWith(f.env);
    const hash = await sha256Hex(requestId);
    expect(f.replayNamespace).toHaveBeenCalledExactlyOnceWith(hash.slice(0, 2));
    expect(f.useOnce).toHaveBeenCalledWith(hash, expect.any(Number), expect.any(Number));
    expect(f.usageNamespace).toHaveBeenCalledExactlyOnceWith("brebo-office");
    const now = Math.floor(Date.now() / 1000);
    expect(f.reserve).toHaveBeenCalledWith(expect.any(Number), 60, 30, new Date(now * 1000).toISOString().slice(0, 7),
      Math.ceil(new TextEncoder().encode(JSON.stringify(input)).byteLength / 4) + 2000, 2000000);
    expect(fetch).not.toHaveBeenCalled();
  });

  it.each([undefined, "disabled", "true", "ENABLED"])("stays disabled without the explicit worker switch (%s)", async (flag) => {
    const f = fixture({ MARKETING_AI_PROPOSALS_ENABLED: flag });
    expect((await marketingProposals(await signed(payload()), f.env)).status).toBe(503);
    expect(f.useOnce).not.toHaveBeenCalled();
    expect(f.reserve).not.toHaveBeenCalled();
    expect(provider.propose).not.toHaveBeenCalled();
  });

  it("does not consume usage for absent provider credentials or an invalid shared secret", async () => {
    for (const override of [{ OPENAI_API_KEY: "" }, { BREBO_SHARED_SECRET: "short" }]) {
      const f = fixture(override);
      expect((await marketingProposals(await signed(payload()), f.env)).status).toBe(503);
      expect(f.reserve).not.toHaveBeenCalled();
    }
    expect(provider.propose).not.toHaveBeenCalled();
  });

  it("rejects methods, media types, unsigned/tampered bodies and stale/future signatures", async () => {
    const f = fixture();
    // Freeze only the clock used by signature validation. A +301 second
    // signature otherwise enters the allowed +300 second window at a tick.
    const now = Math.floor(Date.now() / 1000);
    vi.spyOn(Date, "now").mockReturnValue(now * 1000);
    expect((await marketingProposals(new Request("https://example.test" + path), f.env)).status).toBe(405);
    expect((await marketingProposals(new Request("https://example.test" + path, { method: "POST", body: "x" }), f.env)).status).toBe(415);
    expect((await marketingProposals(new Request("https://example.test" + path, { method: "POST", body: "{}", headers: { "Content-Type": "application/json" } }), f.env)).status).toBe(401);
    const original = await signed(payload());
    const tampered = new Request(original.url, { method: "POST", headers: original.headers, body: JSON.stringify(payload({ task: "Changed after signing" })) });
    expect((await marketingProposals(tampered, f.env)).status).toBe(401);
    for (const offset of [-301, 301]) {
      expect((await marketingProposals(await signed(payload(), { timestamp: now + offset }), f.env)).status).toBe(401);
    }
    expect((await marketingProposals(await signed(payload(), { id: "bad-id" }), f.env)).status).toBe(401);
    expect((await marketingProposals(await signed(payload(), { path: path + "?publish=yes" }), f.env)).status).toBe(400);
    expect(f.useOnce).not.toHaveBeenCalled();
    expect(f.reserve).not.toHaveBeenCalled();
    expect(provider.propose).not.toHaveBeenCalled();
  });

  it.each([
    { contract: "wrong" }, { actorId: 17 }, { actorId: "0" }, { actorId: "01" }, { actorId: "1e2" },
    { draftHash: "A".repeat(64) }, { task: " \n " }, { task: "\ud800" }, { task: "text\u0000hidden" },
    { task: "€".repeat(4001) }, { contentType: "publish" }, { projectId: "1" }, { tools: ["publish"] },
  ])("rejects invalid or actionable contract fields before guards/provider (%j)", async (invalid) => {
    const f = fixture();
    expect((await marketingProposals(await signed(payload(invalid)), f.env)).status).toBe(400);
    expect(f.useOnce).not.toHaveBeenCalled();
    expect(f.reserve).not.toHaveBeenCalled();
    expect(provider.propose).not.toHaveBeenCalled();
  });

  it("enforces bounded UTF-8 bytes even without Content-Length and rejects malformed encoding", async () => {
    const f = fixture({ MAX_BODY_BYTES: "999999" });
    expect((await marketingProposals(await signed({}, { body: "x".repeat(32769) }), f.env)).status).toBe(413);
    const claimed = await signed(payload());
    claimed.headers.set("Content-Length", "32769");
    expect((await marketingProposals(claimed, f.env)).status).toBe(413);
    const invalid = new Request("https://example.test" + path, { method: "POST", body: new Uint8Array([0xff]), headers: { "Content-Type": "application/json" } });
    expect((await marketingProposals(invalid, f.env)).status).toBe(400);
    expect((await marketingProposals(await signed({}, { body: "{" }), f.env)).status).toBe(400);
    expect(f.reserve).not.toHaveBeenCalled();
    expect(provider.propose).not.toHaveBeenCalled();
  });

  it("does not remove an unsigned UTF-8 BOM before checking the body signature", async () => {
    const f = fixture();
    const original = await signed(payload());
    const modified = new Request(original.url, { method: "POST", headers: original.headers,
      body: "\ufeff" + JSON.stringify(payload()) });
    expect((await marketingProposals(modified, f.env)).status).toBe(401);
    expect(f.useOnce).not.toHaveBeenCalled();
    expect(f.reserve).not.toHaveBeenCalled();
    expect(provider.propose).not.toHaveBeenCalled();
  });

  it.each(["website", "website_project", "google_ads", "social"])("accepts editorial type %s without inventing scope", async (type) => {
    const response = await marketingProposals(await signed(payload({ contentType: type, task: "é".repeat(6000) })), fixture().env);
    expect(response.status).toBe(200);
    expect(provider.propose.mock.calls[0]?.[0]).toEqual({ task: "é".repeat(6000), tools: [] });
  });

  it("does not repeat provider calls for a consumed nonce", async () => {
    const f = fixture();
    f.useOnce.mockResolvedValueOnce(true).mockResolvedValueOnce(false);
    expect((await marketingProposals(await signed(payload()), f.env)).status).toBe(200);
    expect((await marketingProposals(await signed(payload()), f.env)).status).toBe(409);
    expect(f.reserve).toHaveBeenCalledTimes(1);
    expect(provider.propose).toHaveBeenCalledTimes(1);
  });

  it.each(["rate_limited", "budget_exhausted"])("stops at the shared %s decision", async (decision) => {
    const f = fixture();
    f.reserve.mockResolvedValue(decision);
    const response = await marketingProposals(await signed(payload()), f.env);
    expect(response.status).toBe(429);
    expect(await response.json()).toMatchObject({ error: { code: decision } });
    if (decision === "rate_limited") expect(response.headers.get("Retry-After")).toBe("60");
    expect(provider.propose).not.toHaveBeenCalled();
  });

  it("fails closed if a guard throws or returns an unexpected decision", async () => {
    const replayFailure = fixture();
    replayFailure.useOnce.mockRejectedValue(new Error("Fictitious guard storage detail"));
    expect((await marketingProposals(await signed(payload()), replayFailure.env)).status).toBe(503);
    expect(replayFailure.reserve).not.toHaveBeenCalled();
    const usageFailure = fixture();
    usageFailure.reserve.mockRejectedValue(new Error("Fictitious private detail"));
    expect((await marketingProposals(await signed(payload()), usageFailure.env)).status).toBe(503);
    const unknown = fixture();
    unknown.reserve.mockResolvedValue("unknown");
    expect((await marketingProposals(await signed(payload()), unknown.env)).status).toBe(503);
    expect(provider.propose).not.toHaveBeenCalled();
  });

  it.each([
    { text: "", suggestedTools: [] }, { text: " \n ", suggestedTools: [] }, { text: "\ud800", suggestedTools: [] },
    { text: "bad\u0000text", suggestedTools: [] }, { text: "€".repeat(6667), suggestedTools: [] },
    { text: "Draft", suggestedTools: ["publish"] }, { text: "Draft", suggestedTools: null },
  ])("rejects unusable provider proposals without returning their contents", async (result) => {
    provider.propose.mockResolvedValue({ calculationProposals: [], recipeProposals: [], ...result });
    const response = await marketingProposals(await signed(payload()), fixture().env);
    expect(response.status).toBe(502);
    expect(await response.json()).toMatchObject({ error: { code: "invalid_proposal" } });
  });

  it("rejects calculation and recipe output even when valid under the shared provider contract", async () => {
    const calculation = { line_id: "fictional_line", field: "quantity", proposed_value: "1",
      reason: "Fictieve calculatiewaarde", source_refs: [] };
    const recipe = { name: "Fictief recept", reason: "Fictieve onderbouwing", source_refs: [], lines: [{
      key: "labor", description: "Fictief werk", cost_type: "labor", unit: "uur", basis: "item",
      parent_line_key: null, factor: "1", unit_cost: null, norm_source: null,
    }] };
    for (const extra of [{ calculationProposals: [calculation], recipeProposals: [] },
      { calculationProposals: [], recipeProposals: [recipe] }]) {
      const validSharedProposal = agentProposalSchema.parse({ text: "Fictief voorstel met ongewenste Calc-uitvoer.", suggestedTools: [], ...extra });
      provider.propose.mockResolvedValueOnce(validSharedProposal);
      const response = await marketingProposals(await signed(payload()), fixture().env);
      expect(response.status).toBe(502);
      const result = await response.json();
      expect(result).toMatchObject({ error: { code: "invalid_proposal" } });
      expect(result).not.toHaveProperty("proposal");
    }
  });

  it("maps provider timeouts and failures without echoing selected context or errors", async () => {
    provider.propose.mockRejectedValueOnce(new ProviderTimeoutError("FICTITIOUS_PRIVATE_MARKER"));
    const timeout = await marketingProposals(await signed(payload({ task: "FICTITIOUS_PRIVATE_MARKER" })), fixture().env);
    expect(timeout.status).toBe(504);
    expect(await timeout.text()).not.toContain("FICTITIOUS_PRIVATE_MARKER");
    provider.propose.mockRejectedValueOnce(new Error("FICTITIOUS_PRIVATE_MARKER"));
    const failure = await marketingProposals(await signed(payload()), fixture().env);
    expect(failure.status).toBe(502);
    expect(await failure.text()).not.toContain("FICTITIOUS_PRIVATE_MARKER");
  });

  it("keeps the existing provider transport proposal-only with store:false and no executable tools", async () => {
    const real = await vi.importActual<typeof import("../src/openai")>("../src/openai");
    vi.mocked(fetch).mockImplementation(async (_url, init) => {
      expect(_url).toBe("https://api.openai.com/v1/responses");
      const body = JSON.parse(String(init?.body));
      expect(body.store).toBe(false);
      expect(body.tools).toBeUndefined();
      expect(JSON.parse(body.input[1].content[0].text)).toEqual({ task: "Fictief Marketingconcept", tools: [] });
      return Response.json({ output: [{ content: [{ type: "output_text", text: JSON.stringify({
        text: "Fictief voorstel.", suggestedTools: [], calculationProposals: [], recipeProposals: [],
      }) }] }] });
    });
    const result = await real.createAgentProvider(fixture().env).propose({ task: "Fictief Marketingconcept", tools: [] });
    expect(result).toEqual({ text: "Fictief voorstel.", suggestedTools: [], calculationProposals: [], recipeProposals: [] });
    expect(fetch).toHaveBeenCalledTimes(1);
  });
});
