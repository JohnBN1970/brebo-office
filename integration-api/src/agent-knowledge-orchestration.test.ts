import { describe, it, expect, vi } from "vitest";
import { AgentEngine } from "./agent-engine";
import { KnowledgeEngine, type KnowledgeRevision } from "./agent-knowledge";

const context = { actorId: "7", scope: { kind: "project" as const, id: "12" } };
const approved: KnowledgeRevision = {
  id: "norm", revision: 2, title: "Montage", content: "2 uur",
  source: "Meetstaat", status: "approved", approvedBy: "8",
  approvedAt: "2026-12-07T10:00:00Z",
};
function setup(access = true) {
  const propose = vi.fn(async (_input: Parameters<import("./agent-engine").AgentProvider["propose"]>[0]) =>
    ({ text: "Concept", suggestedTools: [] }));
  const current = vi.fn(async () => [
    approved, { ...approved, id: "draft", status: "draft" as const },
    { ...approved, id: "withdrawn", status: "withdrawn" as const },
    { ...approved, id: "private" },
  ]);
  const knowledge = new KnowledgeEngine({ current }, {
    canRead: async (_context, revision) => revision.id !== "private",
  });
  const engine = new AgentEngine({ propose }, {
    canAccess: async () => access, canUse: async () => false,
  }, [], knowledge);
  return { engine, propose, current };
}
describe("agent knowledge orchestration", () => {
  it("passes only approved authorized knowledge and records provenance", async () => {
    const { engine, propose } = setup();
    const result = await engine.propose(context, "Bereken montage", ["norm","draft","withdrawn","private"]);
    expect(propose).toHaveBeenCalledTimes(1);
    expect(propose.mock.calls[0]?.[0].knowledge).toEqual([approved]);
    expect(result.knowledgeSources).toEqual([{id:"norm",revision:2,source:"Meetstaat"}]);
    expect(result.humanReviewRequired).toBe(true);
  });
  it("denies dossier access before loading knowledge", async () => {
    const { engine, propose, current } = setup(false);
    await expect(engine.propose(context,"Montage",["norm"])).rejects.toThrow("Agent request denied.");
    expect(current).not.toHaveBeenCalled();
    expect(propose).not.toHaveBeenCalled();
  });
  it("rejects oversized selection before loading knowledge", async () => {
    const { engine, current } = setup();
    await expect(engine.propose(context,"Montage",Array(21).fill("norm"))).rejects.toThrow("Knowledge request denied.");
    expect(current).not.toHaveBeenCalled();
  });
});
