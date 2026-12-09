import { KnowledgeEngine, type KnowledgeRevision } from "./agent-knowledge";
import { checkedCalculationProposals, recipeProposalSchema, type CalculationProposal, type RecipeProposal } from "./agent-calculation-proposals";
/** Proposal-only orchestration. No tool execution or business mutations. */
export interface AgentContext {
  readonly actorId: string;
  readonly scope: { readonly kind: "deal" | "project" | "calculation_draft"; readonly id: string };
}
export interface AgentTool {
  readonly id: string;
  readonly description: string;
}
export interface AgentProposal {
  readonly text: string;
  readonly suggestedTools: readonly string[];
  readonly calculationProposals?: readonly CalculationProposal[];
  readonly recipeProposals?: readonly RecipeProposal[];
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
    if (knowledgeIds.length > 20 || new Set(knowledgeIds).size !== knowledgeIds.length || (knowledgeIds.length > 0 && !this.knowledge)) throw new Error("Knowledge selection denied.");
    const knowledge = knowledgeIds.length === 0 ? [] : await this.knowledge!.select(context, knowledgeIds);
    if (knowledge.length !== knowledgeIds.length || knowledge.reduce((n, k) => n + k.content.length + k.title.length + k.source.length, 0) > 40000) throw new Error("Knowledge selection unavailable.");
    const proposal = await this.provider.propose({ task, tools: available, ...(knowledge.length ? { knowledge } : {}) });
    const allowed = new Set(available.map(tool => tool.id));
    if (typeof proposal.text !== "string" || !Array.isArray(proposal.suggestedTools) ||
        proposal.suggestedTools.some(id => !allowed.has(id))) {
      throw new Error("Invalid agent proposal.");
    }
    const calculation = proposal.calculationProposals === undefined ? undefined : checkedCalculationProposals(proposal.calculationProposals);
    const recipes = proposal.recipeProposals === undefined ? undefined : [...proposal.recipeProposals].map(value => recipeProposalSchema.parse(value));
    if ((recipes?.length ?? 0) > 1 || (context.scope.kind !== "calculation_draft" && ((calculation?.length ?? 0) || (recipes?.length ?? 0)))) throw new Error("Calculation scope required.");
    return { text: proposal.text, suggestedTools: [...new Set(proposal.suggestedTools)],
      ...(calculation === undefined ? {} : { calculationProposals: calculation }),
      ...(recipes === undefined ? {} : { recipeProposals: recipes }),
      ...(knowledge.length ? { knowledgeSources: knowledge.map(k => ({ id: k.id, revision: k.revision, source: k.source })) } : {}),
      humanReviewRequired: true as const };
  }
}
