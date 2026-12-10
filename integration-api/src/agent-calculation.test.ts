import { describe, it, expect, vi } from "vitest";
import { AgentEngine } from "./agent-engine";
import { KnowledgeEngine, type KnowledgeRevision } from "./agent-knowledge";

const context = { actorId: "7", scope: { kind: "calculation_draft" as const, id: "1" } };
const revision: KnowledgeRevision = { id: "a".repeat(32), revision: 3, title: "Fictieve norm", content: "Twee uren per stuk", source: "Fictieve bron", status: "approved", approvedBy: "8", approvedAt: "2026-01-02T00:00:00Z" };
const authorization = { canAccess: async () => true, canUse: async () => false };
const candidate = { text: "Controleer", suggestedTools: [], calculationProposals: [{ line_id: "frame", field: "quantity" as const, proposed_value: "17.0000", reason: "Broncontrole", source_refs: ["calculation-line:frame"] }], recipeProposals: [] };

describe("calculation proposals through the existing AgentEngine", () => {
  it("includes only the exact independently authorized knowledge revisions", async () => {
    const propose = vi.fn(async () => candidate);
    const knowledge = new KnowledgeEngine({ current: async () => [revision] }, { canRead: async () => true });
    const result = await new AgentEngine({ propose }, authorization, [], knowledge).propose(context, "Fictief", [revision.id]);
    expect(propose).toHaveBeenCalledWith({ task: "Fictief", tools: [], knowledge: [revision] });
    expect(result).toMatchObject({ humanReviewRequired: true, calculationProposals: candidate.calculationProposals, knowledgeSources: [{ id: revision.id, revision: 3, source: revision.source }] });
  });
  it.each(["withdrawn", "draft", "no_access", "unknown"])("fails closed for %s knowledge before provider", async (state) => {
    const propose = vi.fn(async () => candidate);
    const knowledge = new KnowledgeEngine({ current: async () => [{ ...revision, status: state === "withdrawn" ? "withdrawn" : state === "draft" ? "draft" : "approved" }] }, { canRead: async () => state !== "no_access" });
    await expect(new AgentEngine({ propose }, authorization, [], knowledge).propose(context, "Fictief", [state === "unknown" ? "b".repeat(32) : revision.id])).rejects.toThrow();
    expect(propose).not.toHaveBeenCalled();
  });
  it("does not require or fabricate knowledge for its own authorized draft", async () => {
    const propose = vi.fn(async () => candidate);
    const result = await new AgentEngine({ propose }, authorization, []).propose(context, "Fictief");
    expect(propose).toHaveBeenCalledWith({ task: "Fictief", tools: [] });
    expect(result).not.toHaveProperty("knowledgeSources");
  });
  it("rejects duplicate proposals and financial proposals outside calculation scope", async () => {
    await expect(new AgentEngine({ propose: async () => ({ ...candidate, calculationProposals: [...candidate.calculationProposals, ...candidate.calculationProposals] }) }, authorization, []).propose(context, "Fictief")).rejects.toThrow("Duplicate");
    await expect(new AgentEngine({ propose: async () => candidate }, authorization, []).propose({ actorId: "7", scope: { kind: "project", id: "1" } }, "Fictief")).rejects.toThrow("scope");
  });
  it("preserves unknown recipe norms and prices as null for human review", async () => {
    const recipe = { name: "Fictieve montage", reason: "Controleer norm en prijs", source_refs: ["building-element:19@2"], lines: [{ key: "labor", description: "Montage", cost_type: "labor" as const, unit: "uur", basis: "item" as const, parent_line_key: null, factor: null, unit_cost: null, norm_source: null }] };
    const result = await new AgentEngine({ propose: async () => ({ ...candidate, recipeProposals: [recipe] }) }, authorization, []).propose(context, "Fictief");
    expect(result.recipeProposals?.[0]?.lines[0]?.factor).toBeNull();
    expect(result.recipeProposals?.[0]?.lines[0]?.unit_cost).toBeNull();
  });
});
