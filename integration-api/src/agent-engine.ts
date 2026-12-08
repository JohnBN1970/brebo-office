import { calculationProposalsSchema } from "./agent-calculation-proposals";
/** Proposal-only orchestration. No tool execution or business mutations. */
import type { KnowledgeEngine, KnowledgeRevision } from "./agent-knowledge";
export interface AgentContext {
  readonly actorId: string;
  readonly scope: { readonly kind: "deal" | "project" | "calculation_draft"; readonly id: string };
}
export interface AgentTool {
  readonly id: string;
  readonly description: string;
}
export interface CalculationProposal {
  readonly line_id: string;
  readonly field: "quantity" | "labor_norm" | "unit_price";
  readonly proposed_value: string;
  readonly reason: string;
  readonly source: string;
}

export interface AgentProposal {
  readonly text: string;
  readonly suggestedTools: readonly string[];
  readonly calculationProposals?: readonly CalculationProposal[];
}
export interface AgentProvider {
  propose(input: { task: string; tools: readonly AgentTool[]; knowledge?: readonly KnowledgeRevision[] }): Promise<AgentProposal>;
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
    private readonly knowledge?: KnowledgeEngine,
  ) {}
  async propose(context: AgentContext, task: string, knowledgeIds: readonly string[] = []) {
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
    if (knowledgeIds.length > 20 || knowledgeIds.some(id => !/^[a-zA-Z0-9_-]{1,100}$/.test(id)) ||
        (knowledgeIds.length > 0 && !this.knowledge)) {
      throw new Error("Knowledge request denied.");
    }
    const knowledge = knowledgeIds.length ? await this.knowledge!.select(context, knowledgeIds) : [];
    if (knowledge.reduce((sum, item) => sum + item.content.length, 0) > 40000) {
      throw new Error("Knowledge context too large.");
    }
    const proposal = await this.provider.propose({ task, tools: available, ...(knowledge.length ? { knowledge } : {}) });
    const allowed = new Set(available.map(tool => tool.id));
    if (typeof proposal.text !== "string" || !Array.isArray(proposal.suggestedTools) ||
        proposal.suggestedTools.some(id => !allowed.has(id))) {
      throw new Error("Invalid agent proposal.");
    }
    const structured = calculationProposalsSchema.safeParse(
      proposal.calculationProposals ?? []
    );
    if (!structured.success ||
        (context.scope.kind !== "calculation_draft" &&
         structured.data.length > 0)) {
      throw new Error("Invalid structured calculation proposal.");
    }
    return { text: proposal.text, suggestedTools: [...new Set(proposal.suggestedTools)],
      ...(context.scope.kind === "calculation_draft"
        ? { calculationProposals: structured.data } : {}),
      ...(knowledge.length ? { knowledgeSources: knowledge.map(({id, revision, source}) => ({id, revision, source})) } : {}),
      humanReviewRequired: true as const };
  }
}
