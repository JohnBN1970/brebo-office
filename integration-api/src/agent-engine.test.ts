import { describe, it, expect, vi } from "vitest";
import { AgentEngine } from "./agent-engine";

const context = { actorId: "test-user", scope: { kind: "deal" as const, id: "1" } };
const tools = [{ id: "report", description: "Draft report" }, { id: "restricted", description: "Restricted" }];

describe("AgentEngine", () => {
  it("denies inaccessible context before contacting provider", async () => {
    const propose = vi.fn(async () => ({ text: "draft", suggestedTools: [] }));
    const engine = new AgentEngine({ propose }, {
      canAccess: async () => false, canUse: async () => true,
    }, tools);
    await expect(engine.propose(context, "draft")).rejects.toThrow("denied");
    expect(propose).not.toHaveBeenCalled();
  });
  it("exposes only authorized tools and requires human review", async () => {
    const propose = vi.fn(async () => ({ text: "draft", suggestedTools: ["report", "report"] }));
    const engine = new AgentEngine({ propose }, {
      canAccess: async () => true, canUse: async (_, id) => id === "report",
    }, tools);
    expect(await engine.propose(context, "draft")).toEqual({
      text: "draft", suggestedTools: ["report"], humanReviewRequired: true,
    });
    expect(propose).toHaveBeenCalledWith({ task: "draft", tools: [tools[0]] });
  });
  it("rejects unauthorized provider tool suggestions", async () => {
    const engine = new AgentEngine({
      propose: async () => ({ text: "draft", suggestedTools: ["restricted"] }),
    }, { canAccess: async () => true, canUse: async (_, id) => id === "report" }, tools);
    await expect(engine.propose(context, "draft")).rejects.toThrow("Invalid agent proposal");
  });
});
