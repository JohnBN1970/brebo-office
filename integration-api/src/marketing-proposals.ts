import { fixedTimeEqual, hmacSha256Hex, sha256Hex } from "./crypto";
import { createAgentProvider, ProviderTimeoutError } from "./openai";

export type MarketingProposalEnv = Env & { MARKETING_AI_PROPOSALS_ENABLED?: string };

const PATH = "/v1/marketing/propose";
const CONTRACT = "marketing-proposal-v1";
const MAX_BODY_BYTES = 32_768;
const MAX_TASK_BYTES = 12_000;
const MAX_PROPOSAL_BYTES = 20_000;
const UUID_V4 = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
const SIGNATURE = /^v1=([a-f0-9]{64})$/;
const encoder = new TextEncoder();
const TYPES = new Set(["website", "website_project", "google_ads", "social"]);

type ProposalRequest = {
  contract: typeof CONTRACT;
  actorId: string;
  task: string;
  draftHash: string;
  contentType: string;
};

/** Signed editorial proposals only. No project fiction, business writes, publication or executable tools. */
export async function marketingProposals(request: Request, env: MarketingProposalEnv): Promise<Response> {
  const requestId = request.headers.get("X-BREBO-Request-Id") ?? "";
  if (request.method !== "POST") return errorResponse(405, "method_not_allowed", "POST required.", requestId, { Allow: "POST" });
  if (env.MARKETING_AI_PROPOSALS_ENABLED !== "enabled" || typeof env.BREBO_SHARED_SECRET !== "string"
      || env.BREBO_SHARED_SECRET.length < 24 || typeof env.OPENAI_API_KEY !== "string" || env.OPENAI_API_KEY.trim() === "") {
    return errorResponse(503, "marketing_ai_disabled", "Marketing proposals are not enabled.", requestId);
  }
  const url = new URL(request.url);
  if (url.pathname !== PATH || url.search !== "") return errorResponse(400, "invalid_request", "Unexpected proposal route.", requestId);
  const contentType = request.headers.get("Content-Type")?.split(";", 1)[0]?.trim().toLowerCase();
  if (contentType !== "application/json") return errorResponse(415, "unsupported_media_type", "Content-Type must be application/json.", requestId);
  const maxBytes = Math.min(MAX_BODY_BYTES, numberSetting(env.MAX_BODY_BYTES, MAX_BODY_BYTES));
  const length = request.headers.get("Content-Length");
  if (length !== null && (!/^\d+$/.test(length) || !Number.isSafeInteger(Number(length)))) {
    return errorResponse(400, "invalid_request", "Invalid body length.", requestId);
  }
  if (length !== null && Number(length) > maxBytes) return errorResponse(413, "payload_too_large", "Request body is too large.", requestId);
  const bodyResult = await readBody(request, maxBytes);
  if (!bodyResult.ok) return errorResponse(bodyResult.status, bodyResult.code, "Request body could not be accepted.", requestId);
  const body = bodyResult.text;

  const timestampText = request.headers.get("X-BREBO-Timestamp") ?? "";
  const timestamp = Number(timestampText);
  const signature = SIGNATURE.exec(request.headers.get("X-BREBO-Signature") ?? "")?.[1];
  const now = Math.floor(Date.now() / 1_000);
  if (!UUID_V4.test(requestId) || !/^\d+$/.test(timestampText) || !Number.isSafeInteger(timestamp) || timestamp <= 0 || !signature
      || Math.abs(now - timestamp) > numberSetting(env.MAX_CLOCK_SKEW_SECONDS, 300)) {
    return errorResponse(401, "invalid_signature", "Request authentication failed.", requestId);
  }
  const canonical = ["POST", PATH, await sha256Hex(body), timestampText, requestId].join("\n");
  if (!(await fixedTimeEqual(signature, await hmacSha256Hex(env.BREBO_SHARED_SECRET, canonical)))) {
    return errorResponse(401, "invalid_signature", "Request authentication failed.", requestId);
  }
  let raw: unknown;
  try { raw = JSON.parse(body); } catch { return errorResponse(400, "invalid_request", "Request body is not valid JSON.", requestId); }
  if (!validRequest(raw)) return errorResponse(400, "invalid_request", "Request does not match the Marketing proposal contract.", requestId);

  // Use the SAME Durable Object namespaces and shared account budget as other AI endpoints.
  // The reservation algorithm remains in UsageGuard; no endpoint-local counter is introduced.
  const requestHash = await sha256Hex(requestId);
  const rateWindow = numberSetting(env.RATE_WINDOW_SECONDS, 60);
  try {
    const replay = env.REPLAY_GUARD.getByName(requestHash.slice(0, 2));
    if (await replay.useOnce(requestHash, now + numberSetting(env.REPLAY_TTL_SECONDS, 600), now) !== true) {
      return errorResponse(409, "replayed_request", "Request identifier was already used.", requestId);
    }
    const usage = env.USAGE_GUARD.getByName("brebo-office");
    const decision = await usage.reserve(
      now, rateWindow, numberSetting(env.MAX_ANALYSES_PER_WINDOW, 30),
      new Date(now * 1_000).toISOString().slice(0, 7),
      Math.ceil(encoder.encode(body).byteLength / 4) + numberSetting(env.OPENAI_MAX_OUTPUT_TOKENS, 2_000),
      numberSetting(env.MONTHLY_TOKEN_BUDGET, 2_000_000),
    );
    if (decision === "rate_limited") return errorResponse(429, "rate_limited", "AI request rate limit reached.", requestId, { "Retry-After": String(rateWindow) });
    if (decision === "budget_exhausted") return errorResponse(429, "budget_exhausted", "Monthly AI budget limit reached.", requestId);
    if (decision !== "accepted") return errorResponse(503, "usage_guard_unavailable", "AI usage could not be authorized.", requestId);
  } catch {
    return errorResponse(503, "usage_guard_unavailable", "AI usage could not be authorized.", requestId);
  }

  try {
    // Marketing has company-wide editorial context; AgentEngine's project/deal scope must not be fabricated.
    // Native Office has already checked the current actor/dossier permissions and selected context explicitly.
    const proposed = await createAgentProvider(env).propose({ task: raw.task, tools: [] });
    if (!proposed || typeof proposed.text !== "string" || !proposed.text.isWellFormed() || proposed.text.trim() === ""
        || encoder.encode(proposed.text).byteLength > MAX_PROPOSAL_BYTES
        || /[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f]/.test(proposed.text)
        || !Array.isArray(proposed.suggestedTools) || proposed.suggestedTools.length !== 0
        // The shared provider also serves Calc. Marketing must reject that output,
        // not silently discard calculations/recipes while accepting its accompanying text.
        || !Array.isArray(proposed.calculationProposals) || proposed.calculationProposals.length !== 0
        || !Array.isArray(proposed.recipeProposals) || proposed.recipeProposals.length !== 0) {
      return errorResponse(502, "invalid_proposal", "AI provider did not return a usable editorial proposal.", requestId);
    }
    return json({
      status: "ok", request_id: requestId, contract: CONTRACT, draft_hash: raw.draftHash,
      stored: false, sent: false, published: false,
      proposal: { text: proposed.text, humanReviewRequired: true, suggestedTools: [] },
    });
  } catch (error) {
    if (error instanceof ProviderTimeoutError) return errorResponse(504, "provider_timeout", "AI provider timed out.", requestId);
    return errorResponse(502, "provider_error", "AI provider could not prepare the proposal.", requestId);
  }
}

function validRequest(value: unknown): value is ProposalRequest {
  if (!value || typeof value !== "object" || Array.isArray(value)) return false;
  const input = value as Record<string, unknown>;
  if (Object.keys(input).some((key) => !["contract", "actorId", "task", "draftHash", "contentType"].includes(key))) return false;
  return input.contract === CONTRACT
    && typeof input.actorId === "string" && /^[1-9][0-9]{0,18}$/.test(input.actorId)
    && typeof input.task === "string" && input.task.isWellFormed() && input.task.trim() !== ""
    && encoder.encode(input.task).byteLength <= MAX_TASK_BYTES
    && !/[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f]/.test(input.task)
    && typeof input.draftHash === "string" && /^[a-f0-9]{64}$/.test(input.draftHash)
    && typeof input.contentType === "string" && TYPES.has(input.contentType);
}

async function readBody(request: Request, maxBytes: number): Promise<
  { ok: true; text: string } | { ok: false; status: number; code: string }
> {
  if (!request.body) return { ok: true, text: "" };
  const reader = request.body.getReader();
  // Preserve a BOM as a byte-bearing character: authentication must bind the exact body.
  const decoder = new TextDecoder("utf-8", { fatal: true, ignoreBOM: true });
  let bytes = 0;
  let text = "";
  try {
    while (true) {
      const chunk = await reader.read();
      if (chunk.done) break;
      bytes += chunk.value.byteLength;
      if (bytes > maxBytes) {
        await reader.cancel();
        return { ok: false, status: 413, code: "payload_too_large" };
      }
      text += decoder.decode(chunk.value, { stream: true });
    }
    text += decoder.decode();
    return { ok: true, text };
  } catch {
    return { ok: false, status: 400, code: "invalid_request" };
  }
}

function numberSetting(value: string | undefined, fallback: number): number {
  const parsed = Number(value);
  return Number.isSafeInteger(parsed) && parsed > 0 ? parsed : fallback;
}

function json(body: unknown, status = 200, headers?: HeadersInit): Response {
  const responseHeaders = new Headers(headers);
  responseHeaders.set("Cache-Control", "no-store");
  responseHeaders.set("X-Content-Type-Options", "nosniff");
  return Response.json(body, { status, headers: responseHeaders });
}

function errorResponse(status: number, code: string, message: string, requestId: string, headers?: HeadersInit): Response {
  return json({ status: "error", request_id: UUID_V4.test(requestId) ? requestId : "00000000-0000-4000-8000-000000000000", error: { code, message } }, status, headers);
}
