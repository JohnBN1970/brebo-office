import { afterEach, describe, expect, it, vi } from "vitest";
import { getMoneybirdBankData } from "../src/moneybird-bank";

const env = { MONEYBIRD_ADMINISTRATION_ID: "999", MONEYBIRD_ACCESS_TOKEN: "secret-marker" } as Env;
const account = { id: "502980359672039351", type: "BankAccount", active: true, name: "Bank", identifier: "NL00TEST", currency: "EUR" };
const mutation = { id: "502980365165528473", financial_account_id: account.id, amount: "-12.3400", date: "2026-11-06", message: "Test" };

function mockBank(accounts: unknown = [account], mutations: unknown = [mutation], report: unknown = { financial_accounts: [] }) {
  const mock = vi.fn().mockResolvedValueOnce(Response.json(accounts)).mockResolvedValueOnce(Response.json(mutations)).mockResolvedValueOnce(Response.json(report));
  vi.stubGlobal("fetch", mock);
  return mock;
}

describe("Moneybird bank-only evidence", () => {
  afterEach(() => vi.unstubAllGlobals());

  it("reads configured accounts, mutations and the optional booked balance report with GET", async () => {
    const fetchMock = mockBank();
    expect(await getMoneybirdBankData(env)).toEqual({
      balances_available: false, period: "this_month",
      accounts: [{ id: account.id, name: "Bank", identifier: "NL00TEST", currency: "EUR" }],
      transactions: [mutation],
    });
    expect(fetchMock.mock.calls.map(call => call[0])).toEqual([
      "https://moneybird.com/api/v2/999/financial_accounts.json",
      "https://moneybird.com/api/v2/999/financial_mutations.json?filter=period%3Athis_month%2Cstate%3Aall",
      "https://moneybird.com/api/v2/999/reports/bank_balance.json?period=this_month",
    ]);
    for (const [, init] of fetchMock.mock.calls) {
      expect(init).toMatchObject({ method: "GET", redirect: "manual", headers: { Authorization: "Bearer secret-marker" } });
      expect(init.body).toBeUndefined();
      expect(init.signal).toBeInstanceOf(AbortSignal);
    }
  });

  it("constructs outbound requests in the real Worker runtime without following redirects", async () => {
    const fetchMock = vi.fn().mockImplementation(async (url: string, init: RequestInit) => {
      const request = new Request(url, init);
      expect(request.redirect).toBe("manual");
      return Response.json([]);
    });
    vi.stubGlobal("fetch", fetchMock);
    expect(await getMoneybirdBankData(env)).toMatchObject({ accounts: [], transactions: [] });
    expect(fetchMock).toHaveBeenCalledTimes(2);
  });

  it("strips invoice/payment links and balances instead of importing or deriving them", async () => {
    mockBank([{ ...account, balance: "9000" }], [{ ...mutation, payments: [{ invoice_id: "private-invoice" }], amount_open: "0", state: "processed" }]);
    const result = JSON.stringify(await getMoneybirdBankData(env));
    expect(result).not.toMatch(/private-invoice|payments|amount_open|9000|processed/);
    expect(result).toContain('"balances_available":false');
  });

  it("projects exact signed balances from the designated report only, retaining the non-live flag", async () => {
    const second = { ...account, id: "2", name: "Second" };
    const third = { ...account, id: "3" };
    mockBank([account, second, third], [mutation], { total: "123", financial_accounts: [
      { financial_account_id: account.id, type: "BankAccount", balance: "-1234.5600", name: "private-name" },
      { financial_account_id: "2", type: "BankAccount", balance: "0.00" },
      { financial_account_id: "9", type: "CashAccount", balance: "123" },
    ] });
    const data = await getMoneybirdBankData(env);
    expect(data.balances_available).toBe(false);
    expect(data.booked_balances).toEqual({ source: "moneybird_bank_balance_report", period: "this_month",
      retrieved_at: expect.stringMatching(/^\d{4}-\d{2}-\d{2}T/), accounts: [
        { financial_account_id: account.id, amount: "-1234.5600" },
        { financial_account_id: "2", amount: "0.00" },
      ] });
    expect(JSON.stringify(data)).not.toContain("private-name");
    expect(data.transactions).toEqual([mutation]);
  });

  it.each([
    { financial_accounts: [{ financial_account_id: account.id, type: "BankAccount", balance: 123.45 }] },
    { financial_accounts: [{ financial_account_id: account.id, type: "BankAccount", balance: "NaN" }] },
    { financial_accounts: [{ financial_account_id: account.id, type: "CashAccount", balance: "123" }] },
    { financial_accounts: Array(2).fill({ financial_account_id: account.id, type: "BankAccount", balance: "12.34" }) },
    { private: "unusable" },
  ])("rejects malformed or ambiguous balances without losing bank evidence", async report => {
    mockBank([account], [mutation], report);
    const data = await getMoneybirdBankData(env);
    expect(data.booked_balances).toBeUndefined();
    expect(data.transactions).toEqual([mutation]);
  });

  it("retains transaction evidence when the balance report is denied", async () => {
    const fetchMock = vi.fn().mockResolvedValueOnce(Response.json([account]))
      .mockResolvedValueOnce(Response.json([mutation]))
      .mockResolvedValueOnce(new Response("private-provider-error", { status: 403 }));
    vi.stubGlobal("fetch", fetchMock);
    expect(await getMoneybirdBankData(env)).toEqual({ balances_available: false, period: "this_month", accounts: [
      { id: account.id, name: "Bank", identifier: "NL00TEST", currency: "EUR" },
    ], transactions: [mutation] });
    expect(fetchMock).toHaveBeenCalledTimes(3);
  });

  it("does not label a report with ambiguous mixed account currencies", async () => {
    const fetchMock = mockBank([account, { ...account, id: "2", currency: "USD" }]);
    expect((await getMoneybirdBankData(env)).booked_balances).toBeUndefined();
    expect(fetchMock).toHaveBeenCalledTimes(2);
  });

  it("excludes non-bank and inactive accounts and their transactions", async () => {
    mockBank([account, { ...account, id: "2", type: "CashAccount" }, { ...account, id: "3", active: false }], [mutation, { ...mutation, id: "4", financial_account_id: "2" }, { ...mutation, id: "5", financial_account_id: "3" }]);
    const bank = await getMoneybirdBankData(env);
    expect(bank.accounts).toHaveLength(1);
    expect(bank.transactions).toEqual([mutation]);
  });

  it.each([
    ["non-list accounts", {}, [mutation]],
    ["non-list transactions", [account], {}],
    ["numeric account id", [{ ...account, id: 123 }], []],
    ["duplicate accounts", [account, account], []],
    ["invalid currency", [{ ...account, currency: "?" }], []],
    ["missing active flag", [{ ...account, active: undefined }], []],
    ["string false active flag", [{ ...account, active: "false" }], []],
    ["string true active flag", [{ ...account, active: "true" }], []],
    ["numeric active flag", [{ ...account, active: 1 }], []],
    ["null active flag", [{ ...account, active: null }], []],
    ["numeric amount", [account], [{ ...mutation, amount: 12.34 }]],
    ["invalid amount", [account], [{ ...mutation, amount: "NaN" }]],
    ["invalid date", [account], [{ ...mutation, date: "2026-02-30" }]],
    ["duplicate transactions", [account], [mutation, mutation]],
    ["over 100 transactions", [account], Array.from({ length: 101 }, (_, i) => ({ ...mutation, id: String(i) }))],
  ])("rejects %s without a partial success", async (_name, accounts, mutations) => {
    mockBank(accounts, mutations);
    await expect(getMoneybirdBankData(env)).rejects.toThrow("Invalid Moneybird bank response.");
  });

  it.each([400, 401, 429, 500])("does not expose a provider error body for HTTP %s", async status => {
    vi.stubGlobal("fetch", vi.fn().mockResolvedValue(new Response("secret-marker private-account", { status })));
    await expect(getMoneybirdBankData(env)).rejects.toThrow("Moneybird request failed.");
  });

  it.each([301, 302, 307, 308])("rejects HTTP %s without forwarding credentials to a redirect", async status => {
    const fetchMock = vi.fn().mockResolvedValue(new Response("private-redirect-body", {
      status, headers: { Location: "https://other.example/private" },
    }));
    vi.stubGlobal("fetch", fetchMock);
    await expect(getMoneybirdBankData(env)).rejects.toThrow("Moneybird request failed.");
    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(fetchMock.mock.calls).toMatchObject([[expect.any(String), { redirect: "manual" }]]);
  });

  it("accepts an empty bank response", async () => {
    mockBank([], []);
    expect(await getMoneybirdBankData(env)).toEqual({ balances_available: false, period: "this_month", accounts: [], transactions: [] });
  });

  it("rejects malformed JSON", async () => {
    vi.stubGlobal("fetch", vi.fn().mockResolvedValue(new Response("private-invalid-json")));
    await expect(getMoneybirdBankData(env)).rejects.toThrow("Invalid Moneybird bank response.");
  });
});

describe("Bounded fallback when the month cannot be listed", () => {
  afterEach(() => vi.unstubAllGlobals());
  it("uses a smaller explicit period and does not claim complete monthly coverage", async () => {
    const mock = vi.fn().mockResolvedValueOnce(Response.json([account]))
      .mockResolvedValueOnce(new Response("private provider error", { status: 400 }))
      .mockResolvedValueOnce(Response.json([mutation]))
      .mockResolvedValueOnce(Response.json({ financial_accounts: [{ financial_account_id: account.id, type: "BankAccount", balance: "12.34" }] }));
    vi.stubGlobal("fetch", mock);
    expect(await getMoneybirdBankData(env)).toMatchObject({ period: "this_week", transactions: [mutation],
      booked_balances: { period: "this_month", accounts: [{ financial_account_id: account.id, amount: "12.34" }] } });
    expect(mock.mock.calls[2]![0]).toContain("period%3Athis_week%2Cstate%3Aall");
  });
  it("does not hide permission errors or retry them", async () => {
    const mock = vi.fn().mockResolvedValueOnce(Response.json([account]))
      .mockResolvedValueOnce(new Response("private provider error", { status: 403 }));
    vi.stubGlobal("fetch", mock);
    await expect(getMoneybirdBankData(env)).rejects.toThrow("Moneybird request failed.");
    expect(mock).toHaveBeenCalledTimes(2);
  });
  it("fails closed if the smaller period is also too large", async () => {
    const mock = vi.fn().mockResolvedValueOnce(Response.json([account]))
      .mockResolvedValueOnce(new Response("", { status: 400 }))
      .mockResolvedValueOnce(new Response("", { status: 400 }));
    vi.stubGlobal("fetch", mock);
    await expect(getMoneybirdBankData(env)).rejects.toThrow("Moneybird request failed.");
    expect(mock).toHaveBeenCalledTimes(3);
  });
});
