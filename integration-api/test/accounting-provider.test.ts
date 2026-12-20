import { env } from "cloudflare:test";
import { afterEach, describe, expect, it, vi } from "vitest";
import { hmacSha256Hex, sha256Hex } from "../src/crypto";
import { MoneybirdAccountingProvider } from "../src/moneybird-accounting-provider";
import router from "../src/router";
import acceptance from "../src/accounting-acceptance-router";

const providerEnv = { MONEYBIRD_ADMINISTRATION_ID: "999", MONEYBIRD_ACCESS_TOKEN: "private-token" } as Env;

function providerFetchMock() {
  return vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
    const url = input instanceof Request ? input.url : String(input);
    const endpoint = new URL(url);
    expect(endpoint.origin).toBe("https://moneybird.com");
    expect(endpoint.pathname.startsWith("/api/v2/999/")).toBe(true);
    expect(init?.method).toBe("GET");
    expect(init?.redirect).toBe("manual");
    expect(new Headers(init?.headers).get("Authorization")).toBe("Bearer private-token");
    if (url.includes("/documents/purchase_invoices.json")) return Response.json([{
      id: "100", contact_id: "77", contact: { id: "77", company_name: "Leverancier BV" },
      reference: "INK-2026-44", date: "2026-08-24", due_date: "2026-09-23", entry_number: 44,
      state: "open", currency: "EUR", exchange_rate: "1.0", revenue_invoice: false, prices_are_incl_tax: false,
      tax_number: "NL123456789B01", total_price_excl_tax: "100.00", total_price_excl_tax_base: "100.00",
      total_price_incl_tax: "121.00", total_price_incl_tax_base: "121.00",
      created_at: "2026-08-24T08:00:00Z", updated_at: "2026-08-24T08:10:00Z",
      payments: [{ id: "111", price: "121.00", payment_date: "2026-09-01", financial_account_id: "333",
        financial_mutation_id: "222", transaction_identifier: "TX-1", linked_payment_id: null }],
      details: [{ id: "789", tax_rate_id: "654", ledger_account_id: "321", project_id: "987", product_id: null,
        amount: "2", amount_decimal: "2.00", description: "Montage", price: "50.00", period: null, row_order: 0,
        total_price_excl_tax_with_discount: "100.00", total_price_excl_tax_with_discount_base: "100.00",
        tax_report_reference: ["NL/5b", null], mandatory_tax_text: null, is_optional: false, is_selected: true }],
      fiscal_allocations: [{ id: "792", ledger_account_id: "321", private_ledger_account_id: "654",
        percentage: "10.0", price: "10.00", price_base: "10.00" }],
      attachments: [{ id: "900", filename: "invoice.pdf", content_type: "application/pdf", size: 500 }],
    }]);
    if (url.includes("/ledger_accounts.json")) return Response.json([{
      id: "321", name: "Inkoopkosten", account_type: "expenses", account_id: "4000", parent_id: null,
      active: true, allowed_document_types: ["purchase_invoice"],
      taxonomy_item: { taxonomy_version: "3.5", code: "WBedAlkOal", name: "Algemene kosten",
        name_english: "General expenses", reference: "4215010" },
      financial_account_id: null, created_at: "2026-01-01T00:00:00Z", updated_at: "2026-01-02T00:00:00Z",
    }]);
    if (url.includes("/tax_rates.json")) return Response.json([{
      id: "654", name: "21% btw", percentage: "21.0", tax_rate_type: "purchase_invoice",
      show_tax: true, active: true, country: null,
      created_at: "2026-01-01T00:00:00Z", updated_at: "2026-01-02T00:00:00Z",
    }]);
    return new Response("unexpected", { status: 404 });
  });
}

describe("Moneybird accounting provider adapter", () => {
  afterEach(() => vi.unstubAllGlobals());
  it("preserves an explicitly null percentage rather than rejecting the entire VAT catalogue", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => Response.json([
      { id: "654", name: "21% btw", percentage: 21, tax_rate_type: "purchase_invoice" },
      { id: "655", name: "Bijzonder tarief", percentage: null, tax_rate_type: "purchase_invoice" },
    ])));
    const provider = new MoneybirdAccountingProvider(providerEnv);
    expect(await provider.listTaxRates()).toMatchObject([
      { provider_tax_rate_id: "654", percentage: "21" },
      { provider_tax_rate_id: "655", percentage: null },
    ]);
  });
  it("still rejects a missing or invalid VAT percentage", async () => {
    for (const row of [{}, { percentage: "invalid" }]) {
      vi.stubGlobal("fetch", vi.fn(async () => Response.json([
        { id: "654", name: "Test", tax_rate_type: "purchase_invoice", ...row },
      ])));
      await expect(new MoneybirdAccountingProvider(providerEnv).listTaxRates()).rejects.toThrow("Invalid Moneybird tax rate response.");
    }
  });
  it("normalizes classified invoice lines, ledger taxonomy and VAT rates", async () => {
    const fetchMock = providerFetchMock();
    vi.stubGlobal("fetch", fetchMock);
    const provider = new MoneybirdAccountingProvider(providerEnv);
    const [invoices, accounts, taxRates] = await Promise.all([
      provider.listPurchaseInvoices(), provider.listLedgerAccounts(), provider.listTaxRates(),
    ]);
    expect(provider.provider).toBe("moneybird");
    expect(invoices).toEqual([{
      provider_document_id: "100", provider_contact_id: "77", supplier_name: "Leverancier BV",
      reference: "INK-2026-44", date: "2026-08-24", due_date: "2026-09-23", entry_number: 44,
      state: "open", currency: "EUR", exchange_rate: "1.0", prices_are_incl_tax: false, tax_number: "NL123456789B01",
      totals: { net: "100.00", net_base: "100.00", gross: "121.00", gross_base: "121.00", paid: "121.0000" },
      created_at: "2026-08-24T08:00:00Z", updated_at: "2026-08-24T08:10:00Z",
      lines: [{ provider_line_id: "789", description: "Montage", quantity: "2.00", unit_price: "50.00",
        net_amount: "100.00", tax_rate_id: "654", ledger_account_id: "321", project_id: "987", product_id: null,
        period: null, row_order: 0, tax_report_reference: ["NL/5b", null], is_optional: false, is_selected: true }],
      fiscal_allocations: [{ provider_allocation_id: "792", ledger_account_id: "321", private_ledger_account_id: "654",
        percentage: "10.0", price: "10.00", price_base: "10.00" }],
      payments: [{ provider_payment_id: "111", amount: "121.0000", date: "2026-09-01", financial_mutation_id: "222",
        financial_account_id: "333", transaction_identifier: "TX-1", linked_payment_id: null }],
      attachments: [{ provider_attachment_id: "900", filename: "invoice.pdf", content_type: "application/pdf", size: 500 }],
    }]);
    expect(accounts).toEqual([{
      provider_account_id: "321", name: "Inkoopkosten", account_type: "expenses", account_code: "4000",
      parent_provider_account_id: null, active: true, allowed_document_types: ["purchase_invoice"],
      taxonomy: { version: "3.5", code: "WBedAlkOal", name: "Algemene kosten", english_name: "General expenses", reference: "4215010" },
      financial_account_id: null, created_at: "2026-01-01T00:00:00Z", updated_at: "2026-01-02T00:00:00Z",
    }]);
    expect(taxRates).toEqual([{
      provider_tax_rate_id: "654", name: "21% btw", percentage: "21.0", tax_rate_type: "purchase_invoice",
      show_tax: true, active: true, country: null,
    }]);
    expect(fetchMock).toHaveBeenCalledTimes(3);
  });
});

const secret = "test-shared-secret-with-sufficient-length";
async function signedRequest(pathname: string): Promise<Request> {
  const requestId = crypto.randomUUID();
  const timestamp = String(Math.floor(Date.now() / 1000));
  const signature = await hmacSha256Hex(secret, ["GET", pathname, await sha256Hex(""), timestamp, requestId].join("\n"));
  return new Request("https://example.test" + pathname, { method: "GET", headers: {
    "X-BREBO-Request-Id": requestId, "X-BREBO-Timestamp": timestamp, "X-BREBO-Signature": "v1=" + signature,
  } });
}

describe.each([
  ["shared router", router],
  ["isolated acceptance worker", acceptance],
] as const)("%s provider-neutral accounting snapshot route", (_name, route) => {
  afterEach(() => vi.unstubAllGlobals());
  it("keeps the normalized provider snapshot disabled when its flag is disabled", async () => {
    const fetchMock = vi.fn(); vi.stubGlobal("fetch", fetchMock);
    const response = await route.fetch(await signedRequest("/v1/accounting/provider/snapshot"), {
      ...env, AI: { toMarkdown: vi.fn() }, BREBO_SHARED_SECRET: secret, MONEYBIRD_ADMINISTRATION_ID: "999",
      MONEYBIRD_ACCESS_TOKEN: "private-token", MONEYBIRD_ACCOUNTING_PROVIDER_READ_ENABLED: "disabled",
    } as Parameters<typeof router.fetch>[1]);
    expect(response.status).toBe(503);
    expect(((await response.json()) as { error: { code: string } }).error.code).toBe("accounting_provider_read_disabled");
    expect(fetchMock).not.toHaveBeenCalled();
  });
  it("identifies which source failed without logging provider data", async () => {
    const fetchMock = providerFetchMock();
    vi.stubGlobal("fetch", vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      if (String(input).includes("/tax_rates.json")) return Response.json([{ id: "654", percentage: "private-message" }]);
      return fetchMock(input, init);
    }));
    const log = vi.spyOn(console, "error").mockImplementation(() => {});
    try {
      const response = await route.fetch(await signedRequest("/v1/accounting/provider/snapshot"), {
        ...env, AI: { toMarkdown: vi.fn() }, BREBO_SHARED_SECRET: secret, MONEYBIRD_ADMINISTRATION_ID: "999",
        MONEYBIRD_ACCESS_TOKEN: "private-token", MONEYBIRD_ACCOUNTING_PROVIDER_READ_ENABLED: "enabled",
      } as Parameters<typeof router.fetch>[1]);
      expect(response.status).toBe(502);
      expect(await response.json()).toMatchObject({ error: { code: "accounting_provider_read_failed" } });
      const messages = JSON.stringify(log.mock.calls);
      expect(messages).toContain("tax_rates");
      expect(messages).toContain("invalid_provider_response");
      expect(messages).not.toContain("private-message");
      expect(messages).not.toContain("private-token");
    } finally { log.mockRestore(); }
  });
  it("returns a normalized, read-only snapshot when explicitly enabled", async () => {
    const fetchMock = providerFetchMock(); vi.stubGlobal("fetch", fetchMock);
    const response = await route.fetch(await signedRequest("/v1/accounting/provider/snapshot"), {
      ...env, AI: { toMarkdown: vi.fn() }, BREBO_SHARED_SECRET: secret, MONEYBIRD_ADMINISTRATION_ID: "999",
      MONEYBIRD_ACCESS_TOKEN: "private-token", MONEYBIRD_ACCOUNTING_PROVIDER_READ_ENABLED: "enabled",
    } as Parameters<typeof router.fetch>[1]);
    expect(response.status).toBe(200);
    expect(response.headers.get("Cache-Control")).toBe("no-store, private");
    const result = await response.json();
    expect(result).toMatchObject({
      status: "ok", provider: "moneybird",
      purchase_invoices: [{ provider_document_id: "100", lines: [{ ledger_account_id: "321", tax_rate_id: "654" }] }],
      ledger_accounts: [{ provider_account_id: "321", account_code: "4000", taxonomy: { code: "WBedAlkOal" } }],
      tax_rates: [{ provider_tax_rate_id: "654", percentage: "21.0" }],
    });
    expect(JSON.stringify(result)).not.toContain("private-token");
    expect(fetchMock).toHaveBeenCalledTimes(3);
  });
});
