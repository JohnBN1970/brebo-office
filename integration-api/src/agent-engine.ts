/** Proposal-only orchestration. No tool execution or business mutations. */
export interface AgentContext {
  readonly actorId: string;
  readonly scope: { readonly kind: "deal" | "project"; readonly id: string };
}
export interface AgentTool {
  readonly id: string;
  readonly description: string;
}
export interface AgentProposal {
  readonly text: string;
  readonly suggestedTools: readonly string[];
}
export interface AgentProvider {
  propose(input: { task: string; tools: readonly AgentTool[] }): Promise<AgentProposal>;
}
export interface AgentAuthorization {
  canAccess(context: AgentContext): Promise<boolean>;
  canUse(context: AgentContext, toolId: string): Promise<boolean>;
}
export class AgentEngine {
  constructor(
    private readonly provider: AgentProvider,
    private readonly authorization: AgentAuthorization,
    private readonly tools: readonly AgentTool[],
  ) {}
  async propose(context: AgentContext, task: string) {
    if (!context.actorId.trim() || !context.scope.id.trim() ||
        !task.trim() || task.length > 12000 ||
        !(await this.authorization.canAccess(context))) {
      throw new Error("Agent request denied.");
    }
    const available: AgentTool[] = [];
    for (const tool of this.tools) {
      if (await this.authorization.canUse(context, tool.id)) {
        available.push({ id: tool.id, description: tool.description });
      }
    }
    const proposal = await this.provider.propose({ task, tools: available });
    const allowed = new Set(available.map(tool => tool.id));
    if (typeof proposal.text !== "string" || !Array.isArray(proposal.suggestedTools) ||
        proposal.suggestedTools.some(id => !allowed.has(id))) {
      throw new Error("Invalid agent proposal.");
    }
    return { text: proposal.text, suggestedTools: [...new Set(proposal.suggestedTools)],
      humanReviewRequired: true as const };
  }
}
