import router from "./router";

/**
 * Isolated acceptance worker. It exposes exactly one authenticated, read-only
 * accounting endpoint; all intake, dispatch, AI, speech and write routes are
 * unreachable through this worker.
 */
export default {
  async fetch(request: Request, env: Env): Promise<Response> {
    const url = new URL(request.url);
    if (request.method !== "GET" || url.pathname !== "/v1/accounting/provider/snapshot") {
      return Response.json(
        { status: "error", error: { code: "test_worker_route_not_allowed" } },
        { status: 404, headers: { "Cache-Control": "no-store, private" } },
      );
    }
    return router.fetch(request, env);
  },
} satisfies ExportedHandler<Env>;
