import core, { SalesInvoiceDispatchGuard } from "./index";
export { SalesInvoiceDispatchGuard };

type AcceptanceEnv = Env & {
  ROUNDTRIP_ACCEPTANCE_ENABLED?: string;
  ROUNDTRIP_ACCEPTANCE_SOURCE_SHA256?: string;
  ROUNDTRIP_ACCEPTANCE_ADMINISTRATION_ID?: string;
  ROUNDTRIP_ACCEPTANCE_FROM?: string;
  ROUNDTRIP_ACCEPTANCE_UNTIL?: string;
};

const upload = "/v1/document-recognition/documents";
const limit = 14 * 1024 * 1024;
const utc = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/;
function denied(): Response {
  return Response.json({status:"error",error:{code:"test_worker_route_not_allowed"}},
    {status:404,headers:{"Cache-Control":"no-store, private"}});
}
function permitted(env: AcceptanceEnv): boolean {
  const start = env.ROUNDTRIP_ACCEPTANCE_FROM ?? "", end = env.ROUNDTRIP_ACCEPTANCE_UNTIL ?? "";
  const from = Date.parse(start), until = Date.parse(end), now = Date.now();
  return env.ROUNDTRIP_ACCEPTANCE_ENABLED === "enabled"
    && /^[a-f0-9]{64}$/.test(env.ROUNDTRIP_ACCEPTANCE_SOURCE_SHA256 ?? "")
    && /^\d{1,32}$/.test(env.ROUNDTRIP_ACCEPTANCE_ADMINISTRATION_ID ?? "")
    && env.ROUNDTRIP_ACCEPTANCE_ADMINISTRATION_ID === env.MONEYBIRD_ADMINISTRATION_ID
    && utc.test(start) && utc.test(end) && Number.isFinite(from) && Number.isFinite(until)
    && from <= now && now < until && until - from <= 86400000;
}
async function boundedBody(request: Request): Promise<string | null> {
  const length = Number(request.headers.get("Content-Length"));
  if ((Number.isFinite(length) && length > limit) || !request.body) return null;
  const reader = request.body.getReader(), decoder = new TextDecoder("utf-8",{fatal:true});
  let bytes = 0, body = "";
  try {
    while (true) {
      const current = await reader.read();
      if (current.done) break;
      bytes += current.value.byteLength;
      if (bytes > limit) { await reader.cancel(); return null; }
      body += decoder.decode(current.value,{stream:true});
    }
    return body + decoder.decode();
  } catch { return null; }
}
async function allowedUpload(body: string, env: AcceptanceEnv): Promise<boolean> {
  try {
    const data = JSON.parse(body);
    if (!data || data.content_type !== "application/pdf" || typeof data.content_base64 !== "string"
        || data.expected_administration_id !== env.ROUNDTRIP_ACCEPTANCE_ADMINISTRATION_ID) return false;
    const binary = atob(data.content_base64);
    if (binary.length < 8 || binary.length > 10 * 1024 * 1024 || !binary.startsWith("%PDF-")) return false;
    const bytes = Uint8Array.from(binary,c=>c.charCodeAt(0));
    const hash = new Uint8Array(await crypto.subtle.digest("SHA-256",bytes));
    return Array.from(hash,b=>b.toString(16).padStart(2,"0")).join("") === env.ROUNDTRIP_ACCEPTANCE_SOURCE_SHA256;
  } catch { return false; }
}
/** Separate closed-by-default entrypoint; only the explicitly admitted document
 * may reach the existing authenticated core and durable source receipt guard. */
export default {
  async fetch(request: Request, env: AcceptanceEnv): Promise<Response> {
    const url = new URL(request.url);
    if (url.search !== "" || !permitted(env)) return denied();
    if (request.method === "GET" && url.pathname === upload+"/"+env.ROUNDTRIP_ACCEPTANCE_SOURCE_SHA256+"/result")
      return core.fetch(request,env);
    if (request.method !== "POST" || url.pathname !== upload) return denied();
    const body = await boundedBody(request);
    if (body === null || !(await allowedUpload(body,env)) || !permitted(env)) return denied();
    return core.fetch(new Request(request.url,{method:"POST",headers:request.headers,body}),env);
  },
} satisfies ExportedHandler<AcceptanceEnv>;
