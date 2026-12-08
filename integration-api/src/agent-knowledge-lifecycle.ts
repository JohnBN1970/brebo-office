import type { KnowledgeRevision } from "./agent-knowledge";

export interface AuthoredKnowledge extends KnowledgeRevision {
  readonly authoredBy: string;
}

export function proposeRevision(
  input: { id: string; title: string; content: string; source: string },
  actor: string,
  previous?: AuthoredKnowledge,
): AuthoredKnowledge {
  if (!actor.trim() || !input.id.trim() || !input.title.trim() ||
      !input.content.trim() || !input.source.trim() ||
      input.content.length > 100000 ||
      (previous && (previous.id !== input.id ||
        !Number.isSafeInteger(previous.revision) || previous.revision < 1 ||
        previous.revision >= Number.MAX_SAFE_INTEGER))) {
    throw new Error("Invalid knowledge revision.");
  }
  return { id: input.id, title: input.title, content: input.content,
    source: input.source, revision: (previous?.revision ?? 0) + 1,
    authoredBy: actor.trim(), status: "draft" };
}

/** Caller must enforce dossier and review permissions before invoking. */
export function approveRevision(
  draft: AuthoredKnowledge, reviewer: string, reviewedAt: string,
): AuthoredKnowledge {
  if (draft.status !== "draft" || !draft.authoredBy.trim() ||
      !reviewer.trim() || reviewer.trim() === draft.authoredBy.trim() ||
      !Number.isFinite(Date.parse(reviewedAt))) {
    throw new Error("Knowledge approval denied.");
  }
  return { ...draft, status: "approved", approvedBy: reviewer.trim(),
    approvedAt: new Date(reviewedAt).toISOString() };
}
