import type { AgentContext } from "./agent-engine";

export interface KnowledgeRevision {
  readonly id: string;
  readonly revision: number;
  readonly title: string;
  readonly content: string;
  readonly source: string;
  readonly status: "draft" | "approved" | "withdrawn";
  readonly approvedBy?: string;
  readonly approvedAt?: string;
}
export interface KnowledgeRepository {
  /** Return current revisions only, scoped to the authenticated actor and dossier. */
  current(context: AgentContext): Promise<readonly KnowledgeRevision[]>;
}
export interface KnowledgeAuthorization {
  canRead(context: AgentContext, revision: KnowledgeRevision): Promise<boolean>;
}
export class KnowledgeEngine {
  constructor(private readonly repository: KnowledgeRepository,
              private readonly authorization: KnowledgeAuthorization) {}
  async select(context: AgentContext, ids: readonly string[]): Promise<readonly KnowledgeRevision[]> {
    const requested = new Set(ids);
    const revisions = await this.repository.current(context);
    const selected: KnowledgeRevision[] = [];
    for (const revision of revisions) {
      if (!requested.has(revision.id) || revision.status !== "approved" ||
          !revision.approvedBy?.trim() || !revision.approvedAt ||
          !Number.isFinite(Date.parse(revision.approvedAt)) ||
          !revision.source.trim() || !Number.isInteger(revision.revision) ||
          revision.revision < 1) continue;
      if (await this.authorization.canRead(context, revision)) {
        selected.push({ ...revision });
      }
    }
    return selected;
  }
}
