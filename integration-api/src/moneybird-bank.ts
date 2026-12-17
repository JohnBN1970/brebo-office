import { MoneybirdResponseError } from "./moneybird";

export class MoneybirdBankResponseError extends MoneybirdResponseError {
  constructor(status: number, readonly stage: 'accounts' | 'transactions' | 'book_balances') { super(status); }
}

export interface MoneybirdBankData {
  balances_available: false;
  period: "this_month" | "this_week";
  booked_balances?: { source: "moneybird_bank_balance_report"; period: "this_month"; retrieved_at: string; accounts: Array<{ financial_account_id: string; amount: string }> };
  accounts: Array<{ id: string; name: string; identifier: string; currency: string }>;
  transactions: Array<{ id: string; financial_account_id: string; amount: string; date: string; message: string }>;
}

/** Bank evidence and separately identified booked balances only. No live balance claim, invoice matching or writes. */
export async function getMoneybirdBankData(env: Env): Promise<MoneybirdBankData> {
  const base = `https://moneybird.com/api/v2/${encodeURIComponent(env.MONEYBIRD_ADMINISTRATION_ID)}`;
  const accountsRaw = await bankJson(`${base}/financial_accounts.json`, env, 'accounts');
  if (!Array.isArray(accountsRaw)) throw invalidResponse();
  const accounts: MoneybirdBankData["accounts"] = [];
  const accountIds = new Set<string>();
  for (const candidate of accountsRaw) {
    const row = record(candidate);
    if (row.type !== "BankAccount") continue;
    if (typeof row.active !== "boolean") throw invalidResponse();
    if (row.active !== true) continue;
    const id = identifier(row.id);
    if (typeof row.currency !== "string" || !/^[A-Z]{3}$/.test(row.currency) || accountIds.has(id)) throw invalidResponse();
    accountIds.add(id);
    accounts.push({ id, name: text(row.name), identifier: text(row.identifier), currency: row.currency });
  }

  // A list above 100 rows is rejected by Moneybird. On HTTP 400 only,
  // try the smaller current-week window; never claim it covers the month.
  let period: MoneybirdBankData["period"] = "this_month";
  const readMutations = (window: MoneybirdBankData["period"]) =>
    bankJson(`${base}/financial_mutations.json?filter=${encodeURIComponent("period:" + window + ",state:all")}`, env, 'transactions');
  let mutationsRaw: unknown;
  try { mutationsRaw = await readMutations(period); }
  catch (error) {
    if (!(error instanceof MoneybirdBankResponseError) || error.status !== 400) throw error;
    period = "this_week";
    mutationsRaw = await readMutations(period);
  }
  if (!Array.isArray(mutationsRaw) || mutationsRaw.length > 100) throw invalidResponse();
  const transactions: MoneybirdBankData["transactions"] = [];
  const mutationIds = new Set<string>();
  for (const candidate of mutationsRaw) {
    const row = record(candidate);
    const accountId = identifier(row.financial_account_id);
    if (!accountIds.has(accountId)) continue;
    const id = identifier(row.id);
    if (mutationIds.has(id) || typeof row.amount !== "string" || !/^-?\d+(?:\.\d{1,4})?$/.test(row.amount)
        || typeof row.date !== "string" || !validDate(row.date)) throw invalidResponse();
    mutationIds.add(id);
    transactions.push({ id, financial_account_id: accountId, amount: row.amount, date: row.date, message: text(row.message) });
  }
  // This report is the accounting balance for the month, not a balance
  // reported directly by the bank. Keep it separate from transaction evidence.
  // A report failure must not make the otherwise working bank view disappear.
  const result: MoneybirdBankData = { balances_available: false, period, accounts, transactions };
  if (accounts.length > 0 && new Set(accounts.map(account => account.currency)).size === 1) {
    try {
      const report = record(await bankJson(`${base}/reports/bank_balance.json?period=this_month`, env, 'book_balances'));
      if (!Array.isArray(report.financial_accounts)) throw invalidResponse();
      const balances = new Map<string, string>();
      for (const candidate of report.financial_accounts) {
        const row = record(candidate);
        const id = identifier(row.financial_account_id);
        if (!accountIds.has(id)) continue; // omit non-bank or archived account details
        if (row.type !== 'BankAccount' || balances.has(id) || typeof row.balance !== 'string'
            || !/^-?\d{1,10}(?:\.\d{1,4})?$/.test(row.balance)) throw invalidResponse();
        balances.set(id, row.balance);
      }
      // Never fill missing report rows with a guessed zero or derive from a partial list.
      if (balances.size > 0) {
        result.booked_balances = {
          source: 'moneybird_bank_balance_report', period: 'this_month', retrieved_at: new Date().toISOString(),
          accounts: Array.from(balances, ([financial_account_id, amount]) => ({ financial_account_id, amount })),
        };
      }
    } catch { /* Optional, unavailable accounting report; keep verified bank evidence. */ }
  }
  return result;
}

async function bankJson(url: string, env: Env, stage: 'accounts' | 'transactions' | 'book_balances'): Promise<unknown> {
  const response = await fetch(url, {
    // Workers supports manual redirects; reject all non-2xx below without forwarding credentials.
    method: "GET", redirect: "manual", signal: AbortSignal.timeout(stage === "book_balances" ? 3000 : 4000),
    headers: { Authorization: `Bearer ${env.MONEYBIRD_ACCESS_TOKEN}`, Accept: "application/json" },
  });
  if (!response.ok) throw new MoneybirdBankResponseError(response.status, stage);
  try { return await response.json(); } catch { throw invalidResponse(); }
}
function record(value: unknown): Record<string, unknown> {
  if (!value || typeof value !== "object" || Array.isArray(value)) throw invalidResponse();
  return value as Record<string, unknown>;
}
function identifier(value: unknown): string {
  // Moneybird IDs exceed JS integer precision: require their documented string form.
  if (typeof value !== "string" || !/^\d+$/.test(value)) throw invalidResponse();
  return value;
}
function text(value: unknown): string {
  if (value === null || value === undefined) return "";
  if (typeof value !== "string") throw invalidResponse();
  return value;
}
function validDate(value: string): boolean {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return false;
  const date = new Date(`${value}T00:00:00Z`);
  return !Number.isNaN(date.getTime()) && date.toISOString().slice(0, 10) === value;
}
function invalidResponse(): MoneybirdResponseError {
  return new MoneybirdResponseError(502, "Invalid Moneybird bank response.");
}
