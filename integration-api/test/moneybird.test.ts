import { afterEach, describe, expect, it, vi } from "vitest";
import { createAndSendSalesInvoice, listPurchaseInvoices } from "../src/moneybird";

describe("Moneybird sales invoice dispatch", () => {
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it("creates a draft and then sends exactly that Moneybird invoice", async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(Response.json({ id: "123", contact_id: "42", invoice_id: null, state: "draft", invoice_date: "2026-08-23", due_date: "2026-09-22", sent_at: null }, { status: 201 }))
      .mockResolvedValueOnce(Response.json({ id: "123", contact_id: "42", invoice_id: "2026-001", state: "open", invoice_date: "2026-08-23", due_date: "2026-09-22", sent_at: "2026-08-23T20:00:00Z" }));
    vi.stubGlobal("fetch", fetchMock);

    const result = await createAndSendSalesInvoice({ idempotency_key: "sales-invoice:test:0001", sales_invoice: { contact_id: "42", reference: "BREBO-TEST" }, sending: { delivery_method: "Email" } }, {
      MONEYBIRD_ADMINISTRATION_ID: "999",
      MONEYBIRD_ACCESS_TOKEN: "secret-token",
    } as Env);

    expect(fetchMock).toHaveBeenCalledTimes(2);
    const firstCall = fetchMock.mock.calls[0];
    const secondCall = fetchMock.mock.calls[1];
    expect(firstCall).toBeDefined();
    expect(secondCall).toBeDefined();
    expect(firstCall![0]).toBe("https://moneybird.com/api/v2/999/sales_invoices.json");
    expect(secondCall![0]).toBe("https://moneybird.com/api/v2/999/sales_invoices/123/send_invoice.json");
    expect(result).toMatchObject({ id: "123", contact_id: "42", invoice_id: "2026-001", state: "open" });
    const firstHeaders = (firstCall![1] as RequestInit).headers as Record<string, string>;
    const secondHeaders = (secondCall![1] as RequestInit).headers as Record<string, string>;
    expect(firstHeaders["Idempotency-Key"]).toMatch(/^[a-f0-9]{64}$/);
    expect(secondHeaders["Idempotency-Key"]).toMatch(/^[a-f0-9]{64}$/);
    expect(firstHeaders["Idempotency-Key"]).not.toBe(secondHeaders["Idempotency-Key"]);
  });

  it("uses only the configured administration and bearer token", async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(Response.json({ id: "123456789012345678", contact_id: "7", state: "draft" }, { status: 201 }))
      .mockResolvedValueOnce(Response.json({ id: "123456789012345678", contact_id: "7", invoice_id: "2026-002", state: "open", sent_at: "2026-08-23" }));
    vi.stubGlobal("fetch", fetchMock);

    await createAndSendSalesInvoice({ idempotency_key: "sales-invoice:test:0002", sales_invoice: { contact_id: "7" } }, {
      MONEYBIRD_ADMINISTRATION_ID: "administration-123",
      MONEYBIRD_ACCESS_TOKEN: "token-that-must-not-leak",
    } as Env);

    for (const [url, init] of fetchMock.mock.calls) {
      expect(String(url)).toContain("/api/v2/administration-123/");
      const headers = (init as RequestInit).headers as Record<string, string>;
      expect(headers.Authorization).toBe("Bearer token-that-must-not-leak");
      expect(headers.Accept).toBe("application/json");
    }
  });

  it("does not include the bearer token in provider errors", async () => {
    vi.stubGlobal("fetch", vi.fn().mockResolvedValue(new Response("forbidden token-that-must-not-leak", { status: 401 })));

    await expect(createAndSendSalesInvoice({ idempotency_key: "sales-invoice:test:0003", sales_invoice: { contact_id: "7" } }, {
      MONEYBIRD_ADMINISTRATION_ID: "administration-123",
      MONEYBIRD_ACCESS_TOKEN: "token-that-must-not-leak",
    } as Env)).rejects.not.toThrow(/token-that-must-not-leak/);
  });
});

describe("Moneybird purchase invoice read", () => {
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it("reads and normalizes purchase invoices plus safe supplier masterdata without mutating Moneybird", async () => {
    const fetchMock = vi.fn().mockResolvedValue(Response.json([{
      id: "456",
      contact_id: "77",
      contact: {
        id: "77",
        company_name: "Leverancier BV",
        firstname: "Jan",
        lastname: "Jansen",
        address1: "Hoofdstraat 12",
        address2: "Unit B",
        zipcode: "1234AB",
        city: "Amsterdam",
        country: "NL",
        phone: "020-1234567",
        email: "info@leverancier.example",
        customer_id: "SUP-77",
        tax_number: "NL123456789B01",
        chamber_of_commerce: "12345678",
        delivery_method: "Email",
        direct_debit: true,
        sepa_active: true,
        sepa_iban: "NL91ABNA0417164300",
        sepa_iban_account_name: "Leverancier BV",
        sepa_bic: "ABNANL2A",
        sepa_mandate_id: "MANDATE-77",
        sepa_mandate_date: "2026-01-15",
        sepa_sequence_type: "RCUR",
        credit_card_number: "must-not-be-forwarded",
      },
      reference: "INK-2026-44",
      date: "2026-08-24",
      due_date: "2026-09-23",
      entry_number: 44,
      state: "open",
      currency: "EUR",
      exchange_rate: "1.0",
      revenue_invoice: false,
      prices_are_incl_tax: false,
      tax_number: "NL123456789B01",
      total_price_excl_tax: "100.00",
      total_price_excl_tax_base: "100.00",
      total_price_incl_tax: "121.00",
      total_price_incl_tax_base: "121.00",
      created_at: "2026-08-24T08:00:00Z",
      updated_at: "2026-08-24T08:10:00Z",
      details: [{
        id: "789", tax_rate_id: "654", ledger_account_id: "321", project_id: "3", product_id: null,
        amount: null, amount_decimal: "2.0", description: "Montage", price: "50.00", period: "this_month", row_order: 0,
        total_price_excl_tax_with_discount: "100.00", total_price_excl_tax_with_discount_base: "100.00",
        tax_report_reference: ["NL/5b", null], mandatory_tax_text: null, is_optional: false, is_selected: true,
        created_at: "2026-08-24T08:00:00Z", updated_at: "2026-08-24T08:10:00Z",
      }],
      fiscal_allocations: [{
        id: "791", ledger_account_id: "321", private_ledger_account_id: "654",
        percentage: "10.0", price: "10.00", price_base: "10.00",
        created_at: "2026-08-24T08:00:00Z", updated_at: "2026-08-24T08:10:00Z",
      }],
      attachments: [{ id: "900", filename: "invoice.pdf", content_type: "application/pdf", size: 1234 }],
      version: 12,
      origin: "email",
    }]));
    vi.stubGlobal("fetch", fetchMock);

    const result = await listPurchaseInvoices({
      MONEYBIRD_ADMINISTRATION_ID: "999",
      MONEYBIRD_ACCESS_TOKEN: "secret-token",
    } as Env);

    expect(fetchMock).toHaveBeenCalledTimes(1);
    const [url, init] = fetchMock.mock.calls[0]!;
    expect(String(url)).toContain("/api/v2/999/documents/purchase_invoices.json");
    expect((init as RequestInit).method).toBe("GET");
    expect(result).toEqual([{
      id: "456",
      contact_id: "77",
      supplier_name: "Leverancier BV",
      supplier_contact: {
        id: "77",
        company_name: "Leverancier BV",
        firstname: "Jan",
        lastname: "Jansen",
        address1: "Hoofdstraat 12",
        address2: "Unit B",
        zipcode: "1234AB",
        city: "Amsterdam",
        country: "NL",
        phone: "020-1234567",
        email: "info@leverancier.example",
        customer_id: "SUP-77",
        tax_number: "NL123456789B01",
        chamber_of_commerce: "12345678",
        bank_account: null,
        delivery_method: "Email",
        direct_debit: true,
        sepa_active: true,
        sepa_iban: "NL91ABNA0417164300",
        sepa_iban_account_name: "Leverancier BV",
        sepa_bic: "ABNANL2A",
        sepa_mandate_id: "MANDATE-77",
        sepa_mandate_date: "2026-01-15",
        sepa_sequence_type: "RCUR",
      },
      reference: "INK-2026-44",
      date: "2026-08-24",
      due_date: "2026-09-23",
      entry_number: 44,
      state: "open",
      currency: "EUR",
      exchange_rate: "1.0",
      revenue_invoice: false,
      prices_are_incl_tax: false,
      tax_number: "NL123456789B01",
      total_price_excl_tax: "100.00",
      total_price_excl_tax_base: "100.00",
      total_price_incl_tax: "121.00",
      total_price_incl_tax_base: "121.00",
      paid_amount: "0.0000",
      paid_at: null,
      created_at: "2026-08-24T08:00:00Z",
      updated_at: "2026-08-24T08:10:00Z",
      payments: [],
      details: [{
        id: "789", tax_rate_id: "654", ledger_account_id: "321", project_id: "3", product_id: null,
        amount: null, amount_decimal: "2.0", description: "Montage", price: "50.00", period: "this_month", row_order: 0,
        total_price_excl_tax_with_discount: "100.00", total_price_excl_tax_with_discount_base: "100.00",
        tax_report_reference: ["NL/5b", null], mandatory_tax_text: null, is_optional: false, is_selected: true,
        created_at: "2026-08-24T08:00:00Z", updated_at: "2026-08-24T08:10:00Z",
      }],
      fiscal_allocations: [{
        id: "791", ledger_account_id: "321", private_ledger_account_id: "654",
        percentage: "10.0", price: "10.00", price_base: "10.00",
        created_at: "2026-08-24T08:00:00Z", updated_at: "2026-08-24T08:10:00Z",
      }],
      attachments: [{ id: "900", filename: "invoice.pdf", content_type: "application/pdf", size: 1234 }],
      version: 12,
      origin: "email",
    }]);
    expect(JSON.stringify(result)).not.toContain("must-not-be-forwarded");
  });
});

describe("Office-native sales invoice verification", () => {
  afterEach(() => vi.unstubAllGlobals());
  const env = { MONEYBIRD_ADMINISTRATION_ID: "999", MONEYBIRD_ACCESS_TOKEN: "private-token" } as Env;
  const command = {
    idempotency_key: "office-sales-invoice-fictitious",
    sales_invoice: { contact_id: "42", reference: "BREBO-FIXTURE", currency: "EUR", invoice_date: "2026-12-17", due_date: "2027-01-16", prices_are_incl_tax: false },
    expected: { net_cents: "10000", gross_cents: "12100" },
  };
  const draft = { id: "999999999999999999", ...command.sales_invoice, state: "draft", invoice_id: null,
    total_price_excl_tax: "100.0", total_price_incl_tax: "121.0000" };
  const issued = { ...draft, invoice_id: "FIXTURE-001", state: "open", sent_at: "2026-12-17",
    workflow_id: "901", document_style_id: "902", identity_id: "903" };
  it("verifies the exact reviewed totals and returns the Moneybird identity evidence", async () => {
    const mock = vi.fn().mockResolvedValueOnce(Response.json(draft)).mockResolvedValueOnce(Response.json(issued));
    vi.stubGlobal("fetch", mock);
    expect(await createAndSendSalesInvoice(command, env)).toMatchObject({
      id: draft.id, contact_id: "42", workflow_id: "901", document_style_id: "902", identity_id: "903",
    });
    expect(mock).toHaveBeenCalledTimes(2);
    expect(JSON.parse(mock.mock.calls[0]![1].body)).toEqual({ sales_invoice: command.sales_invoice });
  });
  it.each([
    { contact_id: "43" }, { id: 123 }, { state: "open" }, { invoice_id: "already-issued" },
    { total_price_incl_tax: "121.0001" }, { total_price_excl_tax: 100 }, { total_price_excl_tax: "99.99" },
    { reference: "OTHER" }, { currency: "USD" }, { invoice_date: "2026-12-18" },
    { due_date: "2027-01-17" }, { prices_are_incl_tax: true },
  ])("blocks external sending when reviewed draft differs: %j", async override => {
    const mock = vi.fn().mockResolvedValueOnce(Response.json({ ...draft, ...override }));
    vi.stubGlobal("fetch", mock);
    await expect(createAndSendSalesInvoice(command, env)).rejects.toThrow();
    expect(mock).toHaveBeenCalledTimes(1);
  });
  it("blocks native commands missing the immutable totals before provider access", async () => {
    const mock = vi.fn();
    vi.stubGlobal("fetch", mock);
    const { expected: _expected, ...withoutTotals } = command;
    await expect(createAndSendSalesInvoice(withoutTotals, env)).rejects.toThrow("Missing Office invoice totals");
    expect(mock).not.toHaveBeenCalled();
  });
  it("rejects a send confirmation for a different invoice instead of registering success", async () => {
    const mock = vi.fn().mockResolvedValueOnce(Response.json(draft)).mockResolvedValueOnce(Response.json({ ...issued, id: "8" }));
    vi.stubGlobal("fetch", mock);
    await expect(createAndSendSalesInvoice(command, env)).rejects.toThrow("Unverified Moneybird send result");
    expect(mock).toHaveBeenCalledTimes(2);
  });
});
